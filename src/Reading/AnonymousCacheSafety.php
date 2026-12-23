<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;

/**
 * Fail-closed PRIMARY-DB visibility for anonymous files and fragments.
 *
 * A revision can be hidden without changing page_latest or page_touched.
 * A title can move while the replica still resolves an old identity.
 */
final class AnonymousCacheSafety {
	private const PAGE_FIELDS = [
		'page_id', 'page_namespace', 'page_title', 'page_latest',
		'page_touched', 'page_is_redirect'
	];

	/**
	 * @return string|null Hash of an existing publicly readable PRIMARY page.
	 */
	public static function fingerprint(int $pageId): ?string {
		if ($pageId < 1) {
			throw new \InvalidArgumentException('Expected positive page ID');
		}
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$page = self::selectCurrentPage($db, ['page_id' => $pageId]);
		return self::isPublic($page, $services) ? self::pageFingerprint($page) : null;
	}

	/**
	 * Historical preparation boundary: validate the expected revision and
	 * public fingerprint from the same fresh PRIMARY row. This is not a
	 * memoized admission proof; callers must repeat it at each boundary.
	 */
	public static function matchesFingerprint(int $pageId, int $revisionId, string $expected): bool {
		if ($pageId < 1 || $revisionId < 1 || !preg_match('/\A[0-9a-f]{64}\z/D', $expected)) {
			return false;
		}
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$page = self::selectCurrentPage($db, ['page_id' => $pageId, 'page_latest' => $revisionId]);
		return self::isPublic($page, $services) && hash_equals(self::pageFingerprint($page), $expected);
	}

	/**
	 * Resolve the name on PRIMARY, not a possibly stale Title/LinkCache ID.
	 * This is deliberately conservative: metadata-only RevDel also vetoes a
	 * previously generated shared HTML file.
	 *
	 * @return array{fingerprint:string,pageId:int,revisionId:int,touched:string}|null
	 */
	public static function forTitle(Title $title): ?array {
		$page = self::publicPageForTitle($title);
		return $page === null ? null : self::identity($page);
	}

	/**
	 * Batched PRIMARY snapshots, preserving input keys and distinguishing
	 * absence from an existing but non-public (or inconsistent) page.
	 * The left join is important: a page lacking its current revision
	 * must not be certified as a missing transclusion.
	 *
	 * @param array<int,Title> $titles
	 * @return array<int,array> Each entry has status missing, not-public,
	 *   or public with the exact same identity as forTitle().
	 */
	public static function forTitles(array $titles): array {
		if ($titles === []) {
			return [];
		}
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$result = [];
		// Bound SQL statement size even on unusually large transclusion lists.
		foreach (array_chunk($titles, 500, true) as $chunk) {
			$names = [];
			foreach ($chunk as $title) {
				if ($title->canExist()) {
					$names[$title->getNamespace()][$title->getDBkey()] = true;
				}
			}
			$pages = [];
			if ($names !== []) {
				$rows = $db->newSelectQueryBuilder()
					->select(array_merge(self::PAGE_FIELDS, ['rev_deleted']))
					->from('page')
					->leftJoin('revision', null, 'rev_id = page_latest AND rev_page = page_id')
					->where($db->makeWhereFrom2d($names, 'page_namespace', 'page_title'))
					->caller(__METHOD__)->fetchResultSet();
				foreach ($rows as $row) {
					$pages[$row->page_namespace][$row->page_title] = $row;
				}
			}
			foreach ($chunk as $key => $title) {
				if (!$title->canExist()) {
					$result[$key] = ['status' => 'not-public'];
					continue;
				}
				$page = $pages[$title->getNamespace()][$title->getDBkey()] ?? null;
				if ($page === null) {
					$result[$key] = ['status' => 'missing'];
				} elseif (self::isPublic($page, $services)) {
					$result[$key] = ['status' => 'public', 'identity' => self::identity($page)];
				} else {
					$result[$key] = ['status' => 'not-public'];
				}
			}
		}
		return $result;
	}

	private static function identity($page): array {
		return [
			'fingerprint' => self::pageFingerprint($page),
			'pageId' => (int)$page->page_id,
			'revisionId' => (int)$page->page_latest,
			'touched' => (string)$page->page_touched
		];
	}

	/**
	 * The page/revision actually served must match the PRIMARY identity even
	 * if the caller has a stale replica Page or Title object.
	 */
	public static function matchesView(Title $title, int $revisionId, string $touched): bool {
		$page = self::publicPageForTitle($title);
		return $page !== null && (int)$page->page_latest === $revisionId &&
			(string)$page->page_touched === $touched;
	}

	/** Keep the exact same visibility guard for both fingerprint and boolean callers. */
	private static function publicPageForTitle(Title $title): ?object {
		if (!$title->canExist()) { return null; }
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$page = self::selectCurrentPage($db, [
			'page_namespace' => $title->getNamespace(),
			'page_title' => $title->getDBkey()
		]);
		return self::isPublic($page, $services) ? $page : null;
	}

	/**
	 * Fetch page identity and latest revision visibility in one PRIMARY query.
	 * One joined snapshot also avoids mixing metadata from two separate reads.
	 */
	private static function selectCurrentPage($db, array $conditions) {
		return $db->selectRow(
			['page', 'revision'],
			array_merge(self::PAGE_FIELDS, ['rev_deleted']),
			$conditions,
			__METHOD__,
			[],
			['revision' => ['JOIN', 'rev_id = page_latest AND rev_page = page_id']]
		);
	}

	private static function isPublic($page, $services): bool {
		if (!$page || (int)$page->page_id < 1 || (int)$page->page_latest < 1 ||
			!isset($page->rev_deleted) || (int)$page->rev_deleted !== 0) {
			return false;
		}
		$id = (int)$page->page_id;
		$title = Title::newFromRow($page);
		if (!$title || !$title->canExist() || $title->getArticleID() !== $id ||
			!$services->getPermissionManager()->userCan(
				'read', $services->getUserFactory()->newAnonymous(), $title
			)) {
			return false;
		}
		return true;
	}

	private static function pageFingerprint($page): string {
		return hash('sha256', json_encode([
			(int)$page->page_id, (int)$page->page_latest, (int)$page->page_namespace,
			(string)$page->page_title, (string)$page->page_touched,
			(int)$page->page_is_redirect
		], JSON_THROW_ON_ERROR));
	}
}
