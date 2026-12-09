<?php

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Wikidebates\Maintenance\ClassificationAuditFields;
use MediaWiki\Maintenance\Maintenance;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';
require_once __DIR__ . '/ClassificationAuditFields.php';

/** Bounded current-public-revision audit, no wiki mutations or cache writes. */
class AuditEditorialClassification extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Find missing literal classification fields in public FR/EN content pages.' );
		$this->addOption( 'after', 'Exclusive page ID cursor; default 0.', false, true );
		$this->addOption( 'through', 'Inclusive upper page ID from the first batch.', false, true );
		$this->addOption( 'limit', 'Maximum scanned pages, 1 to 200; default 50.', false, true );
	}

	private function integerOption( string $name, int $default, int $min, int $max ): int {
		$raw = (string)$this->getOption( $name, $default );
		if ( !preg_match( '/^[0-9]{1,10}$/D', $raw ) || (int)$raw < $min || (int)$raw > $max ) {
			$this->fatalError( 'Invalid --' . $name );
		}
		return (int)$raw;
	}

	public function execute() {
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		if ( !in_array( $lang, [ 'fr', 'en' ], true ) || WikiMap::getCurrentWikiId() !== $lang . 'wikidebates' ) {
			$this->fatalError( 'Only the FR/EN Wikidebates installations are supported.' );
		}
		$sections = array_column( json_decode(
			file_get_contents( dirname( __DIR__ ) . '/resources/debate-portal-sections.json' ),
			true, 512, JSON_THROW_ON_ERROR
		), $lang );
		if ( count( $sections ) !== 18 ) {
			$this->fatalError( 'Unexpected classification vocabulary.' );
		}
		$after = $this->integerOption( 'after', 0, 0, PHP_INT_MAX );
		$limit = $this->integerOption( 'limit', 50, 1, 200 );
		if ( $after > 0 && !$this->hasOption( 'through' ) ) {
			$this->fatalError( '--through is required when resuming.' );
		}
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$maximum = (int)$db->newSelectQueryBuilder()->select( 'page_id' )->from( 'page' )
			->where( [ 'page_namespace' => NS_MAIN ] )->orderBy( 'page_id', 'DESC' )
			->limit( 1 )->caller( __METHOD__ )->fetchField();
		$through = $this->integerOption( 'through', $maximum, 0, PHP_INT_MAX );
		if ( $after > $through ) {
			$this->fatalError( 'Cursor exceeds upper page ID.' );
		}
		$rows = iterator_to_array( $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_title', 'page_latest' ] )->from( 'page' )
			->where( [ 'page_namespace' => NS_MAIN, 'page_is_redirect' => 0 ] )
			->andWhere( [ $db->expr( 'page_id', '>', $after ), $db->expr( 'page_id', '<=', $through ) ] )
			->orderBy( 'page_id' )->limit( $limit + 1 )->caller( __METHOD__ )->fetchResultSet(), false );
		$more = count( $rows ) > $limit;
		if ( $more ) {
			array_pop( $rows );
		}
		$anonymous = $services->getUserFactory()->newAnonymous();
		$permissions = $services->getPermissionManager();
		$lookup = $services->getRevisionLookup();
		$counts = [ 'scanned' => 0, 'not_public' => 0, 'changed' => 0, 'non_wikitext' => 0,
			'not_canonical' => 0, 'present' => 0, 'missing' => 0, 'review' => 0 ];
		$results = [];
		$cursor = $after;
		foreach ( $rows as $row ) {
			$cursor = (int)$row->page_id;
			$counts['scanned']++;
			$title = Title::makeTitle( NS_MAIN, $row->page_title );
			if ( !$permissions->userCan( 'read', $anonymous, $title ) ) {
				$counts['not_public']++;
				continue;
			}
			$revision = $lookup->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
			if ( !$revision || $revision->getVisibility() !== 0 ) {
				$counts['not_public']++;
				continue;
			}
			if ( (int)$revision->getId() !== (int)$row->page_latest || (int)$revision->getPageId() !== $cursor ) {
				$counts['changed']++;
				continue;
			}
			$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
			if ( !$content instanceof WikitextContent || $content->getRedirectTarget() ) {
				$counts['non_wikitext']++;
				continue;
			}
			$observation = ClassificationAuditFields::inspect( $content->getText(), $lang, $sections );
			$counts[str_replace( '-', '_', $observation['status'] )]++;
			if ( in_array( $observation['status'], [ 'missing', 'review' ], true ) ) {
				$results[] = [
					'page_id' => $cursor, 'revision_id' => (int)$revision->getId(), 'title' => $title->getText(),
				] + $observation;
			}
		}
		$this->output( json_encode( [
			'version' => 1, 'wiki' => $lang, 'after' => $after, 'through' => $through,
			'next_after' => $more ? $cursor : null, 'scan_end' => !$more,
			'counts' => $counts, 'pages' => $results,
		], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) . "\n" );
	}
}

$maintClass = AuditEditorialClassification::class;
require_once RUN_MAINTENANCE_IF_MAIN;
