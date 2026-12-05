<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInventory;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

class AuditArgumentGraph extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Inspect cached argument graph candidates (read-only by default; never certifies global coverage).' );
		$this->addOption( 'write', 'Explicitly reconcile already installed experimental graph tables.' );
		$this->addOption( 'after', 'Resume after this page ID (default 0).', false, true );
		$this->addOption( 'through', 'Reuse a previous inventory upper bound for a resumed scan.', false, true );
		$this->addOption( 'limit', 'Maximum number of IDs inspected (default all within the bound).', false, true );
		$this->addOption( 'pause-ms', 'Pause after each batch of at most 100 IDs (default 250).', false, true );
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$db = GraphStore::database();
		$write = $this->hasOption( 'write' );
		$installed = GraphStore::available( $db );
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
			'scanned' => 0, 'edges' => 0, 'status' => [], 'storage_before' => [],
			'write' => [], 'resolutions' => [],
		];
		$header = [
			'language' => $language, 'mode' => $write ? 'write-candidates' : 'audit',
			'installed' => $installed, 'start_after' => $initialAfter, 'through' => $through,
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
				$result = GraphStore::inspectPage( $id, $write );
				$totals['scanned']++;
				$totals['edges'] += $result['edges'];
				foreach ( [ 'status', 'storage_before', 'write' ] as $key ) {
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
