<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/** CLI-only canonicalization of literal argument relation targets. */
final class ArgumentTargetMaintenance {
	private const BATCH = 100;
	private MediaWikiServices $services;
	private array $config;

	public function __construct( private IContextSource $context ) {
		if ( PHP_SAPI !== 'cli' || !$context->getUser()->isRegistered() ) {
			throw new \RuntimeException( 'An explicit registered maintenance actor is required.' );
		}
		$this->services = MediaWikiServices::getInstance();
		$config = AutoParentLink::supportedConfig( $this->services->getContentLanguage()->getCode() );
		if ( $config === null ) {
			throw new \RuntimeException( 'Unsupported content language.' );
		}
		$this->config = $config;
	}

	/**
	 * Native backlinks only shortlist possible parents. In a full audit,
	 * scan literal main-namespace pages even if their backlinks are stale.
	 */
	private function ids( int $after, int $limit, bool $allPages ): array {
		$db = $this->services->getConnectionProvider()->getPrimaryDatabase();
		$query = $db->newSelectQueryBuilder()->select( 'p.page_id' )->distinct()->from( 'page', 'p' )
			->where( [ 'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0 ] )
			->andWhere( $db->expr( 'p.page_id', '>', $after ) );
		if ( !$allPages ) {
			$query->join( 'pagelinks', 'pl', 'pl.pl_from = p.page_id' )
				->join( 'linktarget', 'lt', 'lt.lt_id = pl.pl_target_id' )
				->join( 'page', 'r', [ 'r.page_namespace = lt.lt_namespace', 'r.page_title = lt.lt_title' ] )
				->andWhere( [ 'r.page_namespace' => NS_MAIN, 'r.page_is_redirect' => 1 ] );
		}
		return array_map( 'intval', $query->orderBy( 'p.page_id' )->limit( $limit )
			->caller( __METHOD__ )->fetchFieldValues() );
	}

	private function allowed( Title $title ): bool {
		$permissions = $this->services->getPermissionManager();
		$actor = $this->context->getUser();
		return $title->getNamespace() === NS_MAIN &&
			$permissions->userCan( 'read', $this->services->getUserFactory()->newAnonymous(), $title ) &&
			$permissions->userCan( 'read', $actor, $title ) &&
			$permissions->userCan( 'edit', $actor, $title );
	}

	/** Read a plan; when locking, hold every rewritten alias and its target
	 * through the native edit transaction. No SMW or parser query is needed
	 * to identify a relation.
	 */
	public function plan( int $id, bool $locking = false ): ?array {
		$page = $this->services->getWikiPageFactory()->newFromID( $id, IDBAccessObject::READ_LATEST );
		if ( !$page || $page->isRedirect() || !$this->allowed( $page->getTitle() ) ) {
			return null;
		}
		$title = $page->getTitle();
		$flags = $locking ? IDBAccessObject::READ_LOCKING : IDBAccessObject::READ_LATEST;
		$revision = $this->services->getRevisionLookup()->getRevisionByTitle( $title, 0, $flags );
		$content = $revision?->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$revision || $revision->getPageId() !== $id || $revision->getVisibility() !== 0 ||
			!$content instanceof WikitextContent || $content->isRedirect() ) {
			return null;
		}
		$targets = [];
		$resolved = [];
		$db = $this->services->getConnectionProvider()->getPrimaryDatabase();
		$resolve = function ( string $name ) use ( $id, $flags, $db, &$targets, &$resolved ): ?string {
			$alias = ArgumentCandidates::title( $name );
			if ( !$alias ) {
				return null;
			}
			$key = $alias->getDBkey();
			if ( array_key_exists( $key, $resolved ) ) {
				return $resolved[$key];
			}
			$resolved[$key] = null;
			// Only actual redirect pages, not spelling variants of direct links.
			$isRedirect = $db->newSelectQueryBuilder()->select( 'page_is_redirect' )->from( 'page' )
				->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $key ] )
				->caller( __METHOD__ )->fetchField();
			if ( (int)$isRedirect !== 1 ) {
				return null;
			}
			$trace = [];
			$item = ArgumentCandidates::resolveArgument( $this->context, $alias, $this->config, $flags, $trace );
			if ( $item['status'] !== 'argument' || $item['title']->equals( $alias ) ||
				$item['revision']->getPageId() === $id || !ArgumentTitleUpdate::safeLabel( $item['title']->getText() ) ) {
				return null;
			}
			$targets[$key] = $trace;
			return $resolved[$key] = $item['title']->getText();
		};
		$source = $content->getText();
		$rewrite = ArgumentTitleUpdate::canonicalTargets( $source, $this->config, $resolve );
		if ( !$rewrite['changed'] ) {
			return null;
		}
		ksort( $targets );
		return [
			'id' => $id,
			'title' => $title->getText(),
			'revision' => (int)$revision->getId(),
			'old_hash' => hash( 'sha256', $source ),
			'new_hash' => hash( 'sha256', $rewrite['text'] ),
			'text' => $rewrite['text'],
			'count' => $rewrite['targetsChanged'],
			'roles' => $rewrite['roles'],
			'targets' => $targets,
		];
	}

	/** Summarize the distinct canonical destinations, not the old aliases. */
	private static function editSummary( array $plan ): string {
		$titles = [];
		foreach ( $plan['targets'] as $chain ) {
			$child = end( $chain );
			$titles[$child['id']] = Title::makeTitle( NS_MAIN, $child['title'] )->getText();
		}
		sort( $titles, SORT_STRING );
		$quoted = array_map( static fn ( string $title ): string =>
			wfMessage( 'wikidebates-argument-target-maintenance-summary-title', $title )->inContentLanguage()->plain(),
			$titles );
		$summary = wfMessage( 'wikidebates-argument-target-maintenance-summary', count( $titles ) )
			->rawParams( implode( ', ', $quoted ) )->inContentLanguage()->text();
		return ArgumentRename::sectionedSummary( $plan['roles'], $summary );
	}

	/** One independent native CAS edit. Never merge a stale plan. */
	public function apply( array $plan ): array {
		$services = $this->services;
		if ( $services->getReadOnlyMode()->isReadOnly() ) {
			throw new \RuntimeException( 'Wiki is read-only.' );
		}
		$factory = $services->getDBLoadBalancerFactory();
		$factory->commitPrimaryChanges( __METHOD__ );
		Title::clearCaches();
		$factory->beginPrimaryChanges( __METHOD__ );
		try {
			$fresh = $this->plan( $plan['id'], true );
			if ( $fresh !== $plan ) {
				$factory->rollbackPrimaryChanges( __METHOD__ );
				return [ 'status' => 'stale' ];
			}
			$page = $services->getWikiPageFactory()->newFromID( $plan['id'], IDBAccessObject::READ_LATEST );
			if ( !$page || !$this->allowed( $page->getTitle() ) || $page->getTitle()->getText() !== $plan['title'] ) {
				$factory->rollbackPrimaryChanges( __METHOD__ );
				return [ 'status' => 'stale' ];
			}
			$updater = $page->newPageUpdater( $this->context->getUser() );
			$revision = $updater->grabParentRevision();
			if ( !$revision || (int)$revision->getId() !== $plan['revision'] ) {
				$factory->rollbackPrimaryChanges( __METHOD__ );
				return [ 'status' => 'stale' ];
			}
			$updater->setContent( SlotRecord::MAIN, new WikitextContent( $plan['text'] ) );
			$flags = EDIT_UPDATE | EDIT_INTERNAL;
			$prepared = $updater->prepareUpdate( $flags );
			$preparedContent = $prepared->getRevision()->getContent( SlotRecord::MAIN );
			// Do not permit a native pre-save transformation of unrelated bytes.
			if ( $prepared->isRedirect() || !$preparedContent instanceof WikitextContent ||
				$preparedContent->getText() !== $plan['text'] ) {
				$factory->rollbackPrimaryChanges( __METHOD__ );
				return [ 'status' => 'presave_mismatch' ];
			}
			// The exact parent and all touched alias/target revision rows are
			// locked by the fresh plan. PageUpdater still performs its native CAS.
			$summary = self::editSummary( $plan );
			$saved = $updater->saveRevision( CommentStoreComment::newUnsavedComment( $summary ), $flags );
			if ( !$saved || !$updater->wasSuccessful() || !$updater->wasRevisionCreated() ) {
				$factory->rollbackPrimaryChanges( __METHOD__ );
				return [ 'status' => 'save_refused' ];
			}
			$savedContent = $saved->getContent( SlotRecord::MAIN );
			if ( !$savedContent instanceof WikitextContent || $savedContent->getText() !== $plan['text'] ) {
				throw new \RuntimeException( 'Native edit content differs from the verified plan.' );
			}
			$newRevision = (int)$saved->getId();
			$factory->commitPrimaryChanges( __METHOD__ );
		} catch ( \Throwable $e ) {
			$factory->rollbackPrimaryChanges( __METHOD__ );
			throw $e;
		}
		// The revision is committed. A later semantic failure must never
		// be treated as an uncommitted edit or cause a second revision.
		try {
			DeferredUpdates::doUpdates();
			$factory->commitPrimaryChanges( __METHOD__ );
			if ( NativeSemanticApi::available() ) {
				$source = [ 'title' => Title::newFromText( $plan['title'] ), 'id' => $plan['id'], 'revision' => $newRevision ];
				$children = [];
				foreach ( $plan['targets'] as $chain ) {
					$child = end( $chain );
					$children[$child['id']] = $child;
				}
				// Refresh the one saved parent before the affected children.
				// Reuse the same revision-checked PRESEND path as rename.
				$sources = [ $source ];
				foreach ( $children as $child ) {
					ArgumentSemanticRefresh::afterRename( Title::makeTitle( NS_MAIN, $child['title'] ), $child['id'], $sources );
					$sources = [];
				}
				DeferredUpdates::doUpdates();
				$factory->commitPrimaryChanges( __METHOD__ );
			}
		} catch ( \Throwable $e ) {
			$factory->rollbackPrimaryChanges( __METHOD__ );
			return [ 'status' => 'saved_refresh_error', 'new_revision' => $newRevision, 'error' => $e->getMessage() ];
		}
		return [ 'status' => 'saved', 'new_revision' => $newRevision ];
	}

	/** Dry-run by default, bounded batches, one edit per parent. */
	public function run( bool $write, int $after, int $limit, bool $allPages, callable $report ): array {
		if ( $after < 0 || $limit < 0 ) {
			throw new \InvalidArgumentException( 'Invalid cursor or limit.' );
		}
		$stats = [ 'scanned' => 0, 'eligible' => 0, 'saved' => 0, 'skipped' => 0, 'targets' => 0, 'after' => $after ];
		$factory = $this->services->getDBLoadBalancerFactory();
		while ( !$limit || $stats['scanned'] < $limit ) {
			$size = $limit ? min( self::BATCH, $limit - $stats['scanned'] ) : self::BATCH;
			$ids = $this->ids( $stats['after'], $size, $allPages );
			$factory->commitPrimaryChanges( __METHOD__ );
			if ( !$ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				Title::clearCaches();
				$plan = $this->plan( $id );
				$factory->commitPrimaryChanges( __METHOD__ );
				$stats['scanned']++;
				$stats['after'] = $id;
				if ( $plan === null ) {
					continue;
				}
				$stats['eligible']++;
				$stats['targets'] += $plan['count'];
				$event = $plan;
				unset( $event['text'] );
				$report( [ 'type' => $write ? 'attempt' : 'preview' ] + $event );
				if ( $write ) {
					$result = $this->apply( $plan );
					$report( [ 'type' => 'result', 'id' => $id ] + $result );
					$stats['saved'] += (int)in_array( $result['status'], [ 'saved', 'saved_refresh_error' ], true );
					$stats['skipped'] += (int)( $result['status'] !== 'saved' );
				}
			}
		}
		return $stats;
	}
}
