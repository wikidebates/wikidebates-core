<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\DebatePHP\ParentNavigation;
use MediaWiki\MediaWikiServices;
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
		string $contract, int $maxRows = 10000 ): array {
		try {
			$db = MediaWikiServices::getInstance()->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
			return self::observeCurrentOnPrimary( $db, $id, $dbKey, $revision, $language, $contract, $maxRows );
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
		string $language, string $contract, int $maxRows = 10000 ): array {
		return self::observeOnPrimary( $db, $id, $dbKey, $revision, $language, $contract, $maxRows, null );
	}

	/**
	 * CLI-only experiment. Reuse all real current-public-node and path
	 * checks, but use an exact lab scope at every SQL boundary instead
	 * of the clean-journal predicate. Never issue a cache stamp, normal
	 * fence marker or authority from this separate entry point.
	 */
	public static function observeExperimentalScopedOnPrimary( DBConnRef $db, int $id, string $dbKey,
		int $revision, string $language, string $contract, array $witness, int $maxRows = 10000 ): array {
		if ( PHP_SAPI !== 'cli' ) {
			return self::unavailable( 'experimental-cli-only' );
		}
		return self::observeOnPrimary( $db, $id, $dbKey, $revision, $language, $contract, $maxRows, $witness );
	}

	/**
	 * The published experiment accepts no scope from the requesting
	 * caller. It loads the private lab publication on this same fresh
	 * primary connection. All later statements retain its exact binding.
	 * This still has no HTTP consumer and issues no cache credential.
	 */
	public static function observePublishedExperimentalOnPrimary( DBConnRef $db, int $id, string $dbKey,
		int $revision, string $language, string $contract, int $maxRows = 10000 ): array {
		if ( PHP_SAPI !== 'cli' ) {
			return self::unavailable( 'experimental-cli-only' );
		}
		try {
			if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
				return self::unavailable( 'fresh-primary-required' );
			}
			$witness = GraphExperimentalScopePublication::load( $db, $contract, time() );
			return $witness === null ? self::unavailable( 'publication-unavailable' ) :
				self::observeOnPrimary( $db, $id, $dbKey, $revision, $language, $contract, $maxRows, $witness );
		} catch ( \Wikimedia\Rdbms\DBError $error ) {
			return self::unavailable( 'database-unavailable' );
		}
	}

	private static function observeOnPrimary( DBConnRef $db, int $id, string $dbKey, int $revision,
		string $language, string $contract, int $maxRows, ?array $experimentalScope ): array {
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
			if ( $experimentalScope !== null && $epoch !== ( $experimentalScope['epoch'] ?? null ) ) {
				return self::unavailable( 'superseded-observation' );
			}
			$condition = static fn ( int $at ): string => $experimentalScope === null ?
				GraphChangeJournal::fencePredicate( $db, $contract, $at, $epoch ) :
				GraphExperimentalScopedFence::indexedPredicate( $db, $id, $contract, $experimentalScope, $at );
			$walk = $experimentalScope === null ?
				GraphTraversal::walk( $db, $id, 'up', $maxRows, $contract, $now, false, $epoch ) :
				GraphTraversal::walkExperimentalScoped( $db, $id, $maxRows, $contract, $now, $experimentalScope );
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
			$minimum = PHP_INT_MAX;
			$witness = [];
			foreach ( array_chunk( array_keys( $walk['nodes'] ), 500 ) as $ids ) {
				$seen = [];
				$rows = $db->newSelectQueryBuilder()
					->select( [ 'g.wagp_page', 'g.wagp_revision', 'g.wagp_title', 'g.wagp_kind',
						'g.wagp_valid_until' ] )
					->from( GraphStore::PAGES, 'g' )
					->join( 'page', 'p', 'p.page_id=g.wagp_page' )
					->join( 'revision', 'r', 'r.rev_id=p.page_latest AND r.rev_page=p.page_id' )
					->where( [
						'g.wagp_page' => $ids, 'g.wagp_language' => $language,
						'g.wagp_format' => ArgumentMapProjection::DATA_KEY, 'g.wagp_status' => 'candidate',
						'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0,
						'p.page_content_model' => 'wikitext', 'r.rev_deleted' => 0,
						'p.page_latest=g.wagp_revision', 'p.page_title=g.wagp_title',
						'p.page_touched=g.wagp_touched', 'p.page_latest>0',
						'g.wagp_valid_until>' . $db->addQuotes( time() ),
						$condition( time() ),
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
					if ( !$title->canExist() || !$permissions->userCan( 'read', $anonymous, $title ) ) {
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
			$predicate = $condition( $now );
			$continued = $experimentalScope !== null && array_key_exists( 'continuation', $experimentalScope );
			$control = $db->newSelectQueryBuilder()->select( $continued ? 'wagc_generation' : 'wagc_valid_until' )
				->from( GraphChangeJournal::TABLE )->where( [
					'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0, $predicate,
				] )->caller( __METHOD__ )->fetchField();
			// A partial repair has NO global checkpoint. The final SELECT
			// instead checks the exact continued publication and epoch;
			// its original deadline may never be extended by a chunk.
			$deadline = $continued ?
				( (int)$control === $epoch ? $experimentalScope['valid_until'] : false ) : $control;
			$until = min( $minimum, (int)$deadline );
			if ( $deadline === false || $until <= time() ) {
				return self::unavailable( 'superseded-observation' );
			}
			if ( $experimentalScope !== null ) {
				if ( isset( $experimentalScope['publication'] ) ) {
					$until = min( $until, $experimentalScope['publication']['until'] );
					if ( $until <= time() ) {
						return self::unavailable( 'publication-expired' );
					}
				}
				return $result + [ 'repair_epoch' => $epoch,
					'current_public_nodes_observed' => count( $walk['nodes'] ),
					'scoped_diagnostic' => true,
					'observation_valid_until' => $until,
				];
			}
			return $result + [ 'repair_epoch' => $epoch,
				'current_public_nodes_observed' => count( $walk['nodes'] ),
				'cache_witness' => $witness,
				'cache_stamp' => [
					'page_id' => $id, 'title' => $dbKey, 'revision' => $revision,
					'epoch' => $epoch, 'contract' => $contract, 'valid_until' => $until,
				],
			];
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
