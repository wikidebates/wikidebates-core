<?php

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\Search\TemplateMigration;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

class MigrateSearchTemplates extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Preview or explicitly apply the five audited French search template adapters. Never deletes pages or changes forms.' );
		$this->addOption( 'preview', 'Create a new review/backup JSON file. No wiki edits.', false, true );
		$this->addOption( 'apply', 'Use the exact reviewed preview file.', false, true );
		$this->addOption( 'approve', 'Exact SHA-256 of the reviewed preview file.', false, true );
		$this->addOption( 'actor', 'Existing registered editor for the five revisions.', false, true );
		$this->addOption( 'write', 'Explicitly permit saving the reviewed revisions.' );
	}

	private function snapshot(): array {
		$services = MediaWikiServices::getInstance();
		$manifest = TemplateMigration::manifest();
		if ( WikiMap::getCurrentWikiId() !== $manifest['wiki'] ||
			$services->getContentLanguage()->getCode() !== $manifest['language'] ) {
			throw new RuntimeException( 'Only the audited French wiki is supported.' );
		}
		$lookup = $services->getRevisionLookup();
		$permissions = $services->getPermissionManager();
		$anon = $services->getUserFactory()->newAnonymous();
		$pages = [];
		foreach ( $manifest['templates'] as $name => $expected ) {
			$title = Title::makeTitle( NS_TEMPLATE, $name );
			$revision = $lookup->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
			if ( !$revision || $revision->getVisibility() !== 0 ||
				!$permissions->userCan( 'read', $anon, $title ) ) {
				throw new RuntimeException( "Unavailable template: $name" );
			}
			$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
			if ( !$content instanceof WikitextContent || $content->isRedirect() ) {
				throw new RuntimeException( "Expected a nonredirect wikitext template: $name" );
			}
			try {
				$pages[$name] = TemplateMigration::inspect(
					$expected, (int)$revision->getPageId(), (int)$revision->getId(), $content->getText()
				);
			} catch ( RuntimeException $e ) {
				throw new RuntimeException( "$name: " . $e->getMessage(), 0, $e );
			}
		}
		return [
			'version' => 1,
			'wiki' => $manifest['wiki'],
			'language' => $manifest['language'],
			'audit' => $manifest['exported_at'],
			'pages' => $pages,
		];
	}

	private function preview( string $path ): void {
		// Check all five before creating a preview. The reviewed file is also
		// the complete source backup for these five ordinary wiki revisions.
		$data = $this->snapshot();
		$json = json_encode( $data,
			JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n";
		$handle = fopen( $path, 'xb' );
		if ( !$handle ) {
			throw new RuntimeException( 'Preview file must be new.' );
		}
		try {
			if ( fwrite( $handle, $json ) !== strlen( $json ) || !fflush( $handle ) || !fsync( $handle ) ) {
				throw new RuntimeException( 'Incomplete preview file; discard it.' );
			}
		} finally {
			fclose( $handle );
		}
		foreach ( $data['pages'] as $name => $page ) {
			$this->output( "$name: {$page['status']} (revision {$page['revision_id']})\n" );
		}
		$this->output( "No wiki edits. Preview: $path\nSHA-256: " . hash( 'sha256', $json ) . "\n" );
	}

	private function applyPage( string $name, array $action, User $actor ): void {
		$services = MediaWikiServices::getInstance();
		$permissions = $services->getPermissionManager();
		$anon = $services->getUserFactory()->newAnonymous();
		$title = Title::makeTitle( NS_TEMPLATE, $name );
		$page = $services->getWikiPageFactory()->newFromID( $action['page_id'], IDBAccessObject::READ_LATEST );
		if ( !$page || !$page->getTitle()->equals( $title ) || $page->isRedirect() ||
			!$permissions->userCan( 'read', $anon, $title ) ||
			!$permissions->userCan( 'read', $actor, $title ) ||
			!$permissions->userCan( 'edit', $actor, $title ) ) {
			throw new RuntimeException( "Page unavailable or permission denied: $name" );
		}
		$updater = $page->newPageUpdater( $actor );
		$parent = $updater->grabParentRevision();
		$content = $parent?->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$parent || (int)$parent->getId() !== $action['revision_id'] ||
			$parent->getVisibility() !== 0 || !$content instanceof WikitextContent ||
			!hash_equals( $action['old_sha256'], hash( 'sha256', $content->getText() ) ) ) {
			throw new RuntimeException( "Concurrent change to $name; generate a new preview." );
		}
		$updater->setContent( SlotRecord::MAIN, new WikitextContent( $action['new_source'] ) );
		$flags = EDIT_UPDATE | EDIT_INTERNAL;
		$prepared = $updater->prepareUpdate( $flags );
		$preparedContent = $prepared->getRevision()->getContent( SlotRecord::MAIN );
		if ( $prepared->isRedirect() || !$preparedContent instanceof WikitextContent ||
			!hash_equals( $action['new_sha256'], hash( 'sha256', $preparedContent->getText() ) ) ) {
			throw new RuntimeException( "Pre-save transformations changed $name; no edit attempted." );
		}
		// A move or revision visibility change need not update page_latest.
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$row = $db->newSelectQueryBuilder()
			->select( [ 'p.page_namespace', 'p.page_title', 'p.page_latest', 'p.page_is_redirect', 'r.rev_deleted' ] )
			->from( 'page', 'p' )
			->join( 'revision', 'r', 'r.rev_id = p.page_latest AND r.rev_page = p.page_id' )
			->where( [ 'p.page_id' => $action['page_id'] ] )->caller( __METHOD__ )->fetchRow();
		if ( !$row || (int)$row->page_namespace !== NS_TEMPLATE ||
			$row->page_title !== $title->getDBkey() || (int)$row->page_is_redirect ||
			(int)$row->page_latest !== $action['revision_id'] || (int)$row->rev_deleted !== 0 ||
			!$permissions->userCan( 'edit', $actor, $title ) ) {
			throw new RuntimeException( "Live page changed: $name" );
		}
		$new = $updater->saveRevision(
			CommentStoreComment::newUnsavedComment( 'Migration du rendu de recherche vers PHP (#wksearch)' ),
			$flags
		);
		if ( !$updater->wasSuccessful() || !$updater->wasRevisionCreated() || !$new ) {
			throw new RuntimeException( "Save refused: $name" );
		}
		$saved = $new->getContent( SlotRecord::MAIN );
		if ( !$saved instanceof WikitextContent ||
			!hash_equals( $action['new_sha256'], hash( 'sha256', $saved->getText() ) ) ) {
			throw new RuntimeException( "Unexpected saved content: $name, revision " . $new->getId() );
		}
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$this->output( "$name: saved revision " . $new->getId() . "\n" );
		DeferredUpdates::doUpdates();
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	}

	private function apply( string $path ): void {
		if ( !$this->hasOption( 'write' ) || !$this->hasOption( 'approve' ) || !$this->hasOption( 'actor' ) ) {
			throw new RuntimeException( 'Apply requires --write, --approve and --actor after manual review.' );
		}
		$services = MediaWikiServices::getInstance();
		if ( $services->getReadOnlyMode()->isReadOnly() ) {
			throw new RuntimeException( 'Wiki is read-only.' );
		}
		if ( realpath( dirname( ( new ReflectionClass( TemplateMigration::class ) )->getFileName(), 3 ) ) !==
			realpath( dirname( __DIR__ ) ) ) {
			throw new RuntimeException( 'Deploy the matching extension before applying edits.' );
		}
		$size = filesize( $path );
		if ( $size === false || $size < 1 || $size > 1024 * 1024 ) {
			throw new RuntimeException( 'Invalid preview file size.' );
		}
		$json = file_get_contents( $path );
		if ( $json === false || !hash_equals( hash( 'sha256', $json ), $this->getOption( 'approve' ) ) ) {
			throw new RuntimeException( 'Preview checksum mismatch.' );
		}
		$approved = json_decode( $json, true, 32, JSON_THROW_ON_ERROR );
		$current = $this->snapshot();
		if ( $approved !== $current ) {
			throw new RuntimeException( 'The current sources differ from the approved plan. No edits made.' );
		}
		$actor = $services->getUserFactory()->newFromName( $this->getOption( 'actor' ) );
		if ( !$actor || !$actor->isRegistered() ) {
			throw new RuntimeException( 'Use an existing registered wiki editor.' );
		}
		$permissions = $services->getPermissionManager();
		foreach ( $current['pages'] as $name => $action ) {
			if ( $action['status'] === 'ready' &&
				!$permissions->userCan( 'edit', $actor, Title::makeTitle( NS_TEMPLATE, $name ) ) ) {
				throw new RuntimeException( "Permission denied before first write: $name" );
			}
		}
		foreach ( $current['pages'] as $name => $action ) {
			if ( $action['status'] === 'ready' ) {
				$this->applyPage( $name, $action, $actor );
			}
		}
		$this->output( "Migration complete. No forms, redirects or helper templates changed.\n" );
	}

	public function execute() {
		if ( $this->hasOption( 'preview' ) && !$this->hasOption( 'apply' ) && !$this->hasOption( 'write' ) ) {
			$this->preview( $this->getOption( 'preview' ) );
		} elseif ( $this->hasOption( 'apply' ) && !$this->hasOption( 'preview' ) ) {
			$this->apply( $this->getOption( 'apply' ) );
		} else {
			throw new RuntimeException( 'Use --preview FILE, or explicitly approve a reviewed file with --apply.' );
		}
	}
}

$maintClass = MigrateSearchTemplates::class;
require_once RUN_MAINTENANCE_IF_MAIN;
