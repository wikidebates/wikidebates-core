<?php

use MediaWiki\Extension\Wikidebates\Search\MetadataSearchPresentation;

foreach ( [ 0, 1, 14, 15, 49, 50 ] as $count ) {
	$rows = [];
	for ( $i = 1; $i <= $count; $i++ ) {
		$rows[] = [ 'keyword' => sprintf( 'tag-%02d', $i ), 'pages' => 1 ];
	}
	$cloud = MetadataSearchPresentation::cloud( $rows );
	$expected = $count < 15 ? [ 120, 300, 150 ] : ( $count < 50 ? [ 300, 600, 110 ] : [ 300, 1000, 110 ] );
	same( [ $expected[0], $expected[1], $count ], [ $cloud['height'], $cloud['width'], count( $cloud['tags'] ) ],
		'Historical SRF dimensions and tag count' );
	foreach ( $cloud['tags'] as $tag ) {
		same( (float)$expected[2], (float)$tag['size'], 'Equal-frequency words use minimum size' );
	}
}
$cloud = MetadataSearchPresentation::cloud( [
	[ 'keyword' => 'tag-10', 'pages' => 4 ],
	[ 'keyword' => 'tag-2', 'pages' => 2 ],
	[ 'keyword' => 'tag-1', 'pages' => 1 ],
	[ 'keyword' => '0', 'pages' => 1 ],
] );
same( [ '0', 'tag-1', 'tag-2', 'tag-10' ], array_column( $cloud['tags'], 'keyword' ), 'Natural order and literal zero' );
same( [ 150.0, 150.0, 175.0, 200.0 ], array_map( 'floatval', array_column( $cloud['tags'], 'size' ) ),
	'Exact logarithmic weighting with frequencies 1, 2 and 4' );
$many = [];
for ( $i = 0; $i < 1005; $i++ ) {
	$many[] = [ 'keyword' => 'tag-' . $i, 'pages' => $i + 1 ];
}
$cloud = MetadataSearchPresentation::cloud( $many );
same( [ 1005, 5, 1000 ], [ $cloud['distinct'], $cloud['omitted'], count( $cloud['tags'] ) ],
	'Legacy cap is explicit, never an unexplained truncation' );
same( 'tag-5', $cloud['tags'][0]['keyword'], 'Cap keeps highest frequencies before alphabetic ordering' );
foreach ( [
	[ [ 'keyword' => '', 'pages' => 1 ] ],
	[ [ 'keyword' => 'x', 'pages' => 0 ] ],
	[ [ 'keyword' => 'x', 'pages' => 1 ], [ 'keyword' => 'x', 'pages' => 2 ] ],
] as $rows ) {
	$rejected = false;
	try {
		MetadataSearchPresentation::cloud( $rows );
	} catch ( InvalidArgumentException $e ) {
		$rejected = true;
	}
	same( true, $rejected, 'Reject invalid cloud observations' );
}
echo "OK: native metadata cloud presentation model and legacy SRF weight contract\n";
