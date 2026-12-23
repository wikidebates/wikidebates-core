<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

/** Apply one explicitly reviewed transformation through MediaWiki's normal edit path. */
final class CorrectionWriter {
	public static function apply( int $id, array $action, string $language, User $actor, string $approval ): array {
		$services = MediaWikiServices::getInstance();
		if ( $services->getReadOnlyMode()->isReadOnly() ) {
			throw new \RuntimeException( 'Wiki is read-only.' );
		}
		$factory = $services->getWikiPageFactory();
		$page = $factory->newFromID( $id, IDBAccessObject::READ_LATEST );
		if ( !$page || $page->getTitle()->getNamespace() !== NS_MAIN || $page->isRedirect() ) {
			return [ 'status' => 'stale_or_unavailable' ];
		}
		$title = $page->getTitle();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		if ( !$actor->isRegistered() ||
			!$permissions->userCan( 'read', $anonymous, $title ) ||
			!$permissions->userCan( 'read', $actor, $title ) ||
			!$permissions->userCan( 'edit', $actor, $title ) ) {
			return [ 'status' => 'permission_denied' ];
		}
		// Native PageUpdater remembers the current parent revision and will
		// reject any edit that races with saveRevision (no merge or retry).
		$updater = $page->newPageUpdater( $actor );
		$revision = $updater->grabParentRevision();
		if ( !$revision || (int)$revision->getPageId() !== $id ||
			(int)$revision->getId() !== $action['revision'] ||
			$revision->getVisibility() !== 0 ) {
			return [ 'status' => 'stale_or_unavailable' ];
		}
		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$content instanceof WikitextContent ||
			hash( 'sha256', $content->getText() ) !== $action['old_sha256'] ) {
			return [ 'status' => 'content_mismatch' ];
		}
		try {
			$rewrite = Reconciliation::rewrite( $content->getText(), $language, $action['rules'] );
		} catch ( \RuntimeException $e ) {
			return [ 'status' => 'rewrite_refused' ];
		}
		if ( hash( 'sha256', $rewrite['text'] ) !== $action['new_sha256'] ||
			$rewrite['occurrences'] !== $action['occurrences'] ) {
			return [ 'status' => 'preview_mismatch' ];
		}

		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $rewrite['text'] ) );
		$flags = EDIT_UPDATE | EDIT_INTERNAL;
		if ( $permissions->userHasRight( $actor, 'bot' ) ) {
			$flags |= EDIT_FORCE_BOT;
		}
		// Native pre-save transformations can expand signatures/subst and
		// change unrelated bytes. Refuse rather than publish any such change.
		$prepared = $updater->prepareUpdate( $flags );
		$preparedContent = $prepared->getRevision()->getContent( SlotRecord::MAIN );
		if ( $prepared->isRedirect() || !$preparedContent instanceof WikitextContent ||
			hash( 'sha256', $preparedContent->getText() ) !== $action['new_sha256'] ) {
			return [ 'status' => 'presave_mismatch' ];
		}

		// A move or revision visibility change need not change page_latest.
		// Recheck the live primary row immediately before the native CAS edit.
		$db = ReferenceIndex::database();
		$current = $db->newSelectQueryBuilder()
			->select( [ 'p.page_namespace', 'p.page_title', 'p.page_is_redirect', 'p.page_latest', 'r.rev_deleted' ] )
			->from( 'page', 'p' )
			->join( 'revision', 'r', 'r.rev_id = p.page_latest AND r.rev_page = p.page_id' )
			->where( [ 'p.page_id' => $id ] )->caller( __METHOD__ )->fetchRow();
		if ( !$current || (int)$current->page_namespace !== NS_MAIN ||
			$current->page_title !== $title->getDBkey() || (int)$current->page_is_redirect ||
			(int)$current->page_latest !== $action['revision'] || (int)$current->rev_deleted !== 0 ||
			!$permissions->userCan( 'read', $anonymous, $title ) ||
			!$permissions->userCan( 'read', $actor, $title ) ||
			!$permissions->userCan( 'edit', $actor, $title ) ) {
			return [ 'status' => 'stale_or_unavailable' ];
		}
		$summary = ReferenceFormatting::summary(
			ReferenceExtractor::scan( $content->getText(), $language )['occurrences'], $action['rules'], $language
		);
		$new = $updater->saveRevision( CommentStoreComment::newUnsavedComment( $summary ), $flags );
		if ( !$updater->wasSuccessful() || !$updater->wasRevisionCreated() || !$new ) {
			return [ 'status' => 'save_refused' ];
		}
		$saved = $new->getContent( SlotRecord::MAIN );
		return [
			'status' => $saved instanceof WikitextContent &&
				hash( 'sha256', $saved->getText() ) === $action['new_sha256'] ? 'saved' : 'saved_unexpected_content',
			'new_revision' => (int)$new->getId(),
			'occurrences' => $action['occurrences'],
		];
	}
}
