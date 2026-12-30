<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ParentNavigation;
use MediaWiki\MediaWikiServices;
use MediaWiki\Permissions\Authority;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Convert a single indexed reverse traversal into the renderer's six
 * navigation lists. Diagnostic only: this class cannot authorize a
 * renderer read or prove that a missing parent really does not exist.
 */
final class GraphParentNavigation {
	private static function unavailable( string $reason ): array {
		return [ 'status' => 'unavailable', 'reason' => $reason, 'authoritative' => false ];
	}

	public static function observe( IDatabase $db, int $id, string $language, int $maxRows = 100000,
		?string $contract = null, ?int $now = null ): array {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
			throw new \InvalidArgumentException( 'Unsupported navigation language' );
		}
		$walk = GraphTraversal::walk( $db, $id, 'up', $maxRows, $contract, $now );
		return self::fromWalk( $walk, $id, $language );
	}

	/**
	 * Read a checkpoint-bound candidate on a separate primary autocommit
	 * handle. Never commit, roll back or borrow the renderer's transaction.
	 * A checkpoint may still be experimental: this API grants no authority.
	 * The caller must not render it without the separate production contract.
	 */
	public static function observeCurrent( int $id, string $dbKey, int $revision, string $language,
		string $contract, int $maxRows = 10000, ?Authority $viewer = null ): array {
		try {
			$db = MediaWikiServices::getInstance()->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
			return self::observeCurrentOnPrimary( $db, $id, $dbKey, $revision, $language, $contract, $maxRows, $viewer );
		} catch ( \Wikimedia\Rdbms\DBError $error ) {
			return self::unavailable( 'database-unavailable' );
		}
	}

	/**
	 * Explicit connection boundary for real MediaWiki integration tests.
	 * Every phase is tied to the same epoch. Current identity and revision
	 * visibility checks never silently remove one ancestor from a path.
	 */
	public static function observeCurrentOnPrimary( DBConnRef $db, int $id, string $dbKey, int $revision,
		string $language, string $contract, int $maxRows = 10000, ?Authority $viewer = null ): array {
		if ( $id < 1 || $id > 4294967295 || $revision < 1 || $dbKey === '' ||
			!in_array( $language, [ 'fr', 'en' ], true ) || !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ||
			$maxRows < 1 || $maxRows > 100000 ) {
			throw new \InvalidArgumentException( 'Invalid checkpoint-bound navigation input' );
		}
		try {
			if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
				return self::unavailable( 'fresh-primary-required' );
			}
			$now = time();
			$epoch = GraphChangeJournal::epoch( $db );
			$walk = GraphTraversal::walk( $db, $id, 'up', $maxRows, $contract, $now, false, $epoch );
			$scope = null;
			// Only the explicitly reviewed current-view caller supplies
			// an authority. CLI diagnostics/readiness continue to require
			// the ordinary global fence unless they deliberately exercise
			// this same reviewed path with an actual reader.
			if ( $walk['status'] !== 'candidate' && $viewer !== null &&
				GraphScopedNavigationProof::enabledForContract( $contract ) ) {
				$loaded = GraphScopedNavigationProof::load( $db, $contract, time() );
				if ( $loaded !== null && isset( $loaded['index_seal'] ) ) {
					$scope = $loaded;
					$epoch = $scope['epoch'];
					$walk = GraphTraversal::walkReviewedScope( $db, $id, $contract, $scope, $maxRows );
				}
				if ( $walk['status'] !== 'candidate' ) {
					$local = GraphScopedNavigationProof::prepareRequestScope( $db, $contract );
					if ( $local !== null ) {
						$scope = $local;
						$epoch = $scope['epoch'];
						$walk = GraphTraversal::walkReviewedScope( $db, $id, $contract, $scope, $maxRows );
					}
				}
				// The worker may finish while the read-only evidence is
				// being prepared. Retry the ordinary clean fence once, without
				// waiting for maintenance or discarding a valid local result.
				if ( $walk['status'] !== 'candidate' ) {
					$epoch = GraphChangeJournal::epoch( $db );
					$walk = GraphTraversal::walk( $db, $id, 'up', $maxRows, $contract, time(), false, $epoch );
					$scope = null;
				}
			}
			$result = self::fromWalk( $walk, $id, $language );
			if ( $result['status'] !== 'candidate' ) {
				return $result;
			}
			if ( $walk['nodes'][$id]['title'] !== $dbKey ) {
				return self::unavailable( 'subject-changed' );
			}

			// Check the public revision identity of every reached node using
			// indexed primary joins. Permission hooks are checked separately,
			// since SQL visibility alone does not establish read permission.
			$services = MediaWikiServices::getInstance();
			$permissions = $services->getPermissionManager();
			$anonymous = $services->getUserFactory()->newAnonymous();
			$minimum = $scope === null ? PHP_INT_MAX : $scope['valid_until'];
			// Every independent current-identity SELECT, not just the
			// traversal, must bind the same complete publication.
			$fence = static fn ( int $at ): string => $scope === null ?
				GraphChangeJournal::fencePredicate( $db, $contract, $at, $epoch ) :
				GraphScopedNavigationProof::predicate( $db, $id, $contract, $scope, $at,
					!GraphScopedNavigationProof::isRequestScope( $scope ) );
			// A sealed directional publication proves the current identity
			// of each positive source independently of its old outgoing rows.
			// Match exactly this identity, not merely the page ID or title.
			// All other reached nodes keep the ordinary revision/touch fence.
			$current = $scope['directional']['current'] ?? [];
			$except = $current ? ' AND p.page_id NOT IN (' . implode( ',', array_column( $current, 'id' ) ) . ')' : '';
			$identity = [ '(' . GraphChangeJournal::sourceIdentityPredicate( $db, $contract,
				$scope === null && GraphReadReview::enabled() ) . $except . ')' ];
			foreach ( $current as $entry ) {
				$identity[] = '(' . $db->makeList( [
					'p.page_id' => $entry['id'], 'p.page_latest' => $entry['revision'],
					'p.page_touched' => $entry['touched'], 'p.page_title' => $entry['title'],
				], IDatabase::LIST_AND ) . ')';
			}
			$identityCondition = '(' . implode( ' OR ', $identity ) . ')';
			$witness = [];
			foreach ( array_chunk( array_keys( $walk['nodes'] ), 500 ) as $ids ) {
				$seen = [];
				$rows = $db->newSelectQueryBuilder()
					->select( [ 'g.wagp_page', 'wagp_revision' => 'p.page_latest', 'wagp_title' => 'p.page_title', 'g.wagp_kind',
						'g.wagp_valid_until' ] )
					->from( GraphStore::PAGES, 'g' )
					->join( 'page', 'p', 'p.page_id=g.wagp_page' )
					->join( 'revision', 'r', 'r.rev_id=p.page_latest AND r.rev_page=p.page_id' )
					->where( [
						'g.wagp_page' => $ids, 'g.wagp_language' => $language,
						'g.wagp_format' => GraphStore::RELATION_FORMAT, 'g.wagp_status' => 'candidate',
						'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0,
						'p.page_content_model' => 'wikitext', 'r.rev_deleted' => 0,
						$identityCondition, 'p.page_latest>0',
						'g.wagp_valid_until>' . $db->addQuotes( time() ),
						$fence( time() ),
					] )->caller( __METHOD__ )->fetchResultSet();
				foreach ( $rows as $row ) {
					$page = (int)$row->wagp_page;
					$node = $walk['nodes'][$page];
					if ( $row->wagp_title !== $node['title'] || (int)$row->wagp_kind !== $node['kind'] ) {
						return self::unavailable( 'node-changed' );
					}
					if ( $page === $id && (int)$row->wagp_revision !== $revision ) {
						return self::unavailable( 'subject-changed' );
					}
					$title = Title::makeTitle( NS_MAIN, $row->wagp_title );
					if ( !$title->canExist() || !$permissions->userCan( 'read', $anonymous, $title ) ||
						( $scope !== null && !$viewer->authorizeRead( 'read', $title ) ) ) {
						return self::unavailable( 'permission-unavailable' );
					}
					$seen[$page] = true;
					$witness[] = [ 'id' => $page, 'title' => (string)$row->wagp_title,
						'revision' => (int)$row->wagp_revision ];
					$minimum = min( $minimum, (int)$row->wagp_valid_until );
				}
				if ( count( $seen ) !== count( $ids ) ) {
					return self::unavailable( 'current-state-or-fence-unavailable' );
				}
			}
			// A source mutation between the separate autocommit statements
			// leaves a dirty token; a completed repair advances the epoch.
			// Both invalidate the whole result, including an empty one.
			$now = time();
			if ( $db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) || $minimum <= $now ) {
				return self::unavailable( 'expired-or-snapshot-changed' );
			}
			$control = $db->newSelectQueryBuilder()
				->select( [ 'wagc_generation', 'wagc_valid_until' ] )
				->from( GraphChangeJournal::TABLE )->where( [
					'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0, $fence( $now ),
				] )->caller( __METHOD__ )->fetchRow();
			if ( !$control || (int)$control->wagc_generation !== $epoch || $db->trxLevel() ) {
				return self::unavailable( 'superseded-observation' );
			}
			$until = min( $minimum, $scope === null ? (int)$control->wagc_valid_until : $scope['valid_until'] );
			if ( $until <= time() ) {
				return self::unavailable( 'superseded-observation' );
			}
			return $result + [ 'repair_epoch' => $epoch,
				'current_public_nodes_observed' => count( $walk['nodes'] ),
				'cache_witness' => $witness,
				'cache_stamp' => [
					'page_id' => $id, 'title' => $dbKey, 'revision' => $revision,
					'epoch' => $epoch, 'contract' => $contract, 'valid_until' => $until,
				],
			] + ( $scope === null ? [] : [ 'scoped' => true ] );
		} catch ( \Wikimedia\Rdbms\DBError $error ) {
			// A disconnected or missing graph must never become empty parents.
			// No caller transaction is modified on this isolated read path.
			return self::unavailable( 'database-unavailable' );
		}
	}

	private static function fromWalk( array $walk, int $id, string $language ): array {
		if ( $walk['status'] !== 'candidate' ) {
			return $walk;
		}
		if ( $walk['nodes'][$id]['kind'] !== RelationRows::ARGUMENT ) {
			return self::unavailable( 'not-argument' );
		}
		$titles = [];
		foreach ( $walk['nodes'] as $page => $node ) {
			$title = str_replace( '_', ' ', $node['title'] );
			// A DB key is not a custom display label or an SMW-formatted
			// string. Do not HTML-decode it, or split a literal delimiter.
			if ( $node['language'] !== $language || $title === '' ||
				str_contains( $title, '⟭' ) || strpbrk( $title, "[]{}|<>\x00\r\n" ) !== false ) {
				return self::unavailable( 'unsupported-navigation-title-or-language' );
			}
			$titles[$page] = $title;
		}
		$parents = [];
		foreach ( $walk['direct'] as $role => $ids ) {
			$parents[$role] = array_map( static fn ( int $page ): string => $titles[$page], $ids );
		}
		$chains = $debates = [];
		foreach ( $walk['selected_paths'] as $root => $path ) {
			$debates[] = $titles[$root];
			$chains[] = implode( '⟭', array_map( static fn ( int $page ): string => $titles[$page], $path ) );
		}
		return [
			'status' => 'candidate', 'authoritative' => false,
			'navigation' => new ParentNavigation( $parents[RelationRows::PRO], $parents[RelationRows::CON],
				$parents[RelationRows::JUSTIFICATION], $parents[RelationRows::OBJECTION], $chains, $debates ),
			'cycle_member' => $walk['cycle_member'],
			'roots' => $walk['roots'],
		] + ( isset( $walk['fence_matched'] ) ? [ 'fence_matched' => $walk['fence_matched'] ] : [] );
	}
}
