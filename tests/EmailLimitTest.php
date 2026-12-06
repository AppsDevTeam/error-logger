<?php

namespace ADT\ErrorLogger\Tests;

use ADT\ErrorLogger;
use PHPUnit\Framework\TestCase;

final class EmailLimitTest extends TestCase
{
	private string $dir;

	/** @var list<string> */
	private array $sent = [];

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/error-logger-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
	}

	protected function tearDown(): void
	{
		foreach (glob($this->dir . '/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->dir);
	}

	/**
	 * Anonymous requests logging an ERROR with text from the URL used up the daily limit, so the real errors
	 * of the day were not e-mailed, and every one of them added a line to error-snooze.log.
	 */
	public function testFloodFromOnePlaceDoesNotHideOtherErrors(): void
	{
		$logger = $this->createLogger();
		$logger->maxEmailsPerRequest = PHP_INT_MAX;

		for ($i = 0; $i < 300; $i++) {
			$logger->log("Unknown branch\nReferer: evil-" . $this->word($i) . "\n", ErrorLogger::ERROR);
		}
		$this->assertCount(10, $this->sent);

		$logger->log('PDOException: Connection refused', ErrorLogger::ERROR);
		$this->assertSame('PDOException: Connection refused', end($this->sent));

		$this->assertFileDoesNotExist($this->dir . '/error-snooze.log');
		$this->assertLessThan(2048, filesize($this->dir . '/error-logger-emails.json'));
	}

	public function testOneLimitEmailPerDay(): void
	{
		$logger = $this->createLogger();
		$logger->maxEmailsPerRequest = PHP_INT_MAX;
		$logger->maxEmailsPerOriginPerDay = PHP_INT_MAX;
		$logger->maxEmailsPerDay = 5;

		for ($i = 0; $i < 300; $i++) {
			$logger->log('Error ' . $this->word($i), ErrorLogger::ERROR);
		}
		$this->assertCount(6, $this->sent);
		$this->assertStringContainsString('limit of 5 e-mails per day was reached', $this->sent[5]);
		$this->assertStringContainsString('The first error over the limit: Error ' . $this->word(5), $this->sent[5]);
		$this->assertLessThan(1024, filesize($this->dir . '/error-logger-emails.json'));

		// the next day starts with an empty limit, the e-mailed messages stay snoozed
		$file = $this->dir . '/error-logger-emails.json';
		$state = json_decode((string) file_get_contents($file), true);
		$state['day'] = date('Y-m-d', strtotime('-1 day'));
		file_put_contents($file, json_encode($state));

		$logger->log('Error ' . $this->word(0), ErrorLogger::ERROR);
		$logger->log('Error ' . $this->word(299), ErrorLogger::ERROR);
		$this->assertCount(7, $this->sent);
		$this->assertSame('Error ' . $this->word(299), end($this->sent));
	}

	public function testDuplicateIsSnoozed(): void
	{
		$logger = $this->createLogger();

		$logger->log('Order 123 failed in /var/www/releases/1/app/Order.php', ErrorLogger::ERROR);
		$logger->log('Order 456 failed in /var/www/releases/2/app/Order.php', ErrorLogger::ERROR);
		$this->assertCount(1, $this->sent);

		$file = $this->dir . '/error-logger-emails.json';
		$state = json_decode((string) file_get_contents($file), true);
		$state['snoozed'] = array_map(function (int $time): int {
			return $time - 86401;
		}, $state['snoozed']);
		file_put_contents($file, json_encode($state));

		$logger->log('Order 789 failed in /var/www/releases/3/app/Order.php', ErrorLogger::ERROR);
		$this->assertCount(2, $this->sent);
	}

	public function testLegacyBookkeepingIsDeleted(): void
	{
		file_put_contents($this->dir . '/error-snooze.log', str_repeat("line\n", 1000));
		file_put_contents($this->dir . '/max-emails-per-day.log', "line\n");

		$this->createLogger()->log('Error', ErrorLogger::ERROR);

		$this->assertFileDoesNotExist($this->dir . '/error-snooze.log');
		$this->assertFileDoesNotExist($this->dir . '/max-emails-per-day.log');
		$this->assertCount(1, $this->sent);
	}

	private function createLogger(): ErrorLogger
	{
		$logger = new ErrorLogger($this->dir, 'errors@example.com');
		$logger->emailSnooze = '1 day';
		$logger->mailer = function ($message): void {
			$this->sent[] = (string) $message;
		};
		return $logger;
	}

	/** Without digits, the sanitize regex removes them before the duplicate check */
	private function word(int $i): string
	{
		return strtr(base_convert((string) $i, 10, 26), '0123456789', 'qrstuvwxyz');
	}
}
