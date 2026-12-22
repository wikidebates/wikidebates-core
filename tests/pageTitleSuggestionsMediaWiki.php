<?php

/** Isolated FR/EN integration with native tables and no SMW. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\Search\PageTitleSuggestions;
use MediaWiki\Extension\Wikidebates\Search\SearchCriteria;
use MediaWiki\MediaWikiServices;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;

check( !ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ), 'SMW is absent' );
$services = MediaWikiServices::getInstance();
$fsUser = User::newSystemUser( 'WD title suggestion test', [ 'steal' => false ] );
check( $fsUser !== null, 'Isolated writer' );
$names = SearchCriteria::names( $language );
$arg = '[[Category:' . $names['arguments'] . ']]';
$debate = '[[Category:' . $names['debates'] . ']]';
fsSave( 'Éthique alpha', $arg );
fsSave( 'Éthique bêta', $arg );
fsSave( 'Ecole ordinaire', $arg );
fsSave( 'École accentuée', $arg );
fsSave( 'God created a world', $arg );
fsSave( "God's nature", $arg );
fsSave( 'WD editorial A & B', $arg );
fsSave( "WD editorial / L'histoire ?", $debate );
fsSave( 'God cannot do everything', $arg );
fsSave( 'É ancien alias', '#REDIRECT [[God created a world]]' );
fsSave( 'Éthique question ?', $debate );
fsSave( 'Éthique sous-catégorie', '[[Category:WD nested]]' );
fsSave( 'Category:WD nested', $arg );
fsSave( 'Template:Éthique modèle', $arg );
fsSave( 'Éthique autre', 'No category' );
fsSave( 'WD literal % marker', $arg );
fsSave( 'WD literal X marker', $arg );
fsSave( 'WD displayed title fixture', '{{DISPLAYTITLE:Éthique affichée}}' . $arg );
fsSave( 'Ancien nom', '#REDIRECT [[Éthique alpha]]' );
fsSave( 'Ancien nom bis', '#REDIRECT [[Éthique alpha]]' );
fsSave( 'Ancien débat', '#REDIRECT [[Éthique question ?]]' );
fsSave( 'Ancien fragment', '#REDIRECT [[Éthique alpha#Section]]' );
fsSave( 'Ancien manquant', '#REDIRECT [[Missing]]' );
fsSave( 'Secret title', $arg );
fsSave( 'Hidden alias', '#REDIRECT [[Éthique alpha]]' );
fsSave( 'Hidden target alias', '#REDIRECT [[Secret title]]' );
fsFlush();

$db = $services->getConnectionProvider()->getPrimaryDatabase();
foreach ( [ 'Secret title', 'Hidden alias' ] as $hidden ) {
	// Only the freshly created disposable test database is modified here.
	$id = Title::newFromText( $hidden )->getArticleID();
	check( $id > 0, 'Fixture page exists' );
	$db->update( 'revision', [ 'rev_deleted' => RevisionRecord::DELETED_TEXT ],
		[ 'rev_page' => $id ], __METHOD__ );
}
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );

$context = RequestContext::getMain();
$find = static fn ( string $kind, string $prefix, int $limit = 21 ): array =>
	PageTitleSuggestions::find( $context, $kind, $prefix, $limit );
same( [ 'Éthique alpha', 'Éthique bêta' ], $find( 'arguments', 'ETHIQUE' ), 'Literal accent/case-independent arguments' );
same( [ 'Éthique question ?' ], $find( 'debates', 'ethique' ), 'Debate category restriction' );
same( [ 'Éthique alpha' ], $find( 'arguments', 'ethique', 1 ), 'Limit is enforced' );
same( [ 'God cannot do everything', 'God created a world' ], $find( 'arguments', 'God', 2 ),
	'Spaces sort before apostrophes in the candidate window' );
same( [ 'École accentuée', 'Éthique alpha', 'Éthique bêta', 'Ecole ordinaire' ],
	$find( 'arguments', 'É' ), 'Accented spelling precedes folded alternatives; no short alias expansion' );
same( [ 'Ecole ordinaire', 'École accentuée' ], $find( 'arguments', 'ecole' ),
	'Unaccented spelling precedes accent-folded alternatives' );
same( [ 'École accentuée', 'Ecole ordinaire' ], $find( 'arguments', 'école' ),
	'Case independent literal accent priority' );
same( [ 'Éthique alpha' ], $find( 'arguments', 'Ancien' ), 'Direct aliases deduplicate to their current public canonical target' );
same( [ 'Éthique question ?' ], $find( 'debates', 'Ancien' ), 'Aliases cannot cross page type' );
same( [], $find( 'arguments', 'Secret' ), 'Hidden current revision is not returned' );
same( [], $find( 'arguments', 'Hidden' ), 'Neither hidden alias nor hidden target is exposed' );
same( [ 'WD literal % marker' ], $find( 'arguments', 'wd literal %' ), 'SQL percent is literal' );
same( [ 'WD literal % marker', 'WD literal X marker' ], $find( 'arguments', 'wd_literal_' ), 'Underscores match title spaces' );
same( [], $find( 'arguments', '' ), 'No catalogue on empty query' );
same( [], $find( 'arguments', ' ' ), 'No catalogue on whitespace' );
same( [], $find( 'arguments', 'not found' ), 'No invented value' );
// Real parser function for the exact category predicate used in Movepagetext.
$lookup = static function ( string $name, string $kind ) use ( $services ): string {
	$output = $services->getParserFactory()->create()->parse(
		'{{#wkpagetype:' . $name . '|' . $kind . '}}',
		Title::newFromText( 'WD editorial predicate' ),
		\MediaWiki\Parser\ParserOptions::newFromAnon()
	);
	same( 0, $output->getCacheExpiry(), 'No cached type predicate' );
	return trim( strip_tags( $output->getText() ) );
};
same( '1', $lookup( 'Éthique alpha', 'arguments' ), 'Native argument advice predicate' );
same( '1', $lookup( 'Éthique question ?', 'debates' ), 'Native debate advice predicate' );
same( '', $lookup( 'Éthique alpha', 'debates' ), 'Wrong type does not match' );
same( '', $lookup( 'Éthique autre', 'arguments' ), 'Ordinary page does not match' );
same( '', $lookup( 'Template:Éthique modèle', 'arguments' ), 'Namespace restriction' );
same( '', $lookup( 'Secret title', 'arguments' ), 'Hidden title does not match' );
same( '', $lookup( 'Ancien nom', 'arguments' ), 'Redirect is not an editorial argument' );
same( '', $lookup( 'Éthique alpha', 'other' ), 'Unknown kind does not match' );
same( '1', $lookup( 'God&#39;s nature', 'arguments' ), 'Escaped apostrophe is a literal title' );
same( '1', $lookup( 'WD editorial A &#38; B', 'arguments' ), 'Escaped ampersand is a literal title' );
same( '', $lookup( 'Éthique alpha&#35;Section', 'arguments' ), 'Encoded fragment is rejected' );
same( '', $lookup( 'Éthique alpha#Section', 'arguments' ), 'Literal fragment is rejected' );
same( '', $lookup( '&#91;&#91;Éthique alpha&#93;&#93;', 'arguments' ), 'Encoded link syntax is rejected' );
same( '', $lookup( 'Template&#58;Éthique modèle', 'arguments' ), 'Encoded namespace cannot bypass the main namespace restriction' );
foreach ( [
	[ "God's nature", 'arguments' ],
	[ 'WD editorial A & B', 'arguments' ],
	[ "WD editorial / L'histoire ?", 'debates' ],
] as [ $name, $kind ] ) {
	// PAGENAME itself supplies the escaped string, not an artificial
	// pre-decoded input. Check both type predicates in the same parser.
	$output = $services->getParserFactory()->create()->parse(
		'{{#wkpagetype:{{PAGENAME}}|arguments}}/{{#wkpagetype:{{PAGENAME}}|debates}}',
		Title::newFromText( $name ), \MediaWiki\Parser\ParserOptions::newFromAnon()
	);
	same( $kind === 'arguments' ? '1/' : '/1', trim( strip_tags( $output->getText() ) ),
		'Real PAGENAME escapes in editorial predicate: ' . $name );
	same( 0, $output->getCacheExpiry(), 'Editorial predicate remains uncached' );
}
echo "OK: native page title suggestions ($language, " . $db->getType() . ")\n";
