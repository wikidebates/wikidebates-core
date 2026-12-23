<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Context\RequestContext;
use MediaWiki\MediaWikiServices;
use Wikimedia\Rdbms\IDBAccessObject;

/** Page Forms integration; does not hook arbitrary wikitext edits or reads. */
final class ArgumentDisplayedTitleHooks {
	private static ?\WeakMap $resolved = null;

	public static function onNormalizeSubmittedTemplate( string $name, array &$params,
		array $submitted, array $editable ): void {
		$services = MediaWikiServices::getInstance();
		$config = AutoParentLink::supportedConfig( $services->getContentLanguage()->getCode() );
		if ( $config === null || !isset( $config['types'][$name] ) ) {
			return;
		}
		$context = RequestContext::getMain();
		$values = [];
		foreach ( $params as $index => $param ) {
			$values[$index] = [ 'name' => $param->getName(), 'value' => $param->getValue() ];
		}
		$decision = ArgumentDisplayedTitlePolicy::plan( $name, $values, $editable, $submitted, $config,
			static fn( string $page ) => self::resolve( $context, $page, $config ) );
		if ( $decision['status'] === 'missing-page' ) {
			throw new \MWException( wfMessage( 'wikidebates-argument-relation-page-required' )->text() );
		}
		if ( $decision['status'] === 'omit' ) {
			unset( $params[$decision['omit']] );
		}
	}

	private static function resolve( RequestContext $context, string $raw, array $config ): ?array {
		self::$resolved ??= new \WeakMap();
		$cache = self::$resolved[$context] ?? [];
		if ( array_key_exists( $raw, $cache ) ) {
			return $cache[$raw];
		}
		$info = null;
		$title = ArgumentCandidates::title( $raw );
		if ( $title ) {
			$trace = [];
			// Primary read; require public, revision-bound resolution, with the
			// existing chain bound and argument-template checks.
			$result = ArgumentCandidates::resolveArgument( $context, $title, $config,
				IDBAccessObject::READ_LATEST, $trace );
			if ( $result['status'] === 'argument' && $trace ) {
				$info = [ 'status' => count( $trace ) === 1 ? 'direct' : 'redirect',
					'canonical' => $result['title']->getText() ];
			} elseif ( $result['status'] === 'missing' && !$trace ) {
				$info = [ 'status' => 'missing', 'canonical' => $title->getText() ];
			}
		}
		$cache[$raw] = $info;
		self::$resolved[$context] = $cache;
		return $info;
	}
}
