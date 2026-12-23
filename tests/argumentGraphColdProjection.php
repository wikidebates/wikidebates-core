<?php

/** Real private projection parse with no graph renderer or cache publication. */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new InvalidArgumentException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTemplateEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSyntaxInventory;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSnapshot;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairScope;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
foreach ( [ 'page', 'edge' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
$config = AutoParentLink::supportedConfig( $language );
$user = User::newSystemUser( 'WD cold graph fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$save = static function ( Title $title, string $text ) use ( $services, $user, $commit ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph private projection fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture save succeeded' );
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
	$revision = $updater->getNewRevision();
	check( $revision instanceof RevisionRecord, 'Saved revision returned' );
	return $revision;
};
$template = Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] );
$save( $template, '{{#argument:render|lang=' . $language . '|justifications={{{fixture|}}}}}' );
$target = Title::newFromText( 'WD cold graph child' );
$child = $save( $target, '{{' . $config['argumentTemplate'] . '}}' );
$list = Title::newFromText( 'Template:WD cold graph list' );
$listRevision = $save( $list, 'WD cold graph child⟬Label⟬⟭WD cold graph missing⟬Missing label⟬⟭' );
$subject = Title::newFromText( 'WD cold graph parent' );
$source = '{{' . $config['argumentTemplate'] . '|fixture={{WD cold graph list}}}}';
$revision = $save( $subject, $source );
$id = $revision->getPageId();
$page = $services->getPageStore()->getPageById( $id, IDBAccessObject::READ_LATEST );
$options = ParserOptions::newFromAnon();
$options->setRenderReason( 'wikidebates-argument-map' );

// Make the cold condition explicit independently of the save path's cache
// policy. This is a private synthetic wiki and no production cache is touched.
$cache = $services->getParserCache();
$cache->deleteOptionsKey( $page );
$commit();
check( !$cache->get( $page, $options ), 'No current ParserCache entry before cold audit' );
$before = [];
foreach ( [ 'page', 'revision', 'slots', 'pagelinks', 'templatelinks', 'page_props', 'job' ] as $table ) {
	$before[$table] = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( $table )
		->caller( __METHOD__ )->fetchField();
}
// Inventory the real public source and model without a projection parse.
// The subject deliberately uses a dynamic wrapper outside the recognized
// relation fields; lexical scopes are not a proof of forwarding semantics.
$commit();
$inventory = GraphSyntaxInventory::run( $language, $id - 1, $id, 1, 0 );
same( 1, $inventory['scanned'], 'Bounded source inventory' );
same( 1, $inventory['status']['main']['inspected'], 'Real public source inspected' );
same( 1, $inventory['marker_pages']['main']['other-fields']['brace-syntax'], 'Transclusion in other field counted' );
same( false, $inventory['coverage_certified'], 'Inventory never certifies graph' );
check( !$cache->get( $page, $options ), 'Inventory does not publish ParserCache' );
$commit();
$inventory = GraphSyntaxInventory::run( $language, $listRevision->getPageId() - 1, $listRevision->getPageId(), 1, 0 );
same( 1, $inventory['status']['template']['inspected'], 'Template namespace inventoried too' );
$wrapperId = $template->getArticleID();
check( $wrapperId > 0, 'Actual wrapper identity available' );
$commit();
$inventory = GraphSyntaxInventory::run( $language, $wrapperId - 1, $wrapperId, 1, 0 );
same( 1, $inventory['marker_pages']['template']['all']['function:argument'], 'Actual installed native function alias recognized' );
same( 1, $inventory['marker_pages']['template']['all']['parameter-or-computed-name'], 'Actual template parameter marker recognized' );
$normal = GraphStore::inspectPage( $id );
same( 'no-current-parser-output', $normal['status'], 'Default audit never forces a parse' );
$private = GraphCandidate::inspect( $subject, true );
same( 'candidate', $private['status'], 'Cold private parse yields a real argument projection' );
same( 'private-projection', $private['origin'], 'Cold parse origin reported' );
$candidate = $private['candidate'];
same( RelationRows::ARGUMENT, $candidate->kind, 'Argument kind from actual native callback' );
same( 2, count( $candidate->edges ), 'Two expanded occurrences' );
same( [ 'argument', 'missing' ], array_column( $candidate->edges, 'wage_resolution' ), 'Resolved and missing target preserved' );
same( $child->getPageId(), $candidate->edges[0]['wage_child'], 'Actual existing child resolved' );
$deps = array_column( $candidate->dependencies, 'revision' );
check( in_array( $listRevision->getId(), $deps, true ), 'Transcluded argument list revision recorded' );
// Compare the actual callback observations on the same real dynamic
// transclusion fixture, without changing the normal parser callback.
$traced = GraphCandidate::inspect( $subject, false, true, true );
same( 'candidate', $traced['status'], 'Actual dynamic transclusion has consistent fetch witness' );
same( $candidate->edges, $traced['candidate']->edges, 'Tracing does not alter projected relations' );
same( $candidate->dependencies, $traced['candidate']->dependencies, 'Tracing does not alter dependency metadata' );
$evidence = $traced['template_evidence'];
same( 'agrees', $evidence['status'], 'Actual consulted identities match ParserOutput' );
check( $evidence['calls'] >= 2, 'Actual wrapper and dynamic list fetched' );
same( hash( 'sha256', $listRevision->getContent( SlotRecord::MAIN )->getText() ),
	$evidence['hashes'][NS_TEMPLATE . ':' . $list->getDBkey()], 'Exact list bytes passed to parser witnessed' );
same( hash( 'sha256', $source ), $evidence['hashes'][NS_MAIN . ':' . $subject->getDBkey()], 'Exact source bytes witnessed' );

// Reuse the actual callback on another private parse, then compare
// against a deliberately omitted dependency and conflicting observation.
$traceOptions = ParserOptions::newFromAnon();
$traceOptions->setRenderReason( 'wikidebates-argument-map' );
$trace = new GraphTemplateEvidence();
$trace->attach( $traceOptions );
ArgumentMapProjection::parse( $source, $subject, $revision->getId(), $traceOptions );
same( 'agrees', $trace->finish( $traceOptions, $candidate->dependencies )['status'], 'Actual callback trace agrees' );
same( 'dependency-list-mismatch', $trace->finish( $traceOptions, [] )['status'], 'Omitted output dependency rejected' );
$observe = new ReflectionMethod( GraphTemplateEvidence::class, 'observe' );
$observe->invoke( $trace, $list, [
	'deps' => [ [ 'title' => $list, 'page_id' => $listRevision->getPageId(), 'rev_id' => $listRevision->getId() + 1 ] ],
	'text' => '', 'revision-record' => $listRevision, 'finalTitle' => $list,
] );
same( 'conflicting-identity', $trace->finish( $traceOptions, $candidate->dependencies )['status'],
	'Injected second fetch cannot overwrite first identity' );

// Non-default callbacks are not silently assumed to obey the core
// fetch contract. Do not execute or replace this synthetic callback.
$customOptions = ParserOptions::newFromAnon();
$custom = static fn () => [];
$customOptions->setTemplateCallback( $custom );
$unknown = new GraphTemplateEvidence();
$unknown->attach( $customOptions );
same( $custom, $customOptions->getTemplateCallback(), 'Unknown callback left unchanged' );
same( 'unsupported-callback', $unknown->finish( $customOptions, [] )['status'], 'Unknown callback not evidence' );
check( !$cache->get( $page, $options ), 'Private projection never publishes to ParserCache' );
echo "OK: $language {$db->getType()} actual template fetch trace, exact bytes, omitted and conflicting dependency vetoes\n";
$report = GraphStore::inspectPage( $id, false, true );
same( 'not-requested', $report['write'], 'Private read-only audit does not stage' );
same( 'private-projection', $report['origin'], 'Audit records actual origin' );
same( 0, (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::PAGES )
	->caller( __METHOD__ )->fetchField(), 'No implicit graph write' );
foreach ( $before as $table => $count ) {
	same( $count, (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( $table )
		->caller( __METHOD__ )->fetchField(), 'No new rows in ' . $table );
}
same( 'staged', GraphStore::inspectPage( $id, true, true )['write'], 'Explicit cold stage succeeds' );
$commit();

// A current ParserCache entry can have correct source/dependency metadata
// yet omit a native relation. Seed a deliberately incorrect projection
// with genuine parse metadata; the normal cache-first path accepts it.
// This fixture writes ParserCache explicitly, not the audit method.
$seedWrongCache = static function ( Title $title, RevisionRecord $revision, string $text, array $projection )
	use ( $services, $cache, $commit ): void {
	$page = $services->getPageStore()->getPageById( $revision->getPageId(), IDBAccessObject::READ_LATEST );
	$options = ParserOptions::newFromAnon();
	$options->setRenderReason( 'wikidebates-argument-map' );
	$output = ArgumentMapProjection::parse( $text, $title, $revision->getId(), $options );
	$output->setExtensionData( ArgumentMapProjection::DATA_KEY, [ 'status' => 'candidate', 'data' => $projection ] );
	$cache->save( $output, $page, $options );
	$commit();
	$hit = $cache->get( $page, $options );
	check( $hit && ArgumentMapProjection::fromOutput( $hit )['data'] === $projection,
		'Fixture really installed incorrect current cache entry' );
};
$wrong = ArgumentMapProjection::compact( 'argument', $language, [], [] );
$seedWrongCache( $subject, $revision, $source, $wrong );
$cached = GraphStore::inspectPage( $id, true, true );
same( 'parser-cache', $cached['origin'], 'Cache-first mode accepts current cached observation' );
same( 0, $cached['edges'], 'Incorrect cached projection omits both actual relations' );
same( 'staged', $cached['write'], 'Fixture simulates staging from a misleading cache entry' );
$commit();
same( 'matching-candidate', GraphStore::inspectPage( $id )['storage_before'], 'Cache-backed audit agrees with wrong stored rows' );
$forced = GraphStore::inspectPage( $id, false, false, true );
same( 'private-projection', $forced['origin'], 'Explicit private mode bypasses a usable cache hit' );
same( 'candidate', $forced['status'], 'Actual relation projection reconstructed' );
same( 2, $forced['edges'], 'Both actual occurrences recovered' );
same( 'changed-edges', $forced['storage_before'], 'Fresh audit detects internally coherent missing relations' );
same( 'not-requested', $forced['write'], 'Fresh audit is read-only unless explicitly asked to write' );
$commit();
same( 0, GraphStore::inspectPage( $id )['edges'], 'Fresh audit does not replace ParserCache' );
same( 'matching-candidate', GraphStore::inspectPage( $id )['storage_before'], 'Fresh audit did not repair SQL implicitly' );
$repaired = GraphStore::inspectPage( $id, true, false, true );
same( 'staged', $repaired['write'], 'Explicit fresh staging repairs wrong stored edges' );
$commit();
same( 'matching-candidate', GraphStore::inspectPage( $id, false, false, true )['storage_before'],
	'Fresh independent observation agrees after explicit repair' );
same( 0, GraphStore::inspectPage( $id )['edges'], 'Fresh repair leaves wrong shared cache intact too' );
$cache->deleteOptionsKey( $page );
$commit();

// The limit diagnostic preserves the refusal rule. Exercise the exact
// report-shape boundary, including the no-call requirement for all reports.
$limits = new ReflectionMethod( GraphCandidate::class, 'parserLimitIssues' );
$keys = [
	'limitreport-ppvisitednodes', 'limitreport-postexpandincludesize',
	'limitreport-templateargumentsize', 'limitreport-expansiondepth',
	'limitreport-expensivefunctioncount',
];
$normalLimits = array_fill_keys( $keys, [ 0, 100 ] );
same( [], $limits->invoke( null, $normalLimits, true ), 'All observed counters below limits' );
same( [], $limits->invoke( null, [], false ), 'Positive cache observation need not have all reports' );
same( array_fill_keys( $keys, 'missing-report' ), $limits->invoke( null, [], true ),
	'Negative observation needs complete reports' );
same( [], $limits->invoke( null, array_fill_keys( $keys, [ 0, 0 ] ), true ), 'Zero use at zero limit unchanged' );
same( array_combine( $keys, [ 'at-limit', 'over-limit', 'malformed-report', 'negative-counter', 'positive-use-with-zero-limit' ] ),
	$limits->invoke( null, array_combine( $keys, [ [ 100, 100 ], [ 101, 100 ], 'bad', [ -1, 100 ], [ 1, 0 ] ] ), true ),
	'Every failing counter has its own fixed diagnostic code' );

// Simulate the hosting configuration at the actual acceptance boundary,
// without changing global parser settings or the ordinary map renderer.
// Use a genuine parser output and remove the five reported counters.
$noReports = ArgumentMapProjection::parse( $source, $subject, $revision->getId(), $options );
foreach ( $keys as $key ) {
	$noReports->setLimitReportData( $key, null );
}
$accept = new ReflectionMethod( GraphCandidate::class, 'fromOutput' );
$refused = $accept->invoke( null, $subject, $candidate->identity, $language, $config,
	$options, $noReports, 'private-projection' );
same( 'parser-limit', $refused['status'], 'Positive private projection also needs all five reports' );
same( array_fill_keys( $keys, 'missing-report' ), $refused['parser_limit_issues'], 'Missing reports distinguished' );
check( !isset( $refused['candidate'] ), 'No positive private evidence without resource reports' );
$cacheOnly = $accept->invoke( null, $subject, $candidate->identity, $language, $config,
	$options, $noReports, 'parser-cache' );
same( 'candidate', $cacheOnly['status'], 'Cache-only staging diagnostics remain backward compatible' );
$commit();

// Propagate the diagnosis through the actual cached observation and
// detached exporter. A deliberately exhausted output is still refused.
$limitOptions = ParserOptions::newFromAnon();
$limitOptions->setRenderReason( 'wikidebates-argument-map' );
$limitedOutput = ArgumentMapProjection::parse( $source, $subject, $revision->getId(), $limitOptions );
$limitedOutput->setLimitReportData( 'limitreport-expensivefunctioncount', [ 1, 1 ] );
$cache->save( $limitedOutput, $page, $limitOptions );
$commit();
$prepared = GraphStore::preparePage( $id );
same( 'parser-limit', $prepared['status'], 'Exhausted output still refused' );
same( null, $prepared['candidate'], 'No partial projection staged' );
same( [ 'limitreport-expensivefunctioncount' => 'at-limit' ], $prepared['parser_limit_issues'],
	'Exact failing metric propagated' );
$commit();
$limitsReport = GraphSnapshot::export( $temporary . '/limit-report.jsonl', $id - 1, $id, 1, false, 0 );
same( [ 'parser-limit' => 1 ], $limitsReport['summary']['status'], 'Aggregate rejection count' );
same( [ 'limitreport-expensivefunctioncount' => [ 'at-limit' => 1 ] ], $limitsReport['summary']['parser_limits'],
	'Aggregate limit reason without raw report data' );
same( 0, $limitsReport['summary']['exported'], 'No rejected source record' );
$cache->deleteOptionsKey( $page );
$commit();

$save( $list, 'WD cold graph missing⟬New list⟬⟭' );
check( !$candidate->sourceStillCurrent(), 'Old private observation invalidated by list dependency edit' );
$fresh = GraphStore::inspectPage( $id, true, true );
same( 'private-projection', $fresh['origin'], 'New projection built without full render cache' );
same( 'staged', $fresh['write'], 'New expanded list replaces old edges' );
same( 1, $fresh['edges'], 'Updated list has one edge' );
$commit();

// A genuinely empty argument still differs from a page on which no native
// invocation was observed. Multiple calls and nested maps remain ambiguous.
$cases = [
	'empty' => [ '{{' . $config['argumentTemplate'] . '}}', 'candidate' ],
	'plain' => [ 'Ordinary article without a native call.', GraphCandidate::NO_CALL_STATUS ],
	'plain-transclusion' => [ '{{WD cold graph absent wrapper}}', GraphCandidate::NO_CALL_STATUS ],
	'multiple' => [ '{{' . $config['argumentTemplate'] . '}}{{' . $config['argumentTemplate'] . '}}', 'multiple-native-calls' ],
	'nested' => [ '{{#argument:render|lang=' . $language . '|justifications={{#argumentmap:render|WD cold graph parent}}}}', 'nested-map' ],
];
foreach ( $cases as $name => [ $text, $expected ] ) {
	$title = Title::newFromText( 'WD cold graph case ' . $name );
	$rev = $save( $title, $text );
	$record = $services->getPageStore()->getPageById( $rev->getPageId(), IDBAccessObject::READ_LATEST );
	$cache->deleteOptionsKey( $record );
	$commit();
	$result = GraphStore::inspectPage( $rev->getPageId(), true, true );
	same( $expected, $result['status'], 'Distinguish cold case ' . $name );
	$staged = in_array( $name, [ 'empty', 'plain', 'plain-transclusion' ], true );
	same( $staged ? 'staged' : 'unavailable', $result['write'], 'Only genuine positive or negative observations can stage' );
	if ( $expected === GraphCandidate::NO_CALL_STATUS ) {
		$negative = GraphCandidate::inspect( $title, true )['candidate'];
		same( GraphCandidate::NO_NATIVE_CALL, $negative->kind, 'Negative kind distinct from a zero-edge argument' );
		same( [], $negative->edges, 'Negative observation has no edges' );
		same( 'unavailable', GraphTraversal::walk( $db, $rev->getPageId() )['status'],
			'Negative observation cannot be traversed as an argument' );
		if ( $name === 'plain' ) {
			// A false positive in ParserCache must not obscure a real
			// negative observation when the fresh mode is requested.
			$seedWrongCache( $title, $rev, $text, $wrong );
			$positive = GraphStore::inspectPage( $rev->getPageId(), true, true );
			same( 'candidate', $positive['status'], 'Misleading positive cache accepted by cache-first mode' );
			$commit();
			$forcedNegative = GraphStore::inspectPage( $rev->getPageId(), true, false, true );
			same( 'private-projection', $forcedNegative['origin'], 'Fresh negative bypassed cache' );
			same( GraphCandidate::NO_CALL_STATUS, $forcedNegative['status'], 'Actual nonargument recovered' );
			same( 'unchanged-edges', $forcedNegative['write'], 'Empty edges retained but classification corrected' );
			$commit();
			same( 'matching-candidate', GraphStore::inspectPage( $rev->getPageId(), false, false, true )['storage_before'],
				'Fresh negative state verified after repair' );
		}
		if ( $name === 'plain-transclusion' ) {
			$negativeDependency = $negative;
			$negativeId = $rev->getPageId();
		}
	}
	same( 0, $result['edges'], 'No inferred edge' );
	$commit();
}

// The newly created dependency changes a previously nonargument page to a
// genuine argument without editing its own source revision.
$wrapper = Title::newFromText( 'Template:WD cold graph absent wrapper' );
$wrapperRevision = $save( $wrapper, '{{#argument:render|lang=' . $language .
	'|justifications=WD cold graph child⟬New wrapper argument⟬⟭}}' );
check( !$negativeDependency->sourceStillCurrent(), 'Missing transclusion creation invalidates negative observation' );
$plan = GraphRepairScope::plan( $db, [ [
	'namespace' => NS_TEMPLATE, 'title' => $wrapper->getDBkey(), 'page' => $wrapperRevision->getPageId(),
] ] );
check( in_array( 'transclusion', $plan['sources'][$negativeId], true ), 'Negative source included in targeted repair' );
$result = GraphStore::inspectPage( $negativeId, true, true );
same( 'candidate', $result['status'], 'New wrapper creates real argumentative observation' );
same( 1, $result['edges'], 'New positive relation indexed' );
$commit();

// Reverse transition: a current plain-text revision replaces the old
// argument state and removes its outgoing relations, without claiming
// that any old incoming relation is already reconciled.
$save( $negativeDependency->title, 'Now an ordinary page.' );
$record = $services->getPageStore()->getPageById( $negativeId, IDBAccessObject::READ_LATEST );
$cache->deleteOptionsKey( $record );
$commit();
$result = GraphStore::inspectPage( $negativeId, true, true );
same( GraphCandidate::NO_CALL_STATUS, $result['status'], 'Argument becomes negative observation' );
same( 'staged', $result['write'], 'Previous outgoing edges replaced' );
same( 0, (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::EDGES )
	->where( [ 'wage_parent' => $negativeId ] )->caller( __METHOD__ )->fetchField(), 'No obsolete outgoing edge' );
$commit();

$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
	[ 'rev_id' => $revision->getId() ], __METHOD__ );
$commit();
$hidden = GraphCandidate::inspect( $subject, true );
same( 'not-public', $hidden['status'], 'Hidden source rejected before private parse' );
check( !isset( $hidden['candidate'] ), 'No candidate for hidden source' );
echo "OK: $language {$db->getType()} cold native projection, cache-only default, dependencies, empty versus ambiguous, visibility and no implicit storage\n";
