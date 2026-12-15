<?php

/** Run the actual production maintenance entry point against this disposable wiki. */
$emptyConfig = $root . '/maintenance-localsettings.php';
file_put_contents( $emptyConfig, "<?php\n" );
$maintenance = static function ( array $options = [], bool $success = true ) use ( $emptyConfig, $root ): array {
	$command = [
		PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/bootstrap.php',
		dirname( __DIR__, 2 ) . '/maintenance/CanonicalizeArgumentTargets.php',
		'--conf=' . $emptyConfig, '--actor=ArgumentHttpEditor', '--expected-wiki=wd_argument_http',
	];
	$process = proc_open( array_merge( $command, $options ),
		[ STDIN, [ 'pipe', 'w' ], [ 'file', $root . '/daily-maintenance.log', 'a' ] ], $pipes );
	ensure( is_resource( $process ), 'Daily maintenance command starts' );
	$output = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	$exit = proc_close( $process );
	ensure( ( $exit === 0 ) === $success, 'Maintenance exit status: ' . $exit . ' / ' . $output .
		' / ' . @file_get_contents( $root . '/daily-maintenance.log' ) );
	$events = [];
	foreach ( explode( "\n", trim( $output ) ) as $line ) {
		if ( str_starts_with( $line, '{' ) ) {
			$events[] = json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
		}
	}
	return $events;
};
$beforeDaily = [];
$expectedDaily = [];
$expectedComments = [];
$own = [];
$redirects = [];
foreach ( $dailyCases as $probe => $case ) {
	$child = $case['child'];
	$own[$child] = revision( $child, $probeEditor );
	$prefix = 'WD rename target ' . $probe;
	foreach ( [ $case['alias'], $prefix . ' other alias', $prefix . ' child' ] as $aliasTitle ) {
		$redirects[$aliasTitle] = revision( $aliasTitle, $probeEditor );
	}
	foreach ( [ 'debate', 'parent', 'custom' ] as $kind ) {
		$name = $case[$kind];
		$record = revision( $name, $probeEditor );
		$beforeDaily[$name] = $record;
		if ( $kind === 'custom' ) {
			$expectedComments[$name] = $lang === 'fr' ?
				"/* Arguments « pour » */ Pages renommées : « $child », « $prefix other canonical »" :
				"/* Pros */ Pages renamed: “{$child}”, “$prefix other canonical”";
		} else {
			// Several sections, but only one distinct renamed argument.
			$expectedComments[$name] = $lang === 'fr' ?
				"Page renommée : « $child »" : "Page renamed: “{$child}”";
		}
		$expectedDaily[$name] = str_replace(
			[ "|page=" . $case['display'] . "\n", "|page=" . $case['alias'] . "\n", "|page=$prefix other alias\n" ],
			[ "|page=$child\n", "|page=$child\n", "|page=$prefix other canonical\n" ],
			$record['text']
		);
	}
	$assertUnreviewedFragment( $child );
}
$maintenance( [ '--expected-wiki=wrong_wiki', '--write' ], false );
$preview = $maintenance();
$previewIds = array_column( array_filter( $preview, static fn ( array $event ): bool => $event['type'] === 'preview' ), 'id' );
foreach ( $beforeDaily as $name => $record ) {
	ensure( revision( $name, $probeEditor ) === $record, 'Daily dry-run never writes: ' . $name );
	ensure( in_array( $record['pageid'], $previewIds, true ) === ( $expectedDaily[$name] !== $record['text'] ),
		'Daily preview detects only remaining literal redirects: ' . $name );
}
$written = $maintenance( [ '--write' ] );
$writtenIds = array_column( array_filter( $written, static fn ( array $event ): bool =>
	$event['type'] === 'result' && $event['status'] === 'saved' ), 'id' );
// The graph HTTP suite independently verifies a real warmed fragment
// before and after the same maintenance entrypoint.
foreach ( $dailyCases as $probe => $case ) {
	$assertProbe( request( [ 'title' => $case['child'], 'useskin' => 'minerva' ], true ),
		$case['debate'], $case['parent'], 'first anonymous view after independent maintenance' );
	$assertProbe( request( [ 'title' => $case['child'], 'useskin' => 'vector-2022' ], false, $probeEditor ),
		$case['debate'], $case['parent'], 'authenticated view after independent maintenance' );
	$assertUnreviewedFragment( $case['child'] );
}
foreach ( $beforeDaily as $name => $record ) {
	$after = revision( $name, $probeEditor );
	if ( $expectedDaily[$name] === $record['text'] ) {
		ensure( $after === $record && !in_array( $record['pageid'], $writtenIds, true ),
			'Already canonical editorial parent does not receive a second edit: ' . $name );
		continue;
	}
	ensure( $after['text'] === $expectedDaily[$name] && $after['revid'] !== $record['revid'] &&
		in_array( $record['pageid'], $writtenIds, true ), 'Maintenance preserves every non-target byte: ' . $name );
	ensure( $after['comment'] === $expectedComments[$name],
		'Localized daily edit summary: ' . $name . ' / expected=' . $expectedComments[$name] .
		' / actual=' . $after['comment'] );
	$history = jsonRequest( [
		'action' => 'query', 'prop' => 'revisions', 'titles' => $name, 'rvprop' => 'ids', 'rvlimit' => 2,
	], $probeEditor )['query']['pages'][0]['revisions'];
	ensure( array_column( $history, 'revid' ) === [ $after['revid'], $record['revid'] ],
		'One technical revision per parent even with several different targets: ' . $name );
}
foreach ( $own + $redirects as $name => $record ) {
	ensure( revision( $name, $probeEditor ) === $record, 'Daily maintenance never edits the renamed argument or redirects: ' . $name );
}
$again = $maintenance( [ '--write' ] );
ensure( !array_filter( $again, static fn ( array $event ): bool => $event['type'] === 'result' ),
	'Second daily run makes no edits' );
$fullAudit = $maintenance( [ '--all-pages' ] );
ensure( !array_filter( $fullAudit, static fn ( array $event ): bool => $event['type'] === 'preview' ),
	'Full audit detects no remaining eligible literal relation in the disposable wiki' );
$conflicts = proc_open( [ PHP_BINARY, __DIR__ . '/renameMaintenanceConflicts.php' ], [ STDIN, STDOUT, STDERR ], $pipes );
ensure( is_resource( $conflicts ) && proc_close( $conflicts ) === 0, 'Independent maintenance rejects stale parent and target plans' );
echo "Independent maintenance verified: dry-run, canonical targets, custom labels, warnings, multiple targets, one revision, first views and idempotence ($lang)\n";


// Exercise the actual CLI with a public reader and a scalar-only response.
// renameMaintenanceConflicts.php created the four census fixtures above.
$censusCommand = static function ( array $options, bool $success = true ) use ( $emptyConfig, $root ): array {
	$command = [
		PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/bootstrap.php',
		dirname( __DIR__, 2 ) . '/maintenance/AuditRedundantDisplayedTitles.php',
		'--conf=' . $emptyConfig, '--expected-wiki=wd_argument_http',
	];
	$process = proc_open( array_merge( $command, $options ),
		[ STDIN, [ 'pipe', 'w' ], [ 'file', $root . '/title-census.log', 'a' ] ], $pipes );
	ensure( is_resource( $process ), 'Census starts' );
	$output = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	$exit = proc_close( $process );
	ensure( ( $exit === 0 ) === $success, 'Census exit status: ' . $exit . ' / ' . $output .
		' / ' . @file_get_contents( $root . '/title-census.log' ) );
	return $success ? json_decode( trim( $output ), true, 512, JSON_THROW_ON_ERROR ) : [];
};
$censusCommand( [ '--summary-only', '--expected-wiki=wrong_wiki' ], false );
$censusCommand( [ '--summary-only', '--limit=1001' ], false );
$firstParent = revision( 'WD title census parent 0', $probeEditor );
$lastParent = revision( 'WD title census parent 3', $probeEditor );
$cursor = $firstParent['pageid'] - 1;
foreach ( range( 0, 3 ) as $index ) {
	$title = 'WD title census parent ' . $index;
	$before = revision( $title, $probeEditor );
	$report = $censusCommand( [ '--summary-only', '--limit=1', '--after=' . $cursor ] );
	ensure( $report['type'] === 'summary' && $report['read_only'] === true && $report['authorization'] === false &&
		$report['start_after'] === $cursor && $report['limit'] === 1 && $report['scanned'] === 1 &&
		$report['eligible'] === 1 && $report['candidate_removals'] === 1 && $report['saved'] === 0 &&
		$report['after'] === $before['pageid'] && !$report['end_reached'] &&
		$report['audit']['unverifiedEqual'] === 1, 'Exact scalar census result and next cursor' );
	ensure( revision( $title, $probeEditor ) === $before, 'CLI census is read-only' );
	$cursor = $report['after'];
}
ensure( $cursor === $lastParent['pageid'], 'Census paginates through every fixture in order' );
echo "WD_REDUNDANT_TITLE_CLI_CENSUS=PASS ($lang)\n";
