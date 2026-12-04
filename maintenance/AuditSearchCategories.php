<?php

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\Search\PublicSearchPage;
use MediaWiki\Extension\Wikidebates\Search\SearchCategoryLookup;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;

require_once ( getenv( 'MW_INSTALL_PATH' ) ?: dirname( __DIR__, 3 ) ) . '/maintenance/Maintenance.php';

// Audit the exact reference parser from the experiment, never a deployed variant.
foreach ( [
	TemplateSyntax::class => 'src/TemplateSyntax.php',
	PublicSearchPage::class => 'src/Search/PublicSearchPage.php',
	SearchCategoryLookup::class => 'src/Search/SearchCategoryLookup.php',
] as $class => $relative ) {
	$file = dirname( __DIR__ ) . '/' . $relative;
	if ( !class_exists( $class, false ) ) {
		require_once $file;
	}
	if ( realpath( ( new ReflectionClass( $class ) )->getFileName() ) !== realpath( $file ) ) {
		throw new RuntimeException( 'Unexpected audit class path.' );
	}
}

/** Read-only, bounded keyset scan of public nonredirect mainspace pages. */
class AuditSearchCategories extends Maintenance {
	private const MAX_PAGES = 100000;
	private const MAX_EXAMPLES = 5000;

	public function __construct() {
		parent::__construct();
		$this->requireExtension( 'Wikidebates' );
		$this->addDescription( 'Compare current literal page classification with SQL category membership.' );
		$this->addOption( 'output', 'New private JSON report.', true, true );
	}

	public function execute() {
		umask( 0077 );
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		$config = AutoParentLink::supportedConfig( $lang );
		$output = (string)$this->getOption( 'output' );
		if ( !in_array( $lang, [ 'fr', 'en' ], true ) || WikiMap::getCurrentWikiId() !== $lang . 'wikidebates' ||
			!$config || $output === '' || file_exists( $output ) || is_link( $output ) ||
			!is_dir( dirname( $output ) ) ) {
			$this->fatalError( 'Unexpected wiki or output path.' );
		}
		$context = RequestContext::getMain();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$context->setUser( $anonymous );
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$upper = (int)$db->newSelectQueryBuilder()->select( 'MAX(page_id)' )->from( 'page' )
			->where( [ 'page_namespace' => NS_MAIN, 'page_is_redirect' => 0 ] )
			->caller( __METHOD__ )->fetchField();
		$summary = [
			'wiki' => $lang, 'scope' => 'public current wikitext mainspace nonredirects',
			'upper_page_id' => $upper, 'last_page_id' => 0, 'enumerated' => 0,
			'read_rejected' => 0, 'changed' => 0, 'category_unavailable' => 0,
			'compared' => 0, 'matrix' => [], 'category_agrees' => 0,
			'category_fallback_agrees' => 0, 'wrong_single_category' => 0,
			'category_missing_for_typed_page' => 0, 'category_both' => 0,
			'example_count' => 0, 'examples_omitted' => 0, 'complete' => false,
		];
		$examples = [];
		$started = hrtime( true );
		$failure = null;
		try {
			while ( $summary['last_page_id'] < $upper ) {
				$batch = $db->newSelectQueryBuilder()
					->select( [ 'page_id', 'page_title', 'page_latest' ] )->from( 'page' )
					->where( [
						'page_namespace' => NS_MAIN, 'page_is_redirect' => 0,
						$db->expr( 'page_id', '>', $summary['last_page_id'] ),
						$db->expr( 'page_id', '<=', $upper ),
					] )
					->orderBy( 'page_id' )->limit( SearchCategoryLookup::BATCH_SIZE )
					->caller( __METHOD__ )->fetchResultSet();
				$records = $checked = [];
				$seen = 0;
				foreach ( $batch as $page ) {
					if ( $summary['enumerated'] >= self::MAX_PAGES ) {
						throw new RuntimeException( 'Audit page bound reached.' );
					}
					$seen++;
					$summary['enumerated']++;
					$summary['last_page_id'] = (int)$page->page_id;
					$title = Title::makeTitle( NS_MAIN, $page->page_title );
					$record = PublicSearchPage::read( $services, $context, $anonymous, $title, $checked );
					if ( !$record ) {
						$summary['read_rejected']++;
						continue;
					}
					if ( $record['id'] !== (int)$page->page_id || $record['revision'] !== (int)$page->page_latest ||
						$record['title']->getDBkey() !== $page->page_title ||
						$record['content']->getRedirectTarget() !== null ) {
						$summary['changed']++;
						continue;
					}
					$records[] = $record;
				}
				if ( !$seen ) {
					break;
				}
				$categories = SearchCategoryLookup::fetch( $services, $lang, $records );
				foreach ( $records as $record ) {
					$category = $categories[SearchCategoryLookup::key( $record )] ?? 'unavailable';
					if ( $category === 'unavailable' ) {
						$summary['category_unavailable']++;
						continue;
					}
					$reference = PublicSearchPage::classify( $record, $config ) ?? 'other';
					$single = in_array( $category, [ 'debates', 'arguments' ], true );
					$pure = $single ? $category : 'other';
					$fallback = $single ? $category : $reference;
					$summary['compared']++;
					$summary['matrix'][$reference][$category] = ( $summary['matrix'][$reference][$category] ?? 0 ) + 1;
					$summary['category_agrees'] += (int)( $pure === $reference );
					$summary['category_fallback_agrees'] += (int)( $fallback === $reference );
					$wrong = $single && $category !== $reference;
					$missing = $category === 'missing' && $reference !== 'other';
					$both = $category === 'both';
					$summary['wrong_single_category'] += (int)$wrong;
					$summary['category_missing_for_typed_page'] += (int)$missing;
					$summary['category_both'] += (int)$both;
					if ( $wrong || $missing || $both ) {
						if ( count( $examples ) < self::MAX_EXAMPLES ) {
							$examples[] = [
								'page_id' => $record['id'], 'revision_id' => $record['revision'],
								'title' => $record['title']->getText(), 'template_type' => $reference,
								'category_type' => $category, 'category_result' => $pure,
								'fallback_result' => $fallback,
							];
						} else {
							$summary['examples_omitted']++;
						}
					}
				}
				unset( $batch, $records, $checked, $categories );
				if ( $summary['enumerated'] % 1000 === 0 ) {
					$this->output( $lang . ': ' . $summary['enumerated'] . " pages enumerated\n" );
				}
				// Avoid tight loops of primary and content reads on the live wiki.
				usleep( 100000 );
			}
			$summary['complete'] = true;
		} catch ( \Throwable $e ) {
			$failure = get_class( $e );
		}
		$summary['example_count'] = count( $examples );
		$summary['elapsed_seconds'] = ( hrtime( true ) - $started ) / 1e9;
		$summary['failure'] = $failure;
		$json = json_encode( [ 'summary' => $summary, 'examples' => $examples ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES );
		$tmp = tempnam( dirname( $output ), '.category-audit-' );
		if ( $tmp === false ) {
			$this->fatalError( 'Cannot create report.' );
		}
		try {
			if ( !chmod( $tmp, 0600 ) || file_put_contents( $tmp, $json ) !== strlen( $json ) || !link( $tmp, $output ) ) {
				$this->fatalError( 'Cannot publish new report.' );
			}
		} finally {
			unlink( $tmp );
		}
		$this->output( json_encode( $summary, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE ) . "\n" );
		if ( !$summary['complete'] ) {
			$this->fatalError( 'Category audit incomplete; report retained.' );
		}
	}
}

$maintClass = AuditSearchCategories::class;
require_once RUN_MAINTENANCE_IF_MAIN;
