<?php

/** Scoped preparation and the actual independently verified repair writer. */
$language = $argv[1] ?? 'fr';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new InvalidArgumentException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
define( 'WD_TEST_CREATION_CACHE', true );
require __DIR__ . '/mediawikiEnvironment.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphDependencyIndex.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphNavigationImpact.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphScopedPublication.php';
require dirname( __DIR__ ) . '/maintenance/ArgumentGraphMaintenancePass.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphExperimentalScopePublication as Publication;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphTraversal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphParentNavigation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\ILoadBalancer;

$services = MediaWikiServices::getInstance();
$db = GraphStore::database();
foreach ( [ 'page', 'edge', 'change' ] as $table ) {
	$db->sourceFile( dirname( __DIR__ ) . '/sql/' . $db->getType() . "/argument-graph-$table.sql" );
}
$db->sourceFile( __DIR__ . '/fixtures/argumentGraphDependencyIndex-' . $db->getType() . '.sql' );
Journal::initialize( $db );
$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$flush = static function () use ( $commit ): void {
	$commit();
	DeferredUpdates::doUpdates();
	$commit();
};
$flush();
$user = User::newSystemUser( 'WD incremental fence fixture', [ 'steal' => false ] );
check( $user !== null, 'Fixture user exists' );
$services->getUserGroupManager()->addUserToGroup( $user, 'sysop' );
RequestContext::getMain()->setUser( $user );
// The minimal core schema has no redirect change-tag rows. Seed them
// before any save/move, as in the actual mutation capture suite.
foreach ( [ 'mw-new-redirect', 'mw-changed-redirect-target', 'mw-removed-redirect' ] as $tag ) {
	$db->insert( 'change_tag_def', [
		'ctd_name' => $tag, 'ctd_user_defined' => 0, 'ctd_count' => 0,
	], __METHOD__, [ 'IGNORE' ] );
}
$flush();
$config = AutoParentLink::supportedConfig( $language );
$save = static function ( Title $title, string $text ) use ( $services, $user, $flush ): RevisionRecord {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph incremental fence fixture' ) );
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
$childTitle = Title::newFromText( 'WD verified scope affected child' );
$parentTitle = Title::newFromText( 'WD verified scope affected parent' );
$independentChildTitle = Title::newFromText( 'WD verified scope independent child' );
$independentParentTitle = Title::newFromText( 'WD verified scope independent parent' );
$aliasTitle = Title::newFromText( 'WD verified scope affected alias' );
$parentText = '{{Argument|justifications={{Justification|page=WD verified scope affected alias}}' .
	'{{Justification|page=WD verified scope missing target}}}}';
$independentText = '{{Argument|justifications={{Justification|page=WD verified scope independent child}}}}';
$child = $save( $childTitle, '{{Argument}}' );
$save( $aliasTitle, '#REDIRECT [[' . $childTitle->getPrefixedText() . ']]' );
$parent = $save( $parentTitle, $parentText );
$independentChild = $save( $independentChildTitle, '{{Argument}}' );
$independentParent = $save( $independentParentTitle, $independentText );
foreach ( [ $child, $parent, $independentChild, $independentParent ] as $revision ) {
	$id = $revision->getPageId();
	$cold( $id );
	same( 'staged', GraphStore::inspectPage( $id, true, true )['write'], 'Seed reviewed literal fixture' );
	$commit();
}
$baseline = GraphStoredAudit::run( $language, 100000, 10, null, true, true );
same( 'observations-match', $baseline['status'], 'Clean independently checked literal fixture' );
same( 4, $baseline['sources'], 'All four argument states checked' );
$contract = hash( 'sha256', 'disposable verified scoped repair ' . $language );
$seal = static function () use ( $db, $contract, $commit ): void {
	$epoch = Journal::epoch( $db );
	$commit();
	check( Journal::checkpoint( $db, $epoch, $contract, time() + 300, time() ), 'Fixture-only reviewed baseline' );
	$commit();
};
$seal();
ArgumentGraphDependencyIndex::initializeFixture( $db );
$commit();
$independentId = $independentChild->getPageId();
$cleanWalk = GraphTraversal::walk( $db, $independentId, 'up', 10000, $contract, time() );
$commit();
same( 'candidate', $cleanWalk['status'], 'Real independent baseline' );
if ( $db->getType() === 'mysql' ) {
	require __DIR__ . '/argumentGraphSqlComplement.php';
	installGraphSqlComplement( $testSocket, $testDatabase, true );
	require __DIR__ . '/argumentGraphSqlQuarantine.php';
	installGraphSqlQuarantine( $testSocket, $testDatabase );
} else {
	$services->getHookContainer()->register( 'RevisionFromEditComplete',
		static function ( $page, RevisionRecord $revision ) use ( $db ): void {
			$title = $revision->getPageAsLinkTarget();
			Journal::record( $db, [ [
				'namespace' => $title->getNamespace(), 'title' => $title->getDBkey(),
				'page' => $revision->getPageId(),
			] ] );
		} );
}
// Actual literal source change, not the synthetic projection-only
// template used by the earlier batch fixture. Keep the affected child
// and its parent in the real repair scope.
$updated = $save( $childTitle, '{{Argument|text=Updated literal source}}' );
$cold( $child->getPageId() );
$cold( $parent->getPageId() );
$prepared = ArgumentGraphScopedPublication::prepareFixture( $db, $contract, true );
$commit();
same( 'prepared', $prepared['status'], 'Private traced scope prepared with real reviewed models' );
same( 2, $prepared['prepared_sources'], 'Both actual affected arguments prepared' );
same( 2, $prepared['preverified_sources'], 'Both sources independently verified before publication' );
check( $prepared['preverified_inputs'] >= 9, 'Public models, sources and redirect storage checked' );
same( 2, $prepared['preverified_edges'], 'Actual redirect relation and missing target independently reconstructed' );
same( 'published', $prepared['publication']->publishFixture( $db )['status'], 'Publish diagnostic scope' );
$commit();
$initial = Publication::load( $db, $contract, time() );
$commit();
same( 'literal-storage-v1', $initial['evidence'], 'Preverification bound to exact published payload' );
check( $initial['publication']['until'] <= time() + Publication::MAX_AGE, 'Publication cannot extend its original lifetime' );
$unbound = array_diff_key( $initial, [ 'publication' => true ] );
same( 'unavailable', GraphTraversal::walkExperimentalScoped(
	$db, $independentId, 10000, $contract, time(), $unbound )['status'], 'Strict reading requires exact persisted publication' );
$commit();
same( 'verified-writes-required', $prepared['publication']->runFixtureCampaign( $db, 1 )['reason'],
	'Evidence-marked publication cannot skip verified writes' );
$partials = 0;
$result = $prepared['publication']->runFixtureCampaign( $db, 1, static function ( array $report ) use (
	$db, $commit, $contract, $independentId, $cleanWalk, &$partials
): void {
	same( $report['processed_sources'], $report['verified'], 'Every committed positive source independently verified' );
	same( 0, $report['verified_exclusions'], 'No unsupported exclusions in literal trial' );
	check( !Journal::matchesFence( $db, $contract, time() ), 'No global certification from scoped writes' );
	$witness = Publication::load( $db, $contract, time() );
	$commit();
	if ( $report['acknowledged'] === 0 ) {
		$partials++;
		check( is_array( $witness ) && isset( $witness['continuation'] ), 'Continued publication exists after verified chunk' );
		same( 'literal-storage-v1', $witness['evidence'], 'Preverification binding survives verified commit' );
		$walk = GraphTraversal::walkExperimentalScoped( $db, $independentId, 10000, $contract, time(), $witness );
		$commit();
		same( 'candidate', $walk['status'], 'Independent read survives independently verified actual write' );
		same( $cleanWalk['direct'], $walk['direct'], 'Independent typed parents unchanged' );
		same( $cleanWalk['selected_paths'], $walk['selected_paths'], 'Independent paths unchanged' );
	} else {
		same( null, $witness, 'Final verified repair retires local publication' );
	}
}, null, true );
same( 'reconciled-candidates', $result['status'], 'Actual verified scoped campaign completed' );
same( 2, $result['verified'], 'Both actual sources independently verified' );
same( 1, $partials, 'Exactly one partial verified transaction' );
same( [], Journal::pending( $db ), 'Exact journal drained by verified path' );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Complete shadow index matches verified graph' );
$commit();
$audited = GraphStoredAudit::run( $language, 100000, 10, null, true, true );
same( 'observations-match', $audited['status'], 'Independent fresh post-campaign audit agrees' );
same( 4, $audited['sources'], 'All sources remain in coverage' );
same( false, $audited['coverage_certified'], 'Fixture does not certify production coverage' );
echo 'WD_SCOPED_NAVIGATION_VERIFIED_CHUNKS=PASS ' . $language . ' ' . $db->getType() .
	' verified=' . $result['verified'] . "\n";

// The strict publisher must refuse a real positive projection that
// lacks the independent literal witness. It must not publish first and
// discover the mismatch only during the later write audit.
$seal();
$save( $parentTitle, $parentText . "\n<!-- deliberately outside the literal contract -->" );
$cold( $parent->getPageId() );
$beforeEpoch = Journal::epoch( $db );
$beforeTokens = Journal::pending( $db );
$commit();
$refused = ArgumentGraphScopedPublication::prepareFixture( $db, $contract, true );
$commit();
same( 'unavailable', $refused['status'], 'Nonliteral source not publishable' );
same( 'scope-evidence-literal-source', $refused['reason'], 'Independent literal refusal before publication' );
same( null, Publication::load( $db, $contract, time() ), 'No publication for unsupported source' );
same( $beforeEpoch, Journal::epoch( $db ), 'Refusal changes no graph epoch' );
same( $beforeTokens, Journal::pending( $db ), 'Refusal acknowledges no dirty token' );
$commit();

// Restore a supported source. Exercise the storage witness using a
// disposable copy of the real traced preparation with one false hash.
// The actual publisher has no input accepting a forged prepared batch.
$save( $parentTitle, $parentText );
$cold( $parent->getPageId() );
$traced = GraphRepairBatch::prepareExperimentalScoped( $db );
$commit();
same( 'prepared', $traced['status'], 'Real traced source for storage negative control' );
$proof = ArgumentGraphScopedEvidence::inspect( $db, $traced['prepared'], $language );
$commit();
same( 'verified', $proof['status'], 'Unchanged actual traced bytes independently verified' );
$altered = $traced['prepared'];
$key = NS_MAIN . ':' . $parentTitle->getDBkey();
$index = array_search( $parent->getPageId(), array_column( $altered, 'id' ), true );
check( $index !== false && isset( $altered[$index]['template_evidence']['hashes'][$key] ), 'Real parsed source hash exists' );
$altered[$index]['template_evidence']['hashes'][$key] = str_repeat( '0', 64 );
$bad = ArgumentGraphScopedEvidence::inspect( $db, $altered, $language );
$commit();
same( 'scope-evidence-storage-mismatch', $bad['reason'], 'False parser bytes rejected before publication' );
same( null, Publication::load( $db, $contract, time() ), 'Negative evidence does not publish' );
$commit();
$prepared = ArgumentGraphScopedPublication::prepareFixture( $db, $contract, true );
$commit();
same( 'prepared', $prepared['status'], 'Restored literal source can prepare again' );
same( 'published', $prepared['publication']->publishFixture( $db )['status'], 'Restored evidence published' );
$commit();
same( 'reconciled-candidates', $prepared['publication']->runFixtureCampaign( $db, 1, null, null, true )['status'],
	'Restored actual verified repair completes' );
same( [], Journal::pending( $db ), 'All real dirty entries recovered' );
$commit();
echo 'WD_SCOPED_NAVIGATION_PREVERIFIED=PASS ' . $language . ' ' . $db->getType() . "\n";



// Invoke the ACTUAL maintenance loop, not a bespoke test repair driver.
// This explicit argument is deliberately not exposed by the real CLI.
$events = [];
$guards = [];
$runTrial = static function ( ?callable $interleave = null, bool $enabled = true,
	?callable $guardFault = null ) use ( $db, $commit, $contract, &$events, &$guards ): array {
	$events = $guards = [];
	return ArgumentGraphMaintenancePass::run( $db, 3, 0, 0, $commit,
		static function ( bool $acknowledged = false ) use ( &$guards, $guardFault ): void {
			$guards[] = $acknowledged;
			if ( $guardFault !== null ) {
				$guardFault( count( $guards ), $acknowledged );
			}
		},
		static function ( string $event, array $data ) use ( &$events, $interleave ): void {
			$events[] = [ $event, $data ];
			if ( $interleave !== null ) {
				$interleave( $event, $data );
			}
		}, null, $enabled ? $contract : null );
};
$repairTrial = static function () use ( &$events ): array {
	$repairs = array_values( array_filter( $events, static fn ( array $event ): bool => $event[0] === 'maintenance-repair' ) );
	same( 1, count( $repairs ), 'Exactly one maintenance repair round' );
	$repair = $repairs[0][1];
	foreach ( [ 'prepare_ms', 'publish_ms', 'scoped_repair_ms', 'fallback_ms' ] as $key ) {
		check( isset( $repair['scope_trial'][$key] ) && $repair['scope_trial'][$key] >= 0,
			'Actual phase elapsed time recorded' );
	}
	check( !$repair['scope_trial']['authoritative'], 'Maintenance trial never authorizes readers' );
	return $repair;
};
$updateChild = static function ( string $label ) use ( $save, $childTitle, $cold, $child, $parent ): void {
	$save( $childTitle, '{{Argument|text=' . $label . '}}' );
	$cold( $child->getPageId() );
	$cold( $parent->getPageId() );
};
$assertRepaired = static function ( array $result ) use ( $db, $commit ): void {
	same( 'processed', $result['status'], 'Actual maintenance completes' );
	check( $result['acknowledged'] > 0 && !$result['journal_pending_observed'], 'Exact durable work acknowledged' );
	same( false, $result['coverage_certified'], 'Maintenance alone does not certify coverage' );
	same( [], Journal::pending( $db ), 'Actual current journal empty' );
	$commit();
};

$seal();
$updateChild( 'Actual scoped maintenance' );
$assertRepaired( $runTrial() );
$repair = $repairTrial();
same( 'scoped-verified', $repair['scope_trial']['path'], 'Actual maintenance selects strict shared verified path' );
same( 2, $repair['verified'], 'Actual maintenance verifies both prepared sources' );
check( in_array( true, $guards, true ), 'Real guard runs after acknowledgements' );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Index remains exact after actual scoped maintenance' );
$commit();
echo 'WD_SCOPED_MAINTENANCE_PHASES ' . json_encode( $repair['scope_trial'], JSON_THROW_ON_ERROR ) . "\n";

// The publication is superseded before the first actual scoped
// transaction. Fresh ordinary verified repair must process the new
// token instead of silently abandoning the current journal.
$seal();
$updateChild( 'Actual maintenance superseded' );
$changed = false;
$assertRepaired( $runTrial( static function ( string $event ) use ( $db, $commit, $child, $childTitle, &$changed ): void {
	if ( $event === 'maintenance-scope-published' && !$changed ) {
		$db->doAtomicSection( __METHOD__, static fn () => Journal::record( $db, [ [
			'namespace' => NS_MAIN, 'title' => $childTitle->getDBkey(), 'page' => $child->getPageId(),
		] ] ), IDatabase::ATOMIC_CANCELABLE );
		$commit();
		$changed = true;
	}
} ) );
check( $changed, 'Token replaced after actual maintenance publication' );
$repair = $repairTrial();
same( 'ordinary-fallback', $repair['scope_trial']['path'], 'Superseded publication falls back' );
same( 'publication-unavailable', $repair['scope_trial']['reason'], 'Fresh reader rejected old publication' );
check( $repair['scope_trial']['indexed_fallback_chunks'] > 0, 'Fallback maintains current index atomically' );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Fallback index remains exact' );
$commit();

// A runtime/installation guard failure is NOT an optional proof
// refusal. The actual maintenance loop must propagate it, without
// touching graph rows, exact dirty tokens or the publication table.
$seal();
$updateChild( 'Actual maintenance guard refusal' );
$guardEpoch = Journal::epoch( $db );
$guardTokens = Journal::pending( $db );
$commit();
try {
	$runTrial( null, true, static function ( int $call, bool $acknowledged ): void {
		if ( $call === 3 ) {
			check( !$acknowledged, 'Prepublication guard cannot have acknowledged work' );
			throw new RuntimeException( 'fixture-maintenance-guard-refusal' );
		}
	} );
	throw new RuntimeException( 'Expected maintenance guard refusal was not raised' );
} catch ( RuntimeException $error ) {
	same( 'fixture-maintenance-guard-refusal', $error->getMessage(), 'Guard exception is not disguised as fallback' );
}
$commit();
same( $guardEpoch, Journal::epoch( $db ), 'Guard refusal writes no graph epoch' );
same( $guardTokens, Journal::pending( $db ), 'Guard refusal retains every exact token' );
same( null, Publication::load( $db, $contract, time() ), 'Guard refusal cannot publish a new scope' );
$commit();
$assertRepaired( $runTrial() );
same( 'scoped-verified', $repairTrial()['scope_trial']['path'], 'Fresh guarded retry succeeds' );

// A supported ordinary exclusion is deliberately outside the positive
// literal scoped proof. It must still be repaired by the real worker.
$seal();
$save( $independentParentTitle, '#REDIRECT [[' . $childTitle->getPrefixedText() . ']]' );
$assertRepaired( $runTrial() );
$repair = $repairTrial();
same( 'ordinary-fallback', $repair['scope_trial']['path'], 'Unsupported scope uses existing exclusion repair' );
same( 'scope-evidence-unsupported-source', $repair['scope_trial']['reason'], 'Strict proof refuses exclusion' );
check( $repair['verified_exclusions'] > 0, 'Actual ordinary independent exclusion verification retained' );
same( 'matching', ArgumentGraphDependencyIndex::audit( $db )['status'], 'Fallback clears obsolete index rows' );
$commit();

// An absent or stale shadow generation can never be adopted, but
// neither can it prevent the actual ordinary repair from completing.
$seal();
$before = Journal::epoch( $db );
$commit();
$db->update( ArgumentGraphDependencyIndex::GENERATION, [ 'wdg_epoch' => $before - 1 ], [ 'wdg_id' => 1 ], __METHOD__ );
$commit();
$updateChild( 'Actual maintenance stale index' );
$assertRepaired( $runTrial() );
$repair = $repairTrial();
same( 'ordinary-fallback', $repair['scope_trial']['path'], 'Stale index falls back' );
same( 'index-unavailable', $repair['scope_trial']['reason'], 'No stale generation adopted' );
check( $repair['scope_trial']['unindexed_fallback_chunks'] > 0, 'Ordinary repair independent of stale shadow index' );
check( !ArgumentGraphDependencyIndex::generationMatches( $db ), 'Stale index remains unusable' );
$commit();
echo 'WD_SCOPED_MAINTENANCE_ORDINARY_PHASES ' .
	json_encode( $repair['scope_trial'], JSON_THROW_ON_ERROR ) . "\n";

// The ordinary caller can repair with the experiment absent. Remove
// ONLY the disposable publication table, after all publication tests.
$db->query( 'DROP TABLE ' . $db->tableName( Publication::TABLE ), __METHOD__ );
$commit();
$seal();
$updateChild( 'Actual maintenance absent publication table' );
$assertRepaired( $runTrial() );
$repair = $repairTrial();
same( 'ordinary-fallback', $repair['scope_trial']['path'], 'Missing lab table cannot block repair' );
same( 'lab-schema-unavailable', $repair['scope_trial']['reason'], 'Missing schema detected before scope query' );
check( $repair['scope_trial']['unindexed_fallback_chunks'] > 0, 'Actual ordinary path requires no lab tables' );
$commit();
$idle = $runTrial( null, false );
same( 'idle', $idle['status'], 'Default maintenance idle path unchanged' );
same( [], $events, 'No trial events or repair work on ordinary idle pass' );
$commit();
echo 'WD_SCOPED_MAINTENANCE_FALLBACK=PASS ' . $language . ' ' . $db->getType() . "\n";
