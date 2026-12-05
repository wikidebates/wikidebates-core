<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Linker\LinkTarget;
use MediaWiki\Revision\RevisionRecord;
use Wikimedia\Rdbms\IDatabase;

require_once __DIR__ . '/argumentGraphCentralJournal.php';

/**
 * Experimental capture of core operations with pre-commit hooks in MW 1.43.
 *
 * Not registered in extension.json. The isolated test explicitly attaches
 * the handlers. This is intentionally NOT comprehensive mutation coverage:
 * deletion, visibility, imports, slot changes and other paths still
 * require a proven write boundary. A late notification is not a seal.
 */
final class GraphMutationCapture {
	public function __construct( private readonly IDatabase $db ) {
	}

	private static function identity( LinkTarget $title, int $id ): array {
		return [
			'namespace' => $title->getNamespace(),
			'title' => $title->getDBkey(),
			'page' => $id,
		];
	}

	/** PageUpdater calls this inside its main edit transaction. */
	public function onRevisionFromEditComplete(
		$wikiPage, RevisionRecord $revision, $originalRevId, $user, array &$tags
	): void {
		GraphCentralJournal::record( $this->db, [
			self::identity( $revision->getPageAsLinkTarget(), $revision->getPageId() ),
		] );
	}

	/** Record both names of the moved page and any separately created redirect. */
	public function onPageMoveCompleting(
		LinkTarget $old, LinkTarget $new, $user, $pageId, $redirectId, $reason, $revision
	): void {
		$changes = [
			self::identity( $old, (int)$pageId ),
			self::identity( $new, (int)$pageId ),
		];
		if ( (int)$redirectId > 0 ) {
			$changes[] = self::identity( $old, (int)$redirectId );
		}
		GraphCentralJournal::record( $this->db, $changes );
	}

	/** UndeletePage inserts restored revisions inside its main atomic section. */
	public function onRevisionUndeleted( RevisionRecord $revision, $oldPageId ): void {
		$title = $revision->getPageAsLinkTarget();
		$changes = [ self::identity( $title, $revision->getPageId() ) ];
		if ( (int)$oldPageId > 0 && (int)$oldPageId !== $revision->getPageId() ) {
			$changes[] = self::identity( $title, (int)$oldPageId );
		}
		GraphCentralJournal::record( $this->db, $changes );
	}

	/** MergeHistory calls this before ending its main atomic section. */
	public function onArticleMergeComplete( LinkTarget $source, LinkTarget $destination ): void {
		$changes = [];
		foreach ( [ $source, $destination ] as $title ) {
			$id = $this->db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
				->where( [ 'page_namespace' => $title->getNamespace(), 'page_title' => $title->getDBkey() ] )
				->forUpdate()->caller( __METHOD__ )->fetchField();
			if ( $id === false || (int)$id < 1 ) {
				// A full merge can remove the source; never guess its identity.
				GraphCentralJournal::invalidateAll( $this->db );
				return;
			}
			$changes[] = self::identity( $title, (int)$id );
		}
		GraphCentralJournal::record( $this->db, $changes );
	}
}
