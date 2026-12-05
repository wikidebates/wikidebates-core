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
	fsSave( $parent, '{{' . $config['argumentTemplate'] . '|' . $summary . '=Parent fixture' .
		$field( 2, $block( 2, $child, $child ) ) . $field( 3, $block( 3, $alias, $child ) ) . "\n}}" );
	fsSave( $debate, '{{' . $config['debateTemplate'] .
		$field( 0, $block( 0, $parent, $parent ) . "\n" . $block( 0, $child, $child ) ) .
		$field( 1, $block( 1, $alias, $child ) ) . "\n}}" );
	fsFlush();
}
