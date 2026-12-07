<?php

/** Real MediaWiki 1.43, SMW 7.4.1 and SRF 6.0.2, no Arrays/Loops/Variables. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
define( 'WD_FULLSTACK_TEST', true );
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=SemanticMediaWiki,SemanticResultFormats,PageForms' );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';
require __DIR__ . '/fixtures/LegacySearchPortalReference.php';

use MediaWiki\Extension\Wikidebates\Search\SearchCriteria;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use SMW\Services\ServicesFactory;

$services = MediaWikiServices::getInstance();
$reference = \MediaWiki\Extension\Wikidebates\Search\LegacySearchPortalReference::class;
$services->getHookContainer()->register( 'ParserFirstCallInit', [ $reference, 'register' ] );
$reference::register( $services->getParser() );
$store = ServicesFactory::getInstance()->getStore();
check( $store instanceof \SMW\SQLStore\SQLStore && $store->setup( false ), 'Real SMW SQL store' );
$schema = $GLOBALS;
( new \SMW\SetupFile )->loadSchema( $schema );
\SMW\Globals::replace( $schema );
check( \SMW\Site::isReady(), 'SMW ready' );
check( defined( 'SRF_VERSION' ) && SRF_VERSION === '6.0.2', 'Production SRF version' );
$fsUser = User::newSystemUser( 'WD search test', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );

$names = SearchCriteria::names( $language );
$base = $names['debates'];
$keywordProperty = $names['keyword'];
$authorProperty = $names['author'];
$category = static fn ( string $name ): string => '[[Category:' . $name . ']]';
$annotations = static function ( array $keywords, string $author = 'Ada Lovelace' ) use ( $names ): string {
	return implode( '', array_map(
		static fn ( string $keyword ): string => '{{#set:' . $names['keyword'] . '=' . $keyword . '}}',
		$keywords
	) ) . '{{#set:' . $names['author'] . '=' . $author . '}}';
};
foreach ( [ $keywordProperty, $authorProperty ] as $property ) {
	fsSave( ( $language === 'fr' ? 'Attribut:' : 'Property:' ) . $property,
		$language === 'fr' ? '[[A le type::Texte]]' : '[[Has type::Text]]' );
}
// Reference printer with a plain label. Its output is sufficient to compare
// the actual SRF set of tags and log-weighted sizes, independently of our links.
fsSave( 'Template:WD Search reference tag', '<includeonly>{{{1|}}}</includeonly>' );
fsFlush();

foreach ( [ 0, 1, 14, 15, 49, 50 ] as $count ) {
	$tags = [];
	for ( $i = 1; $i <= $count; $i++ ) {
		$tags[] = sprintf( 'tag-%02d', $i );
	}
	fsSave( 'WD Cloud ' . $count, $category( $base ) . $category( 'WD Cloud section ' . $count ) .
		$annotations( $tags ) );
}
$common = [ 'income', 'work', "liberté d'expression", 'C++', 'R & D', 'E=mc²' ];
fsSave( 'WD Cloud Alpha', $category( $base ) . $category( 'WD Cloud topics' ) .
	$annotations( $common ) );
fsSave( 'WD Cloud Beta', $category( $base ) . $category( 'WD Cloud topics' ) .
	$annotations( [ 'income', 'work', 'tax' ], 'Grace Hopper' ) );
fsSave( 'WD Cloud Gamma', $category( $base ) . $category( 'WD Cloud topics' ) .
	$annotations( [ 'income', 'health' ] ) );
fsSave( 'WD Cloud Delta', $category( $base ) . $category( 'WD Cloud other' ) .
	$annotations( [ 'work', 'health' ] ) );
fsSave( 'WD Cloud Argument', $category( $names['arguments'] ) . $category( 'WD Cloud topics' ) .
	$annotations( [ 'income', 'argument-only' ] ) );
fsFlush();
$store->clear();

$parse = static function ( string $wikitext ) use ( $services ) {
	return $services->getParserFactory()->create()->parse(
		$wikitext, Title::newFromText( 'WD Search cloud output' ), ParserOptions::newFromAnon()
	);
};
$render = static fn ( string $params ) => $parse( '{{#wksearch-reference:' . $params . '}}' );
$dom = static function ( string $html ): DOMXPath {
	$doc = new DOMDocument();
	$doc->loadHTML( '<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
	return new DOMXPath( $doc );
};
$cloudNodes = static fn ( DOMXPath $xpath ) => $xpath->query(
	'//div[contains(concat(" ",normalize-space(@class)," ")," srf-tagcloud-wordcloud ")]'
);
$tagSizes = static function ( DOMXPath $xpath, DOMNode $cloud ): array {
	$tags = [];
	foreach ( $xpath->query( './/li', $cloud ) as $li ) {
		$tags[trim( $li->textContent )] = $li->getAttribute( 'style' );
	}
	ksort( $tags, SORT_STRING );
	return $tags;
};
$prefixOf = static function ( DOMElement $link ) use ( $names ): ?string {
	parse_str( parse_url( $link->getAttribute( 'href' ), PHP_URL_QUERY ) ?? '', $params );
	check( array_key_exists( '_run', $params ), 'Tag link has a RunQuery submit marker' );
	return $params[str_replace( ' ', '_', $names['keyword-form'] )][$names['keywords-field']] ?? null;
};
foreach ( [ 0, 1, 14, 15, 49, 50 ] as $count ) {
	$out = $render( 'cloud|type=' . $base . '|sections=WD Cloud section ' . $count );
	$html = $out->getText();
	check( !str_contains( $html, 'class="error"' ), 'No renderer error at ' . $count . ' tags: ' . $html );
	$xpath = $dom( $html );
	$clouds = $cloudNodes( $xpath );
	same( $count ? 1 : 0, $clouds->length, 'Cloud presence at ' . $count . ' tags' );
	if ( !$count ) {
		continue;
	}
	$cloud = $clouds->item( 0 );
	$container = $xpath->query( './/div[@class="srf-container"]', $cloud )->item( 0 );
	check( $container instanceof DOMElement, 'SRF data container' );
	$expected = $count < 15 ? [ 120, 300, 150, 200 ] :
		( $count < 50 ? [ 300, 600, 110, 200 ] : [ 300, 1000, 110, 200 ] );
	same( (string)$expected[0], $container->getAttribute( 'data-height' ), 'Historical cloud height' );
	same( (string)$expected[1], $container->getAttribute( 'data-width' ), 'Historical cloud width' );
	same( $count, count( $tagSizes( $xpath, $cloud ) ), 'All distinct tags rendered' );
	same( $count, $xpath->query( './/li/a', $cloud )->length, 'Every word has a working link' );
	check( in_array( 'ext.srf.formats.tagcloud', $out->getModules(), true ), 'Native SRF ResourceLoader module' );
	$ref = $parse( '{{#ask:[[Category:' . $base . ']][[Category:WD Cloud section ' . $count .
		']]|?' . $keywordProperty . '|format=tagcloud|mincount=1|link=all|widget=wordcloud' .
		'|template=WD Search reference tag|tagorder=alphabetical|increase=log' .
		'|height=' . $expected[0] . '|width=' . $expected[1] . '|minsize=' . $expected[2] .
		'|maxsize=' . $expected[3] . '}}' )->getText();
	$refDom = $dom( $ref );
	same( $tagSizes( $refDom, $cloudNodes( $refDom )->item( 0 ) ), $tagSizes( $xpath, $cloud ),
		'Identical native SRF labels and weights at threshold ' . $count );
}

$out = $render( 'cloud|type=' . $base . '|sections=WD Cloud topics|keywords=income' );
$xpath = $dom( $out->getText() );
$cloud = $cloudNodes( $xpath )->item( 0 );
check( $cloud instanceof DOMElement, 'Filtered cloud exists: ' . $out->getText() );
$tags = $tagSizes( $xpath, $cloud );
$expected = [ 'C++', 'E=mc²', 'R & D', 'health', "liberté d'expression", 'tax', 'work' ];
sort( $expected, SORT_STRING );
same( $expected, array_keys( $tags ), 'Selected keyword excluded, unrelated category/type absent' );
check( $tags['work'] !== $tags['tax'], 'More frequent tag has a different font size' );
foreach ( $xpath->query( './/li/a', $cloud ) as $link ) {
	same( 'income,' . trim( $link->textContent ), $prefixOf( $link ), 'Literal URL roundtrip' );
}
$reference = $parse( '{{#ask:[[Category:' . $base . ']][[Category:WD Cloud topics]][[' .
	$keywordProperty . '::income]]|?' . $keywordProperty .
	'|format=tagcloud|mincount=1|excludetags=income|link=all|widget=wordcloud|template=WD Search reference tag' .
	'|tagorder=alphabetical|increase=log|height=120|width=300|minsize=150|maxsize=200}}' )->getText();
$refDom = $dom( $reference );
$refTags = $tagSizes( $refDom, $cloudNodes( $refDom )->item( 0 ) );
$ordinaryTags = $tags;
unset( $ordinaryTags['E=mc²'], $refTags[''] );
same( $refTags, $ordinaryTags, 'Native SRF weighting retained with repeated ordinary tags' );

$related = $render( 'keywords|type=' . $base . '|sections=WD Cloud topics|keywords=income|authors=Ada Lovelace' )->getText();
$xpath = $dom( $related );
$links = [];
foreach ( $xpath->query( '//div[@style="margin: 1em 0;"]/a' ) as $link ) {
	$links[] = trim( $link->textContent );
	same( 'income,' . trim( $link->textContent ), $prefixOf( $link ), 'Related link roundtrip' );
}
$relatedExpected = $expected;
sort( $relatedExpected, SORT_LOCALE_STRING );
same( $relatedExpected, $links, 'Related suggestions ignore author and keep the historical locale order' );
check( !str_contains( $related, 'WD Cloud Beta' ), 'The advanced result list still filters by author' );
$noKeywords = $render( 'keywords|type=' . $base . '|sections=WD Cloud topics' )->getText();
same( 0, $dom( $noKeywords )->query( '//div[@style="margin: 1em 0;"]/a' )->length,
	'No related suggestion list when no keyword is selected' );

$two = $parse( '{{#wksearch-reference:cloud|type=' . $base . '|sections=WD Cloud topics|keywords=income}}' .
	"\n\n" . '{{#wksearch-reference:cloud|type=' . $base . '|sections=WD Cloud topics|keywords=work}}' )->getText();
$xpath = $dom( $two );
$clouds = $cloudNodes( $xpath );
same( 2, $clouds->length, 'Two independent clouds in a single parser invocation' );
foreach ( [ 'income', 'work' ] as $index => $selected ) {
	foreach ( $xpath->query( './/li/a', $clouds->item( $index ) ) as $link ) {
		same( $selected . ',' . trim( $link->textContent ), $prefixOf( $link ), 'No leaked cloud context' );
	}
}

$and = $render( 'cloud|type=' . $base . '|sections=WD Cloud topics,WD Cloud other|keywords=income' )->getText();
same( 0, $cloudNodes( $dom( $and ) )->length, 'Historical cloud AND on categories' );
check( str_contains( $and, 'WD Cloud Alpha' ), 'Advanced results preserve OR on categories' );
$author = $render( 'cloud|type=' . $base . '|sections=WD Cloud topics|keywords=income|authors=Ada Lovelace' )->getText();
$xpath = $dom( $author );
check( !isset( $tagSizes( $xpath, $cloudNodes( $xpath )->item( 0 ) )['tax'] ), 'Cloud honors author' );
echo "OK: native SRF 6.0.2 cloud thresholds, weights, links, module, related search and context isolation ($language)\n";
