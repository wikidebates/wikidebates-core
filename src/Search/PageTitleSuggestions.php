<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\Wikidebates\PortalPages;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;

/**
 * Literal title completion for forms, independent of SMW and CirrusSearch.
 * Direct category membership supplies candidates, never the displayed title.
 * This provider is not wired to production forms until legacy parity is audited.
 */
final class PageTitleSuggestions {
	private const BATCH_SIZE = 200;
	private const MAX_SCAN = 100000;

	private static function fold( string $value ): string {
		$normalized = \Normalizer::normalize( $value, \Normalizer::FORM_D );
		return mb_strtolower( preg_replace( '/\p{Mn}+/u', '', $normalized ?: $value ), 'UTF-8' );
	}

	/**
	 * Return at most $limit canonical titles. A caller that needs a truncation
	 * indicator requests one extra result. No result or permission cache.
	 */
	public static function find( IContextSource $context, string $kind, string $prefix, int $limit = 21 ): array {
		if ( !in_array( $kind, [ 'arguments', 'debates' ], true ) || $limit < 1 || $limit > 501 ) {
			throw new \InvalidArgumentException( 'Invalid page title suggestion source or limit' );
		}
		if ( $prefix === '' || !mb_check_encoding( $prefix, 'UTF-8' ) || strlen( $prefix ) > 255 ||
			trim( str_replace( '_', ' ', $prefix ) ) === '' || preg_match( '/\p{C}/u', $prefix ) ) {
			return [];
		}
		$prefix = str_replace( ' ', '_', \Normalizer::normalize( $prefix, \Normalizer::FORM_C ) ?: $prefix );
		$foldedPrefix = self::fold( $prefix );
		$services = MediaWikiServices::getInstance();
		$lang = $services->getContentLanguage()->getCode();
		if ( !in_array( $lang, [ 'fr', 'en' ], true ) ) {
			throw new \InvalidArgumentException( 'Unsupported content language' );
		}
		$category = PortalPages::categoryKey( SearchCriteria::names( $lang )[$kind] );
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$permissions = $services->getPermissionManager();
		$public = static fn ( Title $title ): bool => $permissions->userCan( 'read', $anonymous, $title ) &&
			$context->getAuthority()->authorizeRead( 'read', $title );
		$values = [];
		$seen = [];
		$checked = [];
		// Canonical prefix matches precede supplemental direct redirect aliases.
		foreach ( [ false, true ] as $aliases ) {
			$cursor = null;
			$scanned = 0;
			do {
				$query = $db->newSelectQueryBuilder()
					->select( [ 'p.page_id', 'p.page_title', 'p.page_namespace', 'p.page_latest',
						'p.page_touched', 'p.page_is_redirect' ] )
					->from( 'page', 'p' )
					->join( 'revision', 'r', 'r.rev_id = p.page_latest AND r.rev_page = p.page_id' )
					->where( [ 'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => (int)$aliases ] )
					->andWhere( '(r.rev_deleted & ' . RevisionRecord::DELETED_TEXT . ') = 0' )
					->orderBy( 'p.page_title' )->limit( self::BATCH_SIZE )->caller( __METHOD__ );
				if ( $aliases ) {
					$query->select( [ 'target_title' => 't.page_title', 'target_id' => 't.page_id' ] )
						->join( 'redirect', 'd', 'd.rd_from = p.page_id' )
						->join( 'page', 't', 't.page_namespace = d.rd_namespace AND t.page_title = d.rd_title' )
						->join( 'categorylinks', 'cl', 'cl.cl_from = t.page_id' )
						->andWhere( [ 'd.rd_namespace' => NS_MAIN, 't.page_is_redirect' => 0 ] )
						->andWhere( '(d.rd_interwiki IS NULL OR d.rd_interwiki = ' . $db->addQuotes( '' ) . ')' )
						->andWhere( '(d.rd_fragment IS NULL OR d.rd_fragment = ' . $db->addQuotes( '' ) . ')' );
				} else {
					$query->join( 'categorylinks', 'cl', 'cl.cl_from = p.page_id' );
				}
				$query->andWhere( [ 'cl.cl_to' => $category ] );
				if ( $db->getType() === 'mysql' ) {
					// MediaWiki titles use a binary column. Explicit collation is
					// required for French accents and case; buildLike escapes wildcards.
					$query->andWhere( 'CONVERT(p.page_title USING utf8mb4) COLLATE utf8mb4_unicode_ci' .
						$db->buildLike( $prefix, $db->anyString() ) );
				}
				if ( $cursor !== null ) {
					$query->andWhere( 'p.page_title > ' . $db->addQuotes( $cursor ) );
				}
				$rows = $query->fetchResultSet();
				$count = 0;
				foreach ( $rows as $row ) {
					$count++;
					if ( ++$scanned > self::MAX_SCAN ) {
						throw new \RuntimeException( 'Page title suggestion scan bound exceeded' );
					}
					$cursor = $row->page_title;
					// SQLite has no Unicode accent-insensitive LIKE. Filter the
					// bounded category scan in PHP in the disposable test backend.
					if ( $db->getType() !== 'mysql' &&
						!str_starts_with( self::fold( $cursor ), $foldedPrefix ) ) {
						continue;
					}
					$title = Title::newFromRow( $row );
					if ( !$title || !$public( $title ) ) {
						continue;
					}
					if ( $aliases ) {
						// Recheck both the current redirect content and public
						// target: a stale redirect table row is not evidence.
						$source = PublicSearchPage::read( $services, $context, $anonymous, $title, $checked );
						$target = $source ? $source['content']->getRedirectTarget() : null;
						if ( !$source || $source['id'] !== (int)$row->page_id || !$target ||
							$target->isExternal() || $target->getFragment() !== '' ||
							$target->getNamespace() !== NS_MAIN || $target->getDBkey() !== $row->target_title ) {
							continue;
						}
						$record = PortalPages::read( $services, [ (int)$row->target_id ], SearchCriteria::names( $lang )[$kind], true )[(int)$row->target_id] ?? null;
						if ( !$record || !$record['title']->equals( $target ) || !$public( $record['title'] ) ) {
							continue;
						}
						$title = $record['title'];
					}
					$key = $title->getDBkey();
					if ( isset( $seen[$key] ) ) {
						continue;
					}
					$seen[$key] = true;
					$values[] = $title->getText();
					if ( count( $values ) >= $limit ) {
						return $values;
					}
				}
			} while ( $count === self::BATCH_SIZE );
		}
		return $values;
	}
}
