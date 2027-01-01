<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * An original sealed file can cross a native protection-only revision.
 * A matching content hash alone is insufficient: every intervening revision
 * must have a public native protection log association, the same page and
 * the exact same inherited slots. No edit, revert or move is inferred from
 * a comment. This proof is never used for fresh publication.
 */
final class ProtectionRevision {
	private const MAX_TRANSITIONS = 16;

	public static function matches(Title $title, array $original, array $current): bool {
		try {
			$page = $current['pageid'] ?? null;
			$from = $original['revision'] ?? null;
			$to = $current['revision'] ?? null;
			if (!$title->canExist() || $title->isExternal() || !is_int($page) || $page < 1 ||
				($original['pageid'] ?? null) !== $page || !is_int($from) || !is_int($to) ||
				$from < 1 || $from >= $to) {
				return false;
			}
			$services = MediaWikiServices::getInstance();
			// Custom read-related restriction types are outside this review.
			$types = $services->getMainConfig()->get('RestrictionTypes');
			if (!is_array($types) || array_diff($types, ['edit', 'move', 'create', 'upload'])) {
				return false;
			}
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT);
			if ($db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag(IDatabase::DBO_TRX)) {
				return false;
			}
			$ids = [$from];
			$revision = $to;
			for ($step = 0; $revision !== $from; $step++) {
				if ($step >= self::MAX_TRANSITIONS || $revision < $from) { return false; }
				$row = $db->selectRow('revision', ['rev_parent_id'],
					['rev_id' => $revision, 'rev_page' => $page, 'rev_deleted' => 0], __METHOD__);
				if (!$row) { return false; }
				$parent = (int)$row->rev_parent_id;
				if ($parent < $from || $parent >= $revision) { return false; }
				// WikiPage::updateRestrictions binds each null revision to
				// its own native log through ManualLogEntry::setAssociatedRevId.
				$log = $db->selectRow(['logging', 'log_search'], ['log_id'],
					['ls_field' => 'associated_rev_id', 'ls_value' => (string)$revision,
						'log_type' => 'protect', 'log_action' => ['protect', 'modify', 'unprotect'],
						'log_page' => $page, 'log_namespace' => $title->getNamespace(),
						'log_title' => $title->getDBkey(), 'log_deleted' => 0],
					__METHOD__, [], ['log_search' => ['JOIN', 'ls_log_id = log_id']]);
				if (!$log) { return false; }
				$ids[] = $revision;
				$revision = $parent;
			}
			// Also reject hidden or moved original revisions and any changed
			// non-main slot. Identical origins/content IDs are stronger than
			// equal text SHA1s and exclude arbitrary recreated content.
			$slots = [];
			$rows = $db->select(['revision', 'slots'],
				['rev_id', 'slot_role_id', 'slot_content_id', 'slot_origin'],
				['rev_id' => $ids, 'rev_page' => $page, 'rev_deleted' => 0],
				__METHOD__, [], ['slots' => ['JOIN', 'slot_revision_id = rev_id']]);
			foreach ($rows as $row) {
				$id = (int)$row->rev_id;
				$role = (int)$row->slot_role_id;
				$content = (int)$row->slot_content_id;
				$origin = (int)$row->slot_origin;
				if ($role < 1 || $content < 1 || $origin < 1 || isset($slots[$id][$role])) { return false; }
				$slots[$id][$role] = [$content, $origin];
			}
			if (count($slots) !== count($ids)) { return false; }
			foreach ($ids as $id) {
				if (empty($slots[$id])) { return false; }
				ksort($slots[$id], SORT_NUMERIC);
				if ($slots[$id] !== $slots[$from]) { return false; }
			}
			return !$db->trxLevel() && !$db->getFlag(IDatabase::DBO_TRX);
		} catch (\Throwable $error) {
			return false;
		}
	}
}
