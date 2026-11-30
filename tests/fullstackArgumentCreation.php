<?php

/** Isolated end-to-end FormEdit dispatch with the fork actually used by Wikidebats. */
$language = $argv[1] ?? '';
if ( !in_array( $language, [ 'fr', 'en' ], true ) ) {
	throw new RuntimeException( 'Expected fr or en' );
}
putenv( 'WD_TEST_LANGUAGE=' . $language );
putenv( 'WD_TEST_EXTENSIONS=PageFormsWikidebates' );
require __DIR__ . '/mediawikiEnvironment.php';

use MediaWiki\CommentStore\CommentStoreComment;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\RequestContext;
use MediaWiki\Deferred\DeferredUpdates;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Extension\Wikidebates\ArgumentCreation;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Request\FauxRequest;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Session\CsrfTokenSet;
use MediaWiki\Session\SessionManager;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use Wikimedia\Rdbms\IDBAccessObject;

$services = MediaWikiServices::getInstance();
check( defined( 'PF_NS_FORM' ), 'Real PageForms namespace registered' );
$factory = $services->getWikiPageFactory();
$lookup = $services->getRevisionLookup();
$config = AutoParentLink::supportedConfig( $language );
$type = array_key_first( $config['types'] );
$template = $config['argumentTemplate'];
$field = $config['orderArgument'][1];
$formName = MessageCatalog::siteNames( $language )['wk-reading-form-name'];
$user = User::newSystemUser( 'WD create argument fixture', [ 'steal' => false ] );
check( $user !== null, 'Test author exists' );
$save = static function ( Title $title, string $text ) use ( $factory, $user ): void {
	$updater = $factory->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Fixture' ) );
	check( $updater->wasSuccessful(), 'Fixture saved: ' . $title->getPrefixedText() );
};
$record = static fn( Title $title ) => $lookup->getRevisionByTitle( $title, 0, IDBAccessObject::READ_LATEST );
$flush = static function () use ( $services ): void {
	DeferredUpdates::doUpdates();
	$services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
};
$save( Title::makeTitleSafe( NS_TEMPLATE, $template ),
	'<includeonly>{{{' . $field . '|}}}</includeonly>' );
$save( Title::makeTitleSafe( NS_TEMPLATE, $config['debateTemplate'] ), '<includeonly>Debate</includeonly>' );
$save( Title::makeTitleSafe( NS_TEMPLATE, $type ), '<includeonly>{{{page|}}}</includeonly>' );

// Deliberately omit the initialization field: the production form may expose
// it as hidden or omit it, and the server must supply the same correct value.
$save( Title::makeTitleSafe( PF_NS_FORM, $formName ),
	'{{{for template|' . $template . "}}}\n{{{field|" . $field . "|input type=text}}}\n" .
	"{{{end template}}}\n{{{standard input|save}}}" );
$parent = Title::newFromText( 'WD creation parent' );
$save( $parent, '{{' . $config['debateTemplate'] . '}}' );
$flush();
$parentId = $record( $parent )->getPageId();
$session = SessionManager::singleton()->getEmptySession();
$session->setUser( $user );

$context = RequestContext::getMain();
$context->setUser( $user );
$context->setRequest( new FauxRequest( [], false, $session ) );
$context->setTitle( SpecialPage::getTitleFor( 'AddArgument' ) );
$handoffParams = static function ( string $name ) use ( $context, $parentId, $type ): array {
	$result = ArgumentCreation::handoff( $context, $parentId, $type, $name );
	same( 'form', $result['status'], 'Handoff opens a known PageForms form' );
	parse_str( parse_url( $result['url'], PHP_URL_QUERY ), $params );
	same( $name, $params['target'], 'Canonical title passed into the existing form' );
	same( $type, $params['wkaddargumentrelation'], 'Relation passed to FormEdit' );
	same( (string)$parentId, (string)$params['wkaddargumentparent'], 'Parent identity passed to FormEdit' );
	return $params;
};

// Match the real special-page dispatch path, not a mock of PageForms or its
// generated wikitext. The ordinary form reads the main request and session.
$dispatch = static function ( array $params, bool $post = false ) use ( $services, $context, $session, $user ): array {
	global $wgRequest, $wgUser, $wgTitle, $wgOut;
	$request = new FauxRequest( $params, $post, $session );
	$context->setRequest( $request );
	$context->setUser( $user );
	$title = SpecialPage::getTitleFor( 'FormEdit' );
	@$context->setTitle( $title );
	$out = new \OutputPage( $context );
	$context->setOutput( $out );
	$wgRequest = $request;
	$wgUser = $user;
	$wgTitle = $title;
	$wgOut = $out;
	$special = $services->getSpecialPageFactory()->getPage( 'FormEdit' );
	check( $special instanceof \PFFormEdit, 'The actual fork implements FormEdit' );
	$special->setContext( $context );
	$special->run( null );
	return [ 'html' => $out->getHTML(), 'redirect' => $out->getRedirect() ];
};
$postParams = static function ( array $params ) use ( $context, $template, $field ): array {
	$params[$template] = [ $field => 'Entered argument text' ];
	$params['wpSave'] = '1';
	$params['wpEditToken'] = ( new CsrfTokenSet( $context->getRequest() ) )->getToken()->toString();
	$params['wpStarttime'] = wfTimestampNow();
	$params['wpEdittime'] = '';
	$params['editRevId'] = '0';
	$params['wpUltimateParam'] = '1';
	return $params;
};

$child = Title::newFromText( 'WD newly created argument' );
$params = $handoffParams( $child->getText() );
$form = $dispatch( $params );
check( str_contains( $form['html'], 'id="pfForm"' ) || str_contains( $form['html'], "id='pfForm'" ),
	'The existing form was rendered' );
check( str_contains( $form['html'], 'wkaddargumentparent' ), 'Creation context survives the form POST' );
check( $record( $child ) === null, 'Opening the form cannot create the child' );
$submitted = $postParams( $params );
$result = $dispatch( $submitted, true );
$flush();
$childRev = $record( $child );
check( $childRev !== null, 'PageForms saved the new argument: ' . substr( strip_tags( $result['html'] ), 0, 1000 ) );
$childText = $childRev->getContent( SlotRecord::MAIN )->getText();
check( str_contains( $childText, 'Entered argument text' ), 'Form content remains intact' );
same( $childText, AutoParentLink::initialiseNewArgument( $childText, $parentId, $type, $config ),
	'The saved child has its exact initialization context' );
$parentText = $record( $parent )->getContent( SlotRecord::MAIN )->getText();
same( 'already-linked', AutoParentLink::planLink( $parentText, $child->getText(), $type, $config )['status'],
	'The actual PageSaveComplete hook linked the new child' );

// Simulate a creation between displaying the form and submitting it.
$race = Title::newFromText( 'WD concurrent argument' );
$raceParams = $handoffParams( $race->getText() );
$dispatch( $raceParams );
$racePost = $postParams( $raceParams );
$save( $race, '{{' . $template . '|' . $field . '=Another contributor}}' );
$flush();
$raceId = $record( $race )->getId();
$parentRevision = $record( $parent )->getId();
$raceResponse = $dispatch( $racePost, true );
$flush();
same( $raceId, $record( $race )->getId(), 'Stale creation cannot overwrite the existing argument' );
same( $parentRevision, $record( $parent )->getId(), 'A refused creation cannot change the parent' );
check( !str_contains( $raceResponse['html'], 'id="pfForm"' ) &&
	!str_contains( $raceResponse['html'], "id='pfForm'" ), 'A stale creation never opens an editing form' );

// The marker must be limited to this flow. Normal PageForms navigation still works.
$ordinary = $dispatch( [ 'form' => $params['form'], 'target' => $race->getText() ] );
check( str_contains( $ordinary['html'], 'id="pfForm"' ) || str_contains( $ordinary['html'], "id='pfForm'" ),
	'Ordinary editing is not intercepted' );
check( !str_contains( $ordinary['html'], 'name="wkaddargumentparent"' ), 'Creation-only hooks have been removed' );
echo "OK: real PageForms creation handoff and concurrent title protection ($language)\n";
