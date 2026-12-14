<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use Wikimedia\Rdbms\IDatabase;

/**
 * Diagnostic SQL boundary for a bounded, already prepared navigation
 * impact witness. A matching predicate is NOT a reader authorization:
 * the witness still needs independent complete coverage, an atomic
 * publication protocol, current public identities and permission checks.
 * Never use this predicate in the production renderer or cache layer.
 */
final class GraphExperimentalScopedFence {
	private const MAX_TOKENS = 100;
	private const MAX_IMPACT = 10000;

	/**
	 * Stronger LAB boundary for the real inverse-navigation experiment.
	 * The exact journal witness, baseline and completed shadow generation
	 * must all match in the consuming SELECT. No web caller or cache
	 * admission is enabled. Matching generations alone cannot prove
	 * completeness or authenticity of the impact witness.
	 */
	public static function indexedPredicate( IDatabase $db, ?int $subject, string $contract,
		array $witness, int $now ): string {
		if ( PHP_SAPI !== 'cli' ) {
			return '1=0';
		}
		// A strict evidence-marked scope may be validated before its
		// publication only at the subject-free private producer boundary.
		if ( array_key_exists( 'evidence', $witness ) && ( $witness['evidence'] !== 'literal-storage-v1' ||
			( $subject !== null && !array_key_exists( 'publication', $witness ) ) ) ) {
			return '1=0';
		}
		$continued = array_key_exists( 'continuation', $witness );
		if ( $continued && !array_key_exists( 'publication', $witness ) ) {
			return '1=0';
		}
		$condition = self::witnessPredicate( $db, $subject, $contract, $witness, $now, $continued );
		if ( $condition === '1=0' ) {
			return $condition;
		}
		$epoch = $witness['epoch'];
		$generation = $db->tableName( 'wd_lab_graph_dependency_generation' );
		$build = $db->tableName( 'wd_lab_graph_dependency_build' );
		$published = array_key_exists( 'publication', $witness ) ?
			GraphExperimentalScopePublication::bindingPredicate( $db, $witness, $now ) : '1=1';
		return "($condition) AND EXISTS (SELECT 1 FROM $generation
			WHERE wdg_id=1 AND wdg_epoch=$epoch)
			AND NOT EXISTS (SELECT 1 FROM $build) AND ($published)";
	}

	private static function validId( mixed $id ): bool {
		return is_int( $id ) && $id > 0 && $id <= 4294967295;
	}

	/**
	 * Use this condition in the SAME SELECT that reads graph rows, on a
	 * fresh primary snapshot. A separate preflight cannot protect later
	 * statements. A long-lived RR transaction can see an obsolete but
	 * internally consistent state, just as with the existing global gate.
	 *
	 * Exact dirty-set equality: every expected identity AND token must
	 * exist; there must be no additional local or global record. The
	 * original checkpoint deadline is also bound (a changed seal cannot
	 * silently extend the witness). A missing or malformed witness closes.
	 */
	public static function predicate( IDatabase $db, ?int $subject, string $contract,
		array $witness, int $now ): string {
		if ( array_key_exists( 'continuation', $witness ) ) {
			return '1=0';
		}
		return self::witnessPredicate( $db, $subject, $contract, $witness, $now, false );
	}

	private static function witnessPredicate( IDatabase $db, ?int $subject, string $contract,
		array $witness, int $now, bool $continued ): string {
		$epoch = $witness['epoch'] ?? null;
		$until = $witness['valid_until'] ?? null;
		$entries = $witness['entries'] ?? null;
		$impact = $witness['impact'] ?? null;
		if ( ( $subject !== null && !self::validId( $subject ) ) || $now < 1 ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) ||
			( $witness['contract'] ?? null ) !== $contract ||
			!is_int( $epoch ) || $epoch < 1 || !is_int( $until ) || $until <= $now ||
			!is_array( $entries ) || !array_is_list( $entries ) || !$entries ||
			count( $entries ) > self::MAX_TOKENS ||
			!is_array( $impact ) || !array_is_list( $impact ) || !$impact ||
			count( $impact ) > self::MAX_IMPACT ) {
			return '1=0';
		}
		$seen = [];
		foreach ( $impact as $id ) {
			if ( !self::validId( $id ) || isset( $seen[$id] ) || $id === $subject ) {
				return '1=0';
			}
			$seen[$id] = true;
		}
		if ( $continued ) {
			$continuation = $witness['continuation'];
			if ( !is_array( $continuation ) || array_keys( $continuation ) !== [ 'origin_epoch', 'remaining' ] ||
				!is_int( $continuation['origin_epoch'] ) || $continuation['origin_epoch'] < 1 ||
				$continuation['origin_epoch'] >= $epoch || !is_array( $continuation['remaining'] ) ||
				!array_is_list( $continuation['remaining'] ) || !$continuation['remaining'] ||
				count( $continuation['remaining'] ) > self::MAX_TOKENS ) {
				return '1=0';
			}
			$remaining = [];
			foreach ( $continuation['remaining'] as $id ) {
				if ( !self::validId( $id ) || !isset( $seen[$id] ) || isset( $remaining[$id] ) ) {
					return '1=0';
				}
				$remaining[$id] = true;
			}
		}
		$conditions = [];
		foreach ( $entries as $entry ) {
			if ( !is_array( $entry ) ) {
				return '1=0';
			}
			$ns = $entry['namespace'] ?? null;
			$title = $entry['title'] ?? null;
			$id = $entry['page'] ?? null;
			$token = $entry['token'] ?? null;
			if ( !is_int( $ns ) || $ns < 0 || !is_string( $title ) ||
				$title === '' || strlen( $title ) > 255 || str_contains( $title, "\0" ) ||
				preg_match( '//u', $title ) !== 1 || !self::validId( $id ) || !isset( $seen[$id] ) ||
				!is_string( $token ) || !preg_match( '/^[0-9a-f]{32}$/D', $token ) ) {
				return '1=0';
			}
			$key = serialize( [ $ns, $title, $id ] );
			if ( isset( $conditions[$key] ) ) {
				return '1=0';
			}
			$conditions[$key] = $db->makeList( [
				'wagc_namespace' => $ns, 'wagc_title' => $title, 'wagc_page' => $id,
				'wagc_generation' => 0, 'wagc_token' => $db->encodeBlob( hex2bin( $token ) ),
			], IDatabase::LIST_AND );
		}
		$table = $db->tableName( Journal::TABLE );
		$quoted = $db->addQuotes( $contract );
		$count = count( $conditions );
		$matches = $db->makeList( array_values( $conditions ), IDatabase::LIST_OR );
		// The continued local witness carries the ORIGINAL expiry and
		// impact, not a new global seal. Normal graph writes must have
		// cleared the control checkpoint. Only indexedPredicate, which
		// binds the exact persisted publication, admits this branch.
		$baseline = $continued ?
			"wd_scope_control.wagc_checkpoint IS NULL AND wd_scope_control.wagc_contract IS NULL
				AND wd_scope_control.wagc_valid_until=0" :
			"wd_scope_control.wagc_checkpoint=$epoch AND wd_scope_control.wagc_contract=$quoted
				AND wd_scope_control.wagc_valid_until=$until AND wd_scope_control.wagc_valid_until>$now";
		return "EXISTS (SELECT 1 FROM $table AS wd_scope_control
			WHERE wd_scope_control.wagc_namespace=-1 AND wd_scope_control.wagc_title=''
				AND wd_scope_control.wagc_page=0 AND wd_scope_control.wagc_generation=$epoch
				AND ($baseline)
				AND (SELECT COUNT(*) FROM $table AS wd_scope_all WHERE wagc_namespace<>-1)=$count
				AND (SELECT COUNT(*) FROM $table AS wd_scope_exact WHERE ($matches))=$count)";
	}
}
