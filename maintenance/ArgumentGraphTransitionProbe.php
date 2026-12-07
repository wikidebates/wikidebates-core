<?php

use MediaWiki\Extension\DebatePHP\ArgumentContext;
use MediaWiki\Extension\DebatePHP\ArgumentRenderer;
use MediaWiki\Extension\DebatePHP\EmptyParentQuery;
use MediaWiki\Extension\DebatePHP\MediaWikiContext;
use MediaWiki\Extension\DebatePHP\NativeSemanticApi;
use MediaWiki\Extension\DebatePHP\ParentNavigation;
use MediaWiki\Extension\DebatePHP\ParentRelations;
use MediaWiki\Extension\DebatePHP\SemanticReadResult;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphParentNavigation;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStoredAudit;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;

/**
 * Diagnostic legacy reader: execute the actual renderer's parent and
 * breadcrumb selection methods, NOT the full renderer or semantic writes.
 */
final class ArgumentGraphLegacyNavigationProbe extends ArgumentRenderer {
	private int $queries = 0;
	private int $cached = 0;
	private bool $truncated = false;

	public function __construct( ArgumentContext $context, private Closure $query ) {
		parent::__construct( $context );
	}

	protected function readSemantic( array $query, string $origin ): SemanticReadResult {
		$this->queries++;
		$observed = ( $this->query )( $query, $origin );
		$this->cached += (int)$observed['cached'];
		$this->truncated = $this->truncated || $observed['truncated'];
		return $observed['result'];
	}

	public function observe( string $title, string $language ): array {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) || !$this->hasSMW() ||
			$this->smwSafeTitle( $title ) !== $title || strpbrk( $title, "*?\\#" ) !== false ||
			str_contains( $title, '⟭' ) || str_contains( $title, '::' ) || preg_match( '/^[!~+\-]/', $title ) ) {
			return [ 'status' => 'legacy-unavailable' ];
		}
		$this->queries = $this->cached = 0;
		$this->truncated = false;
		$this->SMW_TITLES_CACHE = $this->cacheMake( 250 );
		$properties = [];
		foreach ( [ 'arg_pro', 'arg_con', 'justif', 'obj', 'breadcrumb' ] as $key ) {
			$properties['prop_' . $key] = $this->L( $language, 'props', $key );
		}
		if ( in_array( '', $properties, true ) ) {
			return [ 'status' => 'legacy-unavailable' ];
		}
		$cache = new ParentRelations();
		$pv = [ 'rawTitle' => $title ];
		$cats = [];
		$this->ensureBreadcrumbSelection( $pv, $cache, $cats, $language, $properties );
		$this->ensureDebateParents( $pv, $cache, $properties );
		$this->ensureArgumentParents( $pv, $cache, $properties );
		return [
			'status' => $this->truncated ? 'legacy-truncated' : 'observed',
			'queries' => $this->queries, 'cached_queries' => $this->cached,
			'navigation' => new ParentNavigation( $cache->proDebates, $cache->conDebates,
				$cache->justificationParents, $cache->objectionParents,
				$cache->breadcrumbChains, $cache->breadcrumbDebates ),
		];
	}
}

final class ArgumentGraphTransitionProbe {
	/**
	 * Bounded, deterministic, spread-out selection by numeric page ID.
	 * Empty ID ranges are not silently replaced by the first pages.
	 */
	public static function sample( IDatabase $db, string $language, int $perKind ): array {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) || $perKind < 1 || $perKind > 30 ) {
			throw new InvalidArgumentException( 'Invalid transition sample bounds' );
		}
		$samples = [];
		foreach ( [ 0, RelationRows::DEBATE, RelationRows::ARGUMENT ] as $kind ) {
			$conditions = [ 'wagp_kind' => $kind, 'wagp_language' => $language ];
			$row = $db->newSelectQueryBuilder()->select( [ 'lo' => 'MIN(wagp_page)', 'hi' => 'MAX(wagp_page)' ] )
				->from( GraphStore::PAGES )->where( $conditions )->caller( __METHOD__ )->fetchRow();
			$samples[$kind] = [];
			if ( !$row || $row->lo === null || $row->hi === null ) {
				continue;
			}
			$lo = (int)$row->lo;
			$width = (int)$row->hi - $lo + 1;
			$n = min( $perKind, $width );
			for ( $i = 0; $i < $n; $i++ ) {
				$start = $lo + intdiv( $i * $width, $n );
				$end = $lo + intdiv( ( $i + 1 ) * $width, $n ) - 1;
				$id = $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
					->where( $conditions )->andWhere( [ $db->expr( 'wagp_page', '>=', $start ),
						$db->expr( 'wagp_page', '<=', $end ) ] )->orderBy( 'wagp_page' )
					->limit( 1 )->caller( __METHOD__ )->fetchField();
				if ( $id !== false ) {
					$samples[$kind][] = (int)$id;
				}
			}
		}
		return $samples;
	}

	/** Preserve literal chains and ordering differences; do not normalize away mismatches. */
	public static function compare( ParentNavigation $legacy, ParentNavigation $native ): array {
		$fields = [];
		$exact = $sameMembers = true;
		foreach ( get_object_vars( $legacy ) as $key => $left ) {
			$right = $native->$key;
			$ordered = $left === $right;
			$a = $left;
			$b = $right;
			sort( $a, SORT_STRING );
			sort( $b, SORT_STRING );
			$members = $a === $b;
			$fields[$key] = [ 'legacy_count' => count( $left ), 'native_count' => count( $right ),
				'exact' => $ordered, 'same_members' => $members ];
			$exact = $exact && $ordered;
			$sameMembers = $sameMembers && $members;
		}
		return [ 'status' => $exact ? 'exact' : ( $sameMembers ? 'order-only' : 'different' ), 'fields' => $fields ];
	}

	/**
	 * Bounded, ID-only evidence for differing navigation lists. The
	 * resolver must return only verified publicly readable page IDs.
	 * A valid staged path is not a production freshness certificate.
	 */
	public static function explainDifferences( ParentNavigation $legacy, ParentNavigation $native,
		int $subject, array $roots, callable $resolve, callable $hasEdge ): array {
		$comparison = self::compare( $legacy, $native );
		$describe = static function ( string $value, bool $chain ) use ( $resolve, $roots, $subject, $hasEdge ): array {
			$parts = $chain ? explode( '⟭', $value ) : [ $value ];
			if ( count( $parts ) > 32 ) {
				return [ 'status' => 'path-budget' ];
			}
			$ids = array_map( $resolve, $parts );
			if ( in_array( null, $ids, true ) ) {
				return [ 'status' => 'title-unavailable', 'page_ids' => $ids ];
			}
			if ( !$chain ) {
				return [ 'status' => 'public-title', 'page_ids' => $ids ];
			}
			$root = $ids[0];
			$length = count( $ids ) - 1;
			$result = [ 'page_ids' => $ids, 'edges' => $length,
				'graph_root_distance' => $roots[$root] ?? null ];
			if ( !$length || $ids[$length] !== $subject ) {
				return [ 'status' => 'wrong-subject-or-empty-path' ] + $result;
			}
			for ( $i = 0; $i < $length; $i++ ) {
				if ( !$hasEdge( $ids[$i], $ids[$i + 1] ) ) {
					return [ 'status' => 'missing-staged-edge', 'edge_index' => $i ] + $result;
				}
			}
			if ( !isset( $roots[$root] ) ) {
				return [ 'status' => 'not-observed-debate-root' ] + $result;
			}
			return [ 'status' => $length === $roots[$root] ? 'staged-shortest-path' : 'staged-longer-path' ] + $result;
		};
		$details = [];
		foreach ( $comparison['fields'] as $field => $summary ) {
			if ( $summary['exact'] ) {
				continue;
			}
			foreach ( [ 'legacy' => $legacy, 'native' => $native ] as $reader => $navigation ) {
				$values = $navigation->$field;
				$details[$field][$reader] = [
					'truncated' => count( $values ) > 20,
					'entries' => array_map( static fn ( string $value ): array =>
						$describe( $value, $field === 'breadcrumbChains' ), array_slice( $values, 0, 20 ) ),
				];
			}
		}
		return $details;
	}

	private static function compareSubject( IDatabase $db, int $id, string $language ): array {
		$row = $db->newSelectQueryBuilder()->select( [ 'wagp_title', 'wagp_revision' ] )
			->from( GraphStore::PAGES )->where( [ 'wagp_page' => $id, 'wagp_kind' => RelationRows::ARGUMENT ] )
			->caller( __METHOD__ )->fetchRow();
		if ( !$row ) {
			return [ 'status' => 'subject-unavailable' ];
		}
		$title = Title::makeTitle( NS_MAIN, $row->wagp_title );
		$identity = AnonymousCacheSafety::forTitle( $title );
		if ( !$identity || $identity['pageId'] !== $id || $identity['revisionId'] !== (int)$row->wagp_revision ) {
			return [ 'status' => 'subject-unavailable' ];
		}
		$start = hrtime( true );
		$native = GraphParentNavigation::observe( $db, $id, $language, 10000 );
		$nativeMs = round( ( hrtime( true ) - $start ) / 1e6, 3 );
		if ( $native['status'] !== 'candidate' ) {
			return [ 'status' => 'native-unavailable', 'native_reason' => $native['reason'] ?? 'unknown' ];
		}
		if ( !NativeSemanticApi::available() ) {
			return [ 'status' => 'legacy-unavailable' ];
		}
		$start = hrtime( true );
		$parser = MediaWikiServices::getInstance()->getParserFactory()->create();
		$parser->startExternalParse( $title, ParserOptions::newFromAnon(), Parser::OT_HTML, true,
			$identity['revisionId'] );
		$context = new MediaWikiContext( $parser, $parser->getPreprocessor()->newFrame(), [], false, null, 'Argument' );
		try {
			$store = \SMW\Services\ServicesFactory::getInstance()->getStore();
			$probe = new ArgumentGraphLegacyNavigationProbe( $context,
				static function ( array $query, string $origin ) use ( $store ): array {
					$result = NativeSemanticApi::query( $store, array_values( $query ), null, $origin );
					if ( $result->getErrors() ) {
						throw new RuntimeException( 'Legacy semantic query returned errors' );
					}
					$rows = NativeSemanticApi::format( $result );
					return [ 'result' => new SemanticReadResult( SemanticReadResult::values( $rows ),
						$rows === null && EmptyParentQuery::certified( $result, $query ) ),
						'cached' => $result->isFromCache(), 'truncated' => $result->hasFurtherResults() ];
				} );
			$legacy = $probe->observe( $title->getPrefixedText(), $language );
		} catch ( \Throwable $error ) {
			// Never expose raw query/exception text; do not count a failed
			// legacy read as a successful empty answer.
			return [ 'status' => 'legacy-error', 'error_class' => get_class( $error ) ];
		}
		$timing = [ 'native_ms' => $nativeMs, 'legacy_ms' => round( ( hrtime( true ) - $start ) / 1e6, 3 ),
			'legacy_queries' => $legacy['queries'] ?? 0, 'legacy_cached_queries' => $legacy['cached_queries'] ?? 0 ];
		if ( $legacy['status'] !== 'observed' ) {
			return [ 'status' => $legacy['status'] ] + $timing;
		}
		$comparison = self::compare( $legacy['navigation'], $native['navigation'] ) + $timing;
		if ( $comparison['status'] === 'exact' ) {
			return $comparison;
		}
		$public = $edges = [];
		$resolve = static function ( string $text ) use ( &$public ): ?int {
			if ( !array_key_exists( $text, $public ) ) {
				$title = Title::newFromText( $text, NS_MAIN );
				$identity = $title && $title->getNamespace() === NS_MAIN &&
					!$title->isExternal() && $title->getFragment() === '' ?
					AnonymousCacheSafety::forTitle( $title ) : null;
				$public[$text] = $identity['pageId'] ?? null;
			}
			return $public[$text];
		};
		$hasEdge = static function ( int $parent, int $child ) use ( $db, &$edges ): bool {
			$key = "$parent:$child";
			return $edges[$key] ??= $db->newSelectQueryBuilder()
				->select( 'wage_parent' )->from( GraphStore::EDGES )
				->where( [ 'wage_parent' => $parent, 'wage_child' => $child,
					'wage_resolution' => 'argument' ] )->caller( __METHOD__ )->fetchField() !== false;
		};
		$comparison['difference_evidence'] = self::explainDifferences(
			$legacy['navigation'], $native['navigation'], $id, $native['roots'], $resolve, $hasEdge );
		$comparison['observed_root_count'] = count( $native['roots'] );
		$comparison['nearest_root_distance'] = $native['roots'] ? min( $native['roots'] ) : null;
		// Check fresh literal/storage evidence for the public sources
		// involved in the two competing paths, not the whole corpus.
		$ids = array_values( array_unique( array_filter( array_values( $public ), 'is_int' ) ) );
		sort( $ids, SORT_NUMERIC );
		if ( $ids && count( $ids ) <= 40 ) {
			$audit = GraphStoredAudit::inspectBatch( $ids, $language, time(), true, true, true );
			$comparison['difference_source_audit'] = [
				'page_ids' => $ids, 'status' => $audit['status'], 'issue_sources' => $audit['issue_sources'],
				'issues' => $audit['issues'],
			];
		} else {
			$comparison['difference_source_audit'] = [ 'status' => 'unavailable-or-budget', 'sources' => count( $ids ) ];
		}
		return $comparison;
	}

	/**
	 * No staging writes, cursor change or checkpoint. Private fresh parser
	 * and SMW queries may use their normal internal caches. Caller owns the
	 * named lock; every result remains a bounded diagnostic observation.
	 */
	public static function run( IDatabase $db, string $language, int $perKind, callable $commit,
		?array $focus = null ): array {
		$epoch = GraphChangeJournal::epoch( $db );
		$pending = GraphChangeJournal::pending( $db, 1 );
		$commit();
		if ( $pending ) {
			return [ 'status' => 'blocked', 'reason' => 'pending-before-sample', 'epoch' => $epoch ];
		}
		if ( $focus === null ) {
			$samples = self::sample( $db, $language, $perKind );
		} else {
			if ( !$focus || !array_is_list( $focus ) || count( $focus ) > 30 ||
				count( array_unique( $focus ) ) !== count( $focus ) ) {
				throw new InvalidArgumentException( 'Expected 1-30 distinct focused argument IDs' );
			}
			foreach ( $focus as $id ) {
				if ( !is_int( $id ) || $id < 1 || $id > 4294967295 ) {
					throw new InvalidArgumentException( 'Invalid focused argument ID' );
				}
			}
			$found = (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::PAGES )
				->where( [ 'wagp_page' => $focus, 'wagp_kind' => RelationRows::ARGUMENT,
					'wagp_language' => $language ] )->caller( __METHOD__ )->fetchField();
			if ( $found !== count( $focus ) ) {
				$commit();
				return [ 'status' => 'blocked', 'reason' => 'focused-argument-unavailable', 'epoch' => $epoch ];
			}
			$samples = [ 0 => [], RelationRows::DEBATE => [], RelationRows::ARGUMENT => $focus ];
		}
		$commit();
		$audit = $navigation = $counts = [];
		$stable = static function () use ( $db, $epoch, $commit ): bool {
			$matches = GraphChangeJournal::epoch( $db ) === $epoch && !GraphChangeJournal::pending( $db, 1 );
			$commit();
			return $matches;
		};
		$started = hrtime( true );
		foreach ( $samples as $kind => $ids ) {
			foreach ( array_chunk( $ids, 5 ) as $batch ) {
				if ( !$stable() ) {
					return [ 'status' => 'blocked', 'reason' => 'sample-superseded', 'epoch' => $epoch ];
				}
				$observed = GraphStoredAudit::inspectBatch( $batch, $language, time(), true, true, true );
				$commit();
				$audit[] = [ 'kind' => $kind, 'page_ids' => $batch ] + $observed;
				if ( $kind === RelationRows::ARGUMENT && $observed['status'] === 'observations-match' ) {
					foreach ( $batch as $id ) {
						$one = self::compareSubject( $db, $id, $language );
						$commit();
						$navigation[] = [ 'page_id' => $id ] + $one;
						$counts[$one['status']] = ( $counts[$one['status']] ?? 0 ) + 1;
					}
				}
			}
		}
		if ( !$stable() ) {
			return [ 'status' => 'blocked', 'reason' => 'sample-superseded', 'epoch' => $epoch ];
		}
		$issues = array_sum( array_column( $audit, 'issue_sources' ) );
		$total = array_sum( array_map( 'count', $samples ) );
		return [ 'status' => $issues || !$total ? 'sample-discrepancies' : 'sample-observed',
			'epoch' => $epoch, 'sampled_by_kind' => array_map( 'count', $samples ),
			'issue_sources' => $issues, 'projection_audit' => $audit, 'navigation_comparison' => $navigation,
			'focused' => $focus !== null,
			'navigation_counts' => $counts, 'elapsed_ms' => round( ( hrtime( true ) - $started ) / 1e6, 3 ),
			'runtime_rebound' => false, 'checkpoint_written' => false, 'full_validation_performed' => false ];
	}
}
