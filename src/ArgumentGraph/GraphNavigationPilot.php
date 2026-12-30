<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Api\ApiParse;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\DebatePHP\ParentNavigation;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\Parser\PPFrame_Hash;
use MediaWiki\Parser\PPTemplateFrame_Hash;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\DBError;

/**
 * Initial, explicitly scoped current-page navigation reader. No writes
 * or checkpoint publication. The production descriptor must be enabled
 * separately from cache isolation and must match the reviewed SQL seal,
 * never the experimental campaign's checkpoint hash.
 */
final class GraphNavigationPilot {
	private const CURRENT_API_REASON = GraphRenderCache::API_REASON;

	/**
	 * ApiParse has already validated its parameter mix and authorized
	 * the saved page before this hook. Mark only whole current saved-page
	 * reads; never trust a supplied text/revid or an oldid/preview.
	 * The marker lives in the trusted ParserOptions render reason, not
	 * a request parameter. Keep API responses uncacheable in transition,
	 * including text parses containing a recent-debate portal.
	 */
	public static function onApiMakeParserOptions( $options, $title, $params, $module,
		&$reset, &$suppressCache ): void {
		if ( !GraphReadReview::enabled() ) {
			return;
		}
		$module->getMain()->setCacheMode( 'private' );
		$module->getMain()->setCacheMaxAge( 0 );
		$suppressCache = true;
		if ( !$module instanceof ApiParse || $options->getRenderReason() !== 'api-parse' ||
			!$title || $title->getNamespace() !== NS_MAIN || $title->isExternal() ||
			( isset( $params['page'] ) === isset( $params['pageid'] ) ) ||
			!empty( $params['preview'] ) || !empty( $params['sectionpreview'] ) ||
			!empty( $params['pst'] ) || !empty( $params['onlypst'] ) ||
			!empty( $params['parsoid'] ) ) {
			return;
		}
		foreach ( [ 'oldid', 'text', 'revid', 'section', 'sectiontitle' ] as $parameter ) {
			if ( isset( $params[$parameter] ) ) {
				return;
			}
		}
		$options->setRenderReason( self::CURRENT_API_REASON );
	}

	public static function read( Parser $parser, PPFrame $frame, string $title, string $language ): ?ParentNavigation {
		$config = MediaWikiServices::getInstance()->getMainConfig();
		if ( GraphReadReview::enabled() ) {
			$contract = GraphReadReview::configuredContract( $language );
			$navigation = $contract === null ? null : self::readCurrent( $parser, $frame, RequestContext::getMain(),
				$title, $language, $contract, true );
			// A refused graph call can never become a neutral cache entry.
			// Private projection expiry must remain independent of readers.
			if ( $navigation === null && $parser->getOptions()->getRenderReason() !== 'wikidebates-argument-map' ) {
				$frame->setVolatile();
				GraphRenderCache::block( $parser );
			}
			return $navigation;
		}
		$review = $config->get( GraphNavigationReview::CONFIG );
		if ( $review === false ) {
			return null;
		}
		return self::readForView( $parser, $frame, RequestContext::getMain(), $title, $language,
			$review, $config->get( GraphNavigationCache::PILOT_CONTRACT ) );
	}

	/**
	 * Explicit request/approval boundary, also exercised on a disposable
	 * MariaDB fixture. The web caller supplies trusted local configuration.
	 */
	public static function readForView( Parser $parser, PPFrame $frame, RequestContext $context,
		string $title, string $language, mixed $review, mixed $configuredContract ): ?ParentNavigation {
		$contract = GraphNavigationReview::contract( $review, $language );
		if ( $contract === null || $contract !== $configuredContract ||
			MediaWikiServices::getInstance()->getContentLanguage()->getCode() !== $language ||
			MediaWikiServices::getInstance()->getMainConfig()->get( GraphNavigationCache::PILOT_TITLES ) !==
				$review['pilot_titles'] ) {
			return null;
		}
		return self::readCurrent( $parser, $frame, $context, $title, $language, $contract, false );
	}

	private static function readCurrent( Parser $parser, PPFrame $frame, RequestContext $context,
		string $title, string $language, string $contract, bool $reviewed ): ?ParentNavigation {
		$page = $parser->getTitle();
		$options = $parser->getOptions();
		$api = $reviewed && $options->getRenderReason() === self::CURRENT_API_REASON;
		if ( !$page || $page->getNamespace() !== NS_MAIN || $page->isExternal() ||
			( !$reviewed && !GraphNavigationCache::pilotTitle( $page ) ) || $page->getPrefixedText() !== $title ||
			$parser->getOutputType() !== Parser::OT_HTML || $options->getIsPreview() ||
			( !$api && $options->getRenderReason() !== 'page-view' ) ) {
			return null;
		}
		if ( !$api ) {
			$request = $context->getRequest();
			if ( !$context->hasTitle() || !$context->getTitle()->equals( $page ) ||
				$request->getMethod() !== 'GET' || $request->getVal( 'action', 'view' ) !== 'view' ||
				( !$reviewed && ( !$context->getUser()->isAnon() || $parser->getUserIdentity()->getId() !== 0 ) ) ) {
				return null;
			}
			foreach ( [ 'oldid', 'diff', 'direction', 'section', 'veaction', 'printable' ] as $parameter ) {
				if ( $request->getCheck( $parameter ) ) {
					return null;
				}
			}
		}
		// Both reviewed paths deliberately expose only nodes readable
		// by anonymous users, even to a registered editor. The primary
		// observation below verifies the exact current revision.
		// In the supported MW 1.43 legacy parser the Argument model must
		// be expanded directly from the root page frame. Never serve a
		// transcluded argument using the outer article's page identity.
		$model = AutoParentLink::supportedConfig( $language )['argumentTemplate'] ?? null;
		if ( !is_string( $model ) || !$frame instanceof PPTemplateFrame_Hash || $frame->depth !== 1 ||
			!$frame->parent instanceof PPFrame_Hash || $frame->parent->depth !== 0 ||
			!$frame->getTitle() instanceof Title || !$frame->parent->getTitle() instanceof Title ||
			!$frame->parent->getTitle()->equals( $page ) ||
			!$frame->getTitle()->equals( Title::makeTitle( NS_TEMPLATE, $model ) ) ) {
			return null;
		}
		$revision = $parser->getRevisionId();
		if ( !is_int( $revision ) || $revision < 1 ) {
			return null;
		}
		$output = $parser->getOutput();
		$projection = ArgumentMapProjection::inspectOutput( $output );
		if ( ( $projection['status'] ?? null ) !== 'candidate' ||
			( $projection['data']['kind'] ?? null ) !== 'argument' ||
			( $projection['data']['language'] ?? null ) !== $language ||
			$output->getExtensionData( GraphNavigationCache::DATA_KEY ) !== null ) {
			return null;
		}
		try {
			$id = $page->getArticleID();
			if ( $id < 1 ) {
				return null;
			}
			$result = GraphParentNavigation::observeCurrent( $id, $page->getDBkey(), $revision, $language, $contract,
				viewer: $reviewed ? $context->getAuthority() : null,
				allowSnapshot: $reviewed && ( $api || !GraphMoveViewGate::requiresVerifiedView( $context->getOutput() ) ) );
		} catch ( DBError | \RuntimeException $error ) {
			return null;
		}
		if ( $result['status'] !== 'candidate' || !isset( $result['navigation'] ) ) {
			return null;
		}
		if ( ( $result['snapshot'] ?? false ) === true ) {
			// A last-committed result may be briefly stale. Render it now, but
			// never let that temporary version outlive the background repair.
			$output->setExtensionData( GraphNavigationCache::DATA_KEY, [ 'status' => 'snapshot-uncacheable' ] );
			GraphRenderCache::block( $parser );
			$frame->setVolatile();
			return $result['navigation'];
		}
		if ( !isset( $result['cache_stamp'] ) ) {
			return null;
		}
		if ( ( $result['scoped'] ?? false ) === true ) {
			// This first reviewed local reader is deliberately private
			// and uncacheable. Never turn its transient publication into
			// a global epoch/reverse cache proof, nor a neutral render.
			// The editorial gate can use this exact request-local render, but
			// only after independently rechecking its navigation and witnesses.
			if ( !$api ) {
				GraphMoveViewGate::recordScopedRender( $context->getOutput(), $output, $result );
			}
			$output->setExtensionData( GraphNavigationCache::DATA_KEY, [ 'status' => 'scoped-uncacheable' ] );
			GraphRenderCache::block( $parser );
			$frame->setVolatile();
			return $result['navigation'];
		}
		// First pilot is intentionally uncached: a fresh read checks every
		// reached page's permission. Do not share SQL-rendered parser
		// output with LinksUpdate or other request types until that broader
		// cache/SMW coexistence contract has been reviewed.
		$reviewedReuse = $reviewed && GraphRenderCache::enabled();
		GraphNavigationCache::record( $output, $result['cache_stamp'], !$reviewedReuse );
		if ( $reviewedReuse ) {
			GraphRenderCache::record( $parser, $contract, $result['repair_epoch'],
				$result['cache_stamp']['valid_until'], $result['cache_witness'], closedReverse: true );
		} else {
			$output->updateCacheExpiry( 0 );
		}
		$frame->setVolatile();
		return $result['navigation'];
	}
}
