<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use MediaWiki\Content\WikitextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IDatabase;

/** One deferred refresh pair, never a persistent or cross-request cache. */
final class IndexSource {
	private ?array $identity = null;
	private ?ReferenceSource $source = null;

	public static function page( IDatabase $db, int $pageId, bool $lock ): ?object {
		$query = $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest', 'page_is_redirect' ] )
			->from( 'page' )->where( [ 'page_id' => $pageId ] )->caller( __METHOD__ );
		if ( $lock ) {
			$query->forUpdate();
		}
		return $query->fetchRow() ?: null;
	}

	/** Recheck the locked current page, anonymous access and revision visibility
	 * independently in each index. Only reuse successfully read immutable text.
	 */
	public function read( ?object $page ): ?ReferenceSource {
		if ( !$page || (int)$page->page_namespace !== NS_MAIN ||
			(int)$page->page_is_redirect || (int)$page->page_latest <= 0 ) {
			return null;
		}
		$services = MediaWikiServices::getInstance();
		$title = Title::makeTitle( NS_MAIN, $page->page_title );
		$anonymous = $services->getUserFactory()->newAnonymous();
		if ( !$services->getPermissionManager()->userCan( 'read', $anonymous, $title ) ) {
			return null;
		}
		$revision = $services->getRevisionLookup()->getRevisionById(
			(int)$page->page_latest, IDBAccessObject::READ_LATEST
		);
		if ( !$revision || $revision->getPageId() !== (int)$page->page_id ||
			$revision->getVisibility() !== 0 ) {
			return null;
		}
		$identity = [ (int)$page->page_id, (int)$page->page_latest ];
		if ( $this->identity === $identity ) {
			return $this->source;
		}
		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$content instanceof WikitextContent ) {
			return null;
		}
		$this->source = new ReferenceSource( $content->getText() );
		$this->identity = $identity;
		return $this->source;
	}
}
