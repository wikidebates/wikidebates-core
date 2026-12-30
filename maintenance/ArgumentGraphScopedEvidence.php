<?php

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphCandidate;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphInputEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\RelationRows;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Independent pre-publication evidence for the narrow literal-source
 * experiment. No parser invocation, graph writes or authority. The caller
 * supplies the exact traced batch from the private repair preparation.
 * The existing reviewed model/capture contract is still indispensable.
 * Only physically missing sources and independently verified public
 * wikitext redirects may be excluded. All other unsupported input refuses
 * this optional observation, not ordinary durable reconciliation.
 */
final class ArgumentGraphScopedEvidence {
	private const MAX_NAMES = 1000;
	private const MAX_EDGES = 10000;
	private const MAX_TEXT_BYTES = 33554432;

	private static function unavailable( string $reason ): array {
		return [ 'status' => 'unavailable', 'reason' => 'scope-evidence-' . $reason, 'authoritative' => false ];
	}

	/**
	 * Independently observe the exact excluded page IDs in the producer's
	 * primary snapshot. A LEFT JOIN distinguishes physical absence from a
	 * page with a missing or hidden current revision. Do not fetch content
	 * for any nonpublic row. The subsequent public/storage witness proves
	 * redirect text, not just page_is_redirect.
	 * @param array<int,string> $expected
	 */
	private static function excludedRows( IDatabase $db, array $expected ): ?array {
		if ( !$expected ) {
			return [];
		}
		$rows = [];
		foreach ( $db->newSelectQueryBuilder()->select( [
			'page_id', 'page_namespace', 'page_title', 'page_latest',
			'page_touched', 'page_is_redirect', 'page_content_model', 'rev_deleted',
		] )->from( 'page' )->leftJoin( 'revision', null, 'rev_id=page_latest AND rev_page=page_id' )
			->where( [ 'page_id' => array_keys( $expected ) ] )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$id = (int)$row->page_id;
			if ( ( $expected[$id] ?? null ) !== 'redirect-source' || isset( $rows[$id] ) ||
				(int)$row->page_namespace !== NS_MAIN || (int)$row->page_is_redirect !== 1 ||
				$row->page_content_model !== 'wikitext' || (int)$row->page_latest < 1 ||
				!isset( $row->rev_deleted ) || (int)$row->rev_deleted !== 0 ) {
				return null;
			}
			$rows[$id] = [
				'title' => (string)$row->page_title, 'revision' => (int)$row->page_latest,
				'touched' => (string)$row->page_touched,
			];
		}
		foreach ( $expected as $id => $status ) {
			if ( $status === 'redirect-source' && !isset( $rows[$id] ) ) {
				return null;
			}
		}
		ksort( $rows, SORT_NUMERIC );
		return $rows;
	}

	/**
	 * Reconstruct the literal ordered relation lists and their complete
	 * redirect/terminal resolutions without using GraphCandidate's target
	 * classifier. Verify every public input with the independent primary
	 * slot/content/blob witness, including exact traced parser hashes.
	 * This intentionally supports only positive literal sources, proven
	 * physical absence/public redirect exclusions, and literal/redirect/
	 * missing targets; it is not a full parser evaluator.
	 */
	public static function inspect( IDatabase $db, array $prepared, string $language,
		bool $readOnlyScope = false ): array {
		if ( ( PHP_SAPI !== 'cli' && !$readOnlyScope ) || !$prepared ||
			count( $prepared ) > ( $readOnlyScope ? 10 : 100 ) ) {
			return self::unavailable( 'source-budget' );
		}
		$models = GraphLiteralEvidence::inspectModels( $language );
		if ( $models['status'] !== 'compatible-models' ) {
			return self::unavailable( 'models' );
		}
		$titles = $hashes = $candidates = $targets = $excluded = $seen = [];
		$edges = 0;
		$validUntil = PHP_INT_MAX;
		$remember = static function ( Title $title ) use ( &$titles ): ?string {
			if ( !$title->canExist() || $title->isExternal() || $title->getFragment() !== '' ||
				$title->getNamespace() < 0 ) {
				return null;
			}
			$key = $title->getNamespace() . ':' . $title->getDBkey();
			$titles[$key] = $title;
			return count( $titles ) <= self::MAX_NAMES ? $key : null;
		};
		foreach ( $models['models'] as $name => $model ) {
			$key = $remember( Title::makeTitle( NS_TEMPLATE, str_replace( ' ', '_', $name ) ) );
			if ( $key === null ) {
				return self::unavailable( 'name-budget' );
			}
			$hashes[$key][$model['sha256']] = true;
		}
		foreach ( $prepared as $source ) {
			$id = $source['id'] ?? null;
			if ( !is_int( $id ) || $id < 1 || $id > 4294967295 || isset( $seen[$id] ) ) {
				return self::unavailable( 'unsupported-source' );
			}
			$seen[$id] = true;
			$candidate = $source['candidate'] ?? null;
			if ( !$readOnlyScope && array_key_exists( 'candidate', $source ) && $candidate === null &&
				( $source['origin'] ?? null ) === 'none' &&
				in_array( $source['status'] ?? null, [ 'missing-source', 'redirect-source' ], true ) ) {
				$excluded[$id] = $source['status'];
				continue;
			}
			if ( !$candidate instanceof GraphCandidate || ( $readOnlyScope && !$candidate->reused ) ||
				$candidate->language !== $language ||
				!in_array( $candidate->kind, [ RelationRows::ARGUMENT, RelationRows::DEBATE ], true ) ||
				!GraphCandidate::preparedProjection( $source ) ||
				( $source['template_evidence']['status'] ?? null ) !== 'agrees' ||
				( $source['id'] ?? null ) !== $candidate->identity['pageId'] ||
				isset( $candidates[$source['id']] ) ) {
				return self::unavailable( 'unsupported-source' );
			}
			$candidates[$source['id']] = $candidate;
			$validUntil = min( $validUntil, $candidate->validUntil );
			$key = $remember( $candidate->title );
			if ( $key === null || !isset( $source['template_evidence']['hashes'][$key] ) ) {
				return self::unavailable( 'source-trace' );
			}
			foreach ( $candidate->dependencies as $dep ) {
				if ( $remember( Title::makeTitle( $dep['namespace'], $dep['title'] ) ) === null ) {
					return self::unavailable( 'name-budget' );
				}
			}
			foreach ( $source['template_evidence']['hashes'] as $name => $hash ) {
				if ( !is_string( $hash ) || !preg_match( '/^[0-9a-f]{64}$/D', $hash ) ) {
					return self::unavailable( 'invalid-trace' );
				}
				$hashes[$name][$hash] = true;
			}
			$edges += count( $candidate->edges );
			if ( $edges > self::MAX_EDGES ) {
				return self::unavailable( 'edge-budget' );
			}
			$observed = RelationRows::targetObservations( $candidate->edges );
			if ( $observed === null ) {
				return self::unavailable( 'target-trace' );
			}
			foreach ( $observed as $target ) {
				$name = $remember( Title::makeTitle( NS_MAIN, $target['title'] ) );
				if ( $name === null || ( isset( $targets[$name] ) && $targets[$name] !== $target ) ) {
					return self::unavailable( 'target-trace' );
				}
				$targets[$name] = $target;
			}
		}
		$excludedRows = self::excludedRows( $db, $excluded );
		if ( $excludedRows === null ) {
			return self::unavailable( 'excluded-source-changed' );
		}
		$redirectNames = [];
		foreach ( $excludedRows as $id => $row ) {
			$title = Title::makeTitle( NS_MAIN, $row['title'] );
			$key = $remember( $title );
			if ( $key === null || $title->getDBkey() !== $row['title'] ) {
				return self::unavailable( 'redirect-source-title' );
			}
			$redirectNames[$id] = $key;
		}
		$current = AnonymousCacheSafety::forTitles( $titles );
		foreach ( $excludedRows as $id => $row ) {
			$entry = $current[$redirectNames[$id]] ?? [];
			$identity = $entry['identity'] ?? [];
			if ( ( $entry['status'] ?? null ) !== 'public' || ( $identity['pageId'] ?? null ) !== $id ||
				( $identity['revisionId'] ?? null ) !== $row['revision'] ||
				( $identity['touched'] ?? null ) !== $row['touched'] ) {
				return self::unavailable( 'redirect-source-not-public' );
			}
		}
		foreach ( $models['models'] as $name => $model ) {
			$key = NS_TEMPLATE . ':' . str_replace( ' ', '_', $name );
			if ( ( $current[$key]['identity'] ?? null ) !== $model['identity'] ) {
				return self::unavailable( 'model-changed' );
			}
		}
		foreach ( $hashes as $name => $hashSet ) {
			if ( ( $current[$name]['status'] ?? null ) !== 'public' || count( $hashSet ) !== 1 ) {
				return self::unavailable( 'trace-input-mismatch' );
			}
		}
		foreach ( $candidates as $candidate ) {
			$key = NS_MAIN . ':' . $candidate->title->getDBkey();
			if ( ( $current[$key]['identity'] ?? null ) !== $candidate->identity || $candidate->validUntil <= time() ) {
				return self::unavailable( 'source-changed' );
			}
			foreach ( $candidate->dependencies as $dep ) {
				$actual = $current[$dep['namespace'] . ':' . $dep['title']];
				if ( $dep['page'] === 0 ? $actual['status'] !== 'missing' :
					( $actual['status'] !== 'public' || $actual['identity']['pageId'] !== $dep['page'] ||
						$actual['identity']['revisionId'] !== $dep['revision'] ||
						$actual['identity']['fingerprint'] !== $dep['fingerprint'] ) ) {
					return self::unavailable( 'dependency-changed' );
				}
			}
		}
		foreach ( $targets as $name => $target ) {
			if ( !in_array( $target['status'], [ 'public', 'missing' ], true ) ||
				!RelationRows::observationsMatch( [ $target ], [ $current[$name] ] ) ) {
				return self::unavailable( 'target-changed' );
			}
		}

		// Read only current public revision objects. The exact bytes read
		// here are separately compared with primary storage below. Bound
		// accumulated source/target text before retaining it.
		$lookup = MediaWikiServices::getInstance()->getRevisionLookup();
		$textBytes = 0;
		$contents = [];
		$content = static function ( string $name ) use (
			$lookup, $current, &$contents, &$hashes, &$textBytes
		): ?WikitextContent {
			if ( array_key_exists( $name, $contents ) ) {
				return $contents[$name];
			}
			$identity = $current[$name]['identity'] ?? null;
			if ( !$identity ) {
				return null;
			}
			$record = $lookup->getRevisionById( $identity['revisionId'], IDBAccessObject::READ_LATEST );
			if ( !$record || $record->getPageId() !== $identity['pageId'] ||
				$record->getVisibility() !== 0 || $record->getSlotRoles() !== [ SlotRecord::MAIN ] ) {
				return null;
			}
			$value = $record->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
			if ( !$value instanceof WikitextContent ) {
				return null;
			}
			$text = $value->getText();
			$textBytes += strlen( $text );
			if ( $textBytes > self::MAX_TEXT_BYTES ) {
				return null;
			}
			$hashes[$name][hash( 'sha256', $text )] = true;
			return $contents[$name] = $value;
		};
		// Use the very same bounded content/slot/blob witness as for
		// positive inputs. A redirect flag or cached redirect target alone
		// cannot establish that the source has no native outgoing edges.
		$redirects = [];
		foreach ( $redirectNames as $id => $name ) {
			$value = $content( $name );
			$target = $value && $value->isRedirect() ? $value->getRedirectTarget() : null;
			if ( !$target || $target->getNamespace() !== NS_MAIN || $target->isExternal() ||
				$target->getFragment() !== '' || !$target->canExist() ) {
				return self::unavailable( 'redirect-source-content' );
			}
			$redirects[$id] = $excludedRows[$id] + [ 'target' => $target->getDBkey() ];
		}
		$terminal = [];
		$resolved = [];
		$resolve = static function ( string $key ) use (
			$targets, $current, $content, $language, &$terminal, &$resolved
		): array {
			$name = NS_MAIN . ':' . $key;
			if ( isset( $resolved[$name] ) ) {
				return $resolved[$name];
			}
			// A name not observed by the parser candidate is not an
			// independently verified missing target.
			if ( !isset( $targets[$name] ) ) {
				return [ 'status' => 'unverified' ];
			}
			if ( $current[$name]['status'] === 'missing' ) {
				return $resolved[$name] = [ 'status' => 'missing' ];
			}
			$identity = $current[$name]['identity'];
			$row = [ 'id' => $identity['pageId'], 'revision' => $identity['revisionId'] ];
			$value = $content( $name );
			if ( !$value ) {
				return [ 'status' => 'unverified' ] + $row;
			}
			if ( $value->isRedirect() ) {
				$next = $value->getRedirectTarget();
				if ( !$next || $next->getNamespace() !== NS_MAIN || $next->isExternal() ||
					$next->getFragment() !== '' || !$next->canExist() ) {
					return [ 'status' => 'unverified' ] + $row;
				}
				return $resolved[$name] = [ 'status' => 'redirect', 'redirect' => $next->getDBkey() ] + $row;
			}
			$literal = GraphLiteralEvidence::project( $value->getText(), $language );
			if ( $literal === null ) {
				return [ 'status' => 'unverified' ] + $row;
			}
			$kind = $literal['kind'] === 'argument' ? RelationRows::ARGUMENT : RelationRows::DEBATE;
			$terminal[$row['id']] = [ 'kind' => $kind, 'title' => $key, 'revision' => $row['revision'] ];
			return $resolved[$name] = [ 'status' => $kind === RelationRows::ARGUMENT ? 'argument' : 'wrong-kind' ] + $row;
		};
		foreach ( $candidates as $candidate ) {
			$value = $content( NS_MAIN . ':' . $candidate->title->getDBkey() );
			$literal = $value && !$value->isRedirect() ? GraphLiteralEvidence::project( $value->getText(), $language ) : null;
			if ( $literal === null ) {
				return self::unavailable( 'literal-source' );
			}
			$independent = RelationRows::build( $literal, $language, [ GraphCandidate::class, 'normalize' ], $resolve );
			if ( $independent === null || $independent['kind'] !== $candidate->kind ||
				$independent['edges'] !== $candidate->edges ) {
				return self::unavailable( 'literal-or-resolution-mismatch' );
			}
			foreach ( $independent['edges'] as $edge ) {
				if ( !in_array( $edge['wage_resolution'], [ 'argument', 'wrong-kind', 'missing', 'broken-redirect' ], true ) ) {
					return self::unavailable( 'unsupported-resolution' );
				}
			}
		}
		// A terminal outside the batch must agree with the existing
		// reviewed baseline; a terminal in it must agree with the exact
		// proposed kind. Never infer a new kind from title alone.
		$unchanged = array_diff_key( $terminal, $candidates );
		$states = [];
		if ( $unchanged ) {
			foreach ( $db->newSelectQueryBuilder()->select( [
				'wagp_page', 'wagp_kind', 'wagp_title', 'wagp_revision', 'wagp_valid_until', 'wagp_language', 'wagp_status',
			] )->from( GraphStore::PAGES )->where( [ 'wagp_page' => array_keys( $unchanged ) ] )
				->caller( __METHOD__ )->fetchResultSet() as $row ) {
				$states[(int)$row->wagp_page] = $row;
			}
		}
		foreach ( $terminal as $id => $claim ) {
			if ( isset( $candidates[$id] ) ) {
				$candidate = $candidates[$id];
				if ( $candidate->kind !== $claim['kind'] || $candidate->title->getDBkey() !== $claim['title'] ||
					$candidate->identity['revisionId'] !== $claim['revision'] ) {
					return self::unavailable( 'proposed-terminal-mismatch' );
				}
			} else {
				$row = $states[$id] ?? null;
				if ( !$row || (int)$row->wagp_kind !== $claim['kind'] || $row->wagp_title !== $claim['title'] ||
					(int)$row->wagp_revision !== $claim['revision'] || (int)$row->wagp_valid_until <= time() ||
					$row->wagp_language !== $language || $row->wagp_status !== 'candidate' ) {
					return self::unavailable( 'baseline-terminal-mismatch' );
				}
				$validUntil = min( $validUntil, (int)$row->wagp_valid_until );
			}
		}
		$storage = GraphInputEvidence::inspect( $db, $current, $hashes );
		$public = array_filter( $current, static fn ( array $entry ): bool => $entry['status'] === 'public' );
		if ( count( $storage ) !== count( $public ) || array_diff_key( $public, $storage ) ||
			array_diff( $storage, [ 'agrees' ] ) ) {
			return self::unavailable( 'storage-mismatch' );
		}
		if ( $validUntil <= time() || AnonymousCacheSafety::forTitles( $titles ) !== $current ||
			self::excludedRows( $db, $excluded ) !== $excludedRows ||
			GraphLiteralEvidence::inspectModels( $language ) !== $models ) {
			return self::unavailable( 'superseded' );
		}
		return [ 'status' => 'verified', 'sources' => count( $seen ), 'inputs' => count( $public ),
			'edges' => $edges, 'valid_until' => $validUntil, 'redirects' => $redirects, 'authoritative' => false ];
	}
}
