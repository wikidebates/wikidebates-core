<?php

/** Combined editorial renames and untouched unselected parents, with real caches. */
$probeEditor = loginEditor( 'ArgumentHttpOtherEditor' );
$assertProbe = static function ( array $view, string $debate, string $parent, string $stage ): void {
	$dom = document( $view['body'] );
	ensure( $view['status'] === 200, 'Combined rename HTTP 200: ' . $stage );
	foreach ( [ $debate, $parent ] as $name ) {
		foreach ( [ 'is-pro', 'is-against' ] as $kind ) {
			$xpath = '//div[contains(@class,"bandeau-en-tete") and contains(@class,"wk-icon-argument") and contains(@class,"' .
				$kind . '")]//a[@title="' . $name . '"]';
			if ( $dom->query( $xpath )->length === 0 ) {
				$banners = [];
				foreach ( $dom->query( '//div[contains(@class,"bandeau-en-tete")]' ) as $banner ) {
					$banners[] = [ $banner->getAttribute( 'class' ), trim( $banner->textContent ) ];
				}
				fwrite( STDERR, 'Actual parent banners (' . $stage . '): ' .
					json_encode( $banners, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n" );
			}
			ensure( $dom->query( $xpath )->length > 0, 'Combined rename banner: ' . $stage . ' / ' . $name . ' / ' . $kind );
		}
	}
	ensure( !str_contains( $view['body'], 'Argument orphelin' ) && !str_contains( $view['body'], 'Orphan argument' ),
		'Combined rename has no orphan banner: ' . $stage );
};
$fragment = static function ( string $name ): array {
	return jsonRequest( [
		'action' => 'wikidebatesreading', 'page' => $name, 'useskin' => 'vector',
	] )['wikidebatesreading'];
};
$fragmentState = static function ( string $name ) use ( $root ): array {
	$key = hash( 'sha256', str_replace( ' ', '_', $name ) );
	$paths = glob( $root . '/reading-cache/*/' . substr( $key, 0, 2 ) . '/' . $key . '/generation' );
	if ( count( $paths ) !== 1 ) {
		return [];
	}
	$path = $paths[0];
	clearstatcache();
	return [ 'generation' => file_get_contents( $path ), 'files' => glob( dirname( $path ) . '/*.cache' ) ];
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
			$cached = [];
			if ( $probe === 'warm' ) {
				// Warm the NEW title between native move and confirmation, so
				// parser and fragment invalidation cannot pass just by changing the key.
				$assertProbe( request( [ 'title' => $new, 'useskin' => $skinName ], $mobile ),
					$debate, $parent, 'native move before confirmation' );
				$fragment( $new );
				$warmFragment = $fragment( $new );
				ensure( $warmFragment['source'] === 'fragment-cache', 'Actual anonymous fragment HIT before confirmation: ' . $new );
				$cached = $fragmentState( $new );
				ensure( !empty( $cached['generation'] ) && !empty( $cached['files'] ), 'Real fragment generation and file exist' );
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
			if ( $cached && $mode === 'combined' ) {
				$invalidated = $fragmentState( $new );
				ensure( !empty( $invalidated['generation'] ) && $invalidated['generation'] !== $cached['generation'] &&
					!$invalidated['files'], 'Reading fragment invalidated before the first return: ' . $new );
			}
		}
		// First actual return, before any API reads or store checks. No JS or purge.
		$firstHeaders = $probe === 'unvisited' ? [] : $probeEditor;
		$assertProbe( request( $destination + [ 'useskin' => $skinName ], $mobile, $firstHeaders ),
			$debate, $parent, $probe . ' / ' . $suffix . ' / first view' );
		if ( $probe === 'warm' ) {
			$fragment( $new );
			ensure( $fragment( $new )['source'] === 'fragment-cache', 'Reading cache repopulates normally after rename' );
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
		$process = proc_open( [ PHP_BINARY, __DIR__ . '/renameTargetsSnapshot.php', $new, $debate, $parent ],
			[ STDIN, [ 'pipe', 'w' ], STDERR ], $pipes );
		ensure( is_resource( $process ), 'Read independent real SMW store' );
		$output = stream_get_contents( $pipes[1] );
		fclose( $pipes[1] );
		ensure( proc_close( $process ) === 0, 'Read-only semantic snapshot succeeds' );
		$stored = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
		foreach ( [ 'arg_pro' => $new, 'arg_con' => $new, 'justif' => $new, 'obj' => $new,
			'parent_debate' => $debate, 'parent_argument' => $parent ] as $property => $title ) {
			ensure( in_array( [ 9, str_replace( ' ', '_', $title ) . '#0##' ], $stored[$property], true ),
				'Real SMW property has canonical value: ' . $property . ' / ' . $title . ' / ' . json_encode( $stored ) );
		}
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
