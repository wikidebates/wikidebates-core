<?php

use MediaWiki\Extension\Wikidebates\WikipediaPreview;

same( 'C++ et 100%', WikipediaPreview::normalizeArticle( ' C++_et_100% ' ), 'Literal Wikipedia title' );
foreach ( [ '', ' ', 'A|B', 'A#B', 'A{{x}}', "A\nB", str_repeat( 'x', 256 ), "\xff" ] as $invalid ) {
	same( null, WikipediaPreview::normalizeArticle( $invalid ), 'Invalid or oversized article is rejected' );
}

foreach ( [ 'fr', 'en' ] as $language ) {
	$url = WikipediaPreview::requestUrl( $language, 'C++ et 100% & action=parse' );
	same( $language . '.wikipedia.org', parse_url( $url, PHP_URL_HOST ), 'Fixed Wikipedia host' );
	parse_str( parse_url( $url, PHP_URL_QUERY ), $query );
	same( 'query', $query['action'], 'Only the extract query action' );
	same( 'C++ et 100% & action=parse', $query['titles'], 'Query parameters cannot be injected' );
	check( !isset( $query['explaintext'] ), 'Archived InterwikiExtracts format=text returns HTML unless plaintext is set' );
	same( '1', $query['exintro'], 'Only the introduction' );
	same( '3', $query['exsentences'], 'Exactly the archived template sentence limit' );
	check( !isset( $query['exchars'] ), 'No competing character limit' );
	same( '1', $query['redirects'], 'Resolve Wikipedia article redirects' );
	same( '60', $query['smaxage'], 'Allow Wikimedia shared GET cache' );
	same( '60', $query['maxage'], 'Bound upstream cache lifetime' );
	same( 'content', $query['uselang'], 'Stable content-language request' );
}

$rejected = false;
try {
	WikipediaPreview::requestUrl( 'other.example', 'Article' );
} catch ( InvalidArgumentException $e ) {
	$rejected = true;
}
check( $rejected, 'An arbitrary host is rejected' );

$body = static fn ( array $page ): string => json_encode( [ 'query' => [ 'pages' => [ $page ] ] ], JSON_THROW_ON_ERROR );
$preview = WikipediaPreview::decodeResponse( $body( [
	'ns' => 0, 'title' => 'Été & hiver',
	'extract' => '<p>Premier &lt;script&gt; &amp; {{model}}. <b>Deuxième</b> phrase.</p>' .
		'<link rel="stylesheet" href="https://example.test/x"><p>Troisième <i>phrase</i>.</p>'
] ) );
same( [ 'title' => 'Été & hiver', 'html' =>
	'<p>Premier &lt;script&gt; &amp; {{model}}. <b>Deuxième</b> phrase.</p><p>Troisième <i>phrase</i>.</p>' ],
	$preview, 'All three sentences, paragraphs and safe emphasis survive' );
$html = WikipediaPreview::render( 'fr', $preview, 'Été & hiver' );
check( str_contains( $html, '&lt;script&gt; &amp; {{model}}.' ), 'Remote text is escaped, never reparsed' );
check( !str_contains( $html, '<script>' ), 'No raw HTML from upstream' );
check( str_contains( $html, 'https://fr.wikipedia.org/wiki/%C3%89t%C3%A9_%26_hiver' ), 'Attribution links to the requested article' );
check( str_contains( $html, '<div class="interwikiextract"><p>Premier' ), 'Archived extract CSS class retained' );
check( str_contains( $html, 'Troisième <i>phrase</i>.</p></div><p>Source : <a class="external text"' ), 'Original source paragraph follows the complete extract' );
check( !str_contains( $html, 'example.test' ), 'TemplateStyles resources removed' );
$hostile = WikipediaPreview::decodeResponse( $body( [
	'ns' => 0, 'title' => 'Hostile',
	'extract' => '<p id="x" style="color:red" onclick="alert(1)">Safe <strong onmouseover="evil()">bold</strong>' .
		'<a href="javascript:evil()"> link</a><script>BAD SCRIPT</script><svg><text>BAD SVG</text></svg>' .
		'<img src="https://evil.test/pixel" onerror="evil()"><iframe>BAD FRAME</iframe></p>'
] ) );
same( '<p>Safe <strong>bold</strong> link</p>', $hostile['html'], 'Only safe markup and literal text are retained' );
same( [], WikipediaPreview::decodeResponse( $body( [ 'ns' => 0, 'title' => 'Empty', 'extract' => '<p>&nbsp;</p>' ] ) ),
	'Whitespace-only HTML is not a preview' );
$alias = WikipediaPreview::render( 'fr', $preview, 'Alias été' );
check( str_contains( $alias, 'https://fr.wikipedia.org/wiki/Alias_%C3%A9t%C3%A9' ), 'Source retains the original link across redirects' );
$english = WikipediaPreview::render( 'en', $preview, 'English article' );
check( str_contains( $english, '<p>Source: <a class="external text" href="https://en.wikipedia.org/wiki/English_article">Wikipedia</a>' ),
	'English source language follows the target wiki' );
foreach ( [
	[ $html, 'Source : Wikipédia', 'https://fr.wikipedia.org/wiki/%C3%89t%C3%A9_%26_hiver' ],
	[ $english, 'Source: Wikipedia', 'https://en.wikipedia.org/wiki/English_article' ]
] as [ $rendered, $sourceText, $articleUrl ] ) {
	$doc = new DOMDocument();
	check( $doc->loadHTML( '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' .
		$rendered . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING ), 'Preview parses' );
	$xpath = new DOMXPath( $doc );
	$footer = $xpath->query( '//div[@class="mw-parser-output"]/p' );
	same( 1, $footer->length, 'Exactly one source paragraph' );
	same( $sourceText, $footer->item( 0 )->textContent, 'Only the original source text' );
	$links = $xpath->query( '//a' );
	same( 1, $links->length, 'Only the article link' );
	same( $articleUrl, $links->item( 0 )->getAttribute( 'href' ), 'Source links to the requested article' );
	check( !$links->item( 0 )->hasAttribute( 'title' ) && !$links->item( 0 )->hasAttribute( 'aria-label' ),
		'No added tooltip or license label' );
	check( !str_contains( $rendered, 'CC BY-SA' ) && !str_contains( $rendered, 'ⓘ' ) &&
		!str_contains( $rendered, 'creativecommons.org' ), 'No extra license message, icon or link' );
}
same( [], WikipediaPreview::decodeResponse( $body( [ 'ns' => 0, 'title' => 'Missing', 'missing' => true ] ) ), 'Missing article' );
same( [], WikipediaPreview::decodeResponse( $body( [ 'ns' => 1, 'title' => 'Talk:Example' ] ) ), 'No nonarticle extract' );
same( [], WikipediaPreview::decodeResponse( $body( [ 'ns' => 0, 'title' => 'Empty', 'extract' => " \n " ] ) ), 'No empty extract' );
same( '', WikipediaPreview::render( 'en', [], 'Missing' ), 'Missing preview renders nothing' );
foreach ( [ 'not json', '{"error":{"code":"maxlag"}}', '{"query":{"pages":[]}}',
	$body( [ 'ns' => 0, 'title' => 'Broken', 'extract' => [] ] ), str_repeat( 'x', 262145 ) ] as $failure ) {
	same( null, WikipediaPreview::decodeResponse( $failure ), 'Upstream failures are not missing articles' );
}
echo "OK: native Wikipedia target, three-sentence rich extract, localized attribution, safe HTML and failure contract\n";
