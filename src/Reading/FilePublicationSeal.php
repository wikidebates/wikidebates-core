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
	private const REPLAY_DOMAIN = 'Wikidebates-file-security-epoch-v2';
	private const SOURCE_DOMAIN = 'Wikidebates-file-transclusion-witness-v3';

	public static function create(array $entry, string $kind, string $wiki,
		string $page, string $variant, mixed $secret, ?string $securityEpoch = null, ?array $sources = null): ?array {
		if (array_key_exists('retention', $entry) ||
			($securityEpoch !== null && !preg_match('/\A[a-f0-9]{64}\z/D', $securityEpoch)) ||
			($sources !== null && ($securityEpoch === null || !FileTransclusionWitness::valid($sources)))) {
			return null;
		}
		$mac = self::mac($entry, $kind, $wiki, $page, $variant, $secret, $securityEpoch, $sources);
		if ($mac === null) { return null; }
		if ($sources !== null) {
			return ['version' => 3, 'security_epoch' => $securityEpoch, 'transclusions' => $sources, 'mac' => $mac];
		}
		return $securityEpoch === null ? ['version' => self::VERSION, 'mac' => $mac] :
			['version' => 2, 'security_epoch' => $securityEpoch, 'mac' => $mac];
	}

	public static function verifies(array $entry, string $kind, string $wiki,
		string $page, string $variant, mixed $secret): bool {
		$seal = $entry['retention'] ?? null;
		if (!is_array($seal) || !is_string($seal['mac'] ?? null) ||
			!preg_match('/\A[a-f0-9]{64}\z/D', $seal['mac'])) {
			return false;
		}
		$epoch = null;
		$sources = null;
		$version = $seal['version'] ?? null;
		if ($version === 2 || $version === 3) {
			$epoch = $seal['security_epoch'] ?? null;
			if (count($seal) !== ($version === 2 ? 3 : 4) ||
				!is_string($epoch) || !preg_match('/\A[a-f0-9]{64}\z/D', $epoch)) {
				return false;
			}
			if ($version === 3) {
				$sources = $seal['transclusions'] ?? null;
				if (!FileTransclusionWitness::valid($sources)) { return false; }
			}
		} elseif ($version !== self::VERSION || count($seal) !== 2) {
			return false;
		}
		$mac = self::mac($entry, $kind, $wiki, $page, $variant, $secret, $epoch, $sources);
		return $mac !== null && hash_equals($mac, $seal['mac']);
	}

	private static function mac(array $entry, string $kind, string $wiki,
		string $page, string $variant, mixed $secret, ?string $securityEpoch, ?array $sources): ?string {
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
			$domain = $sources !== null ? self::SOURCE_DOMAIN : ($securityEpoch === null ? self::DOMAIN : self::REPLAY_DOMAIN);
			$key = hash_hmac('sha256', $domain, $secret, true);
			unset($entry['retention']);
			$entry['body'] = hash('sha256', $entry['body']);
			$fields = $securityEpoch === null ? [$domain, $wiki, $kind, $page, $variant, $entry] :
				[$domain, $wiki, $kind, $page, $variant, $securityEpoch, $entry];
			if ($sources !== null) { $fields[] = $sources; }
			$payload = json_encode($fields, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
			return hash_hmac('sha256', $payload, $key);
		} catch (\Throwable $error) {
			return null;
		}
	}
}
