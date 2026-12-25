<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphScopedNavigationProof as Publication;
use Wikimedia\Rdbms\IDatabase;

/**
 * Disposable shadow of persistent per-subject navigation generations.
 * Not a reader, production installer, cache stamp or authorization.
 * Consume only the existing guarded, single-chunk reviewed repair; never
 * accept a caller's list of affected subjects. No graph rows are copied.
 */
final class ArgumentGraphNavigationGeneration {
	public const TABLE = 'wd_lab_graph_navigation_generation';

	private static function validId( int $id ): bool {
		return $id > 0 && $id <= 4294967295;
	}

	/**
	 * The directional proof is sufficient for incoming topology only.
	 * A rename can change displayed ancestor titles without changing typed
	 * edges: use the conservative impact in that case. No directional proof
	 * (including exclusions) also uses the conservative impact.
	 */
	public static function subjects( array $witness ): ?array {
		if ( Publication::payload( $witness ) === null || !isset( $witness['index_seal'] ) ||
			isset( $witness['continuation'] ) ) {
			return null;
		}
		return isset( $witness['directional'] ) && $witness['directional']['aliases'] === [] ?
			Publication::incomingImpact( $witness ) : $witness['impact'];
	}

	/**
	 * Invoked only inside the same verified writer transaction, after all
	 * source writes and exact token acknowledgements. A partial write or
	 * alternative repair path leaves the shadow stale (never restamp it).
	 * This fixture demonstrates update cost and continuity, not safe read
	 * admission: a production table would need its own ownership/physical
	 * mutation seal and semantic contract, plus pending-impact proof.
	 */
	public static function advance( IDatabase $db, int $before, int $after, array $witness ): bool {
		$ids = self::subjects( $witness );
		if ( PHP_SAPI !== 'cli' || getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !$db->trxLevel() || $ids === null ||
			$witness['epoch'] !== $before || $before < 1 || $after <= $before ||
			$witness['valid_until'] <= time() || $db->getType() !== 'mysql' ||
			Journal::lockCleanEpoch( $db, $after ) !== 'locked' ) {
			return false;
		}
		$control = $db->newSelectQueryBuilder()->select( '*' )->from( self::TABLE )
			->where( [ 'wng_subject' => 0 ] )->forUpdate()->caller( __METHOD__ )->fetchRow();
		if ( !$control || (int)$control->wng_epoch !== $before ||
			$control->wng_contract !== $witness['contract'] ||
			!preg_match( '/^[0-9a-f]{32}$/D', $control->wng_anchor ) ||
			(int)$control->wng_generation < 1 || (int)$control->wng_generation > $before ) {
			return false;
		}
		// Write only impacted subjects, not the entire graph, and never
		// invalidate unrelated generations merely because the epoch advanced.
		foreach ( array_chunk( $ids, 200 ) as $chunk ) {
			$db->delete( self::TABLE, [ 'wng_subject' => $chunk ], __METHOD__ );
			$db->insert( self::TABLE, array_map( static fn ( int $id ): array => [
				'wng_subject' => $id, 'wng_generation' => $after,
				'wng_epoch' => null, 'wng_contract' => null, 'wng_anchor' => null,
			], $chunk ), __METHOD__ );
		}
		$db->update( self::TABLE, [ 'wng_epoch' => $after ], [ 'wng_subject' => 0,
			'wng_epoch' => $before, 'wng_contract' => $witness['contract'],
			'wng_anchor' => $control->wng_anchor ], __METHOD__ );
		if ( $db->affectedRows() !== 1 ) {
			throw new RuntimeException( 'Shadow navigation generation update conflict' );
		}
		return true;
	}

	/** Read only a diagnostic generation, never a proof of current data/visibility. */
	public static function observe( IDatabase $db, string $contract, int $id ): ?array {
		if ( PHP_SAPI !== 'cli' || getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' || !self::validId( $id ) ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) || Journal::pending( $db, 1 ) ) {
			return null;
		}
		$epoch = Journal::epoch( $db );
		$control = $db->newSelectQueryBuilder()->select( '*' )->from( self::TABLE )
			->where( [ 'wng_subject' => 0 ] )->caller( __METHOD__ )->fetchRow();
		if ( !$control || (int)$control->wng_epoch !== $epoch || $control->wng_contract !== $contract ||
			!preg_match( '/^[0-9a-f]{32}$/D', $control->wng_anchor ) ) {
			return null;
		}
		$local = $db->newSelectQueryBuilder()->select( 'wng_generation' )->from( self::TABLE )
			->where( [ 'wng_subject' => $id ] )->caller( __METHOD__ )->fetchField();
		$baseline = (int)$control->wng_generation;
		$generation = $local === false ? $baseline : (int)$local;
		if ( $baseline < 1 || $generation < $baseline || $generation > $epoch ||
			Journal::epoch( $db ) !== $epoch || Journal::pending( $db, 1 ) ) {
			return null;
		}
		return [ 'anchor' => $control->wng_anchor, 'generation' => $generation, 'authoritative' => false ];
	}
}
