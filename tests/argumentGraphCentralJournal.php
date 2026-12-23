<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use Wikimedia\Rdbms\IDatabase;

/**
 * Historical centralized journal, retained ONLY as a benchmark/test control.
 *
 * A checkpoint proves only that no RECORDED mutation intervened after a
 * caller's validation. It does NOT prove that the graph is complete or that
 * every mutation is recorded. No production hook or renderer calls this
 * class. Initial validation and mutation capture remain separate obligations.
 */
final class GraphCentralJournal {
	public const TABLE = 'wk_argument_graph_change';
	private const CONTROL = [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ];
	private const GLOBAL_CHANGE = [ 'namespace' => -2, 'title' => '', 'page' => 0 ];

	/** Explicit initialization of an empty experimental journal. Never resets a generation. */
	public static function initialize( IDatabase $db ): void {
		$db->insert( self::TABLE, self::CONTROL + [
			'wagc_generation' => 1,
			'wagc_checkpoint' => null,
			'wagc_valid_until' => 0,
			'wagc_contract' => null,
		], __METHOD__, [ 'IGNORE' ] );
	}

	private static function control( IDatabase $db, bool $lock = false ): ?object {
		$query = $db->newSelectQueryBuilder()
			->select( [ 'wagc_generation', 'wagc_checkpoint', 'wagc_valid_until', 'wagc_contract' ] )
			->from( self::TABLE )->where( self::CONTROL )->caller( __METHOD__ );
		if ( $lock ) {
			$query->forUpdate();
		}
		return $query->fetchRow() ?: null;
	}

	private static function requireTransaction( IDatabase $db ): void {
		if ( !$db->trxLevel() ) {
			throw new \LogicException( 'The journal must participate in the originating primary transaction' );
		}
	}

	/** Record both old and new names for a move. Keep old IDs even if a title is reused. */
	public static function record( IDatabase $db, array $changes ): int {
		if ( !$changes || count( $changes ) > 500 ) {
			throw new \InvalidArgumentException( 'Expected a bounded nonempty change list' );
		}
		foreach ( $changes as $change ) {
			if ( !is_int( $change['namespace'] ?? null ) || $change['namespace'] < 0 ||
				!is_string( $change['title'] ?? null ) || $change['title'] === '' ||
				strlen( $change['title'] ) > 255 || str_contains( $change['title'], "\0" ) ||
				!is_int( $change['page'] ?? null ) || $change['page'] < 1 ) {
				throw new \InvalidArgumentException( 'Invalid changed page identity' );
			}
		}
		return self::recordRows( $db, $changes );
	}

	/** A change without a trustworthy local scope requires a complete revalidation. */
	public static function invalidateAll( IDatabase $db ): int {
		return self::recordRows( $db, [ self::GLOBAL_CHANGE ] );
	}

	private static function recordRows( IDatabase $db, array $changes ): int {
		self::requireTransaction( $db );
		$control = self::control( $db, true );
		if ( !$control ) {
			throw new \RuntimeException( 'Missing graph journal control row' );
		}
		$previous = (int)$control->wagc_generation;
		if ( $previous < 1 || $previous === PHP_INT_MAX ) {
			throw new \RuntimeException( 'Invalid graph journal generation' );
		}
		$generation = $previous + 1;
		$db->update( self::TABLE, [
			'wagc_generation' => $generation,
			'wagc_checkpoint' => null,
			'wagc_valid_until' => 0,
			'wagc_contract' => null,
		], self::CONTROL, __METHOD__ );
		$keys = [];
		foreach ( $changes as $change ) {
			$key = [
				'wagc_namespace' => $change['namespace'],
				'wagc_title' => $change['title'],
				'wagc_page' => $change['page'],
			];
			$keys[serialize( $key )] = $key;
		}
		foreach ( $keys as $key ) {
			$db->upsert( self::TABLE, $key + [
				'wagc_generation' => $generation,
				'wagc_checkpoint' => null,
				'wagc_valid_until' => 0,
				'wagc_contract' => null,
			], [ array_keys( $key ) ], [ 'wagc_generation' => $generation ], __METHOD__ );
		}
		return $generation;
	}

	/**
	 * A nonlocking observation; callers must supply a consistent primary read
	 * boundary if they subsequently read graph rows. This method alone is NOT
	 * a read authorization or proof of coverage.
	 */
	public static function observe( IDatabase $db ): ?array {
		$row = self::control( $db );
		return $row ? [
			'generation' => (int)$row->wagc_generation,
			'checkpoint' => $row->wagc_checkpoint === null ? null : (int)$row->wagc_checkpoint,
			'valid_until' => (int)$row->wagc_valid_until,
			'contract' => $row->wagc_contract,
		] : null;
	}

	/** Bounded queue, ordered by identity; global changes sort first. */
	public static function pending( IDatabase $db, int $limit = 100 ): array {
		if ( $limit < 1 || $limit > 500 ) {
			throw new \InvalidArgumentException( 'Invalid journal batch size' );
		}
		$rows = $db->newSelectQueryBuilder()
			->select( [ 'wagc_namespace', 'wagc_title', 'wagc_page', 'wagc_generation' ] )
			->from( self::TABLE )->where( 'wagc_namespace <> -1' )
			->orderBy( [ 'wagc_namespace', 'wagc_title', 'wagc_page' ] )
			->limit( $limit )->caller( __METHOD__ )->fetchResultSet();
		$result = [];
		foreach ( $rows as $row ) {
			$result[] = [
				'namespace' => (int)$row->wagc_namespace, 'title' => $row->wagc_title,
				'page' => (int)$row->wagc_page, 'generation' => (int)$row->wagc_generation,
			];
		}
		return $result;
	}

	/**
	 * The future worker must call this in the SAME transaction as successful
	 * graph reconciliation. A delayed worker cannot delete a newer entry.
	 * For a global change, reconciliation means a complete revalidation.
	 */
	public static function acknowledge( IDatabase $db, array $entry ): bool {
		self::requireTransaction( $db );
		if ( $entry['namespace'] === -1 || $entry['generation'] < 1 ) {
			throw new \InvalidArgumentException( 'Invalid acknowledgement' );
		}
		$db->delete( self::TABLE, [
			'wagc_namespace' => $entry['namespace'],
			'wagc_title' => $entry['title'],
			'wagc_page' => $entry['page'],
			'wagc_generation' => $entry['generation'],
		], __METHOD__ );
		return $db->affectedRows() === 1;
	}

	/**
	 * Experimental CAS for a completed validation, not a validation itself.
	 * No production caller is allowed until every source/dependency/target
	 * and mutation path is covered. Lock only for the short publication step,
	 * never across the full scan. Use a fresh primary transaction.
	 */
	public static function checkpoint( IDatabase $db, int $generation, string $contract,
		int $validUntil, int $now ): bool {
		if ( $generation < 1 || !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ||
			$now < 1 || $validUntil <= $now ) {
			throw new \InvalidArgumentException( 'Invalid experimental checkpoint' );
		}
		return $db->doAtomicSection( __METHOD__, static function () use ( $db, $generation, $contract, $validUntil ): bool {
			$control = self::control( $db, true );
			if ( !$control || (int)$control->wagc_generation !== $generation ) {
				return false;
			}
			// A locking/current read is required here: a prior consistent
			// snapshot could miss journal entries from a newer transaction.
			$pending = $db->newSelectQueryBuilder()->select( 'wagc_generation' )
				->from( self::TABLE )->where( 'wagc_namespace <> -1' )
				->limit( 1 )->forUpdate()->caller( __METHOD__ )->fetchField();
			if ( $pending !== false ) {
				return false;
			}
			$db->update( self::TABLE, [
				'wagc_checkpoint' => $generation, 'wagc_valid_until' => $validUntil,
				'wagc_contract' => $contract,
			], self::CONTROL, __METHOD__ );
			return true;
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/** Deliberately named as a fence test, not graph readiness. */
	public static function matchesCheckpoint( ?array $state, string $contract, int $now ): bool {
		return $state !== null && $state['generation'] > 0 &&
			$state['checkpoint'] === $state['generation'] &&
			$state['valid_until'] > $now && $state['contract'] === $contract;
	}
}
