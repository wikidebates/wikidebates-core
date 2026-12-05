<?php

/** Phase one: use the existing confirmation path with combined target/label updates. */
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
	foreach ( $probe === 'warm' ? [ ' corrected', ' final' ] : [ ' corrected' ] as $suffix ) {
		$new = $prefix . $suffix;
		$before = [];
		foreach ( [ $debate, $parent ] as $name ) {
			$before[$name] = revision( $name, $probeEditor );
		}
		$moved = moveArgument( $old, $new, $probeEditor, $mobile );
		// Native MovePage records a null revision; the follow-up must not add another.
		$movedChild = revision( $new, $probeEditor );
		ensure( $movedChild['pageid'] === $original['pageid'] && $movedChild['text'] === $original['text'],
			'Native rename retains child identity and content' );
		$doc = document( $moved['body'] );
		$values = formFields( $doc, 'wk-rename-form' );
		$ids = array_map( 'intval', $values['parents'] ?? [] );
		$expectedIds = array_column( $before, 'pageid' );
		sort( $ids );
		sort( $expectedIds );
		ensure( $ids === $expectedIds, 'Both multi-role parents offered in one proposal: ' . $probe );
		$action = $doc->query( '//form[@id="wk-rename-form"]' )->item( 0 )->getAttribute( 'action' );
		parse_str( (string)parse_url( $action, PHP_URL_QUERY ), $query );
		$saved = request( $query, $mobile, $probeEditor, $values );
		$destination = redirectParams( $saved );
		ensure( $saved['status'] === 303 && str_replace( '_', ' ', $destination['title'] ?? '' ) === $new,
			'Combined target and label edits return directly to moved argument' );
		// First actual return, before any API reads or store checks. No JS or purge.
		$assertProbe( request( $destination + [ 'useskin' => $skinName ], $mobile, $probeEditor ),
			$debate, $parent, $probe . ' / ' . $suffix . ' / first authenticated view' );
		foreach ( [ [], $probeEditor ] as $headers ) {
			foreach ( [ false, true ] as $otherMobile ) {
				$assertProbe( request( $destination + [ 'useskin' => $otherMobile ? 'minerva' : 'vector-2022' ],
					$otherMobile, $headers ), $debate, $parent, $probe . ' / both skins and sessions' );
			}
		}
		foreach ( $before as $name => $record ) {
			$after = revision( $name, $probeEditor );
			$expected = str_replace( [ "|page=$old\n|$label=$old\n", "|page=$alias\n|$label=$old\n" ],
				"|page=$new\n|$label=$new\n", $record['text'] );
			ensure( $after['text'] === $expected && $after['revid'] !== $record['revid'],
				'Both parameters updated byte-for-byte, including historical alias: ' . $name );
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
		echo 'Combined rename verified: ' . $lang . ' / ' . ( getenv( 'WD_ARGUMENT_HTTP_DB' ) ?: 'sqlite' ) .
			' / ' . $probe . ' / ' . $suffix . "\n";
		$old = $new;
	}
}
