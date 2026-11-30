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
		$apply = $this->hasOption( 'apply' );
		$batch = RetiredSemanticMetadata::selectBatch( $db, $targets, $after, $limit );
		// In apply mode, avoid a full inventory for every bounded batch.
		$before = !$apply || $batch ?
			RetiredSemanticMetadata::inventory( $db, $targets, $apply ? array_keys( $batch ) : null ) : null;
		$this->emit( [
			'type' => 'inventory', 'wiki' => $db->getDBname(), 'apply' => $apply,
			'scope' => $apply ? 'selected-pages' : 'all-subjects',
			'counts' => $before['counts'] ?? null, 'current_pages' => count( $before['pages'] ?? [] ),
			'unresolved_subjects' => $before['unresolved_subjects'] ?? null,
			'unresolved_rows' => $before['unresolved_rows'] ?? null,
			'unresolved_by_reason' => $before['unresolved_by_reason'] ?? [],
			'unresolved_sample' => $before['unresolved_sample'] ?? [],
			'selected' => count( $batch ), 'after' => $after,
			'selected_page_ids' => array_keys( $batch ),
		] );
		if ( !$apply || !$batch ) {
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
			$row = $db->newSelectQueryBuilder()->select( [ 'page_namespace', 'page_title', 'page_is_redirect' ] )
				->from( 'page' )->where( [ 'page_id' => $id ] )->caller( __METHOD__ )->fetchRow();
			if ( !$row || (int)$row->page_namespace !== $title->getNamespace() ||
				$row->page_title !== $title->getDBkey() || (int)$row->page_is_redirect !== 0 ||
				$title->getArticleID() !== $id ) {
				$this->fatalError( 'Page identity changed at ID ' . $id );
			}
			$job = $factory->getJobFactory()->newUpdateJob( $title, [ UpdateJob::FORCED_UPDATE => true ] );
			if ( !$job->run() ) {
				$this->fatalError( 'Semantic refresh failed at page ID ' . $id . ': ' . $job->getLastError() );
			}
			DeferredUpdates::doUpdates();
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		}
		$remaining = RetiredSemanticMetadata::inventory( $db, $targets, array_keys( $batch ) );
		$stillPresent = $remaining['pages'];
		$this->emit( [
			'type' => 'result', 'refreshed' => count( $batch ), 'resume_after' => array_key_last( $batch ),
			'scope' => 'selected-pages', 'remaining_counts' => $remaining['counts'],
			'remaining_current_pages' => count( $remaining['pages'] ),
			'unresolved_subjects' => $remaining['unresolved_subjects'], 'unresolved_rows' => $remaining['unresolved_rows'],
			'unresolved_by_reason' => $remaining['unresolved_by_reason'],
			'unresolved_sample' => $remaining['unresolved_sample'],
			'selected_still_present' => array_keys( $stillPresent ),
		] );
		if ( $stillPresent ) {
			$this->fatalError( 'Residual values in refreshed pages; do not continue blindly.' );
		}
	}
}

$maintClass = CleanRetiredSemanticMetadata::class;
require_once RUN_MAINTENANCE_IF_MAIN;
