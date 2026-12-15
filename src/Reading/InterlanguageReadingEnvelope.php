<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

/**
 * Distinct original fragment envelope derived from one authenticated durable
 * positive-pair HTML publication. No live storage reader or API caller here.
 *
 * The future producer must retain the actual source admission leases from
 * observation through derivation and commit, and derive only its reviewed
 * public bytes with the canonical fragment extractor. This cryptographic
 * contract does not prove that extraction or grant permission to emit.
 * A later HIT independently checks the same foreign binding, historical
 * local sources, original profile, current subject and both generations.
 */
final class InterlanguageReadingEnvelope {
	public const FORMAT = 'WikidebatesInterlanguageReading-1';
	private const KEY_DOMAIN = 'Wikidebates-interlanguage-reading-envelope-v1';

	private static function hex(mixed $value, int $length = 64): bool {
		return is_string($value) && strlen($value) === $length &&
			preg_match('/\A[a-f0-9]+\z/D', $value) === 1;
	}

	public static function validIdentity(mixed $identity): bool {
		if (!is_array($identity) || ($identity['format'] ?? null) !== self::FORMAT) {
			return false;
		}
		// Shape only, never ordinary Reading-5 admission.
		$shape = array_replace($identity, ['format' => 5]);
		return FileReplayIdentity::sameSubject($shape, $shape, 'reading');
	}

	private static function sourceMatchesSubject(array $source, array $reading): bool {
		return InterlanguageHtmlEnvelope::validIdentity($source) && self::validIdentity($reading) &&
			$source['pageid'] === $reading['pageid'] && $source['revision'] === $reading['revision'] &&
			$source['epoch'] === $reading['sourceEpoch'] && $source['coreEpoch'] === $reading['coreEpoch'] &&
			$source['contract'] === $reading['graphContract'];
	}

	/** Use the original HTML touched timestamp, not today's indirect touch. */
	public static function originalIdentity(array $reading, array $source): ?array {
		return self::sourceMatchesSubject($source, $reading)
			? array_replace($reading, ['touched' => $source['touched']]) : null;
	}

	/**
	 * Original descriptor only, with no HTML body or raw browser key in the
	 * fragment. The original source MAC is evidence of provenance, not a
	 * replacement for the new independent fragment MAC or live admission.
	 */
	public static function sourceDescriptor(array $source, array $current, string $wiki, string $page,
		string $variant, mixed $secret, string $localEpoch): ?array {
		if (!InterlanguageHtmlEnvelope::durable($source) ||
			!InterlanguageHtmlEnvelope::verifies($source, $current, $wiki, $page, $variant,
				$secret, $localEpoch, true)) { return null; }
		$proof = $source['reviewed_proof'];
		if ($proof['stamp']['recent_sample'] !== null) { return null; }
		return [
			'version' => 1,
			'identity' => $source['identity'],
			'created' => $source['created'],
			'source_expires' => $source['publication_source_expires'] ?? $source['expires'],
			'file_expires' => $source['expires'],
			'variant_sha256' => hash('sha256', $variant),
			'source_sha256' => $proof['body_sha256'],
			'source_mac' => $source['retention']['mac'],
			'stamp' => $proof['stamp'],
			'interlanguage' => $proof['interlanguage'],
		];
	}

	private static function validDescriptor(mixed $descriptor, array $identity, string $wiki, string $page): bool {
		if (!is_array($descriptor) || count($descriptor) !== 10 || ($descriptor['version'] ?? null) !== 1 ||
			!is_array($descriptor['identity'] ?? null) ||
			self::originalIdentity($identity, $descriptor['identity']) !== $identity ||
			!InterlanguageHtmlEnvelope::validBinding($descriptor['interlanguage'] ?? null) ||
			!InterlanguageHtmlEnvelope::validStamp($descriptor['stamp'] ?? null, $descriptor['identity'], $page) ||
			$descriptor['stamp']['recent_sample'] !== null) {
			return false;
		}
		$d = $descriptor['interlanguage']['dependent'];
		if ($d['wiki'] !== $wiki || $d['title'] !== $page || $d['pageid'] !== $identity['pageid'] ||
			$d['revision'] !== $identity['revision'] ||
			!is_int($descriptor['created'] ?? null) || $descriptor['created'] < 1 ||
			!is_int($descriptor['source_expires'] ?? null) || !is_int($descriptor['file_expires'] ?? null) ||
			$descriptor['source_expires'] <= $descriptor['created'] ||
			$descriptor['source_expires'] > $descriptor['file_expires']) {
			return false;
		}
		$stamp = $descriptor['stamp'];
		if ($stamp['epoch'] === null) {
			if ($stamp['version'] !== 2 || $stamp['valid_until'] !== null || $stamp['nodes'] !== []) { return false; }
		} elseif ($stamp['version'] !== 3 || !is_int($stamp['epoch']) || $stamp['epoch'] < 1 ||
			!is_int($stamp['valid_until']) || $descriptor['source_expires'] > $stamp['valid_until']) {
			return false;
		}
		foreach (['variant_sha256', 'source_sha256', 'source_mac'] as $field) {
			if (!self::hex($descriptor[$field] ?? null)) { return false; }
		}
		return true;
	}

	/** Structural storage classification only. Never authentication or admission. */
	public static function validStorageShape(array $entry, string $wiki, string $page, string $variant): bool {
		$identity = $entry['identity'] ?? null;
		$metadata = $entry['metadata'] ?? null;
		$descriptor = $metadata['_interlanguage_html'] ?? null;
		return self::validIdentity($identity) && is_array($metadata) && count($metadata) === 5 &&
			is_string($metadata['title'] ?? null) && str_replace(' ', '_', $metadata['title']) === $page &&
			($metadata['pageid'] ?? null) === $identity['pageid'] &&
			($metadata['revid'] ?? null) === $identity['revision'] && ($metadata['_static_tooltips'] ?? null) === 1 &&
			self::validDescriptor($descriptor, $identity, $wiki, $page) &&
			is_string($entry['body'] ?? null) && $entry['body'] !== '' &&
			is_int($entry['created'] ?? null) && $entry['created'] >= $descriptor['created'] &&
			is_int($entry['expires'] ?? null) && $entry['expires'] > max(time(), $entry['created']) &&
			$entry['expires'] <= $descriptor['file_expires'] &&
			!array_key_exists('publication_source_expires', $entry) &&
			self::hex($entry['generation'] ?? null, 32) && self::hex($entry['retained_generation'] ?? null, 32) &&
			$variant !== '' && ($entry['variant'] ?? null) === $variant;
	}

	private static function key(mixed $secret): ?string {
		return is_string($secret) && strlen($secret) >= 32
			? hash_hmac('sha256', self::KEY_DOMAIN, $secret, true) : null;
	}

	/** New derivation only; require the actual authenticated original. */
	public static function createSeal(array $entry, array $source, array $sourceCurrent,
		string $sourceVariant, string $wiki, string $page, string $variant,
		mixed $secret, string $localEpoch): ?array {
		$key = self::key($secret);
		$descriptor = self::sourceDescriptor($source, $sourceCurrent, $wiki, $page,
			$sourceVariant, $secret, $localEpoch);
		if ($key === null || !self::hex($localEpoch) || $descriptor === null ||
			!self::validStorageShape($entry, $wiki, $page, $variant) ||
			$entry['metadata']['_interlanguage_html'] !== $descriptor ||
			!FileTransclusionWitness::valid($source['retention']['transclusions'])) {
			return null;
		}
		return FilePublicationSeal::create($entry, 'reading', $wiki, $page, $variant,
			$key, $localEpoch, $source['retention']['transclusions']);
	}

	/** Integrity only: no HTML-file lookup, authority grant, alias or emission. */
	public static function verifies(array $entry, array $current, string $wiki, string $page,
		string $variant, mixed $secret, string $localEpoch): bool {
		$key = self::key($secret);
		$seal = $entry['retention'] ?? null;
		return $key !== null && self::hex($localEpoch) &&
			self::validIdentity($current) && self::validStorageShape($entry, $wiki, $page, $variant) &&
			array_replace($entry['identity'], ['touched' => $current['touched']]) === $current &&
			is_array($seal) && ($seal['version'] ?? null) === 3 && ($seal['security_epoch'] ?? null) === $localEpoch &&
			FilePublicationSeal::verifies($entry, 'reading', $wiki, $page, $variant, $key);
	}

	/** Only after verifying the fragment MAC and observing the pair afresh. */
	public static function matchesObservation(array $entry, array $observation, array $epochs): bool {
		$binding = InterlanguageHtmlEnvelope::binding($observation, $epochs);
		return $binding !== null && ($entry['metadata']['_interlanguage_html']['interlanguage'] ?? null) === $binding;
	}
}
