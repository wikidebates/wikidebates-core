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
 * for retaining HTML across dependency invalidations. Local images and
 * fallback interface messages rely on the global indirect review and
 * live visibility fence. Never reconstruct this list from a current ParserOutput when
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

	/**
	 * Publication-only review of ordinary public navigation in the restored
	 * Interlanguage package. No source revision, pair, SQL, or network
	 * observation on replay. The existing all-source security review still
	 * owns confidentiality and must precede activation.
	 */
	private static function editorialLanguageLinksEnabled(): bool {
		static $reviewed = null;
		if ($reviewed !== null) { return $reviewed; }
		$reviewed = false;
		try {
			$services = MediaWikiServices::getInstance();
			$config = $services->getMainConfig();
			$epoch = FileReplayPolicy::epoch($config->get(FileReplayPolicy::CONFIG));
			if ($epoch === null || $config->get('WikidebatesNativeGraphEditorialLanguageLinks') !== $epoch ||
				!FileReplayPolicy::indirectEnabled()) {
				return false;
			}
			$hooks = $services->getHookContainer()->getHandlerDescriptions('LanguageLinks');
			$dependent = is_string($GLOBALS['wgInterlanguageExtensionDB'] ?? null) &&
				$GLOBALS['wgInterlanguageExtensionDB'] !== '' &&
				is_string($GLOBALS['wgInterlanguageExtensionInterwiki'] ?? null) &&
				$GLOBALS['wgInterlanguageExtensionInterwiki'] !== '';
			if ($dependent) {
				if ($hooks !== [] || !empty($GLOBALS['wgInterlanguageExtensionApiUrl'])) { return false; }
				$producer = \InterlanguageExtension::class;
				$expected = '467050bb4b1d35940d25f074e8f6f2e73eb35868';
			} else {
				if ($hooks !== ['InterlanguageCentralExtension::onLanguageLinks']) { return false; }
				$producer = \InterlanguageCentralExtension::class;
				$expected = '41d7288d9f942a385ed4c7a03cb5271a13254b6c';
			}
			if (!class_exists($producer)) { return false; }
			$path = (new \ReflectionClass($producer))->getFileName();
			$bytes = is_string($path) ? @file_get_contents($path) : false;
			$reviewed = is_string($bytes) && hash('sha1', 'blob ' . strlen($bytes) . "\0" . $bytes) === $expected;
		} catch (\Throwable $error) { return false; }
		return $reviewed;
	}

	/** Native links must remain an exact ordered prefix of reviewed additions. */
	private static function editorialLinkAdditions(array $original, array $effective): bool {
		if (!array_is_list($original) || !array_is_list($effective) ||
			array_slice($effective, 0, count($original)) !== $original) {
			return false;
		}
		foreach ($effective as $link) {
			if (!is_string($link) || !preg_match('/\A[a-z0-9-]+:[^\x00-\x1f\x7f]+\z/uD', $link)) {
				return false;
			}
		}
		return true;
	}

	/** Refuse a known untracked producer, including at the final output boundary. */
	private static function supportedModules(object $output, bool $directPair = false): bool {
		return !in_array('ext.categoryTree', $output->getModules(), true) &&
			($directPair || !in_array('ext.Interlanguage', $output->getModules(), true) || self::editorialLanguageLinksEnabled()) &&
			!in_array('ext.categoryTree.styles', $output->getModuleStyles(), true);
	}

	/**
	 * Native language-link metadata belongs to the original ParserOutput.
	 * LanguageLinks and skin/extension hooks may add foreign DB/API data
	 * later. No local historical revision list can attest such additions.
	 * Keep the exact native list; only reviewed editorial navigation may append to it.
	 * Never recover it from a later page parse.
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
			$effective = self::languageLinks($out);
			return $originalLinks !== null && $effective !== null && self::supportedModules($out) &&
				($effective === $originalLinks || (self::editorialLanguageLinksEnabled() &&
					self::editorialLinkAdditions($originalLinks, $effective)));
		} catch (\Throwable $error) { return false; }
	}

	/** The exact ParserOutput that supplied the published bytes. */
	public static function capture(ParserOutput $output): ?array {
		return self::captureSources($output, false);
	}

	/**
	 * LOCAL historical sources of an exact original positive direct-pair
	 * projection only. The supplied observation is data, not authorization.
	 * The direct-pair path is distinct from ordinary editorial navigation.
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

	/** Keep the separate pair projection exception distinct from ordinary reviewed sources. */
	private static function captureSources(ParserOutput $output, bool $directPair): ?array {
		try {
			// CategoryTree can embed SQL-derived titles/categories outside
			// the historical revision manifest. The exact MW 1.43 extension
			// registers both modules whenever its parser tag/function runs.
			// Interlanguage's dependent hooks also register a module when
			// they incorporate foreign DB/API links not represented by the
			// local revision manifest. Never infer absence from langlinks.
			// These vetoes are not an exhaustive source inventory.
			if (!self::supportedModules($output, $directPair)) { return null; }
			// MW 1.43 emits NS_FILE TitleValues even for foreign images.
			// Accept the editorial lag only where all media are locally guarded.
			if ($output->getLinkList(ParserOutputLinkTypes::MEDIA) !== [] &&
				($directPair || !FileReplayPolicy::indirectEnabled() ||
					MediaWikiServices::getInstance()->getRepoGroup()->hasForeignRepos())) {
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
				// Missing MediaWiki pages can incorporate MessageCache bytes.
				// Keep every real revision in the historical visibility check.
				if ($id === 0 && ($revision === null || $revision === 0) &&
					$link->getNamespace() >= 0 && ($link->getNamespace() !== NS_MEDIAWIKI ||
						(!$directPair && FileReplayPolicy::indirectEnabled()))) {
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
		string $touched, string $contract, ?int $minimumEpoch, array $nodes = [], bool $durable = false,
		?int $publicationRevision = null): bool {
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
		// Reviewed protection-only replay has a distinct original subject
		// revision. Both that historical row and today's exact live subject
		// must be verified; this is never an authorization by itself.
		if ($publicationRevision !== null &&
			(!$durable || !$add(array_replace($subject, ['revision' => $publicationRevision])))) { return false; }
		ksort($byRevision, SORT_NUMERIC);
		return self::verify($byRevision, $subject + ['touched' => $touched], $nodes, $contract, $minimumEpoch, $durable);
	}

	/**
	 * A source-bearing durable file depends on the historical sources and
	 * the current quarantine veto, not on equality of editorial repair
	 * epochs. Strict readers still require exact equality. Never accept a
	 * missing epoch, a regression or a generation older than the witness.
	 */
	private static function epochCompatible(?int $before, ?int $after, bool $durable): bool {
		if ($before === null || $after === null) { return $before === $after; }
		return $durable ? $after >= $before : $after === $before;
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
				self::epochCompatible($before['epoch'], $after['epoch'], $durable) && $after['until'] > time() &&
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
				// Strict graph readers need the current graph-node shape. A durable
				// historical file instead authenticates the original node revision;
				// ordinary redirect/model/namespace changes to another public source
				// must not veto that revision. The subject and historical/current
				// visibility checks remain mandatory, including the second read.
				if ((isset($pages[$id]) && $pages[$id] !== $current) ||
					(!$durable && isset($nodes[$id]) && ($current['namespace'] !== NS_MAIN ||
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
					if ($generation < $minimumEpoch || ($epoch !== null && !self::epochCompatible($epoch, $generation, $durable)) ||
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
