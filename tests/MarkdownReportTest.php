<?php

namespace ADT\ErrorLogger\Tests;

use PHPUnit\Framework\TestCase;
use Tracy\BlueScreen;

final class MarkdownReportTest extends TestCase
{
	private string $dir;

	/** @var resource|null */
	private $server;

	protected function setUp(): void
	{
		$this->dir = sys_get_temp_dir() . '/error-logger-' . bin2hex(random_bytes(4));
		mkdir($this->dir);
	}

	protected function tearDown(): void
	{
		if ($this->server) {
			proc_terminate($this->server);
			proc_close($this->server);
		}
		foreach (glob($this->dir . '/*') ?: [] as $file) {
			unlink($file);
		}
		rmdir($this->dir);
	}

	/**
	 * Tracy writes the HTTP section of the report only outside CLI, so the request goes through
	 * the built-in web server.
	 */
	public function testSecretsOfWebRequestAreNotInAttachedMarkdown(): void
	{
		// built at runtime, the values must not be in any source shown by the report
		$secret = function (string $name): string {
			return 'sec' . 'ret-' . $name;
		};
		$port = $this->startServer();

		$context = stream_context_create(['http' => ['ignore_errors' => true, 'header' => implode("\r\n", [
			'Cookie: PHPSESSID=' . $secret('session') . '; app-debug=' . $secret('debug-token'),
			'Authorization: Bearer ' . $secret('bearer'),
			'Proxy-Authorization: Basic ' . $secret('proxy'),
			'X-Api-Key: ' . $secret('api-key'),
			'X-Visible: visible-header',
		])]]);
		file_get_contents("http://127.0.0.1:$port/sign-in?token=" . $secret('query') . '&page=visible-page'
			. '&customer_email=' . $secret('email') . '&phoneNationalNumber=' . $secret('phone') . '&lat=' . $secret('lat'), false, $context);

		$attached = (string) @file_get_contents($this->dir . '/attached.md');
		$files = glob($this->dir . '/exception--*.md') ?: [];
		// Tracy < 2.12 writes no markdown report (BlueScreen::renderAgent), the HTML one is checked alone
		if (!method_exists(BlueScreen::class, 'renderAgent')) {
			$this->assertFileDoesNotExist($this->dir . '/attached.md');
			$this->assertCount(0, $files);
		} else {
			$this->assertStringContainsString('## HTTP Request', $attached);
			$this->assertStringContainsString('signIn', $attached);
			$this->assertStringContainsString('visible-user', $attached);
			$this->assertStringContainsString('visible-header', $attached);
			$this->assertStringContainsString('page=visible-page', $attached);

			$this->assertCount(1, $files);
			foreach ([$attached, (string) file_get_contents($files[0])] as $markdown) {
				$this->assertStringNotContainsString($secret(''), $markdown);
			}
		}
		$files = glob($this->dir . '/exception--*.html') ?: [];
		$this->assertCount(1, $files);
		$html = (string) file_get_contents($files[0]);
		$this->assertStringContainsString('visible-user', $html);
		// the headers are dumped (otherwise the checks below would pass for nothing)
		$this->assertStringContainsString('visible-header', $html);
		// the Environment section with phpinfo() and ini directives (sendmail_path with a key) is left out
		$this->assertStringNotContainsString('visible-env', $html);
		// request headers, cookies, $_GET, call arguments and the ini values, with the default scrubber of Tracy
		$this->assertStringNotContainsString($secret(''), $html);
		foreach (glob($this->dir . '/*.log') ?: [] as $file) {
			$this->assertStringNotContainsString($secret('query'), (string) file_get_contents($file), basename($file));
		}
		foreach (['email', 'phone', 'lat'] as $personal) {
			foreach (glob($this->dir . '/exception--*') ?: [] as $file) {
				$this->assertStringNotContainsString($secret($personal), (string) file_get_contents($file), basename($file));
			}
			$this->assertStringNotContainsString($secret($personal), $attached);
		}
		$this->assertSame('yes', @file_get_contents($this->dir . '/trace-restored'));

		$lines = array_map('json_decode', file($this->dir . '/stderr', FILE_IGNORE_NEW_LINES) ?: []);
		$security = end($lines);
		$this->assertSame('auth.sign_in_failed', $security->event);
		$this->assertSame('127.0.0.1', $security->ip);
		$this->assertSame("http://127.0.0.1:$port/sign-in?token=*****&page=visible-page&customer_email=*****&phoneNationalNumber=*****&lat=*****", $security->source);
		$this->assertSame('visible-user', $security->context->user);
		$this->assertSame('*****', $security->context->password);
		foreach (['stderr', 'security.log'] as $file) {
			$this->assertStringNotContainsString($secret(''), (string) file_get_contents($this->dir . '/' . $file), $file);
		}
		$this->assertStringContainsString('auth.sign_in_failed {"ip":"127.0.0.1","user":"visible-user","password":"*****"}', (string) file_get_contents($this->dir . '/security.log'));
	}

	private function startServer(): int
	{
		$socket = stream_socket_server('tcp://127.0.0.1:0');
		$name = (string) stream_socket_get_name($socket, false);
		$port = (int) substr($name, strrpos($name, ':') + 1);
		fclose($socket);

		$this->server = proc_open(
			[
				PHP_BINARY,
				'-d', 'zend.exception_ignore_args=0',
				// the mail API key on the command line of the sendmail wrapper of the Docker image, shown by phpinfo()
				'-d', 'sendmail_path=sendmail --key sec' . 'ret-ini-key',
				'-S', "127.0.0.1:$port",
				__DIR__ . '/fixtures/web.php',
			],
			[1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
			$pipes,
			null,
			[
				'ERROR_LOGGER_TEST_DIR' => $this->dir,
				'ERROR_LOGGER_VISIBLE' => 'visible-env',
				// secrets of the environment (env_file of the container), built at runtime like the others
				'MAILAPI_KEY' => 'sec' . 'ret-env-key',
				'APP_DB_PASSWORD' => 'sec' . 'ret-env-password',
				'GOSMS_CLIENT_SECRET' => 'sec' . 'ret-env-secret',
				'DATABASE_DSN' => 'mysql://user:' . 'sec' . 'ret-env-dsn@db/app',
			] + getenv()
		);

		for ($i = 0; $i < 50; $i++) {
			if ($connection = @fsockopen('127.0.0.1', $port)) {
				fclose($connection);
				return $port;
			}
			usleep(100000);
		}
		$this->fail('The built-in web server did not start.');
	}
}
