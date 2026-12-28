<?php

use MediaWiki\Extension\Wikidebates\ArgumentDisplayedTitlePolicy;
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
		$combined = $list;
		foreach ( [ 0, 1, 2 ] as $i ) {
			$combined[$i] = $block( $new, $new );
		}
		$combined[3] = $block( $new, 'Titre personnalisé' );
		$combined[9] = $block( $new, "''" . $old . "''" );
		$combinedPlan = ArgumentTitleUpdate::plan( $text, $old, $new, $config, $matches, true );
		$technical = $combined;
		foreach ( [ 0, 1, 2 ] as $i ) {
			$technical[$i] = $block( $new, $old );
		}
		$technicalPlan = ArgumentTitleUpdate::plan( $text, $old, $new, $config, $matches, true, false );
		same( $prefix . implode( "\n", $technical ) . "\n" . $outside, $technicalPlan['text'],
			"$lang/$child technical-only rewrite preserves all labels" );
		same( 0, $technicalPlan['labelsChanged'], "$lang/$child no editorial change" );
		same( 5, $technicalPlan['targetsChanged'], "$lang/$child all unambiguous targets rewritten" );
		$daily = ArgumentTitleUpdate::canonicalTargets( $text, $config,
			static fn ( string $page ): ?string => match ( $page ) {
				$old => $new,
				'Ancienne redirection' => 'Another canonical title',
				default => null,
			} );
		$dailyExpected = $technical;
		$dailyExpected[1] = $block( 'Another canonical title', $old );
		same( $prefix . implode( "\n", $dailyExpected ) . "\n" . $outside, $daily['text'],
			"$lang/$child maintenance changes several different targets without changing a label" );
		same( 5, $daily['targetsChanged'], "$lang/$child maintenance counts literal targets" );
		same( 0, $daily['labelsChanged'], "$lang/$child maintenance never changes labels" );
		same( 0, ArgumentTitleUpdate::canonicalTargets( $daily['text'], $config,
			static fn ( string $page ): ?string => null )['changed'], "$lang/$child maintenance is idempotent" );
		same( 3, $combinedPlan['labelsChanged'], "$lang/$child only exact explicit labels rewritten" );
		foreach ( [ "|$page=$old", "|$page=$old|$label= " ] as $raw ) {
			$source = $prefix . '{{' . $child . $raw . '}}}}';
			same( str_replace( "|$page=$old", "|$page=$new", $source ),
				ArgumentTitleUpdate::plan( $source, $old, $new, $config, $matches, true, false )['text'],
				"$lang/$child absent or empty displayed title stays absent or empty" );
		}
		same( $prefix . implode( "\n", $combined ) . "\n" . $outside, $combinedPlan['text'],
			"$lang/$child experimental combined update preserves all unrelated bytes" );
		same( 5, $combinedPlan['changed'], "$lang/$child combined update counts relations, not fields" );
		// A missing/empty label is the literal source page, including a historical alias.
		foreach ( [ $old, 'Ancienne redirection' ] as $target ) {
			foreach ( [ '', "|$label= " ] as $optional ) {
				$source = $prefix . '{{' . $child . "|$page=$target" . $optional . '}}}}';
				$selected = ArgumentTitleUpdate::plan( $source, $old, $new, $config, $matches, true, true, true );
				same( str_replace( "|$page=$target", "|$page=$new", $source ), $selected['text'],
					"$lang/$child selected automatic title follows the new page" );
				same( 1, $selected['labelsChanged'], "$lang/$child automatic title is offered for confirmation" );
				$expectedKeep = $prefix . '{{' . $child . "|$page=$new|$label=$target" .
					( $optional !== '' ? ' ' : '' ) . '}}}}';
				$kept = ArgumentTitleUpdate::canonicalTargets( $source, $config, static fn () => $new );
				same( $expectedKeep, $kept['text'], "$lang/$child deferred canonicalization pins the exact old label" );
				same( 1, $kept['targetsChanged'], "$lang/$child canonical target updated" );
				same( 0, ArgumentTitleUpdate::canonicalTargets( $kept['text'], $config,
					static fn () => $new )['changed'], "$lang/$child deferred rewrite is idempotent" );
			}
		}
		$source = $prefix . '{{' . $child . "\n|$page=$old\n|other=keep\n}}}}";
		$expectedKeep = str_replace( "|$page=$old\n", "|$page=$new\n|$label=$old\n", $source );
		same( $expectedKeep, ArgumentTitleUpdate::canonicalTargets( $source, $config,
			static fn () => $new )['text'], "$lang/$child adds label in source order without touching other fields" );
		$warning = $config['childWarningsParam'];
		$withWarning = $prefix . '{{' . $child . "\n|$page =  $old \n|$label = $old \n|$warning=Warning {{Other}}\n}}" . "\n}}";
		$expectedWarning = str_replace( [ "  $old \n", "= $old \n" ], [ "  $new \n", "= $new \n" ], $withWarning );
		same( $expectedWarning, ArgumentTitleUpdate::plan( $withWarning, $old, $new, $config, $matches, true )['text'],
			"$lang/$child combined update preserves warning and surrounding whitespace" );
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
	// A dense field exercises reconstruction with many replacements of
	// different byte lengths, comments, protected text and skipped children.
	$map = reset( $config['types'] );
	$entry = static fn ( string $target, string $display ): string =>
		'{{' . $map['template'] . "\n|$page=$target\n|$label=$display\n}}";
	$prefix = '{{' . $map['parentTemplate'] . "\n|" . $map['parameter'] . "=\n";
	$source = [];
	$expected = [];
	for ( $i = 0; $i < 300; $i++ ) {
		$target = $i % 3 === 0 ? $old : 'Ancienne redirection';
		$source[] = $entry( $target, $old );
		$expected[] = $entry( $target, $new );
		$unchanged = "\n<!-- " . $entry( $old, $old ) . " -->\n" .
			'<nowiki>' . $entry( $old, $old ) . '</nowiki>' . "\n" . $entry( 'Other', $old ) .
			"\n" . $entry( $old, 'Customized' ) . "\n";
		$source[] = $unchanged;
		$expected[] = $unchanged;
	}
	$text = $prefix . implode( "\n", $source ) . "\n}}";
	$plan = ArgumentTitleUpdate::plan( $text, $old, $new, $config, $matches );
	same( $prefix . implode( "\n", $expected ) . "\n}}", $plan['text'], "$lang dense field preserves every unchanged byte" );
	same( 300, $plan['changed'], "$lang dense field change count" );
	same( 300, $plan['customized'], "$lang dense field customized count" );
	// An explicit name is not a displayed title, even when both match.
	$name = $lang === 'fr' ? 'nom' : 'name';
	foreach ( $config['types'] as $map ) {
		$prefix = '{{' . $map['parentTemplate'] . '|' . $map['parameter'] . '={{' . $map['template'];
		foreach ( [
			[ "|$page=$old|$label=$old|$name=$old", "|$page=$old|$label=$new|$name=$old", 1 ],
			[ "|$page=$old|$label=Custom|$name=$old", "|$page=$old|$label=Custom|$name=$old", 0 ],
			[ "|$page=$old|$name=$old", "|$page=$old|$name=$old", 0 ],
		] as [ $before, $after, $changed ] ) {
			$plan = ArgumentTitleUpdate::plan( $prefix . $before . '}}}}', $old, $new, $config, $matches );
			same( $prefix . $after . '}}}}', $plan['text'], "$lang preserve name fields" );
			same( $changed, $plan['changed'], "$lang count displayed titles only" );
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
// Migration is a separate, conservative operation, not a rename.
foreach ( [ 'fr', 'en' ] as $lang ) {
	$config = AutoParentLink::supportedConfig( $lang );
	$p = $config['childPageParam'];
	$l = $config['childDisplayTitleParam'];
	$w = $config['childWarningsParam'];
	$direct = 'Un titre direct';
	$resolve = static fn ( string $name ): ?string => match ( $name ) {
		$direct => $direct,
		'Alias' => $direct,
		default => null,
	};
	foreach ( $config['types'] as $map ) {
		$prefix = '{{' . $map['parentTemplate'] . "\n|" . $map['parameter'] . "=\n";
		$block = static fn ( string $raw ): string => '{{' . $map['template'] . $raw . '}}';
		$eligible = $block( "\n|$p=$direct\n|$l = $direct \n|$w=Keep {{Nested}}\n" );
		$omitted = $block( "\n|$p=$direct\n|$w=Keep {{Nested}}\n" );
		// Owner's exact layout: parameter pipes remain at column one.
		$single = $prefix . $block( "\n|$p=$direct\n|$l=$direct\n" ) . "\n}}";
		$singleExpected = $prefix . $block( "\n|$p=$direct\n" ) . "\n}}";
		same( $singleExpected, ArgumentTitleUpdate::redundantDisplayedTitles( $single, $config, $resolve )['text'],
			"$lang migration must not introduce indentation before page= or closing braces" );
		$preserved = [
			$block( "|$p=Alias|$l=Alias" ),
			$block( "|$p=Missing|$l=Missing" ),
			$block( "|$p=$direct|$l=Custom" ),
			$block( "|$p=$direct|$l=" ),
			$block( "|$p=$direct" ),
			$block( "|$p=$direct|$l=$direct|$l=$direct" ),
			$block( "|$p=$direct|$p=$direct|$l=$direct" ),
			$block( "|$p=$direct|$l=$direct|other=preserve" ),
			$block( "|$p=$direct|$l=$direct<!-- keep -->" ),
			$block( "|$p=$direct|$l=''$direct''" ),
			$block( "|$l=$direct" ),
			$block( "|$p=$direct|$l=$direct|$w=a|$w=b" ),
			$block( "|$p=$direct|$l=$direct\0" ),
			'<!-- ' . $eligible . ' -->',
			'<nowiki>' . $eligible . '</nowiki>',
			'{{Other template|' . $p . '=' . $direct . '|' . $l . '=' . $direct . '}}',
		];
		$outside = "\n|other=" . $eligible . "\n}}\n" . $eligible;
		$source = $prefix . $eligible . "\n" . implode( "\n", $preserved ) . "\n" . $eligible . $outside;
		$expected = $prefix . $omitted . "\n" . implode( "\n", $preserved ) . "\n" . $omitted . $outside;
		$result = ArgumentTitleUpdate::redundantDisplayedTitles( $source, $config, $resolve );
		same( $expected, $result['text'], "$lang migration preserves every other byte" );
		same( 2, $result['labelsChanged'], "$lang migration removes explicit equal labels only" );
		same( 0, $result['targetsChanged'], "$lang migration never changes targets" );
		same( 2, $result['audit']['unverifiedEqual'], "$lang alias and missing target are not proof" );
		check( $result['audit']['ambiguousRelations'] >= 6, "$lang ambiguous relations reported" );
		same( 0, ArgumentTitleUpdate::redundantDisplayedTitles( $result['text'], $config, $resolve )['changed'],
			"$lang migration is idempotent" );
		$ambiguous = $prefix . $eligible . "\n|" . $map['parameter'] . '=' . $eligible . '}}';
		$plan = ArgumentTitleUpdate::redundantDisplayedTitles( $ambiguous, $config, $resolve );
		same( $ambiguous, $plan['text'], "$lang duplicate relation parameter preserved" );
		same( 1, $plan['audit']['ambiguousFields'], "$lang duplicate relation parameter reported" );
		$dynamic = $prefix . $eligible . "{{#if:1|x}}\ntext}}";
		$plan = ArgumentTitleUpdate::redundantDisplayedTitles( $dynamic, $config, $resolve );
		same( $dynamic, $plan['text'], "$lang dynamic relation list preserved" );
		same( 1, $plan['audit']['ambiguousFields'], "$lang dynamic relation list reported" );
	}
}


/** Form-generated literal fallbacks are omission-safe, independently of target existence. */
foreach ( [ 'fr', 'en' ] as $lang ) {
	$config = AutoParentLink::supportedConfig( $lang );
	$p = $config['childPageParam'];
	$l = $config['childDisplayTitleParam'];
	$editable = [ $p => [ 'tokens' ], $l => [ 'textarea' ] ];
	$raw = 'An old literal page alias';
	$params = [
		[ 'name' => $p, 'value' => $raw ],
		[ 'name' => $l, 'value' => $raw ],
	];
	$marker = [ ArgumentDisplayedTitlePolicy::MARKER => json_encode( [ 'page' => $raw, 'label' => $raw ] ) ];
	$noLookup = static function ( string $name ): ?array {
		throw new RuntimeException( 'A generated literal label must not resolve its target' );
	};
	foreach ( array_keys( $config['types'] ) as $child ) {
		same( [ 'status' => 'omit', 'omit' => 1 ],
			ArgumentDisplayedTitlePolicy::plan( $child, $params, $editable, $marker, $config, $noLookup ),
			"$lang/$child generated literal label omitted without a lookup" );
		same( [ 'status' => 'keep', 'omit' => null ],
			ArgumentDisplayedTitlePolicy::plan( $child, $params, $editable, [], $config,
				static fn () => [ 'status' => 'redirect', 'canonical' => 'Destination title' ] ),
			"$lang/$child stored equal alias remains explicit" );
		$custom = $params;
		$custom[1]['value'] = 'Custom wording';
		same( [ 'status' => 'keep', 'omit' => null ],
			ArgumentDisplayedTitlePolicy::plan( $child, $custom, $editable, $marker, $config, $noLookup ),
			"$lang/$child stale marker never removes unrelated editorial wording" );
	}
}

echo "Argument title update: FR/EN, all four roles, literal-only and byte-preserving.\n";
