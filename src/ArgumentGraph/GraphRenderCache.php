<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\Reading\GraphFileRetention;
use MediaWiki\Extension\Wikidebates\RecentDebatePortal;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Registration\ExtensionRegistry;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\ILoadBalancer;

/**
 * Cache provenance for the reviewed no-SMW renderer. A cache entry is not
 * read authority: revalidate its complete witness on the primary before
 * use. Never purge/touch pages as a consequence of a graph repair.
 */
final class GraphRenderCache {
	public const CONFIG = 'WikidebatesNativeGraphCacheReuse';
	public const DATA_KEY = 'wikidebates-graph-render-cache-v1';
	// Keep the data key and v2 reader for exact-generation proofs. Only
	// v3 adds the complete reverse witness needed to cross generations.
	public const PROOF_VERSION = 2;
	public const REVERSE_PROOF_VERSION = 3;
	public const SEMANTIC_PROOF_VERSION = 4;
	public const SEMANTIC_CONFIG = 'WikidebatesNativeGraphSemanticCacheReuse';
	public const API_REASON = 'wikidebates-current-api-parse';
	private const MAX_NODES = 2000;

	public static function enabled(): bool {
		return GraphReadReview::enabled() &&
			MediaWikiServices::getInstance()->getMainConfig()->get( self::CONFIG ) === true &&
			!ExtensionRegistry::getInstance()->isLoaded( 'SemanticMediaWiki' ) &&
			!ExtensionRegistry::getInstance()->isLoaded( 'SemanticResultFormats' );
	}

	/** Staged opt-in: the historical-file policy intentionally permits old
	 * relationships. Do not mix it with this current-navigation contract.
	 */
	public static function semanticEnabled(): bool {
		$config = MediaWikiServices::getInstance()->getMainConfig();
		return self::enabled() && $config->get( self::SEMANTIC_CONFIG ) === true &&
			$config->get( GraphFileRetention::CONFIG ) !== true;
	}

	private static function subject( Parser $parser ): ?array {
		$title = $parser->getTitle();
		$revision = $parser->getRevisionId();
		$reason = $parser->getOptions()->getRenderReason();
		if ( !$title || !$title->canExist() || $title->isExternal() ||
			!is_int( $revision ) || $revision < 1 || $parser->getOutputType() !== Parser::OT_HTML ||
			$parser->getOptions()->getIsPreview() ||
			!in_array( $reason, [ 'page-view', self::API_REASON ], true ) ) {
			return null;
		}
		return [ 'namespace' => $title->getNamespace(), 'title' => $title->getDBkey(),
			'revision' => $revision, 'reason' => $reason ];
	}

	public static function block( Parser $parser ): void {
		$output = $parser->getOutput();
		$output->setExtensionData( self::DATA_KEY, [ 'status' => 'blocked' ] );
		$output->updateCacheExpiry( 0 );
	}

	/** Validate and canonicalize an entire permission witness, not only visible links. */
	private static function nodes( mixed $nodes ): ?array {
		if ( !is_array( $nodes ) || !array_is_list( $nodes ) || count( $nodes ) > self::MAX_NODES ) {
			return null;
		}
		$byId = [];
		foreach ( $nodes as $node ) {
			if ( !is_array( $node ) || count( $node ) !== 3 ||
				!is_int( $node['id'] ?? null ) || $node['id'] < 1 || $node['id'] > 4294967295 ||
				!is_int( $node['revision'] ?? null ) || $node['revision'] < 1 ||
				!is_string( $node['title'] ?? null ) || $node['title'] === '' || strlen( $node['title'] ) > 255 ||
				isset( $byId[$node['id']] ) ) {
				return null;
			}
			$byId[$node['id']] = [ 'id' => $node['id'], 'title' => $node['title'], 'revision' => $node['revision'] ];
		}
		ksort( $byId, SORT_NUMERIC );
		return $byId;
	}

	private static function reverseProof( array $stamp ): bool {
		return count( $stamp ) === 11 && ( ( $stamp['version'] ?? null ) === self::REVERSE_PROOF_VERSION ||
			( ( $stamp['version'] ?? null ) === self::SEMANTIC_PROOF_VERSION && self::semanticEnabled() ) ) &&
			is_string( $stamp['reverse_sha256'] ?? null ) &&
			preg_match( '/\A[a-f0-9]{64}\z/D', $stamp['reverse_sha256'] ) === 1;
	}

	private static function proofShape( array $stamp ): bool {
		return ( count( $stamp ) === 10 && ( $stamp['version'] ?? null ) === self::PROOF_VERSION ) ||
			self::reverseProof( $stamp );
	}

	/**
	 * Called only by successful, complete graph readers. Multiple reads on
	 * one page must agree on the exact epoch and every overlapping node.
	 * An oversize/mixed/unsupported witness is safe to render but not cache.
	 */
	public static function record( Parser $parser, string $contract, int $epoch, int $until, array $witness,
		?string $recentSample = null, bool $closedReverse = false ): bool {
		$subject = self::subject( $parser );
		$nodes = self::nodes( $witness );
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		if ( !self::enabled() || !$subject || $nodes === null || $epoch < 1 || $until <= time() ||
			$contract !== GraphReadReview::configuredContract( $language ) ||
			( $recentSample !== null && !preg_match( '/^[0-9a-f]{64}$/D', $recentSample ) ) ) {
			self::block( $parser );
			return false;
		}
		$output = $parser->getOutput();
		$previous = $output->getExtensionData( self::DATA_KEY );
		$stamp = $subject + [ 'version' => self::PROOF_VERSION, 'contract' => $contract,
			'epoch' => $epoch, 'valid_until' => $until,
			'nodes' => array_values( $nodes ), 'recent_sample' => $recentSample ];
		if ( $previous !== null ) {
			if ( !is_array( $previous ) || !self::proofShape( $previous ) ||
				array_diff_assoc( $subject, array_intersect_key( $previous, $subject ) ) ||
				( $previous['contract'] ?? null ) !== $contract || ( $previous['epoch'] ?? null ) !== $epoch ||
				!is_int( $previous['valid_until'] ?? null ) || $previous['valid_until'] <= time() ||
				( $old = self::nodes( $previous['nodes'] ?? null ) ) === null ) {
				self::block( $parser );
				return false;
			}
			$oldSample = $previous['recent_sample'] ?? null;
			if ( $oldSample !== null && $recentSample !== null && $oldSample !== $recentSample ) {
				self::block( $parser );
				return false;
			}
			$stamp['recent_sample'] = $recentSample ?? $oldSample;
			foreach ( $old as $id => $node ) {
				if ( isset( $nodes[$id] ) && $nodes[$id] !== $node ) {
					self::block( $parser );
					return false;
				}
				$nodes[$id] = $node;
			}
			if ( count( $nodes ) > self::MAX_NODES ) {
				self::block( $parser );
				return false;
			}
			ksort( $nodes, SORT_NUMERIC );
			$stamp['nodes'] = array_values( $nodes );
			$stamp['valid_until'] = min( $until, $previous['valid_until'] );
		}
		// Only an explicitly complete reverse reader
		// can certify a cross-generation witness. One unsupported reader,
		// including the recent ranking, keeps the combined proof epoch-bound.
		// Failure to obtain the extra proof does not shorten cache expiry.
		if ( $closedReverse && $stamp['recent_sample'] === null && $nodes !== [] &&
			( $previous === null || self::reverseProof( $previous ) ) ) {
			try {
				$db = MediaWikiServices::getInstance()->getDBLoadBalancer()->getConnection(
					ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
				$semantic = self::semanticEnabled();
				$digest = GraphReverseCacheWitness::digest( $db, $nodes, $language, $contract, $epoch, $semantic );
				if ( $digest !== null && GraphReadReview::currentEpochMatches( $contract, $epoch,
					$stamp['valid_until'] ) ) {
					$stamp['version'] = $semantic ? self::SEMANTIC_PROOF_VERSION : self::REVERSE_PROOF_VERSION;
					$stamp['reverse_sha256'] = $digest;
				}
			} catch ( \Throwable $error ) {
				// Retain the existing exact-generation proof, never a partial digest.
			}
		}
		$output->setExtensionData( self::DATA_KEY, $stamp );
		// valid_until describes the original live observation, not the age
		// of the bytes. Preserve independent ParserOutput expiry limits.
		return true;
	}

	/**
	 * Certify graph-independent outputs only after an eligible complete
	 * render. Every reviewed graph call must record or block its output;
	 * private projection, preview and other parse reasons never get this
	 * marker. The reviewed deployment must keep that call-site invariant.
	 */
	public static function onParserAfterParse( $parser, &$text, $stripState ): void {
		if ( !self::enabled() || !( $subject = self::subject( $parser ) ) ) {
			return;
		}
		$output = $parser->getOutput();
		if ( $output->getExtensionData( self::DATA_KEY ) !== null || !$output->isCacheable() ) {
			return;
		}
		$contract = GraphReadReview::configuredContract(
			MediaWikiServices::getInstance()->getContentLanguage()->getCode() );
		if ( $contract === null || $output->getExtensionData( GraphNavigationCache::DATA_KEY ) !== null ) {
			self::block( $parser );
			return;
		}
		$output->setExtensionData( self::DATA_KEY, $subject + [
			'version' => self::PROOF_VERSION, 'contract' => $contract, 'epoch' => null,
			'valid_until' => null, 'nodes' => [], 'recent_sample' => null,
		] );
	}

	/**
	 * A fresh, bounded primary read. Neutral entries need only the outer
	 * page's current identity and permission, not a clean graph. Graph
	 * entries additionally check each witnessed current staged revision
	 * and anonymous permission, then the exact clean epoch again.
	 */
	public static function admits( mixed $stamp, Title $title, int $id, int $revision,
		string $touched, string $reason ): bool {
		if ( !self::enabled() || !is_array( $stamp ) || !self::proofShape( $stamp ) ||
			!$title->canExist() || $title->isExternal() || $id < 1 || $revision < 1 ||
			!preg_match( '/^[0-9]{14}$/D', $touched ) ||
			!in_array( $reason, [ 'page-view', self::API_REASON ], true ) ||
			( $stamp['namespace'] ?? null ) !== $title->getNamespace() ||
			( $stamp['title'] ?? null ) !== $title->getDBkey() ||
			( $stamp['revision'] ?? null ) !== $revision || ( $stamp['reason'] ?? null ) !== $reason ||
			!array_key_exists( 'epoch', $stamp ) || !array_key_exists( 'valid_until', $stamp ) ||
			!array_key_exists( 'recent_sample', $stamp ) ||
			( $nodes = self::nodes( $stamp['nodes'] ?? null ) ) === null ) {
			return false;
		}
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$contract = GraphReadReview::configuredContract( $language );
		if ( $contract === null || ( $stamp['contract'] ?? null ) !== $contract ) {
			return false;
		}
		$epoch = $stamp['epoch'];
		$until = $stamp['valid_until'];
		$recentSample = $stamp['recent_sample'];
		$reverse = self::reverseProof( $stamp );
		$semantic = ( $stamp['version'] ?? null ) === self::SEMANTIC_PROOF_VERSION;
		if ( $semantic && ( !isset( $nodes[$id] ) || $nodes[$id]['title'] !== $title->getDBkey() ||
			$nodes[$id]['revision'] !== $revision ) ) {
			return false;
		}
		if ( $reverse && ( $epoch === null || $nodes === [] || $recentSample !== null ) ) {
			return false;
		}
		if ( ( $recentSample !== null && ( !is_string( $recentSample ) ||
				!preg_match( '/^[0-9a-f]{64}$/D', $recentSample ) ) ) ||
			( $epoch === null ? ( $until !== null || $nodes !== [] || $recentSample !== null ) :
				( !is_int( $epoch ) || $epoch < 1 || !is_int( $until ) || $until < 1 ) ) ) {
			return false;
		}
		try {
			$db = $services->getDBLoadBalancer()->getConnection(
				ILoadBalancer::DB_PRIMARY, [], false, ILoadBalancer::CONN_TRX_AUTOCOMMIT );
			if ( $db->getType() !== 'mysql' || $db->getReferenceRole() !== ILoadBalancer::DB_PRIMARY ||
				$db->trxLevel() || $db->getFlag( IDatabase::DBO_TRX ) ) {
				return false;
			}
			$permissions = $services->getPermissionManager();
			$anonymous = $services->getUserFactory()->newAnonymous();
			$viewer = $semantic ? RequestContext::getMain()->getAuthority() : null;
			$conditions = [
				'p.page_id' => $id, 'p.page_namespace' => $title->getNamespace(),
				'p.page_title' => $title->getDBkey(), 'p.page_latest' => $revision,
				'p.page_touched' => $touched, 'p.page_is_redirect' => 0, 'r.rev_deleted' => 0,
			];
			if ( $epoch !== null ) {
				$conditions[] = GraphChangeJournal::fencePredicate( $db, $contract, time(), $epoch );
			}
			$findSubject = static fn ( array $where ) => $db->newSelectQueryBuilder()->select( 'p.page_id' )
				->from( 'page', 'p' )->join( 'revision', 'r', 'r.rev_id=p.page_latest AND r.rev_page=p.page_id' )
				->where( $where )->caller( __METHOD__ )->fetchField();
			$matched = $findSubject( $conditions );
			if ( (int)$matched !== $id && $semantic ) {
				// The v4 proof was minted only by a complete clean reader.
				// Recheck old/new adjacency on a current clean or independently
				// sealed unaffected scope. It must not be interpreted as v3.
				array_pop( $conditions );
				return self::admitsChangedSemantic( $db, $stamp, $nodes, $id,
					$conditions, $language, $contract );
			}
			// Ordinary hits keep the original exact-epoch query and perform
			// no adjacency read. A v2 proof is never promoted on replay.
			if ( (int)$matched !== $id && $reverse ) {
				$current = (int)$db->newSelectQueryBuilder()->select( 'wagc_generation' )
					->from( GraphChangeJournal::TABLE )->where( [
						'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0,
						GraphChangeJournal::fencePredicate( $db, $contract, time() ),
					] )->caller( __METHOD__ )->fetchField();
				if ( $current <= $epoch ) {
					return false;
				}
				$digest = GraphReverseCacheWitness::digest( $db, $nodes, $language, $contract, $current );
				if ( $digest === null || !hash_equals( $stamp['reverse_sha256'], $digest ) ) {
					return false;
				}
				$epoch = $current;
				array_pop( $conditions );
				$conditions[] = GraphChangeJournal::fencePredicate( $db, $contract, time(), $epoch );
				$matched = $findSubject( $conditions );
			}
			if ( (int)$matched !== $id || !$permissions->userCan( 'read', $anonymous, $title ) ||
				( $viewer !== null && !$viewer->authorizeRead( 'read', $title ) ) ) {
				return false;
			}
			foreach ( array_chunk( $nodes, 250, true ) as $chunk ) {
				$seen = [];
				$rows = $db->newSelectQueryBuilder()->select( [ 'g.wagp_page', 'g.wagp_title', 'g.wagp_revision' ] )
					->from( GraphStore::PAGES, 'g' )
					->join( 'page', 'p', 'p.page_id=g.wagp_page' )
					->join( 'revision', 'r', 'r.rev_id=p.page_latest AND r.rev_page=p.page_id' )
					->where( [
						'g.wagp_page' => array_keys( $chunk ), 'g.wagp_language' => $language,
						'g.wagp_format' => ArgumentMapProjection::DATA_KEY, 'g.wagp_status' => 'candidate',
						'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 0,
						'p.page_content_model' => 'wikitext', 'r.rev_deleted' => 0,
						'p.page_latest=g.wagp_revision', 'p.page_title=g.wagp_title', 'p.page_touched=g.wagp_touched',
						'g.wagp_valid_until>' . $db->addQuotes( time() ),
						GraphChangeJournal::fencePredicate( $db, $contract, time(), $epoch ),
					] )->caller( __METHOD__ )->fetchResultSet();
				foreach ( $rows as $row ) {
					$nodeId = (int)$row->wagp_page;
					$node = $chunk[$nodeId] ?? null;
					$nodeTitle = Title::makeTitleSafe( NS_MAIN, $row->wagp_title );
					if ( !$node || $node['title'] !== $row->wagp_title ||
						$node['revision'] !== (int)$row->wagp_revision || !$nodeTitle ||
						$nodeTitle->getDBkey() !== $row->wagp_title ||
						!$permissions->userCan( 'read', $anonymous, $nodeTitle ) ||
						( $viewer !== null && !$viewer->authorizeRead( 'read', $nodeTitle ) ) ) {
						return false;
					}
					$seen[$nodeId] = true;
				}
				if ( count( $seen ) !== count( $chunk ) ) {
					return false;
				}
			}
			if ( $recentSample !== null ) {
				// Permissions and bot eligibility can change without an
				// argument-graph mutation. Recheck sample membership/order,
				// not just the previously selected public ancestors.
				$sources = [];
				foreach ( RecentDebatePortal::scanHumanSourceRows( $services,
					RecentDebatePortal::names( $language ), 500, $db ) as $source ) {
					$sources[] = $source;
					if ( count( $sources ) === 250 ) {
						break;
					}
				}
				if ( GraphRecentDebates::sampleDigest( $sources ) !== $recentSample ) {
					return false;
				}
			}
			// Check the outer identity again after permission hooks and all
			// batches; the last statement observes the same clean epoch.
			if ( $epoch !== null ) {
				array_pop( $conditions );
				$conditions[] = GraphChangeJournal::fencePredicate( $db, $contract, time(), $epoch );
			}
			$query = $db->newSelectQueryBuilder()->select( 'p.page_id' )->from( 'page', 'p' )
				->join( 'revision', 'r', 'r.rev_id=p.page_latest AND r.rev_page=p.page_id' );
			if ( $epoch !== null ) {
				// Read the live deadline in the same final statement. The old
				// witness deadline can no longer protect a slow final query.
				$query->join( GraphChangeJournal::TABLE, 'c', "c.wagc_namespace=-1 AND c.wagc_title='' AND c.wagc_page=0" )
					->select( [ 'p.page_id', 'c.wagc_valid_until' ] );
			}
			$matched = $query->where( $conditions )->caller( __METHOD__ )->fetchRow();
			return $matched && (int)$matched->page_id === $id && !$db->trxLevel() &&
				( $epoch === null || (int)$matched->wagc_valid_until > time() );
		} catch ( \Throwable $error ) {
			return false;
		}
	}

	/** Existing complete reverse proof only. No repair, traversal, or new
	 * cache authority while pending. Recheck exact pending coverage at the
	 * final primary read; the digest alone is never authorization.
	 */
	private static function admitsChangedSemantic( IDatabase $db, array $stamp, array $nodes,
		int $id, array $conditions, string $language, string $contract ): bool {
		$now = time();
		$epoch = (int)$db->newSelectQueryBuilder()->select( 'wagc_generation' )
			->from( GraphChangeJournal::TABLE )->where( [
				'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0,
				GraphChangeJournal::fencePredicate( $db, $contract, $now ),
			] )->caller( __METHOD__ )->fetchField();
		$scope = null;
		if ( $epoch < 1 ) {
			if ( !GraphScopedNavigationProof::enabledForContract( $contract ) ) {
				return false;
			}
			$scope = GraphScopedNavigationProof::load( $db, $contract, time() );
			if ( $scope === null || !isset( $scope['index_seal'], $scope['publication'] ) ) {
				return false;
			}
			$epoch = $scope['epoch'];
		}
		if ( $epoch < $stamp['epoch'] ) {
			return false;
		}
		$digest = GraphReverseCacheWitness::digest( $db, $nodes, $language, $contract, $epoch,
			true, $scope, $id );
		if ( $digest === null || !hash_equals( $stamp['reverse_sha256'], $digest ) ) {
			return false;
		}
		$services = MediaWikiServices::getInstance();
		$permissions = $services->getPermissionManager();
		$anonymous = $services->getUserFactory()->newAnonymous();
		$viewer = RequestContext::getMain()->getAuthority();
		foreach ( $nodes as $node ) {
			$nodeTitle = Title::makeTitleSafe( NS_MAIN, $node['title'] );
			if ( !$nodeTitle || $nodeTitle->getDBkey() !== $node['title'] ||
				!$permissions->userCan( 'read', $anonymous, $nodeTitle ) ||
				!$viewer->authorizeRead( 'read', $nodeTitle ) ) {
				return false;
			}
		}
		$now = time();
		$conditions[] = $scope === null ? GraphChangeJournal::fencePredicate( $db, $contract, $now, $epoch ) :
			GraphScopedNavigationProof::predicate( $db, $id, $contract, $scope, $now, true );
		$matched = $db->newSelectQueryBuilder()->select( [ 'p.page_id', 'c.wagc_valid_until' ] )
			->from( 'page', 'p' )->join( 'revision', 'r', 'rev_id=p.page_latest AND rev_page=p.page_id' )
			->join( GraphChangeJournal::TABLE, 'c', "c.wagc_namespace=-1 AND c.wagc_title='' AND c.wagc_page=0" )
			->where( $conditions )->caller( __METHOD__ )->fetchRow();
		return $matched && (int)$matched->page_id === $id && !$db->trxLevel() &&
			( $scope === null ? (int)$matched->wagc_valid_until : $scope['valid_until'] ) > time();
	}
}
