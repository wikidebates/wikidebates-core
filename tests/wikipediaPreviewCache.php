<?php

use MediaWiki\Extension\Wikidebates\WikipediaPreview;
use MediaWiki\Extension\Wikidebates\WikipediaPreviewCache;
use Wikimedia\ObjectCache\HashBagOStuff;
use Wikimedia\ObjectCache\WANObjectCache;

// Real MediaWiki 1.43 WAN cache, no external traffic and no production services.
$wikiWan = new WANObjectCache( [ 'cache' => new HashBagOStuff() ] );
$wikiTime = microtime( true );
$wikiWan->setMockTime( $wikiTime );
$wikiCache = new WikipediaPreviewCache( $wikiWan );
$wikiCalls = 0;
$wikiMode = 'success';
$wikiFetch = static function ( string $url ) use ( &$wikiCalls, &$wikiMode ) {
	$wikiCalls++;
	parse_str( parse_url( $url, PHP_URL_QUERY ), $query );
	check( $query['exsentences'] === '3' && !isset( $query['explaintext'] ), 'Actual cache transport preserves archived query' );
	if ( $wikiMode === 'failure' ) {
		return [ 'body' => null, 'retry_after' => 0 ];
	}
	$page = [ 'ns' => 0, 'title' => $query['titles'] ];
	$page += $wikiMode === 'missing' ? [ 'missing' => true ] :
		[ 'extract' => '<p><b>Été</b> &amp; winter.<script>NO</script></p>' ];
	return [ 'body' => json_encode( [ 'query' => [ 'pages' => [ $page ] ] ], JSON_THROW_ON_ERROR ), 'retry_after' => 0 ];
};
$first = $wikiCache->get( 'fr', 'C++_100%', $wikiFetch );
same( '<p><b>Été</b> &amp; winter.</p>', $first['html'], 'Cache holds sanitized rich extract' );
same( $first, ( new WikipediaPreviewCache( $wikiWan ) )->get( 'fr', 'C++ 100%', $wikiFetch ),
	'Normalized title shares the persistent cache' );
same( 1, $wikiCalls, 'Two requests, one remote fetch and one HTML sanitization' );
$wikiCache->get( 'en', 'C++ 100%', $wikiFetch );
same( 2, $wikiCalls, 'Target language isolates cache entries' );
$wikiTime += 86390;
same( $first, $wikiCache->get( 'fr', 'C++ 100%', $wikiFetch ), 'Warm cache before one day' );
same( 2, $wikiCalls, 'No refresh before expiry' );
$wikiTime += 20;
$wikiCache->get( 'fr', 'C++ 100%', $wikiFetch );
same( 3, $wikiCalls, 'Fetch after successful entry expires' );

$wikiMode = 'missing';
same( [], $wikiCache->get( 'fr', 'Missing page', $wikiFetch ), 'Missing article' );
same( [], $wikiCache->get( 'fr', 'Missing page', $wikiFetch ), 'Negative cache reused' );
same( 4, $wikiCalls, 'No repeated upstream miss' );
$wikiTime += 301;
$wikiMode = 'success';
check( isset( $wikiCache->get( 'fr', 'Missing page', $wikiFetch )['html'] ), 'Missing article can appear after 5 minutes' );
same( 5, $wikiCalls, 'Negative cache expires' );

$wikiMode = 'failure';
same( [ 'unavailable' => true ], $wikiCache->get( 'en', 'Temporary failure', $wikiFetch ), 'Transport failure distinct from missing' );
same( [ 'unavailable' => true ], $wikiCache->get( 'en', 'Temporary failure', $wikiFetch ), 'Failure briefly cached' );
same( 6, $wikiCalls, 'No repeated upstream failure' );
$wikiTime += 31;
$wikiMode = 'success';
check( isset( $wikiCache->get( 'en', 'Temporary failure', $wikiFetch )['html'] ), 'Transient error cache expires after 30 seconds' );
same( 7, $wikiCalls, 'Failure recovery fetch' );

foreach ( [ 'fr' => 'Source : ', 'en' => 'Source: ' ] as $targetLang => $label ) {
	$sourceHtml = WikipediaPreview::render( $targetLang, $first, 'C++ 100%' );
	check( str_contains( $sourceHtml, '<p>' . $label . '<a class="external text"' ),
		'Registered MediaWiki i18n message used in target language' );
}
// An overlapping request for a cold key must not call the remote transport.
$overlapCalls = 0;
$outer = $wikiCache->get( 'en', 'Concurrent cold key',
	static function ( string $url ) use ( $wikiCache, $wikiFetch, &$overlapCalls ) {
		$busy = $wikiCache->get( 'en', 'Concurrent cold key',
			static function () use ( &$overlapCalls ) {
				$overlapCalls++;
				return [ 'body' => null, 'retry_after' => 0 ];
			} );
		same( [ 'unavailable' => true ], $busy, 'Cold overlap uses the nonpersistent busy fallback' );
		return $wikiFetch( $url );
	} );
check( isset( $outer['html'] ), 'Successful concurrent owner publishes the cache value' );
same( 0, $overlapCalls, 'Only the cold-key owner reaches the transport' );
same( $outer, $wikiCache->get( 'en', 'Concurrent cold key', $wikiFetch ), 'Busy fallback does not poison cache' );
same( 8, $wikiCalls, 'Exactly one additional upstream fetch' );
echo "OK: native Wikipedia real WAN cache, normalized keys, language isolation, deterministic TTLs, cold contention and i18n\n";


// Shared host cooldown: no additional cold fetches on FR, EN remains independent.
$pausedCalls = 0;
$pauseFetch = static function () use ( &$pausedCalls ): array {
	$pausedCalls++;
	return [ 'body' => null, 'retry_after' => 75 ];
};
same( [ 'unavailable' => true ], $wikiCache->get( 'fr', 'Overloaded host', $pauseFetch ), 'Upstream overload is reported' );
same( [ 'unavailable' => true ], $wikiCache->get( 'fr', 'Other cold article', $pauseFetch ), 'Different title respects host cooldown' );
same( 1, $pausedCalls, 'No remote calls during the shared pause' );
same( $first, $wikiCache->get( 'fr', 'C++ 100%', $wikiFetch ), 'Warm previews survive an upstream overload' );
check( isset( $wikiCache->get( 'en', 'Independent host', $wikiFetch )['html'] ), 'English remains independently available' );
$wikiTime += 74;
same( [ 'unavailable' => true ], $wikiCache->get( 'fr', 'Other cold article', $pauseFetch ), 'Pause does not expire early' );
same( 1, $pausedCalls, 'No premature retry' );
$wikiTime += 2;
check( isset( $wikiCache->get( 'fr', 'Other cold article', $wikiFetch )['html'] ), 'Cold article recovers immediately after pause' );
check( isset( $wikiCache->get( 'fr', 'Overloaded host', $wikiFetch )['html'] ), 'Overload is not cached indefinitely per title' );
echo "OK: per-host shared cooldown, Retry-After, unaffected warm cache and other language\n";
