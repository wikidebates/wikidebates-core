<?php

/** Run the actual production maintenance entry point against this disposable wiki. */
$emptyConfig = $root . '/maintenance-localsettings.php';
file_put_contents( $emptyConfig, "<?php\n" );
$maintenance = static function ( array $options = [], bool $success = true ) use ( $emptyConfig, $root ): array {
	$command = [
		PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/bootstrap.php',
		dirname( __DIR__, 2 ) . '/maintenance/CanonicalizeArgumentTargets.php',
		'--conf=' . $emptyConfig, '--actor=Wikirobot', '--expected-wiki=wd_argument_http',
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
	$recent = jsonRequest( [
		'action' => 'query', 'list' => 'recentchanges', 'rctitle' => $name,
		'rctype' => 'edit', 'rcprop' => 'ids|user|flags', 'rclimit' => 1,
	], $probeEditor )['query']['recentchanges'][0] ?? [];
	ensure( ( $recent['revid'] ?? null ) === $after['revid'] &&
		( $recent['old_revid'] ?? null ) === $record['revid'] &&
		( $recent['user'] ?? null ) === 'Wikirobot' && ( $recent['bot'] ?? false ) === true,
		'Daily maintenance creates the exact native Wikirobot bot edit: ' . $name );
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


// Exercise the reviewed preview CLI itself in independent PHP processes.
// The previous native tests verified the service, CAS, and rendering; here
// compare its public preview protocol with the same actual source revisions.
$previewScript = dirname( __DIR__, 2 ) . '/maintenance/PreviewRedundantDisplayedTitles.php';
$reviewCommand = static function ( array $options, bool $success = true, ?string $script = null )
	use ( $emptyConfig, $root, $previewScript ): array {
	$command = [
		PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/bootstrap.php',
		$script ?? $previewScript,
		'--conf=' . $emptyConfig,
	];
	$process = proc_open( array_merge( $command, $options ),
		[ STDIN, [ 'pipe', 'w' ], [ 'file', $root . '/review-preview.log', 'a' ] ], $pipes );
	ensure( is_resource( $process ), 'Reviewed preview CLI starts' );
	$output = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	$exit = proc_close( $process );
	ensure( ( $exit === 0 ) === $success, 'Reviewed preview exit status: ' . $exit . ' / ' . $output .
		' / ' . @file_get_contents( $root . '/review-preview.log' ) );
	return $success ? json_decode( trim( $output ), true, 512, JSON_THROW_ON_ERROR ) : [];
};
$identity = [ '--actor=Wikirobot', '--expected-wiki=wd_argument_http' ];
$reviewCommand( [ '--actor=Wikirobot', '--expected-wiki=wrong_wiki' ], false );
$reviewCommand( [ '--actor=ArgumentHttpEditor', '--expected-wiki=wd_argument_http' ], false );
// The production write entry point cannot target this disposable wiki.
$reviewCommand( [ '--expected-wiki=wd_argument_http', '--apply=' . str_repeat( '0', 64 ) ], false,
	dirname( __DIR__, 2 ) . '/maintenance/MigrateRedundantDisplayedTitles.php' );
$reviewCommand( [ '--expected-wiki=wd_argument_http', '--actor=WD Unregistered Preview Actor' ], false );
$reviewCommand( [ '--expected-wiki=wd_argument_http', '--actor=127.0.0.1' ], false );
foreach ( [ '--after=-1', '--after=4294967296', '--after=1.5', '--limit=0', '--limit=26', '--limit=1.5' ] as $invalid ) {
	$reviewCommand( [ ...$identity, $invalid ], false );
}
// A copied entrypoint outside the installed extension must not certify
// a review. The same disposable bootstrap still loads the real extension.
$wrongScript = $root . '/PreviewRedundantDisplayedTitles.php';
ensure( copy( $previewScript, $wrongScript ), 'Copy preview entrypoint for mismatch probe' );
$reviewCommand( $identity, false, $wrongScript );
$records = [];
foreach ( [ 'WD title census direct', 'WD title census custom', 'WD title census redirected',
	'WD title census alias', 'WD title census parent 0', 'WD title census parent 1',
	'WD title census parent 2', 'WD title census parent 3' ] as $name ) {
	$records[$name] = revision( $name, $probeEditor );
}
$cursor = $firstParent['pageid'] - 1;
$labelParam = $lang === 'fr' ? 'titre-affiché' : 'displayed-title';
foreach ( range( 0, 3 ) as $index ) {
	$name = 'WD title census parent ' . $index;
	$before = $records[$name];
	$options = [ ...$identity, '--limit=1', '--after=' . $cursor ];
	$envelope = $reviewCommand( $options );
	$review = $envelope['review'];
	$expectedSource = str_replace( "|$labelParam=WD title census direct\n", '', $before['text'] );
	ensure( $envelope['read_only'] === true && $envelope['authorization'] === false &&
		$review['wiki'] === 'wd_argument_http' && $review['actor']['name'] === 'Wikirobot' &&
		$review['actor']['id'] > 0 && $review['start_after'] === $cursor && $review['limit'] === 1 &&
		$review['scanned'] === 1 && $review['eligible'] === 1 && $review['candidate_removals'] === 1 &&
		$review['next_after'] === $before['pageid'] && !$review['end_reached'],
		'Reviewed preview binds actor, wiki, exact source interval and candidate count' );
	$page = $review['pages'][0];
	ensure( $page['id'] === $before['pageid'] && $page['revision'] === $before['revid'] &&
		$page['count'] === 1 && $page['audit']['unverifiedEqual'] === 1 && !isset( $page['text'] ) &&
		$page['old_hash'] === hash( 'sha256', $before['text'] ) &&
		$page['new_hash'] === hash( 'sha256', $expectedSource ),
		'Preview binds byte-preserving omission without exposing replacement text' );
	ensure( array_values( $page['targets'] )[0][0]['revision'] === $records['WD title census direct']['revid'],
		'Preview binds real direct target revision' );
	ensure( $reviewCommand( $options ) === $envelope, 'Same unchanged CLI preview has the identical digest' );
	$digest = $review['review_sha256'];
	unset( $review['review_sha256'] );
	ensure( $digest === hash( 'sha256', json_encode( $review, JSON_THROW_ON_ERROR |
		JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ) ), 'CLI review digest covers the complete review' );
	$cursor = $envelope['review']['next_after'];
}
ensure( $cursor === $lastParent['pageid'], 'Reviewed preview paginates without skipping fixtures' );
$end = $reviewCommand( [ ...$identity, '--after=4294967295', '--limit=25' ] )['review'];
ensure( $end['scanned'] === 0 && $end['eligible'] === 0 && $end['candidate_removals'] === 0 &&
	$end['pages'] === [] && $end['end_reached'] && $end['next_after'] === 4294967295,
	'Maximum cursor and limit return an explicit empty terminal review' );
$default = $reviewCommand( $identity )['review'];
ensure( $default['start_after'] === 0 && $default['limit'] === 25 && $default['scanned'] <= 25,
	'Default CLI range is bounded' );
foreach ( $records as $name => $record ) {
	ensure( revision( $name, $probeEditor ) === $record, 'All preview probes preserve exact source revision: ' . $name );
}

// A real independent editorial save invalidates the previously issued CLI
// digest. The service tests above already reject stale approvals in the CAS.
$fixture = 'WD title census parent 3';
$original = $records[$fixture];
$options = [ ...$identity, '--limit=1', '--after=' . ( $original['pageid'] - 1 ) ];
$stale = $reviewCommand( $options )['review'];
$csrf = jsonRequest( [ 'action' => 'query', 'meta' => 'tokens' ], $probeEditor )['query']['tokens']['csrftoken'];
$edit = jsonRequest( [], $probeEditor, [
	'action' => 'edit', 'title' => $fixture, 'token' => $csrf,
	'text' => $original['text'] . "\n<!-- independent reviewed-preview edit -->",
	'baserevid' => $original['revid'],
] );
ensure( ( $edit['edit']['result'] ?? '' ) === 'Success', 'Independent editorial revision committed' );
$changed = revision( $fixture, $probeEditor );
$fresh = $reviewCommand( $options )['review'];
ensure( $fresh['review_sha256'] !== $stale['review_sha256'] &&
	$fresh['pages'][0]['revision'] === $changed['revid'] && $fresh['candidate_removals'] === 1 &&
	revision( $fixture, $probeEditor ) === $changed, 'New source revision invalidates CLI digest without changing source' );
echo "WD_REDUNDANT_TITLE_CLI_PREVIEW=PASS ($lang)\n";
