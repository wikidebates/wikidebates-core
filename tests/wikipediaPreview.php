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
	same( '1', $query['explaintext'], 'Only plaintext requested' );
	same( '1', $query['exintro'], 'Only the introduction' );
	same( '3', $query['exsentences'], 'Exactly the archived template sentence limit' );
	check( !isset( $query['exchars'] ), 'No competing character limit' );
	same( '1', $query['redirects'], 'Resolve Wikipedia article redirects' );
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
	'ns' => 0, 'title' => 'Été & hiver', 'extract' => "Premier <script> & {{model}}. Deuxième phrase.\n\nTroisième phrase."
] ) );
same( [ 'title' => 'Été & hiver', 'text' => "Premier <script> & {{model}}. Deuxième phrase.\n\nTroisième phrase." ],
	$preview, 'All three upstream sentences survive a paragraph boundary' );
$html = WikipediaPreview::render( 'fr', $preview, 'Été & hiver' );
check( str_contains( $html, '&lt;script&gt; &amp; {{model}}.' ), 'Remote text is escaped, never reparsed' );
check( !str_contains( $html, '<script>' ), 'No raw HTML from upstream' );
check( str_contains( $html, 'https://fr.wikipedia.org/wiki/%C3%89t%C3%A9_%26_hiver' ), 'Attribution links to the requested article' );
check( str_contains( $html, '<div class="interwikiextract">Premier' ), 'Archived extract CSS class retained' );
check( str_contains( $html, 'Troisième phrase.</div><p>Source : <a class="external text"' ), 'Original source paragraph follows the complete extract' );
$alias = WikipediaPreview::render( 'fr', $preview, 'Alias été' );
check( str_contains( $alias, 'https://fr.wikipedia.org/wiki/Alias_%C3%A9t%C3%A9' ), 'Source retains the original link across redirects' );
$english = WikipediaPreview::render( 'en', $preview, 'English article' );
check( str_contains( $english, '<p>Source: <a class="external text" href="https://en.wikipedia.org/wiki/English_article">Wikipedia</a>' ),
	'English source language follows the target wiki' );
check( str_contains( $html, 'CC BY-SA 4.0' ), 'Attribution includes license' );
same( [], WikipediaPreview::decodeResponse( $body( [ 'ns' => 0, 'title' => 'Missing', 'missing' => true ] ) ), 'Missing article' );
same( [], WikipediaPreview::decodeResponse( $body( [ 'ns' => 1, 'title' => 'Talk:Example' ] ) ), 'No nonarticle extract' );
same( [], WikipediaPreview::decodeResponse( $body( [ 'ns' => 0, 'title' => 'Empty', 'extract' => " \n " ] ) ), 'No empty extract' );
same( '', WikipediaPreview::render( 'en', [], 'Missing' ), 'Missing preview renders nothing' );
foreach ( [ 'not json', '{"error":{"code":"maxlag"}}', '{"query":{"pages":[]}}',
	$body( [ 'ns' => 0, 'title' => 'Broken', 'extract' => [] ] ), str_repeat( 'x', 262145 ) ] as $failure ) {
	same( null, WikipediaPreview::decodeResponse( $failure ), 'Upstream failures are not missing articles' );
}
echo "OK: native Wikipedia target, three-sentence extract, archival markup, safe HTML and failure contract\n";
