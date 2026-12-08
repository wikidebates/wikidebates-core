<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\DBError;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Opt-in, exact-epoch negative reachability proof for existing argument
 * conversions to redirects. A reader approval alone cannot authorize a save.
 * The separate administrative review must attest full literal-guard parity
 * and transactional capture, not just the rendered navigation graph.
 */
final class GraphCycleProof {
	public const CONFIG = 'WikidebatesNativeGraphCycleReview';
	public const FORMAT = 'literal-cycle-epoch-v1';

	/** The descriptor is an administrative approval, not a self-issued certificate. */
	public static function approval( mixed $value, ?string $contract, string $language, int $now ): ?array {
		$keys = [ 'format', 'language', 'reader_contract', 'epoch', 'valid_until',
			'audit_sha256', 'write_review_sha256' ];
		if ( !is_array( $value ) || count( $value ) !== count( $keys ) ||
			array_diff_key( array_fill_keys( $keys, true ), $value ) ||
			$value['format'] !== self::FORMAT || !in_array( $language, [ 'fr', 'en' ], true ) ||
			$value['language'] !== $language || $contract === null || $value['reader_contract'] !== $contract ||
			!preg_match( '/^[0-9a-f]{64}$/D', $contract ) ||
			!is_int( $value['epoch'] ) || $value['epoch'] < 1 ||
			!is_int( $value['valid_until'] ) || $value['valid_until'] <= $now || $now < 1 ) {
			return null;
		}
		foreach ( [ 'audit_sha256', 'write_review_sha256' ] as $key ) {
			if ( !is_string( $value[$key] ) || !preg_match( '/^[0-9a-f]{64}$/D', $value[$key] ) ) {
				return null;
			}
		}
		// Canonical field order for the final request-local equality check.
		return array_replace( array_fill_keys( $keys, null ), $value );
	}

	private static function configured( int $now ): ?array {
		$services = MediaWikiServices::getInstance();
		$value = $services->getMainConfig()->get( self::CONFIG );
		if ( $value === false ) {
			return null;
		}
		$language = $services->getContentLanguage()->getCode();
		return self::approval( $value, GraphReadReview::configuredContract( $language ), $language, $now );
	}

	private static function identity( Title $title, RevisionRecord $revision ): array {
		return [ 'id' => (int)$revision->getPageId(), 'revision' => (int)$revision->getId(),
			'title' => $title->getDBkey() ];
	}

	/** Use a separate autocommit primary so a failed optional read cannot poison the save transaction. */
	public static function tryNegative( IContextSource $context, Title $subject, string $before, array $target ): ?array {
		$now = time();
		$approval = self::configured( $now );
		if ( $approval === null ) {
			return null;
		}
		$services = MediaWikiServices::getInstance();
		if ( !$context->getAuthority()->authorizeRead( 'read', $subject ) ||
			!$services->getPermissionManager()->userCan( 'read', $services->getUserFactory()->newAnonymous(), $subject ) ) {
			return null;
		}
		$revision = $services->getRevisionLookup()->getRevisionByTitle( $subject, 0, IDBAccessObject::READ_LATEST );
		$content = $revision?->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$revision || $revision->getVisibility() !== 0 || !$content instanceof WikitextContent ||
			$content->isRedirect() || $content->getText() !== $before || $target['status'] !== 'argument' ) {
			return null;
		}
		try {
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
			if ( $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY || $db->trxLevel() ||
				$db->getFlag( IDatabase::DBO_TRX ) ) {
				return null;
			}
			return self::probe( $db, $approval, self::identity( $subject, $revision ),
				self::identity( $target['title'], $target['revision'] ), $now );
		} catch ( DBError $error ) {
			return null;
		}
	}

	/** Internal SQL primitive; caller must have validated the separate approval. */
	public static function probe( IDatabase $db, array $approval, array $source, array $target, int $now ): ?array {
		$contract = $approval['reader_contract'];
		$epoch = $approval['epoch'];
		if ( self::approval( $approval, $contract, $approval['language'], $now ) === null ||
			$db->getType() !== 'mysql' || !GraphStore::available( $db ) ||
			!$db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ||
			$source['id'] === $target['id'] ) {
			return null;
		}
		// Match both exact revisions against the same fenced graph. A name
		// resolved from a missing/redirect source must never enter this path.
		$states = [];
		foreach ( $db->newSelectQueryBuilder()->select( [ 'wagp_page', 'wagp_revision', 'wagp_title' ] )
			->from( GraphStore::PAGES )->where( [
				'wagp_page' => [ $source['id'], $target['id'] ],
				'wagp_kind' => RelationRows::ARGUMENT, 'wagp_status' => 'candidate',
				'wagp_language' => $approval['language'], 'wagp_format' => ArgumentMapProjection::DATA_KEY,
				$db->expr( 'wagp_valid_until', '>', $now ),
				GraphChangeJournal::fencePredicate( $db, $contract, $now, $epoch ),
			] )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$states[(int)$row->wagp_page] = [ 'id' => (int)$row->wagp_page,
				'revision' => (int)$row->wagp_revision, 'title' => $row->wagp_title ];
		}
		if ( ( $states[$source['id']] ?? null ) !== $source || ( $states[$target['id']] ?? null ) !== $target ) {
			return null;
		}
		// The proposed edge is source -> target. Seek target -> source.
		// The existing adaptive traversal prefers the smaller frontier.
		$result = GraphTraversal::reachability( $db, $target['id'], $source['id'], $contract, $now,
			250, 1500, $epoch );
		if ( ( $result['status'] ?? null ) !== 'candidate' || $result['reachable'] !== false ||
			$result['repair_epoch'] !== $epoch || $approval['valid_until'] <= time() ) {
			// A positive, incomplete or stale SQL result is not a rejection:
			// let the literal guard establish the verdict with live revisions.
			return null;
		}
		return [ 'approval' => $approval,
			'source' => [ 'id' => $source['id'], 'revision' => $source['revision'] ],
			'target' => [ 'id' => $target['id'], 'revision' => $target['revision'] ],
			'target_title' => $target['title'] ];
	}

	/** Only the actual native save transaction may consume an SQL proof. */
	public static function lockConfigured( array $proof ): bool {
		$now = time();
		$approval = self::configured( $now );
		return $approval !== null && self::lock( GraphStore::database(), $approval, $proof, $now );
	}

	/**
	 * Keep the control row and BOTH dirty-key ranges locked until the
	 * originating revision transaction ends. Never commit, release locks
	 * early, or swallow a transaction/deadlock error. A repair, capture
	 * event, expiry or changed approval invalidates the proposed save.
	 */
	public static function lock( IDatabase $db, array $approval, array $proof, int $now ): bool {
		if ( self::approval( $approval, $approval['reader_contract'], $approval['language'], $now ) === null ||
			( $proof['approval'] ?? null ) !== $approval || !$db->trxLevel() ||
			$db->getType() !== 'mysql' || !GraphStore::available( $db ) ||
			!$db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ) {
			return false;
		}
		if ( GraphChangeJournal::lockCleanEpoch( $db, $approval['epoch'] ) !== 'locked' ) {
			return false;
		}
		$now = time();
		$until = GraphChangeJournal::lockedBaseline(
			$db, $approval['epoch'], $approval['reader_contract'], $now
		);
		return $approval['valid_until'] > $now && $until !== null && $until >= $approval['valid_until'];
	}
}
