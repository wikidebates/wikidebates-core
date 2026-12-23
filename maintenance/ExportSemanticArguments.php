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

/** Read-only inventory of literal, public argument pages. No parser or SMW queries. */
class ExportSemanticArguments extends Maintenance {
	private const CACHE_VERSION = 1;

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Export public arguments for the local semantic index.' );
		$this->addOption( 'output', 'New manifest file (must not exist).', true, true );
		$this->addOption( 'cache', 'Optional private classification cache, updated atomically.', false, true );
	}

	private static function readCache( string $path, string $wiki, string $signature ): array {
		if ( $path === '' || !file_exists( $path ) ) {
			return [];
		}
		$data = json_decode( file_get_contents( $path ), true, 16, JSON_THROW_ON_ERROR );
		if ( !is_array( $data ) || ( $data['version'] ?? null ) !== self::CACHE_VERSION ||
			( $data['wiki'] ?? null ) !== $wiki || ( $data['signature'] ?? null ) !== $signature ) {
			return [];
		}
		$rows = $data['rows'] ?? null;
		if ( !is_array( $rows ) ) {
			throw new RuntimeException( 'Invalid classification cache.' );
		}
		foreach ( $rows as $id => $entry ) {
			if ( !is_int( $id ) || $id <= 0 || !is_array( $entry ) || count( $entry ) !== 2 ||
				!is_int( $entry[0] ?? null ) || $entry[0] <= 0 || !is_bool( $entry[1] ?? null ) ) {
				throw new RuntimeException( 'Invalid classification cache row.' );
			}
		}
		return $rows;
	}

	private static function writeJson( string $path, array $value, bool $replace ): void {
		$json = json_encode( $value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$tmp = tempnam( dirname( $path ), '.semantic-' );
		if ( $tmp === false ) {
			throw new RuntimeException( 'Cannot create export file.' );
		}
		try {
			if ( !chmod( $tmp, 0600 ) || file_put_contents( $tmp, $json ) !== strlen( $json ) ) {
				throw new RuntimeException( 'Cannot write complete export.' );
			}
			// A new output must not overwrite an existing file.
			$ok = $replace ? rename( $tmp, $path ) : link( $tmp, $path );
			if ( !$ok ) {
				throw new RuntimeException( 'Cannot publish export.' );
			}
		} finally {
			if ( file_exists( $tmp ) ) {
				unlink( $tmp );
			}
		}
	}

	public function execute() {
		umask( 0077 );
		$start = hrtime( true );
		$services = MediaWikiServices::getInstance();
		$wiki = $services->getContentLanguage()->getCode();
		$config = AutoParentLink::supportedConfig( $wiki );
		$siteId = WikiMap::getCurrentWikiId();
		$expected = [ 'fr' => 'frwikidebates', 'en' => 'enwikidebates' ];
		$output = (string)$this->getOption( 'output' );
		$cache = (string)$this->getOption( 'cache', '' );
		if ( !isset( $expected[$wiki] ) || $siteId !== $expected[$wiki] ||
			$config === null || file_exists( $output ) || is_link( $output ) ||
			( $cache !== '' && $cache === $output ) ) {
			$this->fatalError( 'Unexpected wiki, missing configuration or invalid output.' );
		}
		$templateName = $config['argumentTemplate'];
		// Invalidate classification after a change to the literal template parser.
		$parserFile = ( new ReflectionClass( TemplateSyntax::class ) )->getFileName();
		$signature = hash( 'sha256', $templateName . ':' . hash_file( 'sha256', $parserFile ) );
		$old = self::readCache( $cache, $siteId, $signature );
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$lookup = $services->getRevisionLookup();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		// Take the full page/revision inventory from a single SQL result, without
		// relying on eventual categorylinks or CirrusSearch updates.
		$inventory = $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_title', 'page_latest', 'rev_deleted' ] )
			->from( 'page' )
			->leftJoin( 'revision', null, [ 'rev_id = page_latest', 'rev_page = page_id' ] )
			->where( [ 'page_namespace' => NS_MAIN, 'page_is_redirect' => 0 ] )
			->orderBy( 'page_id' )->caller( __METHOD__ )->fetchResultSet();
		$rows = [];
		foreach ( $inventory as $row ) {
			$rows[] = $row;
		}
		unset( $inventory );
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$pages = [];
		$new = [];
		$stats = [ 'scanned' => 0, 'classified' => 0, 'cache_hits' => 0, 'nonpublic' => 0 ];
		foreach ( $rows as $row ) {
			$id = (int)$row->page_id;
			$revId = (int)$row->page_latest;
			$stats['scanned']++;
			if ( $revId <= 0 || $row->rev_deleted === null ) {
				// Do not interpret an incomplete inventory as page deletion.
				$this->fatalError( 'Missing current revision in inventory; no manifest published.' );
			}
			if ( (int)$row->rev_deleted !== 0 ) {
				$stats['nonpublic']++;
			} else {
				$known = $old[$id] ?? null;
				$cached = $known !== null && $known[0] === $revId;
				if ( $cached && !$known[1] ) {
					$stats['cache_hits']++;
					$new[$id] = $known;
				} else {
					$title = Title::makeTitle( NS_MAIN, $row->page_title );
					if ( !$permissions->userCan( 'read', $anonymous, $title ) ) {
						$stats['nonpublic']++;
					} else {
						if ( $cached ) {
							$stats['cache_hits']++;
							$isArgument = true;
						} else {
							$rev = $lookup->getRevisionById( $revId, IDBAccessObject::READ_LATEST );
							if ( !$rev || (int)$rev->getPageId() !== $id || $rev->getVisibility() !== 0 ) {
								$this->fatalError( 'Revision changed during export; retry without publishing.' );
							}
							$content = $rev->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
							if ( $content === null ) {
								$this->fatalError( 'Current public content unavailable; retry without publishing.' );
							}
							$parsed = $content instanceof WikitextContent && !$content->getRedirectTarget()
								? TemplateSyntax::parse( $content->getText() ) : null;
							$isArgument = $parsed !== null && $parsed['start'] === 0 &&
								$parsed['name'] === $templateName;
							$stats['classified']++;
						}
						$new[$id] = [ $revId, $isArgument ];
						if ( $isArgument ) {
							$pages[] = [ 'page_id' => $id, 'title' => $title->getText() ];
						}
					}
				}
			}
			if ( $stats['scanned'] % 200 === 0 ) {
				$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
				// Limit pressure on the primary during the first classification.
				usleep( 20000 );
			}
		}
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		self::writeJson( $output, [
			'version' => 1, 'wiki' => $wiki, 'count' => count( $pages ),
			'pages' => $pages, 'allow_large_removal' => false,
		], false );
		if ( $cache !== '' ) {
			self::writeJson( $cache, [
				'version' => self::CACHE_VERSION, 'wiki' => $siteId,
				'signature' => $signature, 'rows' => (object)$new,
			], true );
		}
		$this->output( json_encode( $stats + [
			'wiki' => $wiki, 'arguments' => count( $pages ),
			'seconds' => round( ( hrtime( true ) - $start ) / 1e9, 3 ),
		], JSON_THROW_ON_ERROR ) . "\n" );
	}
}

$maintClass = ExportSemanticArguments::class;
require_once RUN_MAINTENANCE_IF_MAIN;
