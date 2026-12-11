<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\MediaWikiServices;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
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
	private const SEAL_VERSION = 1;
	private const SEAL_DOMAIN = 'Wikidebates-parent-file-retention-v1';

	/**
	 * Called only by strict publication, after the store has computed its
	 * final deadline. Never call this on an existing or retained entry.
	 * An installation without an adequate key stays strict-only.
	 */
	public static function publicationSeal( array $entry, string $kind, string $page,
		string $variant ): ?array {
		try {
			$config = MediaWikiServices::getInstance()->getMainConfig();
			$stamp = self::entryStamp( $entry, $kind );
			if ( $config->get( self::CONFIG ) !== true ||
				$config->get( GraphHtmlCache::CONFIG ) !== true || !GraphRenderCache::enabled() ||
				( $stamp['version'] ?? null ) !== GraphRenderCache::REVERSE_PROOF_VERSION ||
				array_key_exists( 'retention', $entry ) ) {
				return null;
			}
			$mac = self::mac( $entry, $kind, $page, $variant );
			return $mac === null ? null : [ 'version' => self::SEAL_VERSION, 'mac' => $mac ];
		} catch ( \Throwable $error ) {
			return null;
		}
	}

	/** The seal is in the atomic entry, never in the parser proof itself. */
	private static function entryStamp( array $entry, string $kind ): mixed {
		if ( $kind === 'html' ) {
			return $entry['reviewed_proof']['stamp'] ?? null;
		}
		if ( $kind === 'reading' && is_array( $entry['metadata'] ?? null ) ) {
			$direct = $entry['metadata']['_graph_cache'] ?? null;
			$derived = $entry['metadata']['_graph_html'] ?? null;
			return $derived === null ? $direct : ( $direct === null ? ( $derived['stamp'] ?? null ) : null );
		}
		return null;
	}

	private static function mac( array $entry, string $kind, string $page, string $variant ): ?string {
		$secret = MediaWikiServices::getInstance()->getMainConfig()->get( 'SecretKey' );
		if ( !is_string( $secret ) || strlen( $secret ) < 32 ||
			!in_array( $kind, [ 'html', 'reading' ], true ) || $page === '' || $variant === '' ||
			!is_string( $entry['body'] ?? null ) || !is_int( $entry['created'] ?? null ) ||
			!is_int( $entry['expires'] ?? null ) || $entry['created'] < 1 ||
			$entry['expires'] <= $entry['created'] || !is_array( $entry['identity'] ?? null ) ||
			!is_string( $entry['generation'] ?? null ) ||
			!preg_match( '/\A[a-f0-9]{32}\z/D', $entry['generation'] ) ||
			( $kind === 'html' && ( $entry['variant'] ?? null ) !== $variant ) ) {
			return null;
		}
		// Domain-separate the existing installation key. No key material,
		// proof or payload is written to a log or returned to the visitor.
		$key = hash_hmac( 'sha256', self::SEAL_DOMAIN, $secret, true );
		unset( $entry['retention'] );
		// Cover exact bytes without serializing large HTML a second time.
		// All remaining fields, including every original node, source/profile
		// proof, headers, identity and final deadline, are bound.
		$entry['body'] = hash( 'sha256', $entry['body'] );
		$payload = json_encode( [ self::SEAL_DOMAIN, WikiMap::getCurrentWikiId(),
			$kind, $page, $variant, $entry ],
			JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		return hash_hmac( 'sha256', $payload, $key );
	}

	/**
	 * The store has already validated identity, generation, TTL and variant.
	 * Legacy unsealed files can only use the original strict admission.
	 * A present but invalid seal is never treated as an unsealed legacy file.
	 */
	public static function fileAdmitted( array $entry, mixed $stamp, Title $title, array $identity,
		string $reason, string $kind, string $variant, bool $retain = true ): bool {
		try {
			if ( !is_int( $entry['expires'] ?? null ) || $entry['expires'] <= time() ||
				( $entry['identity'] ?? null ) !== $identity || self::entryStamp( $entry, $kind ) !== $stamp ) {
				return false;
			}
			$sealed = array_key_exists( 'retention', $entry );
			if ( $sealed ) {
				$seal = $entry['retention'];
				if ( !is_array( $seal ) || count( $seal ) !== 2 ||
					( $seal['version'] ?? null ) !== self::SEAL_VERSION ||
					!is_string( $seal['mac'] ?? null ) || !preg_match( '/\A[a-f0-9]{64}\z/D', $seal['mac'] ) ) {
					return false;
				}
				$mac = self::mac( $entry, $kind, $title->getPrefixedDBkey(), $variant );
				if ( $mac === null || !hash_equals( $mac, $seal['mac'] ) ) {
					return false;
				}
			}
			$id = (int)$identity['pageid'];
			$revision = (int)$identity['revision'];
			$touched = (string)$identity['touched'];
			return ( GraphRenderCache::admits( $stamp, $title, $id, $revision, $touched, $reason ) ||
				( $sealed && $retain && self::admitsStamp( $stamp, $title, $id, $revision, $touched, $reason ) ) ) &&
				$entry['expires'] > time();
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** Existing file replay ONLY; not valid as a new render/source proof. */
	private static function admitsStamp( mixed $stamp, Title $title, int $id, int $revision,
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
