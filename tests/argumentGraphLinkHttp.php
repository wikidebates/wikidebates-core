<?php

/** The final, disposable authenticated editorial scenario; no production writes. */
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as LinkJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphMoveReadiness as LinkReadiness;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRepairBatch as LinkRepair;
use MediaWiki\Extension\Wikidebates\AutoParentLink as LinkTransform;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;

check( getenv( 'WD_TEST_GRAPH_HTTP' ) === '1' &&
	getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) === '1' && (bool)getenv( 'WD_TEST_MARIADB_SOCKET' ),
	'Authenticated graph link tests require the explicit disposable HTTP fixture' );
$linkEditorName = 'WD graph link editor';
$linkEditor = $services->getUserFactory()->newFromName( $linkEditorName );
check( $linkEditor !== null && !$linkEditor->isRegistered(), 'Fresh disposable argument link editor' );
$linkEditor->addToDatabase();
$linkPassword = 'Disposable-graph-link-fixture-2026!';
$linkAuth = new \MediaWiki\Auth\PasswordAuthenticationRequest();
$linkAuth->username = $linkEditorName;
$linkAuth->password = $linkAuth->retype = $linkPassword;
$linkAuth->action = \MediaWiki\Auth\AuthManager::ACTION_CHANGE;
$services->getAuthManager()->changeAuthenticationData( $linkAuth );
$commit();
$linkCookies = $httpLab->prepareArgumentLinkEditor( $linkEditorName, $linkPassword, $config );

$linkRepair = static function () use ( $db, $commit, $publish ): void {
	$commit();
	if ( LinkJournal::pending( $db ) !== [] ) {
		$result = LinkRepair::runCampaign( 100, 10, false, 50, null, true, true, true );
		same( 'reconciled-candidates', $result['status'], 'Independent fixture repairs actual source writes' );
		same( [], LinkJournal::pending( $db ), 'Actual link journal drained' );
	}
	$commit();
	$publish();
};
$linkRepair();

$linkSnapshot = static function ( string $name ) use ( $services, $probeDb, $commit ): ?array {
	$commit();
	Title::clearCaches();
	$title = Title::newFromText( $name );
	$row = $probeDb->newSelectQueryBuilder()->select( [ 'page_id', 'page_latest' ] )->from( 'page' )
		->where( [ 'page_namespace' => NS_MAIN, 'page_title' => $title->getDBkey(), 'page_is_redirect' => 0 ] )
		->caller( __METHOD__ )->fetchRow();
	if ( !$row ) { return null; }
	$revision = $services->getRevisionLookup()->getRevisionById( (int)$row->page_latest );
	$content = $revision?->getContent( SlotRecord::MAIN );
	check( $content instanceof \MediaWiki\Content\WikitextContent, 'Exact committed source revision: ' . $name );
	$commit();
	return [ 'id' => (int)$row->page_id, 'revision' => (int)$row->page_latest, 'text' => $content->getText() ];
};

// Reuse an existing argument that already belongs to Alpha and has a
// descendant; then create under a debate and an argument; finally attach
// the existing descendant to another argument. Verify both root and direct
// parent relationships. Then exercise the absent and stalled observer
// on separate successful writes. These are all real HTTP operations.
$createdDebateChild = 'WD native link new debate child';
$createdArgumentChild = 'WD native link new objection';
$dualDebate = 'WD native link dual debate role';
$dualArgument = 'WD native link dual argument role';
$cases = [
	[ $beta, $roles[0], $confirmedName, true, [ $alpha ], [ $b => [ $confirmedName, $alpha, $beta ] ], 'vector-2022', true, 'active', null ],
	[ $beta, $roles[1], $createdDebateChild, false, [], [], 'minerva', false, 'active', null ],
	[ $createdDebateChild, 'Objection', $createdArgumentChild, false, [ $beta ], [], 'vector-2022', true, 'active', null ],
	[ $createdDebateChild, 'Justification', $b, true, [ $alpha, $beta, $confirmedName ], [], 'minerva', false, 'active', null ],
	[ $orphan, 'Justification', $createdArgumentChild, true, [ $createdDebateChild, $beta ], [], 'vector-2022', true, 'absent', null ],
	[ $orphan, 'Objection', 'WD native link stalled observer child', false, [], [], 'minerva', true, 'stalled', null ],
	// All four creation/reuse roles now exercise actual reviewed navigation.
	// For dual-role cases, disable indirect file retention: anonymous views
	// are expected to show both current roles, not an earlier retained file.
	[ $beta, $roles[0], $createdDebateChild, true, [], [], 'vector-2022', false, 'active', $roles[1] ],
	[ $createdDebateChild, 'Justification', $createdArgumentChild, true, [ $beta ], [], 'minerva', false, 'active', 'Objection' ],
	[ $beta, $roles[0], $dualDebate, false, [], [], 'vector-2022', false, 'active', null ],
	[ $beta, $roles[1], $dualDebate, true, [], [], 'minerva', false, 'active', $roles[0] ],
	[ $orphan, 'Justification', $dualArgument, false, [], [], 'minerva', false, 'active', null ],
	[ $orphan, 'Objection', $dualArgument, true, [], [], 'vector-2022', false, 'stalled', 'Justification' ],
];
foreach ( $cases as [ $parentName, $role, $childName, $existing, $ancestors, $descendants, $skin, $retention, $observerMode, $previousRole ] ) {
	$httpLab->setFlag( 'editorial-links-retention', $retention );
	$beforeParent = $linkSnapshot( $parentName );
	$beforeChild = $linkSnapshot( $childName );
	check( $beforeParent !== null && ( $beforeChild !== null ) === $existing, 'Expected source identities before real link' );
	$beforeQueue = $queue->current( $beforeParent['id'] );
	$commit();
	$selection = $existing ? $beforeChild['id'] . ':' . $beforeChild['revision'] : null;
	$inspect = static function () use ( $parentName, $role, $childName, $existing, $config, $beforeParent, $beforeChild,
		$beforeQueue, $linkSnapshot, $queue, $probeDb, $language, $contract, $linkRepair ): void {
		$parent = $linkSnapshot( $parentName );
		$child = $linkSnapshot( $childName );
		check( $parent !== null && $child !== null && $parent['id'] === $beforeParent['id'] &&
			$parent['revision'] > $beforeParent['revision'], 'Actual parent edit is committed before waiting' );
		same( 'already-linked', LinkTransform::planLink( $parent['text'], $childName, $role, $config )['status'],
			'Actual parent wikitext contains the exact requested relation' );
		if ( $existing ) {
			same( $beforeChild, $child, 'Reuse preserves the exact existing child revision and content' );
		} else {
			check( str_contains( $child['text'], $config['initializationParam'] . '=' . $role . '@' . $parent['id'] ),
				'New argument preserves the submitted initialization' );
		}
		$record = $queue->current( $parent['id'] );
		check( is_array( $record ) && $record['revisionId'] === $parent['revision'] &&
			( $beforeQueue === null || $record['generation'] !== $beforeQueue['generation'] ),
			'Real parent revision published the current preparation hint' );
		$title = Title::newFromText( $childName );
		same( 'pending', LinkReadiness::observeOnPrimary( $probeDb, $title, $child['id'],
			$child['revision'], $language, $contract ), 'Committed editorial operation genuinely closes the graph before repair' );
		$linkRepair();
		same( 'ready', LinkReadiness::observeOnPrimary( $probeDb, $title, $child['id'],
			$child['revision'], $language, $contract ), 'Independent worker restores the current graph' );
	};
	$httpLab->argumentLinkWithWorker( $linkCookies, $parentName, $beforeParent['id'], $role, $childName,
		$selection, $config, $inspect, $ancestors, $descendants, $skin, $observerMode, $previousRole, !$retention );
	$afterParent = $linkSnapshot( $parentName );
	$afterChild = $linkSnapshot( $childName );
	check( $afterParent !== null && $afterChild !== null, 'Link remains saved after first views' );
	if ( $existing ) {
		same( $beforeChild, $afterChild, 'Existing argument remains unchanged after redirect and rendering' );
	}
	same( [], LinkJournal::pending( $db ), 'No redundant mutation after the successful link response' );
	check( LinkJournal::matchesFence( $db, $contract, time() ), 'Live graph stays valid after first registered views' );
	$commit();
}
// The retired SMW harness used to require a real warm fragment across
// daily alias canonicalization. Test that same operation now against a
// certified native graph, with the identical cache directory in CLI/HTTP.
$httpLab->setFlag( 'editorial-links-retention', false );
$maintenanceChild = 'WD native maintenance cache child';
$maintenanceAlias = 'WD native maintenance cache alias';
$maintenanceParent = 'WD native maintenance cache parent';
fsSave( $maintenanceChild, $argument( '|summary=WD graph readable summary' ) );
fsSave( $maintenanceAlias, '#REDIRECT [[' . $maintenanceChild . ']]' );
fsSave( $maintenanceParent, $debate( $field( $roles[0], $maintenanceAlias ) ) );
fsFlush();
$commit();
$linkRepair();
$maintenanceBefore = $linkSnapshot( $maintenanceParent );
$maintenanceChildBefore = $linkSnapshot( $maintenanceChild );
check( $maintenanceBefore !== null && $maintenanceChildBefore !== null, 'Real daily fixture identities' );
$beforeRead = $httpLab->readApi( $maintenanceChild, 'vector', 'parser', 'canonicalization-cold' );
$httpLab->readApi( $maintenanceChild, 'minerva', 'fragment-cache', 'canonicalization-warm' );
$warmFiles = $httpLab->targetedFragmentFiles( $maintenanceChild );
check( (bool)array_filter( array_keys( $warmFiles ), static fn ( string $path ): bool => str_ends_with( $path, '.cache' ) ),
	'Actual reviewed reading payload exists before daily maintenance' );
$previewEvents = $httpLab->canonicalizeFixture( $maintenanceBefore['id'], false );
check( in_array( $maintenanceBefore['id'], array_column( array_filter( $previewEvents,
	static fn ( array $event ): bool => $event['type'] === 'preview' ), 'id' ), true ),
	'Actual dry-run sees the exact literal alias' );
same( $maintenanceBefore, $linkSnapshot( $maintenanceParent ), 'Native dry-run changes no source' );
same( $warmFiles, $httpLab->targetedFragmentFiles( $maintenanceChild ), 'Dry-run does not invalidate warm payload' );
$events = $httpLab->canonicalizeFixture( $maintenanceBefore['id'], true );
check( in_array( $maintenanceBefore['id'], array_column( array_filter( $events,
	static fn ( array $event ): bool => $event['type'] === 'result' && $event['status'] === 'saved' ), 'id' ), true ),
	'Independent real daily maintenance saves the exact parent' );
$maintenanceAfter = $linkSnapshot( $maintenanceParent );
check( $maintenanceAfter['revision'] > $maintenanceBefore['revision'] &&
	$maintenanceAfter['text'] === str_replace( '|page=' . $maintenanceAlias,
		'|page=' . $maintenanceChild . "\n|" . $config['childDisplayTitleParam'] . '=' . $maintenanceAlias,
		$maintenanceBefore['text'] ),
	'Canonicalization changes the alias target and pins its original local title' );
same( $maintenanceChildBefore, $linkSnapshot( $maintenanceChild ), 'Maintenance preserves child identity and revision' );
$freshFiles = $httpLab->targetedFragmentFiles( $maintenanceChild );
check( !array_filter( array_keys( $freshFiles ), static fn ( string $path ): bool => str_ends_with( $path, '.cache' ) ),
	'Actual maintenance invalidates the warm reviewed fragment before the next request' );
$commit();
check( LinkJournal::pending( $db ) !== [], 'Committed canonicalization closes the real graph journal' );
$commit();
$httpLab->readApi( $maintenanceChild, 'vector', 'parser', 'canonicalization-dirty' );
$linkRepair();
$afterRead = $httpLab->readApi( $maintenanceChild, 'vector', 'parser', 'canonicalization-repaired' );
same( $beforeRead['revid'], $afterRead['revid'], 'Repaired reading uses the unchanged child revision' );
$httpLab->readApi( $maintenanceChild, 'minerva', 'fragment-cache', 'canonicalization-new-hit' );
echo "WD_NATIVE_CANONICALIZATION_CACHE_HTTP=PASS\n";
$httpLab->setFlag( 'editorial-links', false );
echo "WD_ARGUMENT_LINK_HTTP_COMPLETE $language " . count( $cases ) . "\n";
