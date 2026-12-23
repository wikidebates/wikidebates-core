<?php

/** Actual stored evidence audit, with deliberate discrepancies. */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new InvalidArgumentException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphMaintenancePass.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphTransitionProbe.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCoverage;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInputEvidence;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSnapshot;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSnapshotBenchmark;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphSqlCapture;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphValidationContext;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
foreach ( [ 'page', 'edge', 'change' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
Journal::initialize( $db );
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$flush = static function () use ( $commit ): void {
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
};
$flush();
$user = User::newSystemUser( 'WD stored audit fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$config = AutoParentLink::supportedConfig( $language );
$save = static function ( Title $title, string $text ) use ( $services, $user, $flush ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph stored audit fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture save succeeded' );
	$revision = $updater->getNewRevision();
	check( $revision instanceof RevisionRecord, 'Saved revision returned' );
	$flush();
	return $revision;
};
$cold = static function ( int $id ) use ( $services, $commit ): void {
	$page = $services->getPageStore()->getPageById( $id, IDBAccessObject::READ_LATEST );
	$services->getParserCache()->deleteOptionsKey( $page );
	$commit();
};
$template = Title::makeTitle( NS_TEMPLATE, $config['argumentTemplate'] );
$wrap = static fn ( string $body ): string => '<noinclude>Fixture documentation</noinclude><includeonly>' .
	$body . '</includeonly>';
$argumentModel = $wrap( '{{#argument:render|justifications={{{justifications|}}}|objections={{{objections|}}}}}' );
$templateRevision = $save( $template, $argumentModel );
$debate = Title::makeTitle( NS_TEMPLATE, $config['debateTemplate'] );
$pro = $language === 'fr' ? 'arguments-pour' : 'pro-arguments';
$con = $language === 'fr' ? 'arguments-contre' : 'con-arguments';
$debateModel = $wrap( '{{#debate:render|pro-arguments={{{' . $pro . '|}}}|con-arguments={{{' . $con . '|}}}}}' );
$save( $debate, $debateModel );
$childModel = $wrap( '{{{page|}}}⟬{{{' . $config['childDisplayTitleParam'] . '|}}}⟬{{{' .
	$config['childWarningsParam'] . '|}}}⟭' );
foreach ( $config['types'] as $type ) {
	$save( Title::makeTitle( NS_TEMPLATE, str_replace( ' ', '_', $type['template'] ) ), $childModel );
}
$models = GraphLiteralEvidence::inspectModels( $language );
same( 'compatible-models', $models['status'], 'Six current public models verified by structure' );
same( 6, count( $models['models'] ), 'Every actual relation model checked' );
$commit();
$target = Title::newFromText( 'WD stored audit child' );
$child = $save( $target, '{{' . $config['argumentTemplate'] . '}}' );
$alias = Title::newFromText( 'WD stored audit alias' );
$aliasRevision = $save( $alias, '#REDIRECT [[' . $target->getPrefixedText() . ']]' );
$missing = Title::newFromText( 'WD stored audit missing' );
$parent = Title::newFromText( 'WD stored audit parent' );
$parentSource = '{{' . $config['argumentTemplate'] . '|justifications=' .
	$target->getPrefixedText() . '⟬Direct⟬⟭' . $alias->getPrefixedText() . '⟬Redirect⟬⟭' .
	$missing->getPrefixedText() . '⟬Red link⟬⟭}}';
$parentRevision = $save( $parent, $parentSource );
$plain = Title::newFromText( 'WD stored audit plain' );
$plainRevision = $save( $plain, 'Ordinary page' );
$parentId = $parentRevision->getPageId();
$childId = $child->getPageId();
$stage = static function ( int $id ) use ( $cold, $commit ): void {
	$cold( $id );
	check( in_array( GraphStore::inspectPage( $id, true, true )['write'], [ 'staged', 'unchanged-edges' ], true ),
		'Explicit stage succeeds' );
	$commit();
};
foreach ( [ $childId, $parentId, $plainRevision->getPageId() ] as $id ) {
	$stage( $id );
}
$run = static fn ( int $limit = 100000, ?callable $progress = null ): array =>
	GraphStoredAudit::run( $language, $limit, 2, $progress );
$clean = static function () use ( $run ): array {
	$result = $run();
	same( 'observations-match', $result['status'], 'Stored evidence checks match' );
	same( false, $result['coverage_certified'], 'Clean audit must not certify coverage' );
	return $result;
};
// Simulate the installed v2 format, then refresh with exactly one
// traced v3 parse per source. Keep all existing ordered edges intact.
$db->update( GraphStore::PAGES, [ 'wagp_format' => 'wikidebates-argument-map-v2' ],
	[ 'wagp_page' => [ $childId, $parentId, $plainRevision->getPageId() ] ], __METHOD__ );
$commit();
// The parent may precede its target (or participate in a cycle). A strict
// per-lot terminal check must fail while the target is still v2.
$parentPrepared = GraphStore::preparePage( $parentId, false, true, true );
$commit();
try {
	$db->doAtomicSection( __METHOD__, static function () use ( $parentPrepared, $language ): void {
		same( 'unchanged-edges', GraphStore::applyPrepared( $parentPrepared ), 'Parent refreshed first' );
		GraphStoredAudit::verifyPrepared( [ $parentPrepared ], $language );
	}, IDatabase::ATOMIC_CANCELABLE );
	throw new RuntimeException( 'Strict refresh unexpectedly accepted v2 terminal' );
} catch ( RuntimeException $e ) {
	check( str_contains( $e->getMessage(), 'terminal-state-mismatch' ), 'Strict batch rejects v2 terminal' );
}
$commit();
same( 'wikidebates-argument-map-v2', $db->newSelectQueryBuilder()->select( 'wagp_format' )
	->from( GraphStore::PAGES )->where( [ 'wagp_page' => $parentId ] )->caller( __METHOD__ )->fetchField(),
	'Rejected strict transaction rolled back' );
$commit();
$partial = $db->doAtomicSection( __METHOD__, static function () use ( $parentPrepared, $language ): array {
	same( 'unchanged-edges', GraphStore::applyPrepared( $parentPrepared ), 'Verified parent-only migration' );
	return GraphStoredAudit::verifyPrepared( [ $parentPrepared ], $language, true );
}, IDatabase::ATOMIC_CANCELABLE );
same( 2, $partial['deferred_terminal_occurrences'], 'Both direct and redirected terminal checks deferred' );
$commit();
// Compare the actual compact checkpoint algorithm to the independent
// original reference in exactly the same database snapshot and clock.
$terminalCompare = static function ( ?int $clock = null ) use ( $db, $language, $commit ): array {
	$commit();
	$now = $clock ?? time();
	$result = $db->doAtomicSection( __METHOD__, static function () use ( $db, $language, $now ): array {
		$reference = GraphStoredAudit::terminalCoverage( $db, $language, $now );
		$compact = GraphStoredAudit::terminalCoverageCompact( $db, $language, $now );
		same( $reference, array_intersect_key( $compact, $reference ),
			'Compact terminal coverage matches every reference field' );
		if ( $db->getType() === 'mysql' ) {
			same( 'compact', $compact['method'], 'Real MariaDB SQL discharge used' );
			same( $compact['checked_occurrences'],
				$compact['sql_direct_matches'] + $compact['php_reviewed_occurrences'],
				'All occurrences checked by exactly one path' );
		} else {
			same( 'reference', $compact['method'], 'SQLite preserves reference algorithm' );
		}
		return $compact;
	}, IDatabase::ATOMIC_CANCELABLE );
	$commit();
	return $result;
};
$pendingTerminals = $terminalCompare();
same( 'discrepancies', $pendingTerminals['status'], 'Final check cannot pass during mixed v2/v3' );
same( 2, $pendingTerminals['mismatch_occurrences'], 'Both references to unrefreshed child detected' );
same( [ $parentId ], $pendingTerminals['source_sample'], 'Numeric parent diagnostic' );
$commit();
$prepared = [];
foreach ( [ $childId, $parentId, $plainRevision->getPageId(), $aliasRevision->getPageId() ] as $id ) {
	$prepared[] = GraphStore::preparePage( $id, false, true, true );
}
$commit();
$verified = $db->doAtomicSection( __METHOD__, static function () use ( $prepared, $language ): array {
	foreach ( $prepared as $source ) {
		same( $source['candidate'] ? 'unchanged-edges' : 'excluded-cleared',
			GraphStore::applyPrepared( $source ), 'Refresh retains existing ordered edges' );
	}
	return GraphStoredAudit::verifyPrepared( $prepared, $language );
}, IDatabase::ATOMIC_CANCELABLE );
same( 3, $verified['sources'], 'Three actual v3 states independently checked' );
same( 1, $verified['excluded'], 'Redirect remains outside source inventory' );
same( 3, $verified['fresh']['matching-candidate'], 'Prepared parses reused without repeating them' );
same( 3, $verified['template_witnessed_sources'], 'Actual template fetches witnessed' );
same( 2, $verified['literal']['agrees'], 'All argumentative sources independently witnessed' );
same( false, $verified['coverage_certified'], 'One verified refresh does not certify coverage' );
$commit();
$terminals = $terminalCompare();
same( 'observations-match', $terminals['status'], 'All terminal states agree after both lots' );
same( 2, $terminals['checked_occurrences'], 'Direct and redirected arguments checked, not missing target' );
same( 0, $terminals['mismatch_occurrences'], 'No terminal mismatch after migration' );
if ( $db->getType() === 'mysql' ) {
	same( 1, $terminals['sql_direct_matches'], 'Healthy direct occurrence checked entirely in SQL' );
	same( 1, $terminals['php_reviewed_occurrences'], 'Real redirect still independently checked in PHP' );
}
$commit();
// Exercise the actual periodic worker on a complete real native fixture.
$progress = [];
$guard = static function ( bool $acknowledged = false ): void {};
$report = static function ( string $event, array $data ) use ( &$progress ): void {
	$progress[] = $event;
};
$pass = static fn ( int $renewLimit ): array =>
	ArgumentGraphMaintenancePass::run( $db, 2, $renewLimit, 0, $commit, $guard, $report );
$beforeEpoch = Journal::epoch( $db );
$commit();
$idle = $pass( 0 );
same( 'idle', $idle['status'], 'Idle periodic worker does no graph work' );
same( 0, $idle['rounds'], 'No repair on idle' );
same( $beforeEpoch, Journal::epoch( $db ), 'Idle worker leaves epoch unchanged' );
same( [], $progress, 'No repair progress on idle' );
$commit();
$plainId = $plainRevision->getPageId();
$db->update( GraphStore::PAGES, [ 'wagp_valid_until' => time() - 1 ],
	[ 'wagp_page' => $plainId ], __METHOD__ );
$db->doAtomicSection( __METHOD__, static fn () =>
	GraphRepairBatch::requestRefresh( $db, [ $childId ] ), IDatabase::ATOMIC_CANCELABLE );
$commit();
$ordinary = $pass( 1 );
same( 'processed', $ordinary['status'], 'Verified periodic repair handles a real dirty identity' );
same( 0, $ordinary['renewal_queued'], 'Ordinary edits take priority over expiry' );
same( 1, $ordinary['acknowledged'], 'Only exact observed dirty token acknowledged' );
check( $ordinary['processed_sources'] >= 2, 'Reverse dependency repair includes parent' );
same( true, $ordinary['expiry_due_observed'], 'Expired unrelated observation still visible' );
$renewal = $pass( 1 );
same( 'processed', $renewal['status'], 'Periodic pass renews expired nonargument observation' );
same( 1, $renewal['renewal_queued'], 'Expiry uses durable journal' );
same( false, $renewal['expiry_due_observed'], 'Expired observation renewed' );
same( false, $renewal['coverage_certified'], 'Worker never certifies coverage' );
same( [], Journal::pending( $db ), 'Verified renewal acknowledges its exact token' );
$commit();
// Exercise bounded transition diagnostics on real stored native fixtures.
// This fixture has no SMW, so absence must not become parity.
$beforeTransition = Journal::epoch( $db );
$commit();
$transition = ArgumentGraphTransitionProbe::run( $db, $language, 3, $commit );
same( 'sample-observed', $transition['status'], 'Fresh bounded sample agrees with existing native graph' );
same( [ 1, 0, 2 ], $transition['sampled_by_kind'], 'Sample covers each represented source kind' );
same( 0, $transition['issue_sources'], 'Actual sampled projections agree' );
same( [ 'legacy-unavailable' => 2 ], $transition['navigation_counts'], 'No SMW is not empty legacy navigation' );
same( false, $transition['runtime_rebound'], 'Transition probe never rebinds runtime' );
same( false, $transition['checkpoint_written'], 'Transition probe writes no checkpoint' );
same( $beforeTransition, Journal::epoch( $db ), 'Transition probe leaves epoch unchanged' );
same( [], Journal::pending( $db ), 'Transition probe creates no graph repair tokens' );
$commit();
$focused = ArgumentGraphTransitionProbe::run( $db, $language, 3, $commit, [ $childId ] );
same( 'sample-observed', $focused['status'], 'Focused transition uses current indexed argument' );
same( [ 0, 0, 1 ], $focused['sampled_by_kind'], 'Focused transition does not sample the rest of the corpus' );
same( true, $focused['focused'], 'Focused result explicitly labelled' );
same( [ $childId ], array_column( $focused['navigation_comparison'], 'page_id' ), 'Only selected argument compared' );
$wrongKind = ArgumentGraphTransitionProbe::run( $db, $language, 3, $commit, [ $plainRevision->getPageId() ] );
same( 'focused-argument-unavailable', $wrongKind['reason'], 'Nonargument ID is not a successful empty comparison' );
$bad = $prepared;
unset( $bad[0]['template_evidence'] );
try {
	$db->doAtomicSection( __METHOD__, static fn () => GraphStoredAudit::verifyPrepared( $bad, $language ),
		IDatabase::ATOMIC_CANCELABLE );
	throw new RuntimeException( 'Missing refresh evidence was accepted' );
} catch ( RuntimeException $e ) {
	check( str_contains( $e->getMessage(), 'Missing traced refresh evidence' ), 'Refuse untraced observation' );
}
$commit();
$initial = $clean();
same( 3, $initial['sources'], 'Every staged argument and plain page examined' );
same( 3, $initial['edges'], 'Direct, redirect and red-link occurrences checked' );
same( 0, $initial['issue_sources'], 'No discrepancy in initial fixture' );
same( 1, $initial['redirect_revisions_checked'], 'Actual public redirect revision independently checked' );
same( 'incomplete-scan', $run( 1 )['status'], 'Bounded partial scan cannot report success' );
$runLiteral = static fn ( ?callable $progress = null ): array =>
	GraphStoredAudit::run( $language, 100000, 2, $progress, true );
$literal = $runLiteral();
same( 'observations-match', $literal['status'], 'Actual models and native rows agree with literal witness' );
same( 2, $literal['literal']['agrees'], 'Both argumentative sources agree' );
same( 1, $literal['literal']['nonliteral-or-unknown'], 'Ordinary page remains outside literal witness' );
same( 1, $literal['literal_sources_without_agreement'], 'A clean audit does not prove all literal sources' );
same( [ 'nonargument' => 1 ], $literal['literal_unwitnessed_by_kind'], 'Distinguish unknown negative sources' );
same( false, $literal['coverage_certified'], 'Independent comparison still not a coverage proof' );
$runFresh = static fn ( int $limit = 100000, ?callable $progress = null, bool $literal = true ): array =>
	GraphStoredAudit::run( $language, $limit, 2, $progress, $literal, true );
$fresh = $runFresh();
same( 'observations-match', $fresh['status'], 'Fresh combined audit agrees on all staged sources' );
same( true, $fresh['fresh_enabled'], 'Explicit fresh mode reported' );
same( [ 'matching-candidate' => 3 ], $fresh['fresh'], 'Both positive and negative sources reconstructed' );
same( [ 'argument' => 2, 'nonargument' => 1 ], $fresh['fresh_matched_by_kind'], 'Negative source independently re-observed from private parse' );
same( 0, $fresh['fresh_sources_without_agreement'], 'Every staged source matched a fresh observation' );
same( 1, $fresh['literal_sources_without_agreement'], 'Fresh evidence is not a literal witness' );
same( false, $fresh['coverage_certified'], 'Combined audit still cannot certify capture and runtime contract' );
same( 'incomplete-scan', $runFresh( 1 )['status'], 'Fresh partial scan is not a complete report' );

// Round-trip actual candidate rows into a graph-only file. The source
// wiki stays unchanged and no graph checkpoint is created.
$beforeEpoch = Journal::epoch( $db );
$commit();
GraphSnapshot::bindExportCode();
$path = $temporary . '/detached.jsonl';
$file = $temporary . '/detached.sqlite';
$export = GraphSnapshot::export( $path, 0, null, 100000, true, 0 );
same( 0600, fileperms( $path ) & 0777, 'Snapshot private by default' );
same( 4, $export['summary']['scanned'], 'Inventory includes redirect source' );
same( 3, $export['summary']['exported'], 'Both positive and negative candidate states exported' );
same( 3, $export['summary']['edges'], 'Direct, redirect and missing occurrence retained' );
same( 1, $export['summary']['status']['redirect-source'], 'Excluded redirect counted' );
same( true, $export['summary']['exhausted_bound'], 'Bound exhausted, not a certificate' );
same( false, $export['summary']['coverage_certified'], 'Export cannot certify coverage' );
$loaded = GraphSnapshot::loadSqlite( $path, $file );
same( 0600, fileperms( $file ) & 0777, 'Detached database private' );
same( 3, $loaded['sources'], 'All observed source states loaded' );
same( 3, $loaded['edges'], 'All occurrences loaded' );
same( $export['summary']['dependencies'], $loaded['dependencies'], 'Actual dependency distribution retained' );
same( false, $loaded['coverage_certified'], 'Detached database is never a certificate' );
$offline = new PDO( 'sqlite:' . $file );
same( 3, (int)$offline->query( 'SELECT COUNT(*) FROM wk_argument_graph_page' )->fetchColumn(), 'Exact state count' );
same( 0, (int)$offline->query( 'SELECT COUNT(*) FROM wk_argument_graph_change WHERE wagc_checkpoint IS NOT NULL' )->fetchColumn(),
	'No detached checkpoint' );
same( 0, (int)$offline->query( "SELECT COUNT(*) FROM sqlite_master WHERE type='table' AND name IN ('page','revision','text')" )->fetchColumn(),
	'No MediaWiki content tables in detached file' );
$offlineRows = $offline->query( 'SELECT * FROM wk_argument_graph_edge ORDER BY wage_parent,wage_type,wage_position' )->fetchAll( PDO::FETCH_OBJ );
$actualRows = $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
	->orderBy( [ 'wage_parent', 'wage_type', 'wage_position' ] )->caller( __METHOD__ )->fetchResultSet();
$canonical = static function ( iterable $rows ): array {
	$result = [];
	foreach ( $rows as $row ) {
		$result[] = [ 'wage_parent' => (int)$row->wage_parent ] + GraphStore::edgeFromRow( $row );
	}
	return $result;
};
same( $canonical( $actualRows ), $canonical( $offlineRows ), 'Detached rows equal original native staging rows' );
same( $beforeEpoch, Journal::epoch( $db ), 'Export and import did not write original graph' );
$commit();
$offline = null;

$reject = static function ( callable $call, string $message ): void {
	try {
		$call();
	} catch ( RuntimeException | UnexpectedValueException | JsonException | InvalidArgumentException $e ) {
		return;
	}
	throw new RuntimeException( $message );
};
$originalBytes = file_get_contents( $path );
$reject( static fn () => GraphSnapshot::export( $path, 0, null, 1, false, 0 ), 'Existing export must not be overwritten' );
same( $originalBytes, file_get_contents( $path ), 'Original export preserved' );
$reject( static fn () => GraphSnapshot::loadSqlite( $path, $file ), 'Existing database must not be overwritten' );
$truncated = $temporary . '/truncated.jsonl';
file_put_contents( $truncated, substr( $originalBytes, 0, -30 ) );
$failed = $temporary . '/failed.sqlite';
$reject( static fn () => GraphSnapshot::loadSqlite( $truncated, $failed ), 'Interrupted export must not load' );
check( !file_exists( $failed ), 'Failed import leaves no partial database' );
$modified = $temporary . '/modified.jsonl';
$lines = explode( "\n", trim( $originalBytes ) );
$record = json_decode( $lines[1], true, 512, JSON_THROW_ON_ERROR );
$record['state']['wagp_title'] .= '_altered';
$lines[1] = json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
file_put_contents( $modified, implode( "\n", $lines ) . "\n" );
$reject( static fn () => GraphSnapshot::loadSqlite( $modified, $failed ), 'Changed row must invalidate stream digest' );
check( !file_exists( $failed ), 'Tampered import leaves no partial database' );
$partial = GraphSnapshot::export( $temporary . '/partial.jsonl', 0, null, 1, true, 0 );
same( false, $partial['summary']['exhausted_bound'], 'Partial range explicitly reported' );
same( false, GraphSnapshot::loadSqlite( $temporary . '/partial.jsonl', $temporary . '/partial.sqlite' )['exhausted_bound'],
	'Partial observations can be inspected but remain partial' );
// Exercise exact ordered series validation, including a target whose
// source state is in a later shard. Use the same visitor as the loader.
$firstShard = $temporary . '/first.jsonl';
$secondShard = $temporary . '/second.jsonl';
GraphSnapshot::export( $firstShard, 0, $childId, 100000, true, 0 );
GraphSnapshot::export( $secondShard, $childId, null, 100000, true, 0 );
$visited = [];
$series = GraphSnapshot::visitSeries( [ $firstShard, $secondShard ],
	static function ( array $state, array $rows ) use ( &$visited ): void {
		$visited[$state['wagp_page']] = count( $rows );
	} );
same( 2, $series['streams'], 'Two independently verified contiguous shards' );
same( 3, $series['sources'], 'All observed states across shards' );
same( 3, $series['edges'], 'All occurrences across shards' );
same( 3, count( $visited ), 'Every source visited once' );
$noop = static function ( array $state, array $rows ): void {};
$reject( static fn () => GraphSnapshot::visitSeries( [ $secondShard, $firstShard ], $noop ), 'Reversed ranges rejected' );
$reject( static fn () => GraphSnapshot::visitSeries( [ $firstShard, $firstShard ], $noop ), 'Overlapping ranges rejected' );
$reject( static fn () => GraphSnapshot::visitSeries( [ $temporary . '/partial.jsonl', $secondShard ], $noop ),
	'Incomplete first range rejected' );

// Run the actual detached benchmark in a separate disposable database.
// No SQL from the benchmark is executed in this source fixture.
$runBenchmark = static function ( array $args ): array {
	$process = proc_open( [ PHP_BINARY, __DIR__ . '/argumentGraphSnapshotBenchmark.php', ...$args ],
		[ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
	check( is_resource( $process ), 'Start isolated benchmark process' );
	fclose( $pipes[0] );
	$output = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	$errors = stream_get_contents( $pipes[2] );
	fclose( $pipes[2] );
	same( 0, proc_close( $process ), 'Detached benchmark child: ' . $errors );
	return json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
};
$measured = $runBenchmark( [ $firstShard, '2', $secondShard ] );
same( 2, $measured['snapshot']['streams'], 'Measured adapter loaded both validated streams directly' );
same( 0, $measured['dangling_or_wrong_kind_occurrences'], 'Endpoint in another shard not counted missing' );
same( 'measured-observations', $measured['status'], 'Round-trip benchmark actually measured the fixture' );
same( $db->getType(), $measured['adapter'], 'Measured actual adapter' );
same( 2, $measured['strata']['uniform']['pairs'], 'Both distinct argument pairs sampled' );
same( [ 'path' => 1, 'no_path' => 1 ], $measured['strata']['uniform']['oracle'], 'Both known outcomes measured' );
same( 1, $measured['strata']['known-path']['pairs'], 'Known positive path sampled' );
foreach ( $measured['strata']['uniform']['methods'] as $name => $metrics ) {
	same( 2, $metrics['determinate_ms']['n'], "Both outcomes verified for $name" );
	same( [], $metrics['unavailable'], "Complete tiny fixture for $name" );
}
same( false, $measured['coverage_certified'], 'Offline benchmark cannot certify source coverage' );
if ( $db->getType() === 'mysql' ) {
	$session = $runBenchmark( [ '--temporary', $firstShard, '2', $secondShard ] );
	same( true, $session['temporary_tables'], 'Actual InnoDB temporary-table trial' );
	same( 0, $session['permanent_graph_tables'], 'No persistent graph tables in temporary trial' );
	same( $measured['snapshot'], $session['snapshot'], 'Same rows and original digest in both trials' );
	foreach ( $measured['strata'] as $label => $stratum ) {
		same( $stratum['oracle'], $session['strata'][$label]['oracle'], 'Same oracle workload' );
		foreach ( $stratum['methods'] as $method => $metrics ) {
			$other = $session['strata'][$label]['methods'][$method];
			same( $metrics['determinate_ms']['n'], $other['determinate_ms']['n'], 'Same determinate count' );
			same( $metrics['unavailable'], $other['unavailable'], 'Same availability' );
			same( $metrics['expanded_or_returned_nodes'], $other['expanded_or_returned_nodes'], 'Same graph work' );
		}
	}
	// Exercise the exact hosting entry point against a database which
	// ALREADY has populated ordinary graph tables and real wiki pages.
	// Use a distinct connection, a random prefix and only detached rows.
	$countsBefore = [];
	foreach ( [ 'page', 'revision', GraphStore::PAGES, GraphStore::EDGES, Journal::TABLE ] as $table ) {
		$countsBefore[$table] = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( $table )
			->caller( __METHOD__ )->fetchField();
	}
	$commit();
	$permanentRows = static function () use ( $db, $commit ): string {
		$rows = [];
		foreach ( [ GraphStore::PAGES => 'wagp_page', GraphStore::EDGES => [ 'wage_parent', 'wage_type', 'wage_position' ],
			Journal::TABLE => [ 'wagc_namespace', 'wagc_title', 'wagc_page' ] ] as $table => $order ) {
			$rows[$table] = iterator_to_array( $db->newSelectQueryBuilder()->select( '*' )->from( $table )
				->orderBy( $order )->caller( __METHOD__ )->fetchResultSet() );
		}
		$commit();
		return hash( 'sha256', serialize( $rows ) );
	};
	$originalGraph = $permanentRows();
	$host = GraphSnapshotBenchmark::temporary( $services->getMainConfig(), [ $firstShard, $secondShard ], 2, $language, 0 );
	same( true, $host['session_only'], 'Hosting entry point has dedicated session' );
	same( 0, $host['permanent_graph_tables'], 'No persistent tables created in populated database' );
	same( $session['snapshot'], $host['snapshot'], 'Same detached evidence despite populated original graph' );
	// Exercise the actual maintenance script and DB_NONE bootstrap, not
	// only its shared PHP method. The configuration is a private fixture.
	$cliConfig = $temporary . '/BenchmarkSettings.php';
	$settings = [
		'Server' => 'https://example.test', 'ScriptPath' => '/w', 'Sitename' => 'Graph benchmark fixture',
		'LanguageCode' => $language, 'DBtype' => 'mysql', 'DBserver' => 'localhost:' . $testSocket,
		'DBuser' => 'root', 'DBpassword' => '', 'DBname' => $testDatabase,
		'MainCacheType' => CACHE_NONE, 'MessageCacheType' => CACHE_NONE, 'ParserCacheType' => CACHE_NONE,
		'CacheDirectory' => $temporary, 'SecretKey' => 'isolated-benchmark-settings',
		'UseDatabaseMessages' => false, 'JobRunRate' => 0, 'ReadOnly' => 'Detached benchmark',
	];
	$settingsCode = "<?php\n";
	foreach ( $settings as $key => $value ) {
		$settingsCode .= '$wg' . $key . ' = ' . var_export( $value, true ) . ";\n";
	}
	$settingsCode .= "wfLoadExtension( 'Wikidebates', " . var_export( dirname( __DIR__ ) . '/extension.json', true ) . " );\n";
	file_put_contents( $cliConfig, $settingsCode );
	chmod( $cliConfig, 0600 );
	$process = proc_open( [ PHP_BINARY, dirname( __DIR__ ) . '/maintenance/BenchmarkArgumentGraph.php',
		'--conf=' . $cliConfig, '--temporary-only', '--pairs=2', '--pause-ms=0', $firstShard, $secondShard ],
		[ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
	check( is_resource( $process ), 'Start actual maintenance command' );
	fclose( $pipes[0] );
	$output = stream_get_contents( $pipes[1] );
	fclose( $pipes[1] );
	$errors = stream_get_contents( $pipes[2] );
	fclose( $pipes[2] );
	same( 0, proc_close( $process ), 'CLI benchmark fixture: ' . $errors . $output );
	$cliResult = json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
	same( $host['snapshot'], $cliResult['snapshot'], 'Maintenance argument and configuration binding verified' );
	same( true, $cliResult['session_only'], 'Maintenance uses standalone session' );
	same( 0, $cliResult['permanent_graph_tables'], 'Maintenance created no permanent tables' );
	$reject( static fn () => GraphSnapshotBenchmark::temporary( $services->getMainConfig(),
		[ $firstShard, $truncated ], 2, $language, 0 ), 'Corrupt series must abort temporary session' );
	$reject( static fn () => GraphSnapshotBenchmark::temporary( $services->getMainConfig(),
		[ $firstShard, $secondShard ], 2, $language === 'fr' ? 'en' : 'fr', 0 ), 'Wrong wiki language refused' );
	same( $originalGraph, $permanentRows(), 'Success and failed trials leave actual permanent graph unchanged' );
	foreach ( $countsBefore as $table => $count ) {
		same( $count, (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( $table )
			->caller( __METHOD__ )->fetchField(), 'Permanent row count unchanged for ' . $table );
	}
	$commit();
	echo "OK: $language MariaDB dedicated prefixed temporary session in populated wiki, exact source graph unchanged after success and failure\n";
	echo "OK: $language MariaDB actual temporary-table traversal, same oracle and work, no permanent graph tables\n";
}
same( $beforeEpoch, Journal::epoch( $db ), 'Separate benchmark did not change original wiki' );
$commit();
echo "OK: $language {$db->getType()} detached graph observation export/import, private files, exact edges, no checkpoint, transfer integrity and offline benchmark\n";

$batch = static function ( int $id ) use ( $language, $commit ): array {
	$result = GraphStoredAudit::inspectBatch( [ $id ], $language, time() );
	$commit();
	return $result;
};
$state = static function ( int $id ) use ( $db, $commit ): array {
	$row = (array)$db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
		->where( [ 'wagp_page' => $id ] )->caller( __METHOD__ )->fetchRow();
	$commit();
	return $row;
};
$update = static function ( string $table, array $fields, array $where ) use ( $db, $commit ): void {
	$db->update( $table, $fields, $where, __METHOD__ );
	$commit();
};
$expectIssue = static function ( int $id, string $reason ) use ( $batch ): void {
	$report = $batch( $id );
	same( 1, $report['issues'][$reason] ?? 0, 'Expected stored issue: ' . $reason );
};
$original = $state( $parentId );

// Every LISTED dependency can be current while an entire dependency
// observation is omitted. Literal fields cannot independently witness
// the complete transclusion inventory. The fresh comparison must.
check( count( json_decode( $original['wagp_dependencies'], true, 512, JSON_THROW_ON_ERROR ) ) > 0,
	'Fixture really depends on a template' );
$update( GraphStore::PAGES, [ 'wagp_dependencies' => '[]' ], [ 'wagp_page' => $parentId ] );
same( 'observations-match', $runLiteral()['status'], 'Omitted dependency escapes listed-identity and literal checks' );
$fresh = $runFresh();
same( 'discrepancies', $fresh['status'], 'Fresh parse detects missing dependency' );
same( [ 'fresh-stale-state' => 1 ], $fresh['issues'], 'Missing dependency is a state discrepancy' );
same( 1, $fresh['fresh_sources_without_agreement'], 'One source without fresh agreement' );
same( '[]', $state( $parentId )['wagp_dependencies'], 'Audit did not repair omitted dependency' );
$update( GraphStore::PAGES, [ 'wagp_dependencies' => $original['wagp_dependencies'] ], [ 'wagp_page' => $parentId ] );

// Ordinary pages are a necessary part of coverage. A false positive
// zero-edge argument can pass the previous audit because its source
// lacks a literal witness. A fresh no-call must disagree.
$plainId = $plainRevision->getPageId();
$plainState = $state( $plainId );
$update( GraphStore::PAGES, [
	'wagp_kind' => RelationRows::ARGUMENT, 'wagp_status' => 'candidate',
], [ 'wagp_page' => $plainId ] );
same( 'observations-match', $runLiteral()['status'], 'False positive on plain page escapes prior checks' );
$fresh = $runFresh();
same( 'discrepancies', $fresh['status'], 'Fresh parse detects false classification' );
same( [ 'fresh-stale-state' => 1 ], $fresh['issues'], 'Classification mismatch reported' );
same( 1, $fresh['fresh_sources_without_agreement'], 'False positive not counted as matching' );
$update( GraphStore::PAGES, [
	'wagp_kind' => $plainState['wagp_kind'], 'wagp_status' => $plainState['wagp_status'],
], [ 'wagp_page' => $plainId ] );
same( 'observations-match', $runFresh()['status'], 'Restored source and dependency observations agree' );

// Removing a final relation and recomputing the hash can defeat an
// identity/digest-only check. The independent literal witness detects it.
$allRows = [];
foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
	->where( [ 'wage_parent' => $parentId ] )->orderBy( [ 'wage_type', 'wage_position' ] )
	->caller( __METHOD__ )->fetchResultSet() as $row ) {
	$allRows[] = GraphStore::edgeFromRow( $row );
}
$commit();
$lastRow = array_pop( $allRows );
$db->delete( GraphStore::EDGES, [
	'wage_parent' => $parentId, 'wage_type' => $lastRow['wage_type'], 'wage_position' => $lastRow['wage_position'],
], __METHOD__ );
$update( GraphStore::PAGES, [ 'wagp_edges_hash' => GraphStore::edgeHash( $allRows ) ], [ 'wagp_page' => $parentId ] );
$clean();
$literal = $runLiteral();
same( 'discrepancies', $literal['status'], 'Literal audit detects plausible incomplete graph' );
same( 1, $literal['issues']['literal-different'], 'Missing last occurrence detected independently of digest' );
$fresh = $runFresh();
same( 1, $fresh['issues']['fresh-changed-edges'], 'Fresh projection also detects missing occurrence' );
same( 1, $fresh['issues']['literal-different'], 'Combined audit preserves independent literal evidence' );
same( 1, $fresh['issue_sources'], 'A source with both discrepancies counted once' );
$db->insert( GraphStore::EDGES, [ 'wage_parent' => $parentId ] + $lastRow, __METHOD__ );
$update( GraphStore::PAGES, [ 'wagp_edges_hash' => $original['wagp_edges_hash'] ], [ 'wagp_page' => $parentId ] );
same( 'observations-match', $runLiteral()['status'], 'Restored exact rows agree' );

// All consulted identities can be correct even if the alleged redirect
// path is wrong. Replace its terminal with the real missing name while
// preserving the initial target and recomputing the complete edge hash.
// Neither the literal initial-target witness nor the digest detects this.
$exactRows = array_merge( $allRows, [ $lastRow ] );
$redirectIndex = 1;
$redirectRow = $exactRows[$redirectIndex];
$trace = json_decode( $redirectRow['wage_trace'], true, 512, JSON_THROW_ON_ERROR );
same( 2, count( $trace ), 'Fixture contains one actual redirect hop' );
$trace[1] = [ 'title' => $missing->getDBkey(), 'id' => null, 'revision' => null, 'status' => 'missing' ];
$forgedRows = $exactRows;
$forgedRows[$redirectIndex] = array_replace( $redirectRow, [
	'wage_child' => null, 'wage_resolution' => 'broken-redirect',
	'wage_trace' => json_encode( $trace, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ),
] );
$redirectKey = [
	'wage_parent' => $parentId, 'wage_type' => $redirectRow['wage_type'],
	'wage_position' => $redirectRow['wage_position'],
];
$update( GraphStore::EDGES, $forgedRows[$redirectIndex], $redirectKey );
$update( GraphStore::PAGES, [ 'wagp_edges_hash' => GraphStore::edgeHash( $forgedRows ) ], [ 'wagp_page' => $parentId ] );
$forged = $runLiteral();
same( 'discrepancies', $forged['status'], 'False redirect path cannot pass the literal audit' );
same( [ 'redirect-path-mismatch' => 1 ], $forged['issues'], 'Only independent path witness detects forged terminal' );
same( 2, $forged['literal']['agrees'], 'Initial literal targets and ordered occurrences remain identical' );
$update( GraphStore::EDGES, $redirectRow, $redirectKey );
$update( GraphStore::PAGES, [ 'wagp_edges_hash' => $original['wagp_edges_hash'] ], [ 'wagp_page' => $parentId ] );
$clean();

$update( GraphStore::PAGES, [ 'wagp_fingerprint' => str_repeat( 'a', 64 ) ], [ 'wagp_page' => $parentId ] );
$expectIssue( $parentId, 'source-identity-changed' );
$update( GraphStore::PAGES, [ 'wagp_fingerprint' => $original['wagp_fingerprint'] ], [ 'wagp_page' => $parentId ] );
$update( GraphStore::PAGES, [ 'wagp_dependencies' => '{' ], [ 'wagp_page' => $parentId ] );
$expectIssue( $parentId, 'invalid-dependencies' );
$update( GraphStore::PAGES, [ 'wagp_dependencies' => $original['wagp_dependencies'] ], [ 'wagp_page' => $parentId ] );
$update( GraphStore::PAGES, [ 'wagp_valid_until' => time() ], [ 'wagp_page' => $parentId ] );
$expectIssue( $parentId, 'expired-state' );
$update( GraphStore::PAGES, [ 'wagp_valid_until' => $original['wagp_valid_until'] ], [ 'wagp_page' => $parentId ] );

$update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_COMMENT ], [ 'rev_id' => $templateRevision->getId() ] );
$expectIssue( $parentId, 'dependency-changed' );
$update( 'revision', [ 'rev_deleted' => 0 ], [ 'rev_id' => $templateRevision->getId() ] );
$update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_COMMENT ], [ 'rev_id' => $aliasRevision->getId() ] );
$expectIssue( $parentId, 'target-identity-changed' );
$update( 'revision', [ 'rev_deleted' => 0 ], [ 'rev_id' => $aliasRevision->getId() ] );
$update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ], [ 'rev_id' => $child->getId() ] );
$expectIssue( $parentId, 'target-identity-changed' );
$expectIssue( $childId, 'source-identity-changed' );
$update( 'revision', [ 'rev_deleted' => 0 ], [ 'rev_id' => $child->getId() ] );

$childState = $state( $childId );
$update( GraphStore::PAGES, [
	'wagp_kind' => GraphCandidate::NO_NATIVE_CALL, 'wagp_status' => GraphCandidate::NO_CALL_STATUS,
], [ 'wagp_page' => $childId ] );
$expectIssue( $parentId, 'terminal-state-mismatch' );
same( 'discrepancies', $terminalCompare()['status'],
	'Global final check also rejects corrupted terminal kind' );
$commit();
$update( GraphStore::PAGES, [
	'wagp_kind' => $childState['wagp_kind'], 'wagp_status' => $childState['wagp_status'],
], [ 'wagp_page' => $childId ] );

$first = [ 'wage_parent' => $parentId, 'wage_type' => 3, 'wage_position' => 1 ];
$direct = (array)$db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
	->where( $first )->caller( __METHOD__ )->fetchRow();
$commit();
foreach ( [
	[ 'wage_child' => null ],
	[ 'wage_child' => $plainRevision->getPageId() ],
	[ 'wage_target_title' => '' ],
	[ 'wage_target_title' => $direct['wage_target_title'] . ' ' ],
	[ 'wage_target_page' => null ],
	[ 'wage_target_revision' => 0 ],
	[ 'wage_trace' => '{' ],
	[ 'wage_trace' => '[]' ],
	[ 'wage_resolution' => 'wrong-kind', 'wage_child' => null ],
] as $damage ) {
	$update( GraphStore::EDGES, $damage, $first );
	same( 'discrepancies', $terminalCompare()['status'], 'Compact audit refuses malformed or mismatched direct claim' );
	$update( GraphStore::EDGES, array_intersect_key( $direct, $damage ), $first );
}
// Wrong-kind is a real resolved terminal, not an omitted occurrence.
// Use an existing valid target state with the debate kind in this
// isolated terminal-contract fixture; restore every altered field.
$update( GraphStore::PAGES, [ 'wagp_kind' => RelationRows::DEBATE ], [ 'wagp_page' => $childId ] );
$update( GraphStore::EDGES, [ 'wage_resolution' => 'wrong-kind', 'wage_child' => null ], $first );
$wrongKind = $terminalCompare();
same( 1, $wrongKind['mismatch_occurrences'], 'Valid wrong-kind direct claim passes; old redirected argument fails' );
if ( $db->getType() === 'mysql' ) {
	same( 1, $wrongKind['sql_direct_matches'], 'Valid direct wrong-kind checked in SQL' );
}
$update( GraphStore::EDGES, array_intersect_key( $direct, [ 'wage_resolution' => true, 'wage_child' => true ] ), $first );
$update( GraphStore::PAGES, [ 'wagp_kind' => $childState['wagp_kind'] ], [ 'wagp_page' => $childId ] );
same( 'observations-match', $terminalCompare()['status'], 'Terminal bytes restored exactly' );
$update( GraphStore::PAGES, [ 'wagp_valid_until' => time() ], [ 'wagp_page' => $childId ] );
same( 'discrepancies', $terminalCompare()['status'], 'Expired direct and redirected terminal cannot pass' );
$update( GraphStore::PAGES, [ 'wagp_valid_until' => $childState['wagp_valid_until'] ], [ 'wagp_page' => $childId ] );
if ( $db->getType() === 'mysql' ) {
	// Scale the terminal-only contract, not the global source coverage.
	// Use exact copies of actual stored direct and redirect observations
	// with synthetic parent IDs on this disposable database only.
	$redirect = (array)$db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
		->where( [ 'wage_parent' => $parentId, 'wage_type' => 3, 'wage_position' => 2 ] )
		->caller( __METHOD__ )->fetchRow();
	$commit();
	check( $redirect['wage_trace'] !== null, 'Real redirect trace for compact audit scale fixture' );
	$copies = [];
	for ( $i = 1; $i <= 4000; $i++ ) {
		$copies[] = array_replace( $direct, [ 'wage_parent' => 4000000000 + $i ] );
	}
	for ( $i = 4001; $i <= 4300; $i++ ) {
		$copies[] = array_replace( $redirect, [ 'wage_parent' => 4000000000 + $i ] );
	}
	for ( $i = 4301; $i <= 4420; $i++ ) {
		$copies[] = array_replace( $direct, [ 'wage_parent' => 4000000000 + $i, 'wage_child' => null ] );
	}
	foreach ( array_chunk( $copies, 100 ) as $rows ) {
		$db->insert( GraphStore::EDGES, $rows, __METHOD__ );
	}
	$commit();
	$timings = $db->doAtomicSection( __METHOD__, static function () use ( $db, $language ): array {
		$now = time();
		$start = hrtime( true );
		$reference = GraphStoredAudit::terminalCoverage( $db, $language, $now );
		$referenceMs = ( hrtime( true ) - $start ) / 1e6;
		$start = hrtime( true );
		$compact = GraphStoredAudit::terminalCoverageCompact( $db, $language, $now );
		$compactMs = ( hrtime( true ) - $start ) / 1e6;
		same( $reference, array_intersect_key( $compact, $reference ),
			'Large mixed terminal report and first 100 bad sources match exactly' );
		same( 4422, $compact['checked_occurrences'], 'Every actual stored and synthetic resolved occurrence checked' );
		same( 4001, $compact['sql_direct_matches'], 'Healthy direct observations need no PHP transfer' );
		same( 421, $compact['php_reviewed_occurrences'], 'Multiple bounded exception batches exercised' );
		same( 120, $compact['mismatch_sources'], 'All distinct malformed sources counted' );
		same( 100, count( $compact['source_sample'] ), 'Diagnostic sample remains bounded' );
		return [
			'reference_ms' => round( $referenceMs, 3 ), 'compact_ms' => round( $compactMs, 3 ),
			'checked' => $compact['checked_occurrences'], 'sql' => $compact['sql_direct_matches'],
			'php' => $compact['php_reviewed_occurrences'],
		];
	}, IDatabase::ATOMIC_CANCELABLE );
	$commit();
	$db->delete( GraphStore::EDGES, [ 'wage_parent > 4000000000' ], __METHOD__ );
	$commit();
	same( 'observations-match', $terminalCompare()['status'], 'Scale fixture rows fully removed' );
	echo 'WD_COMPACT_TERMINAL_TIMINGS ' . json_encode(
		[ 'language' => $language, 'scope' => 'disposable-terminal-only' ] + $timings, JSON_THROW_ON_ERROR
	) . "\n";
}
echo "WD_COMPACT_TERMINAL_COVERAGE=PASS $language {$db->getType()}\n";
$update( GraphStore::EDGES, [ 'wage_child' => $plainRevision->getPageId() ], $first );
$expectIssue( $parentId, 'edge-digest-mismatch' );
$expectIssue( $parentId, 'invalid-edge-contract' );
// Even a maliciously consistent digest cannot make a wrong terminal ID valid.
$rows = [];
foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
	->where( [ 'wage_parent' => $parentId ] )->orderBy( [ 'wage_type', 'wage_position' ] )
	->caller( __METHOD__ )->fetchResultSet() as $row ) {
	$rows[] = GraphStore::edgeFromRow( $row );
}
$commit();
$update( GraphStore::PAGES, [ 'wagp_edges_hash' => GraphStore::edgeHash( $rows ) ], [ 'wagp_page' => $parentId ] );
$expectIssue( $parentId, 'invalid-edge-contract' );
$update( GraphStore::EDGES, [ 'wage_child' => $childId ], $first );
$update( GraphStore::PAGES, [ 'wagp_edges_hash' => $original['wagp_edges_hash'] ], [ 'wagp_page' => $parentId ] );
$clean();

// New page not captured by an existing parent edge must still block the
// all-source structural audit. A formerly red link must also be re-resolved.
$created = $save( $missing, '{{' . $config['argumentTemplate'] . '}}' );
$report = $run();
same( true, $report['structural_gaps']['source_gap'], 'Unstaged new source discovered globally' );
$expectIssue( $parentId, 'target-identity-changed' );
$stage( $created->getPageId() );
$stage( $parentId );
$clean();

// The same escaped table syntax that previously hid two actual argument
// targets must retain the root, ordered edges and literal source witness.
$tableSource = '{{' . $config['argumentTemplate'] .
	"|summary=\n{{{!}} class=\"wikitable\"\n! Heading\n{{!}}-\n{{!}} Cell\n{{!}}}\n|objections=}}\n__NOINDEX__";
$tableTarget = Title::newFromText( 'WD stored audit escaped table target' );
$tableRev = $save( $tableTarget, $tableSource );
$stage( $tableRev->getPageId() );
$save( $parent, '{{' . $config['argumentTemplate'] . '|justifications=' .
	$tableTarget->getPrefixedText() . '⟬Table target⟬⟭}}' );
$stage( $parentId );
$tableEdge = $db->newSelectQueryBuilder()->select( [ 'wage_resolution', 'wage_child' ] )->from( GraphStore::EDGES )
	->where( [ 'wage_parent' => $parentId ] )->caller( __METHOD__ )->fetchRow();
same( 'argument', $tableEdge->wage_resolution, 'Escaped table target is a real argument' );
same( $tableRev->getPageId(), (int)$tableEdge->wage_child, 'Escaped table resolves to actual child ID' );
$commit();
$tableEvidence = GraphStoredAudit::inspectBatch( [ $tableRev->getPageId(), $parentId ], $language, time(), true, true, true );
same( 'observations-match', $tableEvidence['status'], 'Both table target and parent independently agree' );
same( 2, $tableEvidence['literal']['agrees'], 'Both literal witnesses agree including NOINDEX' );
$commit();
$save( $parent, $parentSource );
$stage( $parentId );
// Keep earlier exact fixture totals unchanged: remove only the synthetic
// graph state, and convert the fixture target to a redirect outside inventory.
$save( $tableTarget, '#REDIRECT [[' . $target->getText() . ']]' );
$prepared = GraphStore::preparePage( $tableRev->getPageId(), false, true );
$commit();
same( 'excluded-cleared', GraphStore::applyPrepared( $prepared ), 'Redirect fixture leaves graph inventory' );
$commit();
$clean();

// A literal nonargument endpoint is not yet a certified resolved absence.
$unverified = $save( $parent, '{{' . $config['argumentTemplate'] . '|justifications=' .
	$plain->getPrefixedText() . '⟬Unknown kind⟬⟭}}' );
$stage( $parentId );
$expectIssue( $parentId, 'unresolved-target-kind' );
$unresolvedRows = GraphCoverage::unresolvedEdges( $db );
same( [ [
	'source_id' => $parentId, 'role' => RelationRows::JUSTIFICATION, 'position' => 1,
	'target_id' => $plainRevision->getPageId(), 'target_revision' => $plainRevision->getId(),
	'resolution' => 'unverified',
] ], $unresolvedRows['unresolved_sample'], 'Exact unresolved source/occurrence/target diagnostics' );
same( false, $unresolvedRows['unresolved_sample_truncated'], 'Small sample not truncated' );
$commit();
$save( $parent, $parentSource );
$stage( $parentId );
$clean();
same( [], GraphCoverage::unresolvedEdges( $db )['unresolved_sample'], 'Restored graph retains no unresolved diagnostics' );
$commit();

$identity = [ 'namespace' => NS_MAIN, 'title' => $parent->getDBkey(), 'page' => $parentId ];
$record = static function () use ( $db, $identity, $commit ): void {
	$db->doAtomicSection( __METHOD__, static fn () => Journal::record( $db, [ $identity ] ), IDatabase::ATOMIC_CANCELABLE );
	$commit();
};
$record();
same( 'journal-not-stable', $run()['status'], 'Existing dirty token vetoes clean report' );
same( 'journal-not-stable', $runFresh()['status'], 'Fresh scan cannot bypass dirty journal' );
$drain = static function () use ( $db, $commit ): void {
	$entries = Journal::pending( $db );
	$db->doAtomicSection( __METHOD__, static function () use ( $db, $entries ): void {
		foreach ( $entries as $entry ) {
			check( Journal::acknowledge( $db, $entry ), 'Fixture-only acknowledgement' );
		}
	}, IDatabase::ATOMIC_CANCELABLE );
	$commit();
};
$drain();
$clean();
$changed = $run( 100000, static function ( array $report ) use ( $record ): void {
	if ( $report['sources'] === 2 ) {
		$record();
	}
} );
same( 'journal-not-stable', $changed['status'], 'New dirty token during audit vetoes clean report' );
$drain();
$changed = $run( 100000, static function ( array $report ) use ( $stage, $parentId ): void {
	if ( $report['sources'] === 2 ) {
		$stage( $parentId );
	}
} );
same( 'journal-not-stable', $changed['status'], 'Competing graph write during scan vetoes clean report' );
$clean();
$changed = $runFresh( 100000, static function ( array $report ) use ( $stage, $parentId ): void {
	if ( $report['sources'] === 2 ) {
		$stage( $parentId );
	}
} );
same( 'journal-not-stable', $changed['status'], 'Competing graph write also vetoes combined fresh scan' );
same( 'observations-match', $runFresh()['status'], 'New full fresh scan agrees' );
same( false, Journal::matchesFence( $db, hash( 'sha256', 'synthetic' ), time() ),
	'Read-only stored audit never publishes a checkpoint' );
$commit();
// A real broken redirect must remain distinct from a forged path.
$broken = Title::newFromText( 'WD stored audit never created' );
$save( $alias, '#REDIRECT [[' . $broken->getPrefixedText() . ']]' );
$stage( $parentId );
$report = $runLiteral();
same( 'observations-match', $report['status'], 'Actual hop to missing terminal is valid evidence' );
same( 1, $report['redirect_revisions_checked'], 'Broken redirect revision checked from source' );
$save( $alias, '#REDIRECT [[' . $target->getPrefixedText() . ']]' );
$stage( $parentId );
$clean();

// Check actual local storage, including public transclusions and
// redirect hops. These exceptional mutations affect only the disposable
// DB, before installing the capture contract below.
$storageBatch = static function () use ( $parentId, $language, $commit ): array {
	$result = GraphStoredAudit::inspectBatch( [ $parentId ], $language, time(), false, false, true );
	$commit();
	return $result;
};
$storage = $storageBatch();
same( 'observations-match', $storage['status'], 'Current stored public inputs match actual local content' );
check( ( $storage['storage']['agrees'] ?? 0 ) >= 4, 'Source, target, redirect and dependency inputs checked' );
same( [ 'agrees' ], array_keys( $storage['storage'] ), 'No unsupported storage in the fixture' );

$input = AnonymousCacheSafety::forTitles( [ 'parent' => $parent, 'alias' => $alias,
	'model' => $template, 'missing' => Title::newFromText( 'WD input absent' ) ] );
$commit();
same( [ 'parent' => 'agrees', 'alias' => 'agrees', 'model' => 'agrees' ],
	GraphInputEvidence::inspect( $db, $input ), 'Missing input does not trigger a blob query' );
$commit();
// Compare the actual callback's text hash against independently read
// storage. An injected different hash must not count as agreement even
// when the revision service itself matches SQL bytes.
$traced = GraphCandidate::inspect( $parent, false, true, true );
same( 'candidate', $traced['status'], 'Actual traced projection available' );
$hash = $traced['template_evidence']['hashes'][NS_TEMPLATE . ':' . $template->getDBkey()];
same( [ 'model' => 'agrees' ], GraphInputEvidence::inspect( $db, [ 'model' => $input['model'] ],
	[ 'model' => [ $hash => true ] ] ), 'Fetched model bytes match independent SQL witness' );
same( [ 'model' => 'parsed-text-mismatch' ], GraphInputEvidence::inspect( $db, [ 'model' => $input['model'] ],
	[ 'model' => [ hash( 'sha256', 'different parser input' ) => true ] ] ), 'Different fetched text not witnessed by metadata' );
same( [ 'model' => 'parsed-text-mismatch' ], GraphInputEvidence::inspect( $db, [ 'model' => $input['model'] ],
	[ 'model' => [ $hash => true, hash( 'sha256', 'second input' ) => true ] ] ), 'Conflicting batch fetch hashes refused' );
$commit();
$revisionId = $input['parent']['identity']['revisionId'];
$slotRow = static function ( int $revisionId ) use ( $db, $commit ): object {
	$row = $db->newSelectQueryBuilder()->select( [
		'r.rev_id', 'r.rev_page', 's.slot_content_id', 's.slot_origin',
		'c.content_address', 'c.content_size', 'c.content_sha1',
	] )->from( 'revision', 'r' )->join( 'slots', 's', 's.slot_revision_id=r.rev_id' )
		->join( 'content', 'c', 'c.content_id=s.slot_content_id' )
		->where( [ 'r.rev_id' => $revisionId ] )->caller( __METHOD__ )->fetchRow();
	$commit();
	check( $row !== false, 'Fixture current slot' );
	return $row;
};
$blobRow = static function ( object $slot ) use ( $db, $commit ): object {
	check( preg_match( '/^tt:([1-9][0-9]*)$/D', $slot->content_address, $match ) === 1,
		'Fixture uses local text storage' );
	$row = $db->newSelectQueryBuilder()->select( '*' )->from( 'text' )
		->where( [ 'old_id' => (int)$match[1] ] )->caller( __METHOD__ )->fetchRow();
	$commit();
	check( $row !== false, 'Actual local blob row' );
	return $row;
};
$slot = $slotRow( $revisionId );
$blob = $blobRow( $slot );
$record = $services->getRevisionLookup()->getRevisionById( $revisionId, IDBAccessObject::READ_LATEST );
$originalText = $record->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC )->getText();
$commit();
$blobWhere = [ 'old_id' => (int)$blob->old_id ];
$restoreBlob = static function ( object $row ) use ( $update, $db ): void {
	$update( 'text', [
		'old_text' => $db->encodeBlob( $row->old_text ), 'old_flags' => $row->old_flags,
	], [ 'old_id' => (int)$row->old_id ] );
};
$badText = 'X' . substr( $originalText, 1 );
check( $badText !== $originalText && strlen( $badText ) === strlen( $originalText ), 'Same-length corruption fixture' );
try {
	$update( 'text', [ 'old_text' => $db->encodeBlob( $badText ), 'old_flags' => 'utf-8' ], $blobWhere );
	$bad = $storageBatch();
	same( 'discrepancies', $bad['status'], 'Raw storage change without revision change is detected' );
	same( 1, $bad['issues']['storage-content-digest-mismatch'] ?? 0, 'Actual content digest differs' );
	same( $input['parent'], AnonymousCacheSafety::forTitles( [ 'parent' => $parent ] )['parent'],
		'Source identity alone did not reveal the mutation' );
	$commit();

	$update( 'text', [ 'old_flags' => 'external,utf-8' ], $blobWhere );
	same( 1, $storageBatch()['issues']['storage-unsupported-blob-flags'] ?? 0, 'Unsupported flags are not agreement' );

	$update( 'text', [ 'old_text' => $db->encodeBlob( gzdeflate( $originalText ) ),
		'old_flags' => 'utf-8,gzip' ], $blobWhere );
	same( 'observations-match', $storageBatch()['status'], 'MW compressed local bytes are decoded exactly' );
} finally {
	$restoreBlob( $blob );
}
$clean();

// Retain a real old RevisionRecord and test the comparison boundary.
// This injects a stale-record witness; it does not claim that the
// fixture cache actually returned stale data.
$compareRecord = new ReflectionMethod( GraphInputEvidence::class, 'compareRecord' );
same( 'agrees', $compareRecord->invoke( null, $record, $slot, $originalText ), 'Real retained revision matches original SQL slot' );
$changedSlot = clone $slot;
$changedSlot->content_sha1 = SlotRecord::base36Sha1( $badText );
same( 'slot-service-mismatch', $compareRecord->invoke( null, $record, $changedSlot, $badText ),
	'Stale materialized revision disagrees with coherently rewritten slot metadata' );
same( 'content-service-mismatch', $compareRecord->invoke( null, $record, $slot, $badText ),
	'Identical slot metadata cannot substitute for checking materialized bytes' );

// A transcluded model, not just a source, can have corrupt storage.
$modelSlot = $slotRow( $input['model']['identity']['revisionId'] );
$modelBlob = $blobRow( $modelSlot );
try {
	$update( 'text', [ 'old_text' => $db->encodeBlob( 'Corrupted model bytes' ), 'old_flags' => 'utf-8' ],
		[ 'old_id' => (int)$modelBlob->old_id ] );
	same( 1, $storageBatch()['issues']['storage-content-digest-mismatch'] ?? 0,
		'Corrupt transclusion marks the source that consulted it' );
} finally {
	$restoreBlob( $modelBlob );
}
same( 'observations-match', $storageBatch()['status'], 'Restored fixture storage matches again' );
echo "OK: $language {$db->getType()} independent local slot/blob witness, source and model corruption, gzip, unsupported flags and stale materialized revision\n";

// Observe actual runtime metadata in both adapters. Changing a
// parser setting without any page or graph write must change its digest.
$runtime = GraphValidationContext::runtime();
same( 'runtime-observed', $runtime['status'], 'Runtime evidence available: ' . json_encode( $runtime, JSON_THROW_ON_ERROR ) );
same( false, $runtime['contract_certified'], 'Runtime observation is not certification' );
same( $runtime, GraphValidationContext::runtime(), 'Repeated runtime observation stable' );
$depth = $GLOBALS['wgMaxTemplateDepth'];
try {
	$GLOBALS['wgMaxTemplateDepth'] = $depth + 1;
	$modified = GraphValidationContext::runtime();
	same( 'runtime-observed', $modified['status'], 'Changed configuration remains observable' );
	check( $runtime['runtime_sha256'] !== $modified['runtime_sha256'], 'Parser setting change affects context' );
	check( $runtime['parts']['settings_sha256'] !== $modified['parts']['settings_sha256'], 'Configuration change isolated' );
} finally {
	$GLOBALS['wgMaxTemplateDepth'] = $depth;
}
same( $runtime, GraphValidationContext::runtime(), 'Original parser setting restored' );

// A read permission change is a distinct source of invalidation even
// if source revision IDs, graph epoch and current journal are unchanged.
$permissions = $GLOBALS['wgGroupPermissions'];
try {
	$GLOBALS['wgGroupPermissions']['*']['read'] = !( $permissions['*']['read'] ?? false );
	check( $runtime['runtime_sha256'] !== GraphValidationContext::runtime()['runtime_sha256'],
		'Anonymous read permission change affects context' );
} finally {
	$GLOBALS['wgGroupPermissions'] = $permissions;
}
same( $runtime, GraphValidationContext::runtime(), 'Original permission configuration restored' );

// Run the combined full audit on actual installed capture definitions.
// These are only disposable databases and the audit cannot publish.
$runBound = static fn ( ?callable $progress = null ): array =>
	GraphStoredAudit::run( $language, 100000, 2, $progress, true, true, true );
same( 'context-unavailable', $runBound()['status'], 'No installed capture means no context-bound result' );
if ( $db->getType() === 'mysql' ) {
	require_once __DIR__ . '/argumentGraphSqlComplement.php';
	require_once __DIR__ . '/argumentGraphSqlQuarantine.php';
	installGraphSqlComplement( $testSocket, $testDatabase, true );
	installGraphSqlQuarantine( $testSocket, $testDatabase );
	$bound = $runBound();
	same( 'observations-match', $bound['status'], 'Full context-bound audit agrees: ' . json_encode( $bound, JSON_THROW_ON_ERROR ) );
	same( true, $bound['context_stable'], 'Both context observations agree' );
	same( 21, $bound['context_start']['capture']['matched_triggers'], 'Actual capture definitions included' );
	same( false, $bound['coverage_certified'], 'Complete evidence observation is still not authority' );
	same( 'locked', $bound['final_boundary'], 'Final structural and context observations behind current journal locks' );
	same( true, $bound['storage_enabled'], 'Context-bound audit checks local storage' );
	same( [ 'agrees' => 6 ], $bound['model_storage'], 'All six models independently checked even if unused' );
	same( [ 'agrees' ], array_keys( $bound['storage'] ), 'All observed public inputs match SQL storage' );
	same( $bound['sources'], $bound['template_witnessed_sources'], 'Every audited source traced independently of ParserOutput' );
	check( $bound['template_fetches'] >= 2, 'Actual template fetches included in context-bound audit' );
	check( $bound['final_boundary_ms'] >= 0, 'Final lock interval measured separately' );
	same( 0, $db->trxLevel(), 'Final audit has released all its locks before returning' );
	same( false, Journal::matchesFence( $db, hash( 'sha256', 'no audit checkpoint' ), time() ),
		'Observation did not publish any readable checkpoint' );
	$commit();

	// Actual changes AFTER the last scanned source and BEFORE the
	// final lock must not be hidden by a clean source scan.
	$conn = new mysqli( 'localhost', 'root', '', $testDatabase, 0, $testSocket );
	$sourceCount = $bound['sources'];
	$originalTouched = $db->newSelectQueryBuilder()->select( 'page_touched' )->from( 'page' )
		->where( [ 'page_id' => $parentId ] )->caller( __METHOD__ )->fetchField();
	$commit();
	$late = $runBound( static function ( array $report ) use ( $sourceCount, $conn, $parentId ): void {
		if ( $report['sources'] === $sourceCount ) {
			check( $conn->query( "UPDATE page SET page_touched='20010101000000' WHERE page_id=$parentId" ) === true,
				'Actual late source mutation' );
		}
	} );
	same( 'journal-not-stable', $late['status'], 'Late actual source change prevents a clean final report' );
	same( 'pending', $late['final_boundary'], 'Current lock sees new dirty identity' );
	same( 0, $late['issue_sources'], 'Mutation occurred after every source was examined' );
	check( is_string( $originalTouched ) && preg_match( '/^\d{14}$/D', $originalTouched ) === 1,
		'Original source timestamp known' );
	check( $conn->query( "UPDATE page SET page_touched='$originalTouched' WHERE page_id=$parentId" ) === true,
		'Restore fixture source timestamp, with a new dirty token' );
	$stage( $parentId );
	$drain();
	// A separate graph writer can also change the repair epoch without
	// leaving a pending source token. Rechecking just queue emptiness
	// would incorrectly accept the preceding scan.
	$lateEpoch = $runBound( static function ( array $report ) use ( $sourceCount, $stage, $parentId ): void {
		if ( $report['sources'] === $sourceCount ) {
			$stage( $parentId );
		}
	} );
	same( 'journal-not-stable', $lateEpoch['status'], 'Late competing graph write vetoes final report' );
	same( 'superseded-epoch', $lateEpoch['final_boundary'], 'Current locked epoch differs' );
	same( false, $lateEpoch['pending_at_end'], 'Epoch conflict detected despite empty queue' );

	// Quarantine observations are explicitly distinct from clean audits.
	// Retain the exact marker even on full agreement: a diagnostic is
	// never a durable authorization for a later maintenance process.
	$runQuarantine = static fn ( ?callable $progress = null, int $limit = 100000 ): array =>
		GraphStoredAudit::run( $language, $limit, 2, $progress, true, true, true, true );
	same( 'quarantine-absent', $runQuarantine()['status'], 'Clean journal is not a quarantined audit' );
	$markGlobal = static function () use ( $db, $commit ): void {
		$db->doAtomicSection( __METHOD__, static fn () => Journal::invalidateAll( $db ), IDatabase::ATOMIC_CANCELABLE );
		$commit();
	};
	$markGlobal();
	$quarantineEntries = Journal::pending( $db );
	$quarantineEpoch = Journal::epoch( $db );
	$commit();
	same( 'journal-not-stable', $runBound()['status'], 'Existing clean audit cannot accept quarantine' );
	$quarantined = $runQuarantine();
	same( 'quarantine-observations-match', $quarantined['status'],
		'Fresh independent audit of unchanged graph under quarantine: ' . json_encode( $quarantined, JSON_THROW_ON_ERROR ) );
	same( 'quarantine-locked', $quarantined['final_boundary'], 'Exact current dirty ranges locked' );
	same( false, $quarantined['journal_stable'], 'Quarantine observation is never clean' );
	same( true, $quarantined['quarantine_tokens_stable'], 'Exact global token remained stable' );
	same( 0, $quarantined['journal_acknowledged'], 'No acknowledgement' );
	same( false, $quarantined['publication_authorized'], 'No publication authority' );
	same( false, $quarantined['coverage_certified'], 'No certification' );
	same( $quarantineEntries, Journal::pending( $db ), 'Matching audit leaves exact marker untouched' );
	same( $quarantineEpoch, Journal::epoch( $db ), 'Matching audit makes no graph write' );
	$commit();
	same( 'incomplete-scan', $runQuarantine( null, 1 )['status'], 'Truncated scan cannot establish agreement' );
	same( true, $quarantined['quarantine_inventory_complete'], 'Union inventory completely scanned' );
	same( $sourceCount, $quarantined['sources'], 'Clean redirects do not require staged source evidence' );
	check( $quarantined['quarantine_redirects_excluded'] > 0, 'Actual redirect-only identity included in inventory budget' );
	same( $sourceCount + $quarantined['quarantine_redirects_excluded'],
		$quarantined['quarantine_inventory_scanned'], 'Every inventory identity counted, including excluded redirects' );
	same( [], $quarantined['quarantine_issue_source_sample'], 'No source discrepancy in matching quarantine' );
	same( 'incomplete-scan', $runQuarantine( null, $sourceCount )['status'],
		'Inventory budget counts redirects, not just staged sources' );

	// Fixture-only structural damage: a missing live state, a redirect
	// with an orphan outgoing edge, and an orphan edge beyond every page.
	// All must be identified, not merely the first structural gap.
	$plainState = $state( $plainId );
	$aliasId = $aliasRevision->getPageId();
	$orphanId = 4000000001;
	check( $orphanId > $quarantined['quarantine_inventory_through'], 'Orphan beyond original inventory bound' );
	$db->delete( GraphStore::PAGES, [ 'wagp_page' => $plainId ], __METHOD__ );
	$db->insert( GraphStore::EDGES, [
		array_replace( $direct, [ 'wage_parent' => $aliasId ] ),
		array_replace( $direct, [ 'wage_parent' => $orphanId ] ),
	], __METHOD__ );
	$commit();
	try {
		$damaged = $runQuarantine();
		same( 'discrepancies', $damaged['status'], 'Complete quarantined inventory detects structural damage' );
		same( true, $damaged['quarantine_inventory_complete'], 'Damaged inventory still completely examined' );
		same( true, $damaged['quarantine_tokens_stable'], 'Exact quarantine remains, not a clean journal' );
		same( $orphanId, $damaged['quarantine_inventory_through'], 'Orphan edge extends the inventory' );
		$expectedIssues = [ $plainId, $aliasId, $orphanId ];
		sort( $expectedIssues, SORT_NUMERIC );
		same( $expectedIssues, $damaged['quarantine_issue_source_sample'],
			'Missing live state and both orphan edge sources identified exactly' );
		same( false, $damaged['quarantine_issue_sample_truncated'], 'All fixture issues identified within budget' );
		same( true, $damaged['structural_gaps']['source_gap'], 'Original independent structural gate retained' );
		same( true, $damaged['structural_gaps']['orphan_edge'], 'Orphan structural gate retained' );
		same( 0, $damaged['journal_acknowledged'], 'Damaged audit acknowledges nothing' );
		same( false, $damaged['publication_authorized'], 'Source IDs cannot authorize publication' );
		same( $quarantineEntries, Journal::pending( $db ), 'Exact marker retained after damaged audit' );
		same( $quarantineEpoch, Journal::epoch( $db ), 'Damaged audit does not advance repair epoch' );
		$commit();
	} finally {
		$db->delete( GraphStore::EDGES, [ 'wage_parent' => [ $aliasId, $orphanId ] ], __METHOD__ );
		$db->insert( GraphStore::PAGES, $plainState, __METHOD__ );
		$commit();
	}
	same( 'quarantine-observations-match', $runQuarantine()['status'],
		'Only fixture cleanup restores matching observations; global marker still retained' );
	echo "WD_GRAPH_QUARANTINE_INVENTORY=PASS $language mysql\n";

	// Exercise the real selective writer. No-op audits must leave every
	// staged byte and the epoch intact; a truncated audit cannot write.
	$repair = static fn ( int $limit = 10, ?callable $progress = null, int $inventory = 100000 ): array =>
		GraphRepairBatch::repairQuarantine( $language, $inventory, $limit, $progress );
	$healthyParent = $state( $parentId );
	$healthyChild = $state( $childId );
	$noop = $repair();
	same( 'quarantine-no-repair-needed', $noop['status'], 'Matching full audit requires no rewrites' );
	same( 0, $noop['processed_sources'], 'No matching source rewritten' );
	same( $quarantineEpoch, Journal::epoch( $db ), 'Matching recovery leaves repair epoch alone' );
	$commit();
	same( 'incomplete-scan', $repair( 10, null, 1 )['status'], 'Partial inventory cannot write' );
	$db->delete( GraphStore::PAGES, [ 'wagp_page' => $plainId ], __METHOD__ );
	$db->insert( GraphStore::EDGES, [
		array_replace( $direct, [ 'wage_parent' => $aliasId ] ),
		array_replace( $direct, [ 'wage_parent' => $orphanId ] ),
	], __METHOD__ );
	$commit();
	$refused = $repair( 2 );
	same( 'quarantine-repair-budget', $refused['status'], 'All divergences must fit the bounded batch' );
	same( $quarantineEpoch, Journal::epoch( $db ), 'Refused batch leaves epoch untouched' );
	same( $quarantineEntries, Journal::pending( $db ), 'Refused batch leaves marker untouched' );
	$commit();
	$repaired = $repair();
	same( 'quarantine-candidates-repaired', $repaired['status'], 'Selective verified repair: ' .
		json_encode( $repaired, JSON_THROW_ON_ERROR ) );
	same( 3, $repaired['processed_sources'], 'Only the three damaged identities rewritten' );
	same( 1, $repaired['verified'], 'Missing public state reconstructed and independently verified' );
	same( 2, $repaired['verified_exclusions'], 'Both excluded orphan sources verified' );
	same( 0, $repaired['acknowledged'], 'Selective repair never acknowledges a marker' );
	same( false, $repaired['publication_authorized'], 'Repair alone cannot publish' );
	same( $quarantineEntries, Journal::pending( $db ), 'Exact quarantine retained after real repair' );
	$quarantineEpoch = Journal::epoch( $db );
	same( $repaired['epoch'], $quarantineEpoch, 'Result identifies the committed repair epoch' );
	$commit();
	same( $healthyParent, $state( $parentId ), 'Concordant parent state byte-for-byte unchanged' );
	same( $healthyChild, $state( $childId ), 'Concordant child state byte-for-byte unchanged' );
	same( 'quarantine-observations-match', $runQuarantine()['status'],
		'Fresh full audit agrees after actual selective repair, without clearing quarantine' );
	echo "WD_GRAPH_QUARANTINE_SELECTIVE_REPAIR=PASS $language mysql\n";

	// Equal token count and equal graph epoch do not prove stability.
	$retokened = $runQuarantine( static function ( array $report ) use ( $sourceCount, $markGlobal ): void {
		if ( $report['sources'] === $sourceCount ) {
			$markGlobal();
		}
	} );
	same( 'journal-not-stable', $retokened['status'], 'Retokening global marker vetoes all observed evidence' );
	same( 'superseded-quarantine', $retokened['final_boundary'], 'Current lock detects changed global token' );
	same( $quarantineEpoch, Journal::epoch( $db ), 'Retokening does not advance repair epoch' );
	$commit();
	$recordLocal = static function () use ( $db, $identity, $commit ): void {
		$db->doAtomicSection( __METHOD__, static fn () => Journal::record( $db, [ $identity ] ), IDatabase::ATOMIC_CANCELABLE );
		$commit();
	};
	$added = $runQuarantine( static function ( array $report ) use ( $sourceCount, $recordLocal ): void {
		if ( $report['sources'] === $sourceCount ) {
			$recordLocal();
		}
	} );
	same( 'journal-not-stable', $added['status'], 'New local identity invalidates quarantined audit' );
	same( 'superseded-quarantine', $added['final_boundary'], 'Current lock detects extra local token' );
	$both = $runQuarantine();
	same( 'quarantine-observations-match', $both['status'], 'Complete stable global and local set can be observed' );
	same( 2, $both['quarantine_entries_observed'], 'Both exact identities were included' );
	$localRetokened = $runQuarantine( static function ( array $report ) use ( $sourceCount, $recordLocal ): void {
		if ( $report['sources'] === $sourceCount ) {
			$recordLocal();
		}
	} );
	same( 'superseded-quarantine', $localRetokened['final_boundary'], 'Equal-count local retokening also refused' );

	// The journal is still present. Use actual originating mutations
	// on an independent connection to test replacement and insertion
	// while the final quarantine boundary is held, not just row counts.
	$expectedQuarantine = Journal::pending( $db );
	$quarantineEpoch = Journal::epoch( $db );
	$commit();
	$lockedCases = [];
	foreach ( [
		'global-replacement' => "INSERT INTO page_restrictions (pr_page,pr_type,pr_level,pr_cascade,pr_expiry)
			VALUES ($parentId,'edit','sysop',0,'infinity')",
		'local-replacement' => "UPDATE page SET page_touched='20010102000000' WHERE page_id=$parentId",
		'local-insertion' => "UPDATE page SET page_touched='20010102000000' WHERE page_id=$childId",
	] as $kind => $sql ) {
		$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
		try {
			same( 'quarantine-locked', Journal::lockQuarantineEpoch( $db, $quarantineEpoch, $expectedQuarantine ),
				'Current complete quarantine set locked' );
			check( $conn->begin_transaction(), 'Start actual competing mutation' );
			check( $conn->query( $sql, MYSQLI_ASYNC ) === true, 'Launch actual competing mutation' );
			$read = [ $conn ];
			$error = $reject = [];
			$ready = mysqli_poll( $read, $error, $reject, 0, 300000 );
		} finally {
			$db->cancelAtomic( __METHOD__ );
			$commit();
		}
		try {
			if ( $ready === 0 ) {
				$read = [ $conn ];
				$error = $reject = [];
				same( 1, mysqli_poll( $read, $error, $reject, 6, 0 ), 'Writer resumes after quarantine lock release' );
			}
			check( $conn->reap_async_query() === true, 'Actual originating mutation executes' );
			same( 0, $ready, "New or replaced $kind token cannot commit through quarantine lock" );
		} finally {
			$conn->rollback();
		}
		same( $expectedQuarantine, Journal::pending( $db ), 'Rollback preserves exact quarantine set' );
		$commit();
		$lockedCases[] = $kind;
	}
	// The fixture cleanup is explicitly NOT a recovery implementation.
	$drain();
	same( 'observations-match', $runBound()['status'], 'Clean diagnostic unchanged after fixture-only cleanup' );
	echo 'WD_GRAPH_QUARANTINE_OBSERVATION ' . json_encode( [
		'language' => $language, 'locked_cases' => $lockedCases, 'journal_acknowledged_by_audit' => 0,
		'publication_authorized' => false,
	], JSON_THROW_ON_ERROR ) . "\n";
	echo "WD_GRAPH_QUARANTINE_OBSERVATION=PASS $language mysql\n";

	// Check the EXACT shared production-adapter helper, not a second
	// raw-SQL implementation. While it holds clean empty ranges,
	// actual source SQL (with the installed capture) cannot commit a
	// new ordinary or global token. Release, reap, and roll back the
	// competing mutation. Repeat with both snapshot-isolation modes.
	$oldIsolation = (array)$db->query( 'SELECT @@transaction_isolation AS mode,
		@@innodb_snapshot_isolation AS snapshot_mode', __METHOD__ )->fetchRow();
	$commit();
	same( 'REPEATABLE-READ', $oldIsolation['mode'], 'Expected actual harness transaction isolation' );
	$lockResults = [];
	try {
		foreach ( [ 'OFF', 'ON' ] as $mode ) {
			$db->query( "SET SESSION innodb_snapshot_isolation=$mode", __METHOD__ );
			$commit();
			foreach ( [
				'ordinary' => "UPDATE page SET page_touched='20010102000000' WHERE page_id=$parentId",
				'global' => "INSERT INTO page_restrictions (pr_page,pr_type,pr_level,pr_cascade,pr_expiry)
					VALUES ($parentId,'edit','sysop',0,'infinity')",
			] as $kind => $sql ) {
				$epoch = Journal::epoch( $db );
				$commit();
				$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
				try {
					same( 'locked', Journal::lockCleanEpoch( $db, $epoch ), 'Actual MW adapter acquired final boundary' );
					check( $conn->begin_transaction(), 'Start actual competing mutation' );
					check( $conn->query( $sql, MYSQLI_ASYNC ) === true, 'Launch asynchronous source write' );
					$read = [ $conn ];
					$error = $reject = [];
					$ready = mysqli_poll( $read, $error, $reject, 0, 300000 );
				} finally {
					$db->cancelAtomic( __METHOD__ );
					$commit();
				}
				try {
					if ( $ready === 0 ) {
						$read = [ $conn ];
						$error = $reject = [];
						same( 1, mysqli_poll( $read, $error, $reject, 6, 0 ), 'Writer resumes after final boundary release' );
					}
					check( $conn->reap_async_query() === true, 'Competing mutation actually executes' );
					same( 1, (int)$conn->query( 'SELECT COUNT(*) AS n FROM wk_argument_graph_change
						WHERE wagc_namespace<>-1' )->fetch_assoc()['n'], 'Actual transactional capture' );
					same( 0, $ready, "New $kind token must wait for final lock" );
				} finally {
					$conn->rollback();
				}
				same( [], Journal::pending( $db ), 'Rolled-back source mutation leaves clean queue' );
				$commit();
				$lockResults[] = [ 'snapshot_isolation' => $mode, 'kind' => $kind, 'blocked' => true ];
			}
		}
		$db->query( 'SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED', __METHOD__ );
		$commit();
		$epoch = Journal::epoch( $db );
		$commit();
		$db->startAtomic( __METHOD__, IDatabase::ATOMIC_CANCELABLE );
		try {
			same( 'unsupported-isolation', Journal::lockCleanEpoch( $db, $epoch ),
				'Do not rely on empty-range gap locks under READ COMMITTED' );
		} finally {
			$db->cancelAtomic( __METHOD__ );
			$commit();
		}
	} finally {
		$db->query( 'SET SESSION TRANSACTION ISOLATION LEVEL REPEATABLE READ', __METHOD__ );
		$db->query( 'SET SESSION innodb_snapshot_isolation=' .
			( (int)$oldIsolation['snapshot_mode'] === 1 ? 'ON' : 'OFF' ), __METHOD__ );
		$commit();
	}
	echo json_encode( [ 'experiment' => 'actual-adapter-final-boundary', 'language' => $language,
		'initial_fixture_ms' => $bound['final_boundary_ms'], 'results' => $lockResults,
		'coverage_certified' => false ], JSON_THROW_ON_ERROR ) . "\n";

	try {
		$changedContext = $runBound( static function ( array $report ) use ( $depth ): void {
			if ( $report['sources'] === 2 ) {
				$GLOBALS['wgMaxTemplateDepth'] = $depth + 1;
			}
		} );
		same( 'context-changed', $changedContext['status'], 'Setting changed between audit batches' );
		same( true, $changedContext['journal_stable'], 'Journal cannot witness process configuration changes' );
		same( false, $changedContext['context_stable'], 'Different context digest vetoes agreement' );
	} finally {
		$GLOBALS['wgMaxTemplateDepth'] = $depth;
	}
	$name = 'wd_graph_lab_page_insert';
	$changedCapture = $runBound( static function ( array $report ) use ( $conn, $name ): void {
		if ( $report['sources'] === 2 ) {
			check( $conn->query( "DROP TRIGGER $name" ) === true, 'Drop fixture capture during scan' );
		}
	} );
	same( 'context-changed', $changedCapture['status'], 'Missing capture at end vetoes full audit' );
	same( true, $changedCapture['journal_stable'], 'DDL did not write journal' );
	check( $conn->query( GraphSqlCapture::statement( $name, GraphSqlCapture::expected()[$name] ) ) === true,
		'Restore disposable trigger' );
	same( 'observations-match', $runBound()['status'], 'Restored environment permits new observation' );
	// The older model-change tests below use manual journal recording.
	foreach ( GraphSqlCapture::expected() as $name => $definition ) {
		check( $conn->query( "DROP TRIGGER $name" ) === true, 'Remove fixture capture' );
	}
	$conn->close();
}
echo "OK: $language {$db->getType()} observed runtime contract, configuration and permission changes, bound audit eligibility\n";

// A definition can change without directly editing any argument source.
// Even a documentation-only change during the audit invalidates the
// observed model identity. A changed relation field is refused outright.
$changed = $runLiteral( static function ( array $report ) use ( $save, $template, $argumentModel ): void {
	if ( $report['sources'] === 2 ) {
		$save( $template, str_replace( 'Fixture documentation', 'Updated documentation', $argumentModel ) );
	}
} );
same( 'model-contract-changed', $changed['status'], 'Model identity changed during literal audit' );
$save( $template, str_replace( 'justifications={{{justifications|}}}', 'justifications={{{other|}}}', $argumentModel ) );
same( 'unavailable-models', $runLiteral()['status'], 'Different current relation forwarding blocks literal audit' );
echo "OK: $language {$db->getType()} stored evidence audit, corruption, stale dependencies and targets, terminal kinds, source gaps, expiry, journal stability, actual redirect path, literal model witness and complete fresh projection comparison\n";

// A real public argument with an unsupported suffix still projects through
// MediaWiki, but cannot be independently witnessed by the literal decoder.
// Refuse the prepared write even when the ordinary issue map is empty.
$save( $template, $argumentModel );
$suffix = Title::newFromText( 'WD stored audit unwitnessed suffix' );
$suffixRevision = $save( $suffix, '{{' . $config['argumentTemplate'] . "}}\nSee also [[WD stored audit child]]." );
$suffixId = $suffixRevision->getPageId();
$suffixPrepared = GraphStore::preparePage( $suffixId, false, true, true );
check( $suffixPrepared['candidate'] instanceof GraphCandidate, 'Unsupported suffix still has native projection' );
same( 'agrees', $suffixPrepared['template_evidence']['status'], 'Suffix has independent template evidence' );
$commit();
$refused = false;
try {
	$db->doAtomicSection( __METHOD__, static function () use ( $suffixPrepared, $language ): void {
		same( 'staged', GraphStore::applyPrepared( $suffixPrepared ), 'Suffix candidate staged before verification' );
		GraphStoredAudit::verifyPrepared( [ $suffixPrepared ], $language );
	}, IDatabase::ATOMIC_CANCELABLE );
} catch ( RuntimeException $e ) {
	$prefix = 'Prepared refresh comparison failed for sources ' . $suffixId . ': ';
	check( str_starts_with( $e->getMessage(), $prefix ), 'Refusal identifies prepared source' );
	$diagnostic = json_decode( substr( $e->getMessage(), strlen( $prefix ) ), true, 512, JSON_THROW_ON_ERROR );
	same( 'observations-match', $diagnostic['status'], 'Ordinary checks agreed before literal refusal' );
	same( [], $diagnostic['issues'], 'No ordinary discrepancy for unsupported suffix' );
	same( 1, $diagnostic['fresh_matching_sources'], 'Native projection agreement is reported' );
	same( 1, $diagnostic['template_witnessed_sources'], 'Traced template agreement is reported' );
	same( [ 'argument' => 1 ], $diagnostic['literal_unwitnessed_by_kind'],
		'Positive literal witness failure is explicit' );
	$refused = true;
}
check( $refused, 'Unsupported suffix must not authorize verified refresh' );
$commit();
same( false, $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
	->where( [ 'wagp_page' => $suffixId ] )->caller( __METHOD__ )->fetchField(),
	'Rejected prepared suffix write rolled back' );
$commit();
echo "OK: $language {$db->getType()} explicit unwitnessed positive diagnostics without weakening verification\n";
