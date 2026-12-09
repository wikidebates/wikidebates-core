<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Read-only wakeup hint for an independently authorized maintenance runner.
 * No certificate, repair, lock acquisition or permission to serve a graph.
 */
final class ArgumentGraphJournalProbe {
	public static function observe( DBConnRef $db ): string {
		if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
			$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
			return 'unavailable';
		}
		try {
			// A bounded ordered primary-key lookup. Global quarantine sorts
			// before ordinary dirty identities; never repeatedly wake a
			// targeted repair for a known full-audit condition.
			$pending = GraphChangeJournal::pending( $db, 1 );
			return !$pending ? 'idle' : ( $pending[0]['namespace'] < 0 ? 'quarantined' : 'dirty' );
		} catch ( \Throwable $error ) {
			return 'unavailable';
		}
	}

	public static function primary(): DBConnRef {
		return MediaWikiServices::getInstance()->getDBLoadBalancer()->getConnection(
			ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
	}
}
