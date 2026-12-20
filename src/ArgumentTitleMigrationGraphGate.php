<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;

/**
 * Pilot-only before/after graph observation for the reviewed title migration.
 * Never writes a graph row, repairs a source, publishes a certificate or
 * grants permission to edit. The operator adapter still owns authorization,
 * the deployment lock, durable receipts and independent cache/host gates.
 */
final class ArgumentTitleMigrationGraphGate {
	private ?array $before = null;
	private string $lastStatus = 'not-observed';
	private array $diagnostic = [ 'reason' => 'not-observed' ];

	public function __construct( private readonly string $wiki ) {
		if ( PHP_SAPI !== 'cli' || $wiki !== WikiMap::getCurrentWikiId() ) {
			throw new \InvalidArgumentException( 'Graph gate requires the exact CLI wiki.' );
		}
	}

	public function lastStatus(): string {
		return $this->lastStatus;
	}

	/** Bounded diagnostics: never emit exception messages, SQL or source text. */
	public function diagnostic(): array {
		return $this->diagnostic;
	}

	private function refuse( string $reason, array $detail = [] ): ?array {
		$this->diagnostic = [ 'reason' => $reason ] + $detail;
		return null;
	}

	/** The caller must be between native transactions, not inside a save. */
	public function __invoke( string $phase, int $id, int $revision ): bool {
		if ( !in_array( $phase, [ 'before', 'after' ], true ) || $id < 1 || $revision < 1 ||
			( $phase === 'before' && $this->before !== null ) ||
			( $phase === 'after' && $this->before === null ) ) {
			$this->lastStatus = 'wrong-phase';
			$this->refuse( 'wrong-phase' );
			return false;
		}
		try {
			$observed = $this->observe( $id, $revision );
		} catch ( \Throwable $error ) {
			$this->refuse( 'observation-exception', [ 'stage' => $this->diagnostic['reason'] ] );
			$this->lastStatus = 'observation-unavailable';
			return false;
		}
		if ( $observed === null ) {
			$this->lastStatus = 'observation-unavailable';
			return false;
		}
		if ( $phase === 'before' ) {
			$this->before = $observed;
			$this->lastStatus = 'before-verified';
			return true;
		}
		if ( !self::equivalent( $this->before, $observed ) ) {
			$this->lastStatus = 'projection-changed';
			$this->refuse( 'projection-changed' );
			return false;
		}
		$this->before = null;
		$this->lastStatus = 'after-verified';
		return true;
	}


	/** Export the actual before observation for a private durable attempt receipt. */
	public function beforeEvidence(): ?array {
		return $this->before;
	}

	/** Re-observe the current graph using a previously recorded before proof.
	 * This only verifies; the operator's private ledger binds the proof to an
	 * exact attempt, native revision lineage and independent cache checks.
	 */
	public function verifyRecordedAfter( array $before, int $id, int $revision ): bool {
		if ( ( $before['wiki'] ?? null ) !== $this->wiki || ( $before['id'] ?? null ) !== $id ) {
			$this->refuse( 'wrong-recorded-proof' );
			return false;
		}
		try {
			$after = $this->observe( $id, $revision );
			if ( $after === null ) {
				return false;
			}
			if ( !self::equivalent( $before, $after ) ) {
				$this->refuse( 'projection-changed' );
				return false;
			}
			return true;
		} catch ( \Throwable $error ) {
			$this->refuse( 'observation-exception', [ 'stage' => $this->diagnostic['reason'] ] );
			return false;
		}
	}

	/** Compare only two actual independently checked source observations.
	 * The source revision and epoch must advance; every outgoing ordered
	 * edge, target revision/trace and model identity must remain identical.
	 * Each observation is independently fenced by its own reviewed reader
	 * contract in observe(); that deployment-specific digest is provenance,
	 * not part of the source projection. Recovery may cross a deployment.
	 * A concurrent unrelated repair may advance the epoch further.
	 * The result is not global coverage or write authority.
	 */
	public static function equivalent( array $before, array $after ): bool {
		foreach ( [ $before, $after ] as $observation ) {
			if ( !is_string( $observation['contract'] ?? null ) ||
				!preg_match( '/^[0-9a-f]{64}$/D', $observation['contract'] ) ) {
				return false;
			}
		}
		foreach ( [ 'wiki', 'language', 'id', 'title', 'kind', 'models', 'edges' ] as $key ) {
			if ( !array_key_exists( $key, $before ) || !array_key_exists( $key, $after ) ||
				$before[$key] !== $after[$key] ) {
				return false;
			}
		}
		foreach ( [ 'revision', 'epoch' ] as $key ) {
			if ( !is_int( $before[$key] ?? null ) || !is_int( $after[$key] ?? null ) ||
				$before[$key] < 1 || $after[$key] <= $before[$key] ) {
				return false;
			}
		}
		return true;
	}

	private function observe( int $id, int $revision ): ?array {
		$this->diagnostic = [ 'reason' => 'checking-runtime' ];
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$contract = GraphReadReview::configuredContract( $language );
		if ( $contract === null || WikiMap::getCurrentWikiId() !== $this->wiki ||
			$services->getReadOnlyMode()->isReadOnly() ) {
			return $this->refuse( 'runtime-contract-or-read-only' );
		}
		$this->diagnostic = [ 'reason' => 'checking-database' ];
		$db = GraphStore::database();
		$factory = $services->getDBLoadBalancerFactory();
		// Never commit a transaction owned by an editorial save or another
		// operation. The writer explicitly finishes its own transactions.
		if ( $db->getType() !== 'mysql' || $db->trxLevel() ) {
			return $this->refuse( 'database-type-or-open-transaction', [ 'transaction_level' => $db->trxLevel() ] );
		}
		$now = time();
		try {
			$this->diagnostic = [ 'reason' => 'checking-schema' ];
			if ( !GraphStore::available( $db ) ||
				!$db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ) {
				return $this->refuse( 'graph-schema-unavailable' );
			}
			$this->diagnostic = [ 'reason' => 'checking-control-fence' ];
			$epoch = GraphChangeJournal::epoch( $db );
			$fence = GraphChangeJournal::fencePredicate( $db, $contract, $now, $epoch );
			$control = $db->newSelectQueryBuilder()->select( 'wagc_valid_until' )
				->from( GraphChangeJournal::TABLE )->where( [
					'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0, $fence,
				] )->caller( __METHOD__ )->fetchField();
			if ( $control === false || (int)$control <= $now ) {
				return $this->refuse( 'control-fence-unavailable' );
			}
			$this->diagnostic = [ 'reason' => 'checking-source-row' ];
			$source = $db->newSelectQueryBuilder()
				->select( [ 'g.wagp_kind', 'g.wagp_title', 'g.wagp_valid_until', 'g.wagp_edges_hash' ] )
				->from( GraphStore::PAGES, 'g' )
				->join( 'page', 'p', 'p.page_id=g.wagp_page' )
				->join( 'revision', 'r', 'r.rev_id=p.page_latest AND r.rev_page=p.page_id' )
				->where( [
					'g.wagp_page' => $id, 'g.wagp_revision' => $revision,
					'g.wagp_language' => $language, 'g.wagp_status' => 'candidate',
					'g.wagp_kind' => [ RelationRows::ARGUMENT, RelationRows::DEBATE ],
					'p.page_latest=g.wagp_revision', 'p.page_title=g.wagp_title',
					'p.page_touched=g.wagp_touched', 'p.page_namespace' => NS_MAIN,
					'p.page_is_redirect' => 0, 'r.rev_deleted' => 0,
					'g.wagp_valid_until>' . $db->addQuotes( $now ), $fence,
				] )->caller( __METHOD__ )->fetchRow();
			if ( !$source ) {
				return $this->refuse( 'source-not-current-certified-candidate' );
			}
			$this->diagnostic = [ 'reason' => 'checking-public-read' ];
			$title = Title::makeTitle( NS_MAIN, $source->wagp_title );
			if ( !$services->getPermissionManager()->userCan( 'read',
				$services->getUserFactory()->newAnonymous(), $title ) ) {
				return $this->refuse( 'source-not-public' );
			}
			$this->diagnostic = [ 'reason' => 'checking-models' ];
			$models = GraphLiteralEvidence::inspectModels( $language );
			if ( $models['status'] !== 'compatible-models' ) {
				return $this->refuse( 'models-incompatible' );
			}
			// This is an independent literal + private-parser + storage
			// audit of the actual revision, not merely a clean journal.
			$this->diagnostic = [ 'reason' => 'checking-stored-audit' ];
			$audit = GraphStoredAudit::inspectBatch( [ $id ], $language, $now, true, true, true );
			if ( $audit['status'] !== 'observations-match' ||
				( $audit['literal']['agrees'] ?? 0 ) !== 1 ||
				( $audit['fresh']['matching-candidate'] ?? 0 ) !== 1 ||
				( $audit['template_witnessed_sources'] ?? 0 ) !== 1 ||
				!( $audit['storage']['agrees'] ?? 0 ) ||
				array_diff_key( $audit['storage'], [ 'agrees' => true ] ) ) {
				return $this->refuse( 'stored-audit-refused', array_intersect_key( $audit, array_flip( [
					'status', 'issues', 'literal', 'fresh', 'fresh_unavailable', 'storage',
					'template_witnessed_sources', 'edges',
				] ) ) );
			}
			$this->diagnostic = [ 'reason' => 'checking-edge-projection' ];
			$edges = [];
			foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
				->where( [ 'wage_parent' => $id, $fence ] )
				->orderBy( [ 'wage_type', 'wage_position' ] )->limit( 5001 )
				->caller( __METHOD__ )->fetchResultSet() as $row ) {
				$edges[] = GraphStore::edgeFromRow( $row );
			}
			if ( !$edges || count( $edges ) > 5000 || count( $edges ) !== $audit['edges'] ||
				GraphStore::edgeHash( $edges ) !== $source->wagp_edges_hash ||
				GraphLiteralEvidence::inspectModels( $language ) !== $models ) {
				return $this->refuse( 'edge-count-hash-or-model-changed' );
			}
			$until = min( (int)$control, (int)$source->wagp_valid_until, (int)$audit['min_valid_until'] );
			$observation = [
				'wiki' => $this->wiki, 'language' => $language, 'id' => $id,
				'revision' => $revision, 'epoch' => $epoch, 'title' => $source->wagp_title,
				'kind' => (int)$source->wagp_kind, 'contract' => $contract,
				'models' => hash( 'sha256', serialize( $models ) ),
				'edges' => GraphStore::edgeHash( $edges ),
			];
		} finally {
			$factory->commitPrimaryChanges( __METHOD__ );
		}
		// End on a distinct primary autocommit read, as the real reader
		// does. A dirty token, later epoch or expiry invalidates the whole
		// observation. Do not repair or wait for maintenance here.
		$this->diagnostic = [ 'reason' => 'checking-final-fence' ];
		if ( GraphReadReview::configuredContract( $language ) !== $contract ||
			!GraphReadReview::currentEpochMatches( $contract, $epoch, $until ) ) {
			return $this->refuse( 'final-fence-changed-or-expired' );
		}
		$this->diagnostic = [ 'reason' => 'verified' ];
		return $observation;
	}
}
