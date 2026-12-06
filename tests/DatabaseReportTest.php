<?php

namespace ADT\ErrorLogger\Tests;

use ADT\ErrorLogger;
use Nette\Bridges\DatabaseTracy\ConnectionPanel;
use Nette\Database\Connection;
use Nette\Database\DriverException;
use Nette\Database\Explorer;
use Nette\Database\Structure;
use Nette\Caching\Storages\DevNullStorage;
use Nette\Database\Conventions\DiscoveredConventions;
use PHPUnit\Framework\TestCase;
use Tracy\BlueScreen;

final class DatabaseReportTest extends TestCase
{
	private string $dir;

	private string $ignoreArgs;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/error-logger-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
		$this->ignoreArgs = (string) ini_set('zend.exception_ignore_args', '0');
	}

	protected function tearDown(): void
	{
		ini_set('zend.exception_ignore_args', $this->ignoreArgs);
		foreach (glob($this->dir . '/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->dir);
	}

	/**
	 * A failed INSERT of a lead put the name, e-mail and phone into the SQL panel, the dump of the exception and
	 * the call arguments of the report - positional values the name-keyed scrubber never matches.
	 */
	public function testValuesOfFailedQueryAreNotInReport(): void
	{
		// built at runtime, the values must not be in any source shown by the report
		$phone = '+420' . 'SYNTH' . '777';
		$email = 'synth' . '@example.invalid';

		$connection = new Connection('sqlite::memory:');
		$connection->query('CREATE TABLE lead (id INTEGER PRIMARY KEY, phone TEXT, email TEXT UNIQUE)');
		$structure = new Structure($connection, new DevNullStorage());
		$explorer = new Explorer($connection, $structure, new DiscoveredConventions($structure), new DevNullStorage());
		$blueScreen = new BlueScreen();
		ConnectionPanel::initialize($connection, false, '', false, null, $blueScreen);

		$explorer->table('lead')->insert(['phone' => '+420000', 'email' => $email]);
		try {
			$explorer->table('lead')->insert(['phone' => $phone, 'email' => $email]);
			$this->fail('The INSERT did not fail.');
		} catch (DriverException $e) {
		}

		$attachments = [];
		$logger = new ErrorLogger($this->dir, 'errors@example.com', $blueScreen);
		$logger->mailer = function ($message, string $to, ?string $exceptionFile, ?string $exceptionMdFile) use (&$attachments): void {
			$attachments = [(string) file_get_contents((string) $exceptionFile), $exceptionMdFile === null ? null : (string) file_get_contents($exceptionMdFile)];
		};
		$logger->log($e, ErrorLogger::EXCEPTION);

		$this->assertCount(2, $attachments);
		[$html, $markdown] = $attachments;
		// the SQL panel and the SQL in the call arguments stay
		$this->assertMatchesRegularExpression('~class="tracy-toggle">SQL</a>.*INSERT INTO</strong> \[lead\]~s', $html);
		// Tracy < 2.12 writes no markdown report (BlueScreen::renderAgent), the HTML one is checked alone
		if (method_exists(BlueScreen::class, 'renderAgent')) {
			$this->assertStringContainsString('INSERT INTO', (string) $markdown);
		} else {
			$this->assertNull($markdown);
		}
		foreach (array_filter([$html, $markdown]) as $report) {
			$this->assertStringNotContainsString($phone, $report);
			$this->assertStringNotContainsString($email, $report);
		}
		$this->assertSame(['+420' . 'SYNTH' . '777', $email], array_values($e->params));
	}
}
