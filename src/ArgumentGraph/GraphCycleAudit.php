<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Context\IContextSource;
use MediaWiki\Extension\Wikidebates\ArgumentCandidates;
use MediaWiki\Extension\Wikidebates\ArgumentCycleGuard;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/** Read-only, full literal edit-guard parity observation, not an approval publisher. */
final class GraphCycleAudit {
	private const BATCH = 100;
	private const EDGE_BUDGET = 10000;
	private const MAX_PAGES = 100000;

	/**
	 * Compare the exact lexical guard, not the renderer's model. Resolve
	 * each literal target through the current public resolver. Both roles
	 * share a graph, but the complete normalized name and redirect trace
	 * matter for incremental repair, missing-name creation and alias retargeting.
	 * The resolver returns the independent target witness or null. A matching
	 * set of resolved child IDs alone is insufficient.
	 */
	public static function compareSource( string $text, array $config, bool $redirect,
		?int $kind, array $edges, callable $resolve ): string {
		$content = new WikitextContent( $text );
		if ( $content->isRedirect() !== $redirect ) {
			return 'redirect-state-mismatch';
		}
		if ( $redirect ) {
			return $kind === null && !$edges ? 'redirect' : 'redirect-indexed';
		}
		$shape = ArgumentCycleGuard::literalShapeForAudit( $text, $config );
		if ( $shape === null ) {
			return 'unverified-literal-shape';
		}
		if ( $shape['kind'] !== 'argument' ) {
			if ( !in_array( $kind, [ RelationRows::DEBATE, GraphCandidate::NO_NATIVE_CALL ], true ) ) {
				return 'source-kind-mismatch';
			}
			foreach ( $edges as $edge ) {
				if ( !in_array( (int)$edge->wage_type, [ RelationRows::PRO, RelationRows::CON ], true ) ||
					$kind !== RelationRows::DEBATE ) {
					return 'nonargument-relation-mismatch';
				}
			}
			return 'nonargument';
		}
		$root = TemplateSyntax::parse( $text );
		if ( $kind !== RelationRows::ARGUMENT || !$root || $root['start'] !== 0 ||
			$root['name'] !== $config['argumentTemplate'] ) {
			return 'source-kind-mismatch';
		}
		$expected = $actual = [];
		foreach ( $shape['targets'] as $name ) {
			$title = ArgumentCandidates::title( $name );
			if ( !$title ) {
				return 'unverified-literal-target';
			}
			$key = 't:' . $title->getDBkey();
			if ( !isset( $expected[$key] ) ) {
				$witness = $resolve( $title->getDBkey() );
				if ( !is_array( $witness ) ) {
					return 'unverified-literal-target';
				}
				$expected[$key] = $witness;
			}
		}
		foreach ( $edges as $row ) {
			if ( !in_array( (int)$row->wage_type, [ RelationRows::JUSTIFICATION, RelationRows::OBJECTION ], true ) ) {
				return 'edge-role-mismatch';
			}
			$edge = GraphStore::edgeFromRow( $row );
			$key = 't:' . $edge['wage_target_title'];
			if ( $edge['wage_target_title'] === null || !isset( $expected[$key] ) ||
				GraphCandidate::normalize( $edge['wage_target_raw'] ) !== $edge['wage_target_title'] ) {
				return 'literal-name-set-mismatch';
			}
			try {
				$witness = array_intersect_key( $edge, array_fill_keys( [
					'wage_target_page', 'wage_target_revision', 'wage_child', 'wage_resolution', 'wage_trace',
				], true ) );
				if ( RelationRows::targetObservations( [ $edge ] ) === null ) {
					return 'unverified-stored-target';
				}
				$witness['wage_trace'] = $witness['wage_trace'] === null ? null :
					json_decode( $witness['wage_trace'], true, 512, JSON_THROW_ON_ERROR );
			} catch ( \JsonException $error ) {
				return 'unverified-stored-target';
			}
			if ( $witness !== $expected[$key] ) {
				return 'target-witness-mismatch';
			}
			$actual[$key] = true;
		}
		return array_diff_key( $expected, $actual ) ? 'literal-name-set-mismatch' : 'argument';
	}

	/**
	 * Independent public lexical resolver, including missing terminal names.
	 * This witness has the same compact shape as the SQL row but is derived
	 * exclusively from the live edit guard, never from a graph lookup.
	 */
	public static function resolveTarget( IContextSource $context, string $name, array $config ): ?array {
		$title = ArgumentCandidates::title( $name );
		if ( !$title ) {
			return null;
		}
		$trace = [];
		$item = ArgumentCandidates::resolveArgument(
			$context, $title, $config, IDBAccessObject::READ_LATEST, $trace, true
		);
		if ( !in_array( $item['status'], [ 'argument', 'missing' ], true ) ) {
			return null;
		}
		$missing = $item['status'] === 'missing';
		$child = $missing ? null : (int)$item['revision']->getPageId();
		$last = count( $trace ) - 1;
		foreach ( $trace as $i => &$step ) {
			$step['status'] = !$missing && $i === $last ? 'argument' : 'redirect';
		}
		unset( $step );
		if ( $missing ) {
			$trace[] = [ 'title' => $item['title']->getDBkey(), 'id' => null,
				'revision' => null, 'status' => 'missing' ];
		}
		if ( !$trace || $trace[0]['title'] !== $title->getDBkey() ) {
			return null;
		}
		$redirected = count( $trace ) > 1;
		return [
			'wage_target_page' => $trace[0]['id'],
			'wage_target_revision' => $trace[0]['revision'],
			'wage_child' => $child,
			'wage_resolution' => $missing ? ( $redirected ? 'broken-redirect' : 'missing' ) : 'argument',
			'wage_trace' => $redirected ? $trace : null,
		];
	}

	/**
	 * Observe the literal contract of the exact candidates about to be
	 * staged. No graph writes, checkpoint, or transaction locks. This
	 * measures the cost and completeness of a future incremental witness,
	 * not an attestation that a repair will commit. Exclusions without a
	 * bound candidate are deliberately not counted as positive evidence.
	 */
	public static function inspectPrepared( IContextSource $context, array $prepared, string $language ): array {
		if ( PHP_SAPI !== 'cli' || !$prepared || count( $prepared ) > 10 ) {
			throw new \InvalidArgumentException( 'Expected bounded private prepared observation' );
		}
		$services = MediaWikiServices::getInstance();
		$config = AutoParentLink::supportedConfig( $language );
		if ( $config === null || $services->getContentLanguage()->getCode() !== $language ) {
			throw new \InvalidArgumentException( 'Prepared observation language differs' );
		}
		$start = hrtime( true );
		$counts = $issues = $memo = [];
		$resolve = static function ( string $name ) use ( $context, $config, &$memo ): ?array {
			$key = 't:' . $name;
			if ( !array_key_exists( $key, $memo ) ) {
				$memo[$key] = self::resolveTarget( $context, $name, $config );
			}
			return $memo[$key];
		};
		foreach ( $prepared as $source ) {
			$candidate = $source['candidate'];
			$status = 'excluded-unverified';
			if ( $candidate instanceof GraphCandidate ) {
				$identity = AnonymousCacheSafety::forTitle( $candidate->title );
				$revision = $services->getRevisionLookup()->getRevisionById(
					$candidate->identity['revisionId'], IDBAccessObject::READ_LATEST
				);
				$content = $revision?->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
				if ( $source['origin'] !== 'private-projection' || $candidate->language !== $language ||
					$identity !== $candidate->identity || $source['id'] !== $candidate->identity['pageId'] ||
					!$revision || (int)$revision->getPageId() !== $source['id'] || $revision->getVisibility() !== 0 ||
					!$content instanceof WikitextContent ||
					!$context->getAuthority()->authorizeRead( 'read', $candidate->title ) ) {
					$status = 'prepared-source-unavailable';
				} else {
					$status = self::compareSource( $content->getText(), $config, false, $candidate->kind,
						array_map( static fn ( array $edge ): object => (object)$edge, $candidate->edges ), $resolve );
				}
			}
			$counts[$status] = ( $counts[$status] ?? 0 ) + 1;
			if ( !in_array( $status, [ 'argument', 'nonargument' ], true ) ) {
				$issues[] = [ 'page_id' => $source['id'], 'reason' => $status ];
			}
		}
		return [
			'status' => $issues ? 'incomplete-prepared-observation' : 'prepared-parity-observed',
			'sources' => count( $prepared ), 'counts' => $counts, 'issues' => $issues,
			'unique_target_names' => count( $memo ), 'witness_format' => 'literal-target-trace-v2',
			'elapsed_ms' => round( ( hrtime( true ) - $start ) / 1e6, 3 ),
			'write_authorized' => false, 'checkpoint_written' => false,
		];
	}

	/**
	 * Dedicated CLI only. No repair, checkpoint publication, source text
	 * export or write authorization. A bounded incomplete scan fails closed.
	 * The same reviewed fence must still be clean on a fresh primary at
	 * the end, and capture metadata must match the reviewed deployment.
	 * An explicit maintenance review is accepted only from a dedicated
	 * caller that already checked the original campaign and installation.
	 */
	public static function run( IContextSource $context, int $maxPages, int $maxSeconds, callable $commit,
		?array $maintenanceReview = null ): array {
		if ( PHP_SAPI !== 'cli' || $maxPages < 1 || $maxPages > self::MAX_PAGES ||
			$maxSeconds < 1 || $maxSeconds > 3600 ) {
			throw new \InvalidArgumentException( 'Expected bounded dedicated CLI cycle parity audit' );
		}
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$config = AutoParentLink::supportedConfig( $language );
		// An explicit private reviewed-maintenance caller can observe parity
		// before enabling any web reader. This never grants write authority.
		$readerReview = $maintenanceReview ?? $services->getMainConfig()->get( GraphReadReview::CONFIG );
		$maintenanceContract = $maintenanceReview === null ? null :
			GraphReadReview::maintenanceContract( $maintenanceReview, $language );
		$contract = $maintenanceReview === null ? GraphReadReview::configuredContract( $language ) :
			( $maintenanceContract ?? GraphReadReview::readerContract( $maintenanceReview, $language ) );
		$db = GraphStore::database();
		$started = time();
		$start = hrtime( true );
		$report = [ 'language' => $language, 'reader_contract' => $maintenanceContract === null ? $contract : null,
			'graph_contract' => $contract,
			'checkpoint_domain' => $maintenanceContract === null ? 'reader' : 'maintenance',
			'write_authorized' => false, 'checkpoint_written' => false, 'epoch' => null,
			'witness_format' => 'literal-target-trace-v2',
			'valid_until' => null, 'pages' => 0, 'edges' => 0, 'counts' => [],
			'issues' => [], 'complete' => false, 'coverage_certified' => false ];
		$blocked = static function ( string $reason ) use ( &$report, $start ): array {
			return [ 'status' => 'blocked', 'reason' => $reason,
				'elapsed_ms' => round( ( hrtime( true ) - $start ) / 1e6, 3 ) ] + $report;
		};
		if ( $config === null || $contract === null || $db->getType() !== 'mysql' ||
			!GraphStore::available( $db ) || !$db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ) {
			return $blocked( 'reviewed-graph-unavailable' );
		}
		$capture = GraphSqlCapture::inspect( $db );
		if ( $capture['status'] !== 'metadata-match' || $capture['metadata_sha256'] !== $readerReview['capture_sha256'] ) {
			return $blocked( 'capture-mismatch' );
		}
		$runtime = GraphValidationContext::runtime();
		if ( $runtime['status'] !== 'runtime-observed' ) {
			return $blocked( 'runtime-unavailable' );
		}
		if ( $maintenanceReview !== null &&
			$runtime['runtime_sha256'] !== $maintenanceReview['maintenance_runtime_sha256'] ) {
			return $blocked( 'reviewed-runtime-mismatch' );
		}
		$report['runtime_sha256'] = $runtime['runtime_sha256'];
		$report['capture_sha256'] = $capture['metadata_sha256'];
		$epoch = GraphChangeJournal::epoch( $db );
		$until = (int)$db->newSelectQueryBuilder()->select( 'wagc_valid_until' )
			->from( GraphChangeJournal::TABLE )->where( [
				'wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0,
				GraphChangeJournal::fencePredicate( $db, $contract, $started, $epoch ),
			] )->caller( __METHOD__ )->fetchField();
		$report['epoch'] = $epoch;
		$report['valid_until'] = $until;
		if ( $until <= $started ) {
			return $blocked( 'checkpoint-unavailable' );
		}
		$gaps = GraphCoverage::inspect( $db, $language, $started );
		if ( $gaps['source_gap'] !== null || $gaps['obsolete_state'] !== null || $gaps['orphan_edge'] !== null ) {
			return $blocked( 'structural-coverage-gap' );
		}
		$commit();
		$cursor = 0;
		$anonymous = $services->getUserFactory()->newAnonymous();
		$hash = hash_init( 'sha256' );
		while ( true ) {
			if ( time() >= min( $until, $started + $maxSeconds ) ||
				!GraphReadReview::currentEpochMatches( $contract, $epoch, $until ) ) {
				return $blocked( 'fence-or-time-budget' );
			}
			$pages = [];
			foreach ( $db->newSelectQueryBuilder()->select( [
				'p.page_id', 'p.page_title', 'p.page_latest', 'p.page_is_redirect',
				'g.wagp_kind', 'g.wagp_revision', 'g.wagp_title',
			] )->from( 'page', 'p' )->leftJoin( GraphStore::PAGES, 'g', 'p.page_id=g.wagp_page' )
				->where( [ 'p.page_namespace' => NS_MAIN, $db->expr( 'p.page_id', '>', $cursor ) ] )
				->orderBy( 'p.page_id' )->limit( self::BATCH )->caller( __METHOD__ )->fetchResultSet() as $row ) {
				$pages[(int)$row->page_id] = $row;
			}
			if ( !$pages ) {
				$commit();
				break;
			}
			if ( $report['pages'] + count( $pages ) > $maxPages ) {
				return $blocked( 'page-budget' );
			}
			$edges = [];
			$count = 0;
			foreach ( $db->newSelectQueryBuilder()->select( [
				'wage_parent', 'wage_type', 'wage_position', 'wage_target_raw', 'wage_target_title',
				'wage_target_page', 'wage_target_revision', 'wage_resolution', 'wage_child', 'wage_trace',
			] )->from( GraphStore::EDGES )->where( [ 'wage_parent' => array_keys( $pages ) ] )
				->orderBy( [ 'wage_parent', 'wage_type', 'wage_position' ] )->limit( self::EDGE_BUDGET + 1 )
				->caller( __METHOD__ )->fetchResultSet() as $edge ) {
				if ( ++$count > self::EDGE_BUDGET ) {
					return $blocked( 'edge-budget' );
				}
				$edges[(int)$edge->wage_parent][] = $edge;
			}
			$memo = [];
			$resolve = static function ( string $name ) use ( $context, $config, &$memo ): ?array {
				$key = 't:' . $name;
				if ( !array_key_exists( $key, $memo ) ) {
					$memo[$key] = self::resolveTarget( $context, $name, $config );
				}
				return $memo[$key];
			};
			foreach ( $pages as $id => $row ) {
				if ( time() >= min( $until, $started + $maxSeconds ) ) {
					return $blocked( 'time-budget' );
				}
				$title = Title::makeTitle( NS_MAIN, $row->page_title );
				$revision = $services->getRevisionLookup()->getRevisionById( (int)$row->page_latest,
					IDBAccessObject::READ_LATEST );
				$content = $revision?->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
				$redirect = (bool)$row->page_is_redirect;
				if ( !$revision || (int)$revision->getPageId() !== $id || $revision->getVisibility() !== 0 ||
					!$content instanceof WikitextContent ||
					!$services->getPermissionManager()->userCan( 'read', $anonymous, $title ) ) {
					$status = 'public-source-unavailable';
				} elseif ( !$redirect && ( (int)$row->wagp_revision !== (int)$row->page_latest ||
					$row->wagp_title !== $row->page_title ) ) {
					$status = 'source-revision-mismatch';
				} else {
					$status = self::compareSource( $content->getText(), $config, $redirect,
						$row->wagp_kind === null ? null : (int)$row->wagp_kind, $edges[$id] ?? [], $resolve );
				}
				$report['counts'][$status] = ( $report['counts'][$status] ?? 0 ) + 1;
				if ( !in_array( $status, [ 'argument', 'nonargument', 'redirect' ], true ) &&
					count( $report['issues'] ) < 20 ) {
					$report['issues'][] = [ 'page_id' => $id, 'reason' => $status ];
				}
				hash_update( $hash, serialize( [ $id, (int)$row->page_latest, $status,
					array_map( static fn ( object $edge ): array => (array)$edge, $edges[$id] ?? [] ) ] ) );
				$report['pages']++;
				$cursor = $id;
			}
			$report['edges'] += $count;
			$commit();
		}
		$report['complete'] = true;
		$report['observations_sha256'] = hash_final( $hash );
		if ( !$report['pages'] || $report['issues'] ) {
			return $blocked( 'literal-parity-mismatch-or-empty-inventory' );
		}
		$finalCapture = GraphSqlCapture::inspect( $db );
		$finalRuntime = GraphValidationContext::runtime();
		$commit();
		if ( time() >= $started + $maxSeconds || $finalCapture['status'] !== 'metadata-match' ||
			$finalCapture['metadata_sha256'] !== $report['capture_sha256'] ||
			$finalRuntime['runtime_sha256'] !== $report['runtime_sha256'] ||
			!GraphReadReview::currentEpochMatches( $contract, $epoch, $until ) ) {
			return $blocked( 'superseded-observation' );
		}
		// Still requires independent review of permissions, installation,
		// mutation completeness, runtime binding and native write races.
		$result = [ 'status' => 'literal-parity-observed', 'reason' => null,
			'elapsed_ms' => round( ( hrtime( true ) - $start ) / 1e6, 3 ) ] + $report;
		return $result + [ 'audit_sha256' => hash( 'sha256', serialize( $result ) ) ];
	}
}
