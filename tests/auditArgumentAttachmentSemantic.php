<?php

/**
 * Observe actual native attachment semantics and a failed automatic link.
 * Isolated fixtures only. No production settings, data, purge or repair.
 * Missing propagated relationships are findings, not assertions of success.
 */
define( 'WD_FULLSTACK_TEST', true );
define( 'WD_TEST_CREATION_CACHE', true );
$lang = $argv[1] ?? '';
if ( !in_array( $lang, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $lang );
putenv( 'WD_TEST_EXTENSIONS=SemanticMediaWiki' );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentAttachment;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Logger\LoggerFactory;
use MediaWiki\Page\ParserOutputAccess;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Session\CsrfTokenSet;
use MediaWiki\Session\SessionManager;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\ScopedCallback;

$services = MediaWikiServices::getInstance();
$fsUser = \MediaWiki\User\User::newSystemUser( 'WD attachment semantic audit', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );
require __DIR__ . '/argumentCreationSemanticFixtures.php';

$lookup = $services->getRevisionLookup();
$record = static fn ( string $name ) => $lookup->getRevisionByTitle(
	Title::newFromText( $name ), 0, IDBAccessObject::READ_LATEST
);
$source = static fn ( string $name ): string => $record( $name )->getContent( SlotRecord::MAIN )->getText();
$pageValue = static fn ( string $name ): array => [ 9, Title::newFromText( $name )->getDBkey() . '#0##' ];
$has = static fn ( string $name, string $key, string $target ): bool =>
	in_array( $pageValue( $target ), fsValues( $name, $prop( $key ) ), true );
$append = static function ( string $text, string $child, string $role ) use ( $config ): string {
	$plan = AutoParentLink::planLink( $text, $child, $role, $config );
	same( 'insert', $plan['status'], 'Literal fixture relation' );
	return $plan['text'];
};
$view = static function ( string $name ) use ( $services ): array {
	// MediaWiki 1.43's ParserOutputAccess has a request-local LRU keyed by
	// revision, which intentionally survives a same-request ParserCache purge.
	// Use a fresh access object (the core service's exact constructor) per
	// simulated view; keep the real persistent parser cache shared.
	$access = new ParserOutputAccess(
		$services->getParserCacheFactory(),
		$services->getRevisionLookup(),
		$services->getRevisionRenderer(),
		$services->getStatsFactory(),
		$services->getDBLoadBalancerFactory(),
		$services->getChronologyProtector(),
		LoggerFactory::getProvider(),
		$services->getWikiPageFactory(),
		$services->getTitleFormatter()
	);
	$page = $services->getWikiPageFactory()->newFromTitle( Title::newFromText( $name ) );
	$status = $access->getParserOutput( $page, ParserOptions::newFromAnon() );
	$out = $status->isOK() ? $status->getValue() : null;
	check( $out instanceof \MediaWiki\Parser\ParserOutput, 'Ordinary page view: ' . $name );
	$doc = new DOMDocument();
	@$doc->loadHTML( '<?xml encoding="UTF-8">' . $out->getText(), LIBXML_NONET );
	return [ 'xpath' => new DOMXPath( $doc ), 'cacheable' => $out->isCacheable() ];
};
$link = static function ( array $render, string $target, bool $banner = false ): bool {
	$expr = ( $banner ? '//div[contains(@class,"bandeau-en-tete") and contains(@class,"wk-icon-argument")]' : '' ) .
		'//a[@title="' . $target . '"]';
	return $render['xpath']->query( $expr )->length > 0;
};

$session = SessionManager::singleton()->getEmptySession();
$session->setUser( $fsUser );
$request = new FauxRequest( [], true, $session );
$context = new RequestContext();
$context->setRequest( $request );
$context->setUser( $fsUser );
$context->setTitle( Title::newFromText( 'Special:AddArgument' ) );
$token = ( new CsrfTokenSet( $request ) )->getToken()->toString();
$results = [];
foreach ( [ 'arg_pro', 'arg_con', 'justif', 'obj' ] as $index => $key ) {
	$parentName = $index < 2 ? $debate : $argument;
	$oldRoot = 'WD attachment old debate ' . $index;
	$childName = 'WD attachment existing child ' . $index;
	$descendant = 'WD attachment existing descendant ' . $index;
	$childText = $append( '{{' . $config['argumentTemplate'] . '|' . $summary . '=Existing child}}',
		$descendant, $roles[2] );
	$descendantText = '{{' . $config['argumentTemplate'] . '|' . $summary . '=Existing descendant}}';

	// Build an already-used child and descendant, with an independent old debate.
	// Revisions are refreshed root-first only during fixture setup.
	fsSave( $descendant, $descendantText );
	fsSave( $childName, $childText );
	fsFlush();
	fsSave( $oldRoot, $append( '{{' . $config['debateTemplate'] . '}}', $childName, $roles[0] ) );
	fsFlush();
	fsSave( $childName, $childText . "\n<!-- Fixture breadcrumb refresh -->" );
	fsFlush();
	fsSave( $descendant, $descendantText . "\n<!-- Fixture breadcrumb refresh -->" );
	fsFlush();

	$childRevision = $record( $childName );
	$descendantRevision = $record( $descendant );
	$parentRevision = $record( $parentName );
	$expectedPlan = $append( $source( $parentName ), $childName, $roles[$index] );
	check( $has( $childName, 'parent_debate', $oldRoot ), 'Existing child already has its original debate' );
	check( $has( $descendant, 'parent_debate', $oldRoot ), 'Existing descendant already has its original debate' );
	check( $has( $descendant, 'parent_argument', $childName ), 'Existing descendant has its original direct parent' );
	check( !$has( $childName, 'parent_debate', $debate ) && !$has( $descendant, 'parent_debate', $debate ),
		'New root not yet inherited' );
	check( !$has( $parentName, $key, $childName ), 'New edge not yet indexed' );
	foreach ( [ $parentName, $childName, $descendant ] as $name ) {
		check( $view( $name )['cacheable'], 'Ordinary render is cacheable before attachment' );
		$page = $services->getWikiPageFactory()->newFromTitle( Title::newFromText( $name ) );
		check( $services->getParserCache()->get( $page, ParserOptions::newFromAnon() ) instanceof \MediaWiki\Parser\ParserOutput,
			'Persistent parser-cache entry is actually warm before attachment' );
	}
	fsFlush();

	$observe = static function () use ( $has, $view, $link, $parentName, $key, $childName,
		$descendant, $oldRoot, $debate, $index ): array {
		// Read persisted semantics before any view; a view may itself trigger work.
		$state = [
			'parent_edge' => $has( $parentName, $key, $childName ),
			'child_old_root' => $has( $childName, 'parent_debate', $oldRoot ),
			'child_new_root' => $has( $childName, 'parent_debate', $debate ),
			'descendant_old_root' => $has( $descendant, 'parent_debate', $oldRoot ),
			'descendant_new_root' => $has( $descendant, 'parent_debate', $debate ),
			'descendant_direct_parent' => $has( $descendant, 'parent_argument', $childName ),
		];
		if ( $index >= 2 ) {
			$state['child_new_direct_parent'] = $has( $childName, 'parent_argument', $parentName );
		}
		$state['redirected_parent_view'] = $link( $view( $parentName ), $childName );
		$child = $view( $childName );
		$state['child_parent_banner'] = $link( $child, $parentName, true );
		$state['child_root_view'] = $link( $child, $debate );
		$state['descendant_root_view'] = $link( $view( $descendant ), $debate );
		return $state;
	};
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	$guard = DeferredUpdates::preventOpportunisticUpdates();
	try {
		$result = ArgumentAttachment::attach( $context, $parentRevision->getPageId(),
			$roles[$index], $childRevision->getPageId() . ':' . $childRevision->getId(), $token );
		check( $result['status'] === 'attached', 'Actual native attachment: ' . $result['status'] .
			' ' . ( $result['detail'] ?? '' ) );
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		DeferredUpdates::doUpdates( DeferredUpdates::PRESEND );
		$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$before = $observe();
	} finally {
		ScopedCallback::consume( $guard );
	}
	$jobs = fsFlush();
	$after = $observe();
	fsFlush();
	same( $expectedPlan, $source( $parentName ), 'Only planned parent source changes' );
	check( $record( $parentName )->getId() !== $parentRevision->getId(), 'Actual parent revision created' );
	same( $childRevision->getId(), $record( $childName )->getId(), 'Child revision untouched' );
	same( $descendantRevision->getId(), $record( $descendant )->getId(), 'Descendant revision untouched' );
	echo 'WD_ATTACHMENT_PAIR_OBSERVATION ' . json_encode( [ 'lang' => $lang, 'role' => $key,
		'presend' => $before, 'after_jobs' => $after ], JSON_THROW_ON_ERROR ) . "\n";
	// The pair refresh is the acceptance gate for this first correction.
	// Descendants are explicitly deferred, not reparsed during PRESEND.
	foreach ( [ 'PRESEND' => $before, 'after jobs' => $after ] as $stage => $state ) {
		foreach ( [ 'parent_edge', 'child_old_root', 'child_new_root', 'redirected_parent_view',
			'child_parent_banner', 'child_root_view', 'descendant_old_root', 'descendant_direct_parent' ] as $field ) {
			check( $state[$field], 'Attachment coherence ' . $stage . ': ' . $key . '/' . $field );
		}
		if ( $index >= 2 ) {
			check( $state['child_new_direct_parent'], 'New direct argument parent persists: ' . $stage );
		}
	}
	check( !$before['descendant_new_root'] && !$before['descendant_root_view'],
		'Descendant propagation does not run before the response' );
	check( $after['descendant_new_root'] && $after['descendant_root_view'],
		'Queued descendant propagation refreshes stored relations and persistent HTML' );
	check( ( $jobs['wikidebatesArgumentDescendants'] ?? 0 ) === 1, 'Single descendant batch' );
	$results[] = [
		'role' => $key,
		'presend' => $before,
		'after_jobs' => $after,
		'jobs' => $jobs,
	];
}

// A diamond with more than one batch. The shared leaf must follow BOTH
// parents; the original root and every source revision remain unchanged.
$diamond = 'WD attachment diamond root';
$oldDiamondRoot = 'WD attachment diamond old debate';
$newDiamondRoot = 'WD attachment diamond new debate';
$left = 'WD attachment diamond left';
$right = 'WD attachment diamond right';
$shared = 'WD attachment diamond shared';
$extra = array_map( static fn ( int $i ): string => 'WD attachment diamond extra ' . $i, range( 0, 3 ) );
$baseText = '{{' . $config['argumentTemplate'] . '|' . $summary . '=Diamond fixture}}';
$texts = [
	$diamond => $append( $append( $baseText, $left, $roles[2] ), $right, $roles[3] ),
	$left => $append( $baseText, $shared, $roles[2] ),
	$right => $append( $baseText, $shared, $roles[3] ),
	$shared => $baseText,
];
foreach ( $extra as $leaf ) {
	$texts[$diamond] = $append( $texts[$diamond], $leaf, $roles[2] );
	$texts[$leaf] = $baseText;
}
foreach ( $texts as $name => $text ) {
	fsSave( $name, $text );
}
fsFlush();
fsSave( $oldDiamondRoot, $append( '{{' . $config['debateTemplate'] . '}}', $diamond, $roles[0] ) );
fsSave( $newDiamondRoot, '{{' . $config['debateTemplate'] . '}}' );
fsFlush();
foreach ( $texts as $name => $text ) {
	fsSave( $name, $text . "\n<!-- Establish old diamond breadcrumb -->" );
	fsFlush();
}
$identities = [];
foreach ( $texts as $name => $text ) {
	check( $has( $name, 'parent_debate', $oldDiamondRoot ), 'Old diamond membership is stored: ' . $name );
	$identities[$name] = $record( $name )->getId();
	$view( $name );
}
fsFlush();
$parent = $record( $newDiamondRoot );
$child = $record( $diamond );
$guard = DeferredUpdates::preventOpportunisticUpdates();
try {
	$result = ArgumentAttachment::attach( $context, $parent->getPageId(), $roles[0],
		$child->getPageId() . ':' . $child->getId(), $token );
	same( 'attached', $result['status'], 'Attach a genuine multi-batch diamond' );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	DeferredUpdates::doUpdates( DeferredUpdates::PRESEND );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	check( $has( $diamond, 'parent_debate', $newDiamondRoot ), 'Diamond root is immediately coherent' );
	check( !$has( $shared, 'parent_debate', $newDiamondRoot ), 'Shared leaf waits for background work' );
} finally {
	ScopedCallback::consume( $guard );
}
$counts = fsFlush();
same( 2, $counts['wikidebatesArgumentDescendants'] ?? 0, 'Seven descendants use two bounded batches' );
foreach ( $identities as $name => $revisionId ) {
	same( $revisionId, $record( $name )->getId(), 'No diamond descendant revision changed' );
	check( $has( $name, 'parent_debate', $oldDiamondRoot ) &&
		$has( $name, 'parent_debate', $newDiamondRoot ), 'Diamond preserves both roots: ' . $name );
	check( $link( $view( $name ), $newDiamondRoot ), 'Diamond descendant HTML is coherent: ' . $name );
}
fsFlush();
echo "OK: two-batch diamond attachment, preserved revisions and both debate roots ($lang)\n";

// Simulate a parent whose schema changed after a hypothetical form handoff.
// This deliberately bypasses the normal FormEdit preflight to reach the
// automatic linking hook's independent failure path.
$invalidParent = 'WD attachment changed parent schema';
$failedChild = 'WD attachment failed initialization';
fsSave( $invalidParent, 'No longer a debate template.' );
fsFlush();
$invalidRevision = $record( $invalidParent );
$guard = DeferredUpdates::preventOpportunisticUpdates();
try {
	fsSave( $failedChild, '{{' . $config['argumentTemplate'] . '|' . $summary . '=Failed link fixture|' .
		$config['initializationParam'] . '=' . $roles[0] . '@' . $invalidRevision->getPageId() . '}}' );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	DeferredUpdates::doUpdates( DeferredUpdates::PRESEND );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	$failedView = $view( $failedChild );
	check( $record( $failedChild ) !== null, 'Child source exists despite failed link' );
	same( $invalidRevision->getId(), $record( $invalidParent )->getId(), 'Invalid parent is not modified' );
	check( !$has( $invalidParent, 'arg_pro', $failedChild ), 'No fabricated semantic edge' );
	$failure = [
		'child_saved' => true,
		'parent_unchanged' => true,
		'false_parent_banner' => $link( $failedView, $invalidParent, true ),
		'first_view_cacheable' => $failedView['cacheable'],
	];
} finally {
	ScopedCallback::consume( $guard );
}
fsFlush();

foreach ( $results as $result ) {
	echo 'WD_ATTACHMENT_AUDIT ' . json_encode( [ 'lang' => $lang ] + $result, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
}
echo 'WD_CREATION_FAILURE_AUDIT ' . json_encode( [ 'lang' => $lang ] + $failure, JSON_THROW_ON_ERROR ) . "\n";
echo "OK: attachment/failure audit completed; false observations are findings, not parity claims ($lang)\n";
