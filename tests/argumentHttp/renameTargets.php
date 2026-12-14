<?php

/** Combined editorial renames and untouched unselected parents, with real caches. */
$probeEditor = loginEditor( 'ArgumentHttpOtherEditor' );
// The unreviewed fixture cannot assert SQL parent banners. Keep the
// exact revisions, alias/role changes and readable ordinary views. The
// reviewed graph HTTP lab owns the actual fragment admission/invalidation tests.
$assertProbe = static function ( array $view, string $debate, string $parent, string $stage ): void {
	assertNativeSourceView( $view, 'Linked target rewrite fixture', $stage );
};
$fragment = static function ( string $name ): array {
	return jsonRequest( [
		'action' => 'wikidebatesreading', 'page' => $name, 'useskin' => 'vector',
	] )['wikidebatesreading'];
};
$assertUnreviewedFragment = static function ( string $name ) use ( $fragment ): void {
	// This fixture has no certified parent navigation, hence it must not
	// masquerade as a production graph-cache HIT. The full graph HTTP
	// fixture exercises real warm files and their invalidation separately.
	$first = $fragment( $name );
	$second = $fragment( $name );
	ensure( $first['source'] === 'parser' && $second['source'] === 'parser' &&
		$first['pageid'] > 0 && $first['revid'] > 0 &&
		$first['pageid'] === $second['pageid'] && $first['revid'] === $second['revid'],
		'Unreviewed reading requests report the actual stable revision without a cached fragment: ' . $name );
};
$dailyCases = [];
foreach ( [ 'warm', 'unvisited' ] as $probe ) {
	$prefix = 'WD rename target ' . $probe;
	$old = $prefix . ' child';
	$alias = $prefix . ' alias';
	$debate = $prefix . ' debate';
	$parent = $prefix . ' parent';
	$mobile = $probe === 'unvisited';
	$skinName = $mobile ? 'minerva' : 'vector-2022';
	$label = $lang === 'fr' ? 'titre-affiché' : 'displayed-title';
	if ( $probe === 'warm' ) {
		for ( $round = 0; $round < 2; $round++ ) {
			$assertProbe( request( [ 'title' => $old, 'useskin' => $skinName ], $mobile ), $debate, $parent, 'warm baseline' );
		}
	}
	$original = revision( $old, $probeEditor );
	$aliasBefore = revision( $alias, $probeEditor );
	$steps = $probe === 'warm' ? [ ' corrected' => 'combined', ' final' => 'combined',
		' preserved' => 'ignored', ' later' => 'no-proposal' ] : [ ' corrected' => 'combined' ];
	$display = $old;
	foreach ( $steps as $suffix => $mode ) {
		$new = $prefix . $suffix;
		$customParent = $prefix . ' custom debate';
		$before = [];
		foreach ( [ $debate, $parent, $customParent ] as $name ) {
			$before[$name] = revision( $name, $probeEditor );
		}
		$moved = moveArgument( $old, $new, $probeEditor, $mobile );
		// Native MovePage records a null revision; the follow-up must not add another.
		$movedChild = revision( $new, $probeEditor );
		ensure( $movedChild['pageid'] === $original['pageid'] && $movedChild['text'] === $original['text'],
			'Native rename retains child identity and content' );
		$doc = document( $moved['body'] );
		if ( $mode === 'no-proposal' ) {
			ensure( $doc->query( '//form[@id="wk-rename-form"]' )->length === 0,
				'No editorial choice remains after preserving the previous displayed title' );
			$destination = [ 'title' => $new ];
		} else {
			$values = formFields( $doc, 'wk-rename-form' );
			$ids = array_map( 'intval', $values['parents'] ?? [] );
			$expectedIds = [ $before[$debate]['pageid'], $before[$parent]['pageid'] ];
			sort( $ids );
			sort( $expectedIds );
			ensure( $ids === $expectedIds, 'Only the two editorial parents offered; custom alias parent waits for maintenance' );
			$action = $doc->query( '//form[@id="wk-rename-form"]' )->item( 0 )->getAttribute( 'action' );
			parse_str( (string)parse_url( $action, PHP_URL_QUERY ), $query );
			if ( $probe === 'warm' ) {
				// Exercise the NEW title before confirmation. This source-only
				// fixture does not have authority to produce a graph cache HIT.
				$assertProbe( request( [ 'title' => $new, 'useskin' => $skinName ], $mobile ),
					$debate, $parent, 'native move before confirmation' );
				$assertUnreviewedFragment( $new );
			}
			if ( $mode === 'ignored' ) {
				$skip = $doc->query( '//form[@id="wk-rename-form"]//a[contains(@class,"oo-ui-buttonElement-button")]' );
				ensure( $skip->length === 1, 'Original Skip link remains available' );
				parse_str( (string)parse_url( $skip->item( 0 )->getAttribute( 'href' ), PHP_URL_QUERY ), $destination );
				ensure( str_replace( '_', ' ', $destination['title'] ?? '' ) === $new,
					'Skip is an ordinary link back to the argument, with no technical edit' );
			} else {
				$saved = request( $query, $mobile, $probeEditor, $values );
				$destination = redirectParams( $saved );
				ensure( $saved['status'] === 303 && str_replace( '_', ' ', $destination['title'] ?? '' ) === $new,
					'Parent edits return directly to moved argument: ' . $mode );
			}
		}
		// First actual return, before any API reads or store checks. No JS or purge.
		$firstHeaders = $probe === 'unvisited' ? [] : $probeEditor;
		$assertProbe( request( $destination + [ 'useskin' => $skinName ], $mobile, $firstHeaders ),
			$debate, $parent, $probe . ' / ' . $suffix . ' / first view' );
		if ( $probe === 'warm' ) {
			$assertUnreviewedFragment( $new );
		}
		foreach ( [ [], $probeEditor ] as $headers ) {
			foreach ( [ false, true ] as $otherMobile ) {
				$assertProbe( request( $destination + [ 'useskin' => $otherMobile ? 'minerva' : 'vector-2022' ],
					$otherMobile, $headers ), $debate, $parent, $probe . ' / both skins and sessions' );
			}
		}
		foreach ( $before as $name => $record ) {
			$after = revision( $name, $probeEditor );
			if ( $mode !== 'combined' || $name === $customParent ) {
				ensure( $after === $record, 'Non-editorial parent remains unchanged: ' . $name . ' / ' . $mode );
				continue;
			}
			$expected = str_replace( [ "|page=$old\n", "|page=$alias\n" ], "|page=$new\n", $record['text'] );
			$expected = str_replace( "|page=$new\n|$label=$display\n", "|page=$new\n|$label=$new\n", $expected );
			ensure( $after['text'] === $expected && $after['revid'] !== $record['revid'],
				'Target and selected title updated byte-for-byte: ' . $name . ' / ' . $mode );
			$history = jsonRequest( [
				'action' => 'query', 'prop' => 'revisions', 'titles' => $name, 'rvprop' => 'ids', 'rvlimit' => 2,
			], $probeEditor )['query']['pages'][0]['revisions'];
			ensure( array_column( $history, 'revid' ) === [ $after['revid'], $record['revid'] ],
				'Exactly one revision for both relations and both parameters: ' . $name );
		}
		$child = revision( $new, $probeEditor );
		ensure( $child === $movedChild && $child['text'] === $original['text'], 'Combined rename never edits the child source' );
		ensure( revision( $alias, $probeEditor ) === $aliasBefore &&
			str_contains( revision( $old, $probeEditor )['text'], '#REDIRECT' ), 'Historical and native move redirects preserved' );
		if ( $mode !== 'combined' ) {
			echo 'Unselected parents untouched by interactive move: ' . $lang . ' / ' . $mode . "\n";
			$old = $new;
			continue;
		}
		$assertProbe( request( [ 'title' => $new, 'useskin' => $skinName ], $mobile, [] ),
			$debate, $parent, 'readable native article after source verification' );
		echo 'Rename verified: ' . $lang . ' / ' . ( getenv( 'WD_ARGUMENT_HTTP_DB' ) ?: 'sqlite' ) .
			' / ' . $probe . ' / ' . $suffix . ' / ' . $mode . "\n";
		if ( $mode === 'combined' ) {
			$display = $new;
		}
		$old = $new;
	}
	$dailyCases[$probe] = [
		'child' => $old, 'display' => $display, 'debate' => $debate, 'parent' => $parent,
		'custom' => $customParent, 'alias' => $alias, 'aliasBefore' => $aliasBefore,
	];
}

require __DIR__ . '/renameDailyMaintenance.php';
