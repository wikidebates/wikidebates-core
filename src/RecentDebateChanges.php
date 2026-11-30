<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Extension\DebatePHP\DatabaseFailure;
use Parser;
use PPFrame;
use Title;
use Wikimedia\ObjectCache\WANObjectCache;

class RecentDebateChanges {

	private const DEFAULT_LIMIT = 100;
	private const MAX_LIMIT = 200;
	private const BREADCRUMB_SEPARATOR = '⟭';
	private const CACHE_TTL = 60;

	public static function register( Parser $parser ): void {
		$parser->setFunctionHook(
			'recentdebatechanges',
			[ self::class, 'render' ],
			Parser::SFH_OBJECT_ARGS
		);
	}

	public static function render( Parser $parser, PPFrame $frame, array $args ): string {
		try {
			// The data cache below owns freshness. A parser cache on top of it
			// could otherwise retain an already 60-second-old result for longer.
			$parser->getOutput()->updateCacheExpiry( 0 );
			$params = self::parseArgs( $frame, $args );

			$page = trim( (string)( $params['page'] ?? '' ) );
			$limit = (int)( $params['limit'] ?? self::DEFAULT_LIMIT );

			if ( $page === '' ) {
				$title = $parser->getTitle();
				$page = $title ? $title->getPrefixedText() : '';
			}

			if ( $page === '' ) {
				return self::makeError( 'wikidebates-recent-changes-error-no-page' );
			}

			if ( $limit < 1 ) {
				$limit = 1;
			} elseif ( $limit > self::MAX_LIMIT ) {
				$limit = self::MAX_LIMIT;
			}

			$items = self::fetchRecentChanges( $page, $limit );

			if ( is_string( $items ) ) {
				return $items;
			}

			// Recheck public page and revision access even on a warm data cache.
			$items = self::applyPublicRevisionVisibility( $items );
			if ( !$items ) {
				return '<div class="aucun-contenu">'
					. htmlspecialchars( self::msg( 'wikidebates-recent-changes-none' ) )
					. '</div>';
			}

			$out = [];
			$out[] = '<ul class="onglet-externe">';

			foreach ( $items as $item ) {
				$line = '<li>';
				$line .= self::makeWikiLink( $item['title'], $item['title'] );

				if ( $item['summary'] !== '' ) {
					$line .= ' : ' . htmlspecialchars( $item['summary'] );
				}

				$authorDate = self::msg(
					'wikidebates-recent-changes-author-date',
					$item['user_page'] === ''
						? htmlspecialchars( $item['user_label'] )
						: self::makeWikiLink( $item['user_page'], $item['user_label'] ),
					$item['date_text']
				);
				$line .= ' (' . $authorDate . ')';

				$historyLabel = self::msg( 'wikidebates-recent-changes-history' );
				$line .= ' ([[Special:History/' . str_replace( ' ', '_', $item['title'] ) . '|' . $historyLabel . ']])';

				if ( $item['argument_concerne'] !== '' ) {
					$relatedArgument = self::msg(
						'wikidebates-recent-changes-related-argument',
						self::makeWikiLink( $item['argument_concerne'], $item['argument_concerne'] )
					);
					$line .= ' (' . $relatedArgument . ')';
				}

				$line .= '</li>';
				$out[] = $line;
			}

			$out[] = '</ul>';

			return implode( "\n", $out );

		} catch ( \Throwable $e ) {
			DatabaseFailure::rethrow( $e );
			if ( function_exists( 'wfDebugLog' ) ) {
				wfDebugLog( 'Wikidebates', 'Recent contributions error: ' . get_class( $e ) );
			}
			// In normal MediaWiki execution a localized public message is available.
			// Isolated PHP doubles do not load Message or MediaWikiServices.
			return function_exists( 'wfMessage' )
				? self::makeError( 'wikidebates-recent-changes-error-internal' )
				: '<div class="error">Recent contributions unavailable.</div>';
		}
	}

	private static function parseArgs( PPFrame $frame, array $args ): array {
		$out = [];

		foreach ( $args as $key => $value ) {
			if ( is_string( $key ) ) {
				$out[strtolower( trim( $key ) )] = trim( (string)$frame->expand( $value ) );
				continue;
			}

			$expanded = trim( (string)$frame->expand( $value ) );

			if ( $expanded === '' ) {
				continue;
			}

			$pos = strpos( $expanded, '=' );

			if ( $pos === false ) {
				continue;
			}

			$name = strtolower( trim( substr( $expanded, 0, $pos ) ) );
			$val = trim( substr( $expanded, $pos + 1 ) );

			if ( $name !== '' ) {
				$out[$name] = $val;
			}
		}

		return $out;
	}

	private static function fetchRecentChanges( string $debatePage, int $limit ): array|string {
		$title = Title::newFromText( $debatePage );

		if ( !$title || !$title->canExist() || $title->isExternal() ) {
			return self::makeError( 'wikidebates-recent-changes-error-invalid-title' );
		}
		if ( !\MediaWiki\Registration\ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ) ) {
			return self::makeError( 'wikidebates-recent-changes-error-no-debate-id' );
		}

		$services = MediaWikiServices::getInstance();
		// The result is public even when requested by a privileged visitor.
		if ( !$services->getPermissionManager()->userCan(
			'read', $services->getUserFactory()->newAnonymous(), $title
		) ) {
			return [];
		}
		$cache = $services->getMainWANObjectCache();
		$key = $cache->makeKey(
			'wikidebates', 'recent-debate-changes', 'v3',
			$title->getPrefixedDBkey(), $services->getContentLanguage()->getCode(), $limit
		);

		return $cache->getWithSetCallback(
			$key,
			self::CACHE_TTL,
			static function ( $oldValue, &$ttl ) use ( $title, $limit ) {
				$items = self::queryRecentChanges( $title, $limit );
				if ( is_string( $items ) ) {
					// Do not cache errors (for example, SMW setup still in progress).
					$ttl = WANObjectCache::TTL_UNCACHEABLE;
				}
				return $items;
			}
		);
	}

	private static function queryRecentChanges( Title $title, int $limit ): array|string {
		$dbr = MediaWikiServices::getInstance()
			->getDBLoadBalancerFactory()
			->getReplicaDatabase();

		$debateId = self::findSmwObjectId(
			$dbr,
			$title->getDBkey(),
			$title->getNamespace()
		);

		if ( !$debateId ) {
			return self::makeError( 'wikidebates-recent-changes-error-no-debate-id' );
		}

		$names = \MediaWiki\Extension\DebatePHP\MessageCatalog::siteNames(
			MediaWikiServices::getInstance()->getContentLanguage()->getCode(),
			[ 'wikidebates-recent-changes-parent-property', 'wikidebates-recent-changes-breadcrumb-property' ]
		);
		$parentPropertyLabel = $names['wikidebates-recent-changes-parent-property'];
		$breadcrumbPropertyLabel = $names['wikidebates-recent-changes-breadcrumb-property'];

		$propertyIds = self::findPropertyIds( $dbr, [
			'parent' => $parentPropertyLabel,
			'breadcrumb' => $breadcrumbPropertyLabel
		] );
		$parentPropertyIds = $propertyIds['parent'];
		$breadcrumbPropertyIds = $propertyIds['breadcrumb'];

		if ( !$parentPropertyIds ) {
			return self::makeError(
				'wikidebates-recent-changes-error-no-semantic-property',
				$parentPropertyLabel
			);
		}

		$rows = [];
		$childIds = [];
		$latestHuman = RecentEditPolicy::latestHumanRevisionSQL( $dbr, 'page', RecentEditPolicy::botActorIds( $dbr ) );
		$res = $dbr->newSelectQueryBuilder()
			->select( [
				'child_id'		=> 'child_ids.smw_id',
				'child_title'	=> 'child_ids.smw_title',
				'child_ns'		=> 'child_ids.smw_namespace',
				'rev_timestamp'	=> 'rev.rev_timestamp',
				'rev_id'		=> 'rev.rev_id',
				'rev_deleted'	=> 'rev.rev_deleted',
				'actor_name'	=> 'actor.actor_name',
				'comment_text'	=> 'comment_store.comment_text'
			] )
			->from( 'smw_di_wikipage' )
			->join(
				'smw_object_ids',
				'child_ids',
				'child_ids.smw_id = smw_di_wikipage.s_id'
			)
			->join(
				'page',
				'page',
				'page.page_namespace = child_ids.smw_namespace AND page.page_title = child_ids.smw_title'
			)
			->join(
				'revision',
				'rev',
				'rev.rev_id = (' . $latestHuman . ')'
			)
			->join( 'revision', 'current_rev', 'current_rev.rev_id = page.page_latest' )
			->leftJoin(
				'actor',
				'actor',
				'actor.actor_id = rev.rev_actor'
			)
			->leftJoin(
				'comment',
				'comment_store',
				'comment_store.comment_id = rev.rev_comment_id'
			)
			->where( [
				'smw_di_wikipage.o_id' => $debateId,
				'smw_di_wikipage.p_id' => $parentPropertyIds
			] )
			->andWhere( [ 'page.page_is_redirect' => 0 ] )
			->andWhere( '(current_rev.rev_deleted & ' . RevisionRecord::DELETED_TEXT . ') = 0' )
			->orderBy( 'rev.rev_timestamp', 'DESC' )
			->orderBy( 'child_ids.smw_id', 'ASC' )
			->limit( $limit )
			->fetchResultSet();

		foreach ( $res as $row ) {
			$childId = (int)( $row->child_id ?? 0 );

			if ( !$childId ) {
				continue;
			}

			$rows[] = $row;
			$childIds[] = $childId;
		}

		if ( !$rows ) {
			return [];
		}

		$breadcrumbsById = self::fetchBreadcrumbsBySubjectIds(
			$dbr,
			$childIds,
			$breadcrumbPropertyIds
		);

		$lang = MediaWikiServices::getInstance()->getContentLanguage();
		$items = [];

		foreach ( $rows as $row ) {
			$childTitle = Title::makeTitleSafe(
				(int)$row->child_ns,
				(string)$row->child_title
			);

			if ( !$childTitle ) {
				continue;
			}

			// Never store already-hidden user names or comments in the shared cache.
			$deleted = (int)( $row->rev_deleted ?? ( RevisionRecord::DELETED_USER | RevisionRecord::DELETED_COMMENT ) );
			$userName = ( $deleted & RevisionRecord::DELETED_USER ) === 0
				? trim( (string)( $row->actor_name ?? '' ) ) : '';

			$timestamp = (string)( $row->rev_timestamp ?? '' );
			$dateText = $timestamp !== ''
				? $lang->date( $timestamp, false )
				: '';

			$childId = (int)( $row->child_id ?? 0 );
			$breadcrumb = trim( (string)( $breadcrumbsById[$childId] ?? '' ) );
			$argumentConcerne = self::extractArgumentConcerne( $breadcrumb );

			$items[] = [
				'title'				=> $childTitle->getPrefixedText(),
				'revision_id'		=> (int)( $row->rev_id ?? 0 ),
				'user_page'			=> $userName !== '' ? self::normalizeUserPage( $userName ) : '',
				'user_label'		=> $userName !== '' ? self::normalizeUserLabel( $userName ) : self::msg( 'wikidebates-recent-changes-hidden-author' ),
				'date_text'			=> $dateText,
				'summary'			=> ( $deleted & RevisionRecord::DELETED_COMMENT ) === 0
					? trim( (string)( $row->comment_text ?? '' ) ) : '',
				'argument_concerne'	=> $argumentConcerne
			];

			if ( count( $items ) >= $limit ) {
				break;
			}
		}

		return $items;
	}

	/**
	 * Cached rows can outlive moves, deletion, read restrictions and RevisionDelete.
	 * Recheck the PRIMARY page identity and public access before displaying any row.
	 * Keep metadata-only revision suppression separate from hidden source text.
	 */
	private static function applyPublicRevisionVisibility( array $items ): array {
		if ( !$items ) { return []; }
		$revisionIds = array_values( array_unique( array_filter( array_map(
			static fn( array $item ): int => (int)( $item['revision_id'] ?? 0 ), $items
		) ) ) );
		if ( !$revisionIds ) { return []; }
		$services = MediaWikiServices::getInstance();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$visibility = [];
		try {
			$dbw = $services->getConnectionProvider()->getPrimaryDatabase();
			$res = $dbw->newSelectQueryBuilder()
				->select( [ 'rev_id' => 'shown.rev_id', 'rev_deleted' => 'shown.rev_deleted', 'page_id', 'page_namespace',
					'page_title', 'page_latest', 'page_touched', 'page_is_redirect' ] )
				->from( 'revision', 'shown' )
				->join( 'page', null, 'page_id = shown.rev_page' )
				->join( 'revision', 'current_rev', 'current_rev.rev_id = page_latest' )
				->where( [ 'shown.rev_id' => $revisionIds, 'page_is_redirect' => 0 ] )
				->andWhere( '(current_rev.rev_deleted & ' . RevisionRecord::DELETED_TEXT . ') = 0' )
				->caller( __METHOD__ )
				->fetchResultSet();
			foreach ( $res as $row ) {
				// Semantic membership and breadcrumbs derive from the source text.
				if ( (int)$row->rev_deleted & RevisionRecord::DELETED_TEXT ) {
					continue;
				}
				$title = Title::newFromRow( $row );
				if ( !$title || $title->getArticleID() !== (int)$row->page_id ||
					!$permissions->userCan( 'read', $anonymous, $title ) ) {
					continue;
				}
				$visibility[(int)$row->rev_id] = [
					'title' => $title->getPrefixedText(), 'flags' => (int)$row->rev_deleted
				];
			}
		} catch ( \Throwable $e ) {
			wfDebugLog( 'Wikidebates', 'Revision visibility lookup failed: ' . get_class( $e ) );
			return [];
		}

		$public = [];
		foreach ( $items as $item ) {
			$visible = $visibility[(int)( $item['revision_id'] ?? 0 )] ?? null;
			if ( !$visible || $visible['title'] !== $item['title'] ) {
				continue;
			}
			$flags = $visible['flags'];
			if ( $flags & RevisionRecord::DELETED_USER ) {
				$item['user_page'] = '';
				$item['user_label'] = self::msg( 'wikidebates-recent-changes-hidden-author' );
			}
			if ( $flags & RevisionRecord::DELETED_COMMENT ) {
				$item['summary'] = '';
			}
			if ( $item['argument_concerne'] !== '' ) {
				$related = Title::newFromText( $item['argument_concerne'] );
				if ( !$related || !$related->canExist() || $related->isExternal() ||
					!$permissions->userCan( 'read', $anonymous, $related ) ) {
					$item['argument_concerne'] = '';
				}
			}
			$public[] = $item;
		}
		return $public;
	}

	private static function fetchBreadcrumbsBySubjectIds( $dbr, array $subjectIds, array $breadcrumbPropertyIds ): array {
		$subjectIds = array_values(
			array_unique(
				array_map(
					'intval',
					$subjectIds
				)
			)
		);

		$breadcrumbPropertyIds = array_values(
			array_unique(
				array_map(
					'intval',
					$breadcrumbPropertyIds
				)
			)
		);

		if ( !$subjectIds || !$breadcrumbPropertyIds ) {
			return [];
		}

		$res = $dbr->newSelectQueryBuilder()
			->select( [
				's_id',
				'o_blob',
				'o_hash'
			] )
			->from( 'smw_di_blob' )
			->where( [
				's_id' => $subjectIds,
				'p_id' => $breadcrumbPropertyIds
			] )
			->fetchResultSet();

		$out = [];

		foreach ( $res as $row ) {
			$sid = (int)( $row->s_id ?? 0 );

			if ( !$sid ) {
				continue;
			}

			$value = '';

			if ( isset( $row->o_blob ) && $row->o_blob !== null && $row->o_blob !== '' ) {
				$value = (string)$row->o_blob;
			} elseif ( isset( $row->o_hash ) && $row->o_hash !== null && $row->o_hash !== '' ) {
				$value = (string)$row->o_hash;
			}

			$value = trim( $value );

			if ( $value !== '' ) {
				$out[$sid] = $value;
			}
		}

		return $out;
	}

	private static function findSmwObjectId( $dbr, string $dbKey, int $namespace ): ?int {
		$row = $dbr->newSelectQueryBuilder()
			->select( [ 'smw_id' ] )
			->from( 'smw_object_ids' )
			->where( [
				'smw_title' => $dbKey,
				'smw_namespace' => $namespace
			] )
			->fetchRow();

		if ( !$row || !isset( $row->smw_id ) ) {
			return null;
		}

		return (int)$row->smw_id;
	}

	/** Resolve all required SMW property IDs in one query, retaining each label's group. */
	private static function findPropertyIds( $dbr, array $labels ): array {
		$ids = array_fill_keys( array_keys( $labels ), [] );
		$keysByTitle = [];

		foreach ( $labels as $key => $label ) {
			$propertyTitle = Title::newFromText( $label, SMW_NS_PROPERTY );
			if ( $propertyTitle ) {
				$keysByTitle[$propertyTitle->getDBkey()][] = $key;
			}
		}

		if ( !$keysByTitle ) {
			return $ids;
		}

		$res = $dbr->newSelectQueryBuilder()
			->select( [ 'smw_title', 'smw_id' ] )
			->from( 'smw_object_ids' )
			->where( [
				'smw_namespace' => SMW_NS_PROPERTY,
				'smw_title' => array_map( 'strval', array_keys( $keysByTitle ) )
			] )
			->caller( __METHOD__ )
			->fetchResultSet();

		foreach ( $res as $row ) {
			foreach ( $keysByTitle[$row->smw_title] ?? [] as $key ) {
				$ids[$key][] = (int)$row->smw_id;
			}
		}

		return $ids;
	}

	private static function extractArgumentConcerne( string $breadcrumb ): string {
		if ( $breadcrumb === '' ) {
			return '';
		}

		$parts = array_map(
			static function ( $part ) {
				return trim( $part );
			},
			explode( self::BREADCRUMB_SEPARATOR, $breadcrumb )
		);

		if ( count( $parts ) > 2 && $parts[1] !== '' ) {
			return $parts[1];
		}

		return '';
	}

	private static function normalizeUserPage( string $userName ): string {
		$userLabel = self::normalizeUserLabel( $userName );
		$userTitle = Title::makeTitleSafe( NS_USER, $userLabel );

		return $userTitle ? $userTitle->getPrefixedText() : $userLabel;
	}

	private static function normalizeUserLabel( string $userName ): string {
		return preg_replace( '/^(Utilisateur:|User:)/u', '', trim( $userName ) );
	}

	private static function msg( string $key, ...$params ): string {
		return wfMessage( $key, ...$params )
			->inLanguage( MediaWikiServices::getInstance()->getContentLanguage() )
			->text();
	}

	private static function makeError( string $key, ...$params ): string {
		return '<div class="error">'
			. htmlspecialchars( self::msg( $key, ...$params ) )
			. '</div>';
	}

	private static function makeWikiLink( string $target, string $label ): string {
		return '[[' . $target . '|' . $label . ']]';
	}
}
