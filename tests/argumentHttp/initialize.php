<?php

require __DIR__ . '/bootstrap.php';
if ( PHP_SAPI !== 'cli' || file_exists( $wdArgumentLab . '/wd_argument_http.sqlite' ) ) {
	throw new RuntimeException( 'Refusing to initialize an existing database or non-CLI request' );
}
if ( $wdArgumentDb === 'mariadb' ) {
	// Fixed loopback CI service and an empty disposable schema only.
	$db = new PDO( 'mysql:host=127.0.0.1;port=3307;dbname=wd_argument_http',
		'wd_argument_http', 'disposable-argument-http', [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
	$version = $db->query( 'SELECT VERSION()' )->fetchColumn();
	if ( !str_contains( $version, 'MariaDB' ) || $db->query( 'SHOW TABLES' )->fetchColumn() !== false ) {
		throw new RuntimeException( 'Expected an empty disposable MariaDB schema' );
	}
	$isolation = $db->query( 'SELECT @@tx_isolation' )->fetchColumn();
	$snapshotIsolation = (int)$db->query( 'SELECT @@innodb_snapshot_isolation' )->fetchColumn();
	if ( $isolation !== 'REPEATABLE-READ' ) {
		throw new RuntimeException( 'Expected MariaDB REPEATABLE-READ' );
	}
	$schema = str_replace( [ '/*_*/', '/*$wgDBTableOptions*/' ], [ '', 'ENGINE=InnoDB, DEFAULT CHARSET=binary' ],
		file_get_contents( $wdArgumentInstall . '/maintenance/tables-generated.sql' ) );
	foreach ( preg_split( '/;\\s*(?:\\r?\\n|$)/', $schema ) as $statement ) {
		if ( trim( $statement ) !== '' ) {
			$db->exec( $statement );
		}
	}
	echo "Disposable MariaDB $version; isolation=$isolation; innodb_snapshot_isolation=$snapshotIsolation\n";
} else {
	$db = new PDO( 'sqlite:' . $wdArgumentLab . '/wd_argument_http.sqlite' );
	$db->exec( file_get_contents( $wdArgumentInstall . '/maintenance/sqlite/tables-generated.sql' ) );
}
$db = null;
define( 'MEDIAWIKI', true );
define( 'MW_ENTRY_POINT', 'cli' );
define( 'MW_INSTALL_PATH', $wdArgumentInstall );
require MW_INSTALL_PATH . '/includes/BootstrapHelperFunctions.php';
require MW_INSTALL_PATH . '/includes/Setup.php';
require dirname( __DIR__ ) . '/bootstrap.php';

use MediaWiki\Auth\AuthManager;
use MediaWiki\Auth\PasswordAuthenticationRequest;
use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;

check( !\MediaWiki\Registration\ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ) &&
	!\MediaWiki\Registration\ExtensionRegistry::getInstance()->isLoaded( 'SemanticResultFormats' ),
	'HTTP lab must match the retired SMW/SRF production configuration' );
$services = MediaWikiServices::getInstance();
check( !\MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview::enabled(),
	'This transactional HTTP fixture has no reviewed graph authority; reviewed UI runs separately' );
$lang = $services->getContentLanguage()->getCode();
$config = AutoParentLink::supportedConfig( $lang );
$users = [];
$userNames = [ 'ArgumentHttpEditor', 'ArgumentHttpOtherEditor' ];
if ( $wdArgumentDb === 'mariadb' ) {
	$userNames[] = 'ArgumentHttpConflictEditor';
}
if ( getenv( 'WD_ARGUMENT_HTTP_NATIVE_FULL' ) !== '1' ) {
	// Keep the editorial punctuation moves within an independent user's
	// native move rate limit. Do not relax MediaWiki's security limits.
	$userNames[] = 'ArgumentHttpEditorialEditor';
}
if ( ( getenv( 'WD_MOVE_TITLE_BROWSER' ) === '1' || getenv( 'WD_NET_SUMMARY_BROWSER' ) === '1' ) &&
	getenv( 'WD_ARGUMENT_HTTP_NATIVE_FULL' ) !== '1' ) {
	// Keep the real browser moves separate from the HTTP rename rate limit.
	$userNames[] = 'ArgumentHttpBrowserEditor';
}
// Keep the cycle suite's edit traffic independent of the existing rename and
// creation suites; all accounts retain MediaWiki's ordinary permissions and limits.
$userNames[] = 'ArgumentHttpCycleEditor';
foreach ( $userNames as $name ) {
	$user = $services->getUserFactory()->newFromName( $name );
	check( !$user->isRegistered(), 'Fresh test user required' );
	$user->addToDatabase();
	$auth = new PasswordAuthenticationRequest();
	$auth->username = $name;
	$auth->password = $auth->retype = 'Disposable-argument-http-2026!';
	$auth->action = AuthManager::ACTION_CHANGE;
	$services->getAuthManager()->changeAuthenticationData( $auth );
	$users[] = $user;
}
if ( getenv( 'WD_ARGUMENT_HTTP_NATIVE_FULL' ) === '1' ) {
	// Native reviewed preview and writer share a registered fixture bot.
	// This is an empty, guarded disposable database, never a live wiki.
	$migrationBot = \MediaWiki\User\User::newSystemUser( 'Wikirobot', [ 'steal' => false ] );
	check( $migrationBot !== null, 'Disposable reviewed preview bot exists' );
	$services->getUserGroupManager()->addUserToGroup( $migrationBot, 'bot' );
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
	require dirname( __DIR__ ) . '/fullstackSupport.php';
	$fsUser = $users[0];
	require dirname( __DIR__ ) . '/argumentCreationNativeFixtures.php';
	$form = MessageCatalog::siteNames( $lang )['wk-reading-form-name'];
	$initialization = $config['initializationParam'];
	fsSave( Title::makeTitleSafe( PF_NS_FORM, $form )->getPrefixedText(),
		'{{{for template|' . $config['argumentTemplate'] . "}}}\n{{{field|" . $initialization . "|hidden}}}\n" .
		"{{{field|" . $summary . "|input type=textarea}}}\n{{{end template}}}\n{{{standard input|save}}}" );
	fsSave( 'WD HTTP failed link parent', '{{' . $config['debateTemplate'] . '}}' );
	fsFlush();
	require __DIR__ . '/renameTargetsFixtures.php';
	if ( $wdArgumentDb === 'mariadb' ) {
		$raceChild = 'WD actual rename race argument';
		$raceMap = array_values( $config['types'] )[0];
		$raceLabel = $config['childDisplayTitleParam'];
		fsSave( $raceChild, '{{' . $config['argumentTemplate'] . '|' . $summary . '=Actual race fixture}}' );
		fsFlush();
		foreach ( [ 'a before', 'b transient', 'c persistent', 'd after' ] as $suffix ) {
			$display = $raceChild;
			fsSave( 'WD actual rename race ' . $suffix, '{{' . $config['debateTemplate'] .
				"\n|" . $raceMap['parameter'] . '={{' . $raceMap['template'] .
				"\n|page=$raceChild\n|$raceLabel=$display\n}}\n}}" );
			fsFlush();
		}
		fsSave( $raceChild, '{{' . $config['argumentTemplate'] . '|' . $summary . '=Linked actual race fixture}}' );
		fsFlush();
	}
	echo "Initialized native renderer and PageForms HTTP fixture: $lang\n";
	return;
}
$save = static function ( Title $title, string $text ) use ( $services, $users ): void {
	$updater = $services->getWikiPageFactory()->newFromTitle( $title )->newPageUpdater( $users[0] );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Disposable HTTP fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture saved: ' . $title->getPrefixedText() );
};
$template = $config['argumentTemplate'];
$debate = $config['debateTemplate'];
$summary = $lang === 'fr' ? 'résumé' : 'summary';
$initialization = $config['initializationParam'];
$form = MessageCatalog::siteNames( $lang )['wk-reading-form-name'];
$argumentFields = '';
$debateFields = '';
foreach ( $config['types'] as $role => $map ) {
	$field = '{{{' . $map['parameter'] . '|}}}';
	if ( $map['order'] === 'argument' ) {
		$argumentFields .= $field;
	} else {
		$debateFields .= $field;
	}
	$label = '{{{' . $config['childDisplayTitleParam'] . '|}}}';
	// Render real wikilinks so the isolated lab exercises native pagelinks,
	// including malformed legacy blocks that rely on a displayed-title fallback.
	$save( Title::makeTitleSafe( NS_TEMPLATE, $role ),
		'<includeonly>[[{{{page|' . $label . '}}}|' . $label . ']]</includeonly>' );
}
$save( Title::makeTitleSafe( NS_TEMPLATE, $template ),
	'<includeonly>{{{' . $summary . '|}}}' . $argumentFields . '[[Category:Arguments]]</includeonly>' );
$save( Title::makeTitleSafe( NS_TEMPLATE, $debate ), '<includeonly>' . $debateFields . '</includeonly>' );
$save( Title::makeTitleSafe( PF_NS_FORM, $form ),
	'{{{for template|' . $template . "}}}\n{{{field|" . $initialization . "|hidden}}}\n" .
	"{{{field|" . $summary . "|input type=textarea}}}\n{{{end template}}}\n" .
	"{{{standard input|preview}}}\n{{{standard input|save}}}" );
$save( Title::newFromText( 'WD HTTP parent debate' ), '{{' . $debate . '}}' );
$save( Title::newFromText( 'WD HTTP failed link parent' ), '{{' . $debate . '}}' );
$save( Title::newFromText( 'WD HTTP existing argument' ), '{{' . $template . '|' . $summary . '=Existing content}}' );
$save( Title::newFromText( 'WD HTTP alias' ), '#REDIRECT [[WD HTTP existing argument]]' );
$oldPartialTitle = $lang === 'fr'
	? 'Considérer Dieu comme un objet posé devant nous est une attitude fausse, il doit être appréhendé dans une relation Je-Tu'
	: 'Considering God as an object before us is mistaken, we must approach him through a personal encounter';
$currentPartialTitle = $lang === 'fr'
	? "Dieu n'est pas un objet, seule une rencontre permet de l'appréhender"
	: 'God is not an object, only an encounter allows us to know him';
$save( Title::newFromText( $currentPartialTitle ), '{{' . $template . '|' . $summary . '=Partial-title fixture}}' );
$save( Title::newFromText( $oldPartialTitle ), '#REDIRECT [[' . $currentPartialTitle . ']]' );
$save( Title::newFromText( 'WD HTTP ordinary page' ), 'Not an argument.' );
$save( Title::newFromText( 'Zygomatic otters inhabit peatlands.' ), '{{' . $template . '|' . $summary . '=Historical title}}' );
$save( Title::newFromText( 'There are many examples, etc.' ), '{{' . $template . '|' . $summary . '=Abbreviated title}}' );
$debateField = $config['orderDebate'][0];
$save( Title::makeTitleSafe( PF_NS_FORM, 'WD editorial debate form' ),
	'{{{for template|' . $debate . "}}}\n{{{field|" . $debateField . "|input type=text}}}\n" .
	"{{{end template}}}\n{{{standard input|preview}}}\n{{{standard input|save}}}" );
$save( Title::newFromText( 'WD editorial existing debate.' ), '{{' . $debate . '}}' );
$save( Title::newFromText( 'WD editorial rename source' ), '{{' . $template . '|' . $summary . '=Editorial move}}' );
$save( Title::newFromText( 'WD editorial debate move source' ), '{{' . $debate . '}}' );
$save( Title::newFromText( 'WD ordinary rename source' ), 'Ordinary page outside editorial policy.' );
$renameOld = 'WD HTTP rename old argument';
$renameAlias = 'WD HTTP rename alias';
$renameOther = 'WD HTTP rename unrelated argument';
foreach ( [ $renameOld, $renameOther, 'WD HTTP rename mobile argument', 'WD HTTP rename success argument', 'WD HTTP rename without parents' ] as $name ) {
	$save( Title::newFromText( $name ), '{{' . $template . '|' . $summary . '=Rename fixture}}' );
}
$save( Title::newFromText( $renameAlias ), '#REDIRECT [[' . $renameOld . ']]' );
$roles = array_values( $config['types'] );
$labelParam = $config['childDisplayTitleParam'];
$nameParam = $lang === 'fr' ? 'nom' : 'name';
$block = static fn ( array $map, string $target, string $label ): string =>
	'{{' . $map['template'] . "\n|page=" . $target . "\n|" . $labelParam . '=' . $label . "\n}}";
$parentText = static fn ( array $map, string $blocks ): string =>
	'{{' . $map['parentTemplate'] . "\n|" . $map['parameter'] . "=\n" . $blocks . "\n}}";
$exact = $block( $roles[0], $renameOld, $renameOld );
$custom = $block( $roles[0], $renameOld, 'A contextual label' );
$unrelated = $block( $roles[0], $renameOther, $renameOld );
$malformed = '{{' . $roles[0]['template'] . '|' . $labelParam . '=' . $renameOld . '}}';
$save( Title::newFromText( 'WD HTTP rename debate parent' ),
	$parentText( $roles[0], implode( "\n", [ $exact, $exact, $custom, $unrelated, $malformed ] ) ) );
$save( Title::newFromText( 'WD HTTP rename alias parent' ),
	$parentText( $roles[2], $block( $roles[2], $renameAlias, $renameOld ) ) );
foreach ( [ 'WD HTTP rename deselected parent', 'WD HTTP rename stale parent' ] as $name ) {
	$save( Title::newFromText( $name ), $parentText( $roles[0], $exact ) );
}
$save( Title::newFromText( 'WD HTTP rename con parent' ),
	$parentText( $roles[1], $block( $roles[1], $renameOld, $renameOld ) ) );
$save( Title::newFromText( 'WD HTTP rename objection parent' ),
	$parentText( $roles[3], $block( $roles[3], $renameOld, $renameOld ) ) );
$save( Title::newFromText( 'WD HTTP rename mixed parent' ),
	'{{' . $roles[2]['parentTemplate'] . "\n|" . $roles[2]['parameter'] . "=\n" .
		$block( $roles[2], $renameOld, $renameOld ) . "\n|" . $roles[3]['parameter'] . "=\n" .
		$block( $roles[3], $renameOld, $renameOld ) . "\n}}" );
$save( Title::newFromText( 'WD HTTP rename custom parent' ), $parentText( $roles[0], $custom ) );
// A reviewed alias can change target before the editorial confirmation.
$retargetAlias = 'WD HTTP rename retarget alias';
$save( Title::newFromText( $retargetAlias ), '#REDIRECT [[' . $renameOld . ']]' );
$save( Title::newFromText( 'WD HTTP rename retarget parent' ),
	$parentText( $roles[0], $block( $roles[0], $retargetAlias, $renameOld ) ) );
$save( Title::newFromText( 'WD HTTP rename malformed parent' ), $parentText( $roles[0], $malformed ) );
$save( Title::newFromText( 'WD HTTP rename ordinary backlink' ), '[[' . $renameOld . ']]' );
$save( Title::newFromText( 'WD HTTP rename mobile parent' ),
	$parentText( $roles[1], $block( $roles[1], 'WD HTTP rename mobile argument', 'WD HTTP rename mobile argument' ) ) );
// Exact name fields must survive the rename and follow-up unchanged.
$successName = 'WD HTTP rename success argument';
$save( Title::newFromText( $successName ), '{{' . $template . "\n|$nameParam=$successName\n|$summary=Rename fixture\n}}" );
$successBlock = $block( $roles[0], $successName, $successName );
$successBlock = substr( $successBlock, 0, -2 ) . "|$nameParam=$successName\n}}";
$save( Title::newFromText( 'WD HTTP rename success parent' ), $parentText( $roles[0], $successBlock ) );
foreach ( [ 'WD HTTP rename own only', 'WD HTTP rename own custom' ] as $name ) {
	$value = $name === 'WD HTTP rename own custom' ? 'Customized name' : $name;
	$save( Title::newFromText( $name ), '{{' . $template . "\n|$nameParam=$value\n|$summary=Rename fixture\n}}" );
}
$faultName = 'WD HTTP rename fault argument';
$save( Title::newFromText( $faultName ), '{{' . $template . '|' . $summary . '=Rename failure fixture}}' );
$save( Title::newFromText( 'WD HTTP rename fault parent' ),
	$parentText( $roles[0], $block( $roles[0], $faultName, $faultName ) ) );
$retryName = 'WD HTTP rename retry argument';
$save( Title::newFromText( $retryName ), '{{' . $template . '|' . $summary . '=Snapshot conflict fixture}}' );
foreach ( [ 'a before', 'b transient', 'c persistent', 'd after' ] as $suffix ) {
	$save( Title::newFromText( 'WD HTTP rename retry ' . $suffix ),
		$parentText( $roles[0], $block( $roles[0], $retryName, $retryName ) ) );
}
if ( getenv( 'WD_MOVE_TITLE_BROWSER' ) === '1' ) {
	$index = \MediaWiki\Extension\Wikidebates\Bibliography\ReferenceIndex::class;
	$db = $index::database();
	$db->sourceFile( dirname( __DIR__, 2 ) . '/sql/sqlite/bibliography.sql' );
	$quote = $lang === 'fr' ? 'Citation' : 'Quote';
	$reference = $lang === 'fr' ? 'Référence bibliographique' : 'Bibliographical reference';
	$authors = $lang === 'fr' ? 'auteurs' : 'authors';
	$work = $lang === 'fr' ? 'ouvrage' : 'work';
	$publisher = $lang === 'fr' ? 'édition' : 'publisher';
	$link = $lang === 'fr' ? 'lien' : 'link';
	$passage = $lang === 'fr' ? 'citation' : 'quote';
	$rootField = $lang === 'fr' ? 'citations' : 'quotes';
	foreach ( [ 2001, 2002 ] as $year ) {
		$source = '{{' . $template . '|' . $rootField . '={{' . $quote .
			"|$authors=Ada Test, Bob Test|article=Bibliography Fixture article|$work=Bibliography Fixture journal" .
			"|$publisher=Fixture Press|date=$year|$link=https://example.test/edition-$year" . '}}}}';
		$save( Title::newFromText( "WD HTTP bibliography source $year" ), $source );
		$book = '{{' . $template . '|' . $rootField . '={{' . $quote .
			"|$authors=Ada Test, Bob Test|$work=Bibliography Fixture work" .
			"|$publisher=Fixture Press|date=$year|$link=https://example.test/book-$year" . '}}}}';
		$save( Title::newFromText( "WD HTTP bibliography book $year" ), $book );
	}
	$save( Title::newFromText( 'WD HTTP bibliography additional article' ), '{{' . $template . '|' .
		$rootField . '={{' . $quote . "|$authors=Other Author|article=Independent story|$work=Bibliography Fixture journal" .
		"|$publisher=Other Press|date=2003|$link=https://example.test/story" . '}}}}' );
	$formText = '';
	foreach ( [ $quote, $reference ] as $kind ) {
		$fields = [ $authors, 'article', $work, $publisher, 'date', $link, 'page', $passage ];
		$save( Title::makeTitleSafe( NS_TEMPLATE, $kind ), '<includeonly>' .
			implode( '', array_map( static fn ( $field ) => '{{{' . $field . '|}}}', $fields ) ) . '</includeonly>' );
		$formText .= '{{{for template|' . $kind . '|multiple|add button text=Add bibliographic item}}}' . "\n";
		foreach ( $fields as $field ) {
			$type = in_array( $field, [ $authors, 'article', $work ], true ) ? 'tokens' : 'text';
			$extra = $field === $work || $field === 'article' ? '|delimiter=;|max values=1' : '';
			$formText .= $field . ': {{{field|' . $field . '|input type=' . $type . $extra . '}}}' . "\n\n";
		}
		$formText .= "{{{end template}}}\n";
	}
	$save( Title::makeTitleSafe( PF_NS_FORM, 'WD bibliography tokens' ), $formText . '{{{standard input|save}}}' );
	foreach ( [ 'vector-2022', 'minerva' ] as $skin ) {
		$target = '{{' . $quote . "|page=42|$passage=Keep passage}}" . "\n" .
			'{{' . $quote . "|$authors=Existing author|$work=Existing work|$passage=Keep sibling}}" . "\n" .
			'{{' . $reference . '|page=17}}';
		$save( Title::newFromText( "WD HTTP bibliography editor $skin" ), $target );
	}
}
if ( getenv( 'WD_NET_SUMMARY_BROWSER' ) === '1' ) {
	require __DIR__ . '/netSummaryFixtures.php';
}
DeferredUpdates::doUpdates();
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
echo "Initialized disposable AddArgument HTTP database: $lang\n";
