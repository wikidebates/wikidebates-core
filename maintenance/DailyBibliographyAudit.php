<?php

use MediaWiki\Extension\Wikidebates\Bibliography\DailyAudit;
use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceIndex;
use MediaWiki\MediaWikiServices;
use MediaWiki\WikiMap\WikiMap;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

class DailyBibliographyAudit extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Read-only bibliography monitoring from the current public autocomplete index.' );
		$this->addOption( 'output', 'New report JSON; must not exist.', true, true );
		$this->addOption( 'previous', 'Immediately preceding daily audit report for this wiki.', false, true );
	}

	public function execute() {
		$output = $this->getOption( 'output' );
		if ( file_exists( $output ) ) {
			throw new RuntimeException( 'Report already exists.' );
		}
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$wiki = WikiMap::getCurrentWikiId();
		$previous = $this->hasOption( 'previous' ) ?
			Reconciliation::readJson( $this->getOption( 'previous' ) ) : null;
		$index = ReferenceIndex::auditRecords();
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$report = DailyAudit::report( $index['references'], $wiki, $language, $previous['data'] ?? null );
		$report['generated_at'] = gmdate( 'c' );
		$report['previous_sha256'] = $previous['sha256'] ?? null;
		$report['statistics'] += $index['statistics'];
		// An empty index may indicate that the initial rebuild is missing.
		// It is not evidence that the actual wiki has no references.
		$report['empty_index_warning'] = !$index['references'];
		Reconciliation::writeJson( $output, $report );
		$this->output( json_encode( $report['statistics'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n" );
		if ( $report['empty_index_warning'] ) {
			$this->output( "WARNING: No current public index rows; verify that the index has been populated.\n" );
		}
	}
}

$maintClass = DailyBibliographyAudit::class;
require_once RUN_MAINTENANCE_IF_MAIN;
