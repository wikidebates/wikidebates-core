<?php

/** Native portal and topic projections on a disposable MediaWiki installation. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
define( 'WD_FULLSTACK_TEST', true );
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=' );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Extension\Wikidebates\DebatePortal;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

$services = MediaWikiServices::getInstance();
check( !\MediaWiki\Registration\ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ), 'No SMW' );
$fsUser = User::newSystemUser( 'WD portal test', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );

$filters = DebatePortal::filters( [ 'progress' => 'constructed', 'section' => 'politics' ], $language );
[ $base, $constructed, $politics ] = $filters['categories'];
$property = $language === 'fr' ? 'Sujet de débat' : 'Debate topic';
$health = DebatePortal::filters( [ 'section' => 'health' ], $language )['categories'][1];
$economy = $language === 'fr' ? 'Économie' : 'Economy';
$draft = DebatePortal::filters( [ 'progress' => 'draft' ], $language )['categories'][1];
$category = static fn ( string $name ): string => '[[Category:' . $name . ']]';
$annotation = static fn ( string $topic ): string => '<!-- Retired annotation: ' . $topic . ' -->';
$topicA = $language === 'fr' ? 'Éthique & société' : 'Ethics & society';
$topicB = 'Science';
$topicC = $language === 'fr' ? 'Ecole' : 'Education';
$nativeSource = static fn ( string $topic ): string =>
	'{{#debate:render|lang=' . $language . '|topic=' . $topic . '}}';
fsSave( 'WD Portal Alpha', $nativeSource( $topicB ) . $category( $politics ) . $category( $constructed ) );
fsSave( 'WD Portal Beta', $nativeSource( $topicA ) . $category( $health ) . $category( $economy ) . $category( $draft ) );
fsSave( 'WD Portal Gamma', $nativeSource( $topicA ) . $category( $politics ) . $category( $constructed ) );
fsSave( 'WD Portal Delta', $nativeSource( $topicC ) );
fsSave( 'WD Portal Without topic', $nativeSource( '' ) );
fsSave( 'WD Portal Not a debate', $category( $politics ) . $category( $constructed ) . $annotation( $topicA ) );
fsFlush();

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
echo "OK: native debate portal through the real native parser ($language)\n";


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
fsSave( $nativeName, $nativeSource( $topicA ) );
fsFlush();
same( [ 'topic' => $topicA ], $nativeTopic( $nativeName ), 'Native topic persisted with unchanged spelling' );
fsSave( $nativeName, $nativeSource( '0' ) );
fsFlush();
same( [ 'topic' => '0' ], $nativeTopic( $nativeName ), 'Native topic updated; zero retained' );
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
same( [], $links( $render( $completeFilter . '|topic=' . $topicB ) ), 'Complete native portal ignores obsolete semantic topic annotations' );
check( $audit()['complete'], 'Obsolete semantic annotations do not affect native coverage' );
same( [ 'WD Audit Alpha' ], $links( $render( $completeFilter . '|topic=' . $topicA ) ), 'Native topic remains authoritative' );
fsSave( 'WD Audit Alpha', $nativeSource( $topicA ) . $tag );
fsFlush();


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
fsSave( $sectionTitle, $category( $section ) );
fsFlush();
fsSave( $sectionTitle, '{{#argument:render|lang=' . $language . '|sections=' . $section . '|summary=Section fixture}}' );
fsFlush();
$sectionPage = Title::newFromText( $sectionTitle );
$sectionPresent = $services->getConnectionProvider()->getPrimaryDatabase()->newSelectQueryBuilder()
	->select( 'cl_from' )->from( 'categorylinks' )
	->where( [ 'cl_from' => $sectionPage->getArticleID(), 'cl_to' => Title::makeTitle( NS_CATEGORY, $section )->getDBkey() ] )
	->caller( __METHOD__ )->fetchField();
same( $sectionPage->getArticleID(), (int)$sectionPresent, 'Native section category still persisted' );
echo "OK: retained native category ($language)\n";
