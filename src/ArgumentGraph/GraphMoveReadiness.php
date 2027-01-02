<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Title\Title;
use Wikimedia\Rdbms\DBConnRef;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Readiness observation for maintenance and disposable tests, not an
 * editorial response barrier. Only the reviewed runner can repair or publish.
 * Readiness is an observation, not a certificate that can be reused later.
 */
final class GraphMoveReadiness {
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

}
