<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\MediaWikiServices;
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

	/** The exact ParserOutput that supplied the published bytes. */
	public static function capture(ParserOutput $output): ?array {
		try {
			if ($output->getLinkList(ParserOutputLinkTypes::MEDIA) !== []) {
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
				if (!is_int($id) || !is_int($revision) || $link->isExternal()) {
					return null;
				}
				// A genuinely missing transclusion incorporates no revision.
				if ($id === 0 && $revision === 0) { continue; }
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
		if ($sources === []) { return true; }
		try {
			$services = MediaWikiServices::getInstance();
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT);
			if ($db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag(IDatabase::DBO_TRX)) {
				return false;
			}
			$before = self::observe($db, $sources);
			if ($before === null) { return false; }
			$permission = $services->getPermissionManager();
			$anonymous = $services->getUserFactory()->newAnonymous();
			foreach ($sources as $source) {
				$row = $before[$source['revision']];
				foreach ([$source, $row] as $location) {
					$title = Title::makeTitleSafe($location['namespace'], $location['title']);
					if (!$title || $title->getDBkey() !== $location['title'] ||
						$title->getNamespace() !== $location['namespace'] ||
						!$permission->userCan('read', $anonymous, $title)) {
						return false;
					}
				}
			}
			return self::observe($db, $sources) === $before &&
				!$db->trxLevel() && !$db->getFlag(IDatabase::DBO_TRX);
		} catch (\Throwable $error) {
			return false;
		}
	}

	private static function observe(IDatabase $db, array $sources): ?array {
		$result = [];
		foreach (array_chunk($sources, 250) as $chunk) {
			$byRevision = array_column($chunk, null, 'revision');
			$rows = $db->newSelectQueryBuilder()->select([
				'p.page_id', 'p.page_namespace', 'p.page_title', 'p.page_latest',
				'p.page_touched', 'r_old.rev_id',
			])->from('page', 'p')
				->join('revision', 'r_old', 'r_old.rev_page=p.page_id')
				->join('revision', 'r_live', 'r_live.rev_id=p.page_latest AND r_live.rev_page=p.page_id')
				->where(['r_old.rev_id' => array_keys($byRevision),
					'r_old.rev_deleted' => 0, 'r_live.rev_deleted' => 0])
				->caller(__METHOD__)->fetchResultSet();
			foreach ($rows as $row) {
				$rev = (int)$row->rev_id;
				if (!isset($byRevision[$rev]) || isset($result[$rev]) ||
					(int)$row->page_id !== $byRevision[$rev]['pageid']) {
					return null;
				}
				$result[$rev] = ['namespace' => (int)$row->page_namespace,
					'title' => (string)$row->page_title, 'latest' => (int)$row->page_latest,
					'touched' => (string)$row->page_touched];
			}
		}
		ksort($result, SORT_NUMERIC);
		return count($result) === count($sources) ? $result : null;
	}
}
