<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\MediaWikiServices;
use MediaWiki\SpecialPage\SpecialPage;

/**
 * Route the four historical add-argument buttons, including URLs already
 * present in parser, reading and edge caches, to the native special page.
 * Do not intercept ordinary PageForms queries or embedded RunQuery forms.
 */
final class ArgumentEntryPoint {
	public static function legacyContext( string $language, string $form, array $params ): ?array {
		$config = AutoParentLink::supportedConfig( $language );
		if ( $config === null ) {
			return null;
		}
		$name = MessageCatalog::json( 'resources/wiki-names.json' )['rendering']['Debate.forms.new_arg_title'][$language];
		if ( str_replace( '_', ' ', $form ) !== $name || ( $params['_run'] ?? null ) !== '1' ) {
			return null;
		}
		// PHP normalizes spaces in outer query parameter names to underscores.
		// Accept the literal name too, for callers constructing WebRequest data.
		$normalized = str_replace( ' ', '_', $name );
		$fields = $params[$normalized] ?? $params[$name] ?? null;
		if ( !is_array( $fields ) || array_diff( array_keys( $fields ), [ 'ID', 'type' ] ) ) {
			return null;
		}
		$id = $fields['ID'] ?? null;
		$type = $fields['type'] ?? null;
		if ( !is_string( $id ) || !preg_match( '/^[1-9][0-9]*$/D', $id ) ||
			(string)(int)$id !== $id || !is_string( $type ) || !isset( $config['types'][$type] ) ) {
			return null;
		}
		return [ 'parent' => (int)$id, 'relation' => $type ];
	}

	/**
	 * Native renderers still supply the flat query keys of the historical
	 * title form. Verify exactly the same relation and page ID as the cached
	 * URL redirect, without parsing a generated URL or changing other links.
	 */
	public static function renderedContext( string $language, string $form, array $query ): ?array {
		$idKey = $form . '[ID]';
		$typeKey = $form . '[type]';
		if ( count( $query ) !== 3 || !isset( $query[$idKey], $query[$typeKey], $query['_run'] ) ) {
			return null;
		}
		return self::legacyContext( $language, $form, [
			$form => [ 'ID' => $query[$idKey], 'type' => $query[$typeKey] ],
			'_run' => $query['_run'],
		] );
	}

	public static function onSpecialPageBeforeExecute( $special, $subPage ): bool {
		if ( $special->getName() !== 'RunQuery' || $special->including() ) {
			return true;
		}
		$request = $special->getRequest();
		if ( $request->wasPosted() ) {
			return true;
		}
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		$form = $request->getText( 'form', $subPage ?? '' );
		$context = self::legacyContext( $language, $form, $request->getValues() );
		if ( $context === null ) {
			return true;
		}
		// A GET redirect does not write anything. The destination independently
		// authorizes the parent, relation, child and any later POST.
		foreach ( [ 'uselang', 'useskin' ] as $key ) {
			$value = $request->getText( $key );
			if ( $value !== '' ) {
				$context[$key] = $value;
			}
		}
		$out = $special->getOutput();
		$out->enableClientCache( false );
		$out->setRobotPolicy( 'noindex,nofollow' );
		$out->redirect( SpecialPage::getTitleFor( 'AddArgument' )->getLocalURL( $context ), '302' );
		return false;
	}
}
