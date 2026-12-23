<?php

/** Exercise production maintenance's read/lock/revalidate boundary. */
require __DIR__ . '/bootstrap.php';
if ( PHP_SAPI !== 'cli' || getenv( 'WD_ARGUMENT_HTTP_NATIVE_FULL' ) !== '1' ) {
	throw new RuntimeException( 'Only the disposable native HTTP lab is supported.' );
}
define( 'MEDIAWIKI', true );
define( 'MW_ENTRY_POINT', 'cli' );
define( 'MW_INSTALL_PATH', $wdArgumentInstall );
require MW_INSTALL_PATH . '/includes/BootstrapHelperFunctions.php';
require MW_INSTALL_PATH . '/includes/Setup.php';
require dirname( __DIR__ ) . '/bootstrap.php';
require dirname( __DIR__ ) . '/fullstackSupport.php';

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentTargetMaintenance;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

$services = MediaWikiServices::getInstance();
$lang = $services->getContentLanguage()->getCode();
$config = AutoParentLink::supportedConfig( $lang );
$fsUser = $services->getUserFactory()->newFromName( 'ArgumentHttpEditor' );
$context = new RequestContext();
$context->setUser( $fsUser );
$runner = new ArgumentTargetMaintenance( $context );
$summary = $lang === 'fr' ? 'résumé' : 'summary';
$label = $config['childDisplayTitleParam'];
$warning = $config['childWarningsParam'];
$map = array_values( $config['types'] )[0];
$first = 'WD maintenance conflict first target';
$second = 'WD maintenance conflict second target';
$alias = 'WD maintenance conflict alias';
$parent = 'WD maintenance conflict parent';
$badAlias = 'WD maintenance conflict ordinary alias';
$badPage = 'WD maintenance conflict ordinary page';
foreach ( [ $first, $second ] as $target ) {
	fsSave( $target, '{{' . $config['argumentTemplate'] . '|' . $summary . '=Concurrency fixture}}' );
	fsFlush();
}
fsSave( $alias, '#REDIRECT [[' . $first . ']]' );
fsFlush();
fsSave( $badPage, 'An ordinary page, not an argument.' );
fsFlush();
fsSave( $badAlias, '#REDIRECT [[' . $badPage . ']]' );
fsFlush();
$block = static fn ( string $target, string $display ): string => '{{' . $map['template'] .
	"\n|page=$target\n|$label=$display\n|$warning=Warning fixture\n}}";
$source = '{{' . $map['parentTemplate'] . "\n|" . $map['parameter'] . "=\n" .
	$block( $alias, 'Contextual title' ) . "\n" . $block( $badAlias, 'Ordinary page' ) . "\n}}";
fsSave( $parent, $source );
fsFlush();
$lookup = $services->getRevisionLookup();
$record = static function ( string $name ) use ( $lookup ): array {
	Title::clearCaches();
	$rev = $lookup->getRevisionByTitle( Title::newFromText( $name ), 0, IDBAccessObject::READ_LATEST );
	return [ 'id' => (int)$rev->getPageId(), 'revision' => (int)$rev->getId(),
		'text' => $rev->getContent( \MediaWiki\Revision\SlotRecord::MAIN )->getText() ];
};
$before = $record( $parent );
$plan = $runner->plan( $before['id'] );
check( $plan && $plan['count'] === 1 && str_contains( $plan['text'], "|page=$first\n" ) &&
	str_contains( $plan['text'], "|page=$badAlias\n" ), 'Only a valid argument redirect is planned' );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
// A new committed redirect revision retargets the same alias after preview.
fsSave( $alias, '#REDIRECT [[' . $second . ']]' );
fsFlush();
same( 'stale', $runner->apply( $plan )['status'], 'Reviewed target changed; refuse the entire parent edit' );
same( $before, $record( $parent ), 'Retargeting cannot rewrite the parent using an old plan' );
$plan = $runner->plan( $before['id'] );
check( $plan && str_contains( $plan['text'], "|page=$second\n" ), 'Fresh plan resolves the new authoritative target' );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
// A normal concurrent parent edit must also invalidate the reviewed plan.
$modified = $source . "\n<!-- independent parent edit -->";
fsSave( $parent, $modified );
fsFlush();
$changed = $record( $parent );
same( 'stale', $runner->apply( $plan )['status'], 'Reviewed parent revision changed; no merge' );
same( $changed, $record( $parent ), 'Concurrent revision remains untouched' );
$plan = $runner->plan( $before['id'] );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$result = $runner->apply( $plan );
same( 'saved', $result['status'], 'New independently reviewed plan can be saved' );
same( str_replace( "|page=$alias\n", "|page=$second\n", $modified ), $record( $parent )['text'],
	'New plan retains independent edit, custom label, warning and nonargument link' );
check( $runner->plan( $before['id'] ) === null, 'Re-running cannot rewrite a canonical target or a nonargument link' );
echo "Maintenance stale parent and retargeted alias protections verified ($lang)\n";

// One renamed argument, including repeated aliases, in each actual section.
// Inspect the committed native revision comment, not a formatted preview.
$secondAlias = 'WD maintenance conflict second alias';
fsSave( $secondAlias, '#REDIRECT [[' . $second . ']]' );
fsFlush();
$sections = $lang === 'fr' ?
	[ 'Arguments « pour »', 'Arguments « contre »', 'Justifications', 'Objections' ] :
	[ 'Pros', 'Cons', 'Justifications', 'Objections' ];
foreach ( array_values( $config['types'] ) as $index => $role ) {
	$name = 'WD maintenance summary role ' . $index;
	$prefix = '{{' . $role['parentTemplate'];
	if ( $role['parentTemplate'] === $config['argumentTemplate'] ) {
		$prefix .= '|' . $summary . '=Summary fixture';
	}
	$relation = static fn ( string $target ): string => '{{' . $role['template'] .
		"\n|page=$target\n|$label=Contextual title\n}}";
	$source = $prefix . "\n|" . $role['parameter'] . "=\n" .
		$relation( $alias ) . "\n" . $relation( $secondAlias ) . "\n}}";
	fsSave( $name, $source );
	fsFlush();
	$before = $record( $name );
	$plan = $runner->plan( $before['id'] );
	check( $plan && $plan['count'] === 2, 'Two aliases to the same argument are planned' );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	$result = $runner->apply( $plan );
	same( 'saved', $result['status'], 'Section summary fixture saved' );
	$revision = $lookup->getRevisionById( $result['new_revision'], IDBAccessObject::READ_LATEST );
	$expected = '/* ' . $sections[$index] . ' */ ' . ( $lang === 'fr' ?
		"Page renommée : « $second »" : "Page renamed: “{$second}”" );
	same( $expected, $revision->getComment()->text, 'Exact localized section and deduplicated canonical title' );
	same( str_replace( [ "|page=$alias\n", "|page=$secondAlias\n" ], "|page=$second\n", $source ),
		$record( $name )['text'], 'Summary change preserves the source rewrite contract' );
}
echo "Maintenance summaries verified for all four sections ($lang)\n";


// Actual public revisions, targets and render output, using the same read-only
// census entry point's service. Never save a census candidate through apply().
$anonymous = new RequestContext();
$anonymous->setUser( $services->getUserFactory()->newAnonymous() );
$census = new ArgumentTargetMaintenance( $anonymous, true );
$targets = [ 'WD title census direct', 'WD title census custom', 'WD title census redirected' ];
foreach ( $targets as $name ) {
	fsSave( $name, '{{' . $config['argumentTemplate'] . '|' . $summary . '=Census target fixture}}' );
	fsFlush();
}
$censusAlias = 'WD title census alias';
fsSave( $censusAlias, '#REDIRECT [[' . $targets[2] . ']]' );
fsFlush();
$publicRecords = [];
foreach ( [ ...$targets, $censusAlias ] as $name ) {
	$publicRecords[$name] = $record( $name );
}
foreach ( array_values( $config['types'] ) as $index => $role ) {
	$name = 'WD title census parent ' . $index;
	$prefix = '{{' . $role['parentTemplate'];
	if ( $role['parentTemplate'] === $config['argumentTemplate'] ) {
		$prefix .= '|' . $summary . '=Census parent fixture';
	}
	$relation = static fn ( string $target, string $display ): string => '{{' . $role['template'] .
		"\n|page=$target\n|$label=$display\n}}";
	$equal = $relation( $targets[0], $targets[0] );
	$source = $prefix . "\n|" . $role['parameter'] . "=\n" . $equal . "\n" .
		$relation( $targets[1], 'Contextual title' ) . "\n" .
		$relation( $censusAlias, $censusAlias ) . "\n}}";
	fsSave( $name, $source );
	fsFlush();
	$before = $record( $name );
	$plan = $census->plan( $before['id'] );
	$expected = str_replace( "|$label=" . $targets[0] . "\n", '', $before['text'] );
	check( $plan && $plan['count'] === 1, 'Public census verifies exactly one direct equal relation' );
	same( $expected, $plan['text'], 'Census preserves the custom and explicit alias labels' );
	same( 1, $plan['audit']['unverifiedEqual'], 'Explicit equal alias is not authorized by equality' );
	same( $before['revision'], $plan['revision'], 'Candidate is tied to actual parent revision' );
	same( hash( 'sha256', $before['text'] ), $plan['old_hash'], 'Candidate old source hash' );
	same( hash( 'sha256', $expected ), $plan['new_hash'], 'Candidate new source hash' );
	same( $publicRecords[$targets[0]]['revision'], array_values( $plan['targets'] )[0][0]['revision'],
		'Candidate records actual direct target revision' );
	rejects( static fn () => $census->apply( $plan ), 'Census must never write' );
	$lockRefused = false;
	try {
		$census->plan( $before['id'], true );
	} catch ( \InvalidArgumentException ) {
		$lockRefused = true;
	}
	check( $lockRefused, 'Census must not take write locks' );
	$parse = static function ( string $text ) use ( $services, $name, $before ) {
		$options = ParserOptions::newFromAnon();
		$options->setTimestamp( '20261215000000' );
		return $services->getParserFactory()->create()->parse(
			$text, Title::newFromText( $name ), $options, true, true, $before['revision']
		);
	};
	// Compare actual native parser HTML at a fixed title and revision.
	$oldOutput = $parse( $before['text'] );
	$newOutput = $parse( $plan['text'] );
	same( $oldOutput->getText(), $newOutput->getText(), 'Native HTML is unchanged by the direct label omission' );
	same( $before, $record( $name ), 'Read-only audit did not edit the page' );
	foreach ( $publicRecords as $target => $original ) {
		same( $original, $record( $target ), 'Read-only audit did not edit a target or alias' );
	}
}
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
echo "WD_REDUNDANT_TITLE_NATIVE_CENSUS=PASS ($lang)\n";


// Native writer pilot; no production CLI or new authorization is exposed.
// These callbacks are fixtures, not a graph certificate or a real health gate.
rejects( static fn () => new ArgumentTargetMaintenance( $context, false, true ), 'Other actors cannot migrate' );
// The account and group below exist only in the disposable native test database.
$bot = \MediaWiki\User\User::newSystemUser( 'Wikirobot', [ 'steal' => false ] );
check( $bot !== null, 'Disposable Wikirobot exists' );
$botContext = new RequestContext();
$botContext->setUser( $bot );
$services->getUserGroupManager()->addUserToGroup( $bot, 'bot' );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$writer = new ArgumentTargetMaintenance( $botContext, false, true );
$wiki = \MediaWiki\WikiMap\WikiMap::getCurrentWikiId();
$parent = 'WD title census parent 0';
$before = $record( $parent );
$cursor = $before['id'] - 1;
$preview = static fn (): array => $writer->previewDisplayedTitleBatch( $wiki, $cursor, 1 );
$health = static fn ( string $phase, int $id, int $revision ): bool => true;
$events = [];
$report = static function ( array $event ) use ( &$events ): void {
	$events[] = $event;
};
$run = static fn ( string $digest, callable $gate ): array =>
	$writer->executeReviewedDisplayedTitleBatch( $wiki, $cursor, 1, $digest, $gate, $report );
$review = $preview();
same( 1, $review['candidate_removals'], 'Reviewed migration binds a single actual removal' );
same( $before['revision'], $review['pages'][0]['revision'], 'Reviewed migration binds actual source revision' );
same( $review, $preview(), 'Unchanged native migration preview is deterministic' );
same( $before, $record( $parent ), 'Migration preview does not edit' );
rejects( static fn () => $writer->apply( $writer->plan( $before['id'] ) ), 'Generic apply must not accept a migration plan' );
rejects( static fn () => $writer->run( true, $cursor, 1, true, $report ), 'Generic maintenance cannot execute migration' );
same( 'review-mismatch', $run( str_repeat( '0', 64 ), $health )['status'], 'Wrong review digest refuses' );
same( 'health-refused', $run( $review['review_sha256'], static fn () => false )['status'], 'Failed health gate refuses' );
same( [], $events, 'Rejected approval and health checks emit no write intents' );
same( $before, $record( $parent ), 'Refused operations leave exact revision unchanged' );

// A change after review cannot be adopted silently, even when the relation
// is still textually eligible. A change after the batch revalidation must
// also be rejected by the ordinary native CAS.
fsSave( $parent, $before['text'] . "\n<!-- independent editorial edit -->" );
fsFlush();
$changed = $record( $parent );
same( 'review-mismatch', $run( $review['review_sha256'], $health )['status'], 'Stale parent approval refused' );
same( $changed, $record( $parent ), 'Independent edit survives refused migration' );
$review = $preview();
$target = $targets[0];
$oldTarget = $record( $target );
$race = static function ( string $phase ) use ( $target, $oldTarget ): bool {
	if ( $phase === 'before' ) {
		fsSave( $target, $oldTarget['text'] . "\n<!-- independent target edit -->" );
		fsFlush();
	}
	return true;
};
$result = $run( $review['review_sha256'], $race );
same( 'stale', $result['status'], 'Target revision race inside reviewed batch refused by native CAS' );
same( 0, $result['saved'], 'No stale edit saved' );
same( $changed, $record( $parent ), 'Target revision race leaves parent unchanged' );
same( $cursor, $result['resume_after'], 'Stale edit does not advance cursor' );
$events = [];
$review = $preview();
$result = $run( $review['review_sha256'], $health );
same( 'complete', $result['status'], 'Independently reviewed native migration completed' );
same( 1, $result['saved'], 'One actual revision saved' );
same( 1, $result['removals'], 'Exactly one label removed' );
$after = $record( $parent );
same( str_replace( "|$label=$target\n", '', $changed['text'] ), $after['text'], 'Only the redundant parameter removed' );
check( $after['revision'] !== $changed['revision'], 'Native migration produces a new revision' );
same( [ 'attempt', 'result' ], array_column( $events, 'type' ), 'Intent and committed result reported' );
same( $after['revision'], $events[1]['new_revision'], 'Receipt records actual new revision' );
$revision = $lookup->getRevisionById( $after['revision'], IDBAccessObject::READ_LATEST );
same( $changed['revision'], $revision->getParentId(), 'Original revision retained as native parent' );
same( $lang === 'fr' ? 'Suppression du paramètre « titre-affiché » identique au nom de la page (simplification du wikicode)' :
	'Removal of the "displayed-title" parameter identical to the page name (wikitext simplification)', $revision->getComment()->text,
	'Exact owner-approved migration summary in the wiki language' );
same( 'Wikirobot', $revision->getUser()->getName(), 'Exact revision author' );
same( $bot->getId(), $revision->getUser()->getId(), 'Exact registered bot identity' );
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
$rcFlags = $services->getConnectionProvider()->getPrimaryDatabase()->newSelectQueryBuilder()
	->select( 'rc_bot' )->from( 'recentchanges' )->where( [
		'rc_source' => 'mw.edit', 'rc_cur_id' => $after['id'],
		'rc_this_oldid' => $after['revision'], 'rc_last_oldid' => $changed['revision'],
	] )->caller( __METHOD__ )->fetchFieldValues();
same( [ 1 ], array_map( 'intval', $rcFlags ), 'Exactly one native edit recentchanges row is bot-marked' );
echo "WD_REDUNDANT_TITLE_BOT_METADATA=PASS ($lang)\n";
same( 'review-mismatch', $run( $review['review_sha256'], $health )['status'], 'Consumed batch cannot be replayed' );
same( 0, $preview()['candidate_removals'], 'Residual preview is idempotent' );
same( $after, $record( $parent ), 'Replay did not create an additional revision' );

// A post-commit health refusal is not an uncommitted edit. Halt immediately
// and retain a receipt, without claiming the page can be retried blindly.
$parent = 'WD title census parent 1';
$before = $record( $parent );
$cursor = $before['id'] - 1;
$review = $writer->previewDisplayedTitleBatch( $wiki, $cursor, 1 );
$events = [];
$result = $writer->executeReviewedDisplayedTitleBatch( $wiki, $cursor, 1, $review['review_sha256'],
	static fn ( string $phase ): bool => $phase === 'before', $report );
same( 'post-save-health-refused', $result['status'], 'Post-save gate stops the batch' );
same( 1, $result['saved'], 'Committed revision counted despite health refusal' );
same( $cursor, $result['resume_after'], 'Unverified commit must be reconciled before advancing' );
same( $record( $parent )['revision'], $events[1]['new_revision'], 'Committed revision receipt retained' );
// Restore only the disposable fixture, before the independent CLI census.
fsSave( $parent, $before['text'] );
fsFlush();
fsSave( 'WD title census parent 0', $changed['text'] );
fsFlush();
echo "WD_REDUNDANT_TITLE_NATIVE_WRITER=PASS ($lang)\n";
