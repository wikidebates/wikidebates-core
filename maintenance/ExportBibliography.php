<?php

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Wikidebates\Bibliography\Reconciliation;
use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';
// Support a separate read-only worktree without deploying the new extension.
foreach ( [
	\MediaWiki\Extension\Wikidebates\TemplateSyntax::class => '/src/TemplateSyntax.php',
	\MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor::class => '/src/Bibliography/ReferenceExtractor.php',
	Reconciliation::class => '/src/Bibliography/Reconciliation.php',
] as $class => $file ) {
	if ( !class_exists( $class, false ) ) {
		require_once dirname( __DIR__ ) . $file;
	}
}

class ExportBibliography extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Read-only export of literal references from current public wikitext, independent of the autocomplete index.' );
		$this->addOption( 'output', 'New JSON file (must not already exist).', true, true );
		$this->addOption( 'limit', 'Maximum number of pages, for sampling only.', false, true );
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$limit = (int)$this->getOption( 'limit', PHP_INT_MAX );
		$output = $this->getOption( 'output' );
		if ( !ReferenceExtractor::config( $language ) || $limit < 1 || file_exists( $output ) ) {
			$this->fatalError( 'Unsupported language, invalid limit or existing output file.' );
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$lookup = $services->getRevisionLookup();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$references = [];
		$stats = [
			'pages_scanned' => 0, 'public_wikitext_pages' => 0, 'pages_with_references' => 0,
			'occurrences' => 0, 'distinct_references' => 0,
			'skipped_pages' => 0, 'skipped' => [],
			'empty_metadata_occurrences' => 0, 'empty_metadata_parameters' => 0,
		];
		$cursor = 0;
		$max = (int)$db->newSelectQueryBuilder()->select( 'MAX(page_id)' )->from( 'page' )
			->where( [ 'page_namespace' => NS_MAIN ] )->caller( __METHOD__ )->fetchField();
		while ( $stats['pages_scanned'] < $limit ) {
			$rows = $db->newSelectQueryBuilder()
				->select( [ 'page_id', 'page_title', 'page_latest' ] )->from( 'page' )
				->where( [ 'page_namespace' => NS_MAIN, 'page_is_redirect' => 0,
					$db->expr( 'page_id', '>', $cursor ), $db->expr( 'page_id', '<=', $max ) ] )
				->orderBy( 'page_id' )->limit( min( 200, $limit - $stats['pages_scanned'] ) )
				->caller( __METHOD__ )->fetchResultSet();
			$batch = 0;
			foreach ( $rows as $row ) {
				$batch++;
				$cursor = (int)$row->page_id;
				$stats['pages_scanned']++;
				$title = Title::makeTitle( NS_MAIN, $row->page_title );
				$rev = $lookup->getRevisionById( (int)$row->page_latest, IDBAccessObject::READ_LATEST );
				if ( !$rev || (int)$rev->getPageId() !== $cursor || $rev->getVisibility() !== 0 ||
					!$permissions->userCan( 'read', $anonymous, $title ) ) {
					$stats['skipped_pages']++;
					continue;
				}
				$content = $rev->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
				if ( !$content instanceof WikitextContent ) {
					$stats['skipped_pages']++;
					continue;
				}
				$stats['public_wikitext_pages']++;
				$scan = ReferenceExtractor::scan( $content->getText(), $language );
				foreach ( $scan['skipped'] as $key => $count ) {
					$stats['skipped'][$key] = ( $stats['skipped'][$key] ?? 0 ) + $count;
				}
				if ( $scan['occurrences'] ) {
					$stats['pages_with_references']++;
					$stats['occurrences'] += count( $scan['occurrences'] );
					foreach ( $scan['occurrences'] as $record ) {
						$empty = count( $record['empty_metadata'] );
						$stats['empty_metadata_occurrences'] += (int)( $empty > 0 );
						$stats['empty_metadata_parameters'] += $empty;
					}
					Reconciliation::addPage( $references, $scan, $cursor, (int)$rev->getId() );
				}
			}
			// Close read transactions between batches; no wiki edits.
			$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
			if ( !$batch ) {
				break;
			}
			$this->output( "Scanned {$stats['pages_scanned']} pages (id $cursor).\n" );
		}
		$stats['distinct_references'] = count( $references );
		Reconciliation::writeJson( $output, [
			'version' => Reconciliation::VERSION, 'wiki' => WikiMap::getCurrentWikiId(), 'language' => $language,
			'exported_at' => gmdate( 'c' ), 'sample' => $this->hasOption( 'limit' ),
			'statistics' => $stats, 'references' => Reconciliation::finish( $references ),
		] );
		$this->output( json_encode( $stats, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n" );
	}
}

$maintClass = ExportBibliography::class;
require_once RUN_MAINTENANCE_IF_MAIN;
