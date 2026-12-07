<?php

/** The real parser and SMW store on disposable MediaWiki/SMW installations. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
define( 'WD_FULLSTACK_TEST', true );
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=SemanticMediaWiki' );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Extension\Wikidebates\DebatePortal;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use SMW\Services\ServicesFactory;

$services = MediaWikiServices::getInstance();
$store = ServicesFactory::getInstance()->getStore();
check( $store instanceof \SMW\SQLStore\SQLStore && $store->setup( false ), 'Real SMW SQL store' );
$schema = $GLOBALS;
( new \SMW\SetupFile )->loadSchema( $schema );
\SMW\Globals::replace( $schema );
check( \SMW\Site::isReady(), 'SMW ready in isolated database' );
$fsUser = User::newSystemUser( 'WD portal test', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );

$filters = DebatePortal::filters( [ 'progress' => 'constructed', 'section' => 'politics' ], $language );
[ $base, $constructed, $politics ] = $filters['categories'];
$property = $language === 'fr' ? 'Sujet de débat' : 'Debate topic';
$health = DebatePortal::filters( [ 'section' => 'health' ], $language )['categories'][1];
$economy = $language === 'fr' ? 'Économie' : 'Economy';
$draft = DebatePortal::filters( [ 'progress' => 'draft' ], $language )['categories'][1];
$category = static fn ( string $name ): string => '[[Category:' . $name . ']]';
$annotation = static fn ( string $topic ): string => '{{#set:' . $property . '=' . $topic . '}}';
$topicA = $language === 'fr' ? 'Éthique & société' : 'Ethics & society';
$topicB = 'Science';
$topicC = $language === 'fr' ? 'Ecole' : 'Education';
$nativeSource = static fn ( string $topic ): string =>
	'{{#debate:render|lang=' . $language . '|topic=' . $topic . '}}';
fsSave( ( $language === 'fr' ? 'Attribut:' : 'Property:' ) . $property,
	$language === 'fr' ? '[[A le type::Texte]]' : '[[Has type::Text]]' );
fsFlush();
fsSave( 'WD Portal Alpha', $nativeSource( $topicB ) . $category( $politics ) . $category( $constructed ) );
fsSave( 'WD Portal Beta', $nativeSource( $topicA ) . $category( $health ) . $category( $economy ) . $category( $draft ) );
fsSave( 'WD Portal Gamma', $nativeSource( $topicA ) . $category( $politics ) . $category( $constructed ) );
fsSave( 'WD Portal Delta', $nativeSource( $topicC ) );
fsSave( 'WD Portal Without topic', $nativeSource( '' ) );
fsSave( 'WD Portal Not a debate', $category( $politics ) . $category( $constructed ) . $annotation( $topicA ) );
fsFlush();
$store->clear();

$render = static function ( string $params ) use ( $services ): string {
	return $services->getParserFactory()->create()->parse(
		'{{#debateportal:' . $params . '}}',
		Title::newFromText( 'WD Portal output' ),
		ParserOptions::newFromAnon()
	)->getText();
};
$links = static function ( string $html ): array {
	$doc = new DOMDocument();
	$doc->loadHTML( '<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
	$xpath = new DOMXPath( $doc );
	$result = [];
	foreach ( $xpath->query( '//div[@class="wk-debate-portal"]//li/span[@class="hover-map"]/a' ) as $link ) {
		$result[] = $link->textContent;
	}
	return $result;
};
$all = $render( '' );
same( [ 'WD Portal Delta', 'WD Portal Beta', 'WD Portal Gamma', 'WD Portal Alpha', 'WD Portal Without topic' ],
	$links( $all ), 'Public debates sorted by topic then title, including missing topic' );
check( str_contains( $all, $language === 'fr' ? '5 débats' : '5 debates' ), 'Localized plural count' );
check( str_contains( $all, '&amp;' ), 'Topic is safely escaped in HTML' );
$doc = new DOMDocument();
$doc->loadHTML( '<meta charset="UTF-8">' . $all, LIBXML_NOERROR | LIBXML_NOWARNING );
$xpath = new DOMXPath( $doc );
$items = $xpath->query( '//div[@class="wk-debate-portal"]//li' );
same( 5, $items->length, 'One list item per debate' );
$headings = $xpath->query( '//div[@class="wk-debate-portal-group"]/h3' );
$labels = [];
foreach ( $headings as $heading ) {
	$labels[] = $heading->textContent;
}
same( [ 'E', 'S', $language === 'fr' ? 'Débats sans sujet renseigné' : 'Debates with no topic specified' ], $labels, 'Localized alphabetic headings' );
same( 3, $xpath->query( '//div[@class="wk-debate-portal-group"][1]/ul/li' )->length,
	'Accented and unaccented topics share the same group' );
same( $topicA . ( $language === 'fr' ? "\u{00A0}: " : ': ' ) . 'WD Portal Beta',
	$items->item( 1 )->textContent, 'Original topic and linked title with localized colon spacing' );
$topics = $xpath->query( '//div[@class="wk-debate-portal"]//li/span[@class="wk-debate-portal-topic"]' );
same( 4, $topics->length, 'Only nonempty topics have a label' );
same( $language === 'fr' ? 'Sujet' : 'Topic', $topics->item( 0 )->getAttribute( 'title' ), 'Localized topic label' );
same( $topicA, $topics->item( 1 )->textContent, 'Stored topic text is not translated or prefixed' );
same( 0, $xpath->query( '//div[@class="wk-debate-portal"]//li/strong' )->length, 'No added bold topic' );
same( 'WD Portal Without topic', $items->item( 4 )->textContent, 'No orphan separator for missing topic' );
same( [ 'WD Portal Beta' ], $links( $render( '|section=Économie' ) ), 'Owner-confirmed economy category' );
same( [ 'WD Portal Gamma', 'WD Portal Alpha' ],
	$links( $render( '|progress=constructed|section=politics' ) ), 'Combined progress and section filter' );
same( [ 'WD Portal Beta', 'WD Portal Gamma' ], $links( $render( '|topic=' . $topicA ) ), 'Literal topic filter' );
$one = $render( '|avancement=Ébauches de débats|rubrique=Santé' );
same( [ 'WD Portal Beta' ], $links( $one ), 'Legacy filter names and translated category values' );
check( str_contains( $one, $language === 'fr' ? '1 débat' : '1 debate' ), 'Localized singular count' );
$none = $render( '|topic=not present' );
same( [], $links( $none ), 'Empty filter result' );
check( str_contains( $none, $language === 'fr' ? 'Aucun débat trouvé.' : 'No debates found.' ), 'Localized empty result' );
$invalid = $render( '|section=+' );
check( str_contains( $invalid, 'class="error"' ), 'Reject SMW wildcard category syntax' );
echo "OK: native debate portal through the real parser and SMW store ($language)\n";


// The real parser and the historical SMW category printer exercise the
// frozen search contract. The production hook is SQL-only; this old
// annotation fixture uses the same isolated historical reference as
// the legacy template/cloud laboratories. Native alias tests run
// separately in metadataIndexMediaWiki.php without SMW.
require __DIR__ . '/fixtures/LegacySearchPortalReference.php';
$reference = \MediaWiki\Extension\Wikidebates\Search\LegacySearchPortalReference::class;
$services->getHookContainer()->register( 'ParserFirstCallInit', [ $reference, 'register' ] );
$reference::register( $services->getParser() );
$names = \MediaWiki\Extension\Wikidebates\Search\SearchCriteria::names( $language );
foreach ( [ $names['keyword'], $names['author'] ] as $searchProperty ) {
	fsSave( ( $language === 'fr' ? 'Attribut:' : 'Property:' ) . $searchProperty,
		$language === 'fr' ? '[[A le type::Texte]]' : '[[Has type::Text]]' );
}
fsFlush();
$searchAnnotations = static function ( array $keywords, string $author ) use ( $names ): string {
	return implode( '', array_map(
		static fn ( string $keyword ): string => '{{#set:' . $names['keyword'] . '=' . $keyword . '}}', $keywords
	) ) . '{{#set:' . $names['author'] . '=' . $author . '}}';
};
$common = $searchAnnotations( [ 'income', 'work' ], 'Ada Lovelace' );
fsSave( 'WD Search A=1', $category( $base ) . $category( $politics ) .
	$searchAnnotations( [ 'equal-title' ], 'Ada Lovelace' ) );
fsSave( 'WD Search Alpha', $category( $base ) . $category( $politics ) . $common );
fsSave( 'WD Search Beta', $category( $base ) . $category( $economy ) . $common );
fsSave( 'WD Search Gamma', $category( $base ) . $category( $politics ) .
	$searchAnnotations( [ 'income' ], 'Ada Lovelace' ) );
fsSave( 'WD Search Argument', $category( $names['arguments'] ) . $category( $economy ) . $common );
fsFlush();
$store->clear();

$searchRender = static function ( string $params ) use ( $services ): string {
	return $services->getParserFactory()->create()->parse(
		'{{#wksearch:' . $params . '}}', Title::newFromText( 'WD Search output' ),
		ParserOptions::newFromAnon()
	)->getText();
};
$searchDom = static function ( string $html ): DOMXPath {
	$doc = new DOMDocument();
	$doc->loadHTML( '<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
	return new DOMXPath( $doc );
};
$searchLinks = static function ( string $html ) use ( $searchDom ): array {
	$result = [];
	foreach ( $searchDom( $html )->query( '//span[@class="hover-map"]/a' ) as $link ) {
		$result[] = $link->textContent;
	}
	return $result;
};
$search = $searchRender( 'advanced|type=' . $base . '|sections=' . $politics . ',' . $economy .
	'|keywords=income,work|authors=Ada Lovelace' );
same( [ 'WD Search Alpha', 'WD Search Beta' ], $searchLinks( $search ),
	'Search section OR, keyword and author AND, using real SMW' );
check( str_contains( $search, '2 pages' ), 'SMW native count is rendered' );
$searchOne = $searchRender( 'advanced|type=' . $names['arguments'] .
	'|keywords=income,work|authors=Ada Lovelace' );
same( [ 'WD Search Argument' ], $searchLinks( $searchOne ), 'Search type restriction' );
check( str_contains( $searchOne, '1 page' ), 'Search singular count' );
$searchNone = $searchRender( 'advanced|type=' . $base . '|keywords=not-present' );
same( [], $searchLinks( $searchNone ), 'Search empty result' );
check( str_contains( $searchNone, $language === 'fr' ? 'Aucun résultat trouvé.' : 'No results found.' ),
	'Search empty result message' );

$bar = $searchDom( $searchRender( 'section-bar' ) );
same( 18, $bar->query( '//div[@class="catlinks"]//li/a' )->length, 'All 18 section links' );
$barLink = null;
foreach ( $bar->query( '//div[@class="catlinks"]//li/a' ) as $link ) {
	if ( $link->textContent === $economy ) {
		$barLink = $link;
	}
}
check( $barLink !== null, 'Localized economy section' );
parse_str( parse_url( $barLink->getAttribute( 'href' ), PHP_URL_QUERY ) ?? '', $barParams );
same( $economy, $barParams[str_replace( ' ', '_', $names['advanced-form'] )][$names['sections-field']] ?? null,
	'Section link preserves the exact legacy Page Forms parameter' );
check( array_key_exists( '_run', $barParams ), 'RunQuery submit marker' );

$tree = $searchDom( $searchRender( 'keyword-tree|type=' . $base . '|keywords=income,work,tax' ) );
$prefixLinks = $tree->query( '//div[@class="barre-arborescence"]/a' );
same( 3, $prefixLinks->length, 'Root and two previous keywords linked; last keyword plain' );
parse_str( parse_url( $prefixLinks->item( 2 )->getAttribute( 'href' ), PHP_URL_QUERY ) ?? '', $treeParams );
same( 'income,work', $treeParams[str_replace( ' ', '_', $names['keyword-form'] )][$names['keywords-field']] ?? null,
	'Breadcrumb link retains the ordered keyword prefix' );
same( [ 'WD Search Alpha' ], $searchLinks( $searchRender( 'result|WD Search Alpha' ) ),
	'Result adapter emits current map-hover hook and a real page link' );
same( [ 'WD Search A=1' ], $searchLinks( $searchRender( 'advanced|type=' . $base . '|keywords=equal-title' ) ),
	'Numbered SMW argument preserves equals signs in titles' );
check( str_contains( $searchRender( 'advanced|type=' . $base . '|keywords=+' ), 'class="error"' ),
	'Search rejects wildcard syntax' );
echo "OK: PHP search navigation and advanced search through real MediaWiki and SMW ($language)\n";

// Native topic persistence and retirement of the redundant SMW write.
$topicProp = \MediaWiki\Extension\DebatePHP\MediaWikiContext::DEBATE_TOPIC_PROPERTY;
$nativeTopic = static function ( string $name ) use ( $services, $topicProp ) {
	$db = $services->getConnectionProvider()->getPrimaryDatabase();
	$title = Title::newFromText( $name );
	$value = $db->newSelectQueryBuilder()->select( 'pp_value' )->from( 'page_props' )
		->join( 'page', null, 'page_id = pp_page' )
		->where( [ 'page_namespace' => $title->getNamespace(), 'page_title' => $title->getDBkey(),
			'pp_propname' => $topicProp ] )->caller( __METHOD__ )->fetchField();
	return $value === false ? null : json_decode( $value, true, 16, JSON_THROW_ON_ERROR );
};
$nativeName = 'WD Native portal projection';
fsSave( $nativeName, $annotation( $topicB ) );
fsFlush();
check( count( fsValues( $nativeName, $property ) ) === 1, 'Old semantic topic is initially stored' );
fsSave( $nativeName, $nativeSource( $topicA ) );
fsFlush();
same( [ 'topic' => $topicA ], $nativeTopic( $nativeName ), 'Native topic persisted with unchanged spelling' );
$store->clear();
$stored = $store->getPropertyValues( \SMW\DataItems\WikiPage::newFromTitle( Title::newFromText( $nativeName ) ),
	\SMW\DataItems\Property::newFromUserLabel( $property ) );
same( [], $stored, 'Ordinary edit retires the old semantic topic without writing a replacement' );
fsSave( $nativeName, $nativeSource( '0' ) );
fsFlush();
same( [ 'topic' => '0' ], $nativeTopic( $nativeName ), 'Native topic updated; zero retained' );
same( [], fsValues( $nativeName, $property ), 'Native topic changes never recreate the retired property' );
fsSave( $nativeName, $nativeSource( '' ) );
fsFlush();
same( [ 'topic' => '' ], $nativeTopic( $nativeName ), 'Missing topic distinct from unindexed page' );
fsSave( $nativeName, $nativeSource( 'A' ) . $nativeSource( 'B' ) );
fsFlush();
same( [ 'ambiguous' => true ], $nativeTopic( $nativeName ), 'Multiple renderers are not silently resolved' );
fsSave( $nativeName, 'No debate renderer' );
fsFlush();
same( null, $nativeTopic( $nativeName ), 'Native property removed when renderer is removed' );
fsSave( 'Template:WD Native portal projection', $nativeSource( $topicA ) );
fsFlush();
same( null, $nativeTopic( 'Template:WD Native portal projection' ), 'No topic index on template pages' );
echo "OK: persisted native debate topic projection ($language)\n";

// Validate native coverage, literal topic filters and independence from obsolete annotations.
$auditCategory = 'WD Native portal audit';
$tag = $category( $auditCategory );
foreach ( [ 'Alpha' => $topicA, 'Zero' => '0', 'Empty' => '' ] as $suffix => $topic ) {
	fsSave( 'WD Audit ' . $suffix, $nativeSource( $topic ) . $tag );
}
fsFlush();
$store->clear();
$audit = static fn (): array => DebatePortal::auditCoverage( [ 'section' => $auditCategory ] );
$good = $audit();
same( 3, $good['native_public'], 'Audit sees three public native members' );
same( 3, $good['complete_projections'], 'Audit reads native topic values for all three' );
check( $good['complete'], 'All native projections are complete: ' . json_encode( $good ) );

$completeFilter = '|section=' . $auditCategory;
same( [ 'WD Audit Zero', 'WD Audit Alpha', 'WD Audit Empty' ], $links( $render( $completeFilter ) ),
	'Complete native portal preserves numeric, literal and missing topics in order' );
same( [ 'WD Audit Alpha' ], $links( $render( $completeFilter . '|topic=' . $topicA ) ), 'Native literal topic filter' );
same( [], $links( $render( $completeFilter . '|topic=missing' ) ), 'Native empty result is not a fallback' );
// Prove that a complete read uses the projection rather than SMW printouts.
// The intentionally divergent store annotation must have no effect on native reads.
fsSave( 'WD Audit Alpha', $nativeSource( $topicA ) . $tag . $annotation( $topicB ) );
fsFlush();
$store->clear();
same( [], $links( $render( $completeFilter . '|topic=' . $topicB ) ), 'Complete native portal ignores obsolete semantic topic annotations' );
check( $audit()['complete'], 'Obsolete semantic annotations do not affect native coverage' );
same( [ 'WD Audit Alpha' ], $links( $render( $completeFilter . '|topic=' . $topicA ) ), 'Native topic remains authoritative' );
fsSave( 'WD Audit Alpha', $nativeSource( $topicA ) . $tag );
fsFlush();
$store->clear();


$topicFilters = [ 'section' => $auditCategory ];
$expectedTopics = [ '0', $topicA ];
sort( $expectedTopics, SORT_STRING );
same( $expectedTopics, DebatePortal::nativeTopicValues( $topicFilters ), 'Distinct nonempty topics preserve literal values' );
same( [ '0' ], DebatePortal::nativeTopicSuggestions( '0', $topicFilters ), 'Numeric zero is a valid suggestion' );
same( [ $topicA ], DebatePortal::nativeTopicSuggestions( mb_strtolower( mb_substr( $topicA, 0, 3 ) ), $topicFilters ),
	'Case-insensitive Unicode prefix returns the original spelling' );
same( [], DebatePortal::nativeTopicSuggestions( '', $topicFilters ), 'No empty-prefix scan' );
same( [], DebatePortal::nativeTopicSuggestions( '%', $topicFilters ), 'No SQL wildcard interpretation' );
same( [ $topicA ], DebatePortal::nativeTopicSuggestions( $language === 'fr' ? 'ETH' : 'ÉTH', $topicFilters ),
	'Accent-independent matching preserves the original topic spelling' );
fsSave( 'WD Audit duplicate', $nativeSource( $topicA ) . $tag );
fsFlush();
same( $expectedTopics, DebatePortal::nativeTopicValues( $topicFilters ), 'Duplicate topics are suggested once' );
fsSave( 'WD Audit duplicate', 'Removed debate renderer' );
fsFlush();


fsSave( 'WD Audit manual', $category( $base ) . $tag . $annotation( $topicB ) );
fsSave( 'WD Audit Zero', $nativeSource( '0' ) . $tag . $annotation( $topicB ) );
fsSave( 'WD Audit ambiguous', $nativeSource( 'A' ) . $nativeSource( 'B' ) . $tag );
fsFlush();
$store->clear();
$bad = $audit();
check( !$bad['complete'], 'Audit refuses incomplete projections' );
same( 1, $bad['issues']['unindexed'], 'A manually annotated page is not a missing topic' );
same( 1, $bad['issues']['ambiguous'], 'Repeated render invocations remain ambiguous' );
$refused = false;
try {
	DebatePortal::nativeTopicSuggestions( 'A', $topicFilters );
} catch ( RuntimeException $e ) {
	$refused = $e->getMessage() === 'Incomplete native debate topic catalogue';
}
check( $refused, 'Missing or ambiguous projections cannot silently truncate the catalogue' );
$incomplete = $render( $completeFilter . '|topic=' . $topicB );
same( [], $links( $incomplete ), 'Incomplete projection must not fall back to obsolete SMW results' );
check( str_contains( $incomplete, 'class="error"' ), 'Incomplete collection returns an explicit error' );
check( str_contains( $incomplete, wfMessage( 'wikidebates-debate-portal-unavailable' )->inLanguage(
	$services->getContentLanguage() )->text() ), 'Unavailable message instead of a partial portal' );
echo "OK: native portal coverage and retired fallback ($language)\n";


// The actual semantic store drops the old section value on the next ordinary
// page update; the native category remains available to search and portals.
$sectionProperty = $language === 'fr' ? 'Rubrique' : 'Section';
$section = $language === 'fr' ? 'Économie' : 'Economy';
$sectionTitle = 'WD Retired section fixture';
fsSave( 'Property:' . $sectionProperty, '[[Has type::Page]]' );
fsFlush();
fsSave( $sectionTitle, '{{#set:' . $sectionProperty . '=' . $section . '}}' . $category( $section ) );
fsFlush();
check( count( fsValues( $sectionTitle, $sectionProperty ) ) === 1, 'Old semantic section is initially stored' );
fsSave( $sectionTitle, '{{#argument:render|lang=' . $language . '|sections=' . $section . '|summary=Section fixture}}' );
fsFlush();
same( [], fsValues( $sectionTitle, $sectionProperty ), 'Ordinary edit removes the obsolete semantic section' );
$sectionPage = Title::newFromText( $sectionTitle );
$sectionPresent = $services->getConnectionProvider()->getPrimaryDatabase()->newSelectQueryBuilder()
	->select( 'cl_from' )->from( 'categorylinks' )
	->where( [ 'cl_from' => $sectionPage->getArticleID(), 'cl_to' => Title::makeTitle( NS_CATEGORY, $section )->getDBkey() ] )
	->caller( __METHOD__ )->fetchField();
same( $sectionPage->getArticleID(), (int)$sectionPresent, 'Native section category still persisted' );
echo "OK: retired semantic section and retained native category ($language)\n";
