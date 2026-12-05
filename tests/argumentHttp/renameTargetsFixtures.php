<?php

/** Native renderer fixtures: direct and historical alias targets, all four roles. */
foreach ( [ 'warm', 'unvisited' ] as $probe ) {
	$prefix = 'WD rename target ' . $probe;
	$child = $prefix . ' child';
	$alias = $prefix . ' alias';
	$parent = $prefix . ' parent';
	$debate = $prefix . ' debate';
	$maps = array_values( $config['types'] );
	$label = $config['childDisplayTitleParam'];
	$block = static fn ( int $role, string $target, string $display ): string =>
		'{{' . $maps[$role]['template'] . "\n|page=$target\n|$label=$display\n}}";
	$field = static fn ( int $role, string $blocks ): string =>
		"\n|" . $maps[$role]['parameter'] . "=\n" . $blocks;
	fsSave( $child, '{{' . $config['argumentTemplate'] . '|' . $summary . '=Target rewrite fixture}}' );
	fsSave( $alias, '#REDIRECT [[' . $child . ']]' );
	fsFlush();
	// Include a direct reference in each role, in addition to the alias.
	// An alias-only inverse printout may retain its literal name in SMW.
	$parentSource = '{{' . $config['argumentTemplate'] . '|' . $summary . '=Parent fixture' .
		$field( 2, $block( 2, $child, $child ) ) .
		$field( 3, $block( 3, $child, $child ) . "\n" . $block( 3, $alias, $child ) ) . "\n}}";
	fsSave( $parent, $parentSource );
	fsFlush();
	fsSave( $debate, '{{' . $config['debateTemplate'] .
		$field( 0, $block( 0, $parent, $parent ) . "\n" . $block( 0, $child, $child ) ) .
		$field( 1, $block( 1, $child, $child ) . "\n" . $block( 1, $alias, $child ) ) . "\n}}" );
	$other = $prefix . ' other canonical';
	$otherAlias = $prefix . ' other alias';
	fsSave( $other, '{{' . $config['argumentTemplate'] . '|' . $summary . '=Other historical argument}}' );
	fsSave( $otherAlias, '#REDIRECT [[' . $other . ']]' );
	fsFlush();
	$warning = $config['childWarningsParam'];
	$otherBlock = substr( $block( 0, $otherAlias, 'Another contextual title' ), 0, -2 ) . "|$warning=Warning fixture\n}}";
	fsSave( $prefix . ' custom debate', '{{' . $config['debateTemplate'] .
		$field( 0, $block( 0, $alias, 'Contextual title' ) . "\n" . $otherBlock ) . "\n}}" );
	fsFlush();
	// Finish the initial graph in dependency order, as in the existing
	// semantic fixtures. These are fixture edits, BEFORE the experiment.
	// No purge or manual update is allowed after the move/confirmation.
	fsSave( $parent, str_replace( '=Parent fixture', '=Linked parent fixture', $parentSource ) );
	fsFlush();
	fsSave( $child, '{{' . $config['argumentTemplate'] . '|' . $summary . '=Linked target rewrite fixture}}' );
	fsFlush();
	$baseline = [];
	foreach ( [ 'arg_pro' => $debate, 'arg_con' => $debate, 'justif' => $parent, 'obj' => $parent,
		'parent_debate' => $child, 'parent_argument' => $child ] as $key => $title ) {
		$baseline[$key] = fsValues( $title, $prop( $key ) );
	}
	echo 'Initial SMW graph (' . $lang . '/' . $probe . '): ' .
		json_encode( $baseline, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
}
