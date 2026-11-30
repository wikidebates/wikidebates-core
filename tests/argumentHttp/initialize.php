<?php

require __DIR__ . '/bootstrap.php';
if ( PHP_SAPI !== 'cli' || file_exists( $wdArgumentLab . '/wd_argument_http.sqlite' ) ) {
	throw new RuntimeException( 'Refusing to initialize an existing database or non-CLI request' );
}
$db = new PDO( 'sqlite:' . $wdArgumentLab . '/wd_argument_http.sqlite' );
$db->exec( file_get_contents( $wdArgumentInstall . '/maintenance/sqlite/tables-generated.sql' ) );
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

$services = MediaWikiServices::getInstance();
$lang = $services->getContentLanguage()->getCode();
$config = AutoParentLink::supportedConfig( $lang );
$users = [];
foreach ( [ 'ArgumentHttpEditor', 'ArgumentHttpOtherEditor' ] as $name ) {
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
$save( Title::makeTitleSafe( NS_TEMPLATE, $template ),
	'<includeonly>{{{' . $summary . '|}}}[[Category:Arguments]]</includeonly>' );
$save( Title::makeTitleSafe( NS_TEMPLATE, $debate ), '<includeonly>Debate</includeonly>' );
foreach ( array_keys( $config['types'] ) as $role ) {
	$save( Title::makeTitleSafe( NS_TEMPLATE, $role ), '<includeonly>{{{page|}}}</includeonly>' );
}
$save( Title::makeTitleSafe( PF_NS_FORM, $form ),
	'{{{for template|' . $template . "}}}\n{{{field|" . $initialization . "|hidden}}}\n" .
	"{{{field|" . $summary . "|input type=textarea}}}\n{{{end template}}}\n" .
	"{{{standard input|preview}}}\n{{{standard input|save}}}" );
$save( Title::newFromText( 'WD HTTP parent debate' ), '{{' . $debate . '}}' );
$save( Title::newFromText( 'WD HTTP existing argument' ), '{{' . $template . '|' . $summary . '=Existing content}}' );
$save( Title::newFromText( 'WD HTTP alias' ), '#REDIRECT [[WD HTTP existing argument]]' );
$save( Title::newFromText( 'WD HTTP ordinary page' ), 'Not an argument.' );
DeferredUpdates::doUpdates();
$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
echo "Initialized disposable AddArgument HTTP database: $lang\n";
