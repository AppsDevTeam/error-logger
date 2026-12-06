<?php

namespace ADT;

use RuntimeException;
use Tracy\BlueScreen;
use Tracy\Debugger;
use Tracy\Helpers;
use Tracy\Logger;

final class ErrorLogger extends Logger
{
	/** Level of security events (security.log), never e-mailed */
	public const SECURITY = 'security';

	/**
	 * Maximum number of emails per day
	 * @var int
	 */
	public int $maxEmailsPerDay = 100;

	/**
	 * Maximum number of emails per day about errors logged from the same place (the same stack trace)
	 */
	public int $maxEmailsPerOriginPerDay = 10;

	/**
	 * Maximum number of emails per request
	 * @var int
	 */
	public int $maxEmailsPerRequest = 10;

	/**
	 * Regular expression which removes matches before checking if email was already sent
	 * @var string
	 */
	public string $errorMessageSanitizeRegex = '~\d|(/[^\s]*)|(\w+://)~';

	/**
	 * Include exception file as an attachment?
	 */
	public bool $includeExceptionFile = true;

	/** Log over this size (bytes) is renamed to <name>.log-<date> before the next write */
	public int $maxLogSize = 10 * 1024 * 1024;

	/** Rotated files kept per log */
	public int $maxRotatedLogs = 10;

	/** Exception snapshots (exception--*.html/.md) older than this (seconds) are deleted */
	public int $maxExceptionFileAge = 90 * 86400;

	/**
	 * Names of request headers, query parameters, call arguments and dumped keys whose values are left out
	 * of the reports, on top of the secrets and personal data recognized by SensitiveName (the rules of the anonymized
	 * database export) and the scrubber and keysToHide of the BlueScreen - a project adds its own names here
	 */
	public string $sensitiveKeys = '~pass|pwd|secret|token|(^|[_-])(api)?key($|[_-])|apikey|salt|dsn'
		. '|(^|[_-])auth|authorization|cookie|sessid|session|bypass|app-debug~i';

	/**
	 * Levels written as one JSON line to $stderr for a log collector (docker logs -> Loki), every one of them,
	 * regardless of the e-mail limits. Tracy in production logs PHP warnings, notices and deprecations as ERROR.
	 * @var list<string>
	 */
	public array $stderrLevels = [self::WARNING, self::ERROR, self::EXCEPTION, self::CRITICAL];

	/**
	 * Target of the JSON lines: null = chosen automatically in production mode (see README), false = none,
	 * a string = this stream or file
	 * @var string|false|null
	 */
	public $stderr = null;

	/** PHP-FPM splits a line of a worker longer than its log_limit (1024 by default), which breaks the JSON */
	public int $maxStderrLineLength = 1000;

	/** Bytes of a string value of the context of a security event */
	public int $maxSecurityValueLength = 200;

	private const EMAIL_STATE_FILE = 'error-logger-emails.json';

	/** Bookkeeping files of older versions, deleted by rotate() */
	private const LEGACY_FILES = ['error-snooze.log', 'max-emails-per-day.log'];

	private const DATABASE_CLASSES = '~^(Nette\\\\Database|Dibi|Doctrine\\\\DBAL)\\\\~';

	private int $sentEmailsPerRequest = 0;

	/** @var array<string, true> markdown reports written by this logger in this request */
	private array $scrubbedMarkdown = [];

	/** The one of Tracy\Logger is private */
	private ?BlueScreen $reportBlueScreen;

	/** @var resource|false|null */
	private $stderrHandle = null;

	public function __construct($directory, $email = null, ?BlueScreen $blueScreen = null)
	{
		parent::__construct($directory, $email, $blueScreen);
		$this->reportBlueScreen = $blueScreen;
	}

	public static function install(
		$email,
		$maxEmailsPerDay = 100,
		$maxEmailsPerRequest = 10,
		$includeExceptionFile = true,
		$errorMessageSanitizeRegex = '~\d|(/[^\s]*)|(\w+://)~', // removes all numbers, absolut paths and protocols
		$emailSnooze = '1 day'
	): ?self
	{
		Debugger::$email = $email;

		$logger = new self(Debugger::$logDirectory, Debugger::$email, Debugger::getBlueScreen());

		$logger->maxEmailsPerDay = $maxEmailsPerDay;
		$logger->maxEmailsPerRequest = $maxEmailsPerRequest;
		$logger->includeExceptionFile = $includeExceptionFile;
		$logger->errorMessageSanitizeRegex = $errorMessageSanitizeRegex;
		$logger->emailSnooze = $emailSnooze;

		Debugger::setLogger($logger);

		return $logger;
	}

	/**
	 * Tracy itself never rotates its logs: a broken release or a flood of requests would fill the disk.
	 * Rotates every *.log of the directory, also the ones PHP writes itself (error_log), right before
	 * a write - no cron, any environment, under the user of the application.
	 */
	public function log($message, $level = self::INFO)
	{
		$this->rotate();
		// Tracy takes the URL straight from $_SERVER - a secret in the query string (?token=) would end up in
		// the log line, the title and the dump of the HTML report and in the e-mail; the scrubber sees keys only
		$server = [];
		foreach (['REQUEST_URI', 'QUERY_STRING'] as $key) {
			if (isset($_SERVER[$key]) && is_string($_SERVER[$key])) {
				$server[$key] = $_SERVER[$key];
				$_SERVER[$key] = $key === 'QUERY_STRING' ? $this->scrubQuery($_SERVER[$key]) : $this->scrubUrl($_SERVER[$key]);
			}
		}
		// The HTML report (written to the log directory and attached to the e-mail) dumps $_SERVER with the environment,
		// the request headers, $_GET and call arguments through the scrubber of the BlueScreen. The default keysToHide
		// of Tracy knows passwords only, so MAILAPI_KEY, *_SECRET, X-Api-Key ... went out readable unless the project
		// configured its own - the check of the markdown report applies to the HTML one for the whole logging too.
		$blueScreen = $this->getReportBlueScreen();
		$hasScrubber = property_exists($blueScreen, 'scrubber');
		$scrubber = $hasScrubber ? $blueScreen->scrubber : null;
		if ($hasScrubber) {
			$isSensitive = $this->createSensitivityCheck();
			$blueScreen->scrubber = function ($key, $value = null, $class = null) use ($isSensitive): bool {
				return $isSensitive($key, $value);
			};
		}
		// The Environment section also prints phpinfo() and the ini directives, values the scrubber never sees by a key -
		// e.g. `sendmail_path = sendmail --key <mail API key>` from the Docker image went out in every error e-mail.
		// The logged report leaves it out; the request is in its own section, the BlueScreen in the browser keeps it.
		$hasShowEnvironment = property_exists($blueScreen, 'showEnvironment');
		$showEnvironment = $hasShowEnvironment ? $blueScreen->showEnvironment : null;
		if ($hasShowEnvironment) {
			$blueScreen->showEnvironment = false;
		}
		$restoreTraces = $restoreQueryParams = null;
		try {
			// before the log file and the e-mail: an unwritable log directory throws in parent::log()
			$this->writeStderr($message, $level);
			if ($message instanceof \Throwable) {
				// kept for the whole logging: parent::log() renders the HTML report and the e-mail from the same traces
				$restoreTraces = $this->scrubTraces($message);
				$restoreQueryParams = $this->scrubQueryParams($message);
				if ($this->directory && is_dir($this->directory)) {
					$this->writeMarkdown($message, $this->getExceptionFile($message, $level), false);
				}
			}
			return parent::log($message, $level);
		} finally {
			if ($hasScrubber) {
				$blueScreen->scrubber = $scrubber;
			}
			if ($hasShowEnvironment) {
				$blueScreen->showEnvironment = $showEnvironment;
			}
			if ($restoreTraces) {
				$restoreTraces();
			}
			if ($restoreQueryParams) {
				$restoreQueryParams();
			}
			$_SERVER = array_replace($_SERVER, $server);
		}
	}

	/**
	 * The markdown report of Tracy (exception--*.md) prints the request headers raw and dumps call arguments
	 * without passing their names to the dumper, so the name-keyed scrubber of the BlueScreen never sees them
	 * (session cookie, Authorization, $password ...), unlike in the HTML report. Tracy writes the report only
	 * when the file does not exist yet, so writing a scrubbed one first keeps the raw one off the disk too.
	 */
	private function writeMarkdown(\Throwable $exception, string $exceptionFile, bool $overwrite): ?string
	{
		if (
			substr($exceptionFile, -5) !== '.html'
			|| !method_exists(BlueScreen::class, 'renderAgent')
		) {
			return null;
		}
		$mdFile = substr($exceptionFile, 0, -5) . '.md';
		if (isset($this->scrubbedMarkdown[$mdFile])) {
			return $mdFile;
		}
		if (!$overwrite && (is_file($exceptionFile) || is_file($mdFile))) {
			return null;
		}

		try {
			$markdown = $this->renderScrubbedMarkdown($exception);
		} catch (\Throwable $e) {
			// a report that cannot be scrubbed must not be left to Tracy
			$markdown = 'The markdown report could not be scrubbed (' . get_class($e) . '), see the HTML one.' . "\n";
		}

		if ($overwrite) {
			$written = @file_put_contents($mdFile, $markdown, LOCK_EX) !== false;
		} elseif ($handle = @fopen($mdFile, 'x')) { // @ another request may have written it meanwhile
			$written = fwrite($handle, $markdown) !== false;
			fclose($handle);
		} else {
			$written = false;
		}
		if (!$written) {
			return null;
		}

		$this->scrubbedMarkdown[$mdFile] = true;
		return $mdFile;
	}

	private function getReportBlueScreen(): BlueScreen
	{
		return $this->reportBlueScreen ?? Debugger::getBlueScreen();
	}

	private function createSensitivityCheck(): callable
	{
		$blueScreen = $this->getReportBlueScreen();
		$scrubber = $blueScreen->scrubber;
		$keysToHide = array_map('strtolower', $blueScreen->keysToHide ?? []);
		return function ($key, $value = null) use ($scrubber, $keysToHide): bool {
			$key = (string) $key;
			return (bool) preg_match($this->sensitiveKeys, $key)
				|| SensitiveName::isSensitive($key, $value)
				|| in_array(strtolower($key), $keysToHide, true)
				|| ($scrubber !== null && $scrubber($key, $value, null));
		};
	}

	/**
	 * Both reports dump call arguments, the HTML one names them only when reflection finds the parameter,
	 * so an unnamed or variadic argument passes the name-keyed scrubber of the BlueScreen untouched.
	 * Replaces the trace of every exception of the chain with a scrubbed copy; the returned callback
	 * puts the original traces back (the application may still use them after logging).
	 */
	private function scrubTraces(\Throwable $exception): \Closure
	{
		$isSensitive = $this->createSensitivityCheck();
		$traces = [];
		$restore = function () use (&$traces): void {
			foreach ($traces as [$property, $ex, $trace]) {
				$property->setValue($ex, $trace);
			}
		};
		try {
			foreach (Helpers::getExceptionChain($exception) as $ex) {
				$property = new \ReflectionProperty($ex instanceof \Exception ? \Exception::class : \Error::class, 'trace');
				if (PHP_VERSION_ID < 80100) {
					$property->setAccessible(true);
				}
				$trace = $property->getValue($ex);
				$traces[] = [$property, $ex, $trace];
				$property->setValue($ex, array_map(function (array $frame) use ($isSensitive): array {
					return $this->scrubFrame($frame, $isSensitive);
				}, $trace));
			}
		} catch (\Throwable $e) {
			$restore();
			throw $e;
		}
		return $restore;
	}

	private function renderScrubbedMarkdown(\Throwable $exception): string
	{
		$blueScreen = $this->getReportBlueScreen();
		$scrubber = $blueScreen->scrubber;
		$isSensitive = $this->createSensitivityCheck();

		$restoreTraces = null;
		$blueScreen->scrubber = function ($key, $value, $class = null) use ($isSensitive): bool {
			return $isSensitive($key, $value);
		};
		try {
			$restoreTraces = $this->scrubTraces($exception);

			$location = method_exists(Helpers::class, 'findCallerLocation')
				? Helpers::findCallerLocation(array_merge(Debugger::$transparentPaths ?? [], [__DIR__]))
				: null;
			$markdown = (new \ReflectionMethod($blueScreen, 'renderAgent'))->getNumberOfParameters() > 1
				? $blueScreen->renderAgent($exception, $location)
				: $blueScreen->renderAgent($exception);
		} finally {
			$blueScreen->scrubber = $scrubber;
			if ($restoreTraces) {
				$restoreTraces();
			}
		}

		// Tracy escapes a leading "- " in every dumped value, so a line starting with it is a request header
		$markdown = preg_replace_callback('~^- (.+?): .*$~m', function (array $m) use ($isSensitive): string {
			return $isSensitive(str_replace('\\', '', $m[1])) ? '- ' . $m[1] . ': \\*\\*\\*\\*\\*' : $m[0];
		}, $markdown);

		$source = Helpers::getSource();
		return str_replace(Helpers::escapeMd($source), Helpers::escapeMd($this->scrubUrl($source)), $markdown);
	}

	private function scrubFrame(array $frame, callable $isSensitive): array
	{
		if (empty($frame['args'])) {
			return $frame;
		}

		try {
			$params = isset($frame['class'])
				? (new \ReflectionMethod($frame['class'], $frame['function']))->getParameters()
				: (new \ReflectionFunction($frame['function']))->getParameters();
		} catch (\Throwable $e) {
			$params = [];
		}

		$database = isset($frame['class']) && $this->isDatabaseClass($frame['class']);
		foreach ($frame['args'] as $k => $v) {
			// without a name (variadic, closure) nothing tells whether the value is a secret
			if (!isset($params[$k]) || $params[$k]->isVariadic() || $isSensitive($params[$k]->getName(), $v)) {
				$frame['args'][$k] = '*****';
			// values of a query are personal data under positional keys (PDOStatement::bindValue(), ResultSet $params,
			// Selection::insert($data) ...); the SQL itself stays, the SQL panel of the report reads it from PDO::prepare()
			} elseif ($database && !(is_string($v) && preg_match('~^(sql|query|queryString|statement)$~i', $params[$k]->getName()))) {
				$frame['args'][$k] = '*****';
			}
		}
		return $frame;
	}

	private function isDatabaseClass(string $class): bool
	{
		return is_a($class, \PDO::class, true)
			|| is_a($class, \PDOStatement::class, true)
			|| preg_match(self::DATABASE_CLASSES, $class);
	}

	/**
	 * Nette\Database\DriverException carries the values of the failed query in `params` (positional, so the name-keyed
	 * scrubber never matches them); the SQL panel of the report substitutes them into the SQL and the exception section
	 * dumps them. Replaced for the time of logging, the returned callback puts them back.
	 */
	private function scrubQueryParams(\Throwable $exception): \Closure
	{
		$originals = [];
		foreach (Helpers::getExceptionChain($exception) as $ex) {
			if (!$ex instanceof \PDOException || !property_exists($ex, 'params')) {
				continue;
			}
			try {
				$property = new \ReflectionProperty($ex, 'params');
				if (PHP_VERSION_ID < 80100) {
					$property->setAccessible(true);
				}
				if (!$property->isInitialized($ex) || !is_array($params = $property->getValue($ex)) || !$params) {
					continue;
				}
				$property->setValue($ex, array_fill_keys(array_keys($params), '*****'));
				$originals[] = [$property, $ex, $params];
			} catch (\Throwable $e) {
				// a readonly or otherwise unwritable property is left as it is
			}
		}
		return function () use ($originals): void {
			foreach ($originals as [$property, $ex, $params]) {
				$property->setValue($ex, $params);
			}
		};
	}

	private function scrubUrl(string $url): string
	{
		$parts = explode('?', $url, 2);
		if (!isset($parts[1])) {
			return $url;
		}

		return $parts[0] . '?' . $this->scrubQuery($parts[1]);
	}

	private function scrubQuery(string $query): string
	{
		$pairs = [];
		foreach (explode('&', $query) as $pair) {
			$kv = explode('=', $pair, 2);
			$pairs[] = isset($kv[1]) && (preg_match($this->sensitiveKeys, urldecode($kv[0])) || SensitiveName::isSensitive(urldecode($kv[0])))
				? $kv[0] . '=*****'
				: $pair;
		}
		return implode('&', $pairs);
	}

	private function rotate(): void
	{
		foreach (glob($this->directory . '/*.log') ?: [] as $file) {
			// error-snooze.log of older versions kept every e-mailed message and was never reset under constant writes
			if (in_array(basename($file), self::LEGACY_FILES, true)) {
				@unlink($file);
				continue;
			}
			// rename keeps nothing open: PHP and Tracy open the log on every write; a second worker
			// rotating at the same moment only fails to rename the already moved file
			if (@filesize($file) > $this->maxLogSize && @rename($file, $file . '-' . date('Y-m-d-His'))) {
				$rotated = glob($file . '-*') ?: [];
				sort($rotated);
				foreach (array_slice($rotated, 0, max(0, count($rotated) - $this->maxRotatedLogs)) as $old) {
					@unlink($old);
				}
			}
		}

		// Tracy writes one snapshot per distinct exception; a cheap check on a small share of writes is enough
		if (mt_rand(1, 100) === 1) {
			$limit = time() - $this->maxExceptionFileAge;
			foreach (glob($this->directory . '/exception--*') ?: [] as $file) {
				if (@filemtime($file) < $limit) {
					@unlink($file);
				}
			}
		}
	}

	protected function sendEmail($message): void
	{
		if (
			!$this->email
			||
			!$this->mailer
		) {
			return;
		}

		if ($this->sentEmailsPerRequest >= $this->maxEmailsPerRequest) {
			// Limit per request exceeded
			return;
		}

		$decision = $this->reserveEmail(md5($this->sanitizeString($message)), $this->getOrigin($message));

		if ($decision === 'limit') {
			// the error over the limit is not e-mailed itself - its first line at least says what started to flood
			$text = $message instanceof \Throwable ? get_class($message) . ': ' . $message->getMessage() : (string) $message;
			$firstLine = mb_substr(strtok($text, "\r\n") ?: '', 0, 300);
			$message = 'ErrorLogger: the limit of ' . $this->maxEmailsPerDay . ' e-mails per day was reached, further errors of '
				. date('Y-m-d') . ' are only written to the log. The first error over the limit: ' . $firstLine;
			call_user_func($this->mailer, $message, implode(', ', (array)$this->email), null, null);
			$this->sentEmailsPerRequest++;
			return;
		} elseif ($decision !== 'send') {
			return;
		}

		$exceptionFile = $message instanceof \Throwable
			? $this->getExceptionFile($message)
			: null;

		// a report left by an older version or by Tracy itself is scrubbed before it leaves the server
		$exceptionMdFile = $exceptionFile ? $this->writeMarkdown($message, $exceptionFile, true) : null;

		call_user_func($this->mailer, $message, implode(', ', (array)$this->email), $exceptionFile, $exceptionMdFile);

		$this->sentEmailsPerRequest++;
	}

	/**
	 * Decides about the e-mail under a lock of the state file and counts it: 'send', 'limit' (the first error over
	 * the daily limit, reported by one e-mail a day) or null (snoozed duplicate, over a limit). Only e-mailed messages
	 * are written, as hashes, so the file holds at most maxEmailsPerDay entries per day of the snooze period - the
	 * error-snooze.log of older versions kept every message (with the URL) before checking the limit, was never reset
	 * under constant writes and was read whole on every error: anonymous requests logging an ERROR with varying text
	 * used up the limit, so the real errors of the day were not e-mailed, and grew the file up to memory_limit.
	 */
	private function reserveEmail(string $messageHash, string $origin): ?string
	{
		$file = $this->directory . '/' . self::EMAIL_STATE_FILE;
		if (!$handle = @fopen($file, 'c+')) {
			throw new RuntimeException("Unable to write to log file '" . $file . "'. Is directory writable?");
		}
		try {
			flock($handle, LOCK_EX);
			$state = json_decode((string) stream_get_contents($handle), true);
			$state = is_array($state) ? $state : [];
			$now = time();
			$snooze = is_numeric($this->emailSnooze)
				? (int) $this->emailSnooze
				: strtotime($this->emailSnooze, $now) - $now;
			$snoozed = array_filter((array) ($state['snoozed'] ?? []), function ($time) use ($snooze, $now): bool {
				return is_int($time) && $time + $snooze >= $now;
			});
			$today = date('Y-m-d', $now);
			$state = ($state['day'] ?? null) === $today
				? [
					'day' => $today,
					'sent' => (int) ($state['sent'] ?? 0),
					'limitReported' => (bool) ($state['limitReported'] ?? false),
					'origins' => (array) ($state['origins'] ?? []),
				]
				: ['day' => $today, 'sent' => 0, 'limitReported' => false, 'origins' => []];
			$state['snoozed'] = $snoozed;

			if (isset($snoozed[$messageHash])) {
				return null;
			} elseif ($state['sent'] >= $this->maxEmailsPerDay) {
				if ($state['limitReported']) {
					return null;
				}
				$state['limitReported'] = true;
				$decision = 'limit';
			} elseif (($state['origins'][$origin] ?? 0) >= $this->maxEmailsPerOriginPerDay) {
				return null;
			} else {
				$state['sent']++;
				$state['origins'][$origin] = ($state['origins'][$origin] ?? 0) + 1;
				$state['snoozed'][$messageHash] = $now;
				$decision = 'send';
			}

			ftruncate($handle, 0);
			rewind($handle);
			if (fwrite($handle, (string) json_encode($state)) === false) {
				throw new RuntimeException("Unable to write to log file '" . $file . "'. Is directory writable?");
			}
			fflush($handle);
			return $decision;
		} finally {
			flock($handle, LOCK_UN);
			fclose($handle);
		}
	}

	/**
	 * The place the error comes from: the stack trace of the exception, or of the call of the logger for a message.
	 * The text of a message can come from the request, the stack of one place in the code does not.
	 */
	private function getOrigin($message): string
	{
		if ($message instanceof \Throwable) {
			$type = get_class($message);
			$frames = array_merge([['file' => $message->getFile(), 'line' => $message->getLine()]], $message->getTrace());
		} else {
			$type = 'message';
			$frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS);
			$tracy = dirname((string) (new \ReflectionClass(Debugger::class))->getFileName(), 3) . DIRECTORY_SEPARATOR;
			while ($frames && (!isset($frames[0]['file']) || $frames[0]['file'] === __FILE__ || strpos($frames[0]['file'], $tracy) === 0)) {
				array_shift($frames);
			}
		}

		$places = [$type];
		foreach ($frames as $frame) {
			if (isset($frame['file'])) {
				$places[] = $frame['file'] . ':' . ($frame['line'] ?? 0);
			}
		}
		return md5(implode("\n", $places));
	}

	/**
	 * @internal
	 */
	public function defaultMailer($message, string $email, ?string $exceptionFile = null, ?string $exceptionMdFile = null): void
	{
		$parts = $this->buildDefaultMail($message, $exceptionFile, $exceptionMdFile);

		mail($email, $parts['subject'], $parts['body'], $parts['headers']);
	}

	/**
	 * @internal
	 * @return array{subject: string, body: string, headers: string}
	 */
	public function buildDefaultMail($message, ?string $exceptionFile = null, ?string $exceptionMdFile = null): array
	{
		$host = preg_replace('#[^\w.-]+#', '', $_SERVER['HTTP_HOST'] ?? php_uname('n'));

		$separator = md5(time());
		$eol = "\n";

		// The e-mail is built while the error is being logged, so this is the time of the error. A message stuck
		// in a mail queue arrives later, the Date header and the arrival time of the client do not tell it.
		$text = $this->formatMessage($message) . "\n\n"
			. 'time: ' . date('Y-m-d H:i:s P') . "\n"
			. 'source: ' . $this->scrubUrl(Helpers::getSource());

		$bodyParts = [
			// Text email
			// quoted-printable wraps long lines - sendmail (dma) refuses a message with a line over 998 characters
			// (RFC 5322) with exit code 65, and an exception message often carries the whole URL of an API call
			"Content-Type: text/plain; charset=\"UTF-8\"" . $eol .
			"Content-Transfer-Encoding: quoted-printable" . $eol . $eol .
			quoted_printable_encode($text),
		];

		if ($exceptionFile && $this->includeExceptionFile) {
			$bodyParts[] =
				// Attachment
				"Content-Type: application/octet-stream; name=\"" . basename($exceptionFile) . "\"" . $eol .
				"Content-Transfer-Encoding: base64" . $eol .
				"Content-Disposition: attachment" . $eol . $eol .
				chunk_split(base64_encode(file_get_contents($exceptionFile)));
		}

		if ($exceptionMdFile && $this->includeExceptionFile) {
			$bodyParts[] =
				// Attachment
				"Content-Type: text/markdown; charset=\"UTF-8\"; name=\"" . basename($exceptionMdFile) . "\"" . $eol .
				"Content-Transfer-Encoding: base64" . $eol .
				"Content-Disposition: attachment" . $eol . $eol .
				chunk_split(base64_encode(file_get_contents($exceptionMdFile)));
		}

		$body = "--" . $separator . $eol
			. implode($eol . "--" . $separator . $eol, $bodyParts)
			. $eol . "--" . $separator . "--";

		return str_replace(
			["\r\n", "\n"],
			["\n", PHP_EOL],
			[
				'headers' => implode("\n", array_filter([
						($this->fromEmail ? 'From: ' . $this->fromEmail : ''),
						'X-Mailer: Tracy',
						'MIME-Version: 1.0',
						'Content-Type: multipart/mixed; boundary="' . $separator . '"',
						'Content-Transfer-Encoding: 7bit',
					])) . "\n",
				'subject' => "PHP: An error occurred on the server $host",
				'body' => $body
			]
		);
	}

	private function writeStderr($message, string $level): void
	{
		try {
			if (!in_array($level, $this->stderrLevels, true) || !$handle = $this->getStderrHandle()) {
				return;
			}
			$text = (string) preg_replace('~\s*\r?\n\s*~', ' ', static::formatMessage($message));
			$record = [
				'logger' => 'adt/error-logger',
				'level' => $level,
				'type' => $this->getErrorType($message, $text),
				// the key of the e-mail duplicate check: the same error with other numbers, paths or URLs
				'fingerprint' => substr(md5($this->sanitizeString($message)), 0, 12),
				'origin' => substr($this->getOrigin($message), 0, 12),
				'source' => mb_strcut($this->scrubUrl(Helpers::getSource()), 0, 200, 'UTF-8'),
				'report' => $message instanceof \Throwable ? basename($this->getExceptionFile($message, $level)) : null,
				'message' => '',
			];
			$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE;
			$max = $this->maxStderrLineLength - 1;
			$cut = max(0, $max - strlen((string) json_encode($record, $flags)));
			// escaping makes the encoded message longer than the cut text (quotes, control characters)
			do {
				$record['message'] = mb_strcut($text, 0, $cut, 'UTF-8');
				$line = (string) json_encode($record, $flags);
				$cut = (int) ($cut * 0.8);
			} while (strlen($line) > $max && $cut > 0);
			@fwrite($handle, $line . "\n");
		} catch (\Throwable $e) {
			// the log file and the e-mail must not depend on the collector line
		}
	}

	/**
	 * Records a security event (a failed login, a rejected API key, a captcha, a ban ...) with the installed logger:
	 * one JSON line to stderr under the same conditions as the error lines and a line in security.log.
	 * Never e-mailed. Values of the context whose name is a secret or personal data are replaced by *****.
	 *
	 * @param array<string, scalar|null> $context identifiers only (partner ID, reason), not the submitted values
	 */
	public static function security(string $event, array $context = []): void
	{
		$logger = Debugger::getLogger();
		($logger instanceof self ? $logger : new self(Debugger::$logDirectory))->logSecurity($event, $context);
	}

	/**
	 * @param array<string, scalar|null> $context
	 */
	public function logSecurity(string $event, array $context = []): void
	{
		$event = substr((string) preg_replace('~[^\w.:-]+~', '_', $event), 0, 64);
		$ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR']) ? substr($_SERVER['REMOTE_ADDR'], 0, 45) : null;
		$flags = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PARTIAL_OUTPUT_ON_ERROR;

		$handle = $this->getStderrHandle();
		if ($handle) {
			try {
				$record = [
					'logger' => 'adt/error-logger',
					'level' => self::SECURITY,
					'event' => $event,
					'time' => date('c'),
					'ip' => $ip,
					'source' => mb_strcut($this->scrubUrl(Helpers::getSource()), 0, 200, 'UTF-8'),
					'context' => [],
				];
				$max = $this->maxStderrLineLength - 1;
				$valueLength = $this->maxSecurityValueLength;
				do {
					$record['context'] = (object) $this->sanitizeSecurityContext($context, $valueLength);
					$line = (string) json_encode($record, $flags);
					$valueLength = (int) ($valueLength * 0.8);
				} while (strlen($line) > $max && $valueLength > 0);
				$fields = (array) $record['context'];
				while (strlen($line) > $max && $fields) {
					array_pop($fields);
					$record['context'] = (object) $fields;
					$line = (string) json_encode($record, $flags);
				}
				@fwrite($handle, $line . "\n");
			} catch (\Throwable $e) {
				// the log file must not depend on the collector line
			}
		}

		// a trail where no collector reads stderr (debug mode, a cron command, a server without Loki);
		// the context is JSON, so a value cannot fake another field of the line
		if ($this->directory && is_dir($this->directory)) {
			$fields = ['ip' => $ip] + $this->sanitizeSecurityContext($context, $this->maxSecurityValueLength);
			$this->log($event . ' ' . json_encode($fields, $flags), self::SECURITY);
		}
	}

	/**
	 * @param array<mixed> $context
	 * @return array<string, scalar|null>
	 */
	private function sanitizeSecurityContext(array $context, int $valueLength): array
	{
		$sanitized = [];
		foreach ($context as $key => $value) {
			$key = substr((string) preg_replace('~[^\w.-]+~', '_', (string) $key), 0, 64);
			if (preg_match($this->sensitiveKeys, $key) || SensitiveName::isSensitive($key, $value)) {
				$value = '*****';
			} elseif (is_float($value) && !is_finite($value)) {
				$value = (string) $value;
			} elseif (is_object($value) || is_array($value) || is_resource($value)) {
				// an object or an array may carry anything, the log gets identifiers only
				$value = '(' . (is_object($value) ? get_class($value) : gettype($value)) . ')';
			}
			if (is_string($value)) {
				// values often come from the request: no line breaks, bidi overrides or zero-width characters
				$value = (string) preg_replace('~[\p{Cc}\p{Cf}\x{2028}\x{2029}]+~u', '', mb_scrub($value, 'UTF-8'));
				$value = mb_strcut($value, 0, $valueLength, 'UTF-8');
			}
			$sanitized[$key] = $value;
		}
		return $sanitized;
	}

	/** @return resource|false */
	private function getStderrHandle()
	{
		if ($this->stderrHandle === null) {
			$target = $this->stderr ?? $this->detectStderr();
			$this->stderrHandle = $target ? (@fopen($target, 'a') ?: false) : false;
		}
		return $this->stderrHandle;
	}

	/**
	 * Docker logs are the output of the main process of the container: PHP-FPM collects the stderr of its workers
	 * (catch_workers_output), supervisord the output of its programs (stdout_logfile=/dev/stdout). A command run
	 * by cron through `docker exec` (parent PID 0) has the stderr of cron - the lines would end up in the cron
	 * output and its e-mails. PHP cannot open /proc/1/fd/2 (it resolves the link to "pipe:[...]").
	 */
	private function detectStderr(): ?string
	{
		if (Debugger::$productionMode !== true) {
			return null;
		} elseif (PHP_SAPI === 'fpm-fcgi') {
			return 'php://stderr';
		} elseif (PHP_SAPI === 'cli' && (getmypid() === 1 || self::getParentPid() === 1)) {
			return 'php://stderr';
		}
		return null;
	}

	private static function getParentPid(): ?int
	{
		if (function_exists('posix_getppid')) {
			return posix_getppid();
		}
		$stat = @file_get_contents('/proc/self/stat');
		return $stat && preg_match('~\) \S (\d+)~', $stat, $m) ? (int) $m[1] : null;
	}

	private function getErrorType($message, string $text): string
	{
		if ($message instanceof \ErrorException) {
			return Helpers::errorTypeToString($message->getSeverity());
		} elseif ($message instanceof \Throwable) {
			return get_class($message);
		}
		// a PHP warning, notice or deprecation not escalated by Debugger::$logSeverity comes as a string
		return preg_match('~^PHP ([A-Z][A-Za-z ]*?): ~', $text, $m) ? $m[1] : 'message';
	}

	private function sanitizeString($string): string
	{
		return preg_replace($this->errorMessageSanitizeRegex, '', $string);
	}
}
