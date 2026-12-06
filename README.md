ErrorLogger
===========

Sends more info about the error than [Tracy\Logger](https://github.com/nette/tracy). Moreover, it can send multiple errors not only the first.

Installation
------------

````bash
composer require adt/error-logger
````

Place this to your bootstrap.php after calling `$configurator->enableDebugger()`:

````php
$logger = \ADT\ErrorLogger::install(
	$email = 'errors@example.com', 
	$maxEmailsPerDay = 100, 
	$maxEmailsPerRequest = 10, 
	$includeExceptionFile = true,
	$errorMessageSanitizeRegex = '~\d|(/[^\s]*)|(\w+://)~', // removes all numbers, absolut paths and protocols
	$emailSnooze = '1 day'
);
if (!\Tracy\Debugger::$productionMode) {
	// Do not send emails
	$logger->mailer = null;
}
````

E-mail
------

The text of the default e-mail is the error message, the time of the error and the URL (or the CLI command):

````
<Error message>

time: <Exact time in Y-m-d H:i:s P format>
source: <Source URL>
````

The time is taken when the error is logged (in the timezone of the application), so an e-mail stuck in a mail queue
still says when the error happened. A custom `$logger->mailer` builds its own e-mail.

E-mail limits
-------------

- **Duplicates:** a message whose text without digits, paths and protocols (`$errorMessageSanitizeRegex`) was e-mailed
  within `$emailSnooze` is not e-mailed again.
- **Per place:** at most `$maxEmailsPerOriginPerDay` (10) e-mails a day about errors from the same place - the same
  exception class and stack trace, or the same stack of the `Debugger::log()` call for a message. A message carrying
  text from the request (a URL, a referrer) is a new error for the duplicate check every time, so without it anonymous
  requests could use up the daily limit and the real errors of the day would not be e-mailed.
  For an exception the place is its whole stack, so different errors are different places. For a message it is the
  stack of the logger call only: a central `Debugger::log($text, ILogger::ERROR)` (the loop of a worker, a cron
  dispatcher) is one place and sends at most 10 e-mails a day whatever it logs - raise the limit for such a project
  or log exceptions instead of texts.
- **Per day:** at most `$maxEmailsPerDay` (100) e-mails a day; the first error over it sends one e-mail saying that the
  limit was reached, with the first line of that error, the next errors of the day are only written to the log.
- **Per request:** at most `$maxEmailsPerRequest` (10).

The counters live in `error-logger-emails.json` in the log directory (under a lock, with hashes of the e-mailed
messages only, so it stays a few kB). The `error-snooze.log` and `max-emails-per-day.log` of older versions are
deleted.

````php
$logger->maxEmailsPerOriginPerDay = 3;
````

Log line for a collector
------------------------

Every logged `warning`, `error`, `exception` and `critical` (`$stderrLevels`) is written as one JSON line to stderr,
before the e-mail limits apply, so a log collector (docker logs -> Loki) sees every occurrence and can count the trend
of an error. Tracy in production logs PHP warnings, notices and deprecations as `error`.

````json
{"logger":"adt/error-logger","level":"exception","type":"RuntimeException","fingerprint":"951f57540dc8","origin":"a5b53fe43192","source":"https://example.com/orders?token=*****","report":"exception--2026-12-06--14-15--1e8869eca8.html","message":"RuntimeException: Order 42 failed in /app/Order.php:9"}
````

- `type` - the exception class, or the PHP error type (`Warning`, `Deprecated` ...), `message` for a logged text,
- `fingerprint` - the key of the e-mail duplicate check (the message without digits, paths and protocols),
  the same error has the same one across requests and releases,
- `origin` - the place in the code (the stack trace, see E-mail limits),
- `source` - the URL with secrets of the query string scrubbed, or the CLI command,
- `report` - the HTML report in the log directory, for an exception,
- `message` - the first line of the error (`caused by` chain included); the line is cut to `$maxStderrLineLength`
  (1000 bytes), PHP-FPM splits longer lines of its workers (`log_limit`).

The message is not scrubbed, like in the log file and the e-mail.

By default the lines are written in production mode only, and only where stderr is docker logs: under PHP-FPM
(the image needs `catch_workers_output = yes`, `appsdevteam/php` has it), in CLI as the main process of the container
or its child (a worker under supervisord with `stdout_logfile=/dev/stdout`). A command run by cron through
`docker exec` writes nothing: its stderr goes to cron, the line would end up in the cron output and its e-mails.

````php
$logger->stderr = false;                  // off
$logger->stderr = 'php://stderr';         // always to stderr
$logger->stderrLevels = [ILogger::ERROR, ILogger::EXCEPTION, ILogger::CRITICAL];
````

Security events
---------------

A failed login, a rejected API key, a captcha or a ban is not an error, but the trend of such events shows an attack.
`ErrorLogger::security()` records one with the installed logger, from anywhere in the project:

````php
use ADT\ErrorLogger;

ErrorLogger::security('api.auth_failed', ['partner' => $partnerId, 'reason' => 'unknown secret']);
ErrorLogger::security('form.ban', ['partner' => $partnerId, 'leads' => $count]);
````

It writes one JSON line to stderr under the same conditions as the error lines (production mode, only where stderr is
docker logs, `$logger->stderr`; `$stderrLevels` do not apply):

````json
{"logger":"adt/error-logger","level":"security","event":"api.auth_failed","time":"2026-12-06T14:15:00+01:00","ip":"203.0.113.7","source":"https://example.com/api/lead?secret=*****","context":{"partner":42,"reason":"unknown secret"}}
````

- `level` - always `security` (the error lines have `warning`, `error`, `exception`, `critical`),
- `event` - the name of the event, characters other than letters, digits, `_ . : -` replaced by `_`, at most 64 bytes,
- `time` - ISO 8601 in the timezone of the application,
- `ip` - `REMOTE_ADDR` (behind a proxy the address nginx sets with `real_ip`), on purpose despite being personal data:
  the events are kept for the security of the application and without the address they show no attacker,
- `source` - the URL with secrets and personal data of the query string scrubbed, or the CLI command,
- `context` - the context:
  - a value whose name is a secret or personal data (`ADT\SensitiveName`, see below) or matches `$sensitiveKeys` is
    replaced by `*****` - the same names as in the reports, also `ip` or `email` of the context,
  - a string loses control characters, line breaks, bidi and zero-width characters (invalid UTF-8 becomes `?`) and is
    cut to `$maxSecurityValueLength` (200) bytes, an integer, a float, a boolean and null stay as they are,
  - an array or an object is replaced by `(array)` / `(ClassName)`,
  - a line over `$maxStderrLineLength` gets shorter values first, then loses the last fields of the context.

Pass identifiers (a partner, a reason, a count), not the submitted values. The same event is also appended to
`security.log` of the log directory (rotated like the other logs), so a project without a log collector, the debug
mode and a cron command keep a local trail:

````
[2026-12-06 14-15-00] api.auth_failed {"ip":"203.0.113.7","partner":42,"reason":"unknown secret"}  @  https://example.com/api/lead?secret=*****
````

A security event is never e-mailed and does not count into the e-mail limits. Rate limiting (blocking an IP after
N failed attempts) is up to the project. Without an installed ErrorLogger `security()` uses a new one on
`Debugger::$logDirectory`; a project holding its logger can call `$logger->logSecurity()`.

Log rotation
------------

Tracy never rotates its logs. Before each write ErrorLogger renames every `*.log` of the log directory bigger than
`$maxLogSize` (10 MB) to `<name>.log-<YYYY-MM-DD-HHMMSS>`, keeps `$maxRotatedLogs` (10) of them per log and deletes
exception snapshots (`exception--*`) older than `$maxExceptionFileAge` (90 days). Logs written by PHP itself into the
same directory are rotated too. No cron needed, it runs under the user of the application.

````php
$logger->maxLogSize = 50 * 1024 * 1024;
````


Markdown exception report
-------------------------

Recent Tracy writes next to every `exception--*.html` a Markdown twin `exception--*.md`, which ErrorLogger attaches
to the e-mail. Tracy prints the request headers in it raw and dumps call arguments without passing their names, so the
scrubber of the BlueScreen (keyed by name) does not apply there. ErrorLogger therefore writes the `.md` itself before Tracy does
(and rewrites an older one before attaching it); with a Tracy without it nothing changes:

- request headers, query parameters, call arguments and dumped keys whose name is a secret or personal data (see below),
  matches `$sensitiveKeys`, the BlueScreen `scrubber` or `keysToHide` are replaced by `*****`,
- call arguments without a name (variadic, closures) are always replaced, frames, files and lines stay.

The same check applies to the HTML report (`exception--*.html`, attached to the e-mail) while the exception is logged:
ErrorLogger wraps the BlueScreen `scrubber` for the time of logging, so the environment in `$_SERVER` (`MAILAPI_KEY`,
`DB_PASSWORD`, `*_SECRET` from the `env_file` of the container), request headers, cookies, `$_GET` and call arguments
matching `$sensitiveKeys` are hidden too, without any configuration in the project. The Environment section
(`$_SERVER`, constants, ini directives and `phpinfo()`) is left out of the logged report altogether: ini values have
no key the scrubber could match, e.g. `sendmail_path = sendmail --key <mail API key>` of a Docker image. The BlueScreen
shown in the browser in debug mode stays as it is. The exception message itself is never scrubbed.

Values of a failed database query (names, e-mails, phones of a form) are positional, so no key name hides them.
While an exception is logged, ErrorLogger therefore replaces by `*****`:

- `params` of a `PDOException` that has them (`Nette\Database\DriverException`), which the SQL panel of Nette Database
  substitutes into the SQL and the report dumps with the exception - the SQL itself with the placeholders stays,
- call arguments of `PDO`, `PDOStatement` and of classes of `Nette\Database`, `Dibi` and `Doctrine\DBAL`
  (`bindValue()`, `insert($data)` ...), except a string argument named `sql`, `query`, `queryString` or `statement`.

The original values are put back after logging. A value the database puts into its error message
(`Duplicate entry 'jane@example.com' for key 'email'`) stays, like any exception message.

Secrets and personal data are recognized by name (`ADT\SensitiveName`) with the same rules as the anonymized database
export (`db-export.py` of server-management-scripts) - change both together:

- the name is compared without separators and case (`first_name`, `firstName`, `FIRSTNAME`) and hides its value when it
  contains a secret (`password`, `secret`, `salt`, `hash`, `token`, `apikey`, `privatekey`, `totp`, `cvv` ...) or personal
  data (`firstname`, `lastname`, `surname`, `fullname`, `email`, `phone`, `mobile`, `address`, `street`, `zipcode`, `birth`,
  `passport`, `iban`, `cardnumber`, `useragent`, `latitude` ...),
- short words only as a whole word of the name: `key`, `pwd`, `pin`, `otp`, `iv`, `nonce`, `seed`, `city`, `zip`, `ssn`,
  `bic`, `ip`, `tel`, `lat`, `lng`, `lon`, `gps` (`ip` yes, `zipper` no),
- a boolean stays (`email_verified`), a number or a date stays under a name of an event (`password_changed_at`,
  `token_count`, `is_phone_confirmed`), a text never; a birth date is hidden always.

A plain `name` or `note` is not hidden (a product, a note of an order) - a project whose form uses them for a person
adds them to `$sensitiveKeys`:

````php
$logger->sensitiveKeys = '~pass|secret|token|^(name|note)$~i';
````

Tests: `composer install && vendor/bin/phpunit` (runs a request through the PHP built-in web server).
