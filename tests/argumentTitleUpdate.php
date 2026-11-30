<?php

use MediaWiki\Extension\Wikidebates\ArgumentTitleUpdate;
use MediaWiki\Extension\Wikidebates\AutoParentLink;

require __DIR__ . '/bootstrap.php';

foreach ( [ 'fr', 'en' ] as $lang ) {
	$config = AutoParentLink::supportedConfig( $lang );
	$old = 'Une émission mal orthographiée';
	$new = 'Des émissions bien orthographiées';
	$page = $config['childPageParam'];
	$label = $config['childDisplayTitleParam'];
	$matches = static fn ( string $name ): bool => in_array( $name, [ $old, $new, 'Ancienne redirection' ], true );
	foreach ( $config['types'] as $role => $map ) {
		$root = $map['parentTemplate'];
		$field = $map['parameter'];
		$child = $map['template'];
		$block = static fn ( string $p, string $l ): string => '{{' . $child .
			"\n|" . $page . '=' . $p . "\n|" . $label . ' = ' . $l . " \n}}";
		$eligible = $block( $old, $old );
		$alias = $block( 'Ancienne redirection', $old );
		$custom = $block( $old, 'Titre personnalisé' );
		$unrelated = $block( 'Autre page', $old );
		$missing = '{{' . $child . '|' . $label . '=' . $old . '}}';
		$empty = $block( '', $old );
		$duplicate = '{{' . $child . '|' . $page . '=' . $old . '|' . $page . '=Autre page|' . $label . '=' . $old . '}}';
		$duplicateLabel = '{{' . $child . '|' . $page . '=' . $old . '|' . $label . '=' . $old .
			'|' . $label . '=' . $old . '}}';
		$marked = $block( $old, "''" . $old . "''" );
		$comment = '<!-- ' . $eligible . ' -->';
		$nowiki = '<nowiki>' . $eligible . '</nowiki>';
		$wrongRole = '{{Other template|' . $page . '=' . $old . '|' . $label . '=' . $old . '}}';
		$outside = '|other=' . $eligible . "\n}}\n" . $eligible;
		$prefix = '{{' . $root . "\n|" . $field . "=\n";
		$list = [ $eligible, $alias, $eligible, $custom, $unrelated, $missing, $empty,
			$duplicate, $duplicateLabel, $marked, $comment, $nowiki, $wrongRole ];
		$text = $prefix . implode( "\n", $list ) . "\n" . $outside;
		$list[0] = $block( $old, $new );
		$list[1] = $block( 'Ancienne redirection', $new );
		$list[2] = $block( $old, $new );
		$expected = $prefix . implode( "\n", $list ) . "\n" . $outside;
		$plan = ArgumentTitleUpdate::plan( $text, $old, $new, $config, $matches );
		same( $expected, $plan['text'], "$lang/$child preserves all unrelated bytes" );
		same( 3, $plan['changed'], "$lang/$child all explicit occurrences" );
		same( [ $role ], $plan['roles'], "$lang/$child one edited role despite multiple occurrences" );
		same( 2, $plan['customized'], "$lang/$child custom labels preserved" );
		same( 0, ArgumentTitleUpdate::plan( $expected, $old, $new, $config, $matches )['changed'],
			"$lang/$child idempotent" );
		foreach ( [
			$prefix . $eligible . "\n|" . $field . '=' . $eligible . '}}',
			$prefix . $eligible . "\n{{#if:1|x}}\ntext}}",
			$prefix . $eligible . "\n",
			$prefix . $missing . '}}',
			$prefix . $empty . '}}',
			$prefix . $unrelated . '}}',
			$prefix . $block( $old, strtolower( $old ) ) . '}}',
		] as $unsafe ) {
			$plan = ArgumentTitleUpdate::plan( $unsafe, $old, $new, $config, $matches );
			same( $unsafe, $plan['text'], "$lang/$child uncertain or nonmatching source ignored" );
			same( 0, $plan['changed'], "$lang/$child no update" );
			same( [], $plan['roles'], "$lang/$child no edited roles" );
		}
		foreach ( [ 'a{{b}}', "a''b", 'a__b', 'a~~~b', 'a&amp;b', "a\nb", 'a|b' ] as $unsafe ) {
			same( 0, ArgumentTitleUpdate::plan( $text, $old, $unsafe, $config, $matches )['changed'],
				"$lang/$child unsafe replacement ignored" );
		}
	}
	// A second field with a customized label is not an edited section.
	$maps = array_values( array_filter( $config['types'],
		static fn ( array $map ): bool => $map['order'] === 'argument' ) );
	$roles = array_keys( array_filter( $config['types'],
		static fn ( array $map ): bool => $map['order'] === 'argument' ) );
	$relation = static fn ( array $map, string $display ): string =>
		'|' . $map['parameter'] . '={{' . $map['template'] . '|' . $page . '=' . $old .
			'|' . $label . '=' . $display . '}}';
	$one = '{{' . $config['argumentTemplate'] . $relation( $maps[0], $old ) .
		$relation( $maps[1], 'Customized' ) . '}}';
	$both = '{{' . $config['argumentTemplate'] . $relation( $maps[0], $old ) .
		$relation( $maps[1], $old ) . '}}';
	same( [ $roles[0] ], ArgumentTitleUpdate::plan( $one, $old, $new, $config, $matches )['roles'],
		"$lang only the actually modified role is recorded" );
	$plan = ArgumentTitleUpdate::plan( $both, $old, $new, $config, $matches );
	same( $roles, $plan['roles'], "$lang both modified roles are recorded" );
	same( 2, $plan['changed'], "$lang both sections updated in one revision" );
}
foreach ( [
	[ 'Les chrétiens ont été principalement été persécutés', 'Les chrétiens ont été principalement persécutés',
		[ 'prefix' => 'Les chrétiens ont été principalement ', 'old' => 'été ', 'new' => '', 'suffix' => 'persécutés' ] ],
	[ 'Une émmision', 'Une émission',
		[ 'prefix' => 'Une ém', 'old' => 'mi', 'new' => 'is', 'suffix' => 'sion' ] ],
	[ 'Une émission', 'Une émission importante',
		[ 'prefix' => 'Une émission', 'old' => '', 'new' => ' importante', 'suffix' => '' ] ],
	[ 'e' . "\u{0301}", 'e',
		[ 'prefix' => '', 'old' => 'e' . "\u{0301}", 'new' => 'e', 'suffix' => '' ] ],
	[ 'Même titre', 'Même titre',
		[ 'prefix' => 'Même titre', 'old' => '', 'new' => '', 'suffix' => '' ] ],
	[ 'A & B', 'C & D',
		[ 'prefix' => '', 'old' => 'A & B', 'new' => 'C & D', 'suffix' => '' ] ],
] as [ $old, $new, $expected ] ) {
	$diff = ArgumentTitleUpdate::comparison( $old, $new );
	same( $expected, $diff, "Unicode comparison: $old → $new" );
	same( $old, $diff['prefix'] . $diff['old'] . $diff['suffix'], 'Old title remains exact' );
	same( $new, $diff['prefix'] . $diff['new'] . $diff['suffix'], 'New title remains exact' );
}
echo "Argument title update: FR/EN, all four roles, literal-only and byte-preserving.\n";
