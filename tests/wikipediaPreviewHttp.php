<?php

use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\Psr7\Response;
use MediaWiki\Extension\Wikidebates\WikipediaPreview;
use MediaWiki\Extension\Wikidebates\WikipediaPreviewHttp;

$httpUrl = WikipediaPreview::requestUrl( 'en', 'Example' );
$readHttp = static function ( Response $response ) use ( $httpUrl ): array {
	$handler = new MockHandler( [ $response ] );
	$request = new GuzzleHttpRequest( $httpUrl, [
		'timeout' => 4, 'connectTimeout' => 2, 'followRedirects' => false, 'handler' => $handler
	] );
	$result = WikipediaPreviewHttp::read( $request );
	same( 'gzip', $handler->getLastRequest()->getHeaderLine( 'Accept-Encoding' ), 'Compressed transport requested' );
	same( 'application/json', $handler->getLastRequest()->getHeaderLine( 'Accept' ), 'Only JSON response requested' );
	return $result;
};
$httpBody = '{"query":{"pages":[{"ns":0,"title":"Example","extract":"<p>Text.</p>"}]}}';
same( [ 'body' => $httpBody, 'retry_after' => 0 ],
	$readHttp( new Response( 200, [ 'Content-Type' => 'application/json' ], $httpBody ) ),
	'MediaWiki Guzzle callback reads an ordinary bounded response' );
same( [ 'body' => null, 'retry_after' => 0 ],
	$readHttp( new Response( 200, [ 'Content-Type' => 'application/json' ], str_repeat( 'x', WikipediaPreview::MAX_RESPONSE_BYTES + 1 ) ) ),
	'Oversize transfer never returns partial data' );
same( [ 'body' => null, 'retry_after' => 120 ],
	$readHttp( new Response( 429, [ 'Retry-After' => '120' ], 'Too many requests' ) ),
	'HTTP 429 respects Retry-After' );
same( [ 'body' => null, 'retry_after' => 30 ],
	$readHttp( new Response( 503, [ 'Content-Type' => 'text/plain' ], 'Unavailable' ) ),
	'HTTP 503 without Retry-After uses a brief pause' );
$lag = '{"error":{"code":"maxlag"}}';
same( [ 'body' => $lag, 'retry_after' => 5 ],
	$readHttp( new Response( 200, [ 'Retry-After' => '5' ], $lag ) ),
	'HTTP 200 maxlag is recognized' );
same( 90, WikipediaPreviewHttp::retryDelay( 503, 'Thu, 01 Jan 1970 00:01:40 GMT', '', 10 ),
	'HTTP-date Retry-After parsed as delay' );
same( 0, WikipediaPreviewHttp::retryDelay( 200, '90', $httpBody ),
	'Successful extract never opens cooldown' );
same( 0, WikipediaPreviewHttp::retryDelay( 404, '90', '' ), 'Unrelated HTTP errors do not pause the host' );
same( 30, WikipediaPreviewHttp::retryDelay( 200, null, '{"error":{"code":"ratelimited"}}' ),
	'JSON rate-limit error without Retry-After still pauses' );
echo "OK: real MediaWiki Guzzle bounded transport, compression request and overload semantics\n";
