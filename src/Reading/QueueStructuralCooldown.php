<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Scheduling only, never cache admission, an acknowledgement or a proof of
 * successful preparation. A newly observed structural failure may delay the
 * hourly direct-edit queue, but never the main sweep or ordinary retry paths.
 */
final class QueueStructuralCooldown {
	public const SECONDS = 86400;
	public const MAX_SKIPS = 30;

	private static function recognized(string $reason): bool {
		return in_array($reason, [
			'BYPASS-parser-revision', 'BYPASS-parser-proof-missing', 'BYPASS-mobile-profile'
		], true);
	}

	/** Bind one observed failure to a specific generation and live metadata. */
	public static function key(array $record, string $reason, string $kind, string $model,
		string $language, string $wikiLanguage, bool $standardMobile,
		string $identity, string $regime): ?string {
		if (($record['schema'] ?? null) !== 2 ||
			!is_int($record['pageId'] ?? null) || $record['pageId'] < 1 ||
			!is_int($record['revisionId'] ?? null) || $record['revisionId'] < 1 ||
			!is_string($record['generation'] ?? null) ||
			!preg_match('/\A[a-f0-9]{32}\z/D', $record['generation']) ||
			!preg_match('/\A[a-f0-9]{64}\z/D', $identity) ||
			!preg_match('/\A[a-f0-9]{64}\z/D', $regime) ||
			!in_array($kind, ['file', 'mediawiki', 'other'], true) ||
			$model === '' || $language === '' || !in_array($wikiLanguage, ['fr', 'en'], true)) {
			return null;
		}
		$eligible = match ($reason) {
			'BYPASS-parser-revision' => $kind === 'file' && $model === 'wikitext',
			'BYPASS-parser-proof-missing' => $kind === 'mediawiki' &&
				in_array($model, ['css', 'javascript'], true),
			'BYPASS-mobile-profile' => $standardMobile && $language !== $wikiLanguage,
			default => false,
		};
		return $eligible ? hash('sha256', json_encode([
			'wd-queue-structural-cooldown-v1', $record['pageId'], $record['revisionId'],
			$record['generation'], $reason, $kind, $model, $language, $wikiLanguage,
			$standardMobile, $identity, $regime
		], JSON_THROW_ON_ERROR)) : null;
	}

	/** A reviewed contract and selected effective settings, not an authority. */
	public static function regime(): ?string {
		try {
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$language = $config->get('LanguageCode');
			$contract = GraphReadReview::configuredContract($language);
			$environment = GraphHtmlProfile::environmentDigest($config);
			if ($contract === null || $environment === null) {
				return null;
			}
			$settings = [];
			foreach (['CacheEpoch', 'UseFileCache', 'MinervaFileCacheEnabled',
				'WikidebatesReadingSharedFragments', GraphHtmlProfile::CONFIG,
				GraphHtmlProfile::TRANSITION_CONFIG, FileReplayPolicy::CONFIG,
				GraphFileRetention::CONFIG] as $setting) {
				$settings[$setting] = $config->get($setting);
			}
			return hash('sha256', json_encode([
				$contract, $environment, $settings, PHP_VERSION,
				GraphHtmlProfile::standardMobileEnabled($config),
				GraphHtmlProfile::standardVectorEnabled($config)
			], JSON_THROW_ON_ERROR));
		} catch (\Throwable $error) {
			return null;
		}
	}

	/**
	 * Observe current public revision/model/language, without rendering.
	 * An unavailable or changing observation never suppresses a retry.
	 */
	public static function capture(array $record, string $reason, string $regime,
		?string $expectedIdentity = null): ?string {
		if (!self::recognized($reason) || ($record['schema'] ?? null) !== 2) {
			return null;
		}
		try {
			$s = MediaWikiServices::getInstance();
			$c = $s->getMainConfig();
			$db = $s->getConnectionProvider()->getPrimaryDatabase();
			$id = $record['pageId'];
			$revision = $record['revisionId'];
			$row = $db->selectRow('page', [
				'page_id', 'page_namespace', 'page_title', 'page_latest',
				'page_touched', 'page_is_redirect', 'page_lang'
			], ['page_id' => $id, 'page_latest' => $revision], __METHOD__);
			if (!$row || (int)$row->page_namespace <= NS_MAIN || (bool)$row->page_is_redirect) {
				return null;
			}
			$title = Title::newFromRow($row);
			$identity = $title ? AnonymousCacheSafety::forTitle($title) : null;
			if ($identity === null || $identity['pageId'] !== $id ||
				$identity['revisionId'] !== $revision ||
				$identity['touched'] !== (string)$row->page_touched ||
				($expectedIdentity !== null && $identity['fingerprint'] !== $expectedIdentity)) {
				return null;
			}
			$rev = $s->getRevisionLookup()->getRevisionById($revision, IDBAccessObject::READ_LATEST);
			if (!$rev || $rev->getId() !== $revision || $rev->getPageId() !== $id ||
				$rev->getVisibility() !== 0) {
				return null;
			}
			$kind = match ((int)$row->page_namespace) {
				NS_FILE => 'file',
				NS_MEDIAWIKI => 'mediawiki',
				default => 'other',
			};
			$key = self::key($record, $reason, $kind, $rev->getSlot(SlotRecord::MAIN)->getModel(),
				$title->getPageLanguage()->getCode(), $c->get('LanguageCode'),
				GraphHtmlProfile::standardMobileEnabled($c), $identity['fingerprint'], $regime);
			if ($key === null) {
				return null;
			}
			$again = $db->selectRow('page', ['page_lang'], [
				'page_id' => $id, 'page_latest' => $revision
			], __METHOD__);
			return $again && $again->page_lang === $row->page_lang &&
				AnonymousCacheSafety::matchesFingerprint($id, $revision, $identity['fingerprint'])
				? $key : null;
		} catch (\Throwable $error) {
			return null;
		}
	}

	/** Legacy records have no key and must first undergo an ordinary retry. */
	public static function holds(array $record, ?array $failure, int $now, callable $capture): bool {
		if ($failure === null || ($record['schema'] ?? null) !== 2 ||
			!array_key_exists('resolved_at', $failure) || $failure['resolved_at'] !== null ||
			($failure['page_id'] ?? null) !== ($record['pageId'] ?? null) ||
			($failure['revision_id'] ?? null) !== ($record['revisionId'] ?? null) ||
			!is_string($failure['reason'] ?? null) || !self::recognized($failure['reason']) ||
			!is_int($failure['last_at'] ?? null) || $failure['last_at'] < 0 ||
			$failure['last_at'] > $now || $now - $failure['last_at'] >= self::SECONDS ||
			!is_string($failure['cooldown_key'] ?? null) ||
			!preg_match('/\A[a-f0-9]{64}\z/D', $failure['cooldown_key'])) {
			return false;
		}
		try {
			$current = $capture($record, $failure['reason']);
			return is_string($current) && hash_equals($failure['cooldown_key'], $current);
		} catch (\Throwable $error) {
			return false;
		}
	}

	/**
	 * Inspect at most limit + MAX_SKIPS direct-edit records. A finite skip
	 * budget means more failures than the budget revert to ordinary retries,
	 * not an unbounded scan or an additional permanent starvation condition.
	 */
	public static function select(array $pending, int $limit, callable $holds): array {
		if ($limit < 1 || $limit > 100 || count($pending) > $limit + self::MAX_SKIPS) {
			throw new \InvalidArgumentException('Invalid structural cooldown selection bounds');
		}
		$selected = [];
		$skipped = 0;
		foreach ($pending as $record) {
			if (count($selected) >= $limit) {
				break;
			}
			if ($skipped < self::MAX_SKIPS && $holds($record)) {
				$skipped++;
				continue;
			}
			$selected[] = $record;
		}
		return ['records' => $selected, 'skipped' => $skipped,
			'skip_budget_reached' => $skipped === self::MAX_SKIPS];
	}
}
