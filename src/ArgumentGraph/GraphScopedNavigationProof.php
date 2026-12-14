<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use Wikimedia\Rdbms\IDatabase;

/**
 * Private fixture transport for an independently prepared local navigation
 * proof. Never a production publisher, permission decision or cache stamp.
 * The singleton is written only by the trusted CLI reference producer.
 * Loading is not authority: every consuming statement binds the exact
 * bytes, nonce, deadline, complete dirty set, baseline and generation.
 */
final class GraphScopedNavigationProof {
	public const TABLE = 'wd_lab_graph_scope_publication';
	public const MAX_AGE = 30;
	private const MAX_BYTES = 262144;
	private const MAX_TOKENS = 100;
	private const MAX_IMPACT = 10000;

	private static function validId( mixed $id ): bool {
		return is_int( $id ) && $id > 0 && $id <= 4294967295;
	}

	/** Canonical bounded private payload; no publication identity inside it. */
	public static function payload( array $witness ): ?string {
		unset( $witness['publication'] );
		$keys = [ 'epoch', 'contract', 'baseline_until', 'valid_until', 'entries', 'impact' ];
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
				!isset( $seen[$entry['page']] ) || !is_string( $entry['token'] ) ||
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

	/**
	 * Subject-free checks are private producer checks only. The traversal
	 * always requires a publication and supplies the actual subject ID.
	 * A bounded sentinel detects extra dirty records, including quarantine.
	 */
	public static function predicate( IDatabase $db, ?int $subject, string $contract,
		array $witness, int $now, bool $requirePublication ): string {
		$payload = self::payload( $witness );
		if ( PHP_SAPI !== 'cli' || $now < 1 || $payload === null ||
			$witness['contract'] !== $contract || $witness['valid_until'] <= $now ||
			$witness['valid_until'] > $now + self::MAX_AGE ||
			( isset( $witness['continuation'] ) && !$requirePublication ) ||
			( $subject !== null && ( !self::validId( $subject ) || in_array( $subject, $witness['impact'], true ) ) ) ) {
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
		return "($guard) AND EXISTS (SELECT 1 FROM $publication WHERE $binding)";
	}

	/** Load exact bytes only; the later consuming statement rechecks them. */
	public static function load( IDatabase $db, string $contract, int $now ): ?array {
		if ( PHP_SAPI !== 'cli' || !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ||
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
			self::payload( $witness ) !== $payload || $witness['contract'] !== $contract ) {
			return null;
		}
		$witness['publication'] = [
			'nonce' => $row->wsp_nonce, 'digest' => $row->wsp_digest, 'until' => (int)$row->wsp_until,
		];
		return self::predicate( $db, null, $contract, $witness, $now, true ) === '1=0' ? null : $witness;
	}
}
