<?php

use MediaWiki\Extension\Wikidebates\InterwikiExtractUsageAudit;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';
require_once dirname( __DIR__ ) . '/src/InterwikiExtractUsageAudit.php';

class AuditInterwikiExtractUsage extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->addDescription( 'Read-only inventory of InterwikiExtracts and obsolete Wikipedia banner/hover references, including stored template links.' );
		$this->addOption( 'batch-size', 'Pages per primary database batch (1-1000; default 200)', false, true );
	}

	public function execute() {
		$batch = (int)$this->getOption( 'batch-size', 200 );
		if ( $batch < 1 || $batch > 1000 ) {
			$this->fatalError( 'Invalid batch size' );
		}
		$services = MediaWikiServices::getInstance();
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$config = $services->getMainConfig();
		$archiveTitle = Title::newFromText( 'Archive:WD audit namespace probe' );
		$archives = $archiveTitle && $archiveTitle->getNamespace() > 0 ? [ $archiveTitle->getNamespace() ] : [];
		$nonincludable = array_map( 'intval', $config->get( 'NonincludableNamespaces' ) );
		$emit = function ( array $row ): void {
			$this->output( json_encode( $row, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR ) . "\n" );
		};
		$emit( [
			'type' => 'environment', 'wiki' => $db->getDBname(),
			'language' => $services->getContentLanguage()->getCode(),
			'interwiki_extracts_loaded' => ExtensionRegistry::getInstance()->isLoaded( 'InterwikiExtracts' ),
			'archive_namespaces' => $archives, 'nonincludable_namespaces' => $nonincludable
		] );
		$summary = InterwikiExtractUsageAudit::scan( $db, $services->getRevisionLookup(),
			$archives, $nonincludable, $emit, $batch );
		$summary['stored_template_dependencies'] = InterwikiExtractUsageAudit::templateDependencies( $db, $emit );
		$emit( $summary );
		if ( !$summary['full_current_scan'] ) {
			$this->fatalError( 'Incomplete or changing inventory; do not remove the extension.' );
		}
	}
}

$maintClass = AuditInterwikiExtractUsage::class;
require_once RUN_MAINTENANCE_IF_MAIN;
