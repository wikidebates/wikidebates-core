<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Utils\MWTimestamp;
use Wikimedia\Rdbms\IDatabase;

/**
 * Experimental candidate reconciliation, not certification.
 * Prepare without writer locks; commit that read transaction before apply.
 * A large local scope can be staged in bounded transactions while keeping
 * all of its observed dirty tokens pending until the last transaction.
 * Only tests invoke these workers; global/unknown scopes remain pending.
 */
final class GraphRepairBatch {
	private function __construct(
		private readonly int $epoch,
		private readonly array $changes,
		private readonly array $prepared,
		private readonly bool $localOnly = false
	) {
	}

	/**
	 * Explicit maintenance request for a bounded set of known page IDs.
	 * Use the ordinary dirty journal and dependency planner, never patch an
	 * edge directly. Missing pages with an old state retain its identity.
	 * Caller owns the transaction and commits before planning the repair.
	 */
	public static function requestRefresh( IDatabase $db, array $ids ): array {
		if ( !$ids || count( $ids ) > 100 || !$db->trxLevel() ) {
			throw new \InvalidArgumentException( 'Expected bounded refresh IDs in a transaction' );
		}
		foreach ( $ids as $id ) {
			if ( !is_int( $id ) || $id < 1 ) {
				throw new \InvalidArgumentException( 'Invalid refresh page ID' );
			}
		}
		$ids = array_values( array_unique( $ids ) );
		$changes = [];
		foreach ( $db->newSelectQueryBuilder()->select( [ 'page_id', 'page_namespace', 'page_title' ] )
			->from( 'page' )->where( [ 'page_id' => $ids ] )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$id = (int)$row->page_id;
			$changes[$id] = [ 'namespace' => (int)$row->page_namespace, 'title' => $row->page_title, 'page' => $id ];
		}
		$missing = array_values( array_diff( $ids, array_keys( $changes ) ) );
		if ( $missing ) {
			foreach ( $db->newSelectQueryBuilder()->select( [ 'wagp_page', 'wagp_title' ] )
				->from( GraphStore::PAGES )->where( [ 'wagp_page' => $missing ] )
				->caller( __METHOD__ )->fetchResultSet() as $row ) {
				$id = (int)$row->wagp_page;
				$changes[$id] = [ 'namespace' => NS_MAIN, 'title' => $row->wagp_title, 'page' => $id ];
			}
		}
		if ( $changes ) {
			GraphChangeJournal::record( $db, array_values( $changes ) );
		}
		return [ 'requested' => $ids, 'recorded' => array_keys( $changes ),
			'absent' => array_values( array_diff( $ids, array_keys( $changes ) ) ) ];
	}

	private static function plan( IDatabase $db, int $identityLimit, ?callable $observationPlanner = null,
		bool $complete = false, ?callable $verifiedPlanner = null ): array {
		if ( !GraphStore::available( $db ) || !$db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ) {
			return [ 'status' => 'not-installed' ];
		}
		// Read epoch before any graph/scope observation. Every competing
		// GraphStore write advances it, so a later repair cannot publish a
		// scope planned against older graph rows.
		$epoch = GraphChangeJournal::epoch( $db );
		$changes = GraphChangeJournal::pending( $db, $identityLimit + ( $complete ? 1 : 0 ) );
		if ( !$changes ) {
			return [ 'status' => 'empty' ];
		}
		if ( $complete && count( $changes ) > $identityLimit ) {
			return [ 'status' => 'journal-budget' ];
		}
		$planningStart = hrtime( true );
		$plan = $verifiedPlanner === null ? null : $verifiedPlanner( $db, $epoch, $changes );
		$indexed = $plan !== null;
		// A complete local publication must have an independently
		// sealed plan. Do not silently substitute a second exhaustive
		// plan when the publication-specific prerequisite was refused.
		if ( $complete && $verifiedPlanner !== null && !$indexed ) {
			return [ 'status' => 'sealed-index-unavailable' ];
		}
		if ( $indexed ) {
			if ( $plan['mode'] !== 'targeted' || !$plan['sources'] || $plan['reason'] !== 'verified-index' ) {
				throw new \LogicException( 'Invalid verified dependency plan' );
			}
		} else {
			$started = hrtime( true );
			$plan = GraphRepairScope::plan( $db, $changes );
			if ( $observationPlanner !== null ) {
				// The shadow comparison remains on the ordinary fallback.
				$observationPlanner( $db, $epoch, $changes, $plan,
					(int)round( ( hrtime( true ) - $started ) / 1000 ) );
			}
		}
		$counts = [ 'identities' => count( $changes ), 'sources' => count( $plan['sources'] ) ];
		if ( $verifiedPlanner !== null ) {
			$counts += [ 'planner_mode' => $indexed ? 'indexed' : 'scan-fallback',
				'planner_elapsed_us' => (int)round( ( hrtime( true ) - $planningStart ) / 1000 ),
				'planner_matched_rows' => $indexed ? $plan['matched_rows'] : 0 ];
		}
		if ( $plan['mode'] !== 'targeted' ) {
			return [ 'status' => 'full-audit-required', 'reason' => $plan['reason'] ] + $counts;
		}
		// First renewal experiment deliberately excludes template changes,
		// transclusion fanout and exceptional/global operations. Even local
		// observations are not proof that all dynamic inputs were captured.
		$localOnly = true;
		foreach ( $changes as $entry ) {
			$localOnly = $localOnly && $entry['namespace'] === NS_MAIN;
		}
		foreach ( $plan['sources'] as $reasons ) {
			$localOnly = $localOnly && !in_array( 'transclusion', $reasons, true );
		}
		return [
			'local_only' => $localOnly,
			'status' => 'planned', 'epoch' => $epoch, 'changes' => $changes,
			'ids' => array_keys( $plan['sources'] ), 'source_reasons' => $plan['sources'],
		] + $counts;
	}

	private static function prepareSources( array $ids, bool $parseMissing, bool $forcePrivate = false,
		bool $verify = false, bool $reuseReviewed = false, ?IDatabase $connection = null,
		bool $allowLiteralDelta = false ): array {
		$prepared = [];
		foreach ( $ids as $id ) {
			$source = GraphStore::preparePage( $id, $parseMissing, $forcePrivate, $verify, $reuseReviewed,
				$connection, $allowLiteralDelta );
			if ( !GraphStore::actionable( $source ) ) {
				return [ 'status' => 'unavailable-source', 'reason' => $source['status'],
					'source_id' => $id, 'parser_limit_issues' => $source['parser_limit_issues'] ?? [] ];
			}
			$prepared[] = $source;
		}
		return [ 'status' => 'prepared', 'prepared' => $prepared ];
	}

	private static function validateBounds( int $identityLimit, int $sourceLimit ): void {
		if ( $identityLimit < 1 || $identityLimit > 100 || $sourceLimit < 1 || $sourceLimit > 100 ) {
			throw new \InvalidArgumentException( 'Expected bounded repair batch' );
		}
	}

	/** The caller owns the primary read transaction; no checkpoint is published. */
	public static function prepare( int $identityLimit = 25, int $sourceLimit = 25,
		bool $parseMissing = false, bool $forcePrivate = false ): array {
		self::validateBounds( $identityLimit, $sourceLimit );
		$plan = self::plan( GraphStore::database(), $identityLimit );
		if ( $plan['status'] !== 'planned' ) {
			return $plan;
		}
		$counts = [ 'identities' => $plan['identities'], 'sources' => $plan['sources'] ];
		if ( $plan['sources'] > $sourceLimit ) {
			return [ 'status' => 'scope-too-large' ] + $counts;
		}
		$source = self::prepareSources( $plan['ids'], $parseMissing, $forcePrivate );
		if ( $source['status'] !== 'prepared' ) {
			return $source + $counts;
		}
		return [
			'status' => 'prepared',
			'batch' => new self( $plan['epoch'], $plan['changes'], $source['prepared'], $plan['local_only'] ),
		] + $counts;
	}

	/**
	 * Private complete-scope reference preparation. The batch is constructed
	 * by the real planner, not supplied by the caller. Reuse these exact
	 * private traced projections for evidence AND verified writes.
	 * The caller owns a consistent read snapshot.
	 */
	public static function prepareCompleteReference( int $limit = 100, ?callable $verifiedPlanner = null,
		bool $reuseReviewed = false, ?IDatabase $readOnlyConnection = null ): array {
		$db = $readOnlyConnection ?? GraphStore::database();
		$editorial = PHP_SAPI !== 'cli' || $readOnlyConnection !== null;
		if ( !$db->trxLevel() || ( $editorial && ( !$reuseReviewed || $verifiedPlanner === null ||
			$limit > 10 || !GraphReadReview::enabled() ) ) ) {
			return [ 'status' => 'fresh-reviewed-reference-required' ];
		}
		self::validateBounds( $limit, $limit );
		$plan = self::plan( $db, $limit, null, true, $verifiedPlanner );
		if ( $plan['status'] !== 'planned' ) {
			return $plan;
		}
		if ( !$plan['sources'] || $plan['sources'] > $limit ) {
			return [ 'status' => 'source-budget' ];
		}
		if ( $editorial && !$plan['local_only'] ) {
			return [ 'status' => 'nonlocal-editorial-scope' ];
		}
		$source = self::prepareSources( $plan['ids'], true, true, true,
			$reuseReviewed && $verifiedPlanner !== null && $plan['local_only'],
			$readOnlyConnection, $readOnlyConnection !== null );
		if ( $source['status'] !== 'prepared' ) {
			return $source;
		}
		$prepared = $source['prepared'];
		return [
			'status' => 'prepared', 'epoch' => $plan['epoch'], 'changes' => $plan['changes'],
			'source_reasons' => $plan['source_reasons'], 'prepared' => $prepared,
		] + ( $readOnlyConnection === null ?
			[ 'batch' => new self( $plan['epoch'], $plan['changes'], $prepared, $plan['local_only'] ) ] : [] ) +
			array_intersect_key( $plan, array_flip( [ 'planner_mode', 'planner_elapsed_us', 'planner_matched_rows' ] ) );
	}

	/**
	 * Use a fresh primary transaction after preparation. Hold control before
	 * source locks; acknowledge exact tokens last. Any rejected source or
	 * superseded token rolls back this entire bounded write transaction.
	 * The caller commits the primary transaction after success.
	 */
	public function apply(): array {
		return $this->applyChunk( true );
	}

	/**
	 * Optional private observation writer, never selected by a web
	 * caller. It runs in the same graph transaction AFTER the verified
	 * writes and exact acknowledgements. Unexpected failure cancels
	 * that entire chunk. No reader/checkpoint authority is added.
	 */
	private function applyIndexedChunk( bool $final, callable $synchronize, bool $verify,
		bool $deferTerminalStates, ?callable $referenceGuard = null,
		string $guardRefusal = 'scope-publication-unavailable', ?array $renewal = null,
		bool $observationOnly = false ): array {
		$db = GraphStore::database();
		return $db->doAtomicSection( __METHOD__, function () use (
			$db, $final, $synchronize, $verify, $deferTerminalStates, $referenceGuard, $guardRefusal, $renewal, $observationOnly
		): array {
			if ( $referenceGuard !== null ) {
				if ( GraphChangeJournal::epoch( $db, true ) !== $this->epoch ) {
					return [ 'status' => 'superseded-epoch', 'acknowledged' => 0, 'coverage_certified' => false ];
				}
				if ( !$referenceGuard( $db, $this->epoch, array_column( $this->prepared, 'id' ), $final ) ) {
					return [ 'status' => $guardRefusal, 'acknowledged' => 0,
						'coverage_certified' => false ];
				}
			}
			$result = $this->applyChunk( $final, $renewal, $verify, $deferTerminalStates, $observationOnly );
			if ( in_array( $result['status'], [ 'staged-chunk', 'reconciled-candidates' ], true ) ) {
				$synchronize( $db, $this->epoch, $result['epoch'], array_column( $this->prepared, 'id' ) );
			}
			return $result;
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * Finish a complete, already independently compared neutral editorial
	 * batch in the caller's transaction. No publication or worker wait.
	 * The same index guard, exact-token acknowledgements, row verification
	 * and baseline carry-forward used by maintenance still apply.
	 */
	public function applyEditorialLiteral( string $contract, string $language,
		callable $guard, callable $synchronize ): array {
		$limit = PHP_SAPI === 'cli' ? 100 : 10;
		if ( !GraphReadReview::enabled() || !$this->localOnly ||
			!$this->prepared || count( $this->prepared ) > $limit ) {
			return [ 'status' => 'unsupported-editorial-scope' ];
		}
		foreach ( $this->prepared as $source ) {
			if ( !( $source['candidate'] instanceof GraphCandidate ) || !$source['candidate']->reused ) {
				return [ 'status' => 'unverified-editorial-source' ];
			}
		}
		return $this->applyIndexedChunk( true, $synchronize, true, false,
			function ( IDatabase $db, int $epoch ) use ( $guard, $contract, $limit ): bool {
				return $guard( $db, $epoch ) &&
					GraphChangeJournal::lockedBaseline( $db, $epoch, $contract, MWTimestamp::time() ) !== null &&
					GraphChangeJournal::matchesFence( $db, $contract, time() ) &&
					GraphChangeJournal::pending( $db, $limit + 1 ) === $this->changes;
			}, 'editorial-scope-superseded', [ 'contract' => $contract, 'language' => $language ], true );
	}

	/**
	 * Run this already prepared reference through the exact verified writer.
	 * No second planning pass or projection preparation. Every chunk checks
	 * the published scope under the real epoch lock. Only the owning
	 * transaction may update its index/publication; progress follows commit.
	 * Private CLI experiment: never a request-selected worker.
	 */
	public function runPreparedReferenceCampaign( int $chunkSize, callable $guard,
		callable $synchronize, ?callable $progress = null ): array {
		$db = GraphStore::database();
		if ( PHP_SAPI !== 'cli' || $db->trxLevel() || $chunkSize < 1 || $chunkSize > 10 ||
			!$this->prepared || count( $this->prepared ) > 100 ) {
			throw new \InvalidArgumentException( 'Expected a fresh bounded verified reference campaign' );
		}
		$epoch = $this->epoch;
		$counts = [ 'planned_sources' => count( $this->prepared ), 'processed_sources' => 0,
			'committed_chunks' => 0, 'acknowledged' => 0, 'coverage_certified' => false,
			'verified' => 0, 'verified_exclusions' => 0, 'deferred_terminal_occurrences' => 0 ];
		$chunks = array_chunk( $this->prepared, $chunkSize );
		foreach ( $chunks as $i => $prepared ) {
			$final = $i === count( $chunks ) - 1;
			$chunk = new self( $epoch, $this->changes, $prepared, $this->localOnly );
			$result = $chunk->applyIndexedChunk( $final, $synchronize, true, true, $guard );
			MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			if ( !in_array( $result['status'], [ 'staged-chunk', 'reconciled-candidates' ], true ) ) {
				return [ 'status' => $result['status'] ] + $counts;
			}
			$epoch = $result['epoch'];
			$counts['processed_sources'] += $result['sources'];
			$counts['committed_chunks']++;
			$counts['acknowledged'] = $result['acknowledged'];
			foreach ( [ 'verified', 'verified_exclusions', 'deferred_terminal_occurrences' ] as $key ) {
				$counts[$key] += $result[$key];
			}
			if ( $progress !== null ) {
				$progress( $counts );
			}
		}
		return [ 'status' => 'reconciled-candidates' ] + $counts;
	}

	/**
	 * Test-only experiment: carry an existing synthetic checkpoint across
	 * one completely repaired, independently checked local batch. Never
	 * issue a first checkpoint, extend its lifetime, or promote authority.
	 * Ordinary apply/runCampaign continue to clear checkpoints.
	 */
	public function applyWithExperimentalRenewal( string $contract, string $language ): array {
		if ( !preg_match( '/^[0-9a-f]{64}$/D', $contract ) || !in_array( $language, [ 'fr', 'en' ], true ) ) {
			throw new \InvalidArgumentException( 'Invalid experimental renewal contract' );
		}
		return $this->applyChunk( true, [ 'contract' => $contract, 'language' => $language ] );
	}

	/**
	 * An existing but nonpublic/inconsistent source or target cannot be
	 * treated as an absent vertex. Defer experimental renewal WITHOUT
	 * changing any staged row or acknowledging its token. The dirty
	 * gate remains closed; if visibility is restored before expiry a
	 * fresh plan can repair the existing baseline. Ordinary explicit
	 * staging is unchanged. This is not a hidden-content retention
	 * policy or permission to serve the old private staging rows.
	 */
	private function hasUnavailablePublicInput(): bool {
		foreach ( $this->prepared as $source ) {
			if ( $source['status'] === 'not-public' ) {
				return true;
			}
			$candidate = $source['candidate'];
			if ( $candidate instanceof GraphCandidate ) {
				$observations = RelationRows::targetObservations( $candidate->edges );
				if ( $observations !== null && in_array( 'not-public', array_column( $observations, 'status' ), true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	private function renewalScopeSupported( string $language, bool $observationOnly = false ): bool {
		$limit = $observationOnly && PHP_SAPI === 'cli' ? 100 : 25;
		if ( !$this->localOnly || !$this->prepared || count( $this->prepared ) > $limit ||
			MediaWikiServices::getInstance()->getContentLanguage()->getCode() !== $language ) {
			return false;
		}
		foreach ( $this->prepared as $source ) {
			$candidate = $source['candidate'];
			// Physical absence and a real public redirect are the two
			// narrow exclusions eligible for the post-write witness.
			// A hidden, unavailable or outside-main source is not proof.
			if ( $candidate === null && in_array( $source['status'], [ 'missing-source', 'redirect-source' ], true ) ) {
				continue;
			}
			// A current ParserCache hit may omit resource reports and
			// transclusions. Only independently checked projections may
			// carry the baseline; still not a coverage proof.
			if ( !GraphCandidate::preparedProjection( $source ) ||
				!$candidate instanceof GraphCandidate || $candidate->language !== $language ||
				!in_array( $candidate->kind, [ RelationRows::ARGUMENT, RelationRows::DEBATE ], true ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Independent post-write checks for bounded exclusions. The caller
	 * holds the repair epoch and the source locks taken by applyPrepared.
	 * Check the actual current row and revision, not a redirect flag
	 * alone. Reuse the audit's redirect witness rather than trusting a
	 * cached redirect target or the staged trace.
	 */
	private static function excludedSourcesMatch( IDatabase $db, array $expected ): bool {
		if ( !$expected ) {
			return true;
		}
		$ids = array_keys( $expected );
		$pages = $titles = [];
		foreach ( $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest',
				'page_touched', 'page_is_redirect', 'page_content_model', 'rev_deleted' ] )
			->from( 'page' )->leftJoin( 'revision', null, 'rev_id=page_latest AND rev_page=page_id' )
			->where( [ 'page_id' => $ids ] )->forUpdate()->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$id = (int)$row->page_id;
			if ( $expected[$id] !== 'redirect-source' ||
				(int)$row->page_namespace !== NS_MAIN || !(int)$row->page_is_redirect ||
				$row->page_content_model !== 'wikitext' || (int)$row->page_latest < 1 ||
				!isset( $row->rev_deleted ) || (int)$row->rev_deleted !== 0 ) {
				return false;
			}
			$title = Title::makeTitle( NS_MAIN, $row->page_title );
			if ( !$title->canExist() || $title->getDBkey() !== $row->page_title ) {
				return false;
			}
			$pages[$id] = $row;
			$titles[$id] = $title;
		}
		$public = AnonymousCacheSafety::forTitles( $titles );
		foreach ( $expected as $id => $status ) {
			if ( $status === 'missing-source' && !isset( $pages[$id] ) ) {
				continue;
			}
			$page = $pages[$id] ?? null;
			$identity = $public[$id]['identity'] ?? null;
			if ( $status !== 'redirect-source' || !$page || !$identity ||
				$identity['pageId'] !== $id || $identity['revisionId'] !== (int)$page->page_latest ||
				$identity['touched'] !== (string)$page->page_touched ||
				GraphStoredAudit::redirectDestination( $id, (int)$page->page_latest ) === null ) {
				return false;
			}
		}
		// No excluded identity may retain source state, outgoing rows,
		// or a resolved incoming edge. References to its name or redirect
		// trace are NOT erased: the affected parents' existing independent
		// audit verifies each literal target, hop and terminal state.
		foreach ( [
			[ GraphStore::PAGES, 'wagp_page' ],
			[ GraphStore::EDGES, 'wage_parent' ],
			[ GraphStore::EDGES, 'wage_child' ],
		] as [ $table, $field ] ) {
			if ( $db->newSelectQueryBuilder()->select( $field )->from( $table )
				->where( [ $field => $ids ] )->limit( 1 )->forUpdate()
				->caller( __METHOD__ )->fetchField() !== false ) {
				return false;
			}
		}
		return true;
	}

	private function applyChunk( bool $final, ?array $renewal = null, bool $verify = false,
		bool $deferTerminalStates = false, bool $observationOnly = false ): array {
		$db = GraphStore::database();
		try {
			return $db->doAtomicSection( __METHOD__, function () use ( $db, $final, $renewal, $verify, $deferTerminalStates, $observationOnly ): array {
				if ( GraphChangeJournal::epoch( $db, true ) !== $this->epoch ) {
					throw new GraphRepairAbort( 'superseded-epoch' );
				}
				$baselineUntil = null;
				$renewalStatus = 'not-requested';
				if ( $renewal !== null ) {
					// Before ANY write or acknowledgement: do not destroy
					// a still usable baseline just because an input is
					// temporarily unreadable. A new plan is required after
					// it becomes public. Never reopen the gate on this path.
					if ( $this->hasUnavailablePublicInput() ) {
						throw new GraphRepairAbort( 'unavailable-public-input' );
					}
					if ( !$final || !$this->renewalScopeSupported( $renewal['language'], $observationOnly ) ) {
						$renewalStatus = 'unsupported-scope';
					} else {
						$baselineUntil = GraphChangeJournal::lockedBaseline(
							$db, $this->epoch, $renewal['contract'], MWTimestamp::time()
						);
						$renewalStatus = $baselineUntil === null ? 'no-valid-baseline' : 'baseline-observed';
					}
				}
				$writes = [];
				foreach ( $this->prepared as $source ) {
					$result = GraphStore::applyPrepared( $source, $observationOnly );
					if ( !in_array( $result, [ 'staged', 'unchanged-edges', 'excluded-cleared' ], true ) ) {
						throw new GraphRepairAbort( 'unavailable-source' );
					}
					$writes[$result] = ( $writes[$result] ?? 0 ) + 1;
				}
				$verified = null;
				if ( $verify ) {
					// Reuse exactly the normal bounded verification; observation
					// batches stay in ONE transaction, not one publication per chunk.
					$verified = [ 'sources' => 0, 'excluded' => 0, 'deferred_terminal_occurrences' => 0 ];
					foreach ( array_chunk( $this->prepared, 10 ) as $chunk ) {
						$fact = GraphStoredAudit::verifyPrepared( $chunk,
							MediaWikiServices::getInstance()->getContentLanguage()->getCode(), $deferTerminalStates );
						foreach ( $verified as $key => $count ) {
							$verified[$key] += $fact[$key] ?? 0;
						}
					}
				}
				// Independently check the newly written rows and the actual
				// model definitions before acknowledging the observed tokens.
				// No parse or whole-wiki validation occurs under these locks.
				$until = null;
				if ( $baselineUntil !== null ) {
					$models = GraphLiteralEvidence::inspectModels( $renewal['language'] );
					$ids = $excluded = [];
					foreach ( $this->prepared as $source ) {
						if ( $source['candidate'] instanceof GraphCandidate ) {
							$ids[] = $source['id'];
						} else {
							$excluded[$source['id']] = $source['status'];
						}
					}
					if ( $models['status'] !== 'compatible-models' || !self::excludedSourcesMatch( $db, $excluded ) ) {
						$renewalStatus = 'incomplete-evidence';
					} elseif ( !$ids ) {
						// No remaining source was affected (e.g. deleting
						// an isolated argument). Preserve, never extend, the
						// existing expiry; do not fabricate a negative row.
						$until = $baselineUntil;
					} else {
						$evidence = GraphStoredAudit::inspectBatch( $ids, $renewal['language'], MWTimestamp::time(), true );
						if ( $evidence['status'] !== 'observations-match' ||
							( $evidence['literal']['agrees'] ?? 0 ) !== count( $ids ) ||
							$evidence['min_valid_until'] === null ) {
							$renewalStatus = 'incomplete-evidence';
						} else {
							$until = min( $baselineUntil, $evidence['min_valid_until'] );
						}
					}
				}
				if ( $observationOnly && ( $until === null || $until <= MWTimestamp::time() ) ) {
					throw new GraphRepairAbort( 'unverified-observation-rebind' );
				}
				if ( $final ) {
					foreach ( $this->changes as $entry ) {
						if ( !GraphChangeJournal::acknowledge( $db, $entry, $observationOnly ) ) {
							throw new GraphRepairAbort( 'superseded-token' );
						}
					}
				}
				$epoch = GraphChangeJournal::epoch( $db, true );
				if ( $until !== null ) {
					$now = MWTimestamp::time();
					if ( $until <= $now ) {
						$renewalStatus = 'expired-during-repair';
					} else {
						// Keep the verified baseline through multiple local
						// batches, even if ordinary tokens remain. Reads
						// still require an empty journal. Global quarantine
						// or an incomplete batch cannot carry it forward.
						$renewalStatus = GraphChangeJournal::carryForward(
							$db, $epoch, $renewal['contract'], $until, $now
						);
					}
				}
				if ( $observationOnly && ( $epoch !== $this->epoch || $renewalStatus !== 'carried-forward' ) ) {
					throw new GraphRepairAbort( 'unverified-observation-rebind' );
				}
				return [
					'status' => $final ? 'reconciled-candidates' : 'staged-chunk',
					'sources' => count( $this->prepared ),
					'acknowledged' => $final ? count( $this->changes ) : 0,
					'writes' => $writes,
					// Observe the exact epoch INSIDE our write transaction.
					// Never adopt a competing worker's epoch after commit.
					'epoch' => $epoch,
					'coverage_certified' => false,
				] + ( $verified === null ? [] : [ 'verified' => $verified['sources'],
					'verified_exclusions' => $verified['excluded'],
					'deferred_terminal_occurrences' => $verified['deferred_terminal_occurrences'] ?? 0 ] ) + ( $renewal === null ? [] : [ 'renewal' => $renewalStatus,
					'valid_until' => in_array( $renewalStatus, [ 'carried-forward', 'retained-pending' ], true ) ?
						$until : null ] );
			}, IDatabase::ATOMIC_CANCELABLE );
		} catch ( GraphRepairAbort $e ) {
			return [ 'status' => $e->getMessage(), 'acknowledged' => 0, 'coverage_certified' => false ] +
				( $renewal === null ? [] : [ 'renewal' => 'aborted', 'valid_until' => null ] );
		}
	}

	/**
	 * Private CLI recovery experiment: one bounded selective batch, based
	 * only on an exhaustive fresh in-process audit. Never accepts an exported
	 * report or caller-supplied source IDs, never clears the quarantine, and
	 * never publishes an index seal or checkpoint. Caller must hold the
	 * installation maintenance lock. A later independent audit is required.
	 */
	public static function repairQuarantine( string $language, int $inventoryLimit, int $repairLimit = 10,
		?callable $progress = null ): array {
		$db = GraphStore::database();
		$services = MediaWikiServices::getInstance();
		if ( PHP_SAPI !== 'cli' || $db->trxLevel() ||
			!in_array( $language, [ 'fr', 'en' ], true ) ||
			$services->getContentLanguage()->getCode() !== $language ||
			$inventoryLimit < 1 || $inventoryLimit > 100000 || $repairLimit < 1 || $repairLimit > 10 ) {
			throw new \InvalidArgumentException( 'Expected a fresh bounded private quarantine repair' );
		}
		$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$empty = [
			'processed_sources' => 0, 'acknowledged' => 0, 'coverage_certified' => false,
			'publication_authorized' => false,
		];
		if ( !GraphStore::available( $db ) || !$db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ) {
			$commit();
			return [ 'status' => 'not-installed' ] + $empty;
		}
		$epoch = GraphChangeJournal::epoch( $db );
		$entries = GraphChangeJournal::pending( $db, GraphChangeJournal::MAX_QUARANTINE_ENTRIES + 1 );
		$commit();
		if ( ( $entries[0]['namespace'] ?? null ) !== -2 ) {
			return [ 'status' => 'quarantine-absent' ] + $empty;
		}
		if ( count( $entries ) > GraphChangeJournal::MAX_QUARANTINE_ENTRIES ) {
			return [ 'status' => 'quarantine-journal-budget' ] + $empty;
		}
		$audit = GraphStoredAudit::run( $language, $inventoryLimit, 10, $progress, true, true, true, true );
		if ( !in_array( $audit['status'], [ 'quarantine-observations-match', 'discrepancies' ], true ) ) {
			return [ 'status' => $audit['status'] ] + $empty;
		}
		if ( $audit['epoch_start'] !== $epoch || $audit['epoch_end'] !== $epoch ||
			!$audit['quarantine_tokens_stable'] || !$audit['quarantine_inventory_complete'] ||
			$audit['quarantine_entries_observed'] !== count( $entries ) ||
			!$audit['context_stable'] || !$audit['model_contract_stable'] ||
			( $audit['model_storage']['agrees'] ?? 0 ) !== 6 ) {
			return [ 'status' => 'unverified-quarantine-audit' ] + $empty;
		}
		$ids = $audit['quarantine_issue_source_sample'];
		if ( $audit['quarantine_issue_sample_truncated'] || count( $ids ) > $repairLimit ) {
			return [ 'status' => 'quarantine-repair-budget' ] + $empty;
		}
		if ( $audit['status'] === 'discrepancies' && ( !$ids || count( $ids ) !== $audit['issue_sources'] ) ) {
			return [ 'status' => 'unattributed-discrepancies' ] + $empty;
		}
		// Prepare every affected source before any writer lock. No public
		// visibility failure may be reinterpreted as physical absence.
		$prepared = [];
		$excluded = [];
		if ( $ids ) {
			$plan = self::prepareSources( $ids, true, true, true );
			$commit();
			if ( $plan['status'] !== 'prepared' ) {
				return [ 'status' => 'unavailable-source' ] + $empty;
			}
			$prepared = $plan['prepared'];
			foreach ( $prepared as $source ) {
				if ( $source['candidate'] === null ) {
					if ( !in_array( $source['status'], [ 'missing-source', 'redirect-source' ], true ) ) {
						return [ 'status' => 'unverified-exclusion' ] + $empty;
					}
					$excluded[$source['id']] = $source['status'];
				}
			}
		}
		$batch = new self( $epoch, $entries, $prepared );
		if ( $batch->hasUnavailablePublicInput() ) {
			return [ 'status' => 'unavailable-public-input' ] + $empty;
		}
		// The audit released its locks. Reacquire the ORIGINAL full dirty
		// set, not just its count or the repair epoch. Verify runtime/model
		// evidence and the inventory bound again before the first write.
		$checkContext = static function () use ( $db, $audit, $language ): bool {
			$context = GraphValidationContext::inspect( $db );
			$models = GraphLiteralEvidence::inspectModels( $language );
			if ( $context['status'] !== 'context-observed' ||
				$context['context_sha256'] !== $audit['context_start']['context_sha256'] ||
				$models['status'] !== 'compatible-models' ||
				hash( 'sha256', serialize( $models ) ) !== $audit['model_contract_sha256'] ) {
				return false;
			}
			$inputs = array_map( static fn ( array $model ): array =>
				[ 'status' => 'public', 'identity' => $model['identity'] ], $models['models'] );
			return array_count_values( GraphInputEvidence::inspect( $db, $inputs ) ) === [ 'agrees' => 6 ];
		};
		try {
			$result = $db->doAtomicSection( __METHOD__, static function () use (
				$db, $epoch, $entries, $audit, $batch, $ids, $excluded, $checkContext, $empty
			): array {
				$boundary = GraphChangeJournal::lockQuarantineEpoch( $db, $epoch, $entries );
				if ( $boundary !== 'quarantine-locked' ) {
					return [ 'status' => $boundary ] + $empty;
				}
				if ( !$checkContext() ||
					GraphInventory::upperBound( $db, true ) !== $audit['quarantine_inventory_through'] ) {
					return [ 'status' => 'superseded-quarantine-evidence' ] + $empty;
				}
				if ( !$ids ) {
					return [ 'status' => 'quarantine-no-repair-needed', 'epoch' => $epoch ] + $empty;
				}
				// Reuse the ordinary verified writer with final=false:
				// no acknowledgement even on a completely successful batch.
				// Strict terminal checks; no migration-only deferral.
				$staged = $batch->applyChunk( false, null, true );
				if ( $staged['status'] !== 'staged-chunk' ) {
					throw new GraphRepairAbort( $staged['status'] );
				}
				if ( !self::excludedSourcesMatch( $db, $excluded ) || !$checkContext() ||
					GraphChangeJournal::lockQuarantineEpoch( $db, $staged['epoch'], $entries ) !== 'quarantine-locked' ) {
					throw new GraphRepairAbort( 'unverified-quarantine-repair' );
				}
				return [ 'status' => 'quarantine-candidates-repaired', 'epoch' => $staged['epoch'],
					'processed_sources' => $staged['sources'], 'writes' => $staged['writes'],
					'verified' => $staged['verified'], 'verified_exclusions' => $staged['verified_exclusions'],
				] + $empty;
			}, IDatabase::ATOMIC_CANCELABLE );
		} catch ( GraphPreparedComparisonFailure $e ) {
			$result = [ 'status' => 'unverified-quarantine-repair' ] + $empty;
		} catch ( GraphRepairAbort $e ) {
			$result = [ 'status' => $e->getMessage() ] + $empty;
		}
		$commit();
		return $result;
	}

	/**
	 * Large local scope, bounded memory and lock duration. Owns the primary
	 * commit boundaries, so MUST run in a dedicated maintenance process
	 * starting outside any transaction. No arbitrary caller writes/locks
	 * may be mixed into it. Progress receives only committed aggregate counts.
	 *
	 * Keep the original in-memory scope (including sources whose dependency
	 * disappears after repair) and tokens for this invocation. Every chunk
	 * is independently committed. A failure/interruption retains all dirty
	 * entries and earlier candidate repairs; a retry builds a fresh scope.
	 * No persisted resume cursor or external certification is trusted.
	 */
	public static function runCampaign( int $identityLimit = 25, int $chunkSize = 25,
		bool $parseMissing = false, int $maxChunks = 1000, ?callable $progress = null,
		bool $forcePrivate = false, bool $verify = false, bool $deferTerminalStates = false,
		?callable $observationWriter = null, ?callable $observationPlanner = null,
		?callable $verifiedPlanner = null, ?callable $verifiedGuard = null ): array {
		self::validateBounds( $identityLimit, $chunkSize );
		if ( ( $verifiedPlanner === null ) !== ( $verifiedGuard === null ) ||
			( $verifiedPlanner !== null && $observationWriter === null ) ) {
			throw new \InvalidArgumentException( 'Verified index planning requires its private writer and chunk guard' );
		}
		if ( $observationPlanner !== null && $observationWriter === null ) {
			throw new \InvalidArgumentException( 'Scope observation requires explicit observation maintenance' );
		}
		if ( $observationWriter !== null && ( PHP_SAPI !== 'cli' || !$verify || !$forcePrivate ) ) {
			throw new \InvalidArgumentException( 'Observation writer requires the verified private CLI campaign' );
		}
		if ( $deferTerminalStates && !$verify ) {
			throw new \InvalidArgumentException( 'Terminal deferral requires verified migration repair' );
		}
		if ( $verify && ( !$forcePrivate || $chunkSize > 10 ) ) {
			throw new \InvalidArgumentException( 'Verified repair requires bounded private projections' );
		}
		if ( $maxChunks < 1 || $maxChunks > 10000 ) {
			throw new \InvalidArgumentException( 'Invalid campaign chunk budget' );
		}
		$db = GraphStore::database();
		if ( $db->trxLevel() ) {
			throw new \LogicException( 'Repair campaign requires a fresh dedicated primary connection' );
		}
		$commit = static function (): void {
			MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		};
		$plan = $observationPlanner === null && $verifiedPlanner === null ? self::plan( $db, $identityLimit ) :
			$db->doAtomicSection( __METHOD__, static fn () =>
				self::plan( $db, $identityLimit, $observationPlanner, false, $verifiedPlanner ),
				IDatabase::ATOMIC_CANCELABLE );
		$commit();
		if ( $plan['status'] !== 'planned' ) {
			return $plan + [ 'acknowledged' => 0, 'coverage_certified' => false ];
		}
		$epoch = $plan['epoch'];
		$total = $plan['sources'];
		$changes = $plan['changes'];
		$indexed = ( $plan['planner_mode'] ?? null ) === 'indexed';
		$guard = $indexed ? static fn ( IDatabase $connection, int $before, array $ids, bool $final ): bool =>
			$verifiedGuard( $connection, $before ) : null;
		$counts = [
			'planned_sources' => $total, 'processed_sources' => 0, 'committed_chunks' => 0,
			'identities' => $plan['identities'], 'writes' => [],
			'acknowledged' => 0, 'coverage_certified' => false,
		] + array_intersect_key( $plan, array_flip( [ 'planner_mode', 'planner_elapsed_us', 'planner_matched_rows' ] ) );
		for ( $offset = 0; $offset < $total && $counts['committed_chunks'] < $maxChunks; $offset += $chunkSize ) {
			// Nonlocking early aborts save unnecessary parsing. The locked
			// epoch CAS and final exact-token deletes remain authoritative.
			$status = GraphChangeJournal::epoch( $db ) !== $epoch ? 'superseded-epoch' :
				( GraphChangeJournal::matchesEntries( $db, $changes ) ? 'current' : 'superseded-token' );
			if ( $status !== 'current' ) {
				$commit();
				return [ 'status' => $status ] + $counts;
			}
			$source = self::prepareSources( array_slice( $plan['ids'], $offset, $chunkSize ), $parseMissing, $forcePrivate, $verify );
			$commit();
			if ( $source['status'] !== 'prepared' ) {
				return $source + $counts;
			}
			$final = $offset + count( $source['prepared'] ) === $total;
			$chunk = new self( $epoch, $changes, $source['prepared'] );
			$result = $observationWriter === null ?
				$chunk->applyChunk( $final, null, $verify, $deferTerminalStates ) :
				$chunk->applyIndexedChunk( $final, $observationWriter, $verify, $deferTerminalStates,
					$guard, 'index-proof-superseded' );
			$commit();
			if ( !in_array( $result['status'], [ 'staged-chunk', 'reconciled-candidates' ], true ) ) {
				return [ 'status' => $result['status'] ] + $counts;
			}
			$epoch = $result['epoch'];
			$counts['processed_sources'] += $result['sources'];
			if ( $verify ) {
				foreach ( [ 'verified', 'verified_exclusions', 'deferred_terminal_occurrences' ] as $key ) {
					$counts[$key] = ( $counts[$key] ?? 0 ) + $result[$key];
				}
			}
			$counts['committed_chunks']++;
			$counts['acknowledged'] = $result['acknowledged'];
			foreach ( $result['writes'] as $kind => $number ) {
				$counts['writes'][$kind] = ( $counts['writes'][$kind] ?? 0 ) + $number;
			}
			if ( $progress !== null ) {
				$progress( $counts );
			}
			if ( $final ) {
				return [ 'status' => 'reconciled-candidates' ] + $counts;
			}
		}
		return [ 'status' => 'incomplete-campaign' ] + $counts;
	}
}

/** Internal cancellation of a bounded staging transaction. */
final class GraphRepairAbort extends \RuntimeException {
}
