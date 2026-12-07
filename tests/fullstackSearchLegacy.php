<?php

/** Exact public FR template sources from the user-supplied 2026-12-02 audit. */
define( 'WD_FULLSTACK_TEST', true );
putenv( 'WD_TEST_LANGUAGE=fr' );
putenv( 'WD_TEST_EXTENSIONS=SemanticMediaWiki,SemanticResultFormats,ParserFunctions,PageForms,Arrays,Variables,Loops' );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';
require __DIR__ . '/fixtures/LegacySearchPortalReference.php';

use MediaWiki\Extension\Wikidebates\Search\TemplateMigration;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use SMW\Services\ServicesFactory;

$sourceBytes = gzdecode( file_get_contents( __DIR__ . '/fixtures/search-template-legacy-fr.json.gz' ) );
same( '254ff5aba0ebb9734dc39e5ac0601ffa33b63bd74418af07c3caf4bff1a6a46c',
	hash( 'sha256', $sourceBytes ), 'Unmodified audited source fixture' );
$sources = json_decode( $sourceBytes, true, 16, JSON_THROW_ON_ERROR );
$manifest = TemplateMigration::manifest()['templates'];
foreach ( $manifest as $name => $expected ) {
	same( $expected['sha256'], hash( 'sha256', $sources[$name] ), 'Audited source of ' . $name );
}
same( 8, count( $sources ), 'Five templates and three legacy helpers' );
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
$fsUser = User::newSystemUser( 'WD legacy search test', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );

foreach ( [ 'Mot-clé', 'Auteur' ] as $property ) {
	fsSave( 'Attribut:' . $property, '[[A le type::Texte]]' );
}
fsSave( 'Catégorie:Rubriques', 'Rubriques' );
fsFlush();
$annotations = static function ( array $keywords, string $author = 'Ada Lovelace' ): string {
	return implode( '', array_map(
		static fn ( string $keyword ): string => '{{#set:Mot-clé=' . $keyword . '}}',
		$keywords
	) ) . '{{#set:Auteur=' . $author . '}}';
};
fsSave( 'WD Économie Alpha', '[[Catégorie:Débats]][[Catégorie:Économie]]' .
	$annotations( [ 'revenu', 'travail', 'éthique' ] ) );
fsSave( 'WD Politique Beta', '[[Catégorie:Débats]][[Catégorie:Politique]]' .
	$annotations( [ 'revenu', 'travail', 'fiscalité' ], 'Grace Hopper' ) );
fsSave( 'WD Économie Gamma', '[[Catégorie:Débats]][[Catégorie:Économie]]' .
	$annotations( [ 'revenu', 'travail' ] ) );
fsSave( 'WD Double Rubrique', '[[Catégorie:Débats]][[Catégorie:Économie]][[Catégorie:Politique]]' .
	$annotations( [ 'revenu', 'travail', 'santé' ] ) );
fsSave( 'WD Autre Débat', '[[Catégorie:Débats]][[Catégorie:Santé]]' . $annotations( [ 'médecine' ] ) );
fsSave( 'WD Argument', '[[Catégorie:Arguments]][[Catégorie:Économie]]' . $annotations( [ 'revenu' ] ) );
foreach ( [ 1, 14, 15, 49, 50 ] as $count ) {
	$tags = [];
	for ( $i = 1; $i <= $count; $i++ ) {
		$tags[] = sprintf( 'test-%02d', $i );
	}
	fsSave( 'WD Legacy Cloud ' . $count, '[[Catégorie:Débats]][[Catégorie:WD Cloud ' . $count . ']]' .
		$annotations( $tags ) );
}
fsFlush();
// Seed dependencies first, and preserve the original source bytes.
foreach ( [ 'Résultat de recherche', 'Mot-clé de nuage', "Nombre de résultats d'une propriété",
	'Barre des rubriques', "Barre d'arborescence des mots-clés", 'Recherche avancée',
	'Recherche par mots-clés', 'Nuage de recherche' ] as $name ) {
	fsSave( 'Modèle:' . $name, $sources[$name] );
}
fsFlush();
$store->clear();

$cases = [
	'section-bar' => '{{Barre des rubriques}}',
	'root-debates' => "{{Barre d'arborescence des mots-clés|type=Débats}}",
	'root-arguments' => "{{Barre d'arborescence des mots-clés|type=Arguments}}",
	'tree-debates' => "{{Barre d'arborescence des mots-clés|type=Débats|mots-clés=revenu,travail,éthique}}",
	'tree-arguments' => "{{Barre d'arborescence des mots-clés|type=Arguments|mots-clés=revenu,travail}}",
	'advanced-none' => '{{Recherche avancée|type=Débats|mots-clés=not-present}}',
	'advanced-one' => '{{Recherche avancée|type=Arguments|mots-clés=revenu}}',
	'advanced-all' => '{{Recherche avancée|type=Débats}}',
	'advanced-or-and' => '{{Recherche avancée|type=Débats|rubriques=Économie,Politique|mots-clés=revenu,travail|auteurs=Ada Lovelace}}',
	'related' => '{{Recherche par mots-clés|type=Débats|mots-clés=revenu|auteurs=Ada Lovelace|barre-rubriques=1}}',
	'related-intersection' => '{{Recherche par mots-clés|type=Débats|rubriques=Économie,Politique|mots-clés=revenu}}',
	'cloud-filtered' => '{{Nuage de recherche|type=Débats|mots-clés=revenu|auteurs=Ada Lovelace}}',
	'cloud-empty' => '{{Nuage de recherche|type=Débats|mots-clés=not-present}}',
];
foreach ( [ 1, 14, 15, 49, 50 ] as $count ) {
	$cases['cloud-' . $count] = '{{Nuage de recherche|type=Débats|rubriques=WD Cloud ' . $count . '}}';
}
// Use the service parser: legacy SRF array format uses the same service
// when it delivers the values to ExtArrays.
$parse = static function ( string $text ) use ( $services ): string {
	return $services->getParser()->parse( $text, Title::newFromText( 'WD Legacy output' ),
		ParserOptions::newFromAnon() )->getText();
};
$norm = static fn ( string $text ): string => trim( preg_replace( '/\s+/u', ' ', $text ) );
$link = static function ( DOMElement $node ) use ( $norm ): array {
	$url = parse_url( $node->getAttribute( 'href' ) );
	parse_str( $url['query'] ?? '', $params );
	ksort( $params );
	$path = str_replace( ' ', '_', rawurldecode( $url['path'] ?? '' ) );
	$path = str_replace( 'Special:', 'Spécial:', $path );
	return [ $norm( $node->textContent ), $path, $params, $node->getAttribute( 'title' ),
		$node->getAttribute( 'target' ) ];
};
// textContent alone concatenates adjacent block nodes, although browsers
// lay them out separately. Compare the actual sequence of text at block
// boundaries, not source indentation and the legacy empty paragraph.
$blockText = static function ( DOMNode $node ) use ( &$blockText ): string {
	if ( $node instanceof DOMText ) {
		return $node->nodeValue;
	}
	$text = '';
	foreach ( $node->childNodes as $child ) {
		$text .= $blockText( $child );
	}
	if ( $node instanceof DOMElement &&
		in_array( $node->tagName, [ 'div', 'p', 'ul', 'ol', 'li', 'br', 'h2', 'h3', 'h4' ], true ) ) {
		return ' ' . $text . ' ';
	}
	return $text;
};
$signature = static function ( string $html ) use ( $norm, $link, $blockText ): array {
	$doc = new DOMDocument();
	$doc->loadHTML( '<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
	$xpath = new DOMXPath( $doc );
	$data = [ 'text' => $norm( $blockText( $xpath->query( '//body' )->item( 0 ) ) ),
		'section_links' => [], 'breadcrumb' => [], 'related' => [], 'results' => [], 'clouds' => [] ];
	foreach ( $xpath->query( '//div[@class="catlinks"]//li/a' ) as $node ) {
		$data['section_links'][] = $link( $node );
	}
	foreach ( $xpath->query( '//div[@class="barre-arborescence"]' ) as $node ) {
		$links = [];
		foreach ( $xpath->query( './/a', $node ) as $a ) {
			$links[] = $link( $a );
		}
		$data['breadcrumb'][] = [ $norm( $node->textContent ), $links ];
	}
	foreach ( $xpath->query( '//div[@style="margin: 1em 0;"]/a' ) as $node ) {
		$data['related'][] = $link( $node );
	}
	foreach ( $xpath->query( '//span[@class="hover-map"]/a|//span[@data-template="Survol de carte des arguments"]//a' ) as $node ) {
		$data['results'][] = $link( $node );
	}
	foreach ( $xpath->query( '//div[contains(concat(" ",normalize-space(@class)," ")," srf-tagcloud-wordcloud ")]' ) as $node ) {
		$container = $xpath->query( './/div[@class="srf-container"]', $node )->item( 0 );
		$tags = [];
		foreach ( $xpath->query( './/li', $node ) as $li ) {
			$a = $xpath->query( './/a', $li )->item( 0 );
			$tags[] = [ $norm( $li->textContent ), $li->getAttribute( 'style' ), $a ? $link( $a ) : null ];
		}
		$data['clouds'][] = [
			$container->getAttribute( 'data-height' ), $container->getAttribute( 'data-width' ), $tags,
		];
	}
	return $data;
};
$before = [];
foreach ( $cases as $name => $text ) {
	$html = $parse( $text );
	$before[$name] = [ 'html' => $html, 'signature' => $signature( $html ) ];
}
// Exactly the same five body replacements that the production planner emits.
foreach ( $manifest as $name => $expected ) {
	// Reproduce the historical migration with the isolated reference,
	// not the production parser hook which is now SQL-only.
	$new = TemplateMigration::replaceBody( $sources[$name], str_replace(
		'{{#wksearch:', '{{#wksearch-reference:', TemplateMigration::adapter( $expected['mode'] ) ) );
	fsSave( 'Modèle:' . $name, $new );
}
fsFlush();
$store->clear();
$report = [];
$differences = [];
foreach ( $cases as $name => $text ) {
	$html = $parse( $text );
	$after = $signature( $html );
	$fields = [];
	foreach ( $after as $key => $value ) {
		if ( $before[$name]['signature'][$key] !== $value ) {
			$fields[] = $key;
		}
	}
	$report[$name] = [
		'wikitext' => $text,
		'differences' => $fields,
		'legacy' => $before[$name],
		'php' => [ 'html' => $html, 'signature' => $after ],
	];
	if ( $fields ) {
		$differences[$name] = $fields;
	}
	echo $name . ': ' . ( $fields ? implode( ', ', $fields ) : 'identical' ) . "\n";
}
if ( $path = getenv( 'WD_SEARCH_LEGACY_OUTPUT' ) ) {
	file_put_contents( $path, json_encode( $report,
		JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n" );
}
same( [], $differences, 'Exact exported legacy templates and PHP wrappers have identical normalized render contracts' );
echo "OK: exact FR legacy render parity in " . count( $cases ) . " scenarios\n";
