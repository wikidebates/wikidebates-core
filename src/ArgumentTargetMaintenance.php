<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

/** CLI-only canonicalization of literal argument relation targets. */
final class ArgumentTargetMaintenance {
	private const BATCH = 100;
	// Exact language-specific comments; no section prefix or count suffix.
	private const DISPLAYED_TITLE_MIGRATION_SUMMARIES = [
		'fr' => 'Suppression du paramètre « titre-affiché » identique au nom de la page (simplification du wikicode)',
		'en' => 'Removal of the "displayed-title" parameter identical to the page name (wikitext simplification)',
	];
	private MediaWikiServices $services;
	private array $config;

	public function __construct( private IContextSource $context, private bool $auditDisplayedTitles = false,
		private bool $migrateDisplayedTitles = false
	) {
		if ( $auditDisplayedTitles && $migrateDisplayedTitles ) {
			throw new \InvalidArgumentException( 'Audit and migration modes are mutually exclusive.' );
		}
		if ( PHP_SAPI !== 'cli' || ( !$auditDisplayedTitles && !$context->getUser()->isRegistered() ) ) {
			throw new \RuntimeException( 'An explicit registered maintenance actor is required.' );
		}
		$this->services = MediaWikiServices::getInstance();
		$this->assertDisplayedTitleActor();
		$config = AutoParentLink::supportedConfig( $this->services->getContentLanguage()->getCode() );
		if ( $config === null ) {
			throw new \RuntimeException( 'Unsupported content language.' );
		}
		$this->config = $config;
	}

	/** A migration must use the existing bot account, never create or promote it. */
	private function assertDisplayedTitleActor(): void {
		if ( !$this->migrateDisplayedTitles ) {
			return;
		}
		$actor = $this->context->getUser();
		if ( !$actor->isRegistered() || $actor->getName() !== 'Wikirobot' ||
			!$this->services->getPermissionManager()->userHasRight( $actor, 'bot' ) ) {
			throw new \RuntimeException( 'Displayed-title migration requires the registered Wikirobot with bot right.' );
		}
	}

	private function displayedTitleMode(): bool {
		return $this->auditDisplayedTitles || $this->migrateDisplayedTitles;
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
			( $this->auditDisplayedTitles || $permissions->userCan( 'edit', $actor, $title ) );
	}

	/** Read a plan; when locking, hold every rewritten alias and its target
	 * through the native edit transaction. No SMW or parser query is needed
	 * to identify a relation.
	 */
	public function plan( int $id, bool $locking = false ): ?array {
		if ( $this->auditDisplayedTitles && $locking ) {
			throw new \InvalidArgumentException( 'Displayed-title census does not acquire write locks.' );
		}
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
			if ( $this->displayedTitleMode() && $alias->getText() !== $name ) {
				return null;
			}
			$key = $alias->getDBkey();
			if ( array_key_exists( $key, $resolved ) ) {
				return $resolved[$key];
			}
			$resolved[$key] = null;
			if ( $this->displayedTitleMode() ) {
				$trace = [];
				$item = ArgumentCandidates::resolveArgument( $this->context, $alias, $this->config, $flags, $trace );
				if ( $item['status'] !== 'argument' || count( $trace ) !== 1 ||
					$item['title']->getText() !== $name || $item['revision']->getPageId() === $id ) {
					return null;
				}
				$targets[$key] = $trace;
				return $resolved[$key] = $name;
			}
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
		$rewrite = $this->displayedTitleMode() ?
			ArgumentTitleUpdate::redundantDisplayedTitles( $source, $this->config, $resolve ) :
			ArgumentTitleUpdate::canonicalTargets( $source, $this->config, $resolve );
		if ( !$rewrite['changed'] && !$this->displayedTitleMode() ) {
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
			'count' => $this->displayedTitleMode() ? $rewrite['labelsChanged'] : $rewrite['targetsChanged'],
			'roles' => $rewrite['roles'],
			'targets' => $targets,
		] + ( $this->displayedTitleMode() ? [ 'audit' => $rewrite['audit'],
			'migration' => $this->migrateDisplayedTitles ] : [] );
	}

	/** Summarize the distinct canonical destinations, not the old aliases. */
	private static function editSummary( array $plan ): string {
		if ( ( $plan['migration'] ?? false ) === true ) {
			return self::DISPLAYED_TITLE_MIGRATION_SUMMARIES[
				MediaWikiServices::getInstance()->getContentLanguage()->getCode()
			] ?? throw new \RuntimeException( 'Unsupported migration summary language.' );
		}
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
		if ( $this->displayedTitleMode() || isset( $plan['audit'] ) || isset( $plan['migration'] ) ) {
			throw new \RuntimeException( 'Displayed-title plans require the separately reviewed migration path.' );
		}
		return $this->savePlan( $plan );
	}

	private function savePlan( array $plan ): array {
		$this->assertDisplayedTitleActor();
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
			if ( $this->context->getUser()->getName() === 'Wikirobot' ) {
				if ( !$services->getPermissionManager()->userHasRight( $this->context->getUser(), 'bot' ) ) {
					throw new \RuntimeException( 'Wikirobot maintenance edits require the bot right.' );
				}
				$flags |= EDIT_FORCE_BOT;
			}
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
		// The revision is committed. A later refresh failure must never
		// be treated as an uncommitted edit or cause a second revision.
		try {
			DeferredUpdates::doUpdates();
			$factory->commitPrimaryChanges( __METHOD__ );
			if ( $this->migrateDisplayedTitles ) {
				// DeferredUpdates can log an error without throwing in a CLI
				// process. A committed revision alone is not a verified bot edit.
				// Observe the exact native RecentChanges record, never recreate it.
				$this->assertNativeMigrationReceipt( $saved, $plan['id'], $plan['revision'], $summary );
				$factory->commitPrimaryChanges( __METHOD__ );
			}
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
				ArgumentRelationRefresh::afterRename( Title::makeTitle( NS_MAIN, $child['title'] ), $child['id'], $sources );
				$sources = [];
			}
			DeferredUpdates::doUpdates();
			$factory->commitPrimaryChanges( __METHOD__ );
		} catch ( \Throwable $e ) {
			$factory->rollbackPrimaryChanges( __METHOD__ );
			return [ 'status' => 'saved_refresh_error', 'new_revision' => $newRevision, 'error' => $e->getMessage() ];
		}
		return [ 'status' => 'saved', 'new_revision' => $newRevision ];
	}


	/** Check the native committed identity and RecentChanges without changing either. */
	private function assertNativeMigrationReceipt( RevisionRecord $saved, int $id, int $parent, string $summary ): void {
		$actor = $this->context->getUser();
		$author = $saved->getUser();
		if ( !$author || $author->getId() !== $actor->getId() ||
			$author->getName() !== $actor->getName() || $saved->getComment()->text !== $summary ||
			(int)$saved->getParentId() !== $parent ) {
			throw new \RuntimeException( 'Committed migration revision metadata mismatch.' );
		}
		$rc = $this->services->getConnectionProvider()->getPrimaryDatabase()->newSelectQueryBuilder()
			->select( [ 'rc_bot', 'actor_user' ] )->from( 'recentchanges' )
			->join( 'actor', 'a', 'rc_actor=a.actor_id' )
			->where( [
				'rc_source' => 'mw.edit', 'rc_cur_id' => $id,
				'rc_this_oldid' => $saved->getId(), 'rc_last_oldid' => $parent,
			] )->limit( 2 )->caller( __METHOD__ )->fetchResultSet();
		$rows = [];
		foreach ( $rc as $row ) {
			$rows[] = [ (int)$row->rc_bot, (int)$row->actor_user ];
		}
		if ( $rows !== [ [ 1, (int)$actor->getId() ] ] ) {
			throw new \RuntimeException( 'Committed migration lacks exact native bot RecentChanges metadata.' );
		}
	}

	/**
	 * Recover only the exact attempted revision, never infer success from a clean
	 * preview. Refuse later edits, missing native RC, wrong author or changed bytes.
	 * Returns not-saved only if the original public revision is still current.
	 */
	public function inspectDisplayedTitleAttempt( array $attempt ): array {
		$this->assertDisplayedTitleActor();
		if ( !$this->migrateDisplayedTitles || !is_int( $attempt['id'] ?? null ) ||
			!is_int( $attempt['revision'] ?? null ) ||
			!preg_match( '/\A[a-f0-9]{64}\z/D', $attempt['old_hash'] ?? '' ) ||
			!preg_match( '/\A[a-f0-9]{64}\z/D', $attempt['new_hash'] ?? '' ) ) {
			throw new \InvalidArgumentException( 'Invalid attempt receipt.' );
		}
		$factory = $this->services->getDBLoadBalancerFactory();
		$factory->commitPrimaryChanges( __METHOD__ );
		Title::clearCaches();
		try {
			$id = $attempt['id'];
			$page = $this->services->getWikiPageFactory()->newFromID( $id, IDBAccessObject::READ_LATEST );
			if ( !$page || $page->isRedirect() || !$this->allowed( $page->getTitle() ) ) {
				throw new \RuntimeException( 'Attempt source unavailable.' );
			}
			$lookup = $this->services->getRevisionLookup();
			$current = $lookup->getRevisionByTitle( $page->getTitle(), 0, IDBAccessObject::READ_LATEST );
			$old = $lookup->getRevisionById( $attempt['revision'], IDBAccessObject::READ_LATEST );
			$matches = static function ( ?RevisionRecord $revision, string $hash ) use ( $id ): bool {
				$content = $revision?->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
				return $revision && $revision->getPageId() === $id && $revision->getVisibility() === 0 &&
					$content instanceof WikitextContent && hash( 'sha256', $content->getText() ) === $hash;
			};
			if ( !$matches( $old, $attempt['old_hash'] ) ) {
				throw new \RuntimeException( 'Original revision cannot be verified.' );
			}
			if ( $current && $current->getId() === $attempt['revision'] &&
				$matches( $current, $attempt['old_hash'] ) ) {
				return [ 'status' => 'not-saved', 'revision' => $attempt['revision'] ];
			}
			if ( !$matches( $current, $attempt['new_hash'] ) ) {
				throw new \RuntimeException( 'Current revision differs from attempted source and destination.' );
			}
			$this->assertNativeMigrationReceipt( $current, $id, $attempt['revision'],
				self::editSummary( [ 'migration' => true ] ) );
			return [ 'status' => 'committed', 'revision' => (int)$current->getId() ];
		} finally {
			$factory->commitPrimaryChanges( __METHOD__ );
		}
	}

	/**
	 * The caller must be a reviewed maintenance adapter. This stage does not
	 * expose a production write command, authorization or an MCP operation.
	 * The batch fingerprint binds the actual public revision evidence and
	 * editable actor, not a caller-supplied list of source edits.
	 */
	private function displayedTitleBatch( string $wiki, int $after, int $limit ): array {
		if ( !$this->migrateDisplayedTitles || $wiki !== WikiMap::getCurrentWikiId() ||
			$after < 0 || $limit < 1 || $limit > 25 ) {
			throw new \InvalidArgumentException( 'Invalid displayed-title migration mode, wiki or range.' );
		}
		$this->assertDisplayedTitleActor();
		$actor = $this->context->getUser();
		$factory = $this->services->getDBLoadBalancerFactory();
		$ids = $this->ids( $after, $limit, true );
		$factory->commitPrimaryChanges( __METHOD__ );
		$plans = [];
		$observed = [];
		$bytes = 0;
		foreach ( $ids as $id ) {
			Title::clearCaches();
			$plan = $this->plan( $id );
			$factory->commitPrimaryChanges( __METHOD__ );
			if ( $plan === null ) {
				$observed[] = [ 'id' => $id, 'status' => 'unavailable-or-not-editable' ];
				continue;
			}
			$event = $plan;
			unset( $event['text'] );
			$observed[] = $event;
			if ( $plan['count'] > 0 ) {
				$bytes += strlen( $plan['text'] );
				if ( $bytes > 8 * 1024 * 1024 ) {
					throw new \RuntimeException( 'Displayed-title batch exceeds its source byte budget.' );
				}
				$plans[] = $plan;
			}
		}
		$review = [
			'contract' => 'wikidebates-redundant-displayed-titles-v1',
			'wiki' => $wiki,
			'actor' => [ 'id' => $actor->getId(), 'name' => $actor->getName() ],
			'start_after' => $after,
			'limit' => $limit,
			'scanned' => count( $ids ),
			'next_after' => $ids ? end( $ids ) : $after,
			'end_reached' => count( $ids ) < $limit,
			'eligible' => count( $plans ),
			'candidate_removals' => array_sum( array_column( $plans, 'count' ) ),
			'pages' => $observed,
		];
		$review['review_sha256'] = hash( 'sha256', json_encode( $review, JSON_THROW_ON_ERROR |
			JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) );
		return [ $review, $plans ];
	}

	public function previewDisplayedTitleBatch( string $wiki, int $after, int $limit ): array {
		return $this->displayedTitleBatch( $wiki, $after, $limit )[0];
	}

	/**
	 * An independently authorized adapter must supply a real fresh health
	 * gate; a matching digest by itself is not authorization. The current
	 * integration uses a disposable lab, not a production adapter.
	 * Stop after the first stale plan, refusal or health regression.
	 */
	public function executeReviewedDisplayedTitleBatch( string $wiki, int $after, int $limit,
		string $approvedDigest, callable $verifyHealth, callable $report
	): array {
		if ( !preg_match( '/\A[a-f0-9]{64}\z/D', $approvedDigest ) ) {
			throw new \InvalidArgumentException( 'Invalid reviewed batch digest.' );
		}
		[ $review, $plans ] = $this->displayedTitleBatch( $wiki, $after, $limit );
		$result = [ 'status' => 'review-mismatch', 'saved' => 0, 'removals' => 0,
			'resume_after' => $after, 'review_sha256' => $review['review_sha256'] ];
		if ( !hash_equals( $review['review_sha256'], $approvedDigest ) ) {
			return $result;
		}
		foreach ( $plans as $plan ) {
			if ( $verifyHealth( 'before', $plan['id'], $plan['revision'] ) !== true ) {
				$result['status'] = 'health-refused';
				return $result;
			}
			// Publish the precise intent before attempting the native CAS.
			$report( [ 'type' => 'attempt', 'id' => $plan['id'], 'revision' => $plan['revision'],
				'old_hash' => $plan['old_hash'], 'new_hash' => $plan['new_hash'],
				'review_sha256' => $approvedDigest ] );
			$saved = $this->savePlan( $plan );
			$report( [ 'type' => 'result', 'id' => $plan['id'] ] + $saved );
			if ( in_array( $saved['status'], [ 'saved', 'saved_refresh_error' ], true ) ) {
				$result['saved']++;
				$result['removals'] += $plan['count'];
			}
			if ( $saved['status'] !== 'saved' ) {
				// Do not advance past a failed or committed-but-unverified
				// page. The receipt is needed before a fresh preview.
				$result['status'] = $saved['status'];
				return $result;
			}
			if ( $verifyHealth( 'after', $plan['id'], $saved['new_revision'] ) !== true ) {
				$result['status'] = 'post-save-health-refused';
				return $result;
			}
			$result['resume_after'] = $plan['id'];
		}
		$result['status'] = 'complete';
		$result['resume_after'] = $review['next_after'];
		$result['end_reached'] = $review['end_reached'];
		return $result;
	}

	/** Dry-run by default, bounded batches, one edit per parent. */
	public function run( bool $write, int $after, int $limit, bool $allPages, callable $report ): array {
		if ( $this->migrateDisplayedTitles ) {
			throw new \RuntimeException( 'Use the explicit reviewed migration batch path.' );
		}
		if ( $after < 0 || $limit < 0 ) {
			throw new \InvalidArgumentException( 'Invalid cursor or limit.' );
		}
		if ( $this->auditDisplayedTitles && ( $write || !$allPages || $limit < 1 || $limit > 1000 ) ) {
			throw new \InvalidArgumentException( 'Displayed-title census requires a bounded read-only full-page scan.' );
		}
		$stats = [ 'scanned' => 0, 'eligible' => 0, 'saved' => 0, 'skipped' => 0, 'targets' => 0, 'after' => $after ];
		if ( $this->auditDisplayedTitles ) {
			$stats['audit'] = [ 'unavailable' => 0, 'roots' => [], 'ambiguousFields' => 0,
				'ambiguousRelations' => 0, 'unverifiedEqual' => 0, 'distinctOrAbsent' => 0 ];
		}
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
					if ( $this->auditDisplayedTitles ) {
						$stats['audit']['unavailable']++;
					}
					continue;
				}
				if ( $this->auditDisplayedTitles ) {
					$root = $plan['audit']['root'];
					$stats['audit']['roots'][$root] = ( $stats['audit']['roots'][$root] ?? 0 ) + 1;
					foreach ( [ 'ambiguousFields', 'ambiguousRelations', 'unverifiedEqual', 'distinctOrAbsent' ] as $key ) {
						$stats['audit'][$key] += $plan['audit'][$key];
					}
					if ( $plan['count'] === 0 ) {
						if ( $root === 'ambiguous' || $root === 'unparsed' || $plan['audit']['ambiguousFields'] ||
							$plan['audit']['ambiguousRelations'] || $plan['audit']['unverifiedEqual'] ) {
							$event = $plan;
							unset( $event['text'] );
							$report( [ 'type' => 'review' ] + $event );
						}
						continue;
					}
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
