<?php

use MediaWiki\Extension\Wikidebates\Search\MetadataIndex;
use MediaWiki\MediaWikiServices;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

class RebuildMetadata extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Read-only page metadata audit or explicit shadow index refresh; never edits wiki pages.' );
		$this->addOption( 'write', 'Populate the installed shadow index; default is read-only.' );
		$this->addOption( 'after', 'Resume after page ID (default 0).', false, true );
		$this->addOption( 'limit', 'Maximum number of pages.', false, true );
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$db = MetadataIndex::database();
		$write = $this->hasOption( 'write' );
		$after = (int)$this->getOption( 'after', 0 );
		$limit = (int)$this->getOption( 'limit', PHP_INT_MAX );
		if ( $after < 0 || $limit < 1 || !in_array( $language, [ 'fr', 'en' ], true ) ) {
			$this->fatalError( 'Invalid arguments or unsupported wiki language.' );
		}
		if ( $write && !MetadataIndex::available( $db ) ) {
			$this->fatalError( 'Install the metadata index schema first.' );
		}
		$upper = (int)$db->newSelectQueryBuilder()->select( 'MAX(page_id)' )->from( 'page' )
			->where( [ 'page_namespace' => NS_MAIN ] )->caller( __METHOD__ )->fetchField();
		$scanned = 0;
		$counts = [ 'complete' => 0, 'partial' => 0, 'not-canonical' => 0, 'excluded' => 0 ];
		$pairs = array_fill_keys( array_keys( MetadataIndex::FIELDS ), 0 );
		while ( $scanned < $limit && $after < $upper ) {
			$ids = $db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
				->where( [ 'page_namespace' => NS_MAIN, $db->expr( 'page_id', '>', $after ),
					$db->expr( 'page_id', '<=', $upper ) ] )
				->orderBy( 'page_id' )->limit( min( 100, $limit - $scanned ) )
				->caller( __METHOD__ )->fetchFieldValues();
			if ( !$ids ) {
				break;
			}
			foreach ( $ids as $id ) {
				$projection = $write ? MetadataIndex::refresh( (int)$id, $language ) :
					MetadataIndex::preview( (int)$id, $language );
				$counts[$projection['status'] ?? 'excluded']++;
				foreach ( $projection['values'] ?? [] as $field => $values ) {
					$pairs[$field] += count( $values );
				}
				$after = (int)$id;
				$scanned++;
			}
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			if ( $scanned % 2000 === 0 ) {
				$this->output( json_encode( [ 'event' => 'progress', 'pages' => $scanned,
					'resume_after' => $after ], JSON_THROW_ON_ERROR ) . "\n" );
			}
		}
		$this->output( json_encode( [
			'event' => 'complete', 'mode' => $write ? 'write' : 'audit',
			'language' => $language, 'version' => MetadataIndex::VERSION, 'pages' => $scanned,
			'resume_after' => $after, 'upper_page_id' => $upper,
			'status' => $counts, 'pairs' => $pairs,
			'coverage_certified' => false, 'readers_enabled' => false,
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) . "\n" );
	}
}

$maintClass = RebuildMetadata::class;
require_once RUN_MAINTENANCE_IF_MAIN;
