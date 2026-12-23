<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Isolated candidate format for a future preassembled positive direct pair.
 *
 * This is ONLY a structural and cryptographic envelope. A producer must
 * independently prove the actual original local sources, graph stamp,
 * automatic UI origin, final HTML/SEO boundary and live paired observation.
 * No ordinary reader, publication hook or first-render code calls this.
 * Never re-sign a predecessor or treat verification as replay permission.
 */
final class InterlanguageHtmlEnvelope {
	public const FORMAT = 'WikidebatesInterlanguageGraphHTML-1';
	private const KEY_DOMAIN = 'Wikidebates-interlanguage-html-envelope-v1';

	private static function hex(mixed $v): bool {
		return is_string($v) && preg_match('/\A[a-f0-9]{64}\z/D', $v) === 1;
	}

	private static function wiki(mixed $v): bool {
		return is_string($v) && preg_match('/\A[A-Za-z0-9_][A-Za-z0-9_-]{0,127}\z/D', $v) === 1;
	}

	private static function language(mixed $v): bool {
		return is_string($v) && preg_match('/\A[a-z][a-z0-9-]{0,31}\z/D', $v) === 1;
	}

	private static function title(mixed $v): bool {
		return is_string($v) && $v !== '' && strlen($v) <= 255 &&
			preg_match('/[\x00-\x1f\x7f]/', $v) === 0 && preg_match('//u', $v) === 1;
	}

	private static function id(mixed $v): bool {
		return is_int($v) && $v > 0;
	}

	/** Exact local identity schema, without granting HTML-1 compatibility. */
	public static function validIdentity(mixed $identity): bool {
		if (!is_array($identity) || ($identity['format'] ?? null) !== self::FORMAT) {
			return false;
		}
		// Reuse the existing shape predicate ONLY on a disposable copy.
		// The actual identity and MAC keep the distinct format.
		$shape = array_replace($identity, ['format' => 'WikidebatesReviewedGraphHTML-1']);
		return FileReplayIdentity::sameSubject($shape, $shape, 'html');
	}

	/** Minimal observed direct pair, with the two independently reviewed epochs. */
	public static function binding(array $observation, array $epochs): ?array {
		$source = $observation['source'] ?? null;
		if (count($observation) !== 6 || !is_array($source) || count($source) !== 8 ||
			($source['version'] ?? null) !== 1 || !self::wiki($source['wiki'] ?? null) ||
			!self::wiki($observation['wiki'] ?? null) || $source['wiki'] === $observation['wiki'] ||
			!self::language($source['language'] ?? null) || !self::language($source['peer_language'] ?? null) ||
			$source['language'] === $source['peer_language'] ||
			!self::id($source['pageid'] ?? null) || !self::id($source['revision'] ?? null) ||
			!self::id($observation['pageid'] ?? null) || !self::id($observation['revision'] ?? null) ||
			($observation['namespace'] ?? null) !== 0 ||
			!self::title($source['title'] ?? null) || !self::title($source['peer_title'] ?? null) ||
			!self::title($observation['title'] ?? null) ||
			$source['peer_title'] !== str_replace('_', ' ', $observation['title']) ||
			count($epochs) !== 2 || !self::hex($epochs[$source['wiki']] ?? null) ||
			!self::hex($epochs[$observation['wiki']] ?? null) ||
			$epochs[$source['wiki']] === $epochs[$observation['wiki']]) {
			return null;
		}
		// Fixed ordering, not a received nonce, MAC or remote private witness.
		return [
			'version' => 1,
			'source' => [
				'wiki' => $source['wiki'], 'language' => $source['language'],
				'pageid' => $source['pageid'], 'revision' => $source['revision'],
				'title' => $source['title'], 'peer_language' => $source['peer_language'],
				'peer_title' => $source['peer_title'], 'epoch' => $epochs[$source['wiki']],
			],
			'dependent' => [
				'wiki' => $observation['wiki'], 'pageid' => $observation['pageid'],
				'revision' => $observation['revision'], 'namespace' => 0,
				'title' => $observation['title'], 'epoch' => $epochs[$observation['wiki']],
			],
		];
	}

	/** Structural validation only; the caller must authenticate the containing envelope. */
	public static function validBinding(mixed $binding): bool {
		if (!is_array($binding) || count($binding) !== 3 || ($binding['version'] ?? null) !== 1 ||
			!is_array($binding['source'] ?? null) || !is_array($binding['dependent'] ?? null)) {
			return false;
		}
		$source = $binding['source'];
		$dependent = $binding['dependent'];
		if (!self::wiki($source['wiki'] ?? null) || !self::wiki($dependent['wiki'] ?? null)) {
			return false;
		}
		$epochs = [$source['wiki'] => $source['epoch'] ?? null, $dependent['wiki'] => $dependent['epoch'] ?? null];
		unset($source['epoch'], $dependent['epoch']);
		return self::binding($dependent + ['source' => ['version' => 1] + $source], $epochs) === $binding;
	}

	/** This does NOT establish original producer provenance. */
	public static function proof(string $body, array $stamp, array $binding): ?array {
		if ($body === '' || !self::validBinding($binding)) {
			return null;
		}
		return ['stamp' => $stamp, 'body_sha256' => hash('sha256', $body), 'interlanguage' => $binding];
	}

	/** Explicit original durable seal marker, never inferred from policy alone. */
	public static function durable(array $entry): bool {
		return array_key_exists('retained_generation', $entry);
	}

	/** Same deployed contract/epochs/skin/revision; only indirect touched may differ. */
	public static function identityMatches(mixed $original, array $identity, bool $durable): bool {
		return self::validIdentity($original) && self::validIdentity($identity) &&
			($durable ? array_replace($original, ['touched' => $identity['touched']]) === $identity :
				$original === $identity);
	}

	private static function shape(array $entry, string $wiki, string $page, string $variant,
		bool $allowDurable = false): bool {
		$identity = $entry['identity'] ?? null;
		$proof = $entry['reviewed_proof'] ?? null;
		$body = $entry['body'] ?? null;
		if (!self::validIdentity($identity) || !is_array($proof) || count($proof) !== 3 ||
			!is_string($body) || $body === '' || !self::hex($proof['body_sha256'] ?? null) ||
			!hash_equals($proof['body_sha256'], hash('sha256', $body)) ||
			!self::validBinding($proof['interlanguage'] ?? null) ||
			!is_int($entry['created'] ?? null) || $entry['created'] < 1 ||
			!is_int($entry['expires'] ?? null) || $entry['expires'] <= max(time(), $entry['created']) ||
			($entry['variant'] ?? null) !== $variant || $variant === '' || !is_array($entry['headers'] ?? null) ||
			(self::durable($entry) && (!$allowDurable || !is_string($entry['retained_generation']) ||
				!preg_match('/\A[a-f0-9]{32}\z/D', $entry['retained_generation']))) ||
			(array_key_exists('publication_source_expires', $entry) &&
				(!self::durable($entry) || !is_int($entry['publication_source_expires']) ||
					$entry['publication_source_expires'] <= $entry['created'] ||
					$entry['publication_source_expires'] >= $entry['expires']))) {
			return false;
		}
		$d = $proof['interlanguage']['dependent'];
		return $d['wiki'] === $wiki && $d['title'] === $page &&
			$d['pageid'] === $identity['pageid'] && $d['revision'] === $identity['revision'] &&
			self::validStamp($proof['stamp'] ?? null, $identity, $page);
	}

	/** Original page-view witness shape, never admission of historical sources. */
	public static function validStamp(mixed $stamp, array $identity, string $page): bool {
		$version = $stamp['version'] ?? null;
		return is_array($stamp) && in_array($version, [2, 3], true) &&
			count($stamp) === ($version === 2 ? 10 : 11) &&
			($stamp['namespace'] ?? null) === 0 && ($stamp['title'] ?? null) === $page &&
			($stamp['revision'] ?? null) === $identity['revision'] &&
			($stamp['contract'] ?? null) === $identity['contract'] &&
			($stamp['reason'] ?? null) === 'page-view' &&
			is_array($stamp['nodes'] ?? null) && array_is_list($stamp['nodes']) &&
			array_key_exists('epoch', $stamp) && array_key_exists('valid_until', $stamp) &&
			array_key_exists('recent_sample', $stamp) &&
			($version === 2 || self::hex($stamp['reverse_sha256'] ?? null));
	}

	private static function key(mixed $secret): ?string {
		return is_string($secret) && strlen($secret) >= 32
			? hash_hmac('sha256', self::KEY_DOMAIN, $secret, true) : null;
	}

	/** New atomic candidate ONLY; the caller must already have proven provenance. */
	public static function createSeal(array $entry, string $wiki, string $page, string $variant,
		mixed $secret, string $localEpoch, array $sources, bool $durable = false): ?array {
		$key = self::key($secret);
		if ($key === null || !self::hex($localEpoch) || self::durable($entry) !== $durable ||
			!self::shape($entry, $wiki, $page, $variant, $durable) ||
			($entry['publication_source_expires'] ?? $entry['expires']) <= time()) {
			return null;
		}
		// Existing V3 serializer authenticates all the original fields. The
		// independently derived key prevents legacy HTML/Reading admission.
		return FilePublicationSeal::create($entry, 'html', $wiki, $page, $variant, $key, $localEpoch, $sources);
	}

	/** Exact candidate integrity only; no fallback, migration or HIT authority. */
	public static function verifies(array $entry, array $identity, string $wiki, string $page,
		string $variant, mixed $secret, string $localEpoch, bool $allowDurable = false): bool {
		$key = self::key($secret);
		$seal = $entry['retention'] ?? null;
		return $key !== null && self::hex($localEpoch) &&
			self::identityMatches($entry['identity'] ?? null, $identity, $allowDurable && self::durable($entry)) &&
			self::shape($entry, $wiki, $page, $variant, $allowDurable) &&
			is_array($seal) && ($seal['version'] ?? null) === 3 && ($seal['security_epoch'] ?? null) === $localEpoch &&
			FilePublicationSeal::verifies($entry, 'html', $wiki, $page, $variant, $key);
	}

	/** Compare only after authentication and fresh bilateral observation under the lease. */
	public static function matchesObservation(array $entry, array $observation, array $epochs): bool {
		$binding = self::binding($observation, $epochs);
		return $binding !== null && ($entry['reviewed_proof']['interlanguage'] ?? null) === $binding;
	}
}
