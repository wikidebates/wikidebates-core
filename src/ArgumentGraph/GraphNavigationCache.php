<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\MediaWikiServices;
use MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;

/**
 * Cache boundary for reviewed navigation and refusal of retired pilot data.
 * It never authorizes a graph reader or publishes a checkpoint.
 *
 * Reject old HTML at read time instead of purging via page_touched:
 * touching a page feeds the SQL change journal and can create a repair loop.
 */
final class GraphNavigationCache {
	public const DATA_KEY = 'wikidebates-graph-navigation-cache-v1';
	public const PILOT_TITLES = 'WikidebatesNativeGraphCachePilotTitles';
	public const PILOT_CONTRACT = 'WikidebatesNativeGraphCachePilotContract';

	/** Retired configuration remains a conservative refusal, never authority. */
	public static function protectsTitle( ?Title $title ): bool {
		if ( GraphReadReview::enabled() ) {
			return true;
		}
		$config = MediaWikiServices::getInstance()->getMainConfig();
		return ($config->get( GraphNavigationReview::CONFIG ) ?? false) !== false ||
			($config->get( self::PILOT_TITLES ) ?? []) !== [] ||
			($config->get( self::PILOT_CONTRACT ) ?? false) !== false;
	}

	/**
	 * Bypass the early conditional response for protected pages.
	 * Requires the farm's OutputPage fix which honors the documented
	 * hook veto; stock MW 1.43 ignores that return value.
	 */
	public static function onOutputPageCheckLastModified( &$modifiedTimes, $out ): ?bool {
		if ( !self::protectsTitle( $out->getTitle() ) ) {
			return null;
		}
		// ViewAction::show() reaches this hook before Article::view()
		// registers the reviewed HTML candidate. A transport-only veto
		// must not disable later local admission on that earlier call.
		if ( !GraphHtmlCache::preparePrivateTransport( $out ) ) {
			$out->disableClientCache();
			$out->lowerCdnMaxage( 0 );
		}
		return false;
	}

	private static function valid( mixed $stamp ): bool {
		if ( !is_array( $stamp ) || count( $stamp ) !== 6 ) {
			return false;
		}
		foreach ( [ 'page_id', 'revision', 'epoch', 'valid_until' ] as $key ) {
			if ( !is_int( $stamp[$key] ?? null ) || $stamp[$key] < 1 ) {
				return false;
			}
		}
		return $stamp['page_id'] <= 4294967295 && is_string( $stamp['title'] ?? null ) &&
			$stamp['title'] !== '' && is_string( $stamp['contract'] ?? null ) &&
			preg_match( '/^[0-9a-f]{64}$/D', $stamp['contract'] ) === 1;
	}

	/**
	 * Record the completed current read without granting authority.
	 */
	public static function record( ParserOutput $output, array $stamp, bool $limitExpiry = true ): void {
		$previous = $output->getExtensionData( self::DATA_KEY );
		$now = time();
		if ( !self::valid( $stamp ) || $stamp['valid_until'] <= $now ||
			( $previous !== null && $previous !== $stamp ) ) {
			$output->setExtensionData( self::DATA_KEY, [ 'status' => 'ambiguous-or-expired' ] );
			$output->updateCacheExpiry( 0 );
			return;
		}
		$output->setExtensionData( self::DATA_KEY, $stamp );
		if ( $limitExpiry ) {
			$output->updateCacheExpiry( $stamp['valid_until'] - $now );
		}
	}

	/**
	 * MW 1.43 RejectParserCacheValue: no graph query on ordinary unmarked
	 * pages. Retired pilot markers or configuration never admit cached output.
	 */
	public static function onRejectParserCacheValue( $output, $page, $options ): ?bool {
		$renderStamp = $output->getExtensionData( GraphRenderCache::DATA_KEY );
		if ( GraphReadReview::enabled() || $renderStamp !== null ) {
			// Deliberately keep API, LinksUpdate, old revisions, projection
			// and maintenance renders separate from page-view ParserCache.
			if ( $options->getRenderReason() !== 'page-view' || !$output->isCacheable() ) {
				return false;
			}
			return GraphRenderCache::admits( $renderStamp, $page->getTitle(), (int)$page->getId(),
				(int)$output->getCacheRevisionId(), (string)$page->getTouched(), 'page-view' ) ? null : false;
		}
		return $output->getExtensionData( self::DATA_KEY ) !== null ||
			self::protectsTitle( $page->getTitle() ) ? false : null;
	}
}
