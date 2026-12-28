<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use Wikimedia\Rdbms\IDatabase;

/**
 * Staging-only decentralized journal. Dirty source identities carry unique
 * tokens; graph writes and acknowledgements advance the repair epoch except
 * for a complete locked observation-only rebind of unchanged relations.
 * The checkpoint primitives do not establish coverage or authorize rendering.
 */
final class GraphChangeJournal {
	public const TABLE = 'wk_argument_graph_change';
	public const MAX_QUARANTINE_ENTRIES = 100;
	private const CONTROL = [ 'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0 ];

	public static function initialize( IDatabase $db ): void {
		$db->insert( self::TABLE, self::CONTROL + [
			'wagc_generation' => 1,
			'wagc_checkpoint' => null,
			'wagc_valid_until' => 0,
			'wagc_contract' => null,
			'wagc_token' => null,
		], __METHOD__, [ 'IGNORE' ] );
	}

	private static function requireTransaction( IDatabase $db ): void {
		if ( !$db->trxLevel() ) {
			throw new \LogicException( 'Expected originating primary transaction' );
		}
	}

	private static function identity( array $entry ): array {
		$namespace = $entry['namespace'] ?? null;
		$title = $entry['title'] ?? null;
		$page = $entry['page'] ?? null;
		if ( !( $namespace === -2 && $title === '' && $page === 0 ) &&
			( !is_int( $namespace ) || $namespace < 0 ||
				!is_string( $title ) || $title === '' || strlen( $title ) > 255 ||
				str_contains( $title, "\0" ) || preg_match( '//u', $title ) !== 1 ||
				!is_int( $page ) || $page < 1 ) ) {
			throw new \InvalidArgumentException( 'Invalid dirty identity' );
		}
		return [ 'wagc_namespace' => $namespace, 'wagc_title' => $title, 'wagc_page' => $page ];
	}

	/** Same transaction as the source mutation. No common control-row lock. */
	public static function record( IDatabase $db, array $changes ): void {
		self::requireTransaction( $db );
		if ( !$changes || count( $changes ) > 500 ) {
			throw new \InvalidArgumentException( 'Expected bounded nonempty changes' );
		}
		$keys = [];
		foreach ( $changes as $entry ) {
			$key = self::identity( $entry );
			$keys[serialize( $key )] = $key;
		}
		ksort( $keys, SORT_STRING );
		foreach ( $keys as $key ) {
			$token = $db->encodeBlob( random_bytes( 16 ) );
			$db->upsert( self::TABLE, $key + [
				'wagc_generation' => 0,
				'wagc_checkpoint' => null,
				'wagc_valid_until' => 0,
				'wagc_contract' => null,
				'wagc_token' => $token,
			], [ array_keys( $key ) ], [
				'wagc_generation' => 0,
				'wagc_token' => $token,
			], __METHOD__ );
		}
	}

	public static function invalidateAll( IDatabase $db ): void {
		self::record( $db, [ [ 'namespace' => -2, 'title' => '', 'page' => 0 ] ] );
	}

	/** Epoch of graph repairs, not of source edits. Missing control fails closed. */
	public static function epoch( IDatabase $db, bool $lock = false ): int {
		$query = $db->newSelectQueryBuilder()->select( 'wagc_generation' )->from( self::TABLE )
			->where( self::CONTROL )->caller( __METHOD__ );
		if ( $lock ) {
			self::requireTransaction( $db );
			$query->forUpdate();
		}
		$epoch = (int)$query->fetchField();
		if ( $epoch < 1 || $epoch === PHP_INT_MAX ) {
			throw new \RuntimeException( 'Missing or invalid graph repair epoch' );
		}
		return $epoch;
	}

	/** Call under the control lock, in the same transaction as the graph write. */
	public static function advance( IDatabase $db, int $epoch ): void {
		self::requireTransaction( $db );
		if ( $epoch < 1 || $epoch === PHP_INT_MAX ) {
			throw new \InvalidArgumentException( 'Invalid repair epoch' );
		}
		$db->update( self::TABLE, [
			'wagc_generation' => $epoch + 1,
			'wagc_checkpoint' => null,
			'wagc_valid_until' => 0,
			'wagc_contract' => null,
		], self::CONTROL + [ 'wagc_generation' => $epoch ], __METHOD__ );
		if ( $db->affectedRows() !== 1 ) {
			throw new \RuntimeException( 'Concurrent or invalid graph repair epoch' );
		}
	}

	public static function pending( IDatabase $db, int $limit = 100 ): array {
		if ( $limit < 1 || $limit > 500 ) {
			throw new \InvalidArgumentException( 'Invalid journal batch size' );
		}
		return self::readPendingRange( $db, 'wagc_namespace <> -1', $limit );
	}

	/** Internal fixed predicates only; a locking read must use the current transaction. */
	private static function readPendingRange( IDatabase $db, string $range, int $limit, bool $lock = false ): array {
		$query = $db->newSelectQueryBuilder()
			->select( [ 'wagc_namespace', 'wagc_title', 'wagc_page', 'wagc_generation', 'wagc_token' ] )
			->from( self::TABLE )->where( $range )
			->orderBy( [ 'wagc_namespace', 'wagc_title', 'wagc_page' ] )
			->limit( $limit )->caller( __METHOD__ );
		if ( $lock ) {
			self::requireTransaction( $db );
			$query->forUpdate();
		}
		$rows = $query->fetchResultSet();
		$result = [];
		foreach ( $rows as $row ) {
			$token = $row->wagc_token === null ? '' : $db->decodeBlob( $row->wagc_token );
			if ( (int)$row->wagc_generation !== 0 || !is_string( $token ) || strlen( $token ) !== 16 ) {
				throw new \RuntimeException( 'Legacy or invalid dirty journal entry; full audit required' );
			}
			$entry = [
				'namespace' => (int)$row->wagc_namespace, 'title' => $row->wagc_title,
				'page' => (int)$row->wagc_page, 'token' => bin2hex( $token ),
			];
			self::identity( $entry );
			$result[] = $entry;
		}
		return $result;
	}

	/**
	 * Cheap nonlocking early-abort check for an observed batch. A newly
	 * inserted unrelated identity does not invalidate this exact subset.
	 * Final acknowledgement still MUST compare tokens in the write transaction.
	 */
	public static function matchesEntries( IDatabase $db, array $entries ): bool {
		if ( !$entries || count( $entries ) > 100 ) {
			throw new \InvalidArgumentException( 'Expected bounded nonempty dirty batch' );
		}
		$conditions = [];
		foreach ( $entries as $entry ) {
			$token = $entry['token'] ?? null;
			if ( !is_string( $token ) || !preg_match( '/^[0-9a-f]{32}$/D', $token ) ) {
				throw new \InvalidArgumentException( 'Invalid dirty token' );
			}
			$conditions[] = $db->makeList( self::identity( $entry ) + [
				'wagc_generation' => 0, 'wagc_token' => $db->encodeBlob( hex2bin( $token ) ),
			], IDatabase::LIST_AND );
		}
		$count = $db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( self::TABLE )
			->where( $db->makeList( $conditions, IDatabase::LIST_OR ) )
			->caller( __METHOD__ )->fetchField();
		return (int)$count === count( $entries );
	}

	/** Conditional acknowledgement; a false return must abort the whole repair. */
	public static function acknowledge( IDatabase $db, array $entry, bool $observationOnly = false ): bool {
		$key = self::identity( $entry );
		$token = $entry['token'] ?? null;
		if ( !is_string( $token ) || !preg_match( '/^[0-9a-f]{32}$/D', $token ) ) {
			throw new \InvalidArgumentException( 'Invalid dirty token' );
		}
		$epoch = self::epoch( $db, true );
		$db->delete( self::TABLE, $key + [
			'wagc_generation' => 0, 'wagc_token' => $db->encodeBlob( hex2bin( $token ) ),
		], __METHOD__ );
		if ( $db->affectedRows() !== 1 ) {
			return false;
		}
		if ( !$observationOnly ) {
			self::advance( $db, $epoch );
		}
		return true;
	}

	/**
	 * Existing experimental baseline, even while dirty entries veto reads.
	 * Must be observed under the repair lock before any staged write
	 * destroys it. Never return an expired or different-contract baseline.
	 */
	public static function lockedBaseline( IDatabase $db, int $epoch, string $contract, int $now ): ?int {
		self::requireTransaction( $db );
		if ( $epoch < 1 || $now < 1 || !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			throw new \InvalidArgumentException( 'Invalid experimental baseline' );
		}
		$row = $db->newSelectQueryBuilder()->select( [
			'wagc_generation', 'wagc_checkpoint', 'wagc_contract', 'wagc_valid_until',
		] )->from( self::TABLE )->where( self::CONTROL )->forUpdate()->caller( __METHOD__ )->fetchRow();
		if ( !$row || (int)$row->wagc_generation !== $epoch || (int)$row->wagc_checkpoint !== $epoch ||
			$row->wagc_contract !== $contract || (int)$row->wagc_valid_until <= $now ) {
			return null;
		}
		return (int)$row->wagc_valid_until;
	}

	/** Experimental checkpoint CAS; no production validation or publication caller. */
	public static function checkpoint( IDatabase $db, int $epoch, string $contract,
		int $validUntil, int $now ): bool {
		return self::storeCheckpoint( $db, $epoch, $contract, $validUntil, $now, false ) === 'carried-forward';
	}

	/**
	 * Test-only continuation of an already observed baseline after a
	 * completely audited local repair and exact acknowledgements. Unlike
	 * initial publication, remaining ordinary tokens do not destroy the
	 * baseline. They still veto EVERY fenced read. Global quarantine
	 * cannot carry forward. The caller must bound the deadline by the
	 * original baseline and all newly verified observations.
	 */
	public static function carryForward( IDatabase $db, int $epoch, string $contract,
		int $validUntil, int $now ): string {
		self::requireTransaction( $db );
		return self::storeCheckpoint( $db, $epoch, $contract, $validUntil, $now, true );
	}

	/**
	 * Shared current locking observation of the two dirty-key ranges.
	 * Under InnoDB repeatable read, an empty range must also exclude
	 * a concurrent insertion, not just lock existing dirty rows.
	 * The global range is always considered first. Caller holds the
	 * control row. This is not a proof of complete mutation capture.
	 */
	private static function firstPendingLocked( IDatabase $db ): ?int {
		self::requireTransaction( $db );
		foreach ( [ 'wagc_namespace < -1', 'wagc_namespace >= 0' ] as $range ) {
			$pending = $db->newSelectQueryBuilder()->select( 'wagc_namespace' )->from( self::TABLE )
				->where( $range )->orderBy( [ 'wagc_namespace', 'wagc_title', 'wagc_page' ] )->limit( 1 )
				->forUpdate()->caller( __METHOD__ )->fetchField();
			if ( $pending !== false ) {
				return (int)$pending;
			}
		}
		return null;
	}

	/**
	 * Experimental final audit boundary. A clean result holds the
	 * control row and both empty dirty-key ranges until the originating
	 * transaction ends. Never catch a DB snapshot/lock conflict here:
	 * the caller must abort its transaction. No checkpoint is written.
	 * Only the reviewed MariaDB RR/InnoDB contract is being tested;
	 * metadata and source/runtime completeness remain separate checks.
	 */
	public static function lockCleanEpoch( IDatabase $db, int $epoch ): string {
		$boundary = self::lockReviewedEpoch( $db, $epoch );
		if ( $boundary !== 'locked' ) {
			return $boundary;
		}
		$pending = self::firstPendingLocked( $db );
		return $pending === null ? 'locked' : ( $pending < 0 ? 'global-pending' : 'pending' );
	}

	/** Shared current control-row observation, with the original isolation requirements. */
	private static function lockReviewedEpoch( IDatabase $db, int $epoch ): string {
		self::requireTransaction( $db );
		if ( $epoch < 1 ) {
			throw new \InvalidArgumentException( 'Invalid expected repair epoch' );
		}
		if ( $db->getType() !== 'mysql' ) {
			return 'unsupported-database';
		}
		$server = (array)$db->query( 'SELECT VERSION() AS version, @@transaction_isolation AS isolation_mode',
			__METHOD__ )->fetchRow();
		if ( !str_contains( strtolower( $server['version'] ?? '' ), 'mariadb' ) ||
			( $server['isolation_mode'] ?? null ) !== 'REPEATABLE-READ' ) {
			return 'unsupported-isolation';
		}
		return self::epoch( $db, true ) === $epoch ? 'locked' : 'superseded-epoch';
	}

	/**
	 * Read-only quarantine audit boundary. Compare the exact observed
	 * tokens, not merely the number of entries or the repair epoch.
	 * On success the control row and BOTH complete dirty ranges are
	 * locked until the transaction ends. The limit is deliberately one
	 * larger than the maximum accepted set so an accepted range is never
	 * truncated. The global range is acquired first, as in clean audits.
	 * This does not acknowledge, certify, or grant any reader authority.
	 */
	public static function lockQuarantineEpoch( IDatabase $db, int $epoch, array $expected ): string {
		if ( !array_is_list( $expected ) || !$expected ||
			count( $expected ) > self::MAX_QUARANTINE_ENTRIES ||
			( $expected[0]['namespace'] ?? null ) !== -2 ) {
			throw new \InvalidArgumentException( 'Expected bounded exact quarantined journal' );
		}
		foreach ( $expected as $position => $entry ) {
			self::identity( $entry );
			if ( ( $position > 0 && $entry['namespace'] < 0 ) ||
				!is_string( $entry['token'] ?? null ) || !preg_match( '/^[0-9a-f]{32}$/D', $entry['token'] ) ) {
				throw new \InvalidArgumentException( 'Invalid quarantine observation' );
			}
		}
		$boundary = self::lockReviewedEpoch( $db, $epoch );
		if ( $boundary !== 'locked' ) {
			return $boundary;
		}
		$limit = self::MAX_QUARANTINE_ENTRIES + 1;
		$global = self::readPendingRange( $db, 'wagc_namespace < -1', $limit, true );
		if ( $global !== [ $expected[0] ] ) {
			return 'superseded-quarantine';
		}
		$local = self::readPendingRange( $db, 'wagc_namespace >= 0', $limit, true );
		return $local === array_slice( $expected, 1 ) ? 'quarantine-locked' : 'superseded-quarantine';
	}

	private static function storeCheckpoint( IDatabase $db, int $epoch, string $contract,
		int $validUntil, int $now, bool $allowPending ): string {
		if ( $epoch < 1 || !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ||
			$now < 1 || $validUntil <= $now ) {
			throw new \InvalidArgumentException( 'Invalid experimental checkpoint' );
		}
		return $db->doAtomicSection( __METHOD__, static function () use (
			$db, $epoch, $contract, $validUntil, $allowPending
		): string {
			if ( self::epoch( $db, true ) !== $epoch ) {
				return 'superseded-epoch';
			}
			$pending = self::firstPendingLocked( $db );
			if ( $pending !== null && $pending < 0 ) {
				return 'global-pending';
			}
			if ( $pending !== null && !$allowPending ) {
				return 'pending';
			}
			$db->update( self::TABLE, [
				'wagc_checkpoint' => $epoch, 'wagc_valid_until' => $validUntil, 'wagc_contract' => $contract,
			], self::CONTROL, __METHOD__ );
			return $pending === null ? 'carried-forward' : 'retained-pending';
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * The ordinary capture token is still needed for observation-metadata
	 * maintenance. A neutral source revision does not dirty the relation
	 * graph. On a non-control journal row the two otherwise unused
	 * checkpoint fields bind that exact token, actual revision, reviewed
	 * graph row and contract. The next capture replaces the token and
	 * automatically cancels this proof, without changing SQL triggers.
	 * No control-row lock or graph write in the editor's transaction.
	 */
	public static function markNeutralRevision( IDatabase $db, int $page, string $title,
		int $revision, int $graphRevision, string $edgeHash, string $contract ): bool {
		self::requireTransaction( $db );
		if ( $revision < 1 || $graphRevision < 1 || !preg_match( '/^[0-9a-f]{64}$/D', $edgeHash ) ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			return false;
		}
		$key = self::identity( [ 'namespace' => NS_MAIN, 'title' => $title, 'page' => $page ] ) +
			[ 'wagc_generation' => 0 ];
		// The capture row is already owned by the originating transaction.
		// Produce and consume the digest with exactly the same SQL function;
		// no separate token decoding, character-case conversion or read.
		$digest = self::neutralDigest( $db, $contract, 'wagc_token',
			(string)$graphRevision, $db->addQuotes( $edgeHash ) );
		$table = $db->tableName( self::TABLE );
		$where = $db->makeList( $key, IDatabase::LIST_AND );
		$db->query( "UPDATE $table SET wagc_checkpoint=$revision, wagc_contract=$digest
			WHERE $where AND wagc_token IS NOT NULL", __METHOD__ );
		return $db->affectedRows() === 1;
	}

	/** A reviewed index proved this model edit cannot alter any relations. Bind
	 * that observation to the current relationship generation and exact token;
	 * a later relation change or new template revision cancels the proof.
	 */
	public static function markNeutralTemplate( IDatabase $db, int $page, string $title,
		int $revision, int $epoch, string $contract ): bool {
		self::requireTransaction( $db );
		if ( $revision < 1 || $epoch < 1 || !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			return false;
		}
		$key = self::identity( [ 'namespace' => NS_TEMPLATE, 'title' => $title, 'page' => $page ] ) +
			[ 'wagc_generation' => 0 ];
		$table = $db->tableName( self::TABLE );
		$where = $db->makeList( $key, IDatabase::LIST_AND );
		$digest = self::neutralTemplateDigest( $db, $contract, 'wagc_token', (string)$revision, (string)$epoch );
		$db->query( "UPDATE $table SET wagc_checkpoint=$revision, wagc_contract=$digest
			WHERE $where AND wagc_token IS NOT NULL", __METHOD__ );
		return $db->affectedRows() === 1;
	}

	private static function neutralTemplateDigest( IDatabase $db, string $contract, string $token,
		string $revision, string $epoch ): string {
		$quoted = $db->addQuotes( $contract );
		return "SHA2(CONCAT('neutral-template:', $quoted,':',HEX($token),':',$revision,':',$epoch),256)";
	}

	private static function neutralTemplateCondition( IDatabase $db, string $contract,
		string $journal, string $epoch ): string {
		$pages = $db->tableName( 'page' );
		$digest = self::neutralTemplateDigest( $db, $contract, "$journal.wagc_token",
			"$journal.wagc_checkpoint", $epoch );
		$namespace = NS_TEMPLATE;
		return "$journal.wagc_namespace=$namespace AND $journal.wagc_generation=0
			AND $journal.wagc_contract=$digest AND EXISTS (SELECT 1 FROM $pages AS p_unused
				WHERE p_unused.page_id=$journal.wagc_page AND p_unused.page_namespace=$namespace
				AND p_unused.page_title=$journal.wagc_title AND p_unused.page_latest=$journal.wagc_checkpoint)";
	}

	/** Consume only exact neutral-template observations, not graph repairs. */
	public static function acknowledgeNeutralTemplates( IDatabase $db, string $contract ): int {
		self::requireTransaction( $db );
		if ( !GraphRenderCache::semanticEnabled() || $db->getType() !== 'mysql' ) {
			return 0;
		}
		$epoch = self::epoch( $db );
		$condition = self::neutralTemplateCondition( $db, $contract, $db->tableName( self::TABLE ), (string)$epoch );
		$entries = self::readPendingRange( $db, $condition, 100 );
		if ( !$entries || self::epoch( $db, true ) !== $epoch ) {
			return 0;
		}
		$count = 0;
		foreach ( $entries as $entry ) {
			if ( self::acknowledge( $db, $entry, true ) ) {
				$count++;
			}
		}
		return $count;
	}

	private static function neutralDigest( IDatabase $db, string $contract, string $token,
		string $revision, string $edges ): string {
		$quoted = $db->addQuotes( $contract );
		return "SHA2(CONCAT($quoted,':',HEX($token),':',$revision,':',$edges),256)";
	}

	/** Fixed aliases from the two SQL consumers below, never caller input. */
	private static function neutralCondition( IDatabase $db, string $contract, string $j, string $p, string $g ): string {
		$digest = self::neutralDigest( $db, $contract, "$j.wagc_token", "$g.wagp_revision", "$g.wagp_edges_hash" );
		// The exact capture distinguishes a mere cache timestamp from a
		// changed revision. Only a current literal graph row can use this.
		$touchDigest = "SHA2(CONCAT('wd-touch-v1:',HEX($j.wagc_token),':',$p.page_latest),256)";
		$literal = GraphCandidate::LITERAL_VALID_UNTIL;
		return "$j.wagc_namespace=0 AND $j.wagc_generation=0 AND $j.wagc_page=$p.page_id
			AND $j.wagc_title=$p.page_title AND $p.page_namespace=0 AND $p.page_is_redirect=0
			AND $p.page_content_model='wikitext' AND $j.wagc_checkpoint=$p.page_latest
			AND $g.wagp_page=$p.page_id AND $g.wagp_title=$p.page_title AND $g.wagp_status='candidate'
			AND ($j.wagc_contract=$digest OR ($g.wagp_valid_until=$literal
				AND $g.wagp_revision=$p.page_latest AND $j.wagc_contract=$touchDigest))";
	}

	/** Current semantic identity (fixed aliases p=page and g=graph state).
	 * The article body still requires MediaWiki's exact current revision.
	 */
	public static function sourceIdentityPredicate( IDatabase $db, string $contract, bool $semantic ): string {
		$exact = 'p.page_latest=g.wagp_revision AND p.page_title=g.wagp_title AND p.page_touched=g.wagp_touched';
		if ( !$semantic || $db->getType() !== 'mysql' ) {
			return "($exact)";
		}
		$table = $db->tableName( self::TABLE );
		$neutral = self::neutralCondition( $db, $contract, 'j_neutral', 'p', 'g' );
		return "($exact OR EXISTS (SELECT 1 FROM $table AS j_neutral WHERE $neutral))";
	}

	/**
	 * SQL predicate for an experimental read fence. Both the gate and the
	 * graph rows must be observed by the same nonlocking SELECT statement.
	 * The only interpolated values are the validated clock/contract and
	 * the MW-quoted table name. The predicate does not prove that the
	 * checkpoint was issued by a complete validator.
	 */
	public static function fencePredicate( IDatabase $db, string $contract, int $now, ?int $epoch = null ): string {
		if ( $now < 1 || ( $epoch !== null && $epoch < 1 ) || !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			throw new \InvalidArgumentException( 'Invalid fence observation' );
		}
		$table = $db->tableName( self::TABLE );
		$quoted = $db->addQuotes( $contract );
		$expectedEpoch = $epoch === null ? '' : " AND graph_control.wagc_generation=$epoch";
		$dirty = 'graph_pending.wagc_namespace<>-1';
		if ( $db->getType() === 'mysql' && GraphRenderCache::semanticEnabled() ) {
			$pages = $db->tableName( 'page' );
			$graph = $db->tableName( GraphStore::PAGES );
			$neutral = self::neutralCondition( $db, $contract, 'graph_pending', 'p_neutral', 'g_neutral' );
			$dirty .= " AND NOT EXISTS (SELECT 1 FROM $pages AS p_neutral
				JOIN $graph AS g_neutral ON g_neutral.wagp_page=p_neutral.page_id WHERE $neutral)";
			$unused = self::neutralTemplateCondition( $db, $contract, 'graph_pending', 'graph_control.wagc_generation' );
			$dirty .= " AND NOT COALESCE(($unused),0)";
		}
		return "EXISTS (SELECT 1 FROM $table AS graph_control
			WHERE graph_control.wagc_namespace=-1 AND graph_control.wagc_title=''
				AND graph_control.wagc_page=0 AND graph_control.wagc_generation>0
				AND graph_control.wagc_checkpoint=graph_control.wagc_generation
				AND graph_control.wagc_contract=$quoted AND graph_control.wagc_valid_until>$now$expectedEpoch
				AND NOT EXISTS (SELECT 1 FROM $table AS graph_pending WHERE $dirty))";
	}

	/** Standalone diagnostic only. Do not preflight a later graph read with this method. */
	public static function matchesFence( IDatabase $db, string $contract, int $now ): bool {
		$predicate = self::fencePredicate( $db, $contract, $now );
		$row = (array)$db->query( "SELECT CASE WHEN $predicate THEN 1 ELSE 0 END AS matched", __METHOD__ )->fetchRow();
		return (int)( $row['matched'] ?? 0 ) === 1;
	}
}
