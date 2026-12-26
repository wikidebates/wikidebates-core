<?php

/**
 * Synthetic compound stress profile calibrated with anonymous topology counts
 * from the archived 5 December FR/EN graph reports. Parent count p99: 5/4;
 * shortest debate distance p99 among reachable multi-parent arguments: 6/8.
 * Combining these marginal percentiles is a deliberate stress case, not a
 * claim of their joint frequency. No real identifiers, titles or text enter CI.
 * The two engines use EXACTLY the same bottom-up ordered wikitext here.
 */
function wdMatchedCorpusStress( string $language, array $config ): array {
	check( in_array( $language, [ 'fr', 'en' ], true ) &&
		getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) === '1' &&
		getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) === '1' &&
		getenv( 'CI' ) === 'true' && getenv( 'GITHUB_ACTIONS' ) === 'true',
		'Calibrated stress profile is isolated CI-only' );
	$parents = $language === 'fr' ? 5 : 4;
	$depth = $language === 'fr' ? 6 : 8;
	$role = $config['types'][$language === 'fr' ? 'Argument pour' : 'Pro argument'];
	$leaf = 'WD matched stress leaf';
	$pages = [ $leaf => '{{Argument}}' ];
	$direct = $roots = [];
	for ( $branch = 1; $branch <= $parents; $branch++ ) {
		$child = $leaf;
		for ( $level = 1; $level < $depth; $level++ ) {
			$title = "WD matched stress branch $branch level $level";
			$pages[$title] = '{{Argument|justifications={{Justification|page=' . $child . '}}}}';
			if ( $level === 1 ) { $direct[] = $title; }
			$child = $title;
		}
		$title = "WD matched stress debate $branch";
		$pages[$title] = '{{' . $config['debateTemplate'] . '|' . $role['parameter'] .
			'={{' . $role['template'] . '|page=' . $child . '}}}}';
		$roots[] = $title;
	}
	same( 1 + $parents * $depth, count( $pages ), 'Exact compound stress page count' );
	same( $parents, count( $direct ), 'All direct parents' );
	same( $parents, count( $roots ), 'All reachable debate roots' );
	// The long-standing historical and native renderer policy selects every
	// root within 3 edges, or a single nearest debate when none is nearby.
	// All these roots are equally distant: title order selects the first.
	return [ 'leaf' => $leaf, 'pages' => $pages, 'direct' => $direct,
		'roots' => $roots, 'depth' => $depth, 'required' => [ ...$direct, $roots[0] ],
		'excluded' => array_slice( $roots, 1 ) ];
}
