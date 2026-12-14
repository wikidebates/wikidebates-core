<?php

use MediaWiki\Extension\Wikidebates\DebatePortal;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\MediaWikiServices;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

final class AuditNativeDebatePortal extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Read-only coverage audit of native debate portal page_props topics.' );
		$this->addOption( 'all-filters', 'Also audit all standard section/progress filters and their intersections.' );
		$this->addOption( 'examples', 'Maximum public title examples per issue (0-100).', false, true );
	}

	public function execute() {
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
			$this->fatalError( 'Only the audited FR and EN portals are supported.' );
		}
		$limit = (int)$this->getOption( 'examples', 20 );
		$filters = [ [] ];
		if ( $this->hasOption( 'all-filters' ) ) {
			foreach ( array_keys( MessageCatalog::json( 'resources/debate-portal-sections.json' ) ) as $section ) {
				$filters[] = [ 'section' => $section ];
			}
			foreach ( [ 'constructed', 'under-construction', 'draft', 'without-progress' ] as $progress ) {
				$filters[] = [ 'progress' => $progress ];
				foreach ( array_keys( MessageCatalog::json( 'resources/debate-portal-sections.json' ) ) as $section ) {
					$filters[] = [ 'progress' => $progress, 'section' => $section ];
				}
			}
		}
		$ok = true;
		foreach ( $filters as $params ) {
			$result = DebatePortal::auditCoverage( $params, $limit );
			$ok = $ok && $result['complete'];
			$this->output( json_encode( [ 'filters' => $params ] + $result,
				JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" );
		}
		$this->output( json_encode( [ 'language' => $language, 'comparisons' => count( $filters ),
			'complete' => $ok ], JSON_THROW_ON_ERROR ) . "\n" );
		return $ok;
	}
}

$maintClass = AuditNativeDebatePortal::class;
require_once RUN_MAINTENANCE_IF_MAIN;
