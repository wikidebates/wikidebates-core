<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use Wikimedia\Rdbms\IDatabase;

/**
 * Laboratory-only transport of a scope from the private publisher to the
 * CLI diagnostic reader. Not a signed certificate or web authorization.
 * Only the trusted fixture publisher may write this disposable table.
 * Hash + random publication identity bind the loaded payload to the row
 * observed in each consuming graph SELECT; journal and epoch are checked
 * independently in that same statement.
 */
final class GraphExperimentalScopePublication {
	public const TABLE = 'wd_lab_graph_scope_publication';
	public const MAX_AGE = 30;
	private const MAX_BYTES = 262144;

	public static function payload( array $witness ): ?string {
		unset( $witness['publication'] );
		$keys = [ 'epoch', 'contract', 'valid_until', 'entries', 'impact' ];
		if ( array_key_exists( 'evidence', $witness ) ) {
			if ( $witness['evidence'] !== 'literal-storage-v1' ) {
				return null;
			}
			$keys[] = 'evidence';
		}
		if ( array_key_exists( 'continuation', $witness ) ) {
			$keys[] = 'continuation';
		}
		if ( array_keys( $witness ) !== $keys ) {
			return null;
		}
		try {
			$payload = json_encode( $witness, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		} catch ( \JsonException $error ) {
			return null;
		}
		return strlen( $payload ) <= self::MAX_BYTES ? $payload : null;
	}

	/** Never accept a caller's scope without checking its exact publication. */
	public static function bindingPredicate( IDatabase $db, array $witness, int $now ): string {
		$publication = $witness['publication'] ?? null;
		$payload = self::payload( $witness );
		if ( PHP_SAPI !== 'cli' || !is_array( $publication ) || $payload === null ||
			array_keys( $publication ) !== [ 'nonce', 'digest', 'until' ] ||
			!is_string( $publication['nonce'] ) || !preg_match( '/^[0-9a-f]{32}$/D', $publication['nonce'] ) ||
			!is_string( $publication['digest'] ) || !hash_equals( hash( 'sha256', $payload ), $publication['digest'] ) ||
			!is_int( $publication['until'] ) || $publication['until'] <= $now ||
			$publication['until'] > $witness['valid_until'] || $publication['until'] > $now + self::MAX_AGE ) {
			return '1=0';
		}
		$table = $db->tableName( self::TABLE );
		$nonce = $db->addQuotes( $publication['nonce'] );
		$digest = $db->addQuotes( $publication['digest'] );
		$until = $publication['until'];
		return "EXISTS (SELECT 1 FROM $table AS wd_scope_publication
			WHERE wsp_id=1 AND wsp_nonce=$nonce AND wsp_digest=$digest AND wsp_until=$until)";
	}

	/**
	 * Load only the singleton publication for the requested contract.
	 * Validate exact canonical bytes and digest before passing it on.
	 * Loading is not a lasting proof: all consuming SQL rechecks the
	 * publication binding AND exact current dirty set and baseline.
	 */
	public static function load( IDatabase $db, string $contract, int $now ): ?array {
		if ( PHP_SAPI !== 'cli' || !preg_match( '/^[0-9a-f]{64}$/D', $contract ) ) {
			return null;
		}
		$row = $db->newSelectQueryBuilder()->select( [ 'wsp_nonce', 'wsp_digest', 'wsp_until', 'wsp_payload' ] )
			->from( self::TABLE )->where( [ 'wsp_id' => 1, 'wsp_until>' . $db->addQuotes( $now ) ] )
			->caller( __METHOD__ )->fetchRow();
		if ( !$row || !is_string( $row->wsp_payload ) || strlen( $row->wsp_payload ) > self::MAX_BYTES ||
			!is_string( $row->wsp_digest ) || !hash_equals( hash( 'sha256', $row->wsp_payload ), $row->wsp_digest ) ) {
			return null;
		}
		try {
			$witness = json_decode( $row->wsp_payload, true, 16, JSON_THROW_ON_ERROR );
		} catch ( \JsonException $error ) {
			return null;
		}
		if ( !is_array( $witness ) || self::payload( $witness ) !== $row->wsp_payload ||
			array_key_exists( 'publication', $witness ) ) {
			return null;
		}
		$witness['publication'] = [
			'nonce' => $row->wsp_nonce, 'digest' => $row->wsp_digest, 'until' => (int)$row->wsp_until,
		];
		$condition = GraphExperimentalScopedFence::indexedPredicate( $db, null, $contract, $witness, $now );
		$matched = $db->newSelectQueryBuilder()->select( 'wagc_generation' )
			->from( GraphChangeJournal::TABLE )->where( [
				'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0, $condition,
			] )->caller( __METHOD__ )->fetchField();
		return $matched !== false ? $witness : null;
	}
}
