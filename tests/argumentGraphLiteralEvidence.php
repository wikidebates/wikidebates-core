<?php

require __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence as Literal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSyntaxInventory;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\Extension\Wikidebates\AutoParentLink;

$normalize = static fn ( string $raw ): ?string => $raw === '' ? null : str_replace( ' ', '_', $raw );
foreach ( [ 'fr', 'en' ] as $language ) {
	$config = AutoParentLink::supportedConfig( $language );
	$debate = $config['debateTemplate'];
	$pro = $language === 'fr' ? 'arguments-pour' : 'pro-arguments';
	$con = $language === 'fr' ? 'arguments-contre' : 'con-arguments';
	$label = $config['childDisplayTitleParam'];
	$warnings = $config['childWarningsParam'];
	$wrap = static fn ( string $body ): string => '<noinclude>Documentation {{#template_params:|page}}</noinclude><includeonly>' .
		$body . '</includeonly>';
	$argumentModel = $wrap( "{{#argument:render\n\t| justifications = {{{justifications|}}}\n\t| objections = {{{objections|}}}\n}}" );
	$debateModel = $wrap( "{{#debate:render\n\t| pro-arguments = " . '{{{' . $pro . '|}}}' .
		"\n\t| con-arguments = " . '{{{' . $con . '|}}}' . "\n}}" );
	check( Literal::verifyDefinition( $language, 'Argument', $argumentModel ), 'Direct argument forwarding recognized' );
	check( Literal::verifyDefinition( $language, $debate, $debateModel ), 'Localized debate forwarding recognized' );
	$childModel = $wrap( '{{{page|}}}⟬{{{' . $label . '|}}}⟬{{{' . $warnings . '|}}}⟭' );
	foreach ( $config['types'] as $type ) {
		check( Literal::verifyDefinition( $language, $type['template'], $childModel ), 'Actual serializer shape recognized' );
		check( !Literal::verifyDefinition( $language, $type['template'], str_replace( '{{{page|}}}', '{{{other|}}}', $childModel ) ),
			'Changed page field rejected' );
	}
	check( !Literal::verifyDefinition( $language, 'Argument',
		str_replace( '{{{justifications|}}}', '{{#if:1|{{{justifications|}}}}}', $argumentModel ) ),
		'Dynamic list forwarding refused' );
	check( !Literal::verifyDefinition( $language, 'Argument',
		str_replace( '| objections', '| justifications = {{{objections|}}} | objections', $argumentModel ) ),
		'Duplicate output key refused' );
	check( !Literal::verifyDefinition( $language, 'Argument',
		str_replace( 'Documentation', '<onlyinclude>Override</onlyinclude>', $argumentModel ) ),
		'Potential include boundary override refused' );
	check( !Literal::verifyDefinition( $language, 'Argument', $argumentModel . '{{Argument}}' ),
		'Additional model output refused' );
	check( Literal::verifyDefinition( $language, 'Argument', str_replace( 'Documentation', 'New documentation', $argumentModel ) ),
		'Documentation-only edit does not need new code' );

	$source = '{{Argument|justifications={{Justification|page=Target A|' . $label . '=Displayed label}}' .
		'{{Justification|page=Target A}}{{Justification|' . $label . '=No page}}' .
		'|objections={{Objection|page=Target B}}}}';
	$projection = Literal::project( $source, $language );
	$reduced = Literal::relationSource( $source, $language );
	check( $reduced !== null && Literal::staticModels( $reduced, $language, $shared ) !== null,
		'Canonical relation source exposes its models' );
	same( $projection, $shared, 'Model inventory shares the ordered projection' );
	same( null, Literal::staticModels( '{{Argument|objections=invalid}}', $language, $shared ),
		'An invalid list refuses the model inventory' );
	same( null, $shared, 'A refused source clears any previous projection' );
	same( $projection, Literal::project( $source . "\n__NOINDEX__\n", $language ),
		'Trailing NOINDEX preserves the literal relation witness' );
	same( null, Literal::project( $source . "\n__NOINDEX__{{Argument}}", $language ),
		'Indexing directive cannot hide a second root' );
	same( null, Literal::project( $source . "\n__NOINDEX__ arbitrary text", $language ),
		'Arbitrary trailing text remains outside the witness' );
	$table = "\n{{{!}} class=\"wikitable\"\n! Heading\n{{!}}-\n{{!}} Cell\n{{!}}}\n";
	$withTable = substr( $source, 0, -2 ) . '|summary=' . $table . '}}';
	same( $projection, Literal::project( $withTable, $language ),
		'Escaped table opener and closer in nonrelation field preserve both relation lists' );
	same( $projection, Literal::project( $withTable . "\n__NOINDEX__", $language ),
		'Escaped table and indexing directive work together' );
	foreach ( [ false, true ] as $fast ) {
		$parsed = \MediaWiki\Extension\Wikidebates\TemplateSyntax::parse( $withTable, $fast );
		same( 'Argument', $parsed['name'] ?? null, 'Escaped table preserves argument identity' );
		same( strlen( $withTable ), $parsed['end'] ?? null, 'Escaped table keeps full root boundaries' );
		$triple = '{{Argument|summary={{{!}}}|objections=}}';
		same( strlen( $triple ), \MediaWiki\Extension\Wikidebates\TemplateSyntax::parse( $triple, $fast )['end'] ?? null,
			'Genuine triple-brace parameter remains intact' );
	}
	check( $projection !== null, 'Literal argument recognized' );
	same( [ 'Target A', 'Target A' ], array_column( $projection['left'], 'page' ), 'Duplicates retained, label-only ignored' );
	same( [ 'Displayed label', 'Target A' ], array_column( $projection['left'], 'title' ), 'Label distinct from target' );
	same( false, $projection['left'][0]['automaticTitle'] ?? false, 'Custom title remains explicit in v3' );
	same( true, $projection['left'][1]['automaticTitle'] ?? false, 'Missing label keeps automatic-title origin in v3' );
	same( true, $projection['right'][0]['automaticTitle'] ?? false, 'Objection retains automatic-title origin' );
	same( [ 'Target B' ], array_column( $projection['right'], 'page' ), 'Objection retained' );
	$rows = RelationRows::build( $projection, $language, $normalize, static fn () => [ 'status' => 'missing' ] );
	check( Literal::agrees( $projection, $rows['kind'], $rows['edges'], $normalize ), 'Independent occurrence comparison' );
	$rows['edges'][0]['wage_target_title'] = 'Wrong';
	check( !Literal::agrees( $projection, $rows['kind'], $rows['edges'], $normalize ), 'Wrong title detected' );
	same( [], Literal::project( '{{Argument}}', $language )['left'], 'Empty argument distinct from unsupported source' );
	same( null, Literal::project( '{{Argument|justifications=plain unsupported text}}', $language ), 'Nonempty unknown list not empty' );
	same( null, Literal::project( '{{Argument|justifications={{#if:1|{{Justification|page=Target A}}}}}}', $language ),
		'Dynamic relation field not inferred' );
	same( null, Literal::project( '{{Argument|justifications={{Justification|page=Target A}}|justifications=}}', $language ),
		'Duplicate parameter not inferred' );
	same( null, Literal::project( '{{Argument|justifications=<nowiki>{{Justification|page=Target A}}</nowiki>}}', $language ),
		'Protected list not inferred' );
	same( null, Literal::project( '{{Argument}}{{Argument}}', $language ), 'Multiple roots not inferred' );
	same( null, Literal::project( '{{Argument|lang=fr}}', $language ), 'Explicit language rejected conservatively' );
	$proName = $language === 'fr' ? 'Argument_pour' : 'Pro_argument';
	$debateSource = '{{' . $debate . '|' . $pro . '={{' . $proName . '|page=Target A}}}}';
	same( [ 'Target A' ], array_column( Literal::project( $debateSource, $language )['left'], 'page' ),
		'Actual localized debate parameter and underscore template name recognized' );
}
echo "OK: bilingual literal model shape, ordered relation witnesses, dynamic/ambiguous refusal and independent edge comparison\n";

foreach ( [ 'fr', 'en' ] as $language ) {
	$config = AutoParentLink::supportedConfig( $language );
	$inspect = static fn ( string $text, bool $main = true ): array => GraphSyntaxInventory::inspect(
		$text, $language, $main, [ [ '#if' => 'if', '#si' => 'if', '#ask' => 'ask' ], [ 'PAGEID:' => 'ignored' ] ],
		[ 'ref' => true ], 'strtolower', static fn ( string $name ) => $name === 'CURRENTYEAR' ? 'currentyear' : false
	);
	$relation = $language === 'fr' ? 'arguments-pour' : 'pro-arguments';
	$child = $language === 'fr' ? 'Argument pour' : 'Pro argument';
	$source = '{{' . $config['debateTemplate'] . '|' . $relation . '={{' . $child . '|page=Target}}' .
		'|description={{#SI:1|{{CURRENTYEAR}}}}<ref>{{#ask:private-test-value}}</ref>}}';
	$profile = $inspect( $source );
	same( 'inspected', $profile['status'], 'Lexical profile available' );
	same( 'literal-relation-shape', $profile['shape'], 'Nonrelation markers do not erase literal relation shape' );
	check( !in_array( 'function:if', $profile['scopes']['relations'], true ), 'Function outside relation fields not attributed to them' );
	foreach ( [ 'function:if', 'variable:currentyear', 'function:ask', 'tag:ref' ] as $marker ) {
		check( in_array( $marker, $profile['scopes']['other-fields'], true ), 'Localized alias or other marker inventoried: ' . $marker );
	}
	check( !str_contains( json_encode( $profile ), 'private-test-value' ), 'Function argument never returned' );
	$dynamic = $inspect( '{{Argument|justifications={{#if:1|{{Justification|page=Target}}}}}}' );
	same( 'unwitnessed-relation-shape', $dynamic['shape'], 'Dynamic list not independently literal' );
	check( in_array( 'function:if', $dynamic['scopes']['relations'], true ), 'Relation marker attributed' );
	$ambiguous = $inspect( '{{Argument|justifications=|justifications={{#if:1|x}}}}' );
	same( 'unclassified-root', $ambiguous['shape'], 'Duplicate parameters prevent scope inference' );
	check( !isset( $ambiguous['scopes']['relations'] ), 'No fabricated field scope' );
	$template = $inspect( '<!--{{#if:1|x}}-->{{#unknown-private-name:secret}}<private-tag />', false );
	foreach ( [ 'function:if', 'unclassified-hash-prefix', 'unclassified-tag' ] as $marker ) {
		check( in_array( $marker, $template['scopes']['all'], true ), 'Conservative marker: ' . $marker );
	}
	check( !str_contains( json_encode( $template ), 'private-' ), 'Unregistered names not emitted' );
	same( 'source-budget', $inspect( str_repeat( 'x', 1048577 ) )['status'], 'Oversized source refused' );
	same( 'invalid-utf8', $inspect( "\xFF" )['status'], 'Invalid UTF-8 refused' );
}
echo "OK: bilingual lexical scope inventory, localized aliases, unknown syntax, limits and no raw text\n";

$runtime = GraphSyntaxInventory::bind();
same( 5, count( $runtime ), 'All direct diagnostic runtime sources identified' );
same( [ 'checkout' ], array_values( array_unique( array_column( $runtime, 'variant' ) ) ),
	'Standalone fixture uses its own exact source files' );
foreach ( $runtime as $source ) {
	check( preg_match( '/\A[0-9a-f]{64}\z/D', $source['sha256'] ) === 1, 'Actual runtime file digest recorded' );
}
$variant = new ReflectionMethod( GraphSyntaxInventory::class, 'sourceVariant' );
$hash = str_repeat( 'a', 64 );
$reviewed = 'c102f89c0c0631e68b4c2f117ca80135618124fceb636bdb2b3d84f756e3156f';
same( 'checkout', $variant->invoke( null, 'src/TemplateSyntax.php', $hash, $hash ), 'Exact checkout accepted' );
same( 'reviewed-main', $variant->invoke( null, 'src/TemplateSyntax.php', $hash, $reviewed ), 'Reviewed table-opener fix accepted' );
same( null, $variant->invoke( null, 'src/AutoParentLink.php', $hash, $reviewed ), 'Reviewed digest is path-specific' );
same( null, $variant->invoke( null, 'src/TemplateSyntax.php', $hash, str_repeat( 'b', 64 ) ), 'Unknown variant refused' );
same( null, $variant->invoke( null, 'src/TemplateSyntax.php', false, $reviewed ), 'Missing checkout file refused' );
same( null, $variant->invoke( null, 'src/TemplateSyntax.php', $hash, false ), 'Unreadable installed file refused' );
echo "OK: exact diagnostic source binding, path-specific reviewed variant and unknown version refusal\n";


// Actual corpus exception shapes: identical duplicate nonrelation fields
// must not be silently accepted by the independent literal witness.
$intro = '|introduction={{Sous-partie|titre=Definition|contenu=Example}}';
$lists = '|arguments-pour={{Argument pour|page=Target A}}|arguments-contre={{Argument contre|page=Target B}}';
same( null, Literal::project( '{{Débat' . str_repeat( $intro, 6 ) . $lists . '}}', 'fr' ),
	'Even identical repeated introduction fields are ambiguous' );
$clean = Literal::project( '{{Débat' . $intro . $lists . '}}', 'fr' );
same( [ 'Target A' ], array_column( $clean['left'], 'page' ), 'Single introduction leaves pro relation' );
same( [ 'Target B' ], array_column( $clean['right'], 'page' ), 'Single introduction leaves con relation' );
$interlanguage = '|interlangue={{Lien interlangue|langue=en|page=Example}}';
same( null, Literal::project( '{{Argument' . $interlanguage . $interlanguage . '}}', 'fr' ),
	'Even identical repeated interlanguage fields are ambiguous' );
$clean = Literal::project( '{{Argument' . $interlanguage . '}}', 'fr' );
same( [], $clean['left'], 'Single interlanguage field leaves empty justifications' );
same( [], $clean['right'], 'Single interlanguage field leaves empty objections' );
echo "OK: duplicate nonrelation fields remain refused; cleaned source shapes retain relation lists\n";
