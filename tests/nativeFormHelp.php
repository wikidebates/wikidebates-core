<?php

use MediaWiki\Extension\Wikidebates\StaticTooltipMarkup;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;

$wdHelpServices = MediaWikiServices::getInstance();
$wdHelpLanguage = $wdHelpServices->getContentLanguage()->getCode();
$wdHelpParse = static function ( string $source ) use ( $wdHelpServices ) {
	return $wdHelpServices->getParserFactory()->create()->parse(
		$source, Title::newFromText( 'Native form help fixture' ), ParserOptions::newFromAnon()
	);
};
$wdHelpOutput = $wdHelpParse( '{{#wkinfo:Read [[Main Page|the guide]] and \'\'examples\'\' = useful}} ' .
	'{{#wkinfo:message=Check this|icon=warning|theme=square-border|max-width=280}} ' .
	'{{#wkinfo:Problem|error}} {{#wkinfo:Note|note}} {{#wkinfo:}} ' .
	'{{#wkinfo:Unsafe <script>alert(1)</script><img src=x onerror=alert(1)>|max-width=1px;position:fixed}}' );
$wdHelpRaw = $wdHelpOutput->getText();
check( !str_contains( $wdHelpRaw, 'smw-highlighter' ), 'New help never uses SMW HTML' );
check( !in_array( 'ext.smw.tooltip', $wdHelpOutput->getModules(), true ), 'New help never loads SMW JS' );
$wdHelpHtml = StaticTooltipMarkup::enhance( $wdHelpRaw, $wdHelpLanguage );
$wdHelpDom = new DOMDocument();
$wdHelpDom->loadHTML( '<?xml encoding="UTF-8">' . $wdHelpHtml, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING );
$wdHelpXp = new DOMXPath( $wdHelpDom );
same( 5, $wdHelpXp->query( '//button[contains(@class,"wk-native-help-trigger")]' )->length,
	'Each nonempty #wkinfo becomes a native button' );
same( 1, $wdHelpXp->query( '//*[@data-wk-popover="help"]//a[contains(.,"the guide")]' )->length,
	'Wikitext link is parsed normally' );
same( 1, $wdHelpXp->query( '//*[@data-wk-popover="help"]//i[contains(.,"examples")]' )->length,
	'Wikitext emphasis remains' );
same( 1, $wdHelpXp->query( '//*[contains(@class,"wk-info-warning")]/*[@popover="auto"]' )->length,
	'Warning and named message preserved' );
check( str_contains( $wdHelpHtml, '280px' ), 'Supported legacy width is preserved' );
check( !str_contains( $wdHelpHtml, '1px;position:fixed' ), 'Arbitrary CSS is rejected' );
same( 0, $wdHelpXp->query( '//script|//*[@onerror or @onclick]' )->length, 'Untrusted message remains subject to MediaWiki sanitization' );
same( $wdHelpHtml, StaticTooltipMarkup::enhance( $wdHelpHtml, $wdHelpLanguage ), 'Native help remains idempotent' );
if ( !ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ) ) {
	$alias = $wdHelpLanguage === 'fr' ? 'infos' : 'info';
	$legacy = $wdHelpParse( '{{#' . $alias . ':Legacy help|note}}' )->getText();
	check( str_contains( $legacy, 'wk-info-help' ), 'Legacy alias works without SMW' );
	$legacyEnglish = $wdHelpParse( '{{#info:Legacy help|note}}' )->getText();
	check( str_contains( $legacyEnglish, 'wk-info-help' ), 'English historical alias works in both languages' );
} else {
	$legacy = $wdHelpParse( '{{#info:Coexistence help}}' )->getText();
	check( str_contains( $legacy, 'smw-highlighter' ), 'Original SMW handler untouched during coexistence' );
}
echo "OK: native #wkinfo, legacy aliases without SMW, sanitized rich help, icon variants and widths\n";
