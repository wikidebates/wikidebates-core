<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphExperimentalScopePublication as Publication;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use Wikimedia\Rdbms\IDatabase;

require_once __DIR__ . '/ArgumentGraphDependencyIndex.php';
require_once __DIR__ . '/ArgumentGraphNavigationImpact.php';
require_once __DIR__ . '/ArgumentGraphScopedPublication.php';

/**
 * Explicit CLI laboratory trial inside the REAL maintenance round.
 * No normal scheduler, production descriptor, command line option,
 * schema installer, HTTP reader or cache authority enables this.
 * All writes use the existing independently verified maintenance path.
 * Optional proof refusals fall back; unexpected exceptions do not.
 */
final class ArgumentGraphScopedMaintenanceTrial {
	private static function elapsed( int $started ): float {
		return round( ( hrtime( true ) - $started ) / 1e6, 3 );
	}

	public static function runRound( IDatabase $db, string $contract, callable $commit,
		callable $guard, callable $progress ): array {
		if ( PHP_SAPI !== 'cli' || $db->trxLevel() ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			throw new LogicException( 'Expected a fresh private maintenance trial' );
		}
		$diagnostic = [
			'path' => 'ordinary-fallback', 'reason' => null, 'prepare_ms' => 0.0,
			'publish_ms' => 0.0, 'scoped_repair_ms' => 0.0, 'fallback_ms' => 0.0,
			'indexed_fallback_chunks' => 0, 'unindexed_fallback_chunks' => 0,
			'authoritative' => false,
		];
		$installed = true;
		foreach ( [ ArgumentGraphDependencyIndex::TABLE, ArgumentGraphDependencyIndex::GENERATION,
			ArgumentGraphDependencyIndex::BUILD, Publication::TABLE ] as $table ) {
			if ( !$db->tableExists( $table, __METHOD__ ) ) {
				$installed = false;
				break;
			}
		}
		$commit();
		$partial = [];
		if ( $installed ) {
			$started = hrtime( true );
			$prepared = ArgumentGraphScopedPublication::prepareFixture( $db, $contract, true );
			$commit();
			$diagnostic['prepare_ms'] = self::elapsed( $started );
			if ( $prepared['status'] === 'prepared' ) {
				$diagnostic['preverified_sources'] = $prepared['preverified_sources'];
				$diagnostic['preverified_inputs'] = $prepared['preverified_inputs'];
				$diagnostic['preverified_edges'] = $prepared['preverified_edges'];
				// Repeat the real runtime/installation guard after
				// preparation, before the optional publication.
				$guard();
				$commit();
				$started = hrtime( true );
				$publication = $prepared['publication']->publishFixture( $db );
				$commit();
				$diagnostic['publish_ms'] = self::elapsed( $started );
				if ( $publication['status'] === 'published' ) {
					$guard();
					$commit();
					$progress( 'maintenance-scope-published', [
						'impact_count' => $publication['impact_count'],
						'valid_until' => $publication['valid_until'], 'authoritative' => false,
					] );
					$started = hrtime( true );
					$partial = $prepared['publication']->runFixtureCampaign( $db, 10,
						static function ( array $report ) use ( $guard, $commit, $progress ): void {
							$guard( $report['acknowledged'] > 0 );
							$commit();
							$progress( 'maintenance-scope-chunk', $report );
						}, null, true );
					$diagnostic['scoped_repair_ms'] = self::elapsed( $started );
					if ( $partial['status'] === 'reconciled-candidates' ) {
						$diagnostic['path'] = 'scoped-verified';
						return $partial + [ 'scope_trial' => $diagnostic ];
					}
					$diagnostic['reason'] = $partial['reason'] ?? $partial['status'];
				} else {
					$diagnostic['reason'] = $publication['reason'] ?? $publication['status'];
				}
			} else {
				$diagnostic['reason'] = $prepared['reason'] ?? $prepared['status'];
			}
		} else {
			$diagnostic['reason'] = 'lab-schema-unavailable';
		}
		// A refused or superseded optional observation is NOT authority
		// to abandon durable work. Replan from the current journal using
		// the exact ordinary verified ten-source writer. If a partial
		// scoped round committed, the fresh plan may redo those sources.
		// Do not catch DB/verification/runtime exceptions and disguise
		// an invariant failure as an ordinary proof refusal.
		$guard();
		$commit();
		$maintain = $installed && !in_array( $diagnostic['reason'],
			[ 'index-unavailable', 'index-scope-mismatch' ], true );
		$synchronize = $maintain ? static function ( IDatabase $connection, int $before, int $after,
			array $sources ) use ( &$diagnostic ): void {
			$key = ArgumentGraphDependencyIndex::synchronizeIfCurrent( $connection, $before, $after, $sources ) ?
				'indexed_fallback_chunks' : 'unindexed_fallback_chunks';
			$diagnostic[$key]++;
		} : null;
		$started = hrtime( true );
		$ordinary = GraphRepairBatch::runCampaign( 100, 10, false, 4000, null, true, true, true, $synchronize );
		$diagnostic['fallback_ms'] = self::elapsed( $started );
		if ( !$maintain ) {
			$diagnostic['unindexed_fallback_chunks'] = $ordinary['committed_chunks'] ?? 0;
		}
		$diagnostic['scoped_committed_chunks'] = $partial['committed_chunks'] ?? 0;
		// Count actual committed work, not distinct sources. Partial
		// scoped work never acknowledged a token; the ordinary result
		// supplies the terminal status and exact acknowledgement count.
		foreach ( [ 'processed_sources', 'committed_chunks', 'verified', 'verified_exclusions',
			'deferred_terminal_occurrences' ] as $key ) {
			if ( isset( $partial[$key] ) ) {
				$ordinary[$key] = ( $ordinary[$key] ?? 0 ) + $partial[$key];
			}
		}
		return $ordinary + [ 'scope_trial' => $diagnostic ];
	}
}
