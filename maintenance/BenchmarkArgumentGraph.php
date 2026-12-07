<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSnapshot;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSnapshotBenchmark;
use MediaWiki\MediaWikiServices;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

/** Session-local MariaDB performance trial of previously exported observations. */
class BenchmarkArgumentGraph extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Measure detached graph observations in three uniquely named temporary InnoDB tables. Never install an index.' );
		$this->addOption( 'temporary-only', 'Explicitly accept session-local temporary SQL writes.', true );
		$this->addOption( 'pairs', '1..2000 pairs per stratum (default 500).', false, true );
		$this->addOption( 'pause-ms', 'Pause after import batches and every 25 measured pairs (default 25).', false, true );
		$this->addArg( 'streams', 'Absolute paths to 1..32 ordered observation JSONL streams.', true, true );
	}

	// No shared primary connection, no storage service in execute().
	public function getDbType() {
		return self::DB_NONE;
	}

	public function execute() {
		$paths = $this->getArgs();
		$limit = filter_var( $this->getOption( 'pairs', '500' ), FILTER_VALIDATE_INT,
			[ 'options' => [ 'min_range' => 1, 'max_range' => 2000 ] ] );
		$pause = filter_var( $this->getOption( 'pause-ms', '25' ), FILTER_VALIDATE_INT,
			[ 'options' => [ 'min_range' => 0, 'max_range' => 250 ] ] );
		if ( !$this->hasOption( 'temporary-only' ) || $limit === false || $pause === false ||
			!$paths || count( $paths ) > 32 ) {
			$this->fatalError( 'Explicit temporary-only mode and valid bounds required.' );
		}
		foreach ( $paths as $path ) {
			if ( !is_string( $path ) || !str_starts_with( $path, '/' ) || !is_file( $path ) ) {
				$this->fatalError( 'Expected absolute local stream paths.' );
			}
		}
		try {
			$root = dirname( __DIR__ ) . '/src/ArgumentGraph';
			foreach ( [ 'GraphSnapshot', 'GraphSnapshotBenchmark', 'GraphStore', 'GraphCandidate',
				'GraphInventory', 'RelationRows', 'GraphTraversal', 'GraphChangeJournal' ] as $name ) {
				$file = "$root/$name.php";
				$class = 'MediaWiki\\Extension\\Wikidebates\\ArgumentGraph\\' . $name;
				if ( !class_exists( $class, false ) ) {
					require_once $file;
				}
				if ( ( new ReflectionClass( $class ) )->getFileName() !== realpath( $file ) ) {
					throw new RuntimeException( 'Benchmark cannot mix checkouts' );
				}
			}
			GraphSnapshot::bindExportCode();
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$result = GraphSnapshotBenchmark::temporary( $config, $paths, $limit,
				$config->get( 'LanguageCode' ), $pause );
			$this->output( json_encode( $result, JSON_THROW_ON_ERROR ) . "\n" );
		} catch ( Throwable $e ) {
			// Avoid printing SQL values, paths or connection details from DB
			// exceptions. Do not emit exception text from arbitrary hooks.
			$this->fatalError( 'Benchmark stopped (' . get_class( $e ) . ', code ' . (int)$e->getCode() . ').' );
		}
	}
}

$maintClass = BenchmarkArgumentGraph::class;
require_once RUN_MAINTENANCE_IF_MAIN;
