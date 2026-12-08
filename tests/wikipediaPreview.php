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
	'ns' => 0, 'title' => 'Été & hiver', 'extract' => "Premier <script> & {{model}}.\n\nSecond paragraphe."
] ) );
same( [ 'title' => 'Été & hiver', 'text' => 'Premier <script> & {{model}}.' ], $preview, 'First paragraph only' );
$html = WikipediaPreview::render( 'fr', $preview );
check( str_contains( $html, '&lt;script&gt; &amp; {{model}}.' ), 'Remote text is escaped, never reparsed' );
check( !str_contains( $html, '<script>' ), 'No raw HTML from upstream' );
check( str_contains( $html, 'https://fr.wikipedia.org/wiki/%C3%89t%C3%A9_%26_hiver' ), 'Attribution links to canonical article' );
check( str_contains( $html, 'CC BY-SA 4.0' ), 'Attribution includes license' );
same( [], WikipediaPreview::decodeResponse( $body( [ 'ns' => 0, 'title' => 'Missing', 'missing' => true ] ) ), 'Missing article' );
same( [], WikipediaPreview::decodeResponse( $body( [ 'ns' => 1, 'title' => 'Talk:Example' ] ) ), 'No nonarticle extract' );
same( [], WikipediaPreview::decodeResponse( $body( [ 'ns' => 0, 'title' => 'Empty', 'extract' => " \n " ] ) ), 'No empty extract' );
same( '', WikipediaPreview::render( 'en', [] ), 'Missing preview renders nothing' );
foreach ( [ 'not json', '{"error":{"code":"maxlag"}}', '{"query":{"pages":[]}}',
	$body( [ 'ns' => 0, 'title' => 'Broken', 'extract' => [] ] ), str_repeat( 'x', 262145 ) ] as $failure ) {
	same( null, WikipediaPreview::decodeResponse( $failure ), 'Upstream failures are not missing articles' );
}
echo "OK: native Wikipedia target, first paragraph, safe markup and failure contract\n";
