<?php

namespace ADT\ErrorLogger\Tests;

use ADT\ErrorLogger;
use PHPUnit\Framework\TestCase;

final class StderrTest extends TestCase
{
	private string $dir;

	private string $stderr;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/error-logger-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
		$this->stderr = $this->dir . '/stderr';
	}

	protected function tearDown(): void
	{
		foreach (glob($this->dir . '/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->dir);
	}

	/** The trend of an error needs every occurrence, the e-mails stop at the limits */
	public function testEveryErrorIsWrittenRegardlessOfEmailLimits(): void
	{
		$logger = $this->createLogger();
		$logger->maxEmailsPerDay = 2;

		for ($i = 0; $i < 50; $i++) {
			$logger->log('Order ' . $i . ' failed', ErrorLogger::ERROR);
		}
		$logger->log('Just info', ErrorLogger::INFO);

		$lines = $this->readLines();
		$this->assertCount(50, $lines);
		$this->assertSame('adt/error-logger', $lines[0]['logger']);
		$this->assertSame('error', $lines[0]['level']);
		$this->assertSame('message', $lines[0]['type']);
		$this->assertSame('Order 0 failed', $lines[0]['message']);
		$this->assertNull($lines[0]['report']);
		// numbers left out: the same error for the trend, from the same place
		$this->assertSame($lines[0]['fingerprint'], $lines[49]['fingerprint']);
		$this->assertSame($lines[0]['origin'], $lines[49]['origin']);
	}

	public function testTypeOfPhpErrorsAndExceptions(): void
	{
		$logger = $this->createLogger();

		$logger->log('PHP Deprecated: Creation of dynamic property Foo::$bar in /app/Foo.php:12', ErrorLogger::ERROR);
		$logger->log(new \ErrorException('Undefined variable $x', 0, E_WARNING, __FILE__, __LINE__), ErrorLogger::EXCEPTION);
		$logger->log(new \RuntimeException("Connection refused\nsecond line"), ErrorLogger::EXCEPTION);

		$lines = $this->readLines();
		$this->assertSame('Deprecated', $lines[0]['type']);
		$this->assertSame('Warning', $lines[1]['type']);
		$this->assertSame('RuntimeException', $lines[2]['type']);
		$this->assertStringStartsWith('RuntimeException: Connection refused second line in ', $lines[2]['message']);
		$this->assertStringStartsWith('exception--', $lines[2]['report']);
		$this->assertFileExists($this->dir . '/' . $lines[2]['report']);
		$this->assertNotSame($lines[1]['origin'], $lines[2]['origin']);
	}

	public function testLongLineFitsTheLimitOfFpm(): void
	{
		$logger = $this->createLogger();

		$logger->log(str_repeat('"žluťoučký kůň" ', 500), ErrorLogger::ERROR);
		$logger->log(str_repeat("\x01", 2000), ErrorLogger::ERROR);

		$raw = (string) file_get_contents($this->stderr);
		foreach (explode("\n", rtrim($raw, "\n")) as $line) {
			$this->assertLessThan(1000, strlen($line));
		}
		$lines = $this->readLines();
		$this->assertStringStartsWith('"žluťoučký kůň" "žluťoučký', $lines[0]['message']);
		$this->assertNotSame('', $lines[1]['message']);
	}

	public function testDisabled(): void
	{
		$logger = $this->createLogger();
		$logger->stderr = false;

		$logger->log('Error', ErrorLogger::ERROR);

		$this->assertFileDoesNotExist($this->stderr);
	}

	private function createLogger(): ErrorLogger
	{
		$logger = new ErrorLogger($this->dir, 'errors@example.com');
		$logger->emailSnooze = '1 day';
		$logger->stderr = $this->stderr;
		$logger->mailer = function (): void {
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
