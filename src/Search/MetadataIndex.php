<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\Wikidebates\PortalPages;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\SelectQueryBuilder;

/**
 * Shadow page-value index. No public API or production search uses it yet.
 * Field zero is a per-page observation marker, including empty projections.
 * All other rows are independent, literal page/value associations.
 */
final class MetadataIndex {
	public const TABLE = 'wk_page_metadata';
	public const VERSION = 2;
	public const FIELDS = [
		'keywords' => 1, 'authors' => 2, 'work' => 3, 'article' => 4,
		'publisher' => 5, 'place' => 6, 'site' => 7,
	];
	private const SCAN_CAP = 200000;

	public static function database(): IDatabase {
		return MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
	}

	public static function available( IDatabase $db ): bool {
		return $db->tableExists( self::TABLE, __METHOD__ );
	}

	private static function requireIndex( IDatabase $db ): void {
		if ( !self::available( $db ) ) {
			throw new \RuntimeException( 'Page metadata index is not installed' );
		}
	}

	private static function fieldId( string $field ): int {
		return self::FIELDS[$field] ?? throw new \InvalidArgumentException( 'Unknown metadata field' );
	}

	/** Search spelling only; retain punctuation, spaces and original stored value. */
	public static function fold( string $value ): string {
		if ( !mb_check_encoding( $value, 'UTF-8' ) ) {
			throw new \InvalidArgumentException( 'Invalid metadata encoding' );
		}
		$decomposed = \Normalizer::normalize( $value, \Normalizer::FORM_D );
		if ( $decomposed === false ) {
			throw new \InvalidArgumentException( 'Invalid metadata normalization' );
		}
		$folded = mb_convert_case( preg_replace( '/\p{Mn}+/u', '', $decomposed ), MB_CASE_FOLD, 'UTF-8' );
		$folded = \Normalizer::normalize( $folded, \Normalizer::FORM_C );
		if ( $folded === false || strlen( $folded ) > 12000 ) {
			throw new \InvalidArgumentException( 'Metadata search spelling exceeds bound' );
		}
		return $folded;
	}

	private static function source( IDatabase $db, int $pageId, bool $lock ): ?object {
		$query = $db->newSelectQueryBuilder()
			->select( [ 'page_id', 'page_namespace', 'page_title', 'page_latest', 'page_is_redirect' ] )
			->from( 'page' )->where( [ 'page_id' => $pageId ] )->caller( __METHOD__ );
		if ( $lock ) {
			$query->forUpdate();
		}
		return $query->fetchRow() ?: null;
	}

	private static function projection( ?object $page, string $language ): ?array {
		if ( !$page || (int)$page->page_namespace !== NS_MAIN ||
			(int)$page->page_is_redirect || (int)$page->page_latest <= 0 ) {
			return null;
		}
		$services = MediaWikiServices::getInstance();
		$title = Title::makeTitle( NS_MAIN, $page->page_title );
		$anonymous = $services->getUserFactory()->newAnonymous();
		if ( !$services->getPermissionManager()->userCan( 'read', $anonymous, $title ) ) {
			return null;
		}
		$revision = $services->getRevisionLookup()->getRevisionById(
			(int)$page->page_latest, IDBAccessObject::READ_LATEST
		);
		if ( !$revision || $revision->getPageId() !== (int)$page->page_id ||
			$revision->getVisibility() !== 0 ) {
			return null;
		}
		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		return $content instanceof WikitextContent ?
			MetadataProjection::extract( $content->getText(), $language ) : null;
	}

	private static function row( int $page, int $revision, int $field, string $value ): array {
		if ( strlen( $value ) > 4096 ) {
			throw new \RuntimeException( 'Metadata value exceeds schema bound' );
		}
		return [
			'wpm_page' => $page,
			'wpm_revision' => $revision,
			'wpm_version' => self::VERSION,
			'wpm_field' => $field,
			'wpm_hash' => hash( 'sha256', $field === 0 ? '' : $value ),
			'wpm_value' => $value,
			'wpm_fold' => $field === 0 ? '' : self::fold( $value ),
		];
	}

	private static function rows( int $page, int $revision, ?array $projection ): array {
		if ( $projection === null ) {
			return [];
		}
		// Marker records status and root kind, not unbounded diagnostic text.
		$marker = $projection['status'] . ':' . ( $projection['kind'] ?? '-' );
		$rows = [ self::row( $page, $revision, 0, $marker ) ];
		foreach ( $projection['values'] as $field => $values ) {
			$fieldId = self::fieldId( $field );
			foreach ( $values as $value ) {
				$rows[] = self::row( $page, $revision, $fieldId, $value );
			}
		}
		return $rows;
	}

	/** Read-only observation; not a certificate and not a production reader. */
	public static function preview( int $pageId, string $language ): ?array {
		return self::projection( self::source( self::database(), $pageId, false ), $language );
	}

	/**
	 * Atomic replacement from the CURRENT revision under the page-row lock.
	 * A delayed update never uses the triggering revision. Deleted, moved-out,
	 * redirected and nonpublic pages lose their derived rows.
	 */
	public static function refresh( int $pageId, string $language ): ?array {
		$db = self::database();
		if ( !self::available( $db ) ) {
			return null;
		}
		return $db->doAtomicSection( __METHOD__, static function () use ( $db, $pageId, $language ): ?array {
			$page = self::source( $db, $pageId, true );
			$projection = self::projection( $page, $language );
			$rows = $projection === null ? [] : self::rows( $pageId, (int)$page->page_latest, $projection );
			$db->delete( self::TABLE, [ 'wpm_page' => $pageId ], __METHOD__ );
			foreach ( array_chunk( $rows, 200 ) as $chunk ) {
				$db->insert( self::TABLE, $chunk, __METHOD__ );
			}
			return $projection;
		}, IDatabase::ATOMIC_CANCELABLE );
	}

	/**
	 * Shared current/public boundary. Categories are direct, not recursive.
	 * Category semantics must be checked against the real legacy consumers
	 * before any reader switch. No stale index revision is a candidate.
	 */
	private static function current( IDatabase $db, int $field, string $language, ?string $kind ): SelectQueryBuilder {
		$names = SearchCriteria::names( $language );
		if ( !in_array( $language, [ 'fr', 'en' ], true ) ||
			( $kind !== null && !in_array( $kind, [ 'arguments', 'debates' ], true ) ) ) {
			throw new \InvalidArgumentException( 'Invalid metadata page type or language' );
		}
		$categories = $kind === null ? [ $names['arguments'], $names['debates'] ] : [ $names[$kind] ];
		return $db->newSelectQueryBuilder()
			->select( [ 'p.page_id', 'p.page_title', 'p.page_namespace', 'p.page_latest',
				'p.page_is_redirect', 'm.wpm_value', 'm.wpm_fold', 'm.wpm_hash' ] )
			->from( self::TABLE, 'm' )
			->join( 'page', 'p', 'p.page_id = m.wpm_page AND p.page_latest = m.wpm_revision' )
			->join( 'revision', 'r', 'r.rev_id = p.page_latest AND r.rev_page = p.page_id' )
			->join( 'categorylinks', 'cl', 'cl.cl_from = p.page_id' )
			->where( [
				'm.wpm_version' => self::VERSION, 'm.wpm_field' => $field,
				'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0, 'r.rev_deleted' => 0,
				'cl.cl_to' => array_map( [ PortalPages::class, 'categoryKey' ], $categories ),
			] )->caller( __METHOD__ );
	}

	private static function readable( IContextSource $context ): callable {
		$services = MediaWikiServices::getInstance();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$permissions = $services->getPermissionManager();
		$checked = [];
		return static function ( object $row ) use ( $context, $anonymous, $permissions, &$checked ): bool {
			$id = (int)$row->page_id;
			if ( !array_key_exists( $id, $checked ) ) {
				$title = Title::newFromRow( $row );
				$checked[$id] = $title && $permissions->userCan( 'read', $anonymous, $title ) &&
					$context->getAuthority()->authorizeRead( 'read', $title );
			}
			return $checked[$id];
		};
	}

	/**
	 * Shadow single-field completion. A caller requests one extra distinct
	 * value to detect pagination. Prefix matching is literal, not a wildcard
	 * query. No catalogue or cache, and no title/author identity merging.
	 */
	public static function suggest( IContextSource $context, string $field, string $prefix, int $limit = 21 ): array {
		$fieldId = self::fieldId( $field );
		if ( $limit < 1 || $limit > 501 ) {
			throw new \InvalidArgumentException( 'Invalid metadata suggestion limit' );
		}
		if ( trim( $prefix ) === '' || strlen( $prefix ) > 1024 || !mb_check_encoding( $prefix, 'UTF-8' ) ||
			preg_match( '/\p{C}/u', $prefix ) ) {
			return [];
		}
		$prefix = self::fold( $prefix );
		if ( $prefix === '' ) {
			return [];
		}
		$db = self::database();
		self::requireIndex( $db );
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		$query = self::current( $db, $fieldId, $language, null )
			->andWhere( 'm.wpm_fold ' . $db->buildLike( $prefix, $db->anyString() ) )
			->orderBy( [ 'm.wpm_fold', 'm.wpm_value', 'p.page_id' ] )
			->limit( self::SCAN_CAP + 1 );
		$readable = self::readable( $context );
		$seen = [];
		$result = [];
		$scanned = 0;
		foreach ( $query->fetchResultSet() as $row ) {
			if ( ++$scanned > self::SCAN_CAP ) {
				throw new \RuntimeException( 'Metadata suggestion scan bound exceeded' );
			}
			// A DB collation must not broaden the explicitly folded prefix.
			if ( isset( $seen[$row->wpm_hash] ) || !str_starts_with( $row->wpm_fold, $prefix ) || !$readable( $row ) ) {
				continue;
			}
			$seen[$row->wpm_hash] = true;
			$result[] = $row->wpm_value;
			if ( count( $result ) >= $limit ) {
				break;
			}
		}
		return $result;
	}

	/** Exact, byte-preserving page lookup; no implicit case or accent merging. */
	public static function matchingIds( IContextSource $context, string $field, string $value, string $kind ): array {
		$fieldId = self::fieldId( $field );
		SearchCriteria::assertLiteral( $value );
		$db = self::database();
		self::requireIndex( $db );
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		$query = self::current( $db, $fieldId, $language, $kind )
			->andWhere( [ 'm.wpm_hash' => hash( 'sha256', $value ) ] )
			->orderBy( 'p.page_id' )->limit( self::SCAN_CAP + 1 );
		$readable = self::readable( $context );
		$ids = [];
		$scanned = 0;
		foreach ( $query->fetchResultSet() as $row ) {
			if ( ++$scanned > self::SCAN_CAP ) {
				throw new \RuntimeException( 'Metadata exact lookup scan bound exceeded' );
			}
			if ( $row->wpm_value === $value && $readable( $row ) ) {
				$ids[(int)$row->page_id] = true;
			}
		}
		return array_keys( $ids );
	}

	/**
	 * Bounded, internal comparison reader. This is deliberately not a
	 * production parser function: the coverage report must be examined
	 * before trusting the result. Membership is direct categorylinks;
	 * parity with SMW's configured category semantics remains a release gate.
	 */
	public static function searchShadow( IContextSource $context, SearchCriteria $criteria, string $mode ): array {
		return self::search( $context, $criteria, $mode, true );
	}

	/**
	 * Selective comparison reader. No public activation or continuous
	 * completeness claim. A scoped incomplete-marker probe is independent
	 * of the selected values; exact coverage counts remain an audit concern.
	 */
	public static function searchCandidate( IContextSource $context, SearchCriteria $criteria, string $mode ): array {
		return self::search( $context, $criteria, $mode, false );
	}

	private static function search( IContextSource $context, SearchCriteria $criteria, string $mode,
		bool $auditCoverage ): array {
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		if ( $criteria->language !== $language || !in_array( $language, [ 'fr', 'en' ], true ) ||
			!in_array( $criteria->type, [ 'arguments', 'debates' ], true ) ||
			!in_array( $mode, [ 'advanced', 'related', 'cloud' ], true ) ) {
			throw new \InvalidArgumentException( 'Invalid shadow metadata search' );
		}
		foreach ( [ $criteria->sections, $criteria->keywords, $criteria->authors ] as $values ) {
			if ( count( $values ) > 32 ) {
				throw new \InvalidArgumentException( 'Too many metadata search values' );
			}
			foreach ( $values as $value ) {
				SearchCriteria::assertLiteral( $value );
			}
		}
		$db = self::database();
		self::requireIndex( $db );
		// Read the page universe independently of indexed rows. An empty
		// or absent index must never masquerade as an empty search result.
		$query = $db->newSelectQueryBuilder()
			->select( [ 'p.page_id', 'p.page_title', 'p.page_namespace', 'p.page_latest',
				'p.page_is_redirect', 'marker' => 'm.wpm_value' ] )
			->from( 'page', 'p' )
			->join( 'revision', 'r', 'r.rev_id = p.page_latest AND r.rev_page = p.page_id' )
			->join( 'categorylinks', 'cl', 'cl.cl_from = p.page_id' )
			->leftJoin( self::TABLE, 'm', 'm.wpm_page = p.page_id AND m.wpm_revision = p.page_latest' .
				' AND m.wpm_field = 0 AND m.wpm_version = ' . self::VERSION .
				' AND m.wpm_hash = ' . $db->addQuotes( hash( 'sha256', '' ) ) )
			->where( [ 'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0, 'r.rev_deleted' => 0,
				'cl.cl_to' => PortalPages::categoryKey( $criteria->typeLabel() ) ] )
			->limit( self::SCAN_CAP + 1 )->caller( __METHOD__ );
		$sections = array_values( array_unique( array_map( [ PortalPages::class, 'categoryKey' ], $criteria->sections ) ) );
		if ( $sections && $mode === 'advanced' ) {
			$query->join( 'categorylinks', 's', 's.cl_from = p.page_id' )
				->andWhere( [ 's.cl_to' => $sections ] )->distinct();
		} else {
			foreach ( $sections as $i => $section ) {
				$alias = 's' . $i;
				$query->join( 'categorylinks', $alias, $alias . '.cl_from = p.page_id' )
					->andWhere( [ $alias . '.cl_to' => $section ] );
			}
		}
		$readable = self::readable( $context );
		$coverage = $auditCoverage ?
			[ 'eligible' => 0, 'complete' => 0, 'partial' => 0, 'missing' => 0, 'other' => 0 ] : null;
		$complete = true;
		$matches = self::filterRevisions( $db, $criteria, $mode );
		if ( !$auditCoverage && $matches !== null ) {
			// Check the entire category/section universe, not merely the
			// indexed matches. An unindexed page might have matched.
			$probe = clone $query;
			$probe->andWhere( '(m.wpm_value IS NULL OR m.wpm_value <> ' .
				$db->addQuotes( 'complete:' . $criteria->type ) . ')' );
			$scanned = 0;
			foreach ( $probe->fetchResultSet() as $row ) {
				if ( ++$scanned > self::SCAN_CAP ) {
					throw new \RuntimeException( 'Metadata coverage probe scan bound exceeded' );
				}
				if ( $readable( $row ) ) {
					$complete = false;
					break;
				}
			}
			// Avoid materializing the broad category for selective lookups.
			// A large match set remains a bounded scan, checked before ACLs.
			if ( $matches && count( $matches ) <= 1000 ) {
				$query->andWhere( [ 'p.page_id' => array_keys( $matches ) ] );
			}
		}
		$query->orderBy( [ 'p.page_title', 'p.page_id' ] );
		$pages = [];
		$seen = [];
		$scanned = 0;
		$rows = !$auditCoverage && $matches === [] ? [] : $query->fetchResultSet();
		foreach ( $rows as $row ) {
			if ( ++$scanned > self::SCAN_CAP ) {
				throw new \RuntimeException( 'Metadata candidate scan bound exceeded' );
			}
			$id = (int)$row->page_id;
			$revision = (int)$row->page_latest;
			$matched = $matches === null || ( $matches[$id] ?? null ) === $revision;
			if ( ( !$auditCoverage && !$matched ) || isset( $seen[$id] ) || !$readable( $row ) ) {
				continue;
			}
			$seen[$id] = true;
			$status = match ( $row->marker ) {
				'complete:' . $criteria->type => 'complete',
				'partial:' . $criteria->type => 'partial',
				null => 'missing',
				default => 'other',
			};
			$complete = $complete && $status === 'complete';
			if ( $auditCoverage ) {
				$coverage['eligible']++;
				$coverage[$status]++;
			}
			if ( $matched ) {
				$pages[$id] = [
					'id' => $id,
					'title' => str_replace( '_', ' ', $row->page_title ),
					'revision' => $revision,
				];
			}
		}

		$counts = [];
		if ( $mode !== 'advanced' && $pages ) {
			$query = self::current( $db, self::FIELDS['keywords'], $language, $criteria->type );
			// A selective filter uses a bounded IN list. Broad searches
			// make one field scan rather than thousands of small queries.
			if ( count( $pages ) <= 1000 ) {
				$query->andWhere( [ 'p.page_id' => array_keys( $pages ) ] );
			}
			$excluded = array_fill_keys( array_map( static fn ( string $value ): string =>
				hash( 'sha256', $value ), $criteria->keywords ), true );
			$scanned = 0;
			foreach ( $query->limit( self::SCAN_CAP + 1 )->fetchResultSet() as $row ) {
				if ( ++$scanned > self::SCAN_CAP ) {
					throw new \RuntimeException( 'Metadata keyword scan bound exceeded' );
				}
				$id = (int)$row->page_id;
				if ( !isset( $pages[$id] ) || $pages[$id]['revision'] !== (int)$row->page_latest ||
					isset( $excluded[$row->wpm_hash] ) ) {
					continue;
				}
				$counts[$row->wpm_hash] ??= [ 'keyword' => $row->wpm_value, 'pages' => 0 ];
				$counts[$row->wpm_hash]['pages']++;
			}
		}
		$counts = array_values( $counts );
		usort( $counts, static fn ( array $a, array $b ): int =>
			strcoll( $a['keyword'], $b['keyword'] ) ?: strcmp( $a['keyword'], $b['keyword'] ) );
		return [
			'authoritative' => false,
			'current_complete_markers' => $complete,
			'coverage' => $coverage,
			'count' => count( $pages ),
			'pages' => array_values( $pages ),
			'keywords' => $counts,
		];
	}
	/**
	 * One exact indexed lookup per filtered field, then intersect page/revision
	 * identities. Null means no selected value; an empty map means no match.
	 * These are internal candidates only: category, current revision and both
	 * read permissions are checked again before returning any result.
	 */
	private static function filterRevisions( IDatabase $db, SearchCriteria $criteria, string $mode ): ?array {
		$filters = [ 'keywords' => $criteria->keywords ];
		if ( $mode !== 'related' ) {
			$filters['authors'] = $criteria->authors;
		}
		$revisions = null;
		foreach ( $filters as $field => $values ) {
			if ( !$values ) {
				continue;
			}
			if ( $revisions === [] ) {
				break;
			}
			$wanted = [];
			foreach ( array_unique( $values, SORT_STRING ) as $value ) {
				$hash = hash( 'sha256', $value );
				if ( isset( $wanted[$hash] ) && $wanted[$hash] !== $value ) {
					throw new \RuntimeException( 'Metadata hash collision' );
				}
				$wanted[$hash] = $value;
			}
			$matches = [];
			$rows = self::current( $db, self::fieldId( $field ), $criteria->language, $criteria->type )
				->andWhere( [ 'm.wpm_hash' => array_keys( $wanted ) ] )
				->limit( self::SCAN_CAP + 1 )->fetchResultSet();
			$scanned = 0;
			foreach ( $rows as $row ) {
				if ( ++$scanned > self::SCAN_CAP ) {
					throw new \RuntimeException( 'Metadata filter scan bound exceeded' );
				}
				$id = (int)$row->page_id;
				$revision = (int)$row->page_latest;
				if ( ( $revisions === null || ( $revisions[$id] ?? null ) === $revision ) &&
					( $wanted[$row->wpm_hash] ?? null ) === $row->wpm_value ) {
					$matches[$id][$revision][$row->wpm_hash] = true;
				}
			}
			$revisions = [];
			foreach ( $matches as $id => $byRevision ) {
				foreach ( $byRevision as $revision => $hashes ) {
					if ( count( $hashes ) === count( $wanted ) ) {
						$revisions[$id] = (int)$revision;
					}
				}
			}
		}
		return $revisions;
	}

}
