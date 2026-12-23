<?php

use MediaWiki\Extension\Wikidebates\ArgumentTitleMigrationGraphGate;

require __DIR__ . '/bootstrap.php';

foreach ( [ 'fr', 'en' ] as $lang ) {
	$before = [ 'wiki' => $lang . 'wikidebates', 'language' => $lang, 'id' => 17,
		'title' => 'Argument', 'kind' => 2, 'revision' => 100, 'epoch' => 800,
		'contract' => str_repeat( 'a', 64 ), 'models' => str_repeat( 'b', 64 ),
		'edges' => str_repeat( 'c', 64 ) ];
	$after = array_replace( $before, [ 'revision' => 101, 'epoch' => 802 ] );
	check( ArgumentTitleMigrationGraphGate::equivalent( $before, $after ), 'Same ordered projection' );
	$after['contract'] = str_repeat( 'd', 64 );
	check( ArgumentTitleMigrationGraphGate::equivalent( $before, $after ),
		'Same independently certified projection across deployments' );
	foreach ( [ $before, $after ] as $proof ) {
		foreach ( [ null, '', true, str_repeat( 'z', 64 ) ] as $invalid ) {
			$bad = array_replace( $proof, [ 'contract' => $invalid ] );
			check( !ArgumentTitleMigrationGraphGate::equivalent( $bad, $after ) &&
				!ArgumentTitleMigrationGraphGate::equivalent( $before, $bad ), 'Reject invalid contract provenance' );
		}
		unset( $proof['contract'] );
		check( !ArgumentTitleMigrationGraphGate::equivalent( $proof, $after ) &&
			!ArgumentTitleMigrationGraphGate::equivalent( $before, $proof ), 'Reject missing contract provenance' );
	}
	foreach ( [ 'wiki', 'language', 'id', 'title', 'kind', 'models', 'edges' ] as $key ) {
		check( !ArgumentTitleMigrationGraphGate::equivalent( $before, array_replace( $after, [ $key => null ] ) ),
			'Reject changed identity or projection: ' . $key );
		$missing = $after;
		unset( $missing[$key] );
		check( !ArgumentTitleMigrationGraphGate::equivalent( $before, $missing ), 'Reject absent evidence' );
	}
	foreach ( [ 'models', 'edges' ] as $key ) {
		check( !ArgumentTitleMigrationGraphGate::equivalent( $before,
			array_replace( $after, [ $key => str_repeat( 'e', 64 ) ] ) ),
			'Reject a real projection change across deployments: ' . $key );
	}
	foreach ( [ 'revision', 'epoch' ] as $key ) {
		foreach ( [ $before[$key], $before[$key] - 1, (string)$after[$key], true, null ] as $bad ) {
			check( !ArgumentTitleMigrationGraphGate::equivalent( $before, array_replace( $after, [ $key => $bad ] ) ),
				'Reject stale or invalid revision/epoch' );
		}
	}
}
echo "Argument title migration graph observation comparison: PASS\n";
