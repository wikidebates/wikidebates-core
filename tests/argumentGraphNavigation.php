<?php

require __DIR__ . '/bootstrap.php';
require dirname( __DIR__ ) . '/debatephp/tests/argument_context.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphTransitionProbe.php';

use MediaWiki\Extension\DebatePHP\ArgumentRenderer;
use MediaWiki\Extension\DebatePHP\NativeParentNavigationContext;
use MediaWiki\Extension\DebatePHP\ParentNavigation;
use MediaWiki\Extension\DebatePHP\SemanticReadResult;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphNavigationReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphValidationContext;
require_once dirname( __DIR__ ) . '/maintenance/ArgumentGraphReviewedMaintenance.php';
require_once dirname( __DIR__ ) . '/maintenance/ArgumentGraphCheckpointCycle.php';

class LegacyNavigationFixture extends ArgumentTestContext {
	public function __construct( array $case, private array $rows ) {
		parent::__construct( $case );
	}

	public function readSemantic( array $query, string $origin ): SemanticReadResult {
		$this->effects['ask'][] = $query;
		return new SemanticReadResult( $this->rows[$origin] ?? null );
	}
}

final class NativeNavigationFixture extends LegacyNavigationFixture implements NativeParentNavigationContext {
	public array $reads = [];

	public function __construct( array $case, array $rows, private ?ParentNavigation $navigation ) {
		parent::__construct( $case, $rows );
	}

	public function readParentNavigation( string $title, string $language ): ?ParentNavigation {
		$this->reads[] = [ $title, $language ];
		return $this->navigation;
	}
}

$review = [
	'language' => 'en', 'campaign_id' => str_repeat( 'a', 32 ), 'pilot_titles' => [ 'A_child_argument' ],
	'database_sha256' => str_repeat( 'b', 64 ), 'capture_sha256' => str_repeat( 'c', 64 ),
	'producer_runtime_sha256' => str_repeat( 'd', 64 ), 'deployment_sha256' => str_repeat( 'e', 64 ),
	'review_sha256' => str_repeat( 'f', 64 ), 'schema_sha256' => [
		'wk_argument_graph_change' => str_repeat( '1', 64 ),
		'wk_argument_graph_page' => str_repeat( '2', 64 ),
		'wk_argument_graph_edge' => str_repeat( '3', 64 ),
	],
];
$hash = GraphNavigationReview::contract( $review, 'en' );
check( is_string( $hash ) && strlen( $hash ) === 64, 'Reviewed navigation domain has valid hash' );
same( $hash, GraphNavigationReview::contract( array_reverse( $review, true ), 'en' ), 'Canonical review field order' );
same( null, GraphNavigationReview::contract( false, 'en' ), 'Disabled review grants nothing' );
same( null, GraphNavigationReview::contract( [ 'pilot_titles' => [] ] + $review, 'en' ), 'Empty pilot scope refused' );
same( null, GraphNavigationReview::contract( [ 'pilot_titles' => [ 'A child argument' ] ] + $review, 'en' ), 'Non-DB-key scope refused' );
same( null, GraphNavigationReview::contract( [ 'pilot_titles' => [ 'A', 'A' ] ] + $review, 'en' ), 'Duplicate pilot scope refused' );
check( $hash !== GraphNavigationReview::contract( [ 'pilot_titles' => [ 'A_child_argument', 'Another_argument' ] ] + $review, 'en' ),
	'Changing the approved scope requires a different checkpoint' );
same( null, GraphNavigationReview::contract( $review, 'fr' ), 'Wrong wiki language refused' );
same( null, GraphNavigationReview::contract( [ 'extra' => true ] + $review, 'en' ), 'Unknown approval field refused' );
same( null, GraphNavigationReview::contract( [ 'deployment_sha256' => 'invalid' ] + $review, 'en' ), 'Malformed deployment binding refused' );
check( $hash !== GraphNavigationReview::contract( [ 'review_sha256' => str_repeat( '0', 64 ) ] + $review, 'en' ),
	'Different administrative review has different contract' );
$experimental = ArgumentGraphCheckpointCycle::contract( [
	'migration' => 'verified-refresh-v1', 'scan_complete' => true,
	'runtime_sha256' => $review['producer_runtime_sha256'],
] + $review );
check( $experimental !== $hash, 'Experimental checkpoint cannot authorize production pilot' );
$handoff = $review;
unset( $handoff['pilot_titles'], $handoff['deployment_sha256'] );
$handoff['maintenance_runtime_sha256'] = str_repeat( '7', 64 );
$maintenance = GraphReadReview::maintenanceContract( $handoff, 'en' );
$readReview = $handoff + [ 'web_deployment_sha256' => str_repeat( '8', 64 ),
	'reader_review_sha256' => str_repeat( '9', 64 ) ];
$readContract = GraphReadReview::readerContract( $readReview, 'en' );
check( is_string( $maintenance ) && is_string( $readContract ) && $readContract !== $maintenance &&
	$readContract !== $experimental && $readContract !== $hash, 'Separate full reader domain' );
same( null, GraphReadReview::readerContract( $handoff, 'en' ), 'Maintenance alone cannot authorize readers' );
same( null, GraphReadReview::readerContract( $readReview, 'fr' ), 'Wrong language cannot authorize readers' );
same( null, GraphReadReview::readerContract( [ 'reader_review_sha256' => 'bad' ] + $readReview, 'en' ),
	'Malformed review refuses authority' );
same( null, GraphReadReview::readerContract( [ 'extra' => true ] + $readReview, 'en' ), 'Unknown field refuses authority' );
same( $readContract, ArgumentGraphReviewedMaintenance::contract( $readReview, 'en' ),
	'Reviewed publisher and reader derive exactly the same new domain' );
same( $readContract, GraphReadReview::readerContract( array_reverse( $readReview, true ), 'en' ),
	'Read review key order does not change domain' );

// Keep the exact runtime while admitting the explicitly reviewed PHP patch family.
$settings = [ 'CacheEpoch' => '20261208165245', 'GroupPermissions' => [ '*' => [ 'read' => true ] ] ];
$versions = [ '1.43.14', '8.4.29', 'en', 'wikidebates-argument-map-v3' ];
$parts = [ 'settings_sha256' => hash( 'sha256', serialize( $settings ) ),
	'components_sha256' => str_repeat( '1', 64 ), 'hook_descriptions_sha256' => str_repeat( '2', 64 ),
	'wikidebates_source_sha256' => str_repeat( '3', 64 ), 'versions_sha256' => hash( 'sha256', serialize( $versions ) ),
	'native_config_sha256' => str_repeat( '5', 64 ) ];
$compatibility = GraphValidationContext::maintenanceCompatibility( $settings, $parts, $versions );
check( is_string( $compatibility ) && strlen( $compatibility ) === 64, 'Compatibility observation produced' );
$rotated = [ 'CacheEpoch' => '20261208170000' ] + $settings;
$rotatedParts = [ 'settings_sha256' => hash( 'sha256', serialize( $rotated ) ) ] + $parts;
same( $compatibility, GraphValidationContext::maintenanceCompatibility( $rotated, $rotatedParts, $versions ),
	'Ordinary cache epoch rotation preserves maintenance compatibility' );
$restricted = [ 'CacheEpoch' => $settings['CacheEpoch'], 'GroupPermissions' => [ '*' => [ 'read' => false ] ] ];
check( $compatibility !== GraphValidationContext::maintenanceCompatibility( $restricted,
	[ 'settings_sha256' => hash( 'sha256', serialize( $restricted ) ) ] + $parts, $versions ), 'Permissions stay bound' );
foreach ( array_keys( $parts ) as $part ) {
	if ( $part !== 'settings_sha256' ) {
		check( $compatibility !== GraphValidationContext::maintenanceCompatibility( $settings,
			[ $part => str_repeat( 'f', 64 ) ] + $parts, $versions ), 'Runtime component stays bound: ' . $part );
	}
}
same( null, GraphValidationContext::maintenanceCompatibility( $rotated, $parts, $versions ), 'Inconsistent observation refused' );
$invalidEpoch = [ 'CacheEpoch' => 'unknown' ] + $settings;
same( null, GraphValidationContext::maintenanceCompatibility( $invalidEpoch,
	[ 'settings_sha256' => hash( 'sha256', serialize( $invalidEpoch ) ) ] + $parts, $versions ), 'Malformed cache epoch refused' );
// Only known static resource file lists may change in profile v2. Keep
// all server-capable modules, other fields and other extensions exact.
$manifest = [
	'name' => 'Wikidebates',
	'Hooks' => [ 'ParserFirstCallInit' => 'Example::init' ],
	'ResourceModules' => [
		'ext.test.static' => [ 'scripts' => [ 'a.js' ], 'styles' => 'a.css', 'dependencies' => [ 'jquery' ] ],
		'ext.test.php' => [ 'class' => 'ExampleModule', 'scripts' => [ 'a.js' ] ],
		'ext.test.dynamic' => [ 'packageFiles' => [ [ 'name' => 'data.json', 'callback' => 'Example::data' ] ] ],
	],
];
$observeManifest = static function ( array $value, array $other = [] ) use ( $settings, $parts, $versions ): ?string {
	$bytes = json_encode( $value, JSON_THROW_ON_ERROR );
	$components = [ 'Wikidebates' => [ '1', hash( 'sha256', $bytes ) ],
		'OtherExtension' => [ '1', str_repeat( '2', 64 ) ] ] + $other;
	foreach ( $other as $name => $entry ) {
		$components[$name] = $entry;
	}
	return GraphValidationContext::maintenanceCompatibility( $settings,
		[ 'components_sha256' => hash( 'sha256', serialize( $components ) ) ] + $parts, $versions, $components, $bytes );
};
$staticCompatibility = $observeManifest( $manifest );
check( is_string( $staticCompatibility ) && $staticCompatibility !== $compatibility, 'Distinct profile domain' );
$changed = $manifest;
$changed['ResourceModules']['ext.test.static']['scripts'] = [ 'new.js', 'other.js' ];
$changed['ResourceModules']['ext.test.static']['styles'] = 'new.less';
same( $staticCompatibility, $observeManifest( $changed ), 'Static assets of existing module remain compatible' );
foreach ( [
	[ 'ext.test.static', 'dependencies', [ 'mediawiki.api' ] ],
	[ 'ext.test.static', 'messages', [ 'example' ] ],
	[ 'ext.test.static', 'class', 'ServerModule' ],
	[ 'ext.test.static', 'scripts', [ '../other.js' ] ],
	[ 'ext.test.static', 'scripts', [ 'data.php' ] ],
	[ 'ext.test.static', 'scripts', 'a.js' ],
	[ 'ext.test.php', 'scripts', [ 'new.js' ] ],
	[ 'ext.test.dynamic', 'packageFiles', [ [ 'name' => 'data.json', 'callback' => 'Other::data' ] ] ],
] as [ $module, $field, $value ] ) {
	$changed = $manifest;
	$changed['ResourceModules'][$module][$field] = $value;
	check( $staticCompatibility !== $observeManifest( $changed ), 'Unapproved module change stays bound: ' . $module . ':' . $field );
}
$changed = $manifest;
$changed['ResourceModules']['ext.test.new'] = [ 'scripts' => [ 'new.js' ] ];
check( $staticCompatibility !== $observeManifest( $changed ), 'New module name stays bound' );
$changed = $manifest;
$changed['Hooks']['ParserFirstCallInit'] = 'Other::init';
check( $staticCompatibility !== $observeManifest( $changed ), 'Manifest hooks stay bound' );
check( $staticCompatibility !== $observeManifest( $manifest, [ 'OtherExtension' => [ '1', str_repeat( '3', 64 ) ] ] ),
	'Other extension manifest bytes stay bound' );
same( null, GraphValidationContext::staticResourceManifestDigest( '{' ), 'Malformed manifest refused' );
same( null, GraphValidationContext::maintenanceCompatibility( $settings, $parts, $versions, [], '{}' ),
	'Unbound manifest observation refused' );


// Stable, canonical PHP 8.4 patch releases from the approved security floor
// share the maintenance identity, but the complete observed runtime does not.
$observeVersions = static function ( array $observed, bool $manifest = false ) use ( $settings, $parts ): ?string {
	$observedParts = $parts;
	$observedParts['versions_sha256'] = hash( 'sha256', serialize( $observed ) );
	if ( !$manifest ) {
		return GraphValidationContext::maintenanceCompatibility( $settings, $observedParts, $observed );
	}
	$bytes = '{"name":"Wikidebates","ResourceModules":{}}';
	$components = [ 'Wikidebates' => [ '1', hash( 'sha256', $bytes ) ] ];
	$observedParts['components_sha256'] = hash( 'sha256', serialize( $components ) );
	return GraphValidationContext::maintenanceCompatibility( $settings, $observedParts, $observed, $components, $bytes );
};
foreach ( [ false, true ] as $withManifest ) {
	$baselinePatch = $observeVersions( $versions, $withManifest );
	check( is_string( $baselinePatch ), 'Approved patch compatibility produced' );
	foreach ( [ '8.4.30', '8.4.31', '8.4.100' ] as $patchVersion ) {
		$patched = $versions;
		$patched[1] = $patchVersion;
		same( $baselinePatch, $observeVersions( $patched, $withManifest ),
			'PHP patch compatible: ' . $patchVersion );
		$patchedParts = $parts;
		$patchedParts['versions_sha256'] = hash( 'sha256', serialize( $patched ) );
		check( hash( 'sha256', serialize( $parts ) ) !== hash( 'sha256', serialize( $patchedParts ) ),
			'Exact runtime evidence still changes' );
	}
	foreach ( [
		[ 1, '8.4.28' ], [ 1, '8.5.0' ], [ 1, '8.3.29' ], [ 1, '9.0.0' ],
		[ 1, '8.4.30-dev' ], [ 1, '8.4.30RC1' ], [ 1, '8.4.030' ], [ 1, '8.4.30+vendor' ],
		[ 1, '8.4-stable-patch-ge-29' ], [ 0, '1.43.15' ],
		[ 2, 'fr' ], [ 3, 'wikidebates-argument-map-v4' ],
	] as [ $index, $changedValue ] ) {
		$changedVersions = $versions;
		$changedVersions[$index] = $changedValue;
		check( $baselinePatch !== $observeVersions( $changedVersions, $withManifest ),
			'Non-equivalent version input stays bound: ' . $changedValue );
	}
}
$frenchVersions = $versions;
$frenchVersions[2] = 'fr';
$frenchPatched = $frenchVersions;
$frenchPatched[1] = '8.4.30';
same( $observeVersions( $frenchVersions, true ), $observeVersions( $frenchPatched, true ),
	'French PHP patch compatibility survives without changing approved contract' );
$spoofed = $versions;
$spoofed[1] = '8.4.30';
same( null, GraphValidationContext::maintenanceCompatibility( $settings, $parts, $spoofed ),
	'Unbound version tuple is refused even for an admissible patch' );

$compatibleReview = $readReview + [ 'maintenance_compatibility_sha256' => $compatibility ];
$compatibleContract = GraphReadReview::readerContract( $compatibleReview, 'en' );
check( is_string( $compatibleContract ) && $compatibleContract !== $readContract,
	'Explicit compatibility approval has a distinct reader contract' );
same( $compatibleContract, ArgumentGraphReviewedMaintenance::contract( $compatibleReview, 'en' ),
	'Compatibility approval binds maintenance and web readers to the same contract' );
same( null, GraphReadReview::readerContract( [ 'maintenance_compatibility_sha256' => null ] + $compatibleReview, 'en' ),
	'Null compatibility approval refused' );
$observation = [ 'status' => 'runtime-observed', 'runtime_sha256' => str_repeat( 'f', 64 ),
	'maintenance_compatibility_sha256' => $compatibility ];
ArgumentGraphReviewedMaintenance::assertRuntime( $compatibleReview, $observation, 'en' );
$futurePatch = $versions;
$futurePatch[1] = '8.4.30';
$futureParts = $parts;
$futureParts['versions_sha256'] = hash( 'sha256', serialize( $futurePatch ) );
$patchObservation = [
	'status' => 'runtime-observed',
	'runtime_sha256' => hash( 'sha256', serialize( $futureParts ) ),
	'maintenance_compatibility_sha256' => $observeVersions( $futurePatch ),
];
ArgumentGraphReviewedMaintenance::assertRuntime( $compatibleReview, $patchObservation, 'en' );
same( $compatibleContract, ArgumentGraphReviewedMaintenance::contract( $compatibleReview, 'en' ),
	'Approved reader contract remains the same after a compatible patch; no review rotation' );
rejects( static fn () => ArgumentGraphReviewedMaintenance::assertRuntime( $readReview, $observation, 'en' ),
	'Existing v1 approval does not inherit compatibility authority' );
rejects( static fn () => ArgumentGraphReviewedMaintenance::assertRuntime( $compatibleReview,
	[ 'maintenance_compatibility_sha256' => str_repeat( 'f', 64 ),
		'runtime_sha256' => $compatibleReview['maintenance_runtime_sha256'] ] + $observation, 'en' ),
	'V2 requires compatibility even when the legacy hash matches' );
rejects( static fn () => ArgumentGraphReviewedMaintenance::assertRuntime( $compatibleReview,
	[ 'status' => 'runtime-incomplete' ] + $observation, 'en' ), 'Incomplete runtime cannot renew' );

foreach ( [ 'fr', 'en' ] as $lang ) {
	$title = $lang === 'fr' ? 'Un argument enfant' : 'A child argument';
	$case = [ 'title' => $title, 'args' => [ 'lang' => $lang ] ];
	$rows = [
		'debate-parents' => [ 1 => [ 'fulltext' => 'Debate A', 'pro' => $title, 'con' => $title ] ],
		'argument-parents' => [
			1 => [ 'fulltext' => 'Parent A', 'justif' => $title ],
			2 => [ 'fulltext' => 'Parent B', 'obj' => $title ],
		],
		'breadcrumb' => [ 1 => [ 'chain' => 'Debate A' ], 2 => [ 'chain' => 'Debate B⟭Parent A' ] ],
	];
	$navigation = new ParentNavigation( [ 'Debate A' ], [ 'Debate A' ], [ 'Parent A' ], [ 'Parent B' ],
		[ 'Debate A⟭' . $title, 'Debate B⟭Parent A⟭' . $title ], [ 'Debate A', 'Debate B' ] );
	$probeContext = new LegacyNavigationFixture( $case, $rows );
	$probe = new ArgumentGraphLegacyNavigationProbe( $probeContext, static fn ( array $query, string $origin ): array =>
		[ 'result' => $probeContext->readSemantic( $query, $origin ), 'cached' => false, 'truncated' => false ] );
	$observed = $probe->observe( $title, $lang );
	same( 'observed', $observed['status'], 'Legacy probe uses actual parent selection methods' );
	same( 'exact', ArgumentGraphTransitionProbe::compare( $navigation, $observed['navigation'] )['status'],
		'Diagnostic matches known bilingual navigation' );
	same( [], $probeContext->effects['set'], 'Diagnostic never calls semantic writes' );
	$reordered = new ParentNavigation( [ 'Debate A' ], [ 'Debate A' ], [ 'Parent A' ], [ 'Parent B' ],
		array_reverse( $navigation->breadcrumbChains ), array_reverse( $navigation->breadcrumbDebates ) );
	same( 'order-only', ArgumentGraphTransitionProbe::compare( $navigation, $reordered )['status'],
		'Ordering difference is not a membership difference' );
	same( 'different', ArgumentGraphTransitionProbe::compare( $navigation,
		new ParentNavigation( [], [], [], [], [], [] ) )['status'], 'Missing parents are not equal' );
	$legacyPath = new ParentNavigation( [], [], [], [],
		[ 'Debate Old⟭Parent A⟭' . $title ], [ 'Debate Old' ] );
	$newPath = new ParentNavigation( [], [], [], [],
		[ 'Debate New⟭Parent A⟭' . $title ], [ 'Debate New' ] );
	$ids = [ 'Debate Old' => 1, 'Debate New' => 2, 'Parent A' => 3, $title => 4 ];
	$resolver = static fn ( string $name ): ?int => $ids[$name] ?? null;
	$evidence = ArgumentGraphTransitionProbe::explainDifferences( $legacyPath, $newPath, 4,
		[ 2 => 2 ], $resolver, static fn ( int $parent, int $child ): bool => $parent !== 1 );
	same( [ 1, 3, 4 ], $evidence['breadcrumbChains']['legacy']['entries'][0]['page_ids'], 'Legacy evidence uses only page IDs' );
	same( 'missing-staged-edge', $evidence['breadcrumbChains']['legacy']['entries'][0]['status'], 'Stale SMW edge distinguishable' );
	same( 'staged-shortest-path', $evidence['breadcrumbChains']['native']['entries'][0]['status'], 'Native path checked' );
	$evidence = ArgumentGraphTransitionProbe::explainDifferences( $legacyPath, $newPath, 4,
		[ 1 => 2, 2 => 2 ], $resolver, static fn (): bool => true );
	same( 'staged-shortest-path', $evidence['breadcrumbChains']['legacy']['entries'][0]['status'], 'Valid alternative root distinguishable' );
	$hidden = ArgumentGraphTransitionProbe::explainDifferences( $legacyPath, $newPath, 4, [ 2 => 2 ],
		static fn ( string $name ): ?int => $name === 'Debate Old' ? null : $resolver( $name ),
		static fn (): bool => true );
	same( [ null, 3, 4 ], $hidden['breadcrumbChains']['legacy']['entries'][0]['page_ids'], 'Unavailable titles never exported' );
	same( 'title-unavailable', $hidden['breadcrumbChains']['legacy']['entries'][0]['status'], 'Unavailable path not treated as missing edge' );
	$truncated = new ArgumentGraphLegacyNavigationProbe( $probeContext, static fn ( array $query, string $origin ): array =>
		[ 'result' => $probeContext->readSemantic( $query, $origin ), 'cached' => true, 'truncated' => true ] );
	same( 'legacy-truncated', $truncated->observe( $title, $lang )['status'], 'Truncated SMW result is not parity evidence' );
	$unicode = 'L’argument';
	$unicodeContext = new LegacyNavigationFixture( [ 'title' => $unicode, 'args' => [ 'lang' => $lang ] ], [] );
	$unicodeProbe = new ArgumentGraphLegacyNavigationProbe( $unicodeContext, static fn ( array $query, string $origin ): array =>
		[ 'result' => new SemanticReadResult( null ), 'cached' => false, 'truncated' => false ] );
	same( 'observed', $unicodeProbe->observe( $unicode, $lang )['status'], 'Unicode apostrophe is not a forbidden delimiter byte' );
	// The fake store does not certify empty unions: keep both legacy fallback queries.
	same( 7, $unicodeProbe->observe( $unicode, $lang )['queries'], 'Uncertified empty results retain both role fallbacks' );
	same( 'legacy-unavailable', $unicodeProbe->observe( 'Title⟭separator', $lang )['status'], 'Literal breadcrumb delimiter rejected' );
	$legacy = new LegacyNavigationFixture( $case, $rows );
	$expected = ( new ArgumentRenderer( $legacy ) )->render();
	$native = new NativeNavigationFixture( $case, $rows, $navigation );
	$renderer = new ArgumentRenderer( $native );
	same( $expected, $renderer->render(), 'All navigation HTML and JSON-LD match existing renderer: ' . $lang );
	same( [ [ $title, $lang ] ], $native->reads, 'Exactly one complete navigation observation' );
	$legacyQueries = $legacy->effects['ask'];
	$nativeQueries = $native->effects['ask'];
	sort( $legacyQueries );
	sort( $nativeQueries );
	same( $legacyQueries, $nativeQueries, 'Coexistence keeps the legacy reads solely for SMW writes' );
	foreach ( [ 'set', 'seo', 'preprocess', 'variables' ] as $effect ) {
		same( $legacy->effects[$effect], $native->effects[$effect], 'Existing ' . $effect . ' preserved' );
	}
	// Real EN 9424-type divergence: HTML can display a different valid
	// shorter root, but the SMW payload must remain the legacy payload.
	$differentNative = new ParentNavigation( [ 'Debate A' ], [ 'Debate A' ],
		[ 'Native justification' ], [ 'Native objection' ],
		[ 'Native debate⟭' . $title ], [ 'Native debate' ] );
	$divergent = new NativeNavigationFixture( $case, $rows, $differentNative );
	$divergentHtml = ( new ArgumentRenderer( $divergent ) )->render();
	check( $divergentHtml !== $expected && str_contains( $divergentHtml, 'Native debate' ),
		'The displayed navigation really uses the differing native result' );
	same( $legacy->effects['set'], $divergent->effects['set'],
		'Differing native parent and breadcrumb values never enter SMW writes' );
	same( [ [ $title, $lang ] ], $divergent->reads, 'SMW write isolation never calls the native reader again' );
	$renderer->render();
	same( [ [ $title, $lang ], [ $title, $lang ] ], $native->reads, 'No navigation retained between renders' );
	$fallback = new NativeNavigationFixture( $case, $rows, null );
	same( $expected, ( new ArgumentRenderer( $fallback ) )->render(), 'Unavailable result preserves exact SMW fallback' );
	same( $legacy->effects['ask'], $fallback->effects['ask'], 'Unavailable result does not imply empty parents' );

	$withoutSmw = new NativeNavigationFixture( $case + [ 'smw' => false ], [], $navigation );
	$rendered = ( new ArgumentRenderer( $withoutSmw ) )->render();
	same( [], $withoutSmw->effects['ask'], 'No SMW reads when extension absent' );
	same( [], $withoutSmw->effects['set'], 'No SMW writes when extension absent' );
	foreach ( [ 'Debate A', 'Debate B', 'Parent A', 'Parent B' ] as $parent ) {
		check( str_contains( $rendered, '[[' . $parent . ']]' ), 'Native navigation preserves parent ' . $parent );
	}
	check( str_contains( $rendered, 'id="Parent_debates"' ), 'Native parent debate section remains available' );

	$deepRows = $rows;
	$deepRows['breadcrumb'] = [ 1 => [ 'chain' => 'Debate R⟭Parent C⟭Parent B⟭Parent A' ] ];
	$deep = new ParentNavigation( [ 'Debate A' ], [ 'Debate A' ], [ 'Parent A' ], [ 'Parent B' ],
		[ 'Debate R⟭Parent C⟭Parent B⟭Parent A⟭' . $title ], [ 'Debate R' ] );
	same( ( new ArgumentRenderer( new LegacyNavigationFixture( $case, $deepRows ) ) )->render(),
		( new ArgumentRenderer( new NativeNavigationFixture( $case, [], $deep ) ) )->render(),
		'Long-chain category and HTML preserved' );
	$empty = new ParentNavigation( [], [], [], [], [], [] );
	$emptyLegacy = new LegacyNavigationFixture( $case, [] );
	$emptyNative = new NativeNavigationFixture( $case, [], $empty );
	same( ( new ArgumentRenderer( $emptyLegacy ) )->render(), ( new ArgumentRenderer( $emptyNative ) )->render(),
		'Complete empty navigation preserves orphan behavior' );
	same( $emptyLegacy->effects['ask'], $emptyNative->effects['ask'], 'Even complete native emptiness preserves legacy write reads' );
}
$body = '<html>Reviewed exact bytes</html>';
$proof = \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::proofForBody( $body, [ 'epoch' => 3 ] );
$entry = [ 'body' => $body, 'reviewed_proof' => $proof ];
same( [ 'epoch' => 3 ], \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::stampForEntry( $entry ),
	'Exact final HTML proof round trips' );
same( null, \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::stampForEntry( [ 'body' => $body . 'changed' ] + $entry ),
	'Proof cannot be replayed with different bytes' );
same( null, \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::stampForEntry( [ 'body' => $body ] ),
	'Unmarked legacy HTML cannot supply reviewed provenance' );
echo "OK: optional native navigation, all roles, breadcrumbs, fallback, no-SMW and per-render isolation\n";
