<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * An explicitly authorized derivation, not a fresh parser witness.
 * Only canonical public HTML admitted by the normal durable reader may
 * supply this request-local evidence. The original source is never altered.
 */
final class RetainedHtmlReadingSource {
	private function __construct(
		private readonly array $entry,
		private readonly array $current,
		private readonly string $page,
		private readonly array $proof
	) {}

	public static function enabled(): bool {
		return FileReplayPolicy::independentDeadlineEnabled();
	}

	/** Caller supplies a canonical or explicitly approved predecessor variant. */
	public static function capture(Title $title, array $entry, array $current): ?self {
		try {
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
			$stamp = GraphHtmlCache::stampForEntry($entry);
			$sourceExpiry = FileReplayPolicy::sourceDeadline($entry);
			$seal = $entry['retention'] ?? null;
			if (!self::enabled() || $title->getNamespace() !== NS_MAIN || $epoch === null ||
				($seal['version'] ?? null) !== 3 || ($seal['security_epoch'] ?? null) !== $epoch ||
				($entry['identity']['revision'] ?? null) !== ($current['revision'] ?? null) ||
				$sourceExpiry === null || $entry['expires'] <= time() ||
				!GraphFileRetention::fileAdmitted($entry, $stamp, $title, $current,
					'page-view', 'html', $entry['variant'])) {
				return null;
			}
			$proof = [
				'stamp' => $stamp,
				'source_sha256' => $entry['reviewed_proof']['body_sha256'],
				// This is the usable FILE deadline, not its historical
				// ParserOutput expiry. Never give a derived file more time.
				'expires' => $entry['expires'],
				'retained_html' => [
					'version' => 1,
					'identity' => $entry['identity'],
					'created' => $entry['created'],
					'source_expires' => $sourceExpiry,
					'variant_sha256' => hash('sha256', $entry['variant']),
					'security_epoch' => $epoch,
					'source_mac' => $seal['mac']
				]
			];
			return new self($entry, $current, $title->getPrefixedDBkey(), $proof);
		} catch (\Throwable $error) { return null; }
	}

	public function proof(): array { return $this->proof; }

	public function sources(): array { return $this->entry['retention']['transclusions']; }

	/** Preserve the original render identity, not today's freshness stamp. */
	private static function originalIdentity(array $reading, array $html): array {
		$reading['touched'] = $html['touched'];
		$reading['coreEpoch'] = $html['coreEpoch'];
		$reading['sourceEpoch'] = $html['epoch'];
		$reading['graphContract'] = $html['contract'];
		return $reading;
	}

	public function identity(array $reading): array {
		return self::originalIdentity($reading, $this->entry['identity']);
	}

	public function matches(array $proof, array $reading): bool {
		unset($proof['fragment_sha256']);
		return $proof === $this->proof &&
			($reading['pageid'] ?? null) === $this->current['pageid'] &&
			($reading['revision'] ?? null) === $this->current['revision'] &&
			($reading['touched'] ?? null) === $this->current['touched'] &&
			($reading['graphContract'] ?? null) === $this->current['contract'] &&
			$this->entry['expires'] > time();
	}

	/**
	 * Validate the historical descriptor against the immutable derived file.
	 * GraphFileRetention still has to authenticate its new MAC and check live
	 * subject/source visibility. No HTML file or ParserCache lookup on replay.
	 */
	public static function admitsProof(array $proof, array $entry, array $identity): bool {
		try {
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
			$p = $proof['retained_html'] ?? null;
			$seal = $entry['retention'] ?? null;
			if (!FileReplayPolicy::indirectEnabled() || $config->get(GraphFileRetention::CONFIG) !== true ||
				$config->get(GraphHtmlCache::CONFIG) !== true ||
				$epoch === null || ($seal['version'] ?? null) !== 3 ||
				($seal['security_epoch'] ?? null) !== $epoch ||
				!is_array($p) || count($p) !== 7 || ($p['version'] ?? null) !== 1 ||
				($p['security_epoch'] ?? null) !== $epoch ||
				!is_array($p['identity'] ?? null) ||
				!FileReplayIdentity::sameSubject($p['identity'], $p['identity'], 'html') ||
				!FileReplayIdentity::sameSubject($entry['identity'], $identity, 'reading') ||
				$entry['identity'] !== self::originalIdentity($entry['identity'], $p['identity']) ||
				$p['identity']['pageid'] !== $identity['pageid'] ||
				$p['identity']['revision'] !== $identity['revision'] ||
				($proof['stamp']['contract'] ?? null) !== $p['identity']['contract'] ||
				!is_int($p['created'] ?? null) || !is_int($p['source_expires'] ?? null) ||
				!is_int($proof['expires'] ?? null) || !is_int($entry['created'] ?? null) ||
				!is_int($entry['expires'] ?? null) ||
				$p['created'] < 1 || $p['created'] > $entry['created'] ||
				$p['source_expires'] <= $p['created'] || $p['source_expires'] > $proof['expires'] ||
				$entry['expires'] > $proof['expires'] || $entry['expires'] <= time() ||
				array_key_exists('publication_source_expires', $entry)) {
				return false;
			}
			foreach (['source_mac', 'variant_sha256'] as $field) {
				if (!is_string($p[$field] ?? null) || !preg_match('/\A[a-f0-9]{64}\z/D', $p[$field])) { return false; }
			}
			return true;
		} catch (\Throwable $error) { return false; }
	}

	/** Called under the publication security fence, never on a HIT. */
	public function seal(array $entry, Title $title, array $reading, string $variant): ?array {
		$proof = $entry['metadata']['_graph_html'] ?? null;
		if (!self::enabled() || $title->getPrefixedDBkey() !== $this->page ||
			!is_array($proof) || !$this->matches($proof, $reading) ||
			$entry['identity'] !== $this->identity($reading) ||
			!GraphFileRetention::fileAdmitted($this->entry, $this->proof['stamp'], $title, $this->current,
				'page-view', 'html', $this->entry['variant'])) {
			return null;
		}
		$seal = GraphFileRetention::publicationSeal($entry, 'reading', $this->page, $variant, $this->sources());
		if ($seal === null) { return null; }
		$sealed = $entry + ['retention' => $seal];
		return self::admitsProof($proof, $sealed, $reading) &&
			GraphFileRetention::fileAdmitted($sealed, $proof['stamp'], $title, $reading,
				'page-view', 'reading', $variant) ? $seal : null;
	}
}
