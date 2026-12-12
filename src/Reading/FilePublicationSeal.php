<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Authentication of the ORIGINAL atomic publication, independent of the
 * identity expected by a later renderer. A valid seal is not permission to
 * replay: the serving path must separately check current visibility,
 * revocation, request/profile, generation, expiry and subject identity.
 *
 * The v1 wire format is unchanged. Never re-seal an existing entry.
 */
final class FilePublicationSeal {
	private const VERSION = 1;
	private const DOMAIN = 'Wikidebates-parent-file-retention-v1';

	public static function create(array $entry, string $kind, string $wiki,
		string $page, string $variant, mixed $secret): ?array {
		if (array_key_exists('retention', $entry)) {
			return null;
		}
		$mac = self::mac($entry, $kind, $wiki, $page, $variant, $secret);
		return $mac === null ? null : ['version' => self::VERSION, 'mac' => $mac];
	}

	public static function verifies(array $entry, string $kind, string $wiki,
		string $page, string $variant, mixed $secret): bool {
		$seal = $entry['retention'] ?? null;
		if (!is_array($seal) || count($seal) !== 2 ||
			($seal['version'] ?? null) !== self::VERSION ||
			!is_string($seal['mac'] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $seal['mac'])) {
			return false;
		}
		$mac = self::mac($entry, $kind, $wiki, $page, $variant, $secret);
		return $mac !== null && hash_equals($mac, $seal['mac']);
	}

	private static function mac(array $entry, string $kind, string $wiki,
		string $page, string $variant, mixed $secret): ?string {
		if (!is_string($secret) || strlen($secret) < 32 ||
			!in_array($kind, ['html', 'reading'], true) || $wiki === '' || $page === '' || $variant === '' ||
			!is_string($entry['body'] ?? null) || !is_int($entry['created'] ?? null) ||
			!is_int($entry['expires'] ?? null) || $entry['created'] < 1 ||
			$entry['expires'] <= $entry['created'] || !is_array($entry['identity'] ?? null) ||
			!is_string($entry['generation'] ?? null) ||
			!preg_match('/\A[a-f0-9]{32}\z/D', $entry['generation']) ||
			($kind === 'html' && ($entry['variant'] ?? null) !== $variant)) {
			return null;
		}
		try {
			$key = hash_hmac('sha256', self::DOMAIN, $secret, true);
			unset($entry['retention']);
			$entry['body'] = hash('sha256', $entry['body']);
			$payload = json_encode([self::DOMAIN, $wiki, $kind, $page, $variant, $entry],
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			return hash_hmac('sha256', $payload, $key);
		} catch (\Throwable $error) {
			return null;
		}
	}
}
