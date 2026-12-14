<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Bounded post-commit readiness barrier for the response to a real rename
 * (or its explicit parent-title rewrite), never for an ordinary page read.
 * Only the private reviewed maintenance runner can repair or publish.
 * Readiness is an observation, not a certificate that can be reused later.
 */
final class GraphMoveReadiness {
	private const BUDGET_MS = 3000;
	private const INTERVAL_MS = 125;
	private static ?float $requestDeadline = null;

	/**
	 * A fresh read-only probe; no transaction round from the caller is
	 * committed, rolled back or shared with maintenance.
	 */
	public static function awaitAfterCommit( Title $title, int $id, int $revision ): bool {
		// CLI imports, jobs and tests must never wait for a web response.
		if ( PHP_SAPI === 'cli' || $title->getNamespace() !== NS_MAIN ||
			$title->isExternal() || $id < 1 || $revision < 1 || !GraphReadReview::enabled() ) {
			return false;
		}
		try {
			$services = MediaWikiServices::getInstance();
			$language = $services->getContentLanguage()->getCode();
			$contract = GraphReadReview::configuredContract( $language );
			$directory = $services->getMainConfig()->get( 'WikidebatesCachePreparationDirectory' );
			if ( $contract === null || !is_string( $directory ) || $directory === '' ) {
				return false;
			}
			$queue = new CachePreparationQueue( $directory, WikiMap::getCurrentWikiId() );
			$active = static fn (): bool => $queue->graphWakeupObserverActive();
			if ( !$active() ) {
				return false;
			}
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
			if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
				return false;
			}
			$ready = static fn (): string => self::observeOnPrimary(
				$db, $title, $id, $revision, $language, $contract );
			// One total budget even when a move also moves subpages or
			// several deferred refreshes are queued in the same response.
			$clock = static fn (): float => hrtime( true ) / 1e6;
			self::$requestDeadline ??= $clock() + self::BUDGET_MS;
			$started = $clock();
			wfDebugLog( 'WikidebatesGraphMove', 'Move readiness wait started' );
			$available = self::waitUntilReady( $ready, $active, $clock, null,
				max( 0, self::$requestDeadline - $clock() ) );
			wfDebugLog( 'WikidebatesGraphMove', 'Move readiness ' . ( $available ? 'ready' : 'deferred' ) .
				' after ' . round( $clock() - $started, 1 ) . ' ms' );
			return $available;
		} catch ( \Throwable $error ) {
			// A successful editorial move must not be reported as failed
			// because optional readiness acceleration is unavailable.
			return false;
		}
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
