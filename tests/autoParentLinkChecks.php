<?php

use MediaWiki\Extension\Wikidebates\AutoParentLink;

$invoke = static function ( string $method, mixed ...$args ): mixed {
	return ( new ReflectionMethod( AutoParentLink::class, $method ) )->invoke( null, ...$args );
};

$initializationConfig = [ 'types' => [ 'Pro argument' => [] ] ];
foreach ( [ '42', ' 42 ', '00042' ] as $id ) {
	same( [ 'type' => 'Pro argument', 'parentId' => 42 ],
		$invoke( 'parseInitialisation', 'Pro argument@' . $id, $initializationConfig ), 'Valid decimal parent identity' );
}
same( [ 'type' => 'Pro argument', 'parentId' => PHP_INT_MAX ],
	$invoke( 'parseInitialisation', 'Pro argument@' . PHP_INT_MAX, $initializationConfig ), 'Maximum exact parent identity' );
foreach ( [ '', '0', '000', '-42', '+42', '42.0', '4.2e1', '42x', '42@Other', '4 2',
	(string)PHP_INT_MAX . '0', str_repeat( '9', 100 ) ] as $id ) {
	same( null, $invoke( 'parseInitialisation', 'Pro argument@' . $id, $initializationConfig ),
		'Invalid parent identity must not be coerced: ' . $id );
}

$config = [ 'childPageParam' => 'page', 'childDisplayTitleParam' => 'displayed-title' ];
$contains = static fn( string $text, string $page = 'Argument B' ): bool =>
	$invoke( 'parameterContainsChild', $text, 'Pro argument', $page, $config );
$cases = [
	[ false, '{{Pro argument|page=Argument A|displayed-title=Argument B}}', 'A label is not the target' ],
	[ true, '{{Pro argument|page=Argument B|displayed-title=Other}}', 'Explicit target' ],
	[ true, '{{Pro argument|page=argument_B}}', 'Title normalization' ],
	[ true, '{{Template:Pro_argument|page=Argument B}}', 'Template namespace normalization' ],
	[ true, '{{Pro argument|displayed-title=Argument B}}', 'Legacy label without a page parameter' ],
	[ false, '{{Pro argument|page=|displayed-title=Argument B}}', 'Explicit empty page is not a label' ],
	[ false, "{{Pro argument|page=Argument B\nextra}}", 'A matching prefix is not the whole title' ],
	[ false, '{{Pro argument|page=A}}{{Other|page=Argument B}}', 'No crossing between templates' ],
	[ false, '<!-- {{Pro argument|page=Argument B}} -->', 'No commented child records' ],
	[ false, '<nowiki>{{Pro argument|page=Argument B}}</nowiki>', 'No literal child records' ],
	[ false, '{{Wrapper|nested={{Pro argument|page=Argument B}}}}', 'No nested child records' ],
	[ false, '{{Pro argument|page=Argument B|page=Other}}', 'Last target wins' ],
	[ true, '{{Pro argument|page=Other|page=Argument B}}', 'Last target is recognized' ]
];
foreach ( $cases as [ $expected, $text, $label ] ) {
	same( $expected, $contains( $text ), $label );
}
foreach ( [
	'plain' => 'normal text',
	'comment' => '<!-- }} |fake=1 {{ -->',
	'nowiki' => '<nowiki>}} |fake=1 {{</nowiki>',
	'case and attributes' => '<NOWIKI data-x="a>b">}}|x=1</NOWIKI>',
	'self closing' => '<nowiki />text',
	'parameter' => '{{{name|default}}}',
	'nested parameters' => '{{{one|{{{two|fallback}}}}}}',
	'nested template' => '{{Example|value={{Nested|a=b}}}}',
	'link' => '[[Target|a=b|c]]',
	'UTF-8' => "\u{00e9}\u{00e8} <!-- }} --> \u{03b1} <nowiki>|</nowiki>"
] as $label => $value ) {
	$text = "{{Debate\n|topic=$value\n|pro-arguments=\n|other=keep exactly\n}}";
	$parsed = $invoke( 'parseTopLevelTemplate', $text );
	check( $parsed !== null && $parsed['end'] === strlen( $text ), "Complete template: $label" );
	same( $value, $invoke( 'getParameterValue', $parsed['parts'], 'topic' ), "Preserve value: $label" );
	$block = '{{Pro argument|page=New child}}';
	$parts = $invoke( 'upsertParameterInParts', $parsed['parts'], 'pro-arguments', $block, [] );
	same( str_replace( '|pro-arguments=', '|pro-arguments=' . $block, $text ),
		$invoke( 'joinTemplateParts', $parts ), "Only the requested field changes: $label" );
}
foreach ( [ '<!-- }}', '<nowiki>}}', '{{Nested|missing close', '{{{{dynamic}}}}' ] as $value ) {
	same( null, $invoke( 'parseTopLevelTemplate', '{{Debate|topic=' . $value . '}}' ),
		'Unclosed or ambiguous syntax is refused: ' . $value );
}
$text = "{{Debate\n|topic = Text with trailing spaces  \n|pro-arguments = {{Pro argument|page=Old}}\n|other= value  \n}}\n<!-- outside -->";
$parsed = $invoke( 'parseTopLevelTemplate', $text );
$parts = $invoke( 'upsertParameterInParts', $parsed['parts'], 'pro-arguments', '{{Pro argument|page=New}}', [] );
$updated = substr( $text, 0, $parsed['start'] ) . $invoke( 'joinTemplateParts', $parts ) . substr( $text, $parsed['end'] );
same( str_replace( '{{Pro argument|page=Old}}', "{{Pro argument|page=Old}}\n{{Pro argument|page=New}}", $text ),
	$updated, 'Unrelated whitespace and the suffix remain byte-identical' );
foreach ( [ '{{Debate}}', '{{Debate|topic=Topic}}', "{{Debate\n|topic=Topic\n|other=keep\n}}" ] as $text ) {
	$parsed = $invoke( 'parseTopLevelTemplate', $text );
	$parts = $invoke( 'upsertParameterInParts', $parsed['parts'], 'pro-arguments', '{{Pro argument|page=New}}', [ 'topic', 'pro-arguments', 'other' ] );
	$updated = $invoke( 'joinTemplateParts', $parts );
	$reparsed = $invoke( 'parseTopLevelTemplate', $updated );
	same( '{{Pro argument|page=New}}', $invoke( 'getParameterValue', $reparsed['parts'], 'pro-arguments' ), 'A missing parameter is inserted' );
}
$text = '{{Debate|pro-arguments=Earlier|pro-arguments=Final}}';
$parts = $invoke( 'parseTopLevelTemplate', $text )['parts'];
$parts = $invoke( 'upsertParameterInParts', $parts, 'pro-arguments', '{{Pro argument|page=New}}', [] );
same( "{{Debate|pro-arguments=Earlier|pro-arguments=Final\n{{Pro argument|page=New}}}}", $invoke( 'joinTemplateParts', $parts ),
	'Only the effective duplicate parameter is changed' );
$fr = [ 'childPageParam' => 'page', 'childDisplayTitleParam' => "titre-affich\u{00e9}" ];
check( !$invoke( 'parameterContainsChild', "{{Argument pour|page=Autre|titre-affich\u{00e9}=Cible}}", 'Argument pour', 'Cible', $fr ),
	'French labels are not targets either' );
echo "OK: automatic parent syntax, target identity and byte preservation\n";

foreach ( [ 'fr', 'en' ] as $language ) {
	$config = AutoParentLink::supportedConfig( $language );
	check( $config !== null, 'Explicit relation configuration: ' . $language );
	foreach ( $config['types'] as $type => $relation ) {
		$field = $relation['parameter'];
		$original = '{{' . $relation['parentTemplate'] . "\n|" . $field . "=\n|other= untouched  \n}}\n<!-- suffix -->";
		$plan = AutoParentLink::planLink( $original, 'Existing child', $type, $config );
		same( 'insert', $plan['status'], 'Plan existing child: ' . $type );
		$block = '{{' . $relation['template'] . "\n|" . $config['childPageParam'] . "=Existing child\n}}";
		same( str_replace( '|' . $field . '=', '|' . $field . '=' . $block, $original ),
			$plan['text'], 'Only the requested parent field changes: ' . $type );
		$header = '{{' . $relation['parentTemplate'];
		$first = $header . "\n|" . $field . '=' . $block . "\n}}";
		$nextBlock = '{{' . $relation['template'] . "\n|page=Second child\n}}";
		$second = $header . "\n|" . $field . '=' . $block . $nextBlock . "\n}}";
		foreach ( [ $header . '}}', $header . '|' . $field . '=}}' ] as $compact ) {
			same( [ 'status' => 'insert', 'text' => $first ],
				AutoParentLink::planLink( $compact, 'Existing child', $type, $config ),
				'First relation has canonical line boundaries: ' . $type );
		}
		foreach ( [ $first, $header . '|' . $field . '=' . $block . "\n}}" ] as $source ) {
			$attached = AutoParentLink::planLink( $source, 'Second child', $type, $config );
			same( [ 'status' => 'insert', 'text' => $second ], $attached,
				'Adjacent child blocks and canonical parent header: ' . $type );
			same( [ 'Existing child', 'Second child' ],
				AutoParentLink::relationTargets( $attached['text'], $type, $config ),
				'Formatting preserves both literal graph edges: ' . $type );
		}
		$withSuffix = str_replace( $block, $block . '<!-- note -->', $first ) . "\n<!-- suffix -->";
		same( str_replace( '<!-- note -->', "<!-- note -->\n" . $nextBlock, $withSuffix ),
			AutoParentLink::planLink( $withSuffix, 'Second child', $type, $config )['text'],
			'Existing comment and page suffix are preserved: ' . $type );
		same( str_replace( $block, $block . $nextBlock, $plan['text'] ),
			AutoParentLink::planLink( $plan['text'], 'Second child', $type, $config )['text'],
			'No changes to other fields or their whitespace: ' . $type );
		same( [ 'status' => 'already-linked' ],
			AutoParentLink::planLink( $plan['text'], 'existing_child', $type, $config ),
			'Idempotent second attachment: ' . $type );
		same( [ 'status' => 'invalid-parent' ],
			AutoParentLink::planLink( '{{Other}}', 'Existing child', $type, $config ),
			'Wrong parent model refused: ' . $type );
	}
	same( [ 'status' => 'invalid-input' ],
		AutoParentLink::planLink( '{{Other}}', 'Existing child', 'Unknown relation', $config ),
		'Unknown relation refused' );
}
same( null, AutoParentLink::supportedConfig( 'de' ), 'Unsupported schema does not guess French names' );
echo "OK: shared parent link plans for all eight supported relations\n";

foreach ( [ 'fr', 'en' ] as $language ) {
	$config = AutoParentLink::supportedConfig( $language );
	foreach ( $config['types'] as $type => $relation ) {
		$field = $relation['parameter'];
		$root = $relation['parentTemplate'];
		$template = $relation['template'];
		$base = '{{' . $root . '|' . $field . '=';
		$block = '{{' . $template . '|page=Child|'
			. $config['childDisplayTitleParam'] . '=Other label}}';
		same( [ 'Child' ], AutoParentLink::relationTargets( $base . $block . '}}', $type, $config ),
			'Read actual target, not displayed label: ' . $type );
		same( [ 'Child' ], AutoParentLink::relationTargets( $base . '<!-- ignored -->' . $block . '}}', $type, $config ),
			'Comments are not edges: ' . $type );
		same( [], AutoParentLink::relationTargets( $base . '}}', $type, $config ), 'Empty relation' );
		foreach ( [ '{{Other|page=Child}}', '{{#if:1|' . $block . '}}', 'unverified ' . $block,
			'{{' . $template . '|page={{Dynamic}}}}', '{{' . $template . '|page=}}' ] as $bad ) {
			same( null, AutoParentLink::relationTargets( $base . $bad . '}}', $type, $config ),
				'Unknown or dynamic edge refused' );
		}
	}
}
foreach ( [ 'fr', 'en' ] as $language ) {
	$config = AutoParentLink::supportedConfig( $language );
	$both = '{{Argument|objections={{Objection|page=42}}|justifications={{Justification|page=A}}{{Justification|page=42}}}}';
	same( [ 'A', '42', '42' ], AutoParentLink::argumentTargets( $both, $config ),
		'One scan preserves role order, numeric names and duplicates' );
	same( [], AutoParentLink::argumentTargets( '{{Argument}}', $config ), 'Verified leaf' );
	same( null, AutoParentLink::argumentTargets( str_replace( 'Objection|', 'Other|', $both ), $config ),
		'An invalid second role rejects the entire list' );
}
echo "OK: literal graph relations share the insertion contract\n";

foreach ( [ 'fr', 'en' ] as $language ) {
	$config = AutoParentLink::supportedConfig( $language );
	$field = $config['initializationParam'];
	$type = array_key_first( $config['types'] );
	$base = '{{' . $config['argumentTemplate'];
	$suffix = '|' . $config['orderArgument'][1] . "= Keep this spacing  \n}}\n<!-- suffix -->";
	$value = $type . '@42';
	$expected = $base . '|' . $field . '=' . $value . "\n" . $suffix;
	same( $expected, AutoParentLink::initialiseNewArgument( $base . $suffix, 42, $type, $config ),
		'Missing initialization inserted without touching other fields: ' . $language );
	$empty = $base . '|' . $field . "=\n" . $suffix;
	same( $expected, AutoParentLink::initialiseNewArgument( $empty, 42, $type, $config ),
		'Empty initialization is filled' );
	same( $expected, AutoParentLink::initialiseNewArgument( $expected, 42, $type, $config ),
		'Existing correct initialization is idempotent' );
	same( null, AutoParentLink::initialiseNewArgument( $base . '|' . $field . '=Other@12' . $suffix, 42, $type, $config ),
		'Conflicting initialization is rejected' );
	same( null, AutoParentLink::initialiseNewArgument( '{{Other}}', 42, $type, $config ),
		'Unexpected form-generated template is rejected' );
}
echo "OK: creation handoff initialization uses the existing parent link schema\n";
