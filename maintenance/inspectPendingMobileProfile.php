<?php

use MediaWiki\Extension\MinervaFileCache\Prewarm;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache;
use MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFailures;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;

require_once (getenv('MW_INSTALL_PATH') ?: dirname(__DIR__, 3)) . '/maintenance/Maintenance.php';

/**
 * Candidate diagnostic: observe the canonical CLI mobile profile of a
 * single uniquely attributable open mobile-profile failure. No client-supplied title, HTTP request, render,
 * cache publication, acknowledgement or admission authority.
 */
class InspectPendingMobileProfile extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription('Observe one uniquely attributable pending mobile-profile failure without preparing it.');
		$this->requireExtension('Wikidebates');
	}

	/**
	 * Use the existing error ledger, never a caller-provided page or the
	 * first directory entry. A truncated open-error sample cannot establish
	 * uniqueness. Recheck the selected failure and exact queue generation.
	 * The ordinary ledger API scans its private records; the projected
	 * candidate set is capped at 30 and no IDs or reasons leave this class.
	 */
	private static function selectFailure(CachePreparationQueue $queue, ParallelBackfillFailures $failures): array {
		$summary = $failures->summary(30);
		if ($summary['open'] !== count($summary['recent'])) {
			return ['status' => 'incomplete-error-sample'];
		}
		$matches = array_values(array_filter($summary['recent'],
			static fn(array $failure): bool => $failure['reason'] === 'BYPASS-mobile-profile'));
		if (count($matches) !== 1) {
			return ['status' => $matches === [] ? 'no-mobile-error' : 'ambiguous-mobile-error'];
		}
		$failure = $matches[0];
		$record = $queue->current($failure['page_id']);
		if ($record === null || $record['revisionId'] !== $failure['revision_id']) {
			return ['status' => 'failure-not-current'];
		}
		return ['status' => 'selected', 'record' => $record, 'failure' => $failure];
	}

	private function observe(): array {
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		$directory = $config->get('WikidebatesCachePreparationDirectory');
		if (!is_string($directory) || $directory === '') {
			return ['status' => 'queue-unavailable'];
		}
		$queue = new CachePreparationQueue($directory, WikiMap::getCurrentWikiId());
		$failures = new ParallelBackfillFailures($queue);
		$selection = self::selectFailure($queue, $failures);
		if ($selection['status'] !== 'selected') {
			return ['status' => $selection['status']];
		}
		$record = $selection['record'];
		if (($record['schema'] ?? null) !== 2) {
			return ['status' => 'unsupported-record'];
		}
		$id = $record['pageId'];
		$revision = $record['revisionId'];
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$row = $db->selectRow('page', [
			'page_id', 'page_namespace', 'page_title', 'page_latest',
			'page_touched', 'page_is_redirect', 'page_lang'
		], ['page_id' => $id, 'page_latest' => $revision], __METHOD__);
		$title = $row ? Title::newFromRow($row) : null;
		$identity = $title ? AnonymousCacheSafety::forTitle($title) : null;
		if ($identity === null || $identity['pageId'] !== $id ||
			$identity['revisionId'] !== $revision ||
			$identity['touched'] !== (string)$row->page_touched) {
			return ['status' => 'unavailable-or-stale'];
		}
		$language = $config->get('LanguageCode');
		$pageLanguage = $title->getPageLanguage();
		$contract = GraphReadReview::configuredContract($language);
		$variant = GraphHtmlCache::prewarmVariant($title->getFullURL(), (string)$config->get('Server'),
			$language, 'minerva', Prewarm::userAgent('android'));
		$standard = GraphHtmlProfile::standardMobileEnabled($config);
		$observed = [
			'status' => 'observed',
			'main_namespace' => (int)$row->page_namespace === NS_MAIN,
			'redirect' => (bool)$row->page_is_redirect,
			'page_language_matches' => $pageLanguage->getCode() === $language,
			'language_converter_has_variants' => $services->getLanguageConverterFactory()
				->getLanguageConverter($pageLanguage)->hasVariants(),
			'standard_mobile_enabled' => $standard,
			'contract_available' => $contract !== null,
			'canonical_variant_available' => $variant !== null,
			'cli_standard_profile_available' => $standard && $contract !== null && $variant !== null &&
				GraphHtmlProfile::forPrewarm($config, $title, 'minerva', $contract, $variant, [
					'pageid' => $id, 'revision' => $revision, 'touched' => $identity['touched']
				]) !== null
		];
		// Reject observations spanning a change to the selected record, its
		// current public identity or its explicit stored language.
		$again = $db->selectRow('page', ['page_lang'], [
			'page_id' => $id, 'page_latest' => $revision
		], __METHOD__);
		if (self::selectFailure($queue, $failures) !== $selection ||
			!$again || $again->page_lang !== $row->page_lang ||
			!AnonymousCacheSafety::matchesFingerprint($id, $revision, $identity['fingerprint'])) {
			return ['status' => 'changed-during-observation'];
		}
		return $observed;
	}

	public function execute() {
		try {
			$report = $this->observe();
		} catch (\Throwable $error) {
			$report = ['status' => 'unavailable'];
		}
		$this->output(json_encode([
			'type' => 'pending-mobile-profile-cli',
			'production_authorized' => false,
			'fpm_observed' => false
		] + $report, JSON_THROW_ON_ERROR) . "\n");
	}
}

$maintClass = InspectPendingMobileProfile::class;
require_once RUN_MAINTENANCE_IF_MAIN;
