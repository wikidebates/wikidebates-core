<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Context\IContextSource;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Wikidebates\Reading\ArgumentCategory;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/** Bounded, read-only duplicate candidates. Only existing literal argument pages are suggested. */
final class ArgumentCandidates {
	private const LIMIT = 5;
	private const SEARCH_LIMIT = 30;

	public static function title( string $value ): ?Title {
		if ( $value === '' || strlen( $value ) > 255 || strpbrk( $value, '{}[]|<>#' ) !== false ) {
			return null;
		}
		$title = Title::newFromText( $value );
		return $title && $title->getNamespace() === NS_MAIN && !$title->isExternal()
			&& $title->getFragment() === '' ? $title : null;
	}

	/** Read only public revision text and require permission even for title-only results. */
	private static function read( IContextSource $context, Title $title, int $flags ): ?array {
		if ( !$context->getAuthority()->authorizeRead( 'read', $title ) ) {
			return null;
		}
		$rev = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionByTitle( $title, 0, $flags );
		$content = $rev ? $rev->getContent( SlotRecord::MAIN ) : null;
		if ( !$content instanceof WikitextContent ) {
			return null;
		}
		return [ 'revision' => $rev, 'content' => $content ];
	}

	public static function parent( IContextSource $context, int $parentId, string $type ): ?array {
		$services = MediaWikiServices::getInstance();
		$config = AutoParentLink::supportedConfig( $services->getContentLanguage()->getCode() );
		if ( $parentId < 1 || $config === null || !isset( $config['types'][$type] ) ) {
			return null;
		}
		$page = $services->getWikiPageFactory()->newFromID( $parentId, IDBAccessObject::READ_LATEST );
		if ( !$page ) {
			return null;
		}
		$title = $page->getTitle();
		if ( $title->getNamespace() !== NS_MAIN ||
			!$context->getAuthority()->authorizeWrite( 'edit', $title ) ) {
			return null;
		}
		$record = self::read( $context, $title, IDBAccessObject::READ_LATEST );
		if ( $record === null || $record['revision']->getPageId() !== $parentId ) {
			return null;
		}
		$template = TemplateSyntax::parse( $record['content']->getText() );
		if ( $template === null || $template['start'] !== 0 ||
			$template['name'] !== $config['types'][$type]['parentTemplate'] ) {
			return null;
		}
		return [ 'title' => $title, 'config' => $config ] + $record;
	}

	/**
	 * Resolve local redirects with a hard bound and recheck all read permissions.
	 * Distinguish genuinely missing leaves from hidden, malformed or nonargument
	 * pages; the latter cannot be treated as proof of an acyclic graph.
	 */
	public static function resolveArgument(
		IContextSource $context, Title $title, array $config, int $flags
	): array {
		$visited = [];
		for ( $i = 0; $i < 6; $i++ ) {
			if ( isset( $visited[$title->getDBkey()] ) ||
				!$context->getAuthority()->authorizeRead( 'read', $title ) ) {
				return [ 'status' => 'invalid' ];
			}
			$visited[$title->getDBkey()] = true;
			$record = self::read( $context, $title, $flags );
			if ( $record === null ) {
				return [ 'status' => $title->getArticleID( $flags ) === 0 ? 'missing' : 'invalid' ];
			}
			$target = $record['content']->getRedirectTarget();
			if ( $target !== null ) {
				if ( $target->isExternal() || $target->getNamespace() !== NS_MAIN || $target->getFragment() !== '' ) {
					return [ 'status' => 'invalid' ];
				}
				$title = $target;
				continue;
			}
			$template = TemplateSyntax::parse( $record['content']->getText() );
			if ( !$template || $template['start'] !== 0 || $template['name'] !== $config['argumentTemplate'] ) {
				return [ 'status' => 'invalid' ];
			}
			return [ 'status' => 'argument', 'title' => $title ] + $record;
		}
		return [ 'status' => 'invalid' ];
	}

	private static function item( array $argument ): array {
		$title = $argument['title'];
		$revision = $argument['revision'];
		return [
			'title' => $title->getPrefixedText(),
			'url' => $title->getLocalURL(),
			'selection' => $revision->getPageId() . ':' . $revision->getId(),
		];
	}

	/**
	 * The exact lookup does not depend on the search index. Similarity is a
	 * best-effort native title search, not semantic equivalence.
	 */
	public static function exact( IContextSource $context, string $query, array $parent ): array {
		$result = [ 'status' => 'invalid-title', 'exact' => null, 'similar' => [], 'searchAvailable' => true ];
		$title = self::title( trim( $query ) );
		if ( $title === null ) {
			return $result;
		}
		$config = $parent['config'];
		$result['status'] = 'missing';
		if ( !$context->getAuthority()->authorizeRead( 'read', $title ) ||
			$title->getArticleID( IDBAccessObject::READ_LATEST ) > 0 ) {
			$exact = self::resolveArgument( $context, $title, $config, IDBAccessObject::READ_LATEST );
			$result['status'] = $exact['status'] === 'argument' ? 'exact' : 'occupied';
			if ( $exact['status'] === 'argument' && !$exact['title']->equals( $parent['title'] ) ) {
				$result['exact'] = self::item( $exact );
			}
		}
		return $result;
	}

	public static function find( IContextSource $context, string $query, array $parent ): array {
		$result = self::exact( $context, $query, $parent );
		if ( $result['status'] !== 'missing' ) {
			return $result;
		}
		$config = $parent['config'];
		$services = MediaWikiServices::getInstance();
		// Treat text literally; do not allow arbitrary backend query operators.
		preg_match_all( '/[\p{L}\p{N}]+/u', $query, $words );
		$term = implode( ' ', $words[0] );
		if ( mb_strlen( $term ) < 3 ) {
			return $result;
		}
		try {
			$engine = $services->getSearchEngineFactory()->create();
			$engine->setNamespaces( [ NS_MAIN ] );
			$engine->setLimitOffset( self::SEARCH_LIMIT );
			$matches = $engine->searchTitle( $term );
			if ( !$matches instanceof \ISearchResultSet ) {
				$result['searchAvailable'] = false;
				return $result;
			}
			$db = $services->getConnectionProvider()->getReplicaDatabase();
			$category = ArgumentCategory::dbKey( $services->getMainConfig() );
			$seen = [];
			foreach ( array_slice( $matches->extractResults(), 0, self::SEARCH_LIMIT ) as $match ) {
				$candidate = $match->getTitle();
				if ( !$candidate || $candidate->isExternal() || $candidate->getNamespace() !== NS_MAIN ||
					!ArgumentCategory::containsPage( $db, $candidate->getArticleID(), $category ) ) {
					continue;
				}
				$argument = self::resolveArgument( $context, $candidate, $config, IDBAccessObject::READ_NORMAL );
				if ( $argument['status'] !== 'argument' || $argument['title']->equals( $parent['title'] ) ||
					isset( $seen[$argument['title']->getDBkey()] ) ) {
					continue;
				}
				$seen[$argument['title']->getDBkey()] = true;
				$result['similar'][] = self::item( $argument );
				if ( count( $result['similar'] ) >= self::LIMIT ) {
					break;
				}
			}
		} catch ( \Exception $e ) {
			// A broken index must never be reported as a successful negative search.
			$result['searchAvailable'] = false;
		}
		return $result;
	}
}
