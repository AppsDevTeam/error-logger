<?php

namespace ADT;

/**
 * Whether a name (request parameter, header, call argument, dumped key) holds a secret or personal data.
 * The same rules as the anonymized database export (db-export.py of server-management-scripts) - change both:
 * compared without separators and case (first_name, firstName, FIRSTNAME), short words only as a whole word
 * of the name (key yes, keyword no; ip yes, zip no).
 */
final class SensitiveName
{
	private const SECURITY_SUBSTRINGS = [
		'password', 'passwd', 'passphrase', 'secret', 'salt', 'hash',
		'token', 'apikey', 'privatekey', 'accesskey', 'secretkey', 'signingkey',
		'encryptionkey', 'totp', 'mfa', '2fa', 'recoverycode', 'backupcode',
		'cvv', 'cvc',
	];

	private const SECURITY_WORDS = ['key', 'pwd', 'pin', 'otp', 'iv', 'nonce', 'seed'];

	private const PERSONAL_SUBSTRINGS = [
		'firstname', 'lastname', 'familyname', 'middlename', 'maidenname',
		'givenname', 'surname', 'fullname', 'displayname', 'nickname',
		'birth', 'email', 'phone', 'mobile', 'telephone', 'fax',
		'address', 'street', 'zipcode', 'postcode', 'postalcode',
		'passport', 'idcard', 'idnumber', 'nationalid', 'personalid',
		'personalnumber', 'taxid', 'vatid', 'iban', 'swift',
		'bankaccount', 'accountnumber', 'cardnumber', 'cardholder',
		'useragent', 'ipaddr', 'latitude', 'longitude', 'geolocation',
	];

	private const PERSONAL_WORDS = ['city', 'zip', 'ssn', 'bic', 'ip', 'tel', 'lat', 'lng', 'lon', 'gps'];

	/** a flag or the time/count of an event around the data is not the data (email_verified, password_changed_at) */
	private const KEEP_PREFIX_WORDS = ['is', 'has', 'can', 'should', 'allow', 'use'];

	private const KEEP_SUFFIX_WORDS = [
		'at', 'on', 'count', 'enabled', 'disabled', 'verified', 'confirmed', 'valid',
		'expires', 'expiration', 'expire', 'length', 'type', 'changed', 'updated',
		'created', 'sent', 'required', 'reset', 'failures', 'attempts',
	];

	/**
	 * @param mixed $value the export decides the exceptions by the column type, here by the value: a boolean is kept,
	 *                     a number or a date only under a name of an event (password_changed_at), a text never
	 */
	public static function isSensitive(string $name, $value = null): bool
	{
		$words = self::words($name);
		$squashed = implode('', $words);
		$hits = [];
		foreach ([self::SECURITY_SUBSTRINGS, self::PERSONAL_SUBSTRINGS] as $substrings) {
			foreach ($substrings as $substring) {
				if (strpos($squashed, $substring) !== false) {
					$hits[] = $substring;
				}
			}
		}
		foreach ([self::SECURITY_WORDS, self::PERSONAL_WORDS] as $wholeWords) {
			$hits = array_merge($hits, array_intersect($wholeWords, $words));
		}

		if (!$hits) {
			return false;
		}
		if (in_array('birth', $hits, true)) {
			return true;
		}
		if (is_bool($value)) {
			return false;
		}
		if ((is_int($value) || is_float($value) || $value instanceof \DateTimeInterface) && count($words) > 1
			&& (in_array($words[0], self::KEEP_PREFIX_WORDS, true) || in_array(end($words), self::KEEP_SUFFIX_WORDS, true))
		) {
			return false;
		}
		return true;
	}

	/**
	 * @return list<string> user_firstName -> [user, first, name]
	 */
	private static function words(string $name): array
	{
		$name = (string) preg_replace('/([a-z0-9])([A-Z])/', '$1_$2', $name);
		return array_values(array_filter(preg_split('/[^a-z0-9]+/', strtolower($name)) ?: [], 'strlen'));
	}
}
