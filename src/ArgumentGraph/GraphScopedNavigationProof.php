<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\IDatabase;

/**
 * Short-lived private transport for independently prepared navigation.
 * HTTP consumes a separately reviewed sealed publication or the same
 * bounded sealed evidence prepared in the current request. The older unsealed format remains a private CLI fixture.
 * Loading is not authority: every consuming statement binds the exact
 * bytes, nonce, deadline, complete dirty set, baseline and generation.
 */
final class GraphScopedNavigationProof {
	public const TABLE = 'wd_lab_graph_scope_publication';
	public const CONFIG = 'WikidebatesNativeGraphScopedReadContract';
	public const MAX_AGE = 30;
	private const MAX_BYTES = 262144;
	private const MAX_TOKENS = 100;
	private const MAX_IMPACT = 10000;
	private static ?array $requestScope = null;

	/**
	 * Reuse the same sealed, bounded planner before the worker publishes.
	 * This never creates a durable publication or grants a write authority.
	 * Only these exact request-local bytes may omit a publication binding.
	 */
	public static function prepareRequestScope( DBConnRef $db, string $contract ): ?array {
		self::$requestScope = null;
		if ( !self::enabledForContract( $contract ) ) {
			return null;
		}
		require_once dirname( __DIR__, 2 ) . '/maintenance/ArgumentGraphNavigationImpact.php';
		try {
			$scope = \ArgumentGraphNavigationImpact::prepareEditorialRead( $db, $contract );
		} catch ( \RuntimeException | \Wikimedia\Rdbms\DBError $error ) {
			return null;
		}
		if ( $scope !== null && isset( $scope['index_seal'], $scope['directional']['local'] ) &&
			!isset( $scope['publication'] ) && !isset( $scope['continuation'] ) && self::payload( $scope ) !== null ) {
			self::$requestScope = $scope;
		}
		return self::$requestScope;
	}

	public static function isRequestScope( array $scope ): bool {
		return self::$requestScope !== null && $scope === self::$requestScope;
	}

	/** Separate opt-in tied to the exact independently reviewed reader. */
	public static function enabledForContract( string $contract ): bool {
		$services = MediaWikiServices::getInstance();
		return $services->getMainConfig()->get( self::CONFIG ) === $contract &&
			GraphReadReview::configuredContract( $services->getContentLanguage()->getCode() ) === $contract;
	}

	private static function validId( mixed $id ): bool {
		return is_int( $id ) && $id > 0 && $id <= 4294967295;
	}

	/** Canonical bounded private payload; no publication identity inside it. */
	public static function payload( array $witness ): ?string {
		unset( $witness['publication'] );
		$keys = [ 'epoch', 'contract', 'baseline_until', 'valid_until', 'entries', 'impact' ];
		if ( array_key_exists( 'index_seal', $witness ) ) {
			$keys[] = 'index_seal';
			if ( !self::validIndexSeal( $witness['index_seal'] ) ) {
				return null;
			}
		}
		if ( array_key_exists( 'directional', $witness ) ) {
			$keys[] = 'directional';
			if ( !isset( $witness['index_seal'] ) || isset( $witness['continuation'] ) ) {
				return null;
			}
		}
		$continued = array_key_exists( 'continuation', $witness );
		if ( $continued ) {
			$keys[] = 'continuation';
		}
		if ( array_keys( $witness ) !== $keys ||
			!is_int( $witness['epoch'] ) || $witness['epoch'] < 1 ||
			!is_string( $witness['contract'] ) || !preg_match( '/^[0-9a-f]{64}$/D', $witness['contract'] ) ||
			!is_int( $witness['baseline_until'] ) || !is_int( $witness['valid_until'] ) ||
			$witness['valid_until'] < 1 || $witness['valid_until'] > $witness['baseline_until'] ||
			!is_array( $witness['entries'] ) || !array_is_list( $witness['entries'] ) ||
			!$witness['entries'] || count( $witness['entries'] ) > self::MAX_TOKENS ||
			!is_array( $witness['impact'] ) || !array_is_list( $witness['impact'] ) ||
			!$witness['impact'] || count( $witness['impact'] ) > self::MAX_IMPACT ) {
			return null;
		}
		$seen = [];
		$previous = 0;
		foreach ( $witness['impact'] as $id ) {
			if ( !self::validId( $id ) || $id <= $previous ) {
				return null;
			}
			$seen[$id] = true;
			$previous = $id;
		}
		if ( array_key_exists( 'directional', $witness ) ) {
			$d = $witness['directional'];
			if ( !is_array( $d ) || ( array_keys( $d ) !== [ 'affected', 'current', 'aliases' ] &&
				( array_keys( $d ) !== [ 'affected', 'current', 'aliases', 'local' ] || $d['local'] !== true ) ) ||
				!is_array( $d['affected'] ) || !array_is_list( $d['affected'] ) ||
				count( $d['affected'] ) > self::MAX_IMPACT ||
				!is_array( $d['current'] ) || !array_is_list( $d['current'] ) ||
				!$d['current'] || count( $d['current'] ) > 10 || !is_array( $d['aliases'] ) ||
				!array_is_list( $d['aliases'] ) || count( $d['aliases'] ) > 1 ) {
				return null;
			}
			$previous = 0;
			foreach ( $d['affected'] as $id ) {
				if ( !self::validId( $id ) || $id <= $previous || !isset( $seen[$id] ) ) {
					return null;
				}
				$previous = $id;
			}
			$previous = 0;
			$currentIds = [];
			foreach ( $d['current'] as $entry ) {
				if ( !is_array( $entry ) || array_keys( $entry ) !== [ 'id', 'revision', 'touched', 'title' ] ||
					!self::validId( $entry['id'] ) || $entry['id'] <= $previous || !isset( $seen[$entry['id']] ) ||
					!self::validId( $entry['revision'] ) || !is_string( $entry['touched'] ) ||
					!preg_match( '/^[0-9]{14}$/D', $entry['touched'] ) || !is_string( $entry['title'] ) ||
					$entry['title'] === '' || strlen( $entry['title'] ) > 255 || str_contains( $entry['title'], "\0" ) ||
					preg_match( '//u', $entry['title'] ) !== 1 ) {
					return null;
				}
				$previous = $entry['id'];
				$currentIds[$entry['id']] = true;
			}
			foreach ( $d['aliases'] as $alias ) {
				if ( !self::validId( $alias ) || !isset( $seen[$alias] ) || isset( $currentIds[$alias] ) ) {
					return null;
				}
				$currentIds[$alias] = true;
			}
			if ( isset( $d['local'] ) ) {
				$localIds = array_values( array_unique( array_merge( array_keys( $currentIds ), $d['affected'] ) ) );
				sort( $localIds, SORT_NUMERIC );
				if ( $witness['impact'] !== $localIds ) {
					return null;
				}
			}
		}
		if ( $continued ) {
			$c = $witness['continuation'];
			if ( !is_array( $c ) || array_keys( $c ) !== [ 'origin_epoch', 'remaining' ] ||
				!is_int( $c['origin_epoch'] ) || $c['origin_epoch'] < 1 || $c['origin_epoch'] >= $witness['epoch'] ||
				!is_array( $c['remaining'] ) || !array_is_list( $c['remaining'] ) ||
				!$c['remaining'] || count( $c['remaining'] ) > self::MAX_TOKENS ) {
				return null;
			}
			$previous = 0;
			foreach ( $c['remaining'] as $id ) {
				if ( !self::validId( $id ) || $id <= $previous || !isset( $seen[$id] ) ) {
					return null;
				}
				$previous = $id;
			}
		}
		$identities = [];
		foreach ( $witness['entries'] as $entry ) {
			if ( !is_array( $entry ) || array_keys( $entry ) !== [ 'namespace', 'title', 'page', 'token' ] ||
				$entry['namespace'] !== NS_MAIN || !is_string( $entry['title'] ) || $entry['title'] === '' ||
				strlen( $entry['title'] ) > 255 || str_contains( $entry['title'], "\0" ) ||
				preg_match( '//u', $entry['title'] ) !== 1 || !self::validId( $entry['page'] ) ||
				!isset( $seen[$entry['page']] ) ||
				( isset( $currentIds ) && !isset( $currentIds[$entry['page']] ) ) || !is_string( $entry['token'] ) ||
				!preg_match( '/^[0-9a-f]{32}$/D', $entry['token'] ) ) {
				return null;
			}
			$key = serialize( [ $entry['namespace'], $entry['title'], $entry['page'] ] );
			if ( isset( $identities[$key] ) ) {
				return null;
			}
			$identities[$key] = true;
		}
		try {
			$payload = json_encode( $witness, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		} catch ( \JsonException $error ) {
			return null;
		}
		return strlen( $payload ) <= self::MAX_BYTES ? $payload : null;
	}

	/** Only call with a validated private publication (or its producer witness).
	 * Local format returns direct changed children, not their closure. Only
	 * complete reverse traversal/witness readers may use this set. */
	public static function incomingImpact( array $witness ): array {
		return $witness['directional']['affected'] ?? $witness['impact'];
	}

	/**
	 * A distinct sealed publication carries the exact dependency proof
	 * rather than trusting a generation marker alone. Only private
	 * audited planner metadata may populate these bounded fields.
	 */
	private static function validIndexSeal( mixed $seal ): bool {
		if ( !is_array( $seal ) || array_keys( $seal ) !== [ 'revision', 'rows', 'binding', 'physical', 'triggers', 'identity_review' ] ||
			!is_int( $seal['revision'] ) || $seal['revision'] < 1 || $seal['revision'] >= PHP_INT_MAX ||
			!is_int( $seal['rows'] ) || $seal['rows'] < 0 || $seal['rows'] > 300000 ||
			!is_string( $seal['binding'] ) || !preg_match( '/^[0-9a-f]{64}$/D', $seal['binding'] ) ||
			!is_array( $seal['physical'] ) || !is_array( $seal['triggers'] ) ||
			!is_string( $seal['identity_review'] ) || ( $seal['identity_review'] !== 'direct' &&
				!preg_match( '/^[0-9a-f]{64}$/D', $seal['identity_review'] ) ) ) {
			return false;
		}
		$tables = [ ...array_values( GraphDependencyMutationGuard::WATCHED ), GraphDependencyMutationGuard::TABLE ];
		sort( $tables, SORT_STRING );
		if ( array_keys( $seal['physical'] ) !== $tables ) {
			return false;
		}
		foreach ( $seal['physical'] as $identity ) {
			if ( !is_array( $identity ) || array_keys( $identity ) !== [ 'table_id', 'space_id' ] ||
				!is_string( $identity['table_id'] ) || !preg_match( '/^[1-9][0-9]{0,19}$/D', $identity['table_id'] ) ||
				!is_string( $identity['space_id'] ) || !preg_match( '/^(0|[1-9][0-9]{0,19})$/D', $identity['space_id'] ) ) {
				return false;
			}
		}
		$definitions = GraphDependencyMutationGuard::definitions();
		ksort( $definitions, SORT_STRING );
		if ( array_keys( $seal['triggers'] ) !== array_keys( $definitions ) ) {
			return false;
		}
		foreach ( $seal['triggers'] as $entry ) {
			if ( !is_array( $entry ) || array_keys( $entry ) !== [
				'client_charset', 'connection_collation', 'created_at', 'database_collation', 'definer', 'sql_mode',
			] ) {
				return false;
			}
			foreach ( $entry as $key => $value ) {
				if ( !is_string( $value ) || strlen( $value ) > 2048 || str_contains( $value, "\0" ) ||
					( $key !== 'sql_mode' && $value === '' ) ) {
					return false;
				}
			}
			if ( !preg_match( '/^[0-9]{4}-[0-9]{2}-[0-9]{2} [0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?$/D',
				$entry['created_at'] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Same-statement revocation, including unobserved DDL. The existing
	 * reviewed planner already requires visibility of InnoDB identities;
	 * do not add privileges for a reader. No metadata leaves this query.
	 * Trusted reviewed administration must still serialize schema changes
	 * with deployment/maintenance and revoke reader authority first.
	 */
	private static function indexSealPredicate( IDatabase $db, int $epoch, array $seal ): string {
		if ( $db->getType() !== 'mysql' || !self::validIndexSeal( $seal ) ) {
			return '1=0';
		}
		$source = GraphDependencyMutationGuard::identitySource( $db );
		if ( $source === null || !hash_equals( $seal['identity_review'], $source['review'] ) ) {
			return '1=0';
		}
		$table = $db->tableName( GraphDependencyMutationGuard::TABLE );
		$generation = $db->tableName( 'wd_lab_graph_dependency_generation' );
		$revision = $seal['revision'];
		$count = $seal['rows'];
		$binding = $db->addQuotes( $seal['binding'] );
		$parts = [
			$source['predicate'],
			"(SELECT COUNT(*) FROM (SELECT 1 FROM $table LIMIT 2) AS wd_scope_seal_all)=1",
			"EXISTS (SELECT 1 FROM $table WHERE wds_id=1 AND wds_revision=$revision
				AND wds_verified_revision=$revision AND wds_epoch=$epoch AND wds_rows=$count AND wds_binding=$binding)",
			"(SELECT COUNT(*) FROM (SELECT 1 FROM $generation LIMIT 2) AS wd_scope_gen_all)=1",
			"EXISTS (SELECT 1 FROM $generation WHERE wdg_id=1 AND wdg_epoch=$epoch AND wdg_rows=$count)",
		];
		$physical = [];
		$quote = static fn ( string $value ): string => $db->addQuotes( $value );
		foreach ( $seal['physical'] as $name => $id ) {
			$physical[] = $db->makeList( [
				'NAME' => $db->getDBname() . '/' . $name,
				'TABLE_ID' => $id['table_id'], 'SPACE' => $id['space_id'],
			], IDatabase::LIST_AND );
		}
		$parts[] = "(SELECT COUNT(*) FROM {$source['relation']} WHERE " .
			$db->makeList( $physical, IDatabase::LIST_OR ) . ')=' . count( $physical );

		$triggers = [];
		$definitions = GraphDependencyMutationGuard::definitions();
		foreach ( $seal['triggers'] as $name => $entry ) {
			$definition = $definitions[$name];
			// Binary comparisons preserve the exact reviewed SQL and
			// capture metadata, not case-folded collation equivalence.
			$conditions = [
				'TRIGGER_NAME' => $name, 'EVENT_OBJECT_TABLE' => $definition['table'],
				'EVENT_MANIPULATION' => $definition['event'], 'ACTION_TIMING' => 'AFTER',
				'ACTION_ORIENTATION' => 'ROW',
				'DEFINER' => $entry['definer'], 'SQL_MODE' => $entry['sql_mode'],
				'CHARACTER_SET_CLIENT' => $entry['client_charset'],
				'COLLATION_CONNECTION' => $entry['connection_collation'],
				'DATABASE_COLLATION' => $entry['database_collation'],
			];
			$exact = [ 'ACTION_ORDER=1', 'CREATED=' . $quote( $entry['created_at'] ),
				'BINARY TRIM(ACTION_STATEMENT)=' . $quote( $definition['body'] ) ];
			foreach ( $conditions as $column => $value ) {
				$exact[] = "BINARY $column=" . $quote( $value );
			}
			$triggers[] = $db->makeList( $exact, IDatabase::LIST_AND );
		}
		$watched = implode( ',', array_map( $quote, array_keys( $seal['physical'] ) ) );
		$names = implode( ',', array_map( $quote, array_keys( $seal['triggers'] ) ) );
		$prefix = ' FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA=DATABASE() AND ';
		$parts[] = '(SELECT COUNT(*)' . $prefix .
			"(EVENT_OBJECT_TABLE IN ($watched) OR TRIGGER_NAME IN ($names)))=" . count( $triggers );
		$parts[] = '(SELECT COUNT(*)' . $prefix . '(' .
			$db->makeList( $triggers, IDatabase::LIST_OR ) . '))=' . count( $triggers );
		return '(' . implode( ') AND (', $parts ) . ')';
	}

	/**
	 * The traversal binds a published or request-local witness and supplies
	 * the actual subject ID.
	 * A bounded sentinel detects extra dirty records, including quarantine.
	 */
	public static function predicate( IDatabase $db, ?int $subject, string $contract,
		array $witness, int $now, bool $requirePublication ): string {
		$payload = self::payload( $witness );
		if ( ( PHP_SAPI !== 'cli' && ( ( !$requirePublication && ( $subject === null || !self::isRequestScope( $witness ) ) ) ||
				!isset( $witness['index_seal'] ) || !self::enabledForContract( $contract ) ) ) ||
			$now < 1 || $payload === null ||
			( isset( $witness['directional']['local'] ) && !GraphReadReview::enabled() ) ||
			$witness['contract'] !== $contract || $witness['valid_until'] <= $now ||
			$witness['valid_until'] > $now + self::MAX_AGE ||
			( isset( $witness['continuation'] ) && !$requirePublication ) ||
			( $subject !== null && ( !self::validId( $subject ) || in_array( $subject, self::incomingImpact( $witness ), true ) ) ) ) {
			return '1=0';
		}
		$table = $db->tableName( GraphChangeJournal::TABLE );
		$generation = $db->tableName( 'wd_lab_graph_dependency_generation' );
		$build = $db->tableName( 'wd_lab_graph_dependency_build' );
		$epoch = $witness['epoch'];
		$baselineUntil = $witness['baseline_until'];
		$quoted = $db->addQuotes( $contract );
		$conditions = [];
		foreach ( $witness['entries'] as $entry ) {
			$conditions[] = $db->makeList( [
				'wagc_namespace' => $entry['namespace'], 'wagc_title' => $entry['title'],
				'wagc_page' => $entry['page'], 'wagc_generation' => 0,
				'wagc_token' => $db->encodeBlob( hex2bin( $entry['token'] ) ),
			], IDatabase::LIST_AND );
		}
		$count = count( $conditions );
		$matches = $db->makeList( $conditions, IDatabase::LIST_OR );
		// After a real graph write the global seal must be cleared. Only
		// the exact atomically continued publication may use that branch.
		$baseline = isset( $witness['continuation'] ) ?
			"wagc_checkpoint IS NULL AND wagc_contract IS NULL AND wagc_valid_until=0" :
			"wagc_checkpoint=$epoch AND wagc_contract=$quoted AND wagc_valid_until=$baselineUntil AND wagc_valid_until>$now";
		$guard = "EXISTS (SELECT 1 FROM $table AS wd_scope_control
			WHERE wagc_namespace=-1 AND wagc_title='' AND wagc_page=0
				AND wagc_generation=$epoch AND ($baseline))
			AND (SELECT COUNT(*) FROM (SELECT 1 FROM $table WHERE wagc_namespace<>-1 LIMIT 101) AS wd_scope_all)=$count
			AND (SELECT COUNT(*) FROM $table AS wd_scope_exact WHERE ($matches))=$count
			AND EXISTS (SELECT 1 FROM $generation WHERE wdg_id=1 AND wdg_epoch=$epoch)
			AND NOT EXISTS (SELECT 1 FROM $build)";
		if ( isset( $witness['index_seal'] ) ) {
			$sealGuard = self::indexSealPredicate( $db, $epoch, $witness['index_seal'] );
			if ( $sealGuard === '1=0' ) {
				return $sealGuard;
			}
			$guard = "($guard) AND ($sealGuard)";
		}
		if ( !$requirePublication ) {
			return $guard;
		}
		$p = $witness['publication'] ?? null;
		if ( !is_array( $p ) || array_keys( $p ) !== [ 'nonce', 'digest', 'until' ] ||
			!is_string( $p['nonce'] ) || !preg_match( '/^[0-9a-f]{32}$/D', $p['nonce'] ) ||
			!is_string( $p['digest'] ) || !hash_equals( hash( 'sha256', $payload ), $p['digest'] ) ||
			$p['until'] !== $witness['valid_until'] ) {
			return '1=0';
		}
		$publication = $db->tableName( self::TABLE );
		// Also compare the canonical bytes. An out-of-protocol payload
		// rewrite retaining the digest/nonce cannot survive this SELECT.
		$binding = $db->makeList( [
			'wsp_id' => 1, 'wsp_nonce' => $p['nonce'], 'wsp_digest' => $p['digest'],
			'wsp_until' => $p['until'], 'wsp_payload' => $db->encodeBlob( $payload ),
		], IDatabase::LIST_AND );
		return "($guard) AND EXISTS (SELECT 1 FROM $publication WHERE $binding)" .
			( isset( $witness['index_seal'] ) ?
				" AND (SELECT COUNT(*) FROM (SELECT 1 FROM $publication LIMIT 2) AS wd_scope_pub_all)=1" : '' );
	}

	/** Load exact bytes only; the later consuming statement rechecks them. */
	public static function load( IDatabase $db, string $contract, int $now ): ?array {
		if ( ( PHP_SAPI !== 'cli' && !self::enabledForContract( $contract ) ) ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) ||
			!$db->tableExists( self::TABLE, __METHOD__ ) ) {
			return null;
		}
		$row = $db->newSelectQueryBuilder()->select( [ 'wsp_nonce', 'wsp_digest', 'wsp_until', 'wsp_payload' ] )
			->from( self::TABLE )->where( [ 'wsp_id' => 1, 'wsp_until>' . $db->addQuotes( $now ) ] )
			->caller( __METHOD__ )->fetchRow();
		if ( !$row || !is_string( $row->wsp_nonce ) || !is_string( $row->wsp_digest ) ) {
			return null;
		}
		$payload = $db->decodeBlob( $row->wsp_payload );
		if ( !is_string( $payload ) || strlen( $payload ) > self::MAX_BYTES ||
			!hash_equals( hash( 'sha256', $payload ), $row->wsp_digest ) ) {
			return null;
		}
		try {
			$witness = json_decode( $payload, true, 16, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			return null;
		}
		if ( !is_array( $witness ) || array_key_exists( 'publication', $witness ) ||
			( PHP_SAPI !== 'cli' && !isset( $witness['index_seal'] ) ) ||
			self::payload( $witness ) !== $payload || $witness['contract'] !== $contract ) {
			return null;
		}
		$witness['publication'] = [
			'nonce' => $row->wsp_nonce, 'digest' => $row->wsp_digest, 'until' => (int)$row->wsp_until,
		];
		return self::predicate( $db, null, $contract, $witness, $now, true ) === '1=0' ? null : $witness;
	}
}
