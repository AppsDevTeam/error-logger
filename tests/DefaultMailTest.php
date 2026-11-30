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
}
