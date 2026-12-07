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
		return self::compare( $legacy['navigation'], $native['navigation'] ) + $timing;
	}

	/**
	 * No staging writes, cursor change or checkpoint. Private fresh parser
	 * and SMW queries may use their normal internal caches. Caller owns the
	 * named lock; every result remains a bounded diagnostic observation.
	 */
	public static function run( IDatabase $db, string $language, int $perKind, callable $commit ): array {
		$epoch = GraphChangeJournal::epoch( $db );
		$pending = GraphChangeJournal::pending( $db, 1 );
		$commit();
		if ( $pending ) {
			return [ 'status' => 'blocked', 'reason' => 'pending-before-sample', 'epoch' => $epoch ];
		}
		$samples = self::sample( $db, $language, $perKind );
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
			'navigation_counts' => $counts, 'elapsed_ms' => round( ( hrtime( true ) - $started ) / 1e6, 3 ),
			'runtime_rebound' => false, 'checkpoint_written' => false, 'full_validation_performed' => false ];
	}
}
