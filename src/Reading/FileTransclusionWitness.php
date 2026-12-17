<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\MediaWikiServices;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Parser\ParserOutputLinkTypes;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Original native transclusion and explicitly witnessed dynamic revisions, independent of page_touched.
 *
 * This is ONE additional source witness, not a complete authorization
 * for retaining HTML across dependency invalidations. Media dependencies
 * are unsupported here; dynamic extension/skin sources require separate
 * review. Never reconstruct this list from a current ParserOutput when
 * replaying an older file.
 */
final class FileTransclusionWitness {
	private const MAX_SOURCES = 2000;
	private const DYNAMIC_DATA = 'wikidebates-file-dynamic-source-witness-v1';

	/**
	 * Collect only identities from the rows actually used by a reviewed
	 * parser function. Null permanently marks this output as unsupported
	 * for source-bearing publication. Never recover a missing witness by
	 * querying a later version of the source.
	 */
	public static function recordDynamic(ParserOutput $output, ?array $sources): void {
		$previous = $output->getExtensionData(self::DYNAMIC_DATA);
		$merged = $sources !== null && ($previous === null || self::valid($previous))
			? self::merge($previous ?? [], $sources) : null;
		$output->setExtensionData(self::DYNAMIC_DATA, $merged ?? false);
	}

	private static function merge(array $left, array $right): ?array {
		$byRevision = [];
		foreach ([$left, $right] as $set) {
			if (!array_is_list($set) || count($set) > self::MAX_SOURCES) { return null; }
			foreach ($set as $source) {
				if (!self::valid([$source])) { return null; }
				$revision = $source['revision'];
				if (isset($byRevision[$revision]) && $byRevision[$revision] !== $source) { return null; }
				$byRevision[$revision] = $source;
				if (count($byRevision) > self::MAX_SOURCES) { return null; }
			}
		}
		ksort($byRevision, SORT_NUMERIC);
		return array_values($byRevision);
	}

	/** Refuse a known untracked producer, including at the final output boundary. */
	private static function supportedModules(object $output, bool $directPair = false): bool {
		return !in_array('ext.categoryTree', $output->getModules(), true) &&
			($directPair || !in_array('ext.Interlanguage', $output->getModules(), true)) &&
			!in_array('ext.categoryTree.styles', $output->getModuleStyles(), true);
	}

	/**
	 * Native language-link metadata belongs to the original ParserOutput.
	 * LanguageLinks and skin/extension hooks may add foreign DB/API data
	 * later. No local historical revision list can attest such additions.
	 * Keep the exact native list; never recover it from a later page parse.
	 */
	public static function languageLinks(object $output): ?array {
		try {
			$links = $output->getLanguageLinks();
			if (!is_array($links) || !array_is_list($links)) { return null; }
			foreach ($links as $link) {
				if (!is_string($link) || $link === '') { return null; }
			}
			return $links;
		} catch (\Throwable $error) { return null; }
	}

	/** Source-boundary veto, not an exhaustive renderer source inventory. */
	public static function matchesOutputBoundary(object $out, ?array $originalLinks): bool {
		try {
			return $originalLinks !== null && self::languageLinks($out) === $originalLinks &&
				self::supportedModules($out);
		} catch (\Throwable $error) { return false; }
	}

	/** The exact ParserOutput that supplied the published bytes. */
	public static function capture(ParserOutput $output): ?array {
		return self::captureSources($output, false);
	}

	/**
	 * LOCAL historical sources of an exact original positive direct-pair
	 * projection only. The supplied observation is data, not authorization.
	 * The ordinary capture and output-boundary veto remain unchanged.
	 * Neither the foreign revision nor the final HTML/SEO, permissions,
	 * graph proof or publication fence is established here.
	 * No render, DB observation, output mutation or cache write.
	 */
	public static function captureDirectInterlanguageSources(ParserOutput $output, Title $title,
		array $observation): ?array {
		try {
			if (!class_exists(\InterlanguageDirectPairObservation::class) ||
				!method_exists(\InterlanguageDirectPairObservation::class, 'matchesOriginalProjection') ||
				self::languageLinks($output) !== [] ||
				!in_array('ext.Interlanguage', $output->getModules(), true) ||
				!\InterlanguageDirectPairObservation::matchesOriginalProjection($output, $title, $observation)) {
				return null;
			}
			return self::captureSources($output, true);
		} catch (\Throwable $error) {
			return null;
		}
	}

	/**
	 * Experimental local BODY source only (canonical Reading ParserOutput
	 * pipeline). The native automatic Interlanguage producer adds properties
	 * and UI metadata, not content. Its exact producer-bound classification
	 * must exclude magic, mixed and unclassified outputs. Never use this
	 * exception for a full HTML page, skin, SEO, API parse or arbitrary output.
	 * The caller still owns the public render, graph, seal and policy checks.
	 */
	public static function captureAutomaticReadingSources(ParserOutput $output, Title $title): ?array {
		try {
			if (!class_exists(\InterlanguageExtension::class) ||
				!method_exists(\InterlanguageExtension::class, 'inspectOriginalAutomaticOutput') ||
				self::languageLinks($output) !== [] ||
				!in_array('ext.Interlanguage', $output->getModules(), true) ||
				!in_array(\InterlanguageExtension::inspectOriginalAutomaticOutput($output, $title),
					['native', 'supplemental', 'same-title'], true)) {
				return null;
			}
			return self::captureSources($output, true);
		} catch (\Throwable $error) {
			return null;
		}
	}

	/** The exception is private and accessible only after an exact projection check. */
	private static function captureSources(ParserOutput $output, bool $directPair): ?array {
		try {
			// CategoryTree can embed SQL-derived titles/categories outside
			// the historical revision manifest. The exact MW 1.43 extension
			// registers both modules whenever its parser tag/function runs.
			// Interlanguage's dependent hooks also register a module when
			// they incorporate foreign DB/API links not represented by the
			// local revision manifest. Never infer absence from langlinks.
			// These vetoes are not an exhaustive source inventory.
			if ($output->getLinkList(ParserOutputLinkTypes::MEDIA) !== [] ||
				!self::supportedModules($output, $directPair)) {
				return null;
			}
			$dynamic = $output->getExtensionData(self::DYNAMIC_DATA);
			$stamp = $output->getExtensionData(GraphRenderCache::DATA_KEY);
			// Old ranking ParserOutputs did not record their historical
			// human revisions. Even an empty old sample is not upgraded.
			if (($dynamic === null && ($stamp['recent_sample'] ?? null) !== null) ||
				($dynamic !== null && !self::valid($dynamic))) { return null; }
			$sources = [];
			foreach ($output->getLinkList(ParserOutputLinkTypes::TEMPLATE) as $item) {
				$link = $item['link'];
				$id = $item['pageid'] ?? null;
				$revision = $item['revid'] ?? null;
				if (!is_int($id) || $link->isExternal() || !array_key_exists('revid', $item)) {
					return null;
				}
				// MW 1.43 statelessFetchTemplate records a missing local page
				// as page_id=0, rev_id=null. Older producers may use zero.
				// Neither represents incorporated historical revision bytes.
				// MediaWiki namespace can fall back to MessageCache even
				// without a page revision; do not infer its source absence.
				if ($id === 0 && ($revision === null || $revision === 0) &&
					$link->getNamespace() >= 0 && $link->getNamespace() !== NS_MEDIAWIKI) {
					continue;
				}
				if (!is_int($revision)) { return null; }
				$sources[] = ['pageid' => $id, 'revision' => $revision,
					'namespace' => $link->getNamespace(), 'title' => $link->getDBkey()];
				if (count($sources) > self::MAX_SOURCES) { return null; }
			}
			usort($sources, static fn(array $a, array $b): int => $a['revision'] <=> $b['revision']);
			return self::valid($sources) ? self::merge($sources, $dynamic ?? []) : null;
		} catch (\Throwable $error) {
			return null;
		}
	}

	public static function valid(mixed $sources): bool {
		if (!is_array($sources) || !array_is_list($sources) || count($sources) > self::MAX_SOURCES) {
			return false;
		}
		$previous = 0;
		foreach ($sources as $source) {
			if (!is_array($source) || count($source) !== 4 ||
				!is_int($source['pageid'] ?? null) || $source['pageid'] < 1 ||
				!is_int($source['revision'] ?? null) || $source['revision'] <= $previous ||
				!is_int($source['namespace'] ?? null) || $source['namespace'] < 0 ||
				!is_string($source['title'] ?? null) || $source['title'] === '' ||
				strlen($source['title']) > 255) {
				return false;
			}
			$previous = $source['revision'];
		}
		return true;
	}

	/**
	 * Check the historical revision, not just the current template.
	 * Ordinary edits may change page_latest and page_touched. A hidden or
	 * deleted original revision, inaccessible original/current title, or
	 * concurrent visibility/identity change fails closed.
	 */
	public static function stillPublic(mixed $sources): bool {
		if (!self::valid($sources)) { return false; }
		return $sources === [] || self::verify(array_column($sources, null, 'revision'));
	}

	/**
	 * File-only SQL predicate, called after the original envelope is
	 * authenticated. Combine original transclusions, historical graph nodes
	 * and exact current subject into the same bounded double observation.
	 * No fresh-render or ParserCache authority is conferred here.
	 *
	 * $nodes is the already validated closed reverse witness, keyed by ID.
	 * Recent V2 supplies its complete signed manifest instead.
	 */
	public static function admitsFile(array $sources, Title $title, int $id, int $revision,
		string $touched, string $contract, ?int $minimumEpoch, array $nodes = [], bool $durable = false): bool {
		if (!self::valid($sources) || !$title->canExist() || $title->isExternal() ||
			$id < 1 || $revision < 1 || !preg_match('/\A[0-9]{14}\z/D', $touched) ||
			!preg_match('/\A[a-f0-9]{64}\z/D', $contract) ||
			($minimumEpoch !== null && $minimumEpoch < 1) ||
			count($nodes) > self::MAX_SOURCES || ($nodes !== [] && $minimumEpoch === null)) {
			return false;
		}
		$byRevision = array_column($sources, null, 'revision');
		$add = static function (array $source) use (&$byRevision): bool {
			if (!self::valid([$source])) { return false; }
			$revision = $source['revision'];
			if (isset($byRevision[$revision]) && $byRevision[$revision] !== $source) { return false; }
			$byRevision[$revision] = $source;
			return true;
		};
		foreach ($nodes as $nodeId => $node) {
			if ($nodeId !== ($node['id'] ?? null) ||
				!$add(['pageid' => $nodeId, 'revision' => $node['revision'] ?? null,
					'namespace' => NS_MAIN, 'title' => $node['title'] ?? null])) {
				return false;
			}
		}
		$subject = ['pageid' => $id, 'revision' => $revision,
			'namespace' => $title->getNamespace(), 'title' => $title->getDBkey()];
		if (!$add($subject)) { return false; }
		ksort($byRevision, SORT_NUMERIC);
		return self::verify($byRevision, $subject + ['touched' => $touched], $nodes, $contract, $minimumEpoch, $durable);
	}

	/** One before/after permission boundary; no permission cache across calls. */
	private static function verify(array $sources, ?array $subject = null, array $nodes = [],
		?string $contract = null, ?int $minimumEpoch = null, bool $durable = false): bool {
		try {
			$services = MediaWikiServices::getInstance();
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT);
			if ($db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag(IDatabase::DBO_TRX)) {
				return false;
			}
			$before = self::observe($db, $sources, $subject, $nodes, $contract, $minimumEpoch, $durable);
			if ($before === null) { return false; }
			$permission = $services->getPermissionManager();
			$anonymous = $services->getUserFactory()->newAnonymous();
			$checked = [];
			foreach ($sources as $revision => $source) {
				foreach ([$source, $before['rows'][$revision]] as $location) {
					$key = $location['namespace'] . ':' . $location['title'];
					if (isset($checked[$key])) { continue; }
					$title = Title::makeTitleSafe($location['namespace'], $location['title']);
					if (!$title || $title->getDBkey() !== $location['title'] ||
						$title->getNamespace() !== $location['namespace'] ||
						!$permission->userCan('read', $anonymous, $title)) {
						return false;
					}
					$checked[$key] = true;
				}
			}
			$after = self::observe($db, $sources, $subject, $nodes, $contract, $minimumEpoch, $durable);
			return $after !== null && $after['rows'] === $before['rows'] &&
				$after['epoch'] === $before['epoch'] && $after['until'] > time() &&
				!$db->trxLevel() && !$db->getFlag(IDatabase::DBO_TRX);
		} catch (\Throwable $error) {
			return false;
		}
	}

	private static function observe(IDatabase $db, array $sources, ?array $subject, array $nodes,
		?string $contract, ?int $minimumEpoch, bool $durable): ?array {
		$result = $pages = [];
		$epoch = null;
		$until = PHP_INT_MAX;
		foreach (array_chunk($sources, 250, true) as $chunk) {
			$query = $db->newSelectQueryBuilder()->select([
				'p.page_id', 'p.page_namespace', 'p.page_title', 'p.page_latest',
				'p.page_touched', 'p.page_is_redirect', 'p.page_content_model', 'r_old.rev_id',
			])->from('page', 'p')
				->join('revision', 'r_old', 'r_old.rev_page=p.page_id')
				->join('revision', 'r_live', 'r_live.rev_id=p.page_latest AND r_live.rev_page=p.page_id')
				->where(['r_old.rev_id' => array_keys($chunk),
					'r_old.rev_deleted' => 0, 'r_live.rev_deleted' => 0]);
			if ($minimumEpoch !== null) {
				$query->join(GraphChangeJournal::TABLE, 'c',
					"c.wagc_namespace=-1 AND c.wagc_title='' AND c.wagc_page=0")
					->select(['c.wagc_generation', 'c.wagc_valid_until']);
				if ($durable) {
					// The authenticated historical manifest and live revision/permission
					// checks are independent of graph freshness. A global quarantine
					// remains a veto; ordinary pending edits and lease expiry do not.
					$table = $db->tableName(GraphChangeJournal::TABLE);
					$query->andWhere("NOT EXISTS (SELECT 1 FROM $table AS file_quarantine
						WHERE file_quarantine.wagc_namespace < -1)");
				} else {
					$query->andWhere(GraphChangeJournal::fencePredicate($db, $contract, time(), $epoch));
				}
			}
			foreach ($query->caller(__METHOD__)->fetchResultSet() as $row) {
				$rev = (int)$row->rev_id;
				$id = (int)$row->page_id;
				if (!isset($chunk[$rev]) || isset($result[$rev]) || $id !== $chunk[$rev]['pageid']) {
					return null;
				}
				$current = ['namespace' => (int)$row->page_namespace,
					'title' => (string)$row->page_title, 'latest' => (int)$row->page_latest,
					'touched' => (string)$row->page_touched, 'redirect' => (int)$row->page_is_redirect,
					'model' => (string)$row->page_content_model];
				if ((isset($pages[$id]) && $pages[$id] !== $current) ||
					(isset($nodes[$id]) && ($current['namespace'] !== NS_MAIN ||
						$current['redirect'] !== 0 || $current['model'] !== 'wikitext')) ||
					($subject !== null && $id === $subject['pageid'] &&
						($current['namespace'] !== $subject['namespace'] ||
							$current['title'] !== $subject['title'] || $current['latest'] !== $subject['revision'] ||
							$current['touched'] !== $subject['touched'] || $current['redirect'] !== 0))) {
					return null;
				}
				if ($minimumEpoch !== null) {
					$generation = (int)$row->wagc_generation;
					$deadline = $durable ? PHP_INT_MAX : (int)$row->wagc_valid_until;
					if ($generation < $minimumEpoch || ($epoch !== null && $epoch !== $generation) ||
						$deadline <= time()) {
						return null;
					}
					$epoch = $generation;
					$until = min($until, $deadline);
				}
				$pages[$id] = $current;
				$result[$rev] = $current;
			}
		}
		ksort($result, SORT_NUMERIC);
		return count($result) === count($sources) && ($minimumEpoch === null || $epoch !== null) &&
			$until > time() ? ['rows' => $result, 'epoch' => $epoch, 'until' => $until] : null;
	}
}
