<?php

require __DIR__ . '/bootstrap.php';
require dirname( __DIR__ ) . '/debatephp/tests/argument_context.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphTransitionProbe.php';

use MediaWiki\Extension\DebatePHP\ArgumentRenderer;
use MediaWiki\Extension\DebatePHP\NativeParentNavigationContext;
use MediaWiki\Extension\DebatePHP\ParentNavigation;
use MediaWiki\Extension\DebatePHP\SemanticReadResult;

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
	same( [], $native->effects['ask'], 'Complete navigation avoids all three parent/breadcrumb reads' );
	foreach ( [ 'set', 'seo', 'preprocess', 'variables' ] as $effect ) {
		same( $legacy->effects[$effect], $native->effects[$effect], 'Existing ' . $effect . ' preserved' );
	}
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
	same( [], $emptyNative->effects['ask'], 'Authorized empty result avoids fallback queries' );
}
echo "OK: optional native navigation, all roles, breadcrumbs, fallback, no-SMW and per-render isolation\n";
