<?php

use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\Maintenance\RetiredSemanticMetadata;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use SMW\MediaWiki\Jobs\UpdateJob;
use SMW\Services\ServicesFactory;
use SMW\SQLStore\SQLStore;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

class CleanRetiredSemanticMetadata extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Read-only inventory or bounded native refresh of pages with six retired semantic annotations.' );
		$this->requireExtension( 'Wikidebates' );
		$this->requireExtension( 'SemanticMediaWiki' );
		$this->addOption( 'apply', 'Perform native semantic refreshes (default is read-only)' );
		$this->addOption( 'limit', 'Maximum current pages to refresh (1-500; default 25)', false, true );
		$this->addOption( 'after', 'Only page IDs greater than this cursor (default 0)', false, true );
	}

	private function emit( array $record ): void {
		$this->output( json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n" );
	}

	public function execute() {
		RetiredSemanticMetadata::assertDisabled();
		$limit = (int)$this->getOption( 'limit', 25 );
		$after = (int)$this->getOption( 'after', 0 );
		if ( $limit < 1 || $limit > 500 || $after < 0 ) {
			$this->fatalError( 'Invalid limit or cursor.' );
		}
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$targets = RetiredSemanticMetadata::targets( $db );
		$before = RetiredSemanticMetadata::inventory( $db, $targets );
		$pages = array_filter( $before['pages'], static fn ( int $id ): bool => $id > $after, ARRAY_FILTER_USE_KEY );
		$batch = array_slice( $pages, 0, $limit, true );
		$this->emit( [
			'type' => 'inventory', 'wiki' => $db->getDBname(), 'apply' => $this->hasOption( 'apply' ),
			'counts' => $before['counts'], 'current_pages' => count( $before['pages'] ),
			'unresolved_subjects' => $before['unresolved_subjects'], 'unresolved_rows' => $before['unresolved_rows'],
			'selected' => count( $batch ), 'after' => $after,
		] );
		if ( !$this->hasOption( 'apply' ) || !$batch ) {
			return;
		}
		$factory = ServicesFactory::getInstance();
		$store = $factory->getStore();
		if ( !$store instanceof SQLStore ) {
			$this->fatalError( 'Expected SMW SQLStore.' );
		}
		$fixed = array_filter( RetiredSemanticMetadata::FIXED,
			static fn ( string $table ): bool => $db->tableExists( $table, __METHOD__ ) );
		RetiredSemanticMetadata::registerStorage( $store, $fixed );
		// Check tables even when old per-subject hashes no longer mention them.
		$services->getHookContainer()->register( 'SMW::Store::BeforeDataUpdateComplete',
			static function ( $store, $data ): void {
				$data->setOption( \SMW\DataModel\SemanticData::OPT_CHECK_REMNANT_ENTITIES, true );
			} );
		foreach ( $batch as $id => $title ) {
			// A move/deletion between inventory and refresh must not cause us
			// to process the wrong page or clear a missing semantic subject.
			if ( $title->getArticleID() !== $id ) {
				$this->fatalError( 'Page identity changed at ID ' . $id );
			}
			$job = $factory->getJobFactory()->newUpdateJob( $title, [ UpdateJob::FORCED_UPDATE => true ] );
			if ( !$job->run() ) {
				$this->fatalError( 'Semantic refresh failed at page ID ' . $id . ': ' . $job->getLastError() );
			}
			DeferredUpdates::doUpdates();
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		}
		$remaining = RetiredSemanticMetadata::inventory( $db, $targets );
		$stillPresent = array_intersect_key( $remaining['pages'], $batch );
		$this->emit( [
			'type' => 'result', 'refreshed' => count( $batch ), 'resume_after' => array_key_last( $batch ),
			'remaining_counts' => $remaining['counts'], 'remaining_current_pages' => count( $remaining['pages'] ),
			'unresolved_subjects' => $remaining['unresolved_subjects'], 'unresolved_rows' => $remaining['unresolved_rows'],
			'selected_still_present' => array_keys( $stillPresent ),
		] );
		if ( $stillPresent ) {
			$this->fatalError( 'Residual values in refreshed pages; do not continue blindly.' );
		}
	}
}

$maintClass = CleanRetiredSemanticMetadata::class;
require_once RUN_MAINTENANCE_IF_MAIN;
