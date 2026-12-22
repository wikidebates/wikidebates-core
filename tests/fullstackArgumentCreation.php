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
use MediaWiki\Extension\Wikidebates\ArgumentEntryPoint;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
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

// Escaped table openers occur in real FR argument summaries. Compare the
// narrow byte-preserving scanner to MediaWiki's own preprocessor, not to
// a second implementation of brace matching.
( static function () use ( $services, $config, $language ): void {
	$table = "{{{!}} class=\"wikitable\"\n! Heading\n{{!}}-\n{{!}} Cell\n{{!}}}\n";
	$parser = $services->getParserFactory()->create();
	$parser->parse( 'Fixture', Title::newFromText( 'WD escaped table fixture' ), ParserOptions::newFromAnon() );
	$preprocessor = $parser->getPreprocessor();
	foreach ( [ [ $table, 4, 0 ], [ '{{{!}}}', 0, 1 ] ] as [ $value, $templates, $arguments ] ) {
		$source = '{{Argument|summary=' . $value . '|objections={{Objection|page=Child}}}}';
		$roots = $preprocessor->preprocessToObj( $source )->getChildrenOfType( 'template' );
		same( 1, $roots->getLength(), 'Native preprocessor recognizes one outer template' );
		$parts = $roots->item( 0 )->getChildrenOfType( 'part' );
		same( 2, $parts->getLength(), 'Native preprocessor keeps the relation outside the summary' );
		$node = $parts->item( 0 )->splitArg()['value'];
		same( $templates, $node->getChildrenOfType( 'template' )->getLength(), 'Native nested templates' );
		same( $arguments, $node->getChildrenOfType( 'tplarg' )->getLength(), 'Native triple-brace parameters' );
	}
	foreach ( $config['types'] as $role => $map ) {
		$field = $map['order'] === 'debate' ? 'introduction' : ( $language === 'fr' ? 'résumé' : 'summary' );
		$child = '{{' . $map['template'] . '|page=Child}}';
		$relation = $map['parameter'] . '=' . $child . "\n";
		foreach ( [ $table, '{{{!}}}', '{{{value|fallback}}}', '<!-- {{{!}} -->' . $table,
			'<nowiki>{{{!}}</nowiki>', '{{Wrapper|value=' . $table . '}}',
			'{{{value|' . $table . '}}}', "{{{!}} class{{=}}wikitable\n{{!}}}\n" ] as $value ) {
			$prefix = '{{' . $map['parentTemplate'] . "\n";
			$summary = $field . '=' . $value . "\n";
			$source = $prefix . '|' . $summary . '|' . $relation . '}}';
			$expected = [ 'start' => 0, 'end' => strlen( $source ),
				'parts' => [ $prefix, $summary, $relation ], 'name' => $map['parentTemplate'] ];
			foreach ( [ false, true ] as $fast ) {
				same( $expected, TemplateSyntax::parse( $source, $fast ), 'Exact table/parameter boundaries: ' . $role );
			}
			same( strlen( $field ), TemplateSyntax::equalsOffset( $summary ), 'Named parameter remains literal' );
			same( [ 'Child' ], AutoParentLink::relationTargets( $source, $role, $config ), 'Obtain actual child: ' . $role );
			$plan = AutoParentLink::planLink( $source, 'Another child', $role, $config );
			same( 'insert', $plan['status'], 'Plan attachment after table' );
			$block = '{{' . $map['template'] . "\n|page=Another child\n}}";
			same( $prefix . '|' . $summary . '|' . $map['parameter'] . '=' . $child . "\n" . $block . "\n}}",
				$plan['text'], 'Only the relation list changes, preserving the table byte for byte' );
		}
		$invalid = '{{' . $map['parentTemplate'] . '|' . $map['parameter'] . '=' .
			'{{' . $map['template'] . '|page={{{!}}}}}}}';
		same( null, AutoParentLink::relationTargets( $invalid, $role, $config ), 'Dynamic targets remain refused' );
		foreach ( [ '{{{{!}}', '{{{unclosed}}', '{{Wrapper|value=unfinished', '{{{value|unfinished}}' ] as $bad ) {
			$source = '{{' . $map['parentTemplate'] . '|' . $field . '=' . $bad . '|' . $relation . '}}';
			foreach ( [ false, true ] as $fast ) {
				same( null, TemplateSyntax::parse( $source, $fast ), 'Other ambiguous braces remain refused' );
			}
		}
	}
	same( null, TemplateSyntax::literalTemplates( $table ), 'A table is not a literal relation list' );
	echo "OK: escaped table opener, native preprocessor parity and byte-preserving relation edits\n";
} )();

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
$oldForm = MessageCatalog::json( 'resources/wiki-names.json' )['rendering']['Debate.forms.new_arg_title'][$language];
foreach ( array_keys( $config['types'] ) as $role ) {
	// Real PHP URL decoding reproduces the spaces-to-underscores conversion
	// on every old renderer URL, including cached HTML.
	parse_str( http_build_query( [ $oldForm . '[ID]' => $parentId, $oldForm . '[type]' => $role, '_run' => '1' ] ), $legacy );
	same( [ 'parent' => $parentId, 'relation' => $role ],
		ArgumentEntryPoint::legacyContext( $language, str_replace( ' ', '_', $oldForm ), $legacy ),
		'Legacy button context is routed: ' . $role );
	same( null, ArgumentEntryPoint::legacyContext( $language, 'Unrelated query', $legacy ),
		'Other query forms are not routed' );
	$flat = [ $oldForm . '[ID]' => (string)$parentId, $oldForm . '[type]' => $role, '_run' => '1' ];
	same( [ 'parent' => $parentId, 'relation' => $role ],
		ArgumentEntryPoint::renderedContext( $language, $oldForm, $flat ), 'Renderer direct route: ' . $role );
	same( null, ArgumentEntryPoint::renderedContext( $language, $oldForm, $flat + [ 'extra' => '1' ] ),
		'Unrecognized renderer query is not routed' );
	same( null, ArgumentEntryPoint::renderedContext( 'de', $oldForm, $flat ),
		'Unsupported language retains its previous route' );
	$invalid = $legacy;
	$invalid[str_replace( ' ', '_', $oldForm )]['ID'] = '0';
	same( null, ArgumentEntryPoint::legacyContext( $language, $oldForm, $invalid ), 'Invalid parent ID is not routed' );
}
// Check the actual HTML from both native renderers on existing parents.
// In particular, these checks must not pass merely because the old URL is
// still handled by the legacy redirect.
$argumentParent = Title::newFromText( 'WD direct link argument parent' );
$save( $argumentParent, '{{' . $template . '}}' );
$flush();
foreach ( [ [ $parent, 'debate', array_slice( array_keys( $config['types'] ), 0, 2 ) ],
	[ $argumentParent, 'argument', array_slice( array_keys( $config['types'] ), 2, 2 ) ] ] as [ $subject, $kind, $expectedRoles ] ) {
	$parser = $services->getParserFactory()->create();
	$source = '{{#' . $kind . ':render|lang=' . $language . '|creation-date=2020-01-01}}';
	$html = $parser->parse( $source, $subject, ParserOptions::newFromAnon(), true, true,
		$record( $subject )->getId() )->getText();
	$matches = [];
	preg_match_all( '/\bdata-href="([^"]+)"/', $html, $matches );
	$actual = [];
	foreach ( $matches[1] as $encoded ) {
		$url = html_entity_decode( $encoded, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$params = [];
		parse_str( (string)parse_url( $url, PHP_URL_QUERY ), $params );
		if ( !isset( $params['parent'], $params['relation'] ) ) {
			continue;
		}
		$expectedUrl = SpecialPage::getTitleFor( 'AddArgument' )->getLocalURL( [
			'parent' => $record( $subject )->getPageId(), 'relation' => $params['relation'],
		] );
		$expectedParams = [];
		parse_str( (string)parse_url( $expectedUrl, PHP_URL_QUERY ), $expectedParams );
		ksort( $params );
		ksort( $expectedParams );
		same( $expectedParams, $params, 'Direct URL points at the native special page and actual parent' );
		same( parse_url( $expectedUrl, PHP_URL_PATH ), parse_url( $url, PHP_URL_PATH ), 'Direct URL path' );
		$actual[] = $params['relation'];
	}
	sort( $actual );
	sort( $expectedRoles );
	same( $expectedRoles, $actual, 'Both relation buttons use the native direct route: ' . $kind . '/' . $language );
}
$session = SessionManager::singleton()->getEmptySession();
$session->setUser( $user );

$context = RequestContext::getMain();
$context->setUser( $user );
$context->setRequest( new FauxRequest( [], false, $session ) );
$context->setTitle( SpecialPage::getTitleFor( 'AddArgument' ) );
$legacyRequest = new FauxRequest( [
	str_replace( ' ', '_', $oldForm ) => [ 'type' => $type, 'ID' => (string)$parentId ],
	'_run' => '1',
], false, $session );
$context->setRequest( $legacyRequest );
$legacyPage = $services->getSpecialPageFactory()->getPage( 'RunQuery' );
$legacyPage->setContext( $context );
$legacyPage->run( str_replace( ' ', '_', $oldForm ) );
$redirect = $context->getOutput()->getRedirect();
check( is_string( $redirect ) && $redirect !== '', 'Real RunQuery dispatch routes old buttons to the new page' );
parse_str( parse_url( $redirect, PHP_URL_QUERY ), $legacyDestination );
same( (string)$parentId, $legacyDestination['parent'], 'Redirect carries the parent' );
same( $type, $legacyDestination['relation'], 'Redirect carries the relationship' );
same( SpecialPage::getTitleFor( 'AddArgument' )->getLocalURL( [ 'parent' => $parentId, 'relation' => $type ] ),
	$redirect, 'Redirect uses the new canonical special page' );
$context->setRequest( new FauxRequest( [], false, $session ) );
$context->setOutput( new \OutputPage( $context ) );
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
$dispatch = static function ( array $params, bool $post = false, string $pageName = 'FormEdit' ) use ( $services, $context, $session, $user ): array {
	global $wgRequest, $wgUser, $wgTitle, $wgOut;
	$request = new FauxRequest( $params, $post, $session );
	$context->setRequest( $request );
	$context->setUser( $user );
	$title = SpecialPage::getTitleFor( $pageName );
	@$context->setTitle( $title );
	$out = new \OutputPage( $context );
	$context->setOutput( $out );
	$wgRequest = $request;
	$wgUser = $user;
	$wgTitle = $title;
	$wgOut = $out;
	$special = $services->getSpecialPageFactory()->getPage( $pageName );
	check( $pageName !== 'FormEdit' || $special instanceof \PFFormEdit, 'The actual fork implements FormEdit' );
	check( $special instanceof SpecialPage, 'Real special page dispatch' );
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

// Production FR/EN forms expose the initialization field as hidden and
// include the summary and other fields. Exercise the hidden-field variant
// as well as the omitted-field case above without copying wiki-owned forms.
$init = $config['initializationParam'];
$summaryField = $language === 'fr' ? 'résumé' : 'summary';
$save( Title::makeTitleSafe( PF_NS_FORM, $formName ),
	'{{{for template|' . $template . "}}}\n{{{field|" . $init . "|hidden}}}\n" .
	"{{{field|" . $field . "|hidden}}}\n{{{field|" . $summaryField . "|input type=textarea}}}\n" .
	"{{{end template}}}\n{{{standard input|save}}}" );
$flush();
$hiddenChild = Title::newFromText( 'WD initialized hidden field' );
$hiddenParams = $handoffParams( $hiddenChild->getText() );
$hiddenForm = $dispatch( $hiddenParams );
check( str_contains( $hiddenForm['html'], $type . '@' . $parentId ), 'Real hidden field is prefilled' );
$hiddenPost = $postParams( $hiddenParams );
$hiddenPost[$template][$summaryField] = 'Representative summary';
$hiddenResponse = $dispatch( $hiddenPost, true );
$flush();
$hiddenRev = $record( $hiddenChild );
check( $hiddenRev !== null, 'Hidden-field form saves the new page: ' .
	substr( strip_tags( $hiddenResponse['html'] ), 0, 1000 ) );
$hiddenText = $hiddenRev->getContent( SlotRecord::MAIN )->getText();
check( str_contains( $hiddenText, 'Representative summary' ), 'Summary survives creation' );
same( $hiddenText, AutoParentLink::initialiseNewArgument( $hiddenText, $parentId, $type, $config ),
	'Hidden initialization is preserved exactly' );

// The marker must be limited to this flow. Normal PageForms navigation still works.
$ordinary = $dispatch( [ 'form' => $params['form'], 'target' => $race->getText() ] );
check( str_contains( $ordinary['html'], 'id="pfForm"' ) || str_contains( $ordinary['html'], "id='pfForm'" ),
	'Ordinary editing is not intercepted' );
check( !str_contains( $ordinary['html'], 'name="wkaddargumentparent"' ), 'Creation-only hooks have been removed' );
// Exercise the actual unified special page with a registered session, no JS,
// and an existing argument that has never been linked to this parent.
$existing = Title::newFromText( 'WD reusable argument' );
$save( $existing, '{{' . $template . '|' . $field . '=Reusable content}}' );
$flush();
$existingRev = $record( $existing );
$selection = $existingRev->getPageId() . ':' . $existingRev->getId();
$parentBefore = $record( $parent )->getId();
$searchParams = [ 'parent' => (string)$parentId, 'relation' => $type, 'q' => $existing->getText() ];
$page = $dispatch( $searchParams + [ 'intent' => 'create' ], false, 'AddArgument' );
same( '', $page['redirect'], 'An exact occupied title never redirects to FormEdit' );
$dom = new \DOMDocument();
@$dom->loadHTML( $page['html'] );
$xpath = new \DOMXPath( $dom );
same( 1, $xpath->query( '//template[@id="wk-addargument-candidate-button"]//button[@type="button"][not(@name)][not(@form)]' )->length,
	'The native candidate template does not submit or identify a child' );
$buttons = $xpath->query( '//button[@name="child"]' );
same( 1, $buttons->length, 'Exact title offers one existing-argument action' );
same( $selection, $buttons->item( 0 )->getAttribute( 'value' ), 'Form binds the child identity and revision' );
same( 'wk-addargument-attach', $buttons->item( 0 )->getAttribute( 'form' ), 'The button targets the POST attachment form' );
same( 1, $xpath->query( '//*[@id="wk-addargument-form"]//button[not(@form)]' )->length,
	'The title form has only one native submit button' );
check( !$xpath->query( '//button[@id="wk-addargument-create"]' )->item( 0 )->hasAttribute( 'disabled' ),
	'Without JavaScript the contributor can still correct the title and continue' );
$reviewed = $dispatch( $searchParams + [ 'intent' => 'create', 'reviewed' => $existing->getText() ], false, 'AddArgument' );
same( '', $reviewed['redirect'], 'A reviewed marker cannot bypass the fresh exact-title check' );
$token = $xpath->query( '//form[@id="wk-addargument-attach"]//input[@name="wpEditToken"]' )->item( 0 )->getAttribute( 'value' );
same( $parentBefore, $record( $parent )->getId(), 'Viewing search results cannot edit the parent' );
$posted = $searchParams + [ 'intent' => 'attach', 'child' => $selection, 'wpEditToken' => $token ];
$invalid = $posted;
$invalid['wpEditToken'] = 'invalid';
$dispatch( $invalid, true, 'AddArgument' );
$flush();
same( $parentBefore, $record( $parent )->getId(), 'Invalid POST through the special page leaves the parent untouched' );
$saved = $dispatch( $posted, true, 'AddArgument' );
$flush();
same( $parent->getLocalURL(), $saved['redirect'], 'Successful attachment returns to the parent' );
same( $existingRev->getId(), $record( $existing )->getId(), 'Existing child revision stays unchanged' );
$after = $record( $parent );
same( 'already-linked', AutoParentLink::planLink( $after->getContent( SlotRecord::MAIN )->getText(),
	$existing->getText(), $type, $config )['status'], 'The special page linked the existing child' );
$dispatch( $posted, true, 'AddArgument' );
$flush();
same( $after->getId(), $record( $parent )->getId(), 'Repeated special-page POST is idempotent' );

echo "OK: real PageForms creation, concurrent title protection and unified special-page dispatch ($language)\n";

// The global guard is tested with the real resolver and with a genuine
// PageForms save of an embedded argument relation, not a JS-only check.
$graphRole = array_keys( $config['types'] )[2];
$graphOtherRole = array_keys( $config['types'] )[3];
$graphParam = $config['types'][$graphRole]['parameter'];
$graphOtherParam = $config['types'][$graphOtherRole]['parameter'];
$graphField = static fn( string $role, string $target ): string =>
	'|' . $config['types'][$role]['parameter'] . '={{' . $config['types'][$role]['template'] . '|page=' . $target . '}}';
$graphText = static fn( string $fields = '' ): string => '{{' . $template . $fields . '}}';
$graphA = Title::newFromText( 'WD cycle guard A' );
$graphB = Title::newFromText( 'WD cycle guard B' );
$graphC = Title::newFromText( 'WD cycle guard C' );
$graphAlias = Title::newFromText( 'WD cycle guard alias' );
$graphNew = Title::newFromText( 'WD cycle guard missing subject' );
$graphMissingAlias = Title::newFromText( 'WD cycle guard missing alias' );
$graphToMissing = Title::newFromText( 'WD cycle guard reaches missing subject' );
$graphLeaf = Title::newFromText( 'WD cycle guard leaf' );
$graphDynamic = Title::newFromText( 'WD cycle guard dynamic' );
$save( $graphA, $graphText( '|' . $graphParam . '=' ) );
$save( $graphB, $graphText( $graphField( $graphOtherRole, $graphA->getText() ) ) );
$save( $graphC, $graphText( $graphField( $graphRole, $graphB->getText() ) ) );
$save( $graphAlias, '#REDIRECT [[' . $graphA->getText() . ']]' );
$save( $graphMissingAlias, '#REDIRECT [[' . $graphNew->getText() . ']]' );
$save( $graphToMissing, $graphText( $graphField( $graphRole, $graphMissingAlias->getText() ) ) );
$save( $graphLeaf, $graphText() );
$save( $graphDynamic, $graphText( '|' . $graphParam . '={{Unknown wrapper|page=WD cycle guard A}}' ) );
$flush();
$validateGraph = static fn( Title $subject, ?string $before, string $after ): string =>
	\MediaWiki\Extension\Wikidebates\ArgumentCycleGuard::validate( $context, $subject, $before, $after, $config );
$blankGraph = $graphText();
same( 'cycle', $validateGraph( $graphA, $blankGraph,
	$graphText( $graphField( $graphRole, $graphA->getText() ) ) ), 'Direct self edge rejected' );
same( 'cycle', $validateGraph( $graphA, $blankGraph,
	$graphText( $graphField( $graphOtherRole, $graphAlias->getText() ) ) ), 'Redirect self edge rejected' );
same( 'cycle', $validateGraph( $graphA, $blankGraph,
	$graphText( $graphField( $graphRole, $graphC->getText() ) ) ), 'Indirect mixed-role cycle rejected' );
same( 'cycle', $validateGraph( $graphNew, null,
	$graphText( $graphField( $graphOtherRole, $graphToMissing->getText() ) ) ), 'Creating a missing target via an alias cannot close a cycle' );
same( 'cycle', $validateGraph( $graphNew, null,
	$graphText( $graphField( $graphRole, $graphNew->getText() ) ) ), 'New page cannot point to itself' );
same( 'ok', $validateGraph( $graphA, $blankGraph,
	$graphText( $graphField( $graphRole, $graphLeaf->getText() ) ) ), 'Safe leaf edge accepted' );
same( 'ok', $validateGraph( $graphA, $blankGraph,
	$graphText( $graphField( $graphRole, 'WD cycle guard absent leaf' ) ) ), 'Missing unrelated leaf accepted' );
same( 'unverified', $validateGraph( $graphA, $blankGraph,
	$graphText( $graphField( $graphRole, $graphDynamic->getText() ) ) ), 'Unknown descendant list is refused' );
same( 'unverified', $validateGraph( $graphA, $blankGraph, $graphText( '|' . $graphParam . '={{Unknown}}' ) ),
	'Unknown proposed list is refused' );
same( 'ok', $validateGraph( $graphC,
	$graphText( $graphField( $graphRole, $graphAlias->getText() ) ),
	$graphText( $graphField( $graphOtherRole, $graphA->getText() ) ) ), 'Canonicalization and role change preserve an edge' );
same( 'ok', $validateGraph( $graphA, $graphText( $graphField( $graphRole, $graphC->getText() ) ),
	$blankGraph ), 'Removing a problematic edge is always allowed' );
$largeList = '';
for ( $i = 0; $i < 251; $i++ ) {
	$largeList .= '{{' . $graphRole . '|page=WD cycle guard absent ' . $i . '}}';
}
$largeGraph = '|' . $graphParam . '=' . $largeList;
same( 'ok', $validateGraph( $graphA, $graphText( $largeGraph ),
	$graphText( $largeGraph . '|' . $summaryField . '=Editorial change' ) ),
	'An unchanged large graph does not consume the traversal budget' );
same( 'ok', $validateGraph( $graphA, $blankGraph, $graphText( $largeGraph ) ),
	'251 distinct titles no longer exhaust the ordinary edit budget' );

// Test the actual new boundary, rather than removing the fail-closed check.
same( [ 2000, 12000 ], \MediaWiki\Extension\Wikidebates\ArgumentCycleGuard::limits(),
	'Default ordinary and redirect cycle proof budgets are shared' );
$limitList = $largeList;
for ( $i = 251; $i < 2000; $i++ ) {
	$limitList .= '{{' . $graphRole . '|page=WD cycle guard absent ' . $i . '}}';
}
$limitGraph = '|' . $graphParam . '=' . $limitList;
same( 'ok', $validateGraph( $graphA, $blankGraph, $graphText( $limitGraph ) ),
	'Exactly 2000 distinct missing targets remain within the title budget' );
$overLimitGraph = $limitGraph . '{{' . $graphRole . '|page=WD cycle guard absent 2000}}';
same( 'budget', $validateGraph( $graphA, $blankGraph, $graphText( $overLimitGraph ) ),
	'2001 distinct titles fail closed with a distinct budget result' );
same( 'ok', $validateGraph( $graphA, $graphText( $overLimitGraph ),
	$graphText( $overLimitGraph . '|' . $summaryField . '=Editorial change' ) ),
	'Unchanged relations above the new title budget do not block editorial edits' );

// Redirects and ordinary relation edits share the larger live proof budget.
// Check a real wide argument and a cycle beyond the former 250-title limit.
$graphWide = Title::newFromText( 'WD cycle guard wide redirect destination' );
$graphWideSource = Title::newFromText( 'WD cycle guard wide redirect source' );
$save( $graphWide, $graphText( $largeGraph ) );
$save( $graphWideSource, $blankGraph );
$flush();
$wideRedirect = ( $language === 'fr' ? '#REDIRECTION' : '#REDIRECT' ) .
	' [[' . $graphWide->getText() . ']]';
$wideProof = [];
same( 'ok', \MediaWiki\Extension\Wikidebates\ArgumentCycleGuard::validate(
	$context, $graphWideSource, $blankGraph, $wideRedirect, $config, $wideProof
), 'Safe redirect with over 250 distinct titles is accepted' );
check( count( $wideProof ) > 250, 'Wide redirect retains the full revision and missing-name witness' );
$wideAlias = Title::newFromText( 'WD cycle guard wide redirect alias' );
$save( $wideAlias, '#REDIRECT [[' . $graphWideSource->getText() . ']]' );
$save( $graphWide, $graphText( $largeGraph . '{{' . $config['types'][$graphRole]['template'] .
	'|page=' . $wideAlias->getText() . '}}' ) );
$flush();
same( 'cycle', $validateGraph( $graphWideSource, $blankGraph, $wideRedirect ),
	'Redirect into a wide graph still rejects a cycle through an alias after the old budget' );

// Check the actual primary-database observation contract, including the
// existence of a formerly missing terminal and retargeted intermediate aliases.
$matchObservations = new \ReflectionMethod(
	\MediaWiki\Extension\Wikidebates\ArgumentCycleGuard::class, 'observationsMatch'
);
$identityOf = static function ( Title $title ) use ( $record ): array {
	$rev = $record( $title );
	return [ 'id' => (int)$rev->getPageId(), 'revision' => (int)$rev->getId() ];
};
$missingIdentityTitle = Title::newFromText( 'WD cycle guard observed missing terminal' );
$observed = [
	't:' . $graphA->getDBkey() => $identityOf( $graphA ),
	't:' . $graphAlias->getDBkey() => $identityOf( $graphAlias ),
	't:' . $missingIdentityTitle->getDBkey() => null,
];
same( true, $matchObservations->invoke( null, $observed ), 'Unchanged revisions and absent terminal match the primary' );
$save( $graphAlias, '#REDIRECT [[' . $graphLeaf->getText() . ']]' );
$flush();
same( false, $matchObservations->invoke( null, $observed ), 'Retargeted intermediate alias invalidates a verified traversal' );
$observed['t:' . $graphAlias->getDBkey()] = $identityOf( $graphAlias );
same( true, $matchObservations->invoke( null, $observed ), 'Fresh alias identity matches again' );
$save( $missingIdentityTitle, $graphText() );
$flush();
same( false, $matchObservations->invoke( null, $observed ), 'Newly created missing terminal invalidates traversal' );
$observed['t:' . $missingIdentityTitle->getDBkey()] = $identityOf( $missingIdentityTitle );
$save( $graphA, $graphText( '|' . $summaryField . '=A new revision' ) );
$flush();
same( false, $matchObservations->invoke( null, $observed ), 'New source revision invalidates traversal' );
$observed['t:' . $graphA->getDBkey()] = $identityOf( $graphA );
same( true, $matchObservations->invoke( null, $observed ), 'Fresh identities match the primary' );

// Carry the exact read proof through the actual PageUpdater hook. A stale
// descendant or post-PST target set must not write a revision even though
// the earlier reachability check succeeded.
$proofSource = $record( $graphA );
$proofText = $graphText( $graphField( $graphRole, $graphLeaf->getText() ) );
$proof = [];
same( 'ok', \MediaWiki\Extension\Wikidebates\ArgumentCycleGuard::validate(
	$context, $graphA, $proofSource->getContent( SlotRecord::MAIN )->getText(), $proofText, $config, $proof
), 'Safe graph yields a read proof' );
check( \MediaWiki\Extension\Wikidebates\ArgumentCycleGuard::stage(
	$graphA, $proofSource, $proofText, $config, $proof
), 'Proof bound to the exact source revision and proposed targets' );
$save( $graphLeaf, $graphText( $graphField( $graphOtherRole, $graphA->getText() ) ) );
$flush();
$tryProofSave = static function ( Title $title, string $text ) use ( $factory, $user ): bool {
	$updater = $factory->newFromTitle( $title )->newPageUpdater( $user );
	$updater->setContent( SlotRecord::MAIN, new WikitextContent( $text ) );
	$updater->saveRevision( CommentStoreComment::newUnsavedComment( 'Graph proof fixture' ) );
	return $updater->wasSuccessful();
};
check( !$tryProofSave( $graphA, $proofText ), 'Late native save rejects a descendant changed after verification' );
$flush();
same( $proofSource->getId(), $record( $graphA )->getId(), 'Rejected stale proof cannot create a revision' );
$save( $graphLeaf, $graphText() );
$flush();
$proof = [];
same( 'ok', \MediaWiki\Extension\Wikidebates\ArgumentCycleGuard::validate(
	$context, $graphA, $proofSource->getContent( SlotRecord::MAIN )->getText(), $proofText, $config, $proof
), 'Fresh safe proof after repair' );
check( \MediaWiki\Extension\Wikidebates\ArgumentCycleGuard::stage(
	$graphA, $proofSource, $proofText, $config, $proof
), 'Stage fresh proof' );
check( !$tryProofSave( $graphA, $graphText( $graphField( $graphRole, $graphC->getText() ) ) ),
	'Actual native content cannot substitute a different target after validation' );
$flush();
same( $proofSource->getId(), $record( $graphA )->getId(), 'Different post-validation relation does not change the source' );
check( \MediaWiki\Extension\Wikidebates\ArgumentCycleGuard::stage(
	$graphA, $proofSource, $proofText, $config, $proof
), 'Stage the exact unchanged proof' );
check( $tryProofSave( $graphA, $proofText ), 'Exact verified graph can be saved through PageUpdater' );
$flush();
same( [ $graphLeaf->getText() ], AutoParentLink::relationTargets(
	$record( $graphA )->getContent( SlotRecord::MAIN )->getText(), $graphRole, $config
), 'Final save persists only the verified target' );

// Use a separate fixture form with a real nested multiple-template relation.
$graphForm = 'WD argument relation form';
$save( Title::makeTitleSafe( NS_TEMPLATE, $template ),
	'<includeonly>{{{' . $graphParam . '|}}}</includeonly>' );
$save( Title::makeTitleSafe( NS_TEMPLATE, $graphRole ), '<includeonly>{{{page|}}}</includeonly>' );
$save( Title::makeTitleSafe( PF_NS_FORM, $graphForm ),
	"Relation fixture\n{{{for template|" . $template . "}}}\n" .
	'<div>{{{field|' . $graphParam . "|holds template}}}</div>\n{{{end template}}}\n" .
	'{{{for template|' . $graphRole . '|multiple|embed in field=' . $template . '[' . $graphParam . "]}}}\n" .
	"<div>{{{field|page|input type=text}}}</div>\n{{{end template}}}\n{{{standard input|save}}}" );
$graphFormSubject = Title::newFromText( 'WD cycle guard form subject' );
$graphFormChild = Title::newFromText( 'WD cycle guard form child' );
$save( $graphFormSubject, $graphText( $graphField( $graphRole, $graphLeaf->getText() ) ) );
$save( $graphFormChild, $graphText( $graphField( $graphOtherRole, $graphFormSubject->getText() ) ) );
$flush();
$graphFormParams = [ 'form' => $graphForm, 'target' => $graphFormSubject->getText() ];
$graphFormGet = $dispatch( $graphFormParams );
$graphDom = new \DOMDocument();
@$graphDom->loadHTML( '<?xml encoding="UTF-8">' . $graphFormGet['html'] );
$graphXpath = new \DOMXPath( $graphDom );
$graphInput = null;
foreach ( $graphXpath->query( '//form[@id="pfForm"]//textarea[@name] | //form[@id="pfForm"]//input[@name]' ) as $node ) {
	if ( preg_match( '/^' . preg_quote( $graphRole, '/' ) . '\[([0-9]+a)\]\[page\]$/u', $node->getAttribute( 'name' ), $m ) ) {
		$graphInput = $m[1];
		break;
	}
}
check( $graphInput !== null, 'Real nested relation field was rendered' );
$graphBefore = $record( $graphFormSubject );
$graphPost = $graphFormParams + [
	$graphRole => [ $graphInput => [ 'page' => $graphFormChild->getText() ] ],
	'wpSave' => '1',
	'wpEditToken' => ( new CsrfTokenSet( $context->getRequest() ) )->getToken()->toString(),
	'wpStarttime' => wfTimestampNow(),
	'wpEdittime' => $graphBefore->getTimestamp(),
	'editRevId' => (string)$graphBefore->getId(),
	'wpUltimateParam' => '1',
];
$graphRejected = $dispatch( $graphPost, true );
$flush();
same( $graphBefore->getId(), $record( $graphFormSubject )->getId(), 'Cyclic PageForms POST cannot write a revision' );
check( str_contains( html_entity_decode( strip_tags( $graphRejected['html'] ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ),
	wfMessage( 'wikidebates-argument-relation-cycle' )->text() ), 'PageForms shows the actual localized cycle error' );
$graphFormGet = $dispatch( $graphFormParams );
$graphPost[$graphRole][$graphInput]['page'] = 'WD cycle guard legitimate missing leaf';
$graphPost['wpEditToken'] = ( new CsrfTokenSet( $context->getRequest() ) )->getToken()->toString();
$graphAccepted = $dispatch( $graphPost, true );
$flush();
$graphAfter = $record( $graphFormSubject );
check( $graphAfter->getId() !== $graphBefore->getId(), 'Non-circular PageForms POST is saved: ' .
	substr( strip_tags( $graphAccepted['html'] ), 0, 1000 ) );
same( [ 'WD cycle guard legitimate missing leaf' ], AutoParentLink::relationTargets(
	$graphAfter->getContent( SlotRecord::MAIN )->getText(), $graphRole, $config ), 'Actual form saved the expected safe edge' );

// The low-level auto-parent save must also refuse a cycle, even if a new
// child is created through a maintenance writer that bypasses EditPage.
$autoParent = Title::newFromText( 'WD cycle guard automatic parent' );
$autoChild = Title::newFromText( 'WD cycle guard automatic child' );
$save( $autoParent, $graphText() );
$flush();
$autoBefore = $record( $autoParent );
$save( $autoChild, $graphText( '|' . $config['initializationParam'] . '=' . $graphRole . '@' .
	$autoBefore->getPageId() . $graphField( $graphOtherRole, $autoParent->getText() ) ) );
$flush();
same( $autoBefore->getId(), $record( $autoParent )->getId(), 'Automatic parent save cannot close a cycle' );
$autoLeaf = Title::newFromText( 'WD cycle guard automatic safe child' );
$save( $autoLeaf, $graphText( '|' . $config['initializationParam'] . '=' . $graphRole . '@' . $autoBefore->getPageId() ) );
$flush();
same( [ $autoLeaf->getText() ], AutoParentLink::relationTargets(
	$record( $autoParent )->getContent( SlotRecord::MAIN )->getText(), $graphRole, $config ),
	'Safe automatic argument attachment still works' );
echo "OK: bounded edit cycle guard, real PageForms POST and automatic argument edges ($language)\n";

// The prospective destination name matters on a move even though the moved
// page ID is unchanged. This test-only veto is NOT registered in production;
// the current guard has no transaction-certified move contract.
$moveSource = Title::newFromText( 'WD cycle move source' );
$moveTarget = Title::newFromText( 'WD cycle move missing destination' );
$moveSourceText = $graphText( $graphField( $graphRole, $moveTarget->getText() ) );
$save( $moveSource, $moveSourceText );
$flush();
$moveBefore = $record( $moveSource );
same( null, $record( $moveTarget ), 'Prospective move destination is missing' );
same( 'cycle', $validateGraph( $moveTarget, null, $moveSourceText ),
	'Prospective move turns an existing missing target into a self-edge' );
$moveHookCalls = 0;
$moveVeto = $services->getHookContainer()->scopedRegister( 'TitleMove',
	static function ( $old, $new, $user, $reason, $status ) use (
		$moveSource, $moveTarget, $moveSourceText, $validateGraph, &$moveHookCalls
	): bool {
		if ( $old->equals( $moveSource ) && $new->equals( $moveTarget ) ) {
			$moveHookCalls++;
			if ( $validateGraph( $new, null, $moveSourceText ) === 'cycle' ) {
				$status->fatal( 'wikidebates-argument-relation-cycle' );
				return false;
			}
		}
		return true;
	} );
try {
	$blockedMove = $services->getMovePageFactory()->newMovePage( $moveSource, $moveTarget )
		->move( $user, 'Disposable move veto fixture', true );
	check( !$blockedMove->isOK() && $blockedMove->hasMessage( 'wikidebates-argument-relation-cycle' ),
		'Native TitleMove veto stops a prospective circular rename' );
	same( 1, $moveHookCalls, 'Test-only move veto called once' );
	$flush();
	same( $moveBefore->getId(), $record( $moveSource )->getId(), 'Refused move preserves source revision' );
	same( null, $record( $moveTarget ), 'Refused move does not create destination' );
} finally {
	$moveVeto = null;
}

// Negative control: the actual move path is still outside the deployed-hook
// proposal. Demonstrate the gap and repair the disposable fixture afterwards.
$unguardedMove = $services->getMovePageFactory()->newMovePage( $moveSource, $moveTarget )
	->move( $user, 'Disposable current move coverage gap', true );
check( $unguardedMove->isOK(), 'Unregistered move guard is an explicit negative control' );
$flush();
$moveTarget = Title::newFromText( $moveTarget->getText() );
$movedRevision = $record( $moveTarget );
same( $moveBefore->getPageId(), $movedRevision->getPageId(), 'Native move preserves page identity' );
same( [ $moveTarget->getText() ], AutoParentLink::relationTargets(
	$movedRevision->getContent( SlotRecord::MAIN )->getText(), $graphRole, $config
), 'Negative control creates a self-target under the new name' );
$save( $moveTarget, $graphText() );
$flush();

// Also exercise an indirect path through an alias of a missing destination.
$indirectMove = Title::newFromText( 'WD cycle indirect move source' );
$indirectDestination = Title::newFromText( 'WD cycle indirect move destination' );
$indirectAlias = Title::newFromText( 'WD cycle indirect move alias' );
$indirectChild = Title::newFromText( 'WD cycle indirect move child' );
$save( $indirectAlias, '#REDIRECT [[' . $indirectDestination->getText() . ']]' );
$save( $indirectChild, $graphText( $graphField( $graphOtherRole, $indirectAlias->getText() ) ) );
$indirectText = $graphText( $graphField( $graphRole, $indirectChild->getText() ) );
$save( $indirectMove, $indirectText );
$flush();
same( 'cycle', $validateGraph( $indirectDestination, null, $indirectText ),
	'Prospective move reaches the new title through an intermediate alias' );
same( 'ok', $validateGraph( Title::newFromText( 'WD cycle safe move destination' ), null, $indirectText ),
	'The same argument may safely move to an unrelated title' );
echo "OK: prospective native move veto and explicit current move coverage gap ($language)\n";



// Exercise the actual fork's embedded multiple-template bibliography fields.
// The contract below comes from Wikidebia's four canonical FR/EN structures.
$bibliographyConfig = \MediaWiki\Extension\Wikidebates\Bibliography\ReferenceExtractor::config( $language );
$referenceForm = 'WD bibliography form';
$referenceRoot = $config['argumentTemplate'];
$quoteSlot = $language === 'fr' ? 'citations' : 'quotes';
$referenceSlot = $language === 'fr' ? 'références-bibliographiques' : 'bibliography';
$quoteTemplate = $language === 'fr' ? 'Citation' : 'Quote';
$referenceTemplate = $language === 'fr' ? 'Référence bibliographique' : 'Bibliographical reference';
$quoteTextField = $language === 'fr' ? 'citation' : 'quote';
$referenceFields = array_map( static fn ( array $names ): string => $names[0], $bibliographyConfig['fields'] );
$templateBody = static fn ( array $fields ): string => '<includeonly>' . implode( "\n", array_map(
	static fn ( string $name ): string => '{{{' . $name . '|}}}', $fields
) ) . '</includeonly>';
$save( Title::makeTitleSafe( NS_TEMPLATE, $referenceRoot ), $templateBody( [ $quoteSlot, $referenceSlot ] ) );
$save( Title::makeTitleSafe( NS_TEMPLATE, $quoteTemplate ), $templateBody( array_merge( [ $quoteTextField ], array_values( $referenceFields ) ) ) );
$save( Title::makeTitleSafe( NS_TEMPLATE, $referenceTemplate ), $templateBody( array_values( $referenceFields ) ) );
// PF 1.43 fork splits sections with while ( $offset = strpos(...) );
// a first tag at byte zero is not found. Use an ordinary form heading.
$formDefinition = "Bibliography fixture\n" . '{{{for template|' . $referenceRoot . "}}}\n" .
	'<div>{{{field|' . $quoteSlot . "|holds template}}}</div>\n" .
	'<div>{{{field|' . $referenceSlot . "|holds template}}}</div>\n{{{end template}}}\n";
foreach ( [ $quoteTemplate => $quoteSlot, $referenceTemplate => $referenceSlot ] as $innerTemplate => $slot ) {
	$formDefinition .= '{{{for template|' . $innerTemplate . '|multiple|embed in field=' . $referenceRoot . '[' . $slot . "]}}}\n";
	foreach ( array_values( $referenceFields ) as $fieldName ) {
		$formDefinition .= '<div>{{{field|' . $fieldName . "|input type=text}}}</div>\n";
	}
	if ( $innerTemplate === $quoteTemplate ) {
		$formDefinition .= '<div>{{{field|' . $quoteTextField . "|input type=textarea}}}</div>\n";
	}
	$formDefinition .= "{{{end template}}}\n";
}
$formDefinition .= '{{{standard input|save}}}';
$save( Title::makeTitleSafe( PF_NS_FORM, $referenceForm ), $formDefinition );
$referencePage = Title::newFromText( 'WD bibliography example' );
$workField = $referenceFields['work'];
$save( $referencePage, '{{' . $referenceRoot . '|' . $quoteSlot . '={{' . $quoteTemplate . '|' .
	$quoteTextField . '=Test|' . $workField . '=Existing work}}|' . $referenceSlot . '={{' .
	$referenceTemplate . '|' . $workField . '=Existing work}}}}' );
$flush();
$referenceOutput = $dispatch( [ 'form' => $referenceForm, 'target' => $referencePage->getText() ] );
$referenceDom = new \DOMDocument();
@$referenceDom->loadHTML( '<?xml encoding="UTF-8">' . $referenceOutput['html'] );
$referenceXPath = new \DOMXPath( $referenceDom );
$referenceAllNames = [];
foreach ( $referenceXPath->query( '//input[@name] | //textarea[@name]' ) as $node ) {
	$referenceAllNames[] = $node->getAttribute( 'name' );
}
check( $referenceXPath->query( '//div[contains(concat(" ",normalize-space(@class)," "), " multipleTemplateInstance ")]' )->length >= 2,
	'Expected real embedded rows; names anywhere: ' . json_encode( $referenceAllNames, JSON_UNESCAPED_UNICODE ) .
	"\nForm fixture HTML:\n" . substr( $referenceOutput['html'], 0, 20000 ) );
foreach ( [ $quoteTemplate, $referenceTemplate ] as $innerTemplate ) {
	$referenceInputs = [];
	$actualNames = [];
	foreach ( $referenceXPath->query( '//form[@id="pfForm"]//input[@name] | //form[@id="pfForm"]//textarea[@name]' ) as $node ) {
		$name = $node->getAttribute( 'name' );
		$actualNames[] = $name;
		if ( preg_match( '/^' . preg_quote( $innerTemplate, '/' ) . '\[([0-9]+a)\]\[([^\]]+)\]$/u', $name, $parts ) ) {
			$referenceInputs[$parts[2]] = $node;
		}
	}
	foreach ( $referenceFields as $fieldName ) {
		check( isset( $referenceInputs[$fieldName] ), "Actual PF field name: $innerTemplate / $fieldName; received " . json_encode( $actualNames, JSON_UNESCAPED_UNICODE ) .
			'; all named inputs: ' . json_encode( $referenceAllNames, JSON_UNESCAPED_UNICODE ) .
			"\nForm fixture HTML:\n" . substr( $referenceOutput['html'], 0, 20000 ) );
	}
	// The production fork implements text fields as auto-growing textareas.
	$workInput = $referenceInputs[$workField];
	same( 'textarea', $workInput->tagName, 'Actual fork single-line text widget is a textarea' );
	same( 'Existing work', $workInput->textContent, "Existing embedded field retained: $innerTemplate" );
}
$referenceSkin = new class( [ 'name' => 'vector-2022' ] ) extends \Skin {
	public function outputPage() {}
};
\MediaWiki\Extension\Wikidebates\Bibliography\BibliographyHooks::onBeforePageDisplay( $context->getOutput(), $referenceSkin );
check( in_array( 'ext.wikidebates.bibliography', $context->getOutput()->getModules(), true ), 'FormEdit loads bibliography module' );
echo "OK: real PageForms embedded canonical bibliographic fields ($language)\n";
