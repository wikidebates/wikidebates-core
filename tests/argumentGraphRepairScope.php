<?php

/** Synthetic stored observations, including missing nested dependencies. */
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairScope;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;

$db = GraphStore::database();
foreach ( [ 'page', 'edge' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
$source = static function ( int $id, string $title, array $dependencies ) use ( $db ): void {
	$db->insert( GraphStore::PAGES, [
		'wagp_page' => $id, 'wagp_revision' => $id * 3, 'wagp_title' => $title,
		'wagp_touched' => '20010101000000', 'wagp_fingerprint' => str_repeat( 'a', 64 ),
		'wagp_kind' => 2, 'wagp_language' => 'en', 'wagp_status' => 'candidate',
		'wagp_format' => ArgumentMapProjection::DATA_KEY, 'wagp_valid_until' => time() + 600,
		'wagp_dependencies' => json_encode( $dependencies, JSON_THROW_ON_ERROR ),
		'wagp_edges_hash' => str_repeat( 'b', 64 ),
	], __METHOD__ );
};
$source( 10, 'Source_A', [
	[ 'namespace' => NS_TEMPLATE, 'title' => '123', 'page' => 0, 'revision' => 0, 'fingerprint' => 'missing' ],
	[ 'namespace' => NS_TEMPLATE, 'title' => 'Old_template', 'page' => 70, 'revision' => 71,
		'fingerprint' => str_repeat( 'c', 64 ) ],
] );
$source( 20, 'Source_B', [] );
$source( 30, 'Source_C', [] );
$source( 40, 'Reused', [] );
$db->insert( 'page', [
	'page_id' => 41, 'page_namespace' => NS_MAIN, 'page_title' => 'Reused', 'page_is_redirect' => 0,
	'page_random' => 0.1, 'page_touched' => '20010101000000',
	'page_latest' => 100, 'page_len' => 100, 'page_content_model' => 'wikitext',
], __METHOD__ );
$lookup = static fn ( string $name ): array => match ( $name ) {
	'Alias' => [ 'status' => 'redirect', 'id' => 80, 'revision' => 81, 'redirect' => 'Intermediate' ],
	'Intermediate' => [ 'status' => 'redirect', 'id' => 82, 'revision' => 83, 'redirect' => '123' ],
	'Resolved' => [ 'status' => 'argument', 'id' => 90, 'revision' => 91 ],
	default => [ 'status' => 'missing' ],
};
foreach ( [ 20 => [ 'Alias' ], 30 => [ 'Resolved' ], 40 => [ 'Reused' ] ] as $id => $targets ) {
	$projection = [
		'kind' => 'argument', 'language' => 'en', 'right' => [],
		'left' => array_map( static fn ( string $target ): array => [ 'page' => $target, 'title' => 'Label' ], $targets ),
	];
	$rows = RelationRows::build( $projection, 'en', static fn ( string $title ): string => $title, $lookup );
	foreach ( $rows['edges'] as $edge ) {
		$db->insert( GraphStore::EDGES, [ 'wage_parent' => $id ] + $edge, __METHOD__ );
	}
}
$change = static fn ( int $namespace, string $title, int $id ): array =>
	[ 'namespace' => $namespace, 'title' => $title, 'page' => $id ];
$plan = static fn ( array ...$entries ): array => GraphRepairScope::plan( $db, $entries );
$ids = static fn ( array $plan ): array => array_keys( $plan['sources'] );

same( [ 10, 100 ], $ids( $plan( $change( NS_TEMPLATE, '123', 100 ) ) ),
	'Missing template creation matched by exact namespace and title, not a main namespace alias' );
same( [ 20, 101 ], $ids( $plan( $change( NS_MAIN, '123', 101 ) ) ),
	'Missing terminal redirect destination matched by its exact title' );
same( [ 20, 82 ], $ids( $plan( $change( NS_MAIN, 'Intermediate', 82 ) ) ),
	'Intermediate redirect observed without direct link from source' );
same( [ 10, 70 ], $ids( $plan( $change( NS_TEMPLATE, 'Renamed_template', 70 ) ) ),
	'Renamed template matched by observed ID' );
same( [ 30, 90 ], $ids( $plan( $change( NS_MAIN, 'Renamed_child', 90 ) ) ),
	'Renamed child matched by observed ID' );
same( [ 40, 41 ], $ids( $plan( $change( NS_MAIN, 'Reused', 40 ) ) ),
	'Old source retained, new page using same title included' );
same( [ 10, 20, 40, 41, 100, 101 ], $ids( $plan(
	$change( NS_TEMPLATE, '123', 100 ), $change( NS_MAIN, '123', 101 ),
	$change( NS_MAIN, 'Reused', 40 ), $change( NS_MAIN, 'Reused', 40 )
) ), 'Combined batch deduplicated and sorted' );
same( 'global-change', $plan( $change( -2, '', 0 ) )['reason'], 'Global record requires full audit' );

// An old revision transaction may supply a stale title after the move
// itself has already been reconciled. Both current identities must be
// recovered: the moved page by ID, and the page that reused its old name.
$db->insert( 'page', [
	'page_id' => 40, 'page_namespace' => NS_MAIN, 'page_title' => 'Moved_to', 'page_is_redirect' => 0,
	'page_random' => 0.2, 'page_touched' => '20010101000000',
	'page_latest' => 101, 'page_len' => 100, 'page_content_model' => 'wikitext',
], __METHOD__ );
$source( 50, 'Current_name_dependency', [ [
	'namespace' => NS_MAIN, 'title' => 'Moved_to', 'page' => 0, 'revision' => 0, 'fingerprint' => 'missing',
] ] );
$late = $plan( $change( NS_MAIN, 'Reused', 40 ) );
same( [ 40, 41, 50 ], $ids( $late ), 'Stale name, reused old name and current-name dependency all covered' );
same( [ 'transclusion' ], $late['sources'][50], 'Current title recovered from stable ID' );

$db->update( GraphStore::PAGES, [ 'wagp_dependencies' => '{' ], [ 'wagp_page' => 10 ], __METHOD__ );
same( 'invalid-dependencies', $plan( $change( NS_MAIN, 'Unrelated', 200 ) )['reason'],
	'Malformed dependency cannot silently narrow scope' );
$db->update( GraphStore::PAGES, [ 'wagp_dependencies' => '[]' ], [ 'wagp_page' => 10 ], __METHOD__ );
$db->update( GraphStore::EDGES, [ 'wage_trace' => '{' ], [ 'wage_parent' => 20 ], __METHOD__ );
same( 'invalid-target-observation', $plan( $change( NS_MAIN, 'Unrelated', 200 ) )['reason'],
	'Malformed redirect trace cannot silently narrow scope' );
echo "OK: {$db->getType()} targeted repair scope, missing names, nested redirects, namespace, title reuse, corruption and global fallback\n";
