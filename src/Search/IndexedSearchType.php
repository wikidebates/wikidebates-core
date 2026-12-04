<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use CirrusSearch\CirrusSearch;
use MediaWiki\Content\ContentHandler;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use SearchEngine;
use SearchIndexField;
use WikiPage;

/** Search index projection, not a replacement for the hybrid public-revision checks. */
final class IndexedSearchType {
	public const FIELD = 'wikidebates_type';
	public const DEBATE = 'debate';
	public const ARGUMENT = 'argument';
	public const OTHER = 'other';
	public const UNKNOWN = 'unknown';

	public static function onSearchIndexFields( array &$fields, SearchEngine $engine ): void {
		if ( !self::enabled( $engine ) ) {
			return;
		}
		$fields[self::FIELD] = $engine->makeSearchFieldMapping( self::FIELD, SearchIndexField::INDEX_TYPE_KEYWORD )
			->setFlag( SearchIndexField::FLAG_NO_HIGHLIGHT );
	}

	public static function onSearchDataForIndex2( array &$fields, ContentHandler $handler,
		WikiPage $page, ParserOutput $output, SearchEngine $engine, RevisionRecord $revision ): void {
		if ( !self::enabled( $engine ) ) {
			return;
		}
		$services = MediaWikiServices::getInstance();
		$title = $page->getTitle();
		$namespace = $title->getNamespace();
		$config = AutoParentLink::supportedConfig( $services->getContentLanguage()->getCode() );
		// The index is shared across users. Do not derive a type from restricted
		// content even when the indexer itself is privileged.
		$readable = $namespace !== NS_MAIN || $services->getPermissionManager()->userCan(
			'read', $services->getUserFactory()->newAnonymous(), $title );
		$fields[self::FIELD] = self::fromRevision( $namespace, $revision, $config, $readable );
	}

	public static function fromRevision( int $namespace, RevisionRecord $revision, ?array $config,
		bool $publiclyReadable ): string {
		if ( $namespace !== NS_MAIN ) {
			return self::OTHER;
		}
		if ( !$publiclyReadable || $revision->getVisibility() !== 0 || $revision->getPageId() <= 0 ||
			$config === null ) {
			return self::UNKNOWN;
		}
		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( $content === null ) {
			return self::UNKNOWN;
		}
		if ( !$content instanceof WikitextContent ) {
			return self::OTHER;
		}
		// Use precisely the same model parser and redirect policy as the existing
		// grouped search, with the already loaded revision, never a second read.
		return match ( PublicSearchPage::classify( [ 'content' => $content ], $config, null, true ) ) {
			'debates' => self::DEBATE,
			'arguments' => self::ARGUMENT,
			default => self::OTHER,
		};
	}

	private static function enabled( SearchEngine $engine ): bool {
		return $engine instanceof CirrusSearch && MediaWikiServices::getInstance()->getMainConfig()
			->get( 'WikidebatesNativeSearchTypeIndexEnabled' );
	}
}
