<?php

namespace ADT\ErrorLogger\Tests;

use ADT\SensitiveName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The same rules as the anonymized database export (db-export.py of server-management-scripts).
 */
final class SensitiveNameTest extends TestCase
{
	/**
	 * @return array<string, array{string, mixed, bool}>
	 */
	public static function names(): array
	{
		return [
			'snake case' => ['first_name', 'Jan', true],
			'camel case' => ['firstName', 'Jan', true],
			'upper case' => ['FIRSTNAME', 'Jan', true],
			'part of a longer name' => ['customer_email', 'a@b.cz', true],
			'phone of a form control' => ['phoneNationalNumber', '777123456', true],
			'secret' => ['client_secret', 'x', true],
			'short word on its own' => ['ip', '1.2.3.4', true],
			'short word in a name' => ['api_key', 'x', true],
			'short word only inside a word' => ['zipper', 'x', false],
			'city inside capacity' => ['capacity', 10, false],
			'keyword' => ['keyword', 'x', false],
			'plain name is left to the project' => ['name', 'Product', false],
			'boolean flag' => ['email_verified', true, false],
			'time of an event' => ['password_changed_at', new \DateTimeImmutable(), false],
			'count of an event' => ['token_count', 3, false],
			'text under a name of an event' => ['password_reset', 'reset-token', true],
			'birth date always' => ['birth_date', new \DateTimeImmutable(), true],
			'unrelated' => ['page', 'visible', false],
		];
	}

	/**
	 * @dataProvider names
	 * @param mixed $value
	 */
	#[DataProvider('names')]
	public function testSensitive(string $name, $value, bool $sensitive): void
	{
		$this->assertSame($sensitive, SensitiveName::isSensitive($name, $value));
	}
}
