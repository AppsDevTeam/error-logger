<?php

namespace ADT\ErrorLogger\Tests;

use ADT\ErrorLogger;
use PHPUnit\Framework\TestCase;

final class DefaultMailTest extends TestCase
{
	/**
	 * sendmail (dma) refuses a message with a line over 998 characters with exit code 65, so the error
	 * e-mail of an exception carrying a long URL was never delivered.
	 */
	public function testLongMessageHasNoLineOverRfcLimit(): void
	{
		$url = 'https://api.example.com/orders?select=' . str_repeat('field,', 400);
		$logger = new ErrorLogger(sys_get_temp_dir());

		$mail = $logger->buildDefaultMail('Connection failed for ' . $url);

		foreach (preg_split('~\R~', $mail['body']) as $line) {
			$this->assertLessThanOrEqual(998, strlen($line));
		}
		$this->assertStringContainsString('Content-Transfer-Encoding: quoted-printable', $mail['body']);
		$this->assertStringContainsString($url, quoted_printable_decode($mail['body']));
	}

	/**
	 * An e-mail stuck in a mail queue arrives long after the error, the text says when the error happened.
	 */
	public function testTextContainsTimeOfError(): void
	{
		$logger = new ErrorLogger(sys_get_temp_dir());

		$before = time();
		$mail = $logger->buildDefaultMail('GoPayNotify - Payment not paid.');
		$after = time();

		$text = quoted_printable_decode($mail['body']);
		$this->assertMatchesRegularExpression('~^time: \d{4}-\d\d-\d\d \d\d:\d\d:\d\d [+-]\d\d:\d\d\R+source: ~m', $text);
		preg_match('~^time: (.+)$~m', $text, $m);
		$time = \DateTimeImmutable::createFromFormat('Y-m-d H:i:s P', trim($m[1]))->getTimestamp();
		$this->assertGreaterThanOrEqual($before, $time);
		$this->assertLessThanOrEqual($after, $time);
	}
}
