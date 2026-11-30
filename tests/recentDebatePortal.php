<?php

use MediaWiki\Extension\Wikidebates\RecentDebatePortal;

$recentCollator = new Collator( 'en' );
$recentParents = [ [ 'Alpha', 'Beta', 'Alpha' ], [ 'Beta', 'Alphabet' ], [], [ 'Alpha' ], [ 'Beta' ] ];
same( [ 'Alpha', 'Beta', 'Alphabet' ], RecentDebatePortal::rankParents( $recentParents, false, $recentCollator ),
	'Modified debates follow the first appearance of each exact parent' );
same( [ 'Beta', 'Alpha', 'Alphabet' ], RecentDebatePortal::rankParents( $recentParents, true, $recentCollator ),
	'Active debates count distinct source pages per exact parent' );
same( [ 'Beta', 'Alpha' ], RecentDebatePortal::rankParents( [ [ 'Alpha', 'Beta' ] ], true, $recentCollator ),
	'Equal activity uses descending title as before' );
same( [ range( 0, 4 ), range( 5, 10 ) ], RecentDebatePortal::windows( 'modified', range( 0, 14 ) ),
	'Modified preview and expansion share no missing index' );
same( [ range( 0, 9 ), range( 10, 24 ) ], RecentDebatePortal::windows( 'created', range( 0, 24 ) ),
	'Created preview and expansion share no missing index' );
same( [ [ 0 ], [] ], RecentDebatePortal::windows( 'modified', [ 0 ] ), 'No fabricated placeholder items' );
same( [ range( 0, 4 ), [] ], RecentDebatePortal::windows( 'active', range( 0, 5 ) ), 'Active preview has no expansion' );
check( !isset( RecentDebatePortal::names( 'fr' )['preview'], RecentDebatePortal::names( 'fr' )['extra'] ),
	'Retired semantic preview names are not in the portal catalogue' );
same( [ 5, 3, 10 ], RecentDebatePortal::expansionIds( 'modified', '5,3,10' ), 'Ordered numeric snapshot' );
same( [ [ 'id' => 3 ], [ 'id' => 5 ] ], RecentDebatePortal::orderSnapshot(
	[ [ 'id' => 5 ], [ 'id' => 3 ] ], [ 3, 8, 5 ] ), 'Keep snapshot order and omit no-longer-public rows' );
foreach ( [
	[ 'active', '1' ], [ 'modified', '' ], [ 'modified', '0' ],
	[ 'modified', '1,1' ], [ 'modified', '1,2,3,4,5,6,7' ],
	[ 'created', '4294967296' ], [ 'created', '1|view=full' ],
] as [ $mode, $bad ] ) {
	try {
		RecentDebatePortal::expansionIds( $mode, $bad );
		throw new RuntimeException( 'Invalid expansion IDs accepted' );
	} catch ( InvalidArgumentException $expected ) {
		// Correctly rejected.
	}
}
same( 'Parent debate', RecentDebatePortal::names( 'en' )['parent'], 'Reuse English parent property' );
foreach ( [
	'fr' => [ 'Portail:Débats récemment modifiés', 'Portail:Débats récemment actifs', 'Portail:Débats récemment créés' ],
	'en' => [ 'Portal:Recently modified debates', 'Portal:Recently active debates', 'Portal:Recently created debates' ],
] as $language => $titles ) {
	$portalNames = RecentDebatePortal::names( $language );
	same( $titles, [ $portalNames['modified-page'], $portalNames['active-page'], $portalNames['created-page'] ],
		'Content-language portal page names' );
	$messages = json_decode( file_get_contents( __DIR__ . '/../i18n/' . $language . '.json' ), true, 512, JSON_THROW_ON_ERROR );
	foreach ( [ 'automatic', 'created-by', 'more', 'see-all' ] as $key ) {
		check( !empty( $messages['wikidebates-recent-debates-' . $key] ), 'Localized recent portal message: ' . $key );
	}
}
same( [ 'Wikirobot', 'ChatGPT' ], \MediaWiki\Extension\Wikidebates\RecentEditPolicy::AUTOMATED_ACCOUNTS,
	'Shared explicit automated accounts' );
echo "OK: native recent debate ranking, exact parents, limits, localization and non-overlapping preview windows\n";


// Both orders, both sizes, and repeat calls share only the requested prefix.
foreach ( [ [ 150, 250, 150 ], [ 250, 150, 250 ] ] as $limits ) {
	$scanned = 0;
	$reads = [];
	$scan = ( static function () use ( &$scanned ): Generator {
		for ( $i = 1; $i <= 300; $i++ ) {
			$scanned++;
			yield 'Source_' . $i;
		}
	} )();
	$context = new \MediaWiki\Extension\Wikidebates\RecentDebateReadContext( $scan,
		static function ( array $sources ) use ( &$reads ): array {
			$reads[] = count( $sources );
			return $sources;
		} );
	foreach ( $limits as $limit ) {
		$sample = $context->parents( $limit );
		same( $limit, count( $sample ), 'Correct shared sample size' );
		same( 'Source_' . $limit, array_key_last( $sample ), 'Preserved source order' );
	}
	same( 250, $scanned, 'No repeated or unnecessary source scanning' );
	same( $limits[0] === 150 ? [ 150, 100 ] : [ 250 ], $reads, 'Only missing parent relations are read' );
}
$queried = [];
$public = \MediaWiki\Extension\Wikidebates\PortalPages::takeRanked(
	[ 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'h' ], 2,
	static function ( array $keys ) use ( &$queried ): array {
		$queried[] = $keys;
		return array_intersect_key( [ 'b' => 'B', 'd' => 'D', 'g' => 'G' ], array_fill_keys( $keys, true ) );
	}
);
same( [ 'B', 'D' ], $public, 'Backfill inaccessible candidates in ranking order' );
same( [ [ 'a', 'b' ], [ 'c', 'd', 'e', 'f' ] ], $queried, 'Never read remaining candidates after filling the view' );
same( 11, RecentDebatePortal::resultLimit( 'modified', 'preview', null ), 'Only preview and extra IDs needed' );
same( 5, RecentDebatePortal::resultLimit( 'active', 'full', null ), 'Active default bounds public checks' );
same( PHP_INT_MAX, RecentDebatePortal::resultLimit( 'modified', 'full', null ), 'No new truncation of full modified list' );
same( 10, RecentDebatePortal::resultLimit( 'created', 'preview', 10 ), 'Explicit limit respected' );
echo "OK: incremental shared samples, bounded public checks and unchanged full-view limits\n";
