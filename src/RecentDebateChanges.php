<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Extension\DebatePHP\DatabaseFailure;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRecentDebates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;
use Parser;
use PPFrame;
use Title;
use Wikimedia\ObjectCache\WANObjectCache;

class RecentDebateChanges {

	private const DEFAULT_LIMIT = 100;
	private const MAX_LIMIT = 200;
	private const BREADCRUMB_SEPARATOR = '⟭';
	private const CACHE_TTL = 60;
	private const NATIVE_ROW_BUDGET = 10000;
	private const NATIVE_ANCESTOR_WORK_BUDGET = 1000000;
	private const NATIVE_ANCESTOR_ROW_BUDGET = 100000;

	public static function register( Parser $parser ): void {
		$parser->setFunctionHook(
			'recentdebatechanges',
			[ self::class, 'render' ],
			Parser::SFH_OBJECT_ARGS
		);
	}

	public static function render( Parser $parser, PPFrame $frame, array $args ): string {
		try {
			// Expand parser arguments first: database failures from the
			// frame must reach the existing transaction-error boundary.
			$params = self::parseArgs( $frame, $args );
			$reviewed = GraphReadReview::enabled();
			if ( $reviewed && $parser->getOptions()->getRenderReason() === 'wikidebates-argument-map' ) {
				return '<!-- Private graph projection: recent contributions omitted -->';
			}
			// A current-page witness does not certify historical revision metadata.
			$parser->getOutput()->updateCacheExpiry( 0 );
			if ( $reviewed ) {
				GraphRenderCache::block( $parser );
				$frame->setVolatile();
				if ( !$parser->incrementExpensiveFunctionCount() ) {
					return self::nativeUnavailable( 'parser-budget' );
				}
			}
			$page = trim( (string)( $params['page'] ?? '' ) );
			$limit = (int)( $params['limit'] ?? self::DEFAULT_LIMIT );

			if ( $page === '' ) {
				$title = $parser->getTitle();
				$page = $title ? $title->getPrefixedText() : '';
			}

			if ( $page === '' ) {
				return self::makeError( 'wikidebates-recent-changes-error-no-page' );
			}

			if ( $limit < 1 ) {
				$limit = 1;
			} elseif ( $limit > self::MAX_LIMIT ) {
				$limit = self::MAX_LIMIT;
			}

			$items = self::fetchRecentChanges( $page, $limit );

			if ( is_string( $items ) ) {
				return $items;
			}

			// Native rows already passed fresh primary visibility and fence checks.
			if ( !$reviewed ) {
				$items = self::applyPublicRevisionVisibility( $items );
			}
			if ( !$items ) {
				return '<div class="aucun-contenu">'
					. htmlspecialchars( self::msg( 'wikidebates-recent-changes-none' ) )
					. '</div>';
			}

			$out = [];
			$out[] = '<ul class="onglet-externe">';

			foreach ( $items as $item ) {
				$line = '<li>';
				$line .= self::makeWikiLink( $item['title'], $item['title'] );

				if ( $item['summary'] !== '' ) {
					$line .= ' : ' . htmlspecialchars( $item['summary'] );
				}

				$authorDate = self::msg(
					'wikidebates-recent-changes-author-date',
					$item['user_page'] === ''
						? htmlspecialchars( $item['user_label'] )
						: self::makeWikiLink( $item['user_page'], $item['user_label'] ),
					$item['date_text']
				);
				$line .= ' (' . $authorDate . ')';

				$historyLabel = self::msg( 'wikidebates-recent-changes-history' );
				$line .= ' ([[Special:History/' . str_replace( ' ', '_', $item['title'] ) . '|' . $historyLabel . ']])';

				if ( $item['argument_concerne'] !== '' ) {
					$relatedArgument = self::msg(
						'wikidebates-recent-changes-related-argument',
						self::makeWikiLink( $item['argument_concerne'], $item['argument_concerne'] )
					);
					$line .= ' (' . $relatedArgument . ')';
				}

				$line .= '</li>';
				$out[] = $line;
			}

			$out[] = '</ul>';

			return implode( "\n", $out );

		} catch ( \Throwable $e ) {
			DatabaseFailure::rethrow( $e );
			$parser->getOutput()->updateCacheExpiry( 0 );
			if ( function_exists( 'wfDebugLog' ) ) {
				wfDebugLog( 'Wikidebates', 'Recent contributions error: ' . get_class( $e ) );
			}
			// In normal MediaWiki execution a localized public message is available.
			// Isolated PHP doubles do not load Message or MediaWikiServices.
			return function_exists( 'wfMessage' )
				? self::makeError( 'wikidebates-recent-changes-error-internal' )
				: '<div class="error">Recent contributions unavailable.</div>';
		}
	}

	private static function parseArgs( PPFrame $frame, array $args ): array {
		$out = [];

		foreach ( $args as $key => $value ) {
			if ( is_string( $key ) ) {
				$out[strtolower( trim( $key ) )] = trim( (string)$frame->expand( $value ) );
				continue;
			}

			$expanded = trim( (string)$frame->expand( $value ) );

			if ( $expanded === '' ) {
				continue;
			}

			$pos = strpos( $expanded, '=' );

			if ( $pos === false ) {
				continue;
			}

			$name = strtolower( trim( substr( $expanded, 0, $pos ) ) );
			$val = trim( substr( $expanded, $pos + 1 ) );

			if ( $name !== '' ) {
				$out[$name] = $val;
			}
		}

		return $out;
	}

	private static function fetchRecentChanges( string $debatePage, int $limit ): array|string {
		$title = Title::newFromText( $debatePage );

		if ( !$title || !$title->canExist() || $title->isExternal() ) {
			return self::makeError( 'wikidebates-recent-changes-error-invalid-title' );
		}
		$services = MediaWikiServices::getInstance();
		if ( GraphReadReview::enabled() ) {
			return self::queryNativeRecentChanges( $title, $limit );
		}
		if ( !\MediaWiki\Registration\ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ) ) {
			return self::nativeUnavailable( 'review-not-enabled' );
		}
		// The result is public even when requested by a privileged visitor.
		if ( !$services->getPermissionManager()->userCan(
			'read', $services->getUserFactory()->newAnonymous(), $title
		) ) {
			return [];
		}
		$cache = $services->getMainWANObjectCache();
		$key = $cache->makeKey(
			'wikidebates', 'recent-debate-changes', 'v3',
			$title->getPrefixedDBkey(), $services->getContentLanguage()->getCode(), $limit
		);

		return $cache->getWithSetCallback(
			$key,
			self::CACHE_TTL,
			static function ( $oldValue, &$ttl ) use ( $title, $limit ) {
				$items = self::queryRecentChanges( $title, $limit );
				if ( is_string( $items ) ) {
					// Do not cache errors (for example, SMW setup still in progress).
					$ttl = WANObjectCache::TTL_UNCACHEABLE;
				}
				return $items;
			}
		);
	}

	/** Diagnostic codes are internal only; never log source titles, metadata or SQL. */
	private static function nativeUnavailable( string $stage, string $reason = '' ): string {
		if ( $reason !== '' && !preg_match( '/^[a-z0-9-]{1,80}$/D', $reason ) ) {
			$reason = 'unclassified';
		}
		wfDebugLog( 'Wikidebates', 'Recent contributions unavailable: ' . $stage .
			( $reason !== '' ? '/' . $reason : '' ) );
		return self::makeError( 'wikidebates-recent-changes-error-internal' );
	}

	/** Bound descendant discovery, then the existing selected-root policy. */
	private static function queryNativeRecentChanges( Title $title, int $limit, ?array &$diagnostic = null ): array|string {
		$started = hrtime( true );
		$unavailable = static function ( string $stage, string $reason = '' ) use ( &$diagnostic, $started ): string {
			if ( $reason !== '' && !preg_match( '/^[a-z0-9-]{1,80}$/D', $reason ) ) {
				$reason = 'unclassified';
			}
			if ( $diagnostic !== null ) {
				$diagnostic = [ 'status' => 'unavailable', 'stage' => $stage,
					'reason' => $reason, 'milliseconds' => round( ( hrtime( true ) - $started ) / 1e6, 2 ) ];
			}
			return self::nativeUnavailable( $stage, $reason );
		};
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$contract = GraphReadReview::configuredContract( $language );
		if ( $contract === null ) {
			return $unavailable( 'configured-contract' );
		}
		if ( $title->getNamespace() !== NS_MAIN || $title->getFragment() !== '' ) {
			return $unavailable( 'invalid-root' );
		}
		$stage = 'primary';
		try {
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
			if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
				return $unavailable( 'fresh-primary-required' );
			}
			$stage = 'fence';
			$epoch = GraphChangeJournal::epoch( $db );
			if ( !GraphChangeJournal::matchesFence( $db, $contract, time() ) ) {
				return $unavailable( 'fence-unavailable' );
			}
			$stage = 'root';
			$root = $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_latest', 'page_touched' ] )
				->from( 'page' )->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $title->getDBkey(),
					'page_is_redirect' => 0 ] )->caller( __METHOD__ )->fetchRow();
			if ( !$root ) {
				return $unavailable( 'root-unavailable' );
			}
			$rootId = (int)$root->page_id;
			$stage = 'descendants';
			$walk = GraphTraversal::walk( $db, $rootId, 'down', self::NATIVE_ROW_BUDGET, $contract, time(), false, $epoch );
			if ( $walk['status'] !== 'candidate' ) {
				return $unavailable( 'descendants', $walk['reason'] ?? 'unclassified' );
			}
			if ( $walk['nodes'][$rootId]['kind'] !== RelationRows::DEBATE ||
				$walk['nodes'][$rootId]['title'] !== $title->getDBkey() ) {
				return $unavailable( 'root-identity' );
			}
			$stage = 'root-proof';
			// Even an empty debate needs a current, public root.
			$rootProof = GraphRecentDebates::observeOnPrimary( $db, $services, [
				[ 'id' => $rootId, 'title' => $title->getDBkey(), 'revision' => (int)$root->page_latest,
					'touched' => (string)$root->page_touched ],
			], $language, $contract, $epoch );
			if ( $rootProof['status'] !== 'candidate' ) {
				return $unavailable( 'root-proof', $rootProof['reason'] ?? 'unclassified' );
			}
			$stage = 'human-revisions';
			$until = $rootProof['valid_until'];
			$ids = array_values( array_diff( array_keys( $walk['nodes'] ), [ $rootId ] ) );
			$latestHuman = RecentEditPolicy::latestHumanRevisionSQL( $db, 'p', RecentEditPolicy::botActorIds( $db ) );
			$rows = [];
			foreach ( array_chunk( $ids, 500 ) as $chunk ) {
				// No early LIMIT: a descendant may belong only to another
				// selected debate. One human revision per current page.
				$result = $db->newSelectQueryBuilder()->select( [
					'child_id' => 'p.page_id', 'child_title' => 'p.page_title', 'child_ns' => 'p.page_namespace',
					'current_revision' => 'p.page_latest', 'current_touched' => 'p.page_touched',
					'rev_timestamp' => 'rev.rev_timestamp', 'rev_id' => 'rev.rev_id',
				] )->from( 'page', 'p' )
					->join( 'revision', 'rev', 'rev.rev_id=(' . $latestHuman . ') AND rev.rev_page=p.page_id' )
					->join( 'revision', 'current_rev', 'current_rev.rev_id=p.page_latest AND current_rev.rev_page=p.page_id' )
					->where( [ 'p.page_id' => $chunk, 'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0,
						'current_rev.rev_deleted' => 0,
						GraphChangeJournal::fencePredicate( $db, $contract, time(), $epoch ) ] )
					->caller( __METHOD__ )->fetchResultSet();
				foreach ( $result as $row ) {
					$rows[] = $row;
				}
			}
			usort( $rows, static fn ( object $a, object $b ): int =>
				strcmp( $b->rev_timestamp, $a->rev_timestamp ) ?: ( (int)$a->child_id <=> (int)$b->child_id ) );
			$stage = 'ancestor-proof';
			$selected = $related = [];
			$work = self::NATIVE_ANCESTOR_WORK_BUDGET;
			$rowBudget = self::NATIVE_ANCESTOR_ROW_BUDGET;
			foreach ( array_chunk( $rows, 200 ) as $batch ) {
				if ( $work < 1 || $rowBudget < 1 ) {
					return $unavailable( 'ancestor-budget' );
				}
				$sources = array_map( static fn ( object $row ): array => [
					'id' => (int)$row->child_id, 'title' => (string)$row->child_title,
					'revision' => (int)$row->current_revision, 'touched' => (string)$row->current_touched,
				], $batch );
				$proof = GraphRecentDebates::observeOnPrimary( $db, $services, $sources, $language,
					$contract, $epoch, $rootId, $rowBudget, $work );
				if ( $proof['status'] !== 'candidate' ) {
					return $unavailable( 'ancestor-proof', $proof['reason'] ?? 'unclassified' );
				}
				$work -= $proof['work'];
				$rowBudget -= $proof['rows_read'];
				$until = min( $until, $proof['valid_until'] );
				foreach ( $batch as $row ) {
					if ( array_key_exists( $row->child_title, $proof['related_arguments'] ) ) {
						$selected[] = $row;
						$related[(int)$row->child_id] = $proof['related_arguments'][$row->child_title];
						if ( count( $selected ) === $limit ) {
							break 2;
						}
					}
				}
			}
			// Only read author/comment content for the selected, publicly
			// verified arguments, not every candidate in a large debate.
			$stage = 'revision-details';
			$details = [];
			if ( $selected ) {
				$revisionIds = array_map( static fn ( object $row ): int => (int)$row->rev_id, $selected );
				$detailRows = $db->newSelectQueryBuilder()->select( [
					'rev_id' => 'r.rev_id', 'rev_deleted' => 'r.rev_deleted', 'rev_page' => 'r.rev_page',
					'actor_name' => 'a.actor_name', 'comment_text' => 'c.comment_text',
				] )->from( 'revision', 'r' )
					->leftJoin( 'actor', 'a', 'a.actor_id=r.rev_actor' )
					->leftJoin( 'comment', 'c', 'c.comment_id=r.rev_comment_id' )
					->where( [ 'r.rev_id' => $revisionIds,
						GraphChangeJournal::fencePredicate( $db, $contract, time(), $epoch ) ] )
					->caller( __METHOD__ )->fetchResultSet();
				foreach ( $detailRows as $row ) {
					$details[(int)$row->rev_id] = $row;
				}
				foreach ( $selected as $row ) {
					$detail = $details[(int)$row->rev_id] ?? null;
					if ( !$detail || (int)$detail->rev_page !== (int)$row->child_id ) {
						return $unavailable( 'revision-identity-changed' );
					}
					$row->rev_deleted = $detail->rev_deleted;
					$row->actor_name = $detail->actor_name;
					$row->comment_text = $detail->comment_text;
				}
			}
			$stage = 'revision-visibility';
			$items = self::applyPublicRevisionVisibility( self::formatRows( $selected, $related, $limit ), $db );
			$stage = 'final-fence';
			if ( !GraphReadReview::currentEpochMatches( $contract, $epoch, $until ) ) {
				return $unavailable( 'final-fence' );
			}
			if ( $diagnostic !== null ) {
				$diagnostic = [ 'status' => 'available', 'stage' => 'complete',
					'count' => count( $items ), 'milliseconds' => round( ( hrtime( true ) - $started ) / 1e6, 2 ) ];
			}
			return $items;
		} catch ( \Wikimedia\Rdbms\DBError $error ) {
			return $unavailable( $stage, 'database-unavailable' );
		}
	}

	private static function queryRecentChanges( Title $title, int $limit ): array|string {
		$dbr = MediaWikiServices::getInstance()
			->getDBLoadBalancerFactory()
			->getReplicaDatabase();

		$debateId = self::findSmwObjectId(
			$dbr,
			$title->getDBkey(),
			$title->getNamespace()
		);

		if ( !$debateId ) {
			return self::makeError( 'wikidebates-recent-changes-error-no-debate-id' );
		}

		$names = \MediaWiki\Extension\DebatePHP\MessageCatalog::siteNames(
			MediaWikiServices::getInstance()->getContentLanguage()->getCode(),
			[ 'wikidebates-recent-changes-parent-property', 'wikidebates-recent-changes-breadcrumb-property' ]
		);
		$parentPropertyLabel = $names['wikidebates-recent-changes-parent-property'];
		$breadcrumbPropertyLabel = $names['wikidebates-recent-changes-breadcrumb-property'];

		$propertyIds = self::findPropertyIds( $dbr, [
			'parent' => $parentPropertyLabel,
			'breadcrumb' => $breadcrumbPropertyLabel
		] );
		$parentPropertyIds = $propertyIds['parent'];
		$breadcrumbPropertyIds = $propertyIds['breadcrumb'];

		if ( !$parentPropertyIds ) {
			return self::makeError(
				'wikidebates-recent-changes-error-no-semantic-property',
				$parentPropertyLabel
			);
		}

		$rows = [];
		$childIds = [];
		$latestHuman = RecentEditPolicy::latestHumanRevisionSQL( $dbr, 'page', RecentEditPolicy::botActorIds( $dbr ) );
		$res = $dbr->newSelectQueryBuilder()
			->select( [
				'child_id'		=> 'child_ids.smw_id',
				'child_title'	=> 'child_ids.smw_title',
				'child_ns'		=> 'child_ids.smw_namespace',
				'rev_timestamp'	=> 'rev.rev_timestamp',
				'rev_id'		=> 'rev.rev_id',
				'rev_deleted'	=> 'rev.rev_deleted',
				'actor_name'	=> 'actor.actor_name',
				'comment_text'	=> 'comment_store.comment_text'
			] )
			->from( 'smw_di_wikipage' )
			->join(
				'smw_object_ids',
				'child_ids',
				'child_ids.smw_id = smw_di_wikipage.s_id'
			)
			->join(
				'page',
				'page',
				'page.page_namespace = child_ids.smw_namespace AND page.page_title = child_ids.smw_title'
			)
			->join(
				'revision',
				'rev',
				'rev.rev_id = (' . $latestHuman . ')'
			)
			->join( 'revision', 'current_rev', 'current_rev.rev_id = page.page_latest' )
			->leftJoin(
				'actor',
				'actor',
				'actor.actor_id = rev.rev_actor'
			)
			->leftJoin(
				'comment',
				'comment_store',
				'comment_store.comment_id = rev.rev_comment_id'
			)
			->where( [
				'smw_di_wikipage.o_id' => $debateId,
				'smw_di_wikipage.p_id' => $parentPropertyIds
			] )
			->andWhere( [ 'page.page_is_redirect' => 0 ] )
			->andWhere( '(current_rev.rev_deleted & ' . RevisionRecord::DELETED_TEXT . ') = 0' )
			->orderBy( 'rev.rev_timestamp', 'DESC' )
			->orderBy( 'child_ids.smw_id', 'ASC' )
			->limit( $limit )
			->fetchResultSet();

		foreach ( $res as $row ) {
			$childId = (int)( $row->child_id ?? 0 );

			if ( !$childId ) {
				continue;
			}

			$rows[] = $row;
			$childIds[] = $childId;
		}

		if ( !$rows ) {
			return [];
		}

		$breadcrumbsById = self::fetchBreadcrumbsBySubjectIds(
			$dbr,
			$childIds,
			$breadcrumbPropertyIds
		);

		$related = array_map( static fn ( string $breadcrumb ): string =>
			self::extractArgumentConcerne( $breadcrumb ), $breadcrumbsById );
		return self::formatRows( $rows, $related, $limit );
	}

	private static function formatRows( array $rows, array $related, int $limit ): array {
		$lang = MediaWikiServices::getInstance()->getContentLanguage();
		$items = [];

		foreach ( $rows as $row ) {
			$childTitle = Title::makeTitleSafe(
				(int)$row->child_ns,
				(string)$row->child_title
			);

			if ( !$childTitle ) {
				continue;
			}

			// Never store already-hidden user names or comments in the shared cache.
			$deleted = (int)( $row->rev_deleted ?? ( RevisionRecord::DELETED_USER | RevisionRecord::DELETED_COMMENT ) );
			$userName = ( $deleted & RevisionRecord::DELETED_USER ) === 0
				? trim( (string)( $row->actor_name ?? '' ) ) : '';

			$timestamp = (string)( $row->rev_timestamp ?? '' );
			$dateText = $timestamp !== ''
				? $lang->date( $timestamp, false )
				: '';

			$childId = (int)( $row->child_id ?? 0 );
			$argumentConcerne = $related[$childId] ?? '';

			$items[] = [
				'title'				=> $childTitle->getPrefixedText(),
				'revision_id'		=> (int)( $row->rev_id ?? 0 ),
				'user_page'			=> $userName !== '' ? self::normalizeUserPage( $userName ) : '',
				'user_label'		=> $userName !== '' ? self::normalizeUserLabel( $userName ) : self::msg( 'wikidebates-recent-changes-hidden-author' ),
				'date_text'			=> $dateText,
				'summary'			=> ( $deleted & RevisionRecord::DELETED_COMMENT ) === 0
					? trim( (string)( $row->comment_text ?? '' ) ) : '',
				'argument_concerne'	=> $argumentConcerne
			];

			if ( count( $items ) >= $limit ) {
				break;
			}
		}

		return $items;
	}

	/**
	 * Cached rows can outlive moves, deletion, read restrictions and RevisionDelete.
	 * Recheck the PRIMARY page identity and public access before displaying any row.
	 * Keep metadata-only revision suppression separate from hidden source text.
	 */
	private static function applyPublicRevisionVisibility( array $items, ?IDatabase $primary = null ): array {
		if ( !$items ) { return []; }
		$revisionIds = array_values( array_unique( array_filter( array_map(
			static fn( array $item ): int => (int)( $item['revision_id'] ?? 0 ), $items
		) ) ) );
		if ( !$revisionIds ) { return []; }
		$services = MediaWikiServices::getInstance();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$visibility = [];
		try {
			$dbw = $primary ?? $services->getConnectionProvider()->getPrimaryDatabase();
			$res = $dbw->newSelectQueryBuilder()
				->select( [ 'rev_id' => 'shown.rev_id', 'rev_deleted' => 'shown.rev_deleted', 'page_id', 'page_namespace',
					'page_title', 'page_latest', 'page_touched', 'page_is_redirect' ] )
				->from( 'revision', 'shown' )
				->join( 'page', null, 'page_id = shown.rev_page' )
				->join( 'revision', 'current_rev', 'current_rev.rev_id = page_latest' )
				->where( [ 'shown.rev_id' => $revisionIds, 'page_is_redirect' => 0 ] )
				->andWhere( '(current_rev.rev_deleted & ' . RevisionRecord::DELETED_TEXT . ') = 0' )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $res as $row ) {
				// Semantic membership and breadcrumbs derive from the source text.
				if ( (int)$row->rev_deleted & RevisionRecord::DELETED_TEXT ) {
					continue;
				}
				$title = Title::newFromRow( $row );
				if ( !$title || $title->getArticleID() !== (int)$row->page_id ||
					!$permissions->userCan( 'read', $anonymous, $title ) ) {
					continue;
				}
				$visibility[(int)$row->rev_id] = [
					'title' => $title->getPrefixedText(), 'flags' => (int)$row->rev_deleted
				];
			}
		} catch ( \Throwable $e ) {
			if ( $primary !== null ) {
				// Do not label an unavailable native read as an empty debate.
				throw $e;
			}
			wfDebugLog( 'Wikidebates', 'Revision visibility lookup failed: ' . get_class( $e ) );
			return [];
		}

		$public = [];
		foreach ( $items as $item ) {
			$visible = $visibility[(int)( $item['revision_id'] ?? 0 )] ?? null;
			if ( !$visible || $visible['title'] !== $item['title'] ) {
				continue;
			}
			$flags = $visible['flags'];
			if ( $flags & RevisionRecord::DELETED_USER ) {
				$item['user_page'] = '';
				$item['user_label'] = self::msg( 'wikidebates-recent-changes-hidden-author' );
			}
			if ( $flags & RevisionRecord::DELETED_COMMENT ) {
				$item['summary'] = '';
			}
			if ( $item['argument_concerne'] !== '' ) {
				$related = Title::newFromText( $item['argument_concerne'] );
				if ( !$related || !$related->canExist() || $related->isExternal() ||
					!$permissions->userCan( 'read', $anonymous, $related ) ) {
					$item['argument_concerne'] = '';
				}
			}
			$public[] = $item;
		}
		return $public;
	}

	private static function fetchBreadcrumbsBySubjectIds( $dbr, array $subjectIds, array $breadcrumbPropertyIds ): array {
		$subjectIds = array_values(
			array_unique(
				array_map(
					'intval',
					$subjectIds
				)
			)
		);

		$breadcrumbPropertyIds = array_values(
			array_unique(
				array_map(
					'intval',
					$breadcrumbPropertyIds
				)
			)
		);

		if ( !$subjectIds || !$breadcrumbPropertyIds ) {
			return [];
		}

		$res = $dbr->newSelectQueryBuilder()
			->select( [
				's_id',
				'o_blob',
				'o_hash'
			] )
			->from( 'smw_di_blob' )
			->where( [
				's_id' => $subjectIds,
				'p_id' => $breadcrumbPropertyIds
			] )
			->fetchResultSet();

		$out = [];

		foreach ( $res as $row ) {
			$sid = (int)( $row->s_id ?? 0 );

			if ( !$sid ) {
				continue;
			}

			$value = '';

			if ( isset( $row->o_blob ) && $row->o_blob !== null && $row->o_blob !== '' ) {
				$value = (string)$row->o_blob;
			} elseif ( isset( $row->o_hash ) && $row->o_hash !== null && $row->o_hash !== '' ) {
				$value = (string)$row->o_hash;
			}

			$value = trim( $value );

			if ( $value !== '' ) {
				$out[$sid] = $value;
			}
		}

		return $out;
	}

	private static function findSmwObjectId( $dbr, string $dbKey, int $namespace ): ?int {
		$row = $dbr->newSelectQueryBuilder()
			->select( [ 'smw_id' ] )
			->from( 'smw_object_ids' )
			->where( [
				'smw_title' => $dbKey,
				'smw_namespace' => $namespace
			] )
			->fetchRow();

		if ( !$row || !isset( $row->smw_id ) ) {
			return null;
		}

		return (int)$row->smw_id;
	}

	/** Resolve all required SMW property IDs in one query, retaining each label's group. */
	private static function findPropertyIds( $dbr, array $labels ): array {
		$ids = array_fill_keys( array_keys( $labels ), [] );
		$keysByTitle = [];

		foreach ( $labels as $key => $label ) {
			$propertyTitle = Title::newFromText( $label, SMW_NS_PROPERTY );
			if ( $propertyTitle ) {
				$keysByTitle[$propertyTitle->getDBkey()][] = $key;
			}
		}

		if ( !$keysByTitle ) {
			return $ids;
		}

		$res = $dbr->newSelectQueryBuilder()
			->select( [ 'smw_title', 'smw_id' ] )
			->from( 'smw_object_ids' )
			->where( [
				'smw_namespace' => SMW_NS_PROPERTY,
				'smw_title' => array_map( 'strval', array_keys( $keysByTitle ) )
			] )
			->caller( __METHOD__ )
			->fetchResultSet();

		foreach ( $res as $row ) {
			foreach ( $keysByTitle[$row->smw_title] ?? [] as $key ) {
				$ids[$key][] = (int)$row->smw_id;
			}
		}

		return $ids;
	}

	private static function extractArgumentConcerne( string $breadcrumb ): string {
		if ( $breadcrumb === '' ) {
			return '';
		}

		$parts = array_map(
			static function ( $part ) {
				return trim( $part );
			},
			explode( self::BREADCRUMB_SEPARATOR, $breadcrumb )
		);

		if ( count( $parts ) > 2 && $parts[1] !== '' ) {
			return $parts[1];
		}

		return '';
	}

	private static function normalizeUserPage( string $userName ): string {
		$userLabel = self::normalizeUserLabel( $userName );
		$userTitle = Title::makeTitleSafe( NS_USER, $userLabel );

		return $userTitle ? $userTitle->getPrefixedText() : $userLabel;
	}

	private static function normalizeUserLabel( string $userName ): string {
		return preg_replace( '/^(Utilisateur:|User:)/u', '', trim( $userName ) );
	}

	private static function msg( string $key, ...$params ): string {
		return wfMessage( $key, ...$params )
			->inLanguage( MediaWikiServices::getInstance()->getContentLanguage() )
			->text();
	}

	private static function makeError( string $key, ...$params ): string {
		return '<div class="error">'
			. htmlspecialchars( self::msg( $key, ...$params ) )
			. '</div>';
	}

	private static function makeWikiLink( string $target, string $label ): string {
		return '[[' . $target . '|' . $label . ']]';
	}
}
