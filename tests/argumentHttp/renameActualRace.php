<?php

/** Genuine two-connection InnoDB snapshot conflict in the actual HTTP edit path. */
$raceEditor = loginEditor( 'ArgumentHttpConflictEditor' );
$raceOld = 'WD actual rename race argument';
$raceNew = 'WD actual rename race corrected';
$raceBefore = [];
$label = $lang === 'fr' ? 'titre-affiché' : 'displayed-title';
foreach ( [ 'a before', 'b transient', 'c persistent', 'd after' ] as $suffix ) {
	$name = 'WD actual rename race ' . $suffix;
	$raceBefore[$name] = revision( $name, $raceEditor );
}
$raceMove = moveArgument( $raceOld, $raceNew, $raceEditor );
$raceOwn = revision( $raceNew, $raceEditor );
$raceDoc = document( $raceMove['body'] );
$raceValues = formFields( $raceDoc, 'wk-rename-form' );
ensure( count( $raceValues['parents'] ) === 3, 'Three editorial parents; one technical-only parent' );
$raceAction = $raceDoc->query( '//form[@id="wk-rename-form"]' )->item( 0 )->getAttribute( 'action' );
parse_str( (string)parse_url( $raceAction, PHP_URL_QUERY ), $raceQuery );
$race = request( $raceQuery, false, $raceEditor, $raceValues );
$raceResult = document( $race['body'] );
$countText = $lang === 'fr' ? '3 pages mises à jour.' : '3 pages updated.';
ensure( $race['status'] === 200 && str_contains( $race['body'], $countText ) &&
	$raceResult->query( '//p[contains(@class,"warningbox")]' )->length > 0,
	'Real InnoDB conflict reports one failed parent and three committed parents' );
$attempts = array_count_values( file( $root . '/actual-rename-attempts.log', FILE_IGNORE_NEW_LINES ) );
ensure( ( $attempts['WD actual rename race b transient'] ?? 0 ) === 2 &&
	( $attempts['WD actual rename race c persistent'] ?? 0 ) === 2,
	'Genuine transient and persistent conflicts receive exactly one fresh native attempt' );
$exceptions = file_get_contents( $root . '/exceptions.log' );
ensure( str_contains( $exceptions, 'WikiPage::lockAndGetLatest' ) &&
	( str_contains( $exceptions, '1020' ) || str_contains( $exceptions, 'Record has changed since last read' ) ),
	'Real database error originates at the native page lock' );
foreach ( $raceBefore as $name => $record ) {
	$after = revision( $name, $raceEditor );
	if ( str_ends_with( $name, 'c persistent' ) ) {
		ensure( $after === $record, 'Repeated real conflict never changes the technical-only parent revision' );
	} else {
		$expected = str_replace( [ "|page=$raceOld\n", "|$label=$raceOld\n" ],
			[ "|page=$raceNew\n", "|$label=$raceNew\n" ], $record['text'] );
		ensure( $after['text'] === $expected && $after['revid'] !== $record['revid'],
			'Independent parent committed despite genuine conflicts: ' . $name );
		$history = jsonRequest( [
			'action' => 'query', 'prop' => 'revisions', 'titles' => $name, 'rvprop' => 'ids', 'rvlimit' => 2,
		], $raceEditor )['query']['pages'][0]['revisions'];
		ensure( array_column( $history, 'revid' ) === [ $after['revid'], $record['revid'] ],
			'Exactly one new revision even after a real retry: ' . $name );
	}
}
ensure( revision( $raceNew, $raceEditor ) === $raceOwn, 'Actual snapshot conflict recovery never edits the renamed argument' );
request( $raceQuery, false, $raceEditor, $raceValues );
ensure( array_count_values( file( $root . '/actual-rename-attempts.log', FILE_IGNORE_NEW_LINES ) ) === $attempts,
	'Consumed proposal cannot repeat real database edits' );
echo "Actual MariaDB snapshot conflict: native error, single retry, partial success and rollback verified ($lang)\n";
