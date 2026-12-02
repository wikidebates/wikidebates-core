<?php

use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceIndex;
use MediaWiki\MediaWikiServices;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

class RebuildBibliography extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Audit or rebuild the derived bibliography index, without editing any wiki page.' );
		$this->addOption( 'write', 'Populate the index (default: read-only audit).' );
		$this->addOption( 'after', 'Resume after this page ID (default: 0).', false, true );
		$this->addOption( 'limit', 'Maximum number of pages (default: all).', false, true );
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$db = ReferenceIndex::database();
		$write = $this->hasOption( 'write' );
		$after = (int)$this->getOption( 'after', 0 );
		$limit = (int)$this->getOption( 'limit', PHP_INT_MAX );
		if ( $after < 0 || $limit < 1 || ReferenceExtractor::config( $language ) === null ) {
			$this->fatalError( 'Invalid scan arguments or unsupported content language.' );
		}
		if ( $write && !ReferenceIndex::available( $db ) ) {
			$this->fatalError( 'Run MediaWiki update.php for this wiki first.' );
		}

		$scanned = $matched = $references = 0;
		// The scan covers the main namespace. Moved-out/deleted sources are
		// excluded by the API even if a post-commit cleanup was interrupted.
		while ( $scanned < $limit ) {
			$ids = $db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
				->where( [ 'page_namespace' => NS_MAIN, $db->expr( 'page_id', '>', $after ) ] )
				->orderBy( 'page_id' )->limit( min( 100, $limit - $scanned ) )
				->caller( __METHOD__ )->fetchFieldValues();
			if ( !$ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				$count = $write ? ReferenceIndex::refresh( (int)$id, $language ) :
					ReferenceIndex::preview( (int)$id, $language );
				$after = (int)$id;
				$scanned++;
				$matched += $count > 0 ? 1 : 0;
				$references += $count;
			}
			// Keep primary transaction rounds bounded, with no global locks.
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			$this->output( json_encode( [
				'mode' => $write ? 'write' : 'audit', 'pages' => $scanned,
				'pages_with_references' => $matched, 'references' => $references, 'resume_after' => $after,
			] ) . "\n" );
		}
		$this->output( "Complete: $scanned pages, $references source records; resume after $after.\n" );
	}
}

$maintClass = RebuildBibliography::class;
require_once RUN_MAINTENANCE_IF_MAIN;
