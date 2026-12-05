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
			$block = '{{' . $map['template'] . "\n|page=Another child\n|" .
				$config['childDisplayTitleParam'] . "=Another child\n}}";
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
