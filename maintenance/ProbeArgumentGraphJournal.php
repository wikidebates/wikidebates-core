<?php

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';
require_once __DIR__ . '/ArgumentGraphJournalProbe.php';

/** Bounded observation only; never launches maintenance or modifies the graph. */
final class ProbeArgumentGraphJournal extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Measure the cost of a read-only journal wakeup hint.' );
		$this->addOption( 'samples', 'Maximum 1–30 observations; stop early on non-idle state', false, true );
		$this->addOption( 'interval-ms', 'Interval 250–5000 milliseconds', false, true );
		$this->requireExtension( 'Wikidebates' );
	}

	public function execute() {
		$samples = filter_var( $this->getOption( 'samples', 1 ), FILTER_VALIDATE_INT,
			[ 'options' => [ 'min_range' => 1, 'max_range' => 30 ] ] );
		$interval = filter_var( $this->getOption( 'interval-ms', 1000 ), FILTER_VALIDATE_INT,
			[ 'options' => [ 'min_range' => 250, 'max_range' => 5000 ] ] );
		if ( $samples === false || $interval === false || ( $samples - 1 ) * $interval > 30000 ) {
			$this->fatalError( 'Invalid bounded sampling interval' );
		}
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		$status = 'unavailable';
		$times = [];
		$started = hrtime( true );
		if ( GraphReadReview::configuredContract( $language ) !== null ) {
			try {
				$db = ArgumentGraphJournalProbe::primary();
				for ( $i = 0; $i < $samples; $i++ ) {
					$begin = hrtime( true );
					$status = ArgumentGraphJournalProbe::observe( $db );
					$times[] = ( hrtime( true ) - $begin ) / 1e6;
					if ( $status !== 'idle' || $i + 1 === $samples ) {
						break;
					}
					usleep( $interval * 1000 );
				}
			} catch ( \Throwable $error ) {
				$status = 'unavailable';
			}
		}
		sort( $times, SORT_NUMERIC );
		$this->output( json_encode( [
			'type' => 'wd-graph-journal-probe', 'language' => $language, 'status' => $status,
			'samples' => count( $times ),
			'min_ms' => $times ? round( $times[0], 3 ) : null,
			'median_ms' => $times ? round( $times[intdiv( count( $times ) - 1, 2 )], 3 ) : null,
			'max_ms' => $times ? round( $times[count( $times ) - 1], 3 ) : null,
			'elapsed_ms' => round( ( hrtime( true ) - $started ) / 1e6, 3 ),
		], JSON_THROW_ON_ERROR ) . "\n" );
	}
}

$maintClass = ProbeArgumentGraphJournal::class;
require_once RUN_MAINTENANCE_IF_MAIN;
