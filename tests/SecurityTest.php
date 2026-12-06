<?php

namespace ADT\ErrorLogger\Tests;

use ADT\ErrorLogger;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tracy\Debugger;

final class SecurityTest extends TestCase
{
	private string $dir;

	private string $stderr;

	/** @var array<string, mixed> */
	private array $server;

	private int $mails = 0;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/error-logger-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
		$this->stderr = $this->dir . '/stderr';
		$this->server = $_SERVER;
		$_SERVER['REMOTE_ADDR'] = '203.0.113.7';
	}

	protected function tearDown(): void
	{
		$_SERVER = $this->server;
		foreach (glob($this->dir . '/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->dir);
	}

	public function testJsonLine(): void
	{
		$this->createLogger()->logSecurity('api.auth_failed', ['partner' => 42, 'reason' => 'unknown secret']);

		$line = $this->readLines()[0];
		$this->assertSame('adt/error-logger', $line['logger']);
		$this->assertSame('security', $line['level']);
		$this->assertSame('api.auth_failed', $line['event']);
		$this->assertSame('203.0.113.7', $line['ip']);
		// the scrubbed URL of a web request: MarkdownReportTest (Tracy gives the URL outside CLI only)
		$this->assertStringStartsWith('CLI (PID: ', $line['source']);
		$this->assertSame(['partner' => 42, 'reason' => 'unknown secret'], $line['context']);
		$this->assertEqualsWithDelta(time(), strtotime($line['time']), 5);
	}

	/**
	 * @return array<string, array{string, mixed, mixed}>
	 */
	public static function contextValues(): array
	{
		return [
			'identifier' => ['partner', 42, 42],
			'boolean' => ['captcha', true, true],
			'null' => ['branch', null, null],
			'e-mail' => ['email', 'jane@example.com', '*****'],
			'phone' => ['customerPhone', '+420777123456', '*****'],
			'secret' => ['api_key', 'abc', '*****'],
			'ip in the context' => ['ip', '198.51.100.1', '*****'],
			'name added by the project' => ['name', 'Jane Doe', '*****'],
			'count of an event' => ['email_count', 3, 3],
			'line break' => ['referrer', "https://a.example/\nfake line", 'https://a.example/fake line'],
			'bidi override and zero width' => ['web', "evil\u{202E}txt\u{200B}.com", 'eviltxt.com'],
			'invalid utf-8' => ['web', "a\xC3b", 'a?b'],
			'long value' => ['url', str_repeat('x', 500), str_repeat('x', 200)],
			'multibyte value is not cut in a character' => ['url', str_repeat('ž', 150), str_repeat('ž', 100)],
			'array' => ['values', ['email' => 'jane@example.com'], '(array)'],
			'object' => ['date', new \DateTimeImmutable(), '(DateTimeImmutable)'],
			'infinite number' => ['ratio', INF, 'INF'],
		];
	}

	/**
	 * @dataProvider contextValues
	 * @param mixed $value
	 * @param mixed $expected
	 */
	#[DataProvider('contextValues')]
	public function testContext(string $key, $value, $expected): void
	{
		$logger = $this->createLogger();
		$logger->sensitiveKeys = '~pass|secret|token|^name$~i';

		$logger->logSecurity('form.captcha', [$key => $value]);

		$this->assertSame($expected, $this->readLines()[0]['context'][$key]);
	}

	public function testEventAndKeysCannotBreakTheLine(): void
	{
		$this->createLogger()->logSecurity("form.ban\nfake", ["web id\n" => 1]);

		$line = $this->readLines()[0];
		$this->assertSame('form.ban_fake', $line['event']);
		$this->assertSame(['web_id_' => 1], $line['context']);
		$this->assertSame(1, substr_count((string) file_get_contents($this->dir . '/security.log'), "\n"));
	}

	/** Every attempt counts for the detection of an attack, the e-mails are for errors */
	public function testNeverEmailedRegardlessOfEmailLimits(): void
	{
		$logger = $this->createLogger();
		$logger->maxEmailsPerDay = 1;

		for ($i = 0; $i < 30; $i++) {
			$logger->logSecurity('api.auth_failed', ['attempt' => $i]);
		}

		$this->assertCount(30, $this->readLines());
		$this->assertSame(0, $this->mails);
		$this->assertFileDoesNotExist($this->dir . '/error-logger-emails.json');
		$log = file($this->dir . '/security.log', FILE_IGNORE_NEW_LINES) ?: [];
		$this->assertCount(30, $log);
		$this->assertStringContainsString('api.auth_failed {"ip":"203.0.113.7","attempt":29}', $log[29]);
	}

	public function testLongContextFitsTheLimitOfFpm(): void
	{
		$context = [];
		for ($i = 0; $i < 30; $i++) {
			$context['field' . $i] = str_repeat('"', 200);
		}

		$this->createLogger()->logSecurity('form.css_rejected', $context);

		$raw = rtrim((string) file_get_contents($this->stderr), "\n");
		$this->assertLessThan(1000, strlen($raw));
		$line = $this->readLines()[0];
		$this->assertSame('form.css_rejected', $line['event']);
		$this->assertArrayHasKey('field0', $line['context']);
	}

	/** Without a collector the local trail stays */
	public function testStderrDisabled(): void
	{
		$logger = $this->createLogger();
		$logger->stderr = false;

		$logger->logSecurity('form.ban');

		$this->assertFileDoesNotExist($this->stderr);
		$this->assertStringContainsString('form.ban {"ip":"203.0.113.7"}', (string) file_get_contents($this->dir . '/security.log'));
	}

	public function testStaticCallUsesTheInstalledLogger(): void
	{
		$previous = Debugger::getLogger();
		$logger = $this->createLogger();
		Debugger::setLogger($logger);
		try {
			ErrorLogger::security('api.acl_denied', ['resource' => 'lead']);
		} finally {
			Debugger::setLogger($previous);
		}

		$this->assertSame(['resource' => 'lead'], $this->readLines()[0]['context']);
	}

	private function createLogger(): ErrorLogger
	{
		$logger = new ErrorLogger($this->dir, 'errors@example.com');
		$logger->emailSnooze = '1 day';
		$logger->stderr = $this->stderr;
		$logger->mailer = function (): void {
			$this->mails++;
		};
		return $logger;
	}

	/** @return list<array<string, mixed>> */
	private function readLines(): array
	{
		$raw = (string) @file_get_contents($this->stderr);
		return array_map(function (string $line): array {
			return json_decode($line, true, 512, JSON_THROW_ON_ERROR);
		}, $raw === '' ? [] : explode("\n", rtrim($raw, "\n")));
	}
}
