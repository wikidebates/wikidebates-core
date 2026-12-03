<?php

use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentCandidates;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

/** Read-only CLI comparison; no HTTP, index writes, or semantic daemon calls. */
class BenchmarkNativeSearchLexical extends Maintenance {
	private const MODES = [ 'completion', 'native', 'relaxed', 'native-debate', 'native-argument',
		'relaxed-debate', 'relaxed-argument' ];

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Compare native CirrusSearch retrieval and category filters in CLI.' );
		$this->addOption( 'input', 'Complete compare_native_titles.py report.', true, true );
		$this->addOption( 'output', 'New private JSON file.', true, true );
	}

	public static function terms( string $query, string $lang ): array {
		$debates = $lang === 'fr' ? 'Débats' : 'Debates';
		$arguments = 'Arguments';
		return [
			'completion' => $query,
			'native' => $query,
			'relaxed' => ArgumentCandidates::searchTerm( $query, $lang, '', true ),
			'native-debate' => $query . ' incategory:"' . $debates . '"',
			'native-argument' => $query . ' incategory:"' . $arguments . '"',
			'relaxed-debate' => ArgumentCandidates::searchTerm( $query, $lang, $debates, true ),
			'relaxed-argument' => ArgumentCandidates::searchTerm( $query, $lang, $arguments, true ),
		];
	}

	private static function classify( MediaWikiServices $services, $anonymous, Title $title, array $config ): ?array {
		if ( $title->getNamespace() !== NS_MAIN || $title->isExternal() || $title->getFragment() !== '' ||
			!$services->getPermissionManager()->userCan( 'read', $anonymous, $title ) ) {
			return null;
		}
		$rev = $services->getRevisionLookup()->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
		if ( !$rev || $rev->getVisibility() !== 0 || $rev->getPageId() <= 0 ) {
			return null;
		}
		$content = $rev->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( $content === null ) {
			return null;
		}
		$type = 'other';
		if ( $content instanceof WikitextContent ) {
			if ( $content->getRedirectTarget() !== null ) {
				$type = 'redirect';
			} else {
				$parsed = TemplateSyntax::parse( $content->getText() );
				if ( $parsed !== null && $parsed['start'] === 0 ) {
					$type = match ( $parsed['name'] ) {
						$config['debateTemplate'] => 'debate',
						$config['argumentTemplate'] => 'argument',
						default => 'other',
					};
				}
			}
		}
		return [ 'page_id' => (int)$rev->getPageId(), 'title' => $title->getText(), 'type' => $type ];
	}

	private static function search( MediaWikiServices $services, $anonymous, array $config,
		string $mode, string $term, array &$classified ): array {
		$start = hrtime( true );
		$row = [ 'status' => 'error', 'items' => [], 'total_hits' => null, 'withheld' => 0 ];
		try {
			if ( $term === '' ) {
				throw new RuntimeException( 'Empty derived query' );
			}
			$engine = $services->getSearchEngineFactory()->create();
			$engine->setNamespaces( [ NS_MAIN ] );
			$engine->setLimitOffset( 10 );
			if ( $mode === 'completion' ) {
				$titles = $engine->extractTitles( $engine->completionSearchWithVariants( $term ) );
			} else {
				$engine->setFeatureData( 'rewrite', false );
				$engine->setFeatureData( 'interwiki', false );
				$engine->setFeatureData( 'snippets', [] );
				$matches = ArgumentCandidates::resultSet( $engine->searchText( $term ) );
				if ( $matches === null ) {
					throw new RuntimeException( 'Search unavailable' );
				}
				$row['total_hits'] = $matches->getTotalHits();
				$row['rewritten'] = $matches->hasRewrittenQuery();
				$titles = $matches->extractTitles();
			}
			$row['search_ms'] = round( ( hrtime( true ) - $start ) / 1e6, 3 );
			foreach ( array_slice( $titles, 0, 10 ) as $title ) {
				if ( !$title instanceof Title ) {
					$row['withheld']++;
					continue;
				}
				$key = $title->getPrefixedDBkey();
				if ( !array_key_exists( $key, $classified ) ) {
					$classified[$key] = self::classify( $services, $anonymous, $title, $config );
				}
				$item = $classified[$key];
				if ( $item === null ) {
					$row['withheld']++;
				} else {
					$row['items'][] = $item;
				}
			}
			$row['status'] = 'ok';
		} catch ( Throwable $e ) {
			$row['error_class'] = get_class( $e );
			$row['items'] = [];
		}
		$row['elapsed_ms'] = round( ( hrtime( true ) - $start ) / 1e6, 3 );
		return $row;
	}

	private static function summary( array $rows ): array {
		$result = [];
		foreach ( self::MODES as $mode ) {
			$group = array_values( array_filter( $rows, static fn ( $r ) => $r['mode'] === $mode ) );
			$good = array_values( array_filter( $group, static fn ( $r ) => $r['status'] === 'ok' ) );
			$times = array_column( $good, 'search_ms' );
			sort( $times, SORT_NUMERIC );
			$types = array_fill_keys( [ 'debate', 'argument', 'redirect', 'other' ], 0 );
			foreach ( $good as $row ) {
				foreach ( $row['items'] as $item ) {
					$types[$item['type']]++;
				}
			}
			$result[$mode] = [ 'n' => count( $group ), 'ok' => count( $good ),
				'empty' => count( array_filter( $good, static fn ( $r ) => !$r['items'] ) ),
				'median_ms' => $times ? $times[(int)ceil( count( $times ) * 0.5 ) - 1] : null,
				'p95_ms' => $times ? $times[(int)ceil( count( $times ) * 0.95 ) - 1] : null,
				'types' => $types, 'withheld' => array_sum( array_column( $good, 'withheld' ) ) ];
		}
		return $result;
	}

	public function execute() {
		umask( 0077 );
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		$site = WikiMap::getCurrentWikiId();
		$config = AutoParentLink::supportedConfig( $lang );
		$output = (string)$this->getOption( 'output' );
		if ( !in_array( $lang, [ 'fr', 'en' ], true ) || $site !== $lang . 'wikidebates' ||
			$config === null || file_exists( $output ) || is_link( $output ) ||
			!$services->getSearchEngineFactory()->create() instanceof \CirrusSearch\CirrusSearch ) {
			$this->fatalError( 'Unexpected wiki, engine or output path.' );
		}
		$input = json_decode( file_get_contents( $this->getOption( 'input' ) ), true, 64, JSON_THROW_ON_ERROR );
		if ( ( $input['complete'] ?? false ) !== true || !is_array( $input['rows'] ?? null ) ) {
			$this->fatalError( 'Expected a complete semantic comparison.' );
		}
		$cases = [];
		foreach ( $input['rows'] as $case ) {
			if ( ( $case['wiki'] ?? null ) !== $lang ) {
				continue;
			}
			$id = $case['id'] ?? null;
			$query = $case['query'] ?? null;
			if ( !is_string( $id ) || isset( $cases[$id] ) || !is_string( $query ) ||
				trim( $query ) === '' || strlen( $query ) > 255 || str_contains( $query, "\0" ) ) {
				$this->fatalError( 'Invalid or duplicate query.' );
			}
			$cases[$id] = [ 'id' => $id, 'query' => $query, 'kind' => $case['kind'] ?? 'unknown' ];
		}
		if ( count( $cases ) !== 32 ) {
			$this->fatalError( 'Expected 32 cases for this wiki.' );
		}
		$anonymous = $services->getUserFactory()->newAnonymous();
		RequestContext::getMain()->setUser( $anonymous );
		$rows = [];
		$classified = [];
		$failures = 0;
		foreach ( array_values( $cases ) as $i => $case ) {
			$terms = self::terms( $case['query'], $lang );
			$shift = $i % count( self::MODES );
			$modes = array_merge( array_slice( self::MODES, $shift ), array_slice( self::MODES, 0, $shift ) );
			foreach ( $modes as $mode ) {
				$row = self::search( $services, $anonymous, $config, $mode, $terms[$mode], $classified );
				$rows[] = $case + [ 'mode' => $mode, 'term' => $terms[$mode] ] + $row;
				$failures = $row['status'] === 'ok' ? 0 : $failures + 1;
				if ( $failures >= 3 ) {
					break 2;
				}
				usleep( 350000 );
			}
		}
		$complete = count( $rows ) === count( $cases ) * count( self::MODES );
		$summary = self::summary( $rows );
		$report = [ 'wiki' => $lang, 'complete' => $complete, 'summary' => $summary, 'rows' => $rows ];
		$json = json_encode( $report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$tmp = tempnam( dirname( $output ), '.native-search-' );
		if ( $tmp === false ) {
			$this->fatalError( 'Cannot create report.' );
		}
		try {
			if ( !chmod( $tmp, 0600 ) || file_put_contents( $tmp, $json ) !== strlen( $json ) || !link( $tmp, $output ) ) {
				$this->fatalError( 'Cannot publish report without overwrite.' );
			}
		} finally {
			unlink( $tmp );
		}
		$this->output( json_encode( [ 'wiki' => $lang, 'complete' => $complete, 'summary' => $summary ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) . "\n" );
		if ( !$complete ) {
			$this->fatalError( 'Stopped after three consecutive search failures. Partial report saved.' );
		}
	}
}

$maintClass = BenchmarkNativeSearchLexical::class;
require_once RUN_MAINTENANCE_IF_MAIN;
