<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Title\Title;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Readiness observation for maintenance and disposable tests, not an
 * editorial response barrier. Only the reviewed runner can repair or publish.
 * Readiness is an observation, not a certificate that can be reused later.
 */
final class GraphMoveReadiness {
	private const BUDGET_MS = 3000;
	private const INTERVAL_MS = 125;

	/**
	 * Compatibility entry point for editorial callbacks. The committed SQL
	 * journal and worker hint are independent of the web response. Do not
	 * probe, poll or sleep here; an ordinary render validates its own read.
	 */
	public static function awaitAfterCommit( Title $title, int $id, int $revision ): bool {
		return false;
	}

	/** Independently verify the exact current reader on an autocommit primary. */
	public static function observeOnPrimary( DBConnRef $db, Title $title, int $id, int $revision,
		string $language, string $contract ): string {
		if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
			$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
			return 'unavailable';
		}
		if ( !GraphChangeJournal::matchesFence( $db, $contract, time() ) ) {
			$pending = GraphChangeJournal::pending( $db, 1 );
			return $pending && $pending[0]['namespace'] < 0 ? 'unavailable' : 'pending';
		}
		// A clean journal is not sufficient. Verify the canonical current
		// identity, revision and complete public path using the real reader.
		$result = GraphParentNavigation::observeCurrentOnPrimary(
			$db, $id, $title->getDBkey(), $revision, $language, $contract );
		if ( $result['status'] === 'candidate' ) {
			return 'ready';
		}
		return GraphChangeJournal::matchesFence( $db, $contract, time() ) ?
			'unavailable' : 'pending';
	}

	/**
	 * Internal scheduling primitive, with a controllable clock for tests.
	 * No sleeping without an active worker, no retry of a known failure.
	 * The ordinary reader still independently validates its next request.
	 */
	public static function waitUntilReady( callable $observe, callable $active,
		?callable $clock = null, ?callable $sleep = null, float $budgetMs = self::BUDGET_MS ): bool {
		$clock ??= static fn (): float => hrtime( true ) / 1e6;
		$sleep ??= static function ( float $milliseconds ): void {
			usleep( (int)ceil( $milliseconds * 1000 ) );
		};
		if ( !$active() ) {
			return false;
		}
		$deadline = $clock() + min( self::BUDGET_MS, max( 0, $budgetMs ) );
		while ( true ) {
			$status = $observe();
			if ( $status === 'ready' ) {
				return true;
			}
			$remaining = $deadline - $clock();
			if ( $status !== 'pending' || $remaining <= 0 || !$active() ) {
				return false;
			}
			$sleep( min( self::INTERVAL_MS, $remaining ) );
		}
	}
}
