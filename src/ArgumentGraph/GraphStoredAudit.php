<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\Utils\MWTimestamp;
use Wikimedia\Rdbms\IDatabase;

/**
 * Read-only, background audit of stored evidence, not a proof of extraction
 * or capture completeness. Never publishes a checkpoint. Batches share
 * title/permission lookups instead of parsing each page again.
 */
final class GraphStoredAudit {
	private const EDGE_BUDGET = 50000;
	private const TITLE_BUDGET = 50000;

	/** The caller owns a dedicated primary read transaction. No title in results. */
	public static function inspectBatch( array $ids, string $language, int $now, bool $literal = false ): array {
		if ( !$ids || count( $ids ) > 100 || !in_array( $language, [ 'fr', 'en' ], true ) || $now < 1 ) {
			throw new \InvalidArgumentException( 'Invalid stored audit batch' );
		}
		foreach ( $ids as $id ) {
			if ( !is_int( $id ) || $id < 1 ) {
				throw new \InvalidArgumentException( 'Invalid source ID' );
			}
		}
		$db = GraphStore::database();
		$states = $edges = $titles = $issues = $sources = $dependencies = $targets = $ends = [];
		$mark = static function ( int $id, string $reason ) use ( &$issues ): void {
			$issues[$id][$reason] = true;
		};
		$remember = static function ( int $ns, string $name ) use ( &$titles ): ?string {
			if ( $ns < 0 || $name === '' || strlen( $name ) > 255 || str_contains( $name, "\0" ) ||
				preg_match( '//u', $name ) !== 1 ) {
				return null;
			}
			$key = "$ns:$name";
			if ( !isset( $titles[$key] ) ) {
				$title = Title::makeTitle( $ns, $name );
				if ( !$title->canExist() || $title->getDBkey() !== $name || $title->getNamespace() !== $ns ) {
					return null;
				}
				$titles[$key] = $title;
			}
			return $key;
		};
		foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
			->where( [ 'wagp_page' => $ids ] )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$states[(int)$row->wagp_page] = $row;
		}
		$edgeCount = 0;
		foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
			->where( [ 'wage_parent' => $ids ] )->orderBy( [ 'wage_parent', 'wage_type', 'wage_position' ] )
			->limit( self::EDGE_BUDGET + 1 )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			if ( ++$edgeCount > self::EDGE_BUDGET ) {
				return [ 'status' => 'edge-budget', 'sources' => count( $ids ), 'edges' => $edgeCount,
					'issue_sources' => count( $ids ), 'issues' => [ 'edge-budget' => count( $ids ) ],
					'min_valid_until' => null, 'unique_titles' => 0 ];
			}
			$edges[(int)$row->wage_parent][] = GraphStore::edgeFromRow( $row );
		}

		$minimum = null;
		$literalCounts = [];
		foreach ( $ids as $id ) {
			$row = $states[$id] ?? null;
			if ( !$row ) {
				$mark( $id, 'missing-state' );
				continue;
			}
			$kind = (int)$row->wagp_kind;
			$expiry = (int)$row->wagp_valid_until;
			$minimum = $minimum === null ? $expiry : min( $minimum, $expiry );
			$expectedStatus = $kind === GraphCandidate::NO_NATIVE_CALL ? GraphCandidate::NO_CALL_STATUS : 'candidate';
			if ( !in_array( $kind, [ 0, RelationRows::DEBATE, RelationRows::ARGUMENT ], true ) ||
				$row->wagp_status !== $expectedStatus || $row->wagp_language !== $language ||
				$row->wagp_format !== ArgumentMapProjection::DATA_KEY ) {
				$mark( $id, 'invalid-state-contract' );
			}
			if ( $expiry <= $now ) {
				$mark( $id, 'expired-state' );
			}
			$key = $remember( NS_MAIN, $row->wagp_title );
			if ( $key === null ) {
				$mark( $id, 'invalid-source-title' );
			} else {
				$sources[$id] = $key;
			}
			try {
				$deps = json_decode( $row->wagp_dependencies, true, 512, JSON_THROW_ON_ERROR );
				if ( !is_array( $deps ) || !array_is_list( $deps ) ) {
					throw new \UnexpectedValueException( 'Malformed dependency list' );
				}
				foreach ( $deps as $dep ) {
					if ( !is_array( $dep ) || !is_int( $dep['namespace'] ?? null ) ||
						!is_string( $dep['title'] ?? null ) || !is_int( $dep['page'] ?? null ) ||
						!is_int( $dep['revision'] ?? null ) || !is_string( $dep['fingerprint'] ?? null ) ||
						( $dep['page'] === 0 ?
							( $dep['revision'] !== 0 || $dep['fingerprint'] !== 'missing' ) :
							( $dep['page'] < 1 || $dep['revision'] < 1 || !preg_match( '/^[0-9a-f]{64}$/D', $dep['fingerprint'] ) ) ) ) {
						throw new \UnexpectedValueException( 'Malformed dependency' );
					}
					$key = $remember( $dep['namespace'], $dep['title'] );
					if ( $key === null || ( isset( $dependencies[$id][$key] ) && $dependencies[$id][$key] !== $dep ) ) {
						throw new \UnexpectedValueException( 'Invalid or conflicting dependency' );
					}
					$dependencies[$id][$key] = $dep;
				}
			} catch ( \JsonException | \UnexpectedValueException $e ) {
				$mark( $id, 'invalid-dependencies' );
			}
			$rows = $edges[$id] ?? [];
			try {
				if ( GraphStore::edgeHash( $rows ) !== $row->wagp_edges_hash ) {
					$mark( $id, 'edge-digest-mismatch' );
				}
				$observations = RelationRows::targetObservations( $rows );
				if ( $observations === null ) {
					throw new \UnexpectedValueException( 'Invalid target observations' );
				}
				foreach ( $observations as $observation ) {
					$key = $remember( NS_MAIN, $observation['title'] );
					if ( $key === null ) {
						throw new \UnexpectedValueException( 'Invalid target title' );
					}
					$targets[$id][$key] = $observation;
				}
			} catch ( \JsonException | \UnexpectedValueException $e ) {
				$mark( $id, 'invalid-target-observations' );
			}

			// A matching digest does not make an invalid edge logically valid.
			// Verify role, occurrence order, name normalization and terminal kind.
			$roles = match ( $kind ) {
				RelationRows::DEBATE => [ RelationRows::PRO, RelationRows::CON ],
				RelationRows::ARGUMENT => [ RelationRows::JUSTIFICATION, RelationRows::OBJECTION ],
				default => [],
			};
			$positions = [];
			foreach ( $rows as $edge ) {
				$role = $edge['wage_type'];
				$position = ( $positions[$role] ?? 0 ) + 1;
				$positions[$role] = $position;
				if ( !in_array( $role, $roles, true ) || $edge['wage_position'] !== $position ||
					GraphCandidate::normalize( $edge['wage_target_raw'] ) !== $edge['wage_target_title'] ) {
					$mark( $id, 'invalid-edge-contract' );
				}
				$resolution = $edge['wage_resolution'];
				if ( $resolution === 'invalid' && $edge['wage_target_title'] === null ) {
					continue;
				}
				// Conservative: unverified or nonterminating resolutions are
				// not evidence of an absent argument. Do not silently drop them.
				if ( !in_array( $resolution, [ 'argument', 'wrong-kind', 'missing', 'broken-redirect' ], true ) ) {
					$mark( $id, 'unresolved-target-kind' );
					continue;
				}
				try {
					$trace = $edge['wage_trace'] === null ? [ [
						'title' => $edge['wage_target_title'], 'id' => $edge['wage_target_page'],
						'revision' => $edge['wage_target_revision'], 'status' => $resolution,
					] ] : json_decode( $edge['wage_trace'], true, 512, JSON_THROW_ON_ERROR );
					if ( !is_array( $trace ) || !array_is_list( $trace ) || !$trace ) {
						throw new \UnexpectedValueException( 'Invalid trace' );
					}
					$terminal = end( $trace );
					foreach ( array_slice( $trace, 0, -1 ) as $step ) {
						if ( ( $step['status'] ?? null ) !== 'redirect' ) {
							throw new \UnexpectedValueException( 'Nonredirect intermediate observation' );
						}
					}
					$terminalStatus = $resolution === 'broken-redirect' ? 'missing' : $resolution;
					if ( ( $terminal['status'] ?? null ) !== $terminalStatus ||
						( $resolution === 'broken-redirect' && $edge['wage_trace'] === null ) ||
						( $resolution === 'missing' && $edge['wage_trace'] !== null ) ||
						( $resolution === 'argument' ?
							( $edge['wage_child'] === null || $edge['wage_child'] !== ( $terminal['id'] ?? null ) ) :
							$edge['wage_child'] !== null ) ) {
						throw new \UnexpectedValueException( 'Inconsistent terminal resolution' );
					}
					if ( in_array( $resolution, [ 'argument', 'wrong-kind' ], true ) ) {
						if ( !is_int( $terminal['id'] ?? null ) || $terminal['id'] < 1 ||
							!is_int( $terminal['revision'] ?? null ) || !is_string( $terminal['title'] ?? null ) ) {
							throw new \UnexpectedValueException( 'Invalid resolved identity' );
						}
						$ends[$id][] = [
							'id' => $terminal['id'], 'revision' => $terminal['revision'], 'title' => $terminal['title'],
							'kind' => $resolution === 'argument' ? RelationRows::ARGUMENT : RelationRows::DEBATE,
						];
					}
				} catch ( \JsonException | \UnexpectedValueException $e ) {
					$mark( $id, 'invalid-edge-contract' );
				}
			}
			if ( count( $titles ) > self::TITLE_BUDGET ) {
				return [ 'status' => 'title-budget', 'sources' => count( $ids ), 'edges' => $edgeCount,
					'issue_sources' => count( $ids ), 'issues' => [ 'title-budget' => count( $ids ) ],
					'min_valid_until' => null, 'unique_titles' => count( $titles ) ];
			}
		}
		$current = AnonymousCacheSafety::forTitles( $titles );
		foreach ( $sources as $id => $key ) {
			$actual = $current[$key]['identity'] ?? null;
			$row = $states[$id];
			if ( !$actual || $actual['pageId'] !== $id || $actual['revisionId'] !== (int)$row->wagp_revision ||
				$actual['touched'] !== (string)$row->wagp_touched || $actual['fingerprint'] !== $row->wagp_fingerprint ) {
				$mark( $id, 'source-identity-changed' );
			} elseif ( $literal ) {
				$status = GraphLiteralEvidence::compareStored( $row, $edges[$id] ?? [], $language );
				$literalCounts[$status] = ( $literalCounts[$status] ?? 0 ) + 1;
				if ( in_array( $status, [ 'different', 'source-unavailable' ], true ) ) {
					$mark( $id, 'literal-' . $status );
				}
			}
		}
		foreach ( $dependencies as $id => $deps ) {
			foreach ( $deps as $key => $dep ) {
				$actual = $current[$key];
				if ( $dep['page'] === 0 ? $actual['status'] !== 'missing' :
					( $actual['status'] !== 'public' || $actual['identity']['pageId'] !== $dep['page'] ||
						$actual['identity']['revisionId'] !== $dep['revision'] ||
						$actual['identity']['fingerprint'] !== $dep['fingerprint'] ) ) {
					$mark( $id, 'dependency-changed' );
				}
			}
		}
		foreach ( $targets as $id => $observations ) {
			if ( !RelationRows::observationsMatch( array_values( $observations ),
				array_map( static fn ( string $key ): array => $current[$key], array_keys( $observations ) ) ) ) {
				$mark( $id, 'target-identity-changed' );
			}
		}

		// Check the actual staged terminal kind as well as the literal
		// classification made when resolving the edge. A dynamic wrapper
		// can make a literal target classification disagree with its parse.
		$terminalIds = $terminalStates = [];
		foreach ( $ends as $entries ) {
			foreach ( $entries as $entry ) {
				$terminalIds[$entry['id']] = true;
			}
		}
		foreach ( array_chunk( array_keys( $terminalIds ), 500 ) as $chunk ) {
			foreach ( $db->newSelectQueryBuilder()->select( [
				'wagp_page', 'wagp_revision', 'wagp_title', 'wagp_kind', 'wagp_status', 'wagp_language',
				'wagp_format', 'wagp_valid_until',
			] )->from( GraphStore::PAGES )->where( [ 'wagp_page' => $chunk ] )
				->caller( __METHOD__ )->fetchResultSet() as $row ) {
				$terminalStates[(int)$row->wagp_page] = $row;
			}
		}
		foreach ( $ends as $id => $entries ) {
			foreach ( $entries as $entry ) {
				$row = $terminalStates[$entry['id']] ?? null;
				if ( !$row || (int)$row->wagp_revision !== $entry['revision'] ||
					$row->wagp_title !== $entry['title'] || (int)$row->wagp_kind !== $entry['kind'] ||
					$row->wagp_status !== 'candidate' || $row->wagp_language !== $language ||
					$row->wagp_format !== ArgumentMapProjection::DATA_KEY || (int)$row->wagp_valid_until <= $now ) {
					$mark( $id, 'terminal-state-mismatch' );
				}
			}
		}
		$counts = [];
		foreach ( $issues as $reasons ) {
			foreach ( array_keys( $reasons ) as $reason ) {
				$counts[$reason] = ( $counts[$reason] ?? 0 ) + 1;
			}
		}
		ksort( $counts, SORT_STRING );
		return [
			'status' => $issues ? 'discrepancies' : 'observations-match',
			'sources' => count( $ids ), 'edges' => $edgeCount, 'issue_sources' => count( $issues ),
			'issues' => $counts, 'min_valid_until' => $minimum, 'unique_titles' => count( $titles ),
			'literal' => $literalCounts,
		];
	}

	private static function hasPending( IDatabase $db ): bool {
		return $db->newSelectQueryBuilder()->select( 'wagc_page' )->from( GraphChangeJournal::TABLE )
			->where( 'wagc_namespace <> -1' )->limit( 1 )->caller( __METHOD__ )->fetchField() !== false;
	}

	/**
	 * Dedicated maintenance only. Short read transactions, no persisted
	 * validation cursor. No source parsing or graph/journal updates.
	 * An epoch change, dirty queue or incomplete scan prevents a clean report.
	 * This fence is conditional on complete capture, not established here.
	 */
	public static function run( string $language, int $limit = 100000, int $batchSize = 100,
		?callable $progress = null, bool $literal = false ): array {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) || $limit < 1 ||
			$batchSize < 1 || $batchSize > 100 ) {
			throw new \InvalidArgumentException( 'Invalid stored audit bounds' );
		}
		$db = GraphStore::database();
		if ( $db->trxLevel() ) {
			throw new \LogicException( 'Stored audit requires a dedicated fresh primary connection' );
		}
		if ( !GraphStore::available( $db ) || !$db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ) {
			return [ 'status' => 'not-installed', 'coverage_certified' => false ];
		}
		$commit = static fn () => MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$modelContract = $literal ? GraphLiteralEvidence::inspectModels( $language ) : null;
		if ( $literal && $modelContract['status'] !== 'compatible-models' ) {
			$commit();
			return [ 'status' => 'unavailable-models', 'model_contract' => $modelContract, 'coverage_certified' => false ];
		}
		$epoch = GraphChangeJournal::epoch( $db );
		$dirtyStart = self::hasPending( $db );
		$through = (int)$db->newSelectQueryBuilder()->select( 'MAX(wagp_page)' )->from( GraphStore::PAGES )
			->caller( __METHOD__ )->fetchField();
		$commit();
		$after = 0;
		$totals = [
			'sources' => 0, 'edges' => 0, 'issue_sources' => 0, 'issues' => [],
			'min_valid_until' => null, 'title_lookups' => 0, 'literal' => [],
		];
		while ( $after < $through && $totals['sources'] < $limit ) {
			$ids = array_map( 'intval', $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
				->where( [ $db->expr( 'wagp_page', '>', $after ), $db->expr( 'wagp_page', '<=', $through ) ] )
				->orderBy( 'wagp_page' )->limit( min( $batchSize, $limit - $totals['sources'] ) )
				->caller( __METHOD__ )->fetchFieldValues() );
			if ( !$ids ) {
				$after = $through;
				$commit();
				break;
			}
			$result = self::inspectBatch( $ids, $language, MWTimestamp::time(), $literal );
			$after = end( $ids );
			foreach ( [ 'sources', 'edges', 'issue_sources' ] as $key ) {
				$totals[$key] += $result[$key];
			}
			$totals['title_lookups'] += $result['unique_titles'];
			foreach ( $result['literal'] ?? [] as $reason => $count ) {
				$totals['literal'][$reason] = ( $totals['literal'][$reason] ?? 0 ) + $count;
			}
			foreach ( $result['issues'] as $reason => $count ) {
				$totals['issues'][$reason] = ( $totals['issues'][$reason] ?? 0 ) + $count;
			}
			if ( $result['min_valid_until'] !== null ) {
				$totals['min_valid_until'] = $totals['min_valid_until'] === null ? $result['min_valid_until'] :
					min( $totals['min_valid_until'], $result['min_valid_until'] );
			}
			$commit();
			if ( $progress !== null ) {
				$progress( $totals );
			}
		}
		$now = MWTimestamp::time();
		$structural = GraphCoverage::inspect( $db, $language, $now );
		$endEpoch = GraphChangeJournal::epoch( $db );
		$dirtyEnd = self::hasPending( $db );
		$modelStable = !$literal || GraphLiteralEvidence::inspectModels( $language ) === $modelContract;
		$commit();
		$complete = $after >= $through;
		$stable = $epoch === $endEpoch && !$dirtyStart && !$dirtyEnd;
		$structuralGaps = array_filter( [
			$structural['source_gap'], $structural['obsolete_state'], $structural['orphan_edge'],
		], static fn ( ?int $value ): bool => $value !== null );
		$expired = $totals['min_valid_until'] !== null && $totals['min_valid_until'] <= MWTimestamp::time();
		$status = match ( true ) {
			!$complete => 'incomplete-scan',
			!$stable => 'journal-not-stable',
			!$modelStable => 'model-contract-changed',
			$totals['issue_sources'] > 0 || $structuralGaps || $expired => 'discrepancies',
			default => 'observations-match',
		};
		ksort( $totals['issues'], SORT_STRING );
		return [
			'status' => $status, 'complete_staged_scan' => $complete,
			'journal_stable' => $stable, 'pending_at_start' => $dirtyStart, 'pending_at_end' => $dirtyEnd,
			'epoch_start' => $epoch, 'epoch_end' => $endEpoch,
			'structural_gaps' => [
				'source_gap' => $structural['source_gap'] !== null,
				'obsolete_state' => $structural['obsolete_state'] !== null,
				'orphan_edge' => $structural['orphan_edge'] !== null,
			],
			'expired_during_scan' => $expired,
			'literal_enabled' => $literal, 'model_contract_stable' => $modelStable,
			'coverage_certified' => false,
		] + $totals;
	}
}
