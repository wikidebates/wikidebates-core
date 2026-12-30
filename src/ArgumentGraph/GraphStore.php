<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\MediaWikiServices;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;

/**
 * Staging-only writer. Deliberately not registered in the manifest, hooks,
 * renderer or API. The explicit maintenance command is the only non-test caller.
 * Never serves candidate rows.
 */
final class GraphStore {
	public const PAGES = 'wk_argument_graph_page';
	public const EDGES = 'wk_argument_graph_edge';
	// Persisted relation format, not a ParserOutput cache key. Keep the
	// original on-disk value: no row or certificate migration is needed.
	public const RELATION_FORMAT = 'wikidebates-argument-map-v3';

	public static function database(): IDatabase {
		return MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
	}

	public static function available( IDatabase $db ): bool {
		return $db->tableExists( self::PAGES, __METHOD__ ) &&
			$db->tableExists( self::EDGES, __METHOD__ );
	}

	/**
	 * Called inside the native revision transaction after actual page_latest
	 * capture. Reuse the independently verified relation projection of just
	 * the edited parent. No reverse fanout or new graph/index generation:
	 * the current journal token becomes metadata-only if the graph agrees.
	 */
	public static function markNeutralEditorialRevision( Title $title, RevisionRecord $revision, string $contract ): bool {
		$db = self::database();
		$id = (int)$revision->getPageId();
		$revisionId = (int)$revision->getId();
		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$db->trxLevel() || $id < 1 || $revisionId < 1 || !$content instanceof WikitextContent ||
			$content->isRedirect() || $revision->getVisibility() !== 0 ||
			!self::available( $db ) || !$db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ) {
			return false;
		}
		$current = $db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
			->where( [ 'page_id' => $id, 'page_latest' => $revisionId, 'page_namespace' => NS_MAIN,
				'page_title' => $title->getDBkey(), 'page_is_redirect' => 0, 'page_content_model' => 'wikitext' ] )
			->caller( __METHOD__ )->fetchField();
		if ( (int)$current !== $id ) {
			return false;
		}
		$state = $db->newSelectQueryBuilder()->select( '*' )->from( self::PAGES )
			->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchRow();
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		if ( !$state || (int)$state->wagp_valid_until <= time() ||
			!GraphCandidate::literalRelationsUnchanged( $title, $state, self::storedEdges( $db, $id ),
				$content->getText(), $language ) ) {
			return false;
		}
		return GraphChangeJournal::markNeutralRevision( $db, $id, $title->getDBkey(), $revisionId,
			(int)$state->wagp_revision, $state->wagp_edges_hash, $contract );
	}

	/** Explicit internal staging only; no automatic reads or writes on a web request. */
	public static function stage( Title $title ): string {
		$db = self::database();
		if ( !self::available( $db ) ) {
			return 'not-installed';
		}
		$candidate = GraphCandidate::capture( $title );
		return $candidate ? self::replace( $db, $candidate ) : 'unavailable';
	}

	/** Every staged write, even outside a batch, invalidates a journal checkpoint. */
	private static function lockRepairEpoch( IDatabase $db ): ?int {
		return $db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ?
			GraphChangeJournal::epoch( $db, true ) : null;
	}

	private static function noteWrite( IDatabase $db, ?int $epoch ): void {
		if ( $epoch !== null ) {
			GraphChangeJournal::advance( $db, $epoch );
		}
	}

	private static function replace( IDatabase $db, GraphCandidate $candidate, bool $repair = false,
		bool $observationOnly = false ): string {
		$id = $candidate->identity['pageId'];
		$revision = $candidate->identity['revisionId'];
		$hash = self::edgeHash( $candidate->edges );
		return $db->doAtomicSection( __METHOD__, static function () use ( $db, $candidate, $id, $revision, $hash, $repair, $observationOnly ): string {
			$epoch = self::lockRepairEpoch( $db );
			// Serialize writers for the same source with ordinary MediaWiki page edits.
			$page = $db->newSelectQueryBuilder()
				->select( [ 'page_latest', 'page_namespace', 'page_title', 'page_touched', 'page_is_redirect', 'rev_deleted' ] )
				->from( 'page' )->join( 'revision', null, 'rev_id = page_latest AND rev_page = page_id' )
				->where( [ 'page_id' => $id ] )
				->forUpdate()->caller( __METHOD__ )->fetchRow();
			if ( !$page || (int)$page->page_latest !== $revision ||
				(int)$page->page_namespace !== NS_MAIN || (int)$page->page_is_redirect || (int)$page->rev_deleted !== 0 ||
				$page->page_title !== $candidate->title->getDBkey() ||
				(string)$page->page_touched !== $candidate->identity['touched'] ||
				!$candidate->sourceStillCurrent() || !$candidate->targetsStillCurrent() ) {
				return 'stale';
			}
			$state = self::candidateState( $candidate );
			$oldState = $db->newSelectQueryBuilder()->select( '*' )
				->from( self::PAGES )->where( [ 'wagp_page' => $id ] )
				->forUpdate()->caller( __METHOD__ )->fetchRow();
			$oldHash = $oldState ? $oldState->wagp_edges_hash : false;
			$stored = ( $oldHash !== $hash || $repair ) ? self::storedEdges( $db, $id, true ) : null;
			$rewrite = $oldHash !== $hash || ( $repair && self::edgeHash( $stored ) !== $hash );
			$delta = $rewrite ? self::edgeDelta( $stored, $candidate->edges ) : null;
			if ( $observationOnly ) {
				// Recheck the relation-only projection under the writer locks.
				// Retain the original edge bytes, including historical terminal
				// revision metadata. A neutral source never writes any edge.
				if ( !$repair || !$candidate->reused || !$oldState ||
					!self::equivalentLiteral( $oldState, $stored, $candidate ) ) {
					return 'changed-topology';
				}
				$state['wagp_edges_hash'] = $oldHash;
				if ( self::sameLiteralDependencies( $oldState->wagp_dependencies, $state['wagp_dependencies'] ) ) {
					$state['wagp_dependencies'] = $oldState->wagp_dependencies;
				}
				$delta = null;
				$rewrite = false;
			}
			// Even a zero-edge projection has a state row. A new revision
			// changes observation metadata, not necessarily the dependency
			// projection. Update only differing columns of the existing row.
			if ( !$oldState ) {
				$db->insert( self::PAGES, $state, __METHOD__ );
			} else {
				// SQL adapters may return integral columns as strings.
				$changed = array_diff_assoc( $state, (array)$oldState );
				if ( $changed ) {
					$db->update( self::PAGES, $changed, [ 'wagp_page' => $id ], __METHOD__ );
				}
			}
			if ( $delta !== null ) {
				foreach ( $delta['delete'] as $type => $positions ) {
					foreach ( array_chunk( $positions, 200 ) as $chunk ) {
						$db->delete( self::EDGES, [ 'wage_parent' => $id,
							'wage_type' => $type, 'wage_position' => $chunk ], __METHOD__ );
					}
				}
				foreach ( $delta['update'] as $row ) {
					$key = [ 'wage_parent' => $id, 'wage_type' => $row['wage_type'],
						'wage_position' => $row['wage_position'] ];
					unset( $row['wage_type'], $row['wage_position'] );
					$db->update( self::EDGES, $row, $key, __METHOD__ );
				}
				foreach ( array_chunk( $delta['insert'], 200 ) as $chunk ) {
					$db->insert( self::EDGES, array_map( static fn ( array $row ): array =>
						[ 'wage_parent' => $id ] + $row, $chunk ), __METHOD__ );
				}
			}
			if ( !$observationOnly ) {
				self::noteWrite( $db, $epoch );
			}
			return $rewrite ? 'staged' : 'unchanged-edges';
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/** Exact row delta keyed by the existing edge primary key. Do not drop
	 * raw target, order or observation evidence just because navigation is
	 * semantically equivalent. Only changed columns of existing rows are
	 * written; unchanged relations never get a DELETE/INSERT pair.
	 */
	public static function edgeDelta( array $old, array $new ): array {
		$index = static function ( array $rows ): array {
			$indexed = [];
			foreach ( $rows as $row ) {
				$key = $row['wage_type'] . ':' . $row['wage_position'];
				if ( isset( $indexed[$key] ) ) {
					throw new \InvalidArgumentException( 'Duplicate graph edge primary key' );
				}
				$indexed[$key] = $row;
			}
			return $indexed;
		};
		$before = $index( $old );
		$after = $index( $new );
		$delta = [ 'delete' => [], 'update' => [], 'insert' => [] ];
		foreach ( array_diff_key( $before, $after ) as $row ) {
			$delta['delete'][$row['wage_type']][] = $row['wage_position'];
		}
		foreach ( $after as $key => $row ) {
			if ( !isset( $before[$key] ) ) {
				$delta['insert'][] = $row;
				continue;
			}
			$changed = [];
			foreach ( $row as $field => $value ) {
				if ( $before[$key][$field] !== $value ) {
					$changed[$field] = $value;
				}
			}
			if ( $changed ) {
				$delta['update'][] = [
					'wage_type' => $row['wage_type'], 'wage_position' => $row['wage_position'],
				] + $changed;
			}
		}
		return $delta;
	}

	/**
	 * Maintenance-only fast path for a bounded expiry batch, independently
	 * reconstructed or revalidated from complete literal source evidence.
	 * Never acknowledge a dirty token or issue a checkpoint here.
	 * The owned reviewed seal (live, expired or canonically absent for the
	 * opt-in recovery path), exact graph state and both empty dirty
	 * ranges must survive until the transaction commits. Only the expiry
	 * column may change; a matching edge hash alone is insufficient.
	 *
	 * Caller owns the private reviewed runtime guard and commit boundaries.
	 * Any refusal rolls back the ENTIRE chunk; use the ordinary durable
	 * repair path instead. The caller must commit before starting a new chunk.
	 */
	public static function renewIdentical( array $sources, string $language, string $contract, int $epoch,
		?callable $lockIndex = null, ?callable $syncIndex = null ): array {
		if ( !$sources || count( $sources ) > 10 || !in_array( $language, [ 'fr', 'en' ], true ) ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) || $epoch < 1 ) {
			throw new \InvalidArgumentException( 'Expected bounded reviewed expiry batch' );
		}
		$db = self::database();
		if ( $db->trxLevel() ) {
			throw new \LogicException( 'Expiry renewal requires a fresh maintenance transaction' );
		}
		try {
			return $db->doAtomicSection( __METHOD__, static function () use ( $db, $sources, $language, $contract, $epoch, $lockIndex, $syncIndex ): array {
				if ( GraphChangeJournal::lockCleanEpoch( $db, $epoch ) !== 'locked' ) {
					throw new GraphIdenticalRenewalAbort( 'not-clean' );
				}
				$baseline = GraphChangeJournal::lockedBaseline( $db, $epoch, $contract, time() );
				$inactive = $baseline === null;
				if ( $inactive ) {
					// An expired observation is not a changed graph. Under the
					// existing clean-epoch locks, permit exact renewal without
					// writing or resurrecting the reader checkpoint. Foreign or
					// inconsistent control rows are never adopted.
					if ( PHP_SAPI !== 'cli' || !GraphReadReview::enabled() ||
						GraphReadReview::configuredContract( $language ) !== $contract ) {
						throw new GraphIdenticalRenewalAbort( 'no-live-baseline' );
					}
					$control = $db->newSelectQueryBuilder()->select( [ 'wagc_generation', 'wagc_checkpoint',
						'wagc_contract', 'wagc_valid_until' ] )->from( GraphChangeJournal::TABLE )
						->where( [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ] )
						->forUpdate()->caller( __METHOD__ )->fetchRow();
					$deadline = (int)( $control->wagc_valid_until ?? -1 );
					$empty = $control && $control->wagc_checkpoint === null &&
						$control->wagc_contract === null && $deadline === 0;
					$expired = $control && (int)$control->wagc_checkpoint === $epoch &&
						$control->wagc_contract === $contract && $deadline > 0 && $deadline <= time();
					if ( !$control || (int)$control->wagc_generation !== $epoch || ( !$empty && !$expired ) ) {
						throw new GraphIdenticalRenewalAbort( 'foreign-or-inconsistent-baseline' );
					}
				}
				$seen = [];
				$indexed = $lockIndex !== null && $syncIndex !== null &&
					$lockIndex( $db, $epoch, array_column( $sources, 'id' ) );
				foreach ( $sources as $source ) {
					$candidate = $source['candidate'] ?? null;
					$id = $source['id'] ?? null;
					if ( !$candidate instanceof GraphCandidate || !is_int( $id ) ||
						$id !== $candidate->identity['pageId'] || isset( $seen[$id] ) ||
						$candidate->language !== $language || !GraphCandidate::preparedProjection( $source ) ||
						( $source['template_evidence']['status'] ?? null ) !== 'agrees' ) {
						throw new GraphIdenticalRenewalAbort( 'unverified-source' );
					}
					$seen[$id] = true;
					// The control and dirty-range locks precede all consistent
					// input reads. A captured mutation cannot commit behind
					// these locks. Do not lock an editor's page row in the
					// reverse order (page -> dirty range in source triggers).
					if ( !$candidate->sourceStillCurrent() || !$candidate->targetsStillCurrent() ) {
						throw new GraphIdenticalRenewalAbort( 'changed-input' );
					}
					$expected = self::candidateState( $candidate );
					$row = $db->newSelectQueryBuilder()->select( '*' )->from( self::PAGES )
						->where( [ 'wagp_page' => $id ] )->forUpdate()->caller( __METHOD__ )->fetchRow();
					$stored = $row ? (array)$row : [];
					$oldUntil = (int)( $stored['wagp_valid_until'] ?? 0 );
					if ( count( $stored ) !== count( $expected ) || $oldUntil < 1 ||
						( !$inactive && $oldUntil <= time() ) ||
						$candidate->validUntil <= $oldUntil ) {
						throw new GraphIdenticalRenewalAbort( 'not-live-extension' );
					}
					// A finite historical parser observation can become literal
					// evidence under the existing clean-epoch and index locks.
					if ( $indexed && $candidate->reused &&
						(int)$row->wagp_revision === $candidate->identity['revisionId'] &&
						self::equivalentLiteral( $row, self::storedEdges( $db, $id, true ), $candidate ) ) {
						$expected['wagp_edges_hash'] = $row->wagp_edges_hash;
						if ( self::sameLiteralDependencies( $row->wagp_dependencies, $expected['wagp_dependencies'] ) ) {
							$expected['wagp_dependencies'] = $row->wagp_dependencies;
						}
						$db->update( self::PAGES, array_diff_assoc( $expected, $stored ),
							[ 'wagp_page' => $id, 'wagp_valid_until' => $oldUntil ], __METHOD__ );
						if ( $db->affectedRows() !== 1 ) {
							throw new GraphIdenticalRenewalAbort( 'changed-expiry' );
						}
						continue;
					}
					unset( $stored['wagp_valid_until'], $expected['wagp_valid_until'] );
					foreach ( $expected as $field => $value ) {
						// DB adapters return integral fields as ints or strings.
						// Compare their canonical bytes, including every other
						// column, never numeric coercion of arbitrary strings.
						if ( !isset( $stored[$field] ) ||
							( !is_int( $stored[$field] ) && !is_string( $stored[$field] ) ) ||
							(string)$stored[$field] !== (string)$value ) {
							throw new GraphIdenticalRenewalAbort( 'changed-state' );
						}
					}
					if ( self::storedEdges( $db, $id, true ) !== $candidate->edges ) {
						throw new GraphIdenticalRenewalAbort( 'changed-edges' );
					}
					$db->update( self::PAGES, [ 'wagp_valid_until' => $candidate->validUntil ],
						[ 'wagp_page' => $id, 'wagp_valid_until' => $oldUntil ], __METHOD__ );
					if ( $db->affectedRows() !== 1 ) {
						throw new GraphIdenticalRenewalAbort( 'changed-expiry' );
					}
				}
				if ( $indexed ) {
					$syncIndex( $db, $epoch, $epoch, array_keys( $seen ) );
				}
				// An inactive checkpoint cannot serve reads. As in verified
				// repair chunks, permit terminal state checks to be deferred
				// only there, so mutually expired nodes need not be renewed
				// in the same chunk. The existing final checkpoint assessment
				// MUST verify all terminals before the graph is readable again.
				GraphStoredAudit::verifyPrepared( $sources, $language, $inactive );
				if ( !$inactive && $baseline <= time() ) {
					throw new GraphIdenticalRenewalAbort( 'baseline-expired' );
				}
				return [ 'status' => 'renewed-identically', 'renewed' => count( $seen ) ];
			}, IDatabase::ATOMIC_CANCELABLE );
		} catch ( GraphIdenticalRenewalAbort $error ) {
			return [ 'status' => 'refused', 'reason' => $error->getMessage(), 'renewed' => 0 ];
		} catch ( GraphPreparedComparisonFailure $error ) {
			return [ 'status' => 'refused', 'reason' => 'independent-comparison', 'renewed' => 0 ];
		}
	}

	/** Shared exact digest of ordered, typed stored edge rows. */
	public static function edgeHash( array $edges ): string {
		return hash( 'sha256', json_encode( $edges, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
	}

	private static function candidateState( GraphCandidate $candidate ): array {
		return [
			'wagp_page' => $candidate->identity['pageId'],
			'wagp_revision' => $candidate->identity['revisionId'],
			'wagp_title' => $candidate->title->getDBkey(),
			'wagp_touched' => $candidate->identity['touched'],
			'wagp_fingerprint' => $candidate->identity['fingerprint'],
			'wagp_kind' => $candidate->kind,
			'wagp_language' => $candidate->language,
			'wagp_status' => $candidate->kind === GraphCandidate::NO_NATIVE_CALL ? GraphCandidate::NO_CALL_STATUS : 'candidate',
			'wagp_format' => self::RELATION_FORMAT,
			'wagp_valid_until' => $candidate->validUntil,
			'wagp_dependencies' => json_encode( $candidate->dependencies, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
			'wagp_edges_hash' => self::edgeHash( $candidate->edges ),
		];
	}

	/** Exact staging payload for a detached public-candidate observation. */
	public static function snapshotRows( GraphCandidate $candidate ): array {
		return [ 'state' => self::candidateState( $candidate ), 'edges' => $candidate->edges ];
	}

	/**
	 * Diagnostic only. Read the actual ordered rows, not just the saved hash.
	 * A matching hash with missing/altered rows must not mask corruption.
	 */
	private static function storedEdges( IDatabase $db, int $id, bool $lock = false ): array {
		$query = $db->newSelectQueryBuilder()->select( '*' )->from( self::EDGES )
			->where( [ 'wage_parent' => $id ] )->orderBy( [ 'wage_type', 'wage_position' ] )
			->caller( __METHOD__ );
		if ( $lock ) {
			$query->forUpdate();
		}
		$rows = $query->fetchResultSet();
		$edges = [];
		foreach ( $rows as $row ) {
			$edges[] = self::edgeFromRow( $row );
		}
		return $edges;
	}

	/** Same field order and SQL-to-PHP types for staging and batch audits. */
	public static function edgeFromRow( object $row ): array {
		return [
			'wage_type' => (int)$row->wage_type,
			'wage_position' => (int)$row->wage_position,
			'wage_target_raw' => $row->wage_target_raw,
			'wage_target_title' => $row->wage_target_title,
			'wage_target_page' => $row->wage_target_page === null ? null : (int)$row->wage_target_page,
			'wage_target_revision' => $row->wage_target_revision === null ? null : (int)$row->wage_target_revision,
			'wage_child' => $row->wage_child === null ? null : (int)$row->wage_child,
			'wage_resolution' => $row->wage_resolution,
			'wage_trace' => $row->wage_trace,
		];
	}

	/**
	 * Prepare a candidate before acquiring graph writer locks. Used by the
	 * explicit maintenance audit and the experimental bounded repair batch.
	 */
	public static function preparePage( int $id, bool $parseMissing = false, bool $forcePrivate = false,
		bool $traceTemplates = false, bool $reuseReviewed = false, ?IDatabase $connection = null,
		bool $allowLiteralDelta = false ): array {
		if ( $id < 1 ) {
			throw new \InvalidArgumentException( 'Expected a positive page ID' );
		}
		$db = $connection ?? self::database();
		$page = $db->newSelectQueryBuilder()
			->select( [ 'page_title', 'page_namespace', 'page_latest', 'page_is_redirect', 'rev_deleted' ] )
			->from( 'page' )->leftJoin( 'revision', null, 'rev_id = page_latest AND rev_page = page_id' )
			->where( [ 'page_id' => $id ] )->caller( __METHOD__ )->fetchRow();
		$status = match ( true ) {
			!$page => 'missing-source',
			(int)$page->page_namespace !== NS_MAIN => 'outside-main',
			(int)$page->page_is_redirect !== 0 => 'redirect-source',
			!isset( $page->rev_deleted ) || (int)$page->rev_deleted !== 0 => 'not-public',
			default => 'inspect',
		};
		$candidate = null;
		$origin = 'none';
		if ( $status === 'inspect' ) {
			$title = Title::makeTitle( NS_MAIN, $page->page_title );
			$inspection = null;
			if ( $reuseReviewed && $forcePrivate && $traceTemplates && $db->trxLevel() ) {
				$state = $db->newSelectQueryBuilder()->select( '*' )->from( self::PAGES )
					->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchRow();
				if ( $state ) {
					$inspection = GraphCandidate::reuseReviewed( $title, $state, self::storedEdges( $db, $id ), $allowLiteralDelta );
				}
			}
			// The editorial caller may only reuse a fully checked literal
			// projection. Never fall back to a private parse on its save path.
			$inspection ??= $allowLiteralDelta || ( PHP_SAPI !== 'cli' && $reuseReviewed ) ?
				[ 'status' => 'literal-proof-unavailable' ] :
				GraphCandidate::inspect( $title, $parseMissing, $forcePrivate, $traceTemplates );
			$origin = $inspection['origin'] ?? 'none';
			$status = $inspection['status'];
			$candidate = $inspection['candidate'] ?? null;
			if ( $candidate && ( $candidate->identity['pageId'] !== $id ||
				$candidate->identity['revisionId'] !== (int)$page->page_latest ) ) {
				$status = 'changed-observation';
				$candidate = null;
			}
		}
		return [ 'id' => $id, 'status' => $status, 'origin' => $origin, 'candidate' => $candidate ] +
			( $traceTemplates && $candidate ? [ 'template_evidence' => $inspection['template_evidence'] ] : [] ) +
			( $status === 'parser-limit' ? [ 'parser_limit_issues' => $inspection['parser_limit_issues'] ] : [] );
	}

	/** A prepared exclusion is only actionable after the existing locked recheck. */
	public static function actionable( array $prepared ): bool {
		return $prepared['candidate'] instanceof GraphCandidate ||
			in_array( $prepared['status'], [ 'missing-source', 'outside-main', 'redirect-source', 'not-public' ], true );
	}

	/** Internal staging API; a caller must not acknowledge on failure. */
	public static function applyPrepared( array $prepared, bool $observationOnly = false ): string {
		$db = self::database();
		$id = $prepared['id'];
		$candidate = $prepared['candidate'];
		if ( $candidate instanceof GraphCandidate && $candidate->identity['pageId'] === $id ) {
			return self::replace( $db, $candidate, true, $observationOnly );
		}
		if ( !$observationOnly && $candidate === null && self::actionable( $prepared ) ) {
			return self::discardExcluded( $db, $id );
		}
		return 'unavailable';
	}

	/** A literal relation model has identity and a verified definition,
	 * not a dependency on its documentation revision or cache timestamp.
	 * Both lists come from existing graph observations; the new candidate
	 * has independently checked the current canonical model definitions.
	 */
	public static function sameLiteralDependencies( string $left, string $right ): bool {
		$keys = static function ( string $value ): ?array {
			$rows = json_decode( $value, true );
			if ( !is_array( $rows ) || !array_is_list( $rows ) ) {
				return null;
			}
			$result = [];
			foreach ( $rows as $row ) {
				if ( ( $row['namespace'] ?? null ) !== NS_TEMPLATE ||
					!is_string( $row['title'] ?? null ) || !is_int( $row['page'] ?? null ) || $row['page'] < 1 ) {
					return null;
				}
				$result[] = [ $row['namespace'], $row['title'], $row['page'] ];
			}
			return $result;
		};
		$before = $keys( $left );
		return $before !== null && $before === $keys( $right );
	}

	/** A verified literal projection may replace finite parser evidence without
	 * changing any edge. Only discard presentation dependencies; never adopt
	 * a different canonical model identity. The owning writer must verify
	 * and synchronize the old index rows in the same transaction.
	 */
	public static function equivalentLiteral( object $old, array $edges, GraphCandidate $candidate ): bool {
		$state = self::candidateState( $candidate );
		if ( $old->wagp_status !== 'candidate' || (int)$old->wagp_valid_until < 1 ||
			$candidate->validUntil !== GraphCandidate::LITERAL_VALID_UNTIL ||
			$old->wagp_edges_hash !== self::edgeHash( $edges ) ||
			!RelationRows::sameTopology( $edges, $candidate->edges ) ||
			array_diff_key( array_diff_assoc( $state, (array)$old ), array_fill_keys( [
				'wagp_revision', 'wagp_touched', 'wagp_fingerprint', 'wagp_valid_until',
				'wagp_edges_hash', 'wagp_dependencies',
			], true ) ) ) {
			return false;
		}
		if ( self::sameLiteralDependencies( $old->wagp_dependencies, $state['wagp_dependencies'] ) ) {
			return true;
		}
		if ( !$candidate->reused || (int)$old->wagp_valid_until === GraphCandidate::LITERAL_VALID_UNTIL ) {
			return false;
		}
		$previous = json_decode( $old->wagp_dependencies, true );
		if ( !is_array( $previous ) || !array_is_list( $previous ) ) {
			return false;
		}
		foreach ( $candidate->dependencies as $dep ) {
			$matches = array_filter( $previous, static fn ( $row ): bool =>
				is_array( $row ) && ( $row['namespace'] ?? null ) === $dep['namespace'] &&
				( $row['title'] ?? null ) === $dep['title'] );
			if ( count( $matches ) !== 1 || ( reset( $matches )['page'] ?? null ) !== $dep['page'] ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Shared diagnostic comparison of an observed state and the actual
	 * ordered edge rows, not just the saved digest. The caller must own
	 * the observation boundary. A match is not global coverage evidence.
	 * Expiry may differ across parses; neither expiry may be in the past.
	 */
	public static function compareCandidate( object $state, array $storedEdges, GraphCandidate $candidate, int $now ): string {
		$expected = self::candidateState( $candidate );
		$matchesSource = true;
		foreach ( $expected as $field => $value ) {
			if ( $field === 'wagp_valid_until' || $field === 'wagp_edges_hash' ) {
				continue;
			}
			$actual = is_int( $value ) ? (int)$state->$field : $state->$field;
			$matchesSource = $matchesSource && ( $actual === $value ||
				( $field === 'wagp_dependencies' && GraphReadReview::enabled() &&
					$candidate->validUntil === GraphCandidate::LITERAL_VALID_UNTIL &&
					(int)$state->wagp_valid_until === GraphCandidate::LITERAL_VALID_UNTIL &&
					self::sameLiteralDependencies( $actual, $value ) ) );
		}
		$storedHash = self::edgeHash( $storedEdges );
		return match ( true ) {
			$state->wagp_edges_hash !== $storedHash => 'corrupt-edges',
			!$matchesSource || (int)$state->wagp_valid_until <= $now || $candidate->validUntil <= $now => 'stale-state',
			$storedHash !== $expected['wagp_edges_hash'] &&
				!( GraphReadReview::enabled() && $candidate->validUntil === GraphCandidate::LITERAL_VALID_UNTIL &&
					(int)$state->wagp_valid_until === GraphCandidate::LITERAL_VALID_UNTIL &&
					RelationRows::sameTopology( $storedEdges, $candidate->edges ) ) => 'changed-edges',
			default => 'matching-candidate',
		};
	}

	/** No runtime hook calls this method; results are aggregate-audit inputs only. */
	public static function inspectPage( int $id, bool $write = false, bool $parseMissing = false,
		bool $forcePrivate = false ): array {
		$db = self::database();
		$installed = self::available( $db );
		if ( $write && !$installed ) {
			throw new \RuntimeException( 'Staging tables not installed' );
		}
		$prepared = self::preparePage( $id, $parseMissing, $forcePrivate );
		$status = $prepared['status'];
		$origin = $prepared['origin'];
		$candidate = $prepared['candidate'];
		$storage = 'not-installed';
		$writeResult = 'not-requested';
		if ( $installed ) {
			$state = $db->newSelectQueryBuilder()->select( '*' )->from( self::PAGES )
				->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchRow();
			$storedEdges = self::storedEdges( $db, $id );
			$storage = !$state ? ( $storedEdges ? 'orphan-edges' : 'absent' ) : 'unverified-existing';
			if ( $state && $candidate ) {
				$storage = self::compareCandidate( $state, $storedEdges, $candidate, \MediaWiki\Utils\MWTimestamp::time() );
			}
			if ( $write ) {
				$writeResult = self::applyPrepared( $prepared );
			}
		}
		$resolutions = [];
		foreach ( $candidate?->edges ?? [] as $edge ) {
			$key = $edge['wage_resolution'];
			$resolutions[$key] = ( $resolutions[$key] ?? 0 ) + 1;
		}
		return [
			'status' => $status, 'origin' => $origin, 'storage_before' => $storage, 'write' => $writeResult,
			'edges' => count( $candidate?->edges ?? [] ), 'resolutions' => $resolutions,
		];
	}

	/** Only remove a source that is still excluded under a primary page lock. */
	private static function discardExcluded( IDatabase $db, int $id ): string {
		return $db->doAtomicSection( __METHOD__, static function () use ( $db, $id ): string {
			$epoch = self::lockRepairEpoch( $db );
			$page = $db->newSelectQueryBuilder()
				->select( [ 'page_title', 'page_namespace', 'page_is_redirect', 'rev_deleted' ] )
				->from( 'page' )->leftJoin( 'revision', null, 'rev_id = page_latest AND rev_page = page_id' )
				->where( [ 'page_id' => $id ] )->forUpdate()->caller( __METHOD__ )->fetchRow();
			if ( $page && (int)$page->page_namespace === NS_MAIN && !(int)$page->page_is_redirect &&
				isset( $page->rev_deleted ) && (int)$page->rev_deleted === 0 ) {
				// Do not purge a current public revision on a delayed negative
				// observation (including an anonymous permission failure).
				return 'unavailable';
			}
			$db->delete( self::EDGES, [ 'wage_parent' => $id ], __METHOD__ );
			$db->delete( self::PAGES, [ 'wagp_page' => $id ], __METHOD__ );
			self::noteWrite( $db, $epoch );
			return 'excluded-cleared';
		}, IDatabase::ATOMIC_CANCELABLE );
	}
}

/** Internal rollback of a no-op expiry chunk, never a successful repair. */
final class GraphIdenticalRenewalAbort extends \RuntimeException {
}
