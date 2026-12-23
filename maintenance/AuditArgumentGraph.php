<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCycleAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInventory;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairScope;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSnapshot;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphValidationContext;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSyntaxInventory;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

class AuditArgumentGraph extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Inspect cached argument graph candidates (read-only by default; never certifies global coverage).' );
		$this->addOption( 'parse-missing', 'Opt into a private projection parse if cache-only capture fails; requires explicit --limit <= 500. Other parser hooks may run.' );
		$this->addOption( 'fresh-projection', 'Always use private projection instead of ParserCache. Explicit --limit required (<= 500 for inventory, <= 100000 for --verify-stored). Does not bypass immutable-content caches or certify coverage.' );
		$this->addOption( 'export-candidates', 'Write private public-candidate observations to a NEW absolute JSONL path; explicit --limit <= 100000. No graph tables needed. Contains titles and dependencies.', false, true );
		$this->addOption( 'write', 'Explicitly reconcile already installed experimental graph tables.' );
		$this->addOption( 'verify-capture-contract', 'Compare experimental MariaDB capture and runtime metadata. With --verify-stored also check local immutable input storage; requires --fresh-projection and --literal-evidence; never certifies coverage.' );
		$this->addOption( 'inventory-syntax', 'Read-only lexical inventory of public main and template sources; requires explicit --limit <= 100000. No parsing or graph tables.' );
		$this->addOption( 'verify-model-contract', 'Read-only verification of the six current relation model definitions, without graph tables.' );
		$this->addOption( 'cycle-guard-parity', 'Observe full literal edit-guard parity against one clean reviewed reader epoch. Read-only; no write approval.' );
		$this->addOption( 'cycle-guard-seconds', 'Cycle parity audit time budget (1-3600, default 300).', false, true );
		$this->addOption( 'literal-evidence', 'Compare literal source relation fields independently during --verify-stored.' );
		$this->addOption( 'verify-stored', 'Read-only batch verification of staged evidence, journal stability and structural gaps; no checkpoint.' );
		$this->addOption( 'observe-quarantine', 'Explicit read-only quarantine audit; requires --verify-stored, --fresh-projection, --literal-evidence, --verify-capture-contract and explicit --limit. Never acknowledges journal entries.' );
		$this->addOption( 'pending', 'Plan a bounded dirty batch from the experimental journal; never acknowledge it.' );
		$this->addOption( 'pending-limit', 'Maximum journal identities in a targeted batch (default 100).', false, true );
		$this->addOption( 'after', 'Resume after this page ID (default 0).', false, true );
		$this->addOption( 'through', 'Reuse a previous inventory upper bound for a resumed scan.', false, true );
		$this->addOption( 'limit', 'Maximum number of IDs inspected (default all within the bound).', false, true );
		$this->addOption( 'pause-ms', 'Pause after each batch of at most 100 IDs (default 250).', false, true );
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$quarantine = $this->hasOption( 'observe-quarantine' );
		if ( $quarantine ) {
			foreach ( [ 'verify-stored', 'fresh-projection', 'literal-evidence', 'verify-capture-contract', 'limit' ] as $required ) {
				if ( !$this->hasOption( $required ) ) {
					$this->fatalError( '--observe-quarantine requires --' . $required );
				}
			}
		}
		if ( $this->hasOption( 'cycle-guard-parity' ) ) {
			foreach ( [ 'write', 'parse-missing', 'fresh-projection', 'export-candidates', 'pending', 'pending-limit',
				'verify-stored', 'literal-evidence', 'verify-model-contract', 'verify-capture-contract',
				'inventory-syntax', 'after', 'through', 'pause-ms' ] as $conflict ) {
				if ( $this->hasOption( $conflict ) ) {
					$this->fatalError( '--cycle-guard-parity cannot be combined with --' . $conflict );
				}
			}
			$context = RequestContext::getMain();
			$context->setUser( $services->getUserFactory()->newAnonymous() );
			$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			$commit();
			$result = GraphCycleAudit::run( $context, $this->number( 'limit', 100000 ),
				$this->number( 'cycle-guard-seconds', 300 ), $commit );
			$commit();
			$this->emit( [ 'event' => 'complete', 'mode' => 'cycle-guard-parity' ] + $result );
			return;
		}
		if ( $this->hasOption( 'cycle-guard-seconds' ) ) {
			$this->fatalError( '--cycle-guard-seconds requires --cycle-guard-parity.' );
		}
		if ( $this->hasOption( 'inventory-syntax' ) ) {
			foreach ( [ 'write', 'parse-missing', 'fresh-projection', 'export-candidates', 'pending', 'pending-limit',
				'verify-stored', 'literal-evidence', 'verify-model-contract', 'verify-capture-contract' ] as $conflict ) {
				if ( $this->hasOption( $conflict ) ) {
					$this->fatalError( '--inventory-syntax cannot be combined with --' . $conflict );
				}
			}
			if ( !$this->hasOption( 'limit' ) ) {
				$this->fatalError( '--inventory-syntax requires explicit --limit.' );
			}
			$file = dirname( __DIR__ ) . '/src/ArgumentGraph/GraphSyntaxInventory.php';
			if ( !class_exists( GraphSyntaxInventory::class, false ) ) {
				require_once $file;
			}
			if ( ( new ReflectionClass( GraphSyntaxInventory::class ) )->getFileName() !== realpath( $file ) ) {
				$this->fatalError( 'Syntax inventory cannot mix checkouts.' );
			}
			$runtimeSources = GraphSyntaxInventory::bind();
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			$result = GraphSyntaxInventory::run( $language, $this->number( 'after', 0 ),
				$this->hasOption( 'through' ) ? $this->number( 'through', 0 ) : null,
				$this->number( 'limit', 0 ), $this->number( 'pause-ms', 250 ), function ( array $report ): void {
					$this->emit( [ 'event' => 'progress', 'mode' => 'inventory-syntax' ] + $report );
				} );
			$this->emit( [ 'event' => 'complete', 'mode' => 'inventory-syntax', 'runtime_sources' => $runtimeSources ] + $result );
			return;
		}
		if ( $this->hasOption( 'export-candidates' ) ) {
			foreach ( [ 'write', 'parse-missing', 'pending', 'pending-limit', 'verify-stored',
				'literal-evidence', 'verify-model-contract', 'verify-capture-contract' ] as $conflict ) {
				if ( $this->hasOption( $conflict ) ) {
					$this->fatalError( '--export-candidates cannot be combined with --' . $conflict );
				}
			}
			if ( !$this->hasOption( 'limit' ) ) {
				$this->fatalError( '--export-candidates requires explicit --limit.' );
			}
			// The command may run from a separate checkout with MW_INSTALL_PATH
			// pointing at the installed farm. Never load a different graph
			// implementation silently, or patch the active extension.
			$file = dirname( __DIR__ ) . '/src/ArgumentGraph/GraphSnapshot.php';
			if ( !class_exists( GraphSnapshot::class, false ) ) {
				require_once $file;
			}
			if ( ( new ReflectionClass( GraphSnapshot::class ) )->getFileName() !== realpath( $file ) ) {
				$this->fatalError( 'Graph export cannot mix checkouts.' );
			}
			GraphSnapshot::bindExportCode();
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			$report = GraphSnapshot::export( $this->getOption( 'export-candidates' ), $this->number( 'after', 0 ),
				$this->hasOption( 'through' ) ? $this->number( 'through', 0 ) : null,
				$this->number( 'limit', 0 ), $this->hasOption( 'fresh-projection' ), $this->number( 'pause-ms', 250 ) );
			$this->emit( [ 'event' => 'complete', 'mode' => 'export-candidates' ] + $report );
			return;
		}
		$db = GraphStore::database();
		$context = $this->hasOption( 'verify-capture-contract' );
		if ( $context && !$this->hasOption( 'verify-stored' ) ) {
			foreach ( [ 'write', 'parse-missing', 'fresh-projection', 'pending', 'pending-limit',
				'after', 'through', 'limit', 'verify-stored', 'literal-evidence', 'verify-model-contract' ] as $conflict ) {
				if ( $this->hasOption( $conflict ) ) {
					$this->fatalError( '--verify-capture-contract cannot be combined with --' . $conflict );
				}
			}
			$this->emit( [ 'event' => 'complete', 'mode' => 'verify-capture-contract' ] +
				GraphSqlCapture::inspect( $db ) + [ 'runtime' => GraphValidationContext::runtime() ] );
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			return;
		}
		$literal = $this->hasOption( 'literal-evidence' );
		if ( $literal && !$this->hasOption( 'verify-stored' ) ) {
			$this->fatalError( '--literal-evidence requires --verify-stored.' );
		}
		if ( $this->hasOption( 'verify-model-contract' ) ) {
			foreach ( [ 'write', 'parse-missing', 'fresh-projection', 'pending', 'pending-limit', 'after', 'through', 'limit', 'verify-stored' ] as $conflict ) {
				if ( $this->hasOption( $conflict ) ) {
					$this->fatalError( '--verify-model-contract cannot be combined with --' . $conflict );
				}
			}
			$this->emit( [ 'event' => 'complete', 'mode' => 'verify-model-contract' ] +
				GraphLiteralEvidence::inspectModels( $language ) );
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			return;
		}
		if ( $this->hasOption( 'verify-stored' ) ) {
			foreach ( [ 'write', 'parse-missing', 'pending', 'pending-limit', 'after', 'through' ] as $conflict ) {
				if ( $this->hasOption( $conflict ) ) {
					$this->fatalError( '--verify-stored cannot be combined with --' . $conflict );
				}
			}
			$limit = $this->number( 'limit', 100000 );
			$pause = $this->number( 'pause-ms', 250 );
			$fresh = $this->hasOption( 'fresh-projection' );
			if ( $context && ( !$fresh || !$literal ) ) {
				$this->fatalError( 'Context-bound stored verification requires --fresh-projection and --literal-evidence.' );
			}
			if ( $limit < 1 || $pause > 60000 ||
				( $fresh && ( !$this->hasOption( 'limit' ) || $limit > 100000 ) ) ) {
				$this->fatalError( 'Invalid stored audit bounds; fresh verification requires explicit --limit <= 100000.' );
			}
			// Dedicated read-only maintenance process. No caller-owned writes.
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			$this->emit( [ 'event' => 'start', 'mode' => 'verify-stored', 'language' => $language,
				'fresh_projection' => $fresh, 'verify_capture_contract' => $context, 'observe_quarantine' => $quarantine,
				'limit' => $limit ] );
			// A parse is much more expensive than a stored observation.
			// Keep fresh verification transactions small, with the same
			// epoch spanning the entire scan, not one epoch per chunk.
			$result = GraphStoredAudit::run( $language, $limit, $fresh ? 10 : 100, function ( array $report ) use ( $pause ): void {
				$this->emit( [ 'event' => 'progress' ] + $report );
				if ( $pause > 0 ) {
					usleep( $pause * 1000 );
				}
			}, $literal, $fresh, $context, $quarantine );
			$this->emit( [ 'event' => 'complete', 'mode' => 'verify-stored', 'language' => $language ] + $result );
			return;
		}
		$write = $this->hasOption( 'write' );
		$installed = GraphStore::available( $db );
		$parseMissing = $this->hasOption( 'parse-missing' );
		$freshProjection = $this->hasOption( 'fresh-projection' );
		if ( $parseMissing && $freshProjection ) {
			$this->fatalError( 'Choose either --parse-missing or --fresh-projection.' );
		}
		if ( ( $parseMissing || $freshProjection ) &&
			( !$this->hasOption( 'limit' ) || $this->number( 'limit', 0 ) < 1 || $this->number( 'limit', 0 ) > 500 ) ) {
			$this->fatalError( 'Private projection requires an explicit --limit between 1 and 500.' );
		}
		if ( $this->hasOption( 'pending' ) ) {
			$this->inspectPending( $installed, $write, $language, $parseMissing, $freshProjection );
			return;
		}
		if ( $this->hasOption( 'pending-limit' ) ) {
			$this->fatalError( '--pending-limit requires --pending.' );
		}
		$after = $this->number( 'after', 0 );
		$initialAfter = $after;
		$limit = $this->number( 'limit', PHP_INT_MAX );
		$pause = $this->number( 'pause-ms', 250 );
		$through = $this->hasOption( 'through' ) ? $this->number( 'through', 0 ) :
			GraphInventory::upperBound( $db, $installed );
		if ( $limit < 1 || $pause > 60000 || $after > $through ||
			AutoParentLink::supportedConfig( $language ) === null ) {
			$this->fatalError( 'Invalid bounds or unsupported wiki language.' );
		}
		if ( $write && !$installed ) {
			$this->fatalError( 'Both experimental graph tables must already exist; no schema is created by this command.' );
		}
		$totals = [
			'scanned' => 0, 'edges' => 0, 'status' => [], 'origin' => [], 'storage_before' => [],
			'write' => [], 'resolutions' => [],
		];
		$header = [
			'language' => $language, 'mode' => $write ? 'write-candidates' : 'audit',
			'installed' => $installed, 'start_after' => $initialAfter, 'through' => $through,
			'parse_missing' => $parseMissing, 'fresh_projection' => $freshProjection,
			'authoritative' => false,
		];
		$this->emit( [ 'event' => 'start' ] + $header );
		$exhausted = false;
		while ( $totals['scanned'] < $limit ) {
			$ids = GraphInventory::nextIds( $db, $installed, $after, $through,
				min( 100, $limit - $totals['scanned'] ) );
			if ( !$ids ) {
				$exhausted = true;
				break;
			}
			foreach ( $ids as $id ) {
				$result = GraphStore::inspectPage( $id, $write, $parseMissing, $freshProjection );
				$totals['scanned']++;
				$totals['edges'] += $result['edges'];
				foreach ( [ 'status', 'origin', 'storage_before', 'write' ] as $key ) {
					$value = $result[$key];
					$totals[$key][$value] = ( $totals[$key][$value] ?? 0 ) + 1;
				}
				foreach ( $result['resolutions'] as $key => $count ) {
					$totals['resolutions'][$key] = ( $totals['resolutions'][$key] ?? 0 ) + $count;
				}
				$after = $id;
				if ( $write ) {
					// Never hold a whole batch of source-page locks while staging.
					$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
				}
			}
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			$this->emit( [ 'event' => 'progress', 'resume_after' => $after, 'through' => $through ] + $totals );
			if ( $pause > 0 ) {
				usleep( $pause * 1000 );
			}
		}
		if ( !$exhausted ) {
			$exhausted = GraphInventory::nextIds( $db, $installed, $after, $through, 1 ) === [];
		}
		$this->emit( [
			'event' => 'complete', 'resume_after' => $after, 'exhausted_bound' => $exhausted,
			'current_upper_bound' => GraphInventory::upperBound( $db, $installed ),
			'coverage_certified' => false,
		] + $header + $totals );
	}


	/** Plan and optionally refresh a bounded set without draining the journal. */
	private function inspectPending( bool $installed, bool $write, string $language, bool $parseMissing,
		bool $freshProjection ): void {
		$services = MediaWikiServices::getInstance();
		$db = GraphStore::database();
		$limit = $this->number( 'pending-limit', 100 );
		$sourceLimit = $this->number( 'limit', 100 );
		$pause = $this->number( 'pause-ms', 250 );
		if ( !$installed || !$db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ||
			$limit < 1 || $limit > 500 || $sourceLimit < 1 || $pause > 60000 ||
			$this->hasOption( 'after' ) || $this->hasOption( 'through' ) ||
			AutoParentLink::supportedConfig( $language ) === null ) {
			$this->fatalError( 'Targeted inspection requires all experimental tables and valid bounds; no --after or --through.' );
		}
		$changes = GraphChangeJournal::pending( $db, $limit );
		$plan = GraphRepairScope::plan( $db, $changes );
		// No source lock spans the planning scan. Never use its old snapshot
		// for current-revision checks in the subsequent per-source repairs.
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$header = [
			'language' => $language, 'mode' => $write ? 'targeted-stage' : 'targeted-audit',
			'journal_entries_observed' => count( $changes ), 'scope' => $plan['mode'],
			'parse_missing' => $parseMissing, 'fresh_projection' => $freshProjection,
			'reason' => $plan['reason'], 'planned_sources' => count( $plan['sources'] ),
			'planning_scan' => $plan['scanned'], 'journal_acknowledged' => 0,
			'coverage_certified' => false,
		];
		$this->emit( [ 'event' => 'start' ] + $header );
		if ( $plan['mode'] !== 'targeted' ) {
			$this->emit( [ 'event' => 'complete', 'requires_full_audit' => true, 'processed' => 0 ] + $header );
			return;
		}
		$totals = [ 'processed' => 0, 'status' => [], 'origin' => [], 'write' => [], 'reasons' => [] ];
		foreach ( array_slice( $plan['sources'], 0, $sourceLimit, true ) as $id => $reasons ) {
			$result = GraphStore::inspectPage( $id, $write, $parseMissing, $freshProjection );
			$totals['processed']++;
			foreach ( [ 'status', 'origin', 'write' ] as $key ) {
				$value = $result[$key];
				$totals[$key][$value] = ( $totals[$key][$value] ?? 0 ) + 1;
			}
			foreach ( $reasons as $reason ) {
				$totals['reasons'][$reason] = ( $totals['reasons'][$reason] ?? 0 ) + 1;
			}
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			if ( $totals['processed'] % 100 === 0 ) {
				$this->emit( [ 'event' => 'progress' ] + $header + $totals );
				if ( $pause > 0 ) {
					usleep( $pause * 1000 );
				}
			}
		}
		$this->emit( [
			'event' => 'complete', 'requires_full_audit' => false,
			'truncated_scope' => $totals['processed'] < count( $plan['sources'] ),
		] + $header + $totals );
	}

	private function number( string $name, int $default ): int {
		$value = filter_var( $this->getOption( $name, $default ), FILTER_VALIDATE_INT,
			[ 'options' => [ 'min_range' => 0 ] ] );
		if ( $value === false ) {
			$this->fatalError( 'Invalid integer option: ' . $name );
		}
		return $value;
	}

	private function emit( array $record ): void {
		// Reports contain counts and numeric cursors, never source text or titles.
		$this->output( json_encode( $record, JSON_THROW_ON_ERROR ) . "\n" );
	}
}

$maintClass = AuditArgumentGraph::class;
require_once RUN_MAINTENANCE_IF_MAIN;
