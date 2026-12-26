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
	$required = [];
	for ( $branch = 1; $branch <= $parents; $branch++ ) {
		$child = $leaf;
		for ( $level = 1; $level < $depth; $level++ ) {
			$title = "WD matched stress branch $branch level $level";
			$pages[$title] = '{{Argument|justifications={{Justification|page=' . $child . '}}}}';
			if ( $level === 1 ) { $required[] = $title; }
			$child = $title;
		}
		$title = "WD matched stress debate $branch";
		$pages[$title] = '{{' . $config['debateTemplate'] . '|' . $role['parameter'] .
			'={{' . $role['template'] . '|page=' . $child . '}}}}';
		$required[] = $title;
	}
	same( 1 + $parents * $depth, count( $pages ), 'Exact compound stress page count' );
	same( 2 * $parents, count( $required ), 'All direct parents and debate roots required' );
	return [ 'leaf' => $leaf, 'pages' => $pages, 'required' => $required ];
}
