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
$property = $filters['property'];
$health = DebatePortal::filters( [ 'section' => 'health' ], $language )['categories'][1];
$economy = $language === 'fr' ? 'Économie' : 'Economy';
$draft = DebatePortal::filters( [ 'progress' => 'draft' ], $language )['categories'][1];
$category = static fn ( string $name ): string => '[[Category:' . $name . ']]';
$annotation = static fn ( string $topic ): string => '{{#set:' . $property . '=' . $topic . '}}';
$topicA = $language === 'fr' ? 'Éthique & société' : 'Ethics & society';
$topicB = 'Science';
$topicC = $language === 'fr' ? 'Ecole' : 'Education';
fsSave( ( $language === 'fr' ? 'Attribut:' : 'Property:' ) . $property,
	$language === 'fr' ? '[[A le type::Texte]]' : '[[Has type::Text]]' );
fsFlush();
fsSave( 'WD Portal Alpha', $category( $base ) . $category( $politics ) . $category( $constructed ) . $annotation( $topicB ) );
fsSave( 'WD Portal Beta', $category( $base ) . $category( $health ) . $category( $economy ) . $category( $draft ) . $annotation( $topicA ) );
fsSave( 'WD Portal Gamma', $category( $base ) . $category( $politics ) . $category( $constructed ) . $annotation( $topicA ) );
fsSave( 'WD Portal Delta', $category( $base ) . $annotation( $topicC ) );
fsSave( 'WD Portal Without topic', $category( $base ) );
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
