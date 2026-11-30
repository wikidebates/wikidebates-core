<?php

/** The real MediaWiki parser, revision history and SMW store in both languages. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
define( 'WD_FULLSTACK_TEST', true );
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=SemanticMediaWiki' );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Extension\Wikidebates\RecentDebatePortal;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use SMW\Services\ServicesFactory;

$services = MediaWikiServices::getInstance();
$store = ServicesFactory::getInstance()->getStore();
check( $store instanceof \SMW\SQLStore\SQLStore && $store->setup( false ), 'Real SMW SQL store' );
$schema = $GLOBALS;
( new \SMW\SetupFile )->loadSchema( $schema );
\SMW\Globals::replace( $schema );
check( \SMW\Site::isReady(), 'SMW ready in isolated database' );
$fsUser = User::newSystemUser( 'WD recent debate writer', [ 'steal' => false ] );
check( $fsUser !== null, 'Synthetic writer' );
$human = $fsUser;
$robots = [];
foreach ( [ 'Wikirobot', 'ChatGPT', 'WD recent group robot' ] as $robotName ) {
	$robots[$robotName] = User::newSystemUser( $robotName, [ 'steal' => false ] );
	check( $robots[$robotName] !== null, 'Synthetic automated account' );
}
$services->getUserGroupManager()->addUserToGroup( $robots['WD recent group robot'], 'bot' );

$names = RecentDebatePortal::names( $language );
$prefix = $language === 'fr' ? 'Attribut:' : 'Property:';
foreach ( [ 'parent', 'preview', 'extra' ] as $key ) {
	$type = $key === 'parent' ? 'Page' : ( $language === 'fr' ? 'Texte' : 'Text' );
	fsSave( $prefix . $names[$key], $language === 'fr' ?
		'[[A le type::' . $type . ']]' : '[[Has type::' . $type . ']]' );
}
fsFlush();
$category = static fn ( string $key ): string => '[[Category:' . $names[$key] . ']]';
$parent = static fn ( array $parents ): string => '{{#set:' .
	implode( '|', array_map( static fn ( string $name ): string => $names['parent'] . '=' . $name, $parents ) ) . '}}';

// Dates are deliberately distinct even when the CI machine completes all edits in one second.
$save = static function ( string $name, string $text, string $time ): void {
	MWTimestamp::setFakeTime( $time );
	fsSave( $name, $text );
	fsFlush();
};
try {
	$save( 'WD Recent Alpha', $category( 'debates' ) . $parent( [ 'WD Recent Alpha' ] ), '20260101000000' );
	$save( 'WD Recent Beta', $category( 'debates' ) . $parent( [ 'WD Recent Beta' ] ), '20260102000000' );
	$save( 'WD Recent Gamma', $category( 'debates' ) . $parent( [ 'WD Recent Gamma' ] ), '20260103000000' );
	$save( 'WD Recent Argument 1', $category( 'arguments' ) . $parent( [ 'WD Recent Alpha', 'WD Recent Beta' ] ), '20260104000000' );
	$save( 'WD Recent Argument 2', $category( 'arguments' ) . $parent( [ 'WD Recent Beta' ] ), '20260105000000' );
	$save( 'WD Recent Argument 3', $category( 'arguments' ) . $parent( [ 'WD Recent Alpha' ] ), '20260106000000' );
	$save( 'WD Recent Unrelated', $parent( [ 'WD Recent Gamma' ] ), '20260107000000' );
	// A later bot edit to an existing human-edited argument must not either
	// remove it from the sample or promote it to the latest human modification.
	$fsUser = $robots['Wikirobot'];
	$save( 'WD Recent Argument 2', 'Robot typo fix ' . $category( 'arguments' ) . $parent( [ 'WD Recent Beta' ] ), '20260108000000' );
	$save( 'WD Recent Robot only 1', $category( 'arguments' ) . $parent( [ 'WD Recent Gamma' ] ), '20260109000000' );
	$fsUser = $robots['ChatGPT'];
	$save( 'WD Recent Robot only 2', $category( 'arguments' ) . $parent( [ 'WD Recent Gamma' ] ), '20260110000000' );
	$fsUser = $robots['WD recent group robot'];
	$save( 'WD Recent Robot only 3', $category( 'arguments' ) . $parent( [ 'WD Recent Gamma' ] ), '20260111000000' );
	$fsUser = $human;
	$save( 'WD Recent Flagged robot', $category( 'arguments' ) . $parent( [ 'WD Recent Gamma' ] ), '20260112000000' );
	// fsSave suppresses normal recentchanges writes; insert only the exact
	// public fixture row needed to exercise rc_bot independently of the group.
	$db = $services->getConnectionProvider()->getPrimaryDatabase();
	$flaggedTitle = Title::newFromText( 'WD Recent Flagged robot' );
	$flagged = $db->newSelectQueryBuilder()
		->select( [ 'rev_id', 'rev_page', 'rev_timestamp', 'rev_actor', 'rev_comment_id' ] )
		->from( 'revision' )->where( [ 'rev_page' => $flaggedTitle->getArticleID() ] )
		->caller( __METHOD__ )->fetchRow();
	check( $flagged !== false, 'Flagged revision exists' );
	$db->newInsertQueryBuilder()->insertInto( 'recentchanges' )->row( [
		'rc_timestamp' => $flagged->rev_timestamp, 'rc_actor' => $flagged->rev_actor,
		'rc_namespace' => NS_MAIN, 'rc_title' => $flaggedTitle->getDBkey(),
		'rc_comment_id' => $flagged->rev_comment_id, 'rc_cur_id' => $flagged->rev_page,
		'rc_this_oldid' => $flagged->rev_id, 'rc_bot' => 1,
	] )->caller( __METHOD__ )->execute();
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
} finally {
	$fsUser = $human;
	MWTimestamp::setFakeTime( false );
}
$store->clear();
$render = static function ( string $params ) use ( $services ): string {
	return $services->getParserFactory()->create()->parse(
		'{{#recentdebates:' . $params . '}}', Title::newFromText( 'WD recent portal output' ),
		ParserOptions::newFromAnon()
	)->getText();
};
$links = static function ( string $html ): array {
	$doc = new DOMDocument();
	$doc->loadHTML( '<meta charset="UTF-8">' . $html, LIBXML_NOERROR | LIBXML_NOWARNING );
	$xpath = new DOMXPath( $doc );
	$result = [];
	foreach ( $xpath->query( '//ul[@class="wk-recent-debates-list"]/li/span[@class="hover-map"]/a' ) as $link ) {
		$result[] = $link->textContent;
	}
	return $result;
};
same( [ 'WD Recent Alpha', 'WD Recent Beta', 'WD Recent Gamma' ],
	$links( $render( 'modified|publish=no' ) ), 'Modified order uses the latest human edit even after a robot edit, and excludes bot-only pages' );
same( [ 'WD Recent Beta', 'WD Recent Alpha', 'WD Recent Gamma' ],
	$links( $render( 'active|publish=no' ) ), 'Active order counts human-edited pages, ignores named/group/flagged bots and preserves earlier human edits' );
$created = $render( 'created|publish=no' );
same( [ 'WD Recent Gamma', 'WD Recent Beta', 'WD Recent Alpha' ], $links( $created ), 'Actual first revisions determine creation order' );
check( str_contains( $created, 'WD recent debate writer' ), 'Public creation attribution' );
check( str_contains( $created, $language === 'fr' ? 'créé par' : 'created by' ), 'Localized creation wording' );
check( str_contains( $created, $language === 'fr' ? '3 janvier 2026' : '3 January 2026' ), 'Localized first-revision date' );
same( [ 'WD Recent Gamma' ], $links( $render( 'created|limit=1|publish=no' ) ), 'Optional result limit' );
same( [], $links( $render( 'created|view=extra' ) ), 'No empty expansion items' );
check( str_contains( $render( 'invalid' ), 'class="error"' ), 'Invalid mode fails visibly' );

// Save real portal output and verify the existing homepage semantic contract.
fsSave( 'WD Recent Published portal', '{{#recentdebates:created}}' );
fsFlush();
foreach ( [ 'preview', 'extra' ] as $key ) {
	$values = fsValues( 'WD Recent Published portal', $names[$key] );
	same( 1, count( $values ), 'One semantic value for ' . $key );
	check( is_string( $values[0][1] ) && str_contains( $values[0][1], 'bandeau-section' ),
		'Existing footer and semantic content for ' . $key );
}
$preview = fsValues( 'WD Recent Published portal', $names['preview'] )[0][1];
check( str_contains( $preview, 'hover-map' ) && str_contains( $preview, 'WD Recent Gamma' ),
	'Existing homepage property carries the real hover links' );
echo "OK: recent debate portals through real parser, SMW, revision dates and semantic writes ($language)\n";
