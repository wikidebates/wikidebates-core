<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * An optional, separate admission rule for an existing anonymous file only.
 *
 * The caller must already have checked the stored identity (including touched,
 * generation, epochs and request/profile), expiry, private-store integrity and
 * the original strict publication provenance. This class never certifies a
 * render, renews a lifetime, changes a file, or authorizes ParserCache.
 *
 * A complete closed reverse witness can describe older public relationships.
 * Retain those bytes only when all originally witnessed source revisions
 * remain public, the subject itself is unchanged, and the same reviewed
 * contract has a live clean newer generation. Other dependency invalidation
 * and publication checks are deliberately unchanged.
 */
final class GraphFileRetention {
	public const CONFIG = 'WikidebatesNativeGraphParentFileRetention';
	private const MAX_NODES = 2000;

	/** Existing file replay ONLY; not valid as a new render/source proof. */
	public static function admits( mixed $stamp, Title $title, int $id, int $revision,
		string $touched, string $reason ): bool {
		try {
			$services = MediaWikiServices::getInstance();
			$config = $services->getMainConfig();
			if ( $config->get( self::CONFIG ) !== true ||
				$config->get( GraphHtmlCache::CONFIG ) !== true || !GraphRenderCache::enabled() ||
				!is_array( $stamp ) || count( $stamp ) !== 11 ||
				!$title->canExist() || $title->isExternal() || $title->getNamespace() !== NS_MAIN ||
				$id < 1 || $revision < 1 || !preg_match( '/\A[0-9]{14}\z/D', $touched ) ||
				!in_array( $reason, [ 'page-view', GraphRenderCache::API_REASON ], true ) ||
				( $stamp['version'] ?? null ) !== GraphRenderCache::REVERSE_PROOF_VERSION ||
				( $stamp['namespace'] ?? null ) !== NS_MAIN ||
				( $stamp['title'] ?? null ) !== $title->getDBkey() ||
				( $stamp['revision'] ?? null ) !== $revision || ( $stamp['reason'] ?? null ) !== $reason ||
				!is_int( $stamp['epoch'] ?? null ) || $stamp['epoch'] < 1 ||
				!is_int( $stamp['valid_until'] ?? null ) || $stamp['valid_until'] < 1 ||
				!array_key_exists( 'recent_sample', $stamp ) || $stamp['recent_sample'] !== null ||
				!is_string( $stamp['reverse_sha256'] ?? null ) ||
				!preg_match( '/\A[a-f0-9]{64}\z/D', $stamp['reverse_sha256'] ) ||
				( $nodes = self::nodes( $stamp['nodes'] ?? null ) ) === null ) {
				return false;
			}
			$subject = $nodes[$id] ?? null;
			if ( $subject === null || $subject['title'] !== $title->getDBkey() ||
				$subject['revision'] !== $revision ) {
				return false;
			}
			$language = $services->getContentLanguage()->getCode();
			$contract = GraphReadReview::configuredContract( $language );
			if ( $contract === null || ( $stamp['contract'] ?? null ) !== $contract ) {
				return false;
			}
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
			if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
				return false;
			}
			$epoch = self::liveEpoch( $db, $contract );
			if ( $epoch <= $stamp['epoch'] ) {
				return false;
			}
			$before = self::observe( $db, $nodes, $id, $revision, $touched, $contract, $epoch );
			if ( $before === null ) {
				return false;
			}
			$anonymous = $services->getUserFactory()->newAnonymous();
			$permissions = $services->getPermissionManager();
			foreach ( $before as [ $name ] ) {
				$source = Title::makeTitleSafe( NS_MAIN, $name );
				if ( !$source || $source->getDBkey() !== $name ||
					!$permissions->userCan( 'read', $anonymous, $source ) ) {
					return false;
				}
			}
			// Recheck both historical and current rows after permission hooks;
			// a newly suppressed old revision must not survive the replay.
			return GraphReadReview::configuredContract( $language ) === $contract &&
				self::observe( $db, $nodes, $id, $revision, $touched, $contract, $epoch ) === $before &&
				self::liveEpoch( $db, $contract ) === $epoch &&
				!$db->trxLevel() && !$db->getFlag( IDatabase::DBO_TRX );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	private static function nodes( mixed $nodes ): ?array {
		if ( !is_array( $nodes ) || !array_is_list( $nodes ) || $nodes === [] ||
			count( $nodes ) > self::MAX_NODES ) {
			return null;
		}
		$result = [];
		foreach ( $nodes as $node ) {
			if ( !is_array( $node ) || count( $node ) !== 3 ||
				!is_int( $node['id'] ?? null ) || $node['id'] < 1 || $node['id'] > 4294967295 ||
				!is_int( $node['revision'] ?? null ) || $node['revision'] < 1 ||
				!is_string( $node['title'] ?? null ) || $node['title'] === '' ||
				strlen( $node['title'] ) > 255 || isset( $result[$node['id']] ) ) {
				return null;
			}
			$result[$node['id']] = $node;
		}
		ksort( $result, SORT_NUMERIC );
		return $result;
	}

	private static function liveEpoch( IDatabase $db, string $contract ): int {
		return (int)$db->newSelectQueryBuilder()->select( 'wagc_generation' )
			->from( GraphChangeJournal::TABLE )->where( [
				'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0,
				GraphChangeJournal::fencePredicate( $db, $contract, time() ),
			] )->caller( __METHOD__ )->fetchField();
	}

	private static function observe( IDatabase $db, array $nodes, int $id, int $revision,
		string $touched, string $contract, int $epoch ): ?array {
		$seen = [];
		foreach ( array_chunk( $nodes, 250, true ) as $chunk ) {
			$rows = $db->newSelectQueryBuilder()->select( [
				'p.page_id', 'p.page_title', 'p.page_latest', 'p.page_touched', 'r_old.rev_id',
			] )->from( 'page', 'p' )
				->join( 'revision', 'r_live', 'r_live.rev_id=p.page_latest AND r_live.rev_page=p.page_id' )
				->join( 'revision', 'r_old', 'r_old.rev_page=p.page_id' )
				->where( [
					'p.page_id' => array_keys( $chunk ), 'p.page_namespace' => NS_MAIN,
					'p.page_is_redirect' => 0, 'p.page_content_model' => 'wikitext',
					'r_live.rev_deleted' => 0, 'r_old.rev_deleted' => 0,
					'r_old.rev_id' => array_column( $chunk, 'revision' ),
					GraphChangeJournal::fencePredicate( $db, $contract, time(), $epoch ),
				] )->caller( __METHOD__ )->fetchResultSet();
			foreach ( $rows as $row ) {
				$nodeId = (int)$row->page_id;
				$node = $chunk[$nodeId] ?? null;
				if ( !$node || isset( $seen[$nodeId] ) || $node['title'] !== $row->page_title ||
					$node['revision'] !== (int)$row->rev_id ||
					( $nodeId === $id && ( (int)$row->page_latest !== $revision ||
						(string)$row->page_touched !== $touched ) ) ) {
					return null;
				}
				$seen[$nodeId] = [ $row->page_title, (int)$row->page_latest, (string)$row->page_touched ];
			}
		}
		ksort( $seen, SORT_NUMERIC );
		return count( $seen ) === count( $nodes ) ? $seen : null;
	}
}
