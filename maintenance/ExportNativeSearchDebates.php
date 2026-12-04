<?php

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

/** Experimental public debate corpus; category seed with literal revision validation. */
class ExportNativeSearchDebates extends Maintenance {
	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Export public debate titles and simple topic/keyword fields for an offline benchmark.' );
		$this->addOption( 'output', 'New private JSON file.', true, true );
	}

	private static function metadata( array $parsed, string $lang ): array {
		$fields = $lang === 'fr'
			? [ 'sujet', 'sujet-complet', 'mots-clés' ]
			: [ 'topic', 'complete-topic', 'keywords' ];
		$values = [];
		foreach ( array_slice( $parsed['parts'], 1 ) as $part ) {
			$offset = TemplateSyntax::equalsOffset( $part );
			if ( $offset === null ) {
				continue;
			}
			$key = trim( substr( $part, 0, $offset ) );
			if ( in_array( $key, $fields, true ) ) {
				$values[$key] = trim( substr( $part, $offset + 1 ) );
			}
		}
		// First experiment: only literal text, not template expansion or rendered body.
		$result = [];
		foreach ( $fields as $key ) {
			$value = $values[$key] ?? '';
			if ( $value !== '' && !preg_match( '/[{}\[\]<>]|https?:\/\//iu', $value ) ) {
				$value = preg_replace( '/\s+/u', ' ', $value );
				if ( $value !== null ) {
					$result[] = mb_substr( $value, 0, 400, 'UTF-8' );
				}
			}
		}
		return array_values( array_unique( $result ) );
	}

	public function execute() {
		umask( 0077 );
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		$wiki = WikiMap::getCurrentWikiId();
		$config = AutoParentLink::supportedConfig( $lang );
		$output = (string)$this->getOption( 'output' );
		if ( !in_array( $lang, [ 'fr', 'en' ], true ) || $wiki !== $lang . 'wikidebates' ||
			$config === null || file_exists( $output ) || is_link( $output ) ) {
			$this->fatalError( 'Unexpected wiki or output path.' );
		}
		$category = $lang === 'fr' ? 'Débats' : 'Debates';
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$inventory = $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_title', 'page_latest' ] )
			->from( 'categorylinks' )
			->join( 'page', null, 'page_id = cl_from' )
			->where( [ 'cl_to' => $category, 'page_namespace' => NS_MAIN, 'page_is_redirect' => 0 ] )
			->orderBy( 'page_id' )->limit( 5001 )->caller( __METHOD__ )->fetchResultSet();
		$rows = iterator_to_array( $inventory, false );
		unset( $inventory );
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		if ( !$rows || count( $rows ) > 5000 ) {
			$this->fatalError( 'Empty or unexpectedly large category; review before proceeding.' );
		}
		$anonymous = $services->getUserFactory()->newAnonymous();
		$permissions = $services->getPermissionManager();
		$lookup = $services->getRevisionLookup();
		$pages = [];
		$stats = [ 'category_candidates' => count( $rows ), 'withheld' => 0, 'not_literal_debate' => 0,
			'with_metadata' => 0, 'changed' => 0 ];
		foreach ( $rows as $i => $row ) {
			$title = Title::makeTitle( NS_MAIN, $row->page_title );
			$rev = null;
			if ( $permissions->userCan( 'read', $anonymous, $title ) ) {
				$rev = $lookup->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
			}
			if ( !$rev || $rev->getVisibility() !== 0 ) {
				$stats['withheld']++;
			} elseif ( (int)$rev->getId() !== (int)$row->page_latest ||
				(int)$rev->getPageId() !== (int)$row->page_id ) {
				$stats['changed']++;
			} else {
				$content = $rev->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
				$parsed = $content instanceof WikitextContent && !$content->getRedirectTarget()
					? TemplateSyntax::parse( $content->getText() ) : null;
				if ( $parsed === null || $parsed['start'] !== 0 || $parsed['name'] !== $config['debateTemplate'] ) {
					$stats['not_literal_debate']++;
				} else {
					$metadata = self::metadata( $parsed, $lang );
					$stats['with_metadata'] += (int)(bool)$metadata;
					$pages[] = [ 'page_id' => (int)$row->page_id, 'revision_id' => (int)$row->page_latest,
						'title' => $title->getText(), 'metadata' => $metadata ];
				}
			}
			if ( ( $i + 1 ) % 100 === 0 ) {
				$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
				usleep( 50000 );
			}
		}
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		if ( !$pages ) {
			$this->fatalError( 'No verified debate pages.' );
		}
		$stats['debates'] = count( $pages );
		$json = json_encode( [ 'version' => 1, 'wiki' => $lang, 'stats' => $stats, 'pages' => $pages ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$tmp = tempnam( dirname( $output ), '.debate-corpus-' );
		if ( $tmp === false ) {
			$this->fatalError( 'Cannot create private export.' );
		}
		try {
			if ( !chmod( $tmp, 0600 ) || file_put_contents( $tmp, $json ) !== strlen( $json ) ||
				!link( $tmp, $output ) ) {
				$this->fatalError( 'Cannot publish new export.' );
			}
		} finally {
			unlink( $tmp );
		}
		$this->output( json_encode( [ 'wiki' => $lang ] + $stats, JSON_THROW_ON_ERROR ) . "\n" );
	}
}

$maintClass = ExportNativeSearchDebates::class;
require_once RUN_MAINTENANCE_IF_MAIN;
