<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\Utils\MWTimestamp;
use Wikimedia\Rdbms\IDatabase;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Read-only, background audit of stored evidence, not a proof of extraction
 * or capture completeness. Never publishes a checkpoint. Batches share
 * title/permission lookups. Explicit fresh verification additionally
 * reconstructs each source without consulting ParserCache.
 */
final class GraphStoredAudit {
	private const EDGE_BUDGET = 50000;
	private const TITLE_BUDGET = 50000;

	/**
	 * Independent redirect witness from the immutable public revision,
	 * not the staged trace, redirect table or a cached Title redirect.
	 * The caller has already checked the current anonymous identity.
	 * No parse or shared parser-cache publication is needed.
	 */
	public static function redirectDestination( int $id, int $revision ): ?string {
		$record = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById(
			$revision, IDBAccessObject::READ_LATEST
		);
		if ( !$record || $record->getPageId() !== $id || $record->getVisibility() !== 0 ) {
			return null;
		}
		$content = $record->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		if ( !$content instanceof WikitextContent || !$content->isRedirect() ) {
			return null;
		}
		$target = $content->getRedirectTarget();
		return $target && $target->getNamespace() === NS_MAIN && !$target->isExternal() &&
			$target->getFragment() === '' && $target->canExist() ? $target->getDBkey() : null;
	}

	/** Exact staged state bytes, including columns not watched by the index seal. */
	private static function stateDigest(): \HashContext {
		$hash = hash_init( 'sha256' );
		hash_update( $hash, "wikidebates-quarantine-state-v1\0" );
		return $hash;
	}

	private static function appendState( \HashContext $hash, object $row ): void {
		$fields = (array)$row;
		ksort( $fields, SORT_STRING );
		foreach ( $fields as &$value ) {
			if ( !is_string( $value ) && !is_int( $value ) ) {
				throw new \UnexpectedValueException( 'Unexpected staged state column type' );
			}
			$value = (string)$value;
		}
		unset( $value );
		hash_update( $hash, serialize( $fields ) );
	}

	/**
	 * Exceptional publication only, never on an ordinary maintenance round.
	 * Caller holds the exact journal ranges and index mutation seal under
	 * MariaDB RR. The index guard deliberately ignores expiry and other
	 * nondependency columns, so its counter cannot prove this inventory.
	 * Compare CURRENT state rows in primary-key order, retaining the row
	 * and gap locks (including the empty final range) until publication.
	 * Bounded memory; no parsing or editor page locks in this scan.
	 */
	public static function lockedQuarantineStateDigest( IDatabase $db, int $limit ): ?string {
		if ( PHP_SAPI !== 'cli' || $db->getType() !== 'mysql' || !$db->trxLevel() ||
			$limit < 1 || $limit > 100000 ) {
			throw new \InvalidArgumentException( 'Expected bounded locked quarantine state inventory' );
		}
		$hash = self::stateDigest();
		$after = null;
		$count = 0;
		while ( true ) {
			$query = $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
				->orderBy( 'wagp_page' )->limit( min( 500, $limit - $count + 1 ) )
				->forUpdate()->caller( __METHOD__ );
			if ( $after !== null ) {
				$query->where( $db->expr( 'wagp_page', '>', $after ) );
			}
			$found = false;
			foreach ( $query->fetchResultSet() as $row ) {
				if ( ++$count > $limit ) {
					return null;
				}
				$found = true;
				$after = (int)$row->wagp_page;
				self::appendState( $hash, $row );
			}
			if ( !$found ) {
				return hash_final( $hash );
			}
		}
	}

	/** The caller owns a dedicated primary read transaction. No title in results. */
	public static function inspectBatch( array $ids, string $language, int $now, bool $literal = false,
		bool $fresh = false, bool $storage = false, ?array $prepared = null,
		bool $deferTerminalStates = false, bool $identifyIssues = false,
		?\HashContext $quarantineStates = null ): array {
		if ( $quarantineStates !== null && !$identifyIssues ) {
			throw new \InvalidArgumentException( 'State witness requires quarantine source diagnostics' );
		}
		if ( $identifyIssues && ( PHP_SAPI !== 'cli' || !$literal || !$fresh || !$storage ) ) {
			throw new \InvalidArgumentException( 'Source diagnostics require fresh literal storage evidence in CLI' );
		}
		if ( !$ids || count( $ids ) > 100 || !in_array( $language, [ 'fr', 'en' ], true ) || $now < 1 ) {
			throw new \InvalidArgumentException( 'Invalid stored audit batch' );
		}
		foreach ( $ids as $id ) {
			if ( !is_int( $id ) || $id < 1 ) {
				throw new \InvalidArgumentException( 'Invalid source ID' );
			}
		}
		if ( $deferTerminalStates && $prepared === null ) {
			throw new \InvalidArgumentException( 'Terminal deferral is restricted to a verified migration batch' );
		}
		if ( $prepared !== null && ( !$fresh || !$storage ||
			array_diff( $ids, array_keys( $prepared ) ) ) ) {
			throw new \InvalidArgumentException( 'Prepared observations require complete fresh/storage evidence' );
		}
		$db = GraphStore::database();
		$states = $edges = $titles = $issues = $sources = $dependencies = $targets = $ends = $hops = [];
		$mark = static function ( int $id, string $reason ) use ( &$issues ): void {
			$issues[$id][$reason] = true;
		};
		$remember = static function ( int $ns, string $name ) use ( &$titles ): ?string {
			if ( $ns < 0 || $name === '' || strlen( $name ) > 255 || str_contains( $name, "\0" ) ||
				preg_match( '//u', $name ) !== 1 ) {
				return null;
			}
			$key = "$ns:$name";
			if ( !isset( $titles[$key] ) ) {
				$title = Title::makeTitle( $ns, $name );
				if ( !$title->canExist() || $title->getDBkey() !== $name || $title->getNamespace() !== $ns ) {
					return null;
				}
				$titles[$key] = $title;
			}
			return $key;
		};
		foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::PAGES )
			->where( [ 'wagp_page' => $ids ] )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$states[(int)$row->wagp_page] = $row;
		}
		if ( $quarantineStates !== null ) {
			ksort( $states, SORT_NUMERIC );
			foreach ( $states as $state ) {
				self::appendState( $quarantineStates, $state );
			}
		}
		$edgeCount = 0;
		foreach ( $db->newSelectQueryBuilder()->select( '*' )->from( GraphStore::EDGES )
			->where( [ 'wage_parent' => $ids ] )->orderBy( [ 'wage_parent', 'wage_type', 'wage_position' ] )
			->limit( self::EDGE_BUDGET + 1 )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			if ( ++$edgeCount > self::EDGE_BUDGET ) {
				return [ 'status' => 'edge-budget', 'sources' => count( $ids ), 'edges' => $edgeCount,
					'issue_sources' => count( $ids ), 'issues' => [ 'edge-budget' => count( $ids ) ],
					'min_valid_until' => null, 'unique_titles' => 0 ];
			}
			$edges[(int)$row->wage_parent][] = GraphStore::edgeFromRow( $row );
		}

		$minimum = null;
		$literalCounts = $literalUnwitnessed = [];
		$freshCounts = $freshUnavailable = $freshMatchedKinds = [];
		$parsedHashes = [];
		$templateWitnessed = $templateFetches = 0;
		foreach ( $ids as $id ) {
			$row = $states[$id] ?? null;
			if ( !$row ) {
				$mark( $id, 'missing-state' );
				continue;
			}
			$kind = (int)$row->wagp_kind;
			$expiry = (int)$row->wagp_valid_until;
			$minimum = $minimum === null ? $expiry : min( $minimum, $expiry );
			$expectedStatus = $kind === GraphCandidate::NO_NATIVE_CALL ? GraphCandidate::NO_CALL_STATUS : 'candidate';
			if ( !in_array( $kind, [ 0, RelationRows::DEBATE, RelationRows::ARGUMENT ], true ) ||
				$row->wagp_status !== $expectedStatus || $row->wagp_language !== $language ||
				$row->wagp_format !== ArgumentMapProjection::DATA_KEY ) {
				$mark( $id, 'invalid-state-contract' );
			}
			if ( $expiry <= $now ) {
				$mark( $id, 'expired-state' );
			}
			$key = $remember( NS_MAIN, $row->wagp_title );
			if ( $key === null ) {
				$mark( $id, 'invalid-source-title' );
			} else {
				$sources[$id] = $key;
			}
			try {
				$deps = json_decode( $row->wagp_dependencies, true, 512, JSON_THROW_ON_ERROR );
				if ( !is_array( $deps ) || !array_is_list( $deps ) ) {
					throw new \UnexpectedValueException( 'Malformed dependency list' );
				}
				foreach ( $deps as $dep ) {
					if ( !is_array( $dep ) || !is_int( $dep['namespace'] ?? null ) ||
						!is_string( $dep['title'] ?? null ) || !is_int( $dep['page'] ?? null ) ||
						!is_int( $dep['revision'] ?? null ) || !is_string( $dep['fingerprint'] ?? null ) ||
						( $dep['page'] === 0 ?
							( $dep['revision'] !== 0 || $dep['fingerprint'] !== 'missing' ) :
							( $dep['page'] < 1 || $dep['revision'] < 1 || !preg_match( '/^[0-9a-f]{64}$/D', $dep['fingerprint'] ) ) ) ) {
						throw new \UnexpectedValueException( 'Malformed dependency' );
					}
					$key = $remember( $dep['namespace'], $dep['title'] );
					if ( $key === null || ( isset( $dependencies[$id][$key] ) && $dependencies[$id][$key] !== $dep ) ) {
						throw new \UnexpectedValueException( 'Invalid or conflicting dependency' );
					}
					$dependencies[$id][$key] = $dep;
				}
			} catch ( \JsonException | \UnexpectedValueException $e ) {
				$mark( $id, 'invalid-dependencies' );
			}
			$rows = $edges[$id] ?? [];
			try {
				if ( GraphStore::edgeHash( $rows ) !== $row->wagp_edges_hash ) {
					$mark( $id, 'edge-digest-mismatch' );
				}
				$observations = RelationRows::targetObservations( $rows );
				if ( $observations === null ) {
					throw new \UnexpectedValueException( 'Invalid target observations' );
				}
				foreach ( $observations as $observation ) {
					$key = $remember( NS_MAIN, $observation['title'] );
					if ( $key === null ) {
						throw new \UnexpectedValueException( 'Invalid target title' );
					}
					$targets[$id][$key] = $observation;
				}
			} catch ( \JsonException | \UnexpectedValueException $e ) {
				$mark( $id, 'invalid-target-observations' );
			}

			// A matching digest does not make an invalid edge logically valid.
			// Verify role, occurrence order, name normalization and terminal kind.
			$roles = match ( $kind ) {
				RelationRows::DEBATE => [ RelationRows::PRO, RelationRows::CON ],
				RelationRows::ARGUMENT => [ RelationRows::JUSTIFICATION, RelationRows::OBJECTION ],
				default => [],
			};
			$positions = [];
			foreach ( $rows as $edge ) {
				$role = $edge['wage_type'];
				$position = ( $positions[$role] ?? 0 ) + 1;
				$positions[$role] = $position;
				if ( !in_array( $role, $roles, true ) || $edge['wage_position'] !== $position ||
					GraphCandidate::normalize( $edge['wage_target_raw'] ) !== $edge['wage_target_title'] ) {
					$mark( $id, 'invalid-edge-contract' );
				}
				$resolution = $edge['wage_resolution'];
				if ( $resolution === 'invalid' && $edge['wage_target_title'] === null ) {
					continue;
				}
				// Conservative: unverified or nonterminating resolutions are
				// not evidence of an absent argument. Do not silently drop them.
				if ( !in_array( $resolution, [ 'argument', 'wrong-kind', 'missing', 'broken-redirect' ], true ) ) {
					$mark( $id, 'unresolved-target-kind' );
					continue;
				}
				try {
					$trace = $edge['wage_trace'] === null ? [ [
						'title' => $edge['wage_target_title'], 'id' => $edge['wage_target_page'],
						'revision' => $edge['wage_target_revision'], 'status' => $resolution,
					] ] : json_decode( $edge['wage_trace'], true, 512, JSON_THROW_ON_ERROR );
					if ( !is_array( $trace ) || !array_is_list( $trace ) || !$trace ) {
						throw new \UnexpectedValueException( 'Invalid trace' );
					}
					$terminal = end( $trace );
					foreach ( array_slice( $trace, 0, -1 ) as $index => $step ) {
						$next = $trace[$index + 1]['title'] ?? null;
						if ( ( $step['status'] ?? null ) !== 'redirect' ||
							!is_string( $step['title'] ?? null ) || !is_int( $step['id'] ?? null ) || $step['id'] < 1 ||
							!is_int( $step['revision'] ?? null ) || $step['revision'] < 1 ||
							!is_string( $next ) || $next === '' ) {
							throw new \UnexpectedValueException( 'Invalid intermediate redirect observation' );
						}
						$hops[$id][] = [
							'title' => $step['title'], 'id' => $step['id'],
							'revision' => $step['revision'], 'next' => $next,
						];
					}
					$terminalStatus = $resolution === 'broken-redirect' ? 'missing' : $resolution;
					if ( ( $terminal['status'] ?? null ) !== $terminalStatus ||
						( $resolution === 'broken-redirect' && $edge['wage_trace'] === null ) ||
						( $resolution === 'missing' && $edge['wage_trace'] !== null ) ||
						( $resolution === 'argument' ?
							( $edge['wage_child'] === null || $edge['wage_child'] !== ( $terminal['id'] ?? null ) ) :
							$edge['wage_child'] !== null ) ) {
						throw new \UnexpectedValueException( 'Inconsistent terminal resolution' );
					}
					if ( in_array( $resolution, [ 'argument', 'wrong-kind' ], true ) ) {
						$ends[$id][] = self::terminalClaim( $edge, $terminal );
					}
				} catch ( \JsonException | \UnexpectedValueException $e ) {
					$mark( $id, 'invalid-edge-contract' );
				}
			}
			if ( count( $titles ) > self::TITLE_BUDGET ) {
				return [ 'status' => 'title-budget', 'sources' => count( $ids ), 'edges' => $edgeCount,
					'issue_sources' => count( $ids ), 'issues' => [ 'title-budget' => count( $ids ) ],
					'min_valid_until' => null, 'unique_titles' => count( $titles ) ];
			}
		}
		$current = AnonymousCacheSafety::forTitles( $titles );
		foreach ( $sources as $id => $key ) {
			$actual = $current[$key]['identity'] ?? null;
			$row = $states[$id];
			if ( !$actual || $actual['pageId'] !== $id || $actual['revisionId'] !== (int)$row->wagp_revision ||
				$actual['touched'] !== (string)$row->wagp_touched || $actual['fingerprint'] !== $row->wagp_fingerprint ) {
				$mark( $id, 'source-identity-changed' );
				continue;
			}
			if ( $literal ) {
				$status = GraphLiteralEvidence::compareStored( $row, $edges[$id] ?? [], $language );
				$literalCounts[$status] = ( $literalCounts[$status] ?? 0 ) + 1;
				if ( $status !== 'agrees' ) {
					$kind = match ( (int)$row->wagp_kind ) {
						RelationRows::ARGUMENT => 'argument',
						RelationRows::DEBATE => 'debate',
						GraphCandidate::NO_NATIVE_CALL => 'nonargument',
						default => 'invalid',
					};
					$literalUnwitnessed[$kind] = ( $literalUnwitnessed[$kind] ?? 0 ) + 1;
					if ( $identifyIssues && $kind !== 'nonargument' ) {
						$mark( $id, 'literal-unwitnessed-positive' );
					}
				}
				if ( in_array( $status, [ 'different', 'source-unavailable' ], true ) ) {
					$mark( $id, 'literal-' . $status );
				}
			}
			if ( $fresh ) {
				// Reuse the same parser and comparison as the explicit
				// inventory audit. Unlike checking listed observations,
				// this can expose missing dependencies and false no-calls.
				// It is not independent of revision/blob/template caches.
				// A dedicated refresh already parsed this exact revision before
				// taking writer locks. Reuse its traced observation, never parse
				// a second time inside the write transaction.
				$inspection = $prepared === null ?
					GraphCandidate::inspect( $titles[$key], false, true, $storage ) : $prepared[$id];
				$candidate = $inspection['candidate'] ?? null;
				if ( !GraphCandidate::preparedProjection( $inspection ) ) {
					$status = 'unavailable';
					$reason = $inspection['status'];
					$freshUnavailable[$reason] = ( $freshUnavailable[$reason] ?? 0 ) + 1;
				} else {
					$status = GraphStore::compareCandidate( $row, $edges[$id] ?? [], $candidate, MWTimestamp::time() );
					if ( $status === 'matching-candidate' ) {
						if ( $storage ) {
							$evidence = $inspection['template_evidence'];
							$templateWitnessed++;
							$templateFetches += $evidence['calls'];
							foreach ( $evidence['hashes'] as $name => $hash ) {
								$parsedHashes[$name][$hash] = true;
							}
						}
						$minimum = min( $minimum, $candidate->validUntil );
						$kind = match ( $candidate->kind ) {
							RelationRows::ARGUMENT => 'argument',
							RelationRows::DEBATE => 'debate',
							GraphCandidate::NO_NATIVE_CALL => 'nonargument',
						};
						$freshMatchedKinds[$kind] = ( $freshMatchedKinds[$kind] ?? 0 ) + 1;
					}
				}
				$freshCounts[$status] = ( $freshCounts[$status] ?? 0 ) + 1;
				if ( $status !== 'matching-candidate' ) {
					$mark( $id, 'fresh-' . $status );
				}
			}
		}
		$literalModels = null;
		foreach ( $dependencies as $id => $deps ) {
			foreach ( $deps as $key => $dep ) {
				$actual = $current[$key];
				// A canonical model may have new documentation or a new
				// presentation fingerprint. Verify its actual current stable
				// relation definition, not the historical observation revision.
				if ( GraphRenderCache::semanticEnabled() &&
					(int)$states[$id]->wagp_valid_until === GraphCandidate::LITERAL_VALID_UNTIL &&
					$dep['namespace'] === NS_TEMPLATE && $dep['page'] > 0 &&
					$actual['status'] === 'public' && $actual['identity']['pageId'] === $dep['page'] &&
					( $actual['identity']['revisionId'] !== $dep['revision'] ||
						$actual['identity']['fingerprint'] !== $dep['fingerprint'] ) ) {
					$literalModels ??= GraphLiteralEvidence::inspectModels( $language )['models'];
					$model = $literalModels[str_replace( '_', ' ', $dep['title'] )] ?? null;
					if ( ( $model['status'] ?? null ) === 'compatible' &&
						$model['identity'] === $actual['identity'] ) {
						continue;
					}
				}
				if ( $dep['page'] === 0 ? $actual['status'] !== 'missing' :
					( $actual['status'] !== 'public' || $actual['identity']['pageId'] !== $dep['page'] ||
						$actual['identity']['revisionId'] !== $dep['revision'] ||
						$actual['identity']['fingerprint'] !== $dep['fingerprint'] ) ) {
					$mark( $id, 'dependency-changed' );
				}
			}
		}
		// Identities alone do not prove that the claimed path is real.
		// Check each actual redirect destination once per public revision,
		// including the hop to a missing terminal. A recomputed edge digest
		// or a literal witness of the initial target cannot prove this.
		$destinations = [];
		foreach ( $hops as $id => $entries ) {
			foreach ( $entries as $entry ) {
				$actual = $current[NS_MAIN . ':' . $entry['title']] ?? [];
				if ( ( $actual['status'] ?? null ) !== 'public' ||
					$actual['identity']['pageId'] !== $entry['id'] ||
					$actual['identity']['revisionId'] !== $entry['revision'] ) {
					$mark( $id, 'redirect-path-mismatch' );
					continue;
				}
				$key = $entry['id'] . ':' . $entry['revision'];
				if ( !array_key_exists( $key, $destinations ) ) {
					$destinations[$key] = self::redirectDestination( $entry['id'], $entry['revision'] );
				}
				if ( $destinations[$key] !== $entry['next'] ) {
					$mark( $id, 'redirect-path-mismatch' );
				}
			}
		}

		// Check the actual staged terminal kind as well as the literal
		// classification made when resolving the edge. A dynamic wrapper
		// can make a literal target classification disagree with its parse.
		$terminalIds = $terminalStates = [];
		$deferred = 0;
		foreach ( $ends as $entries ) {
			foreach ( $entries as $entry ) {
				if ( $deferTerminalStates && !isset( $prepared[$entry['id']] ) ) {
					$deferred++;
					// Deferred exact terminal claims are checked by the final
					// coverage pass. A historical claim still needs current
					// evidence here to detach its revision from the relation.
					if ( ( $current[NS_MAIN . ':' . $entry['title']]['identity']['revisionId'] ?? null ) === $entry['revision'] ) {
						continue;
					}
				}
				$terminalIds[$entry['id']] = true;
			}
		}
		foreach ( array_chunk( array_keys( $terminalIds ), 500 ) as $chunk ) {
			foreach ( self::terminalStateQuery( $db )->where( [ 'g.wagp_page' => $chunk ] )
				->caller( __METHOD__ )->fetchResultSet() as $row ) {
				$terminalStates[(int)$row->wagp_page] = $row;
			}
		}
		foreach ( $ends as $id => $entries ) {
			foreach ( $entries as $entry ) {
				$key = NS_MAIN . ':' . $entry['title'];
				$actual = $current[$key]['identity'] ?? null;
				$revisionChanged = $actual !== null && $actual['revisionId'] !== $entry['revision'];
				if ( $deferTerminalStates && !isset( $prepared[$entry['id']] ) && !$revisionChanged ) {
					continue;
				}
				$state = $terminalStates[$entry['id']] ?? null;
				if ( !self::terminalStateMatches( $state, $entry, $language, $now ) ) {
					$mark( $id, 'terminal-state-mismatch' );
				} elseif ( $revisionChanged && self::currentLiteralTerminal( $state ) &&
					$actual['pageId'] === $entry['id'] && $actual['revisionId'] === (int)$state->wagp_revision &&
					( $targets[$id][$key]['revision'] ?? null ) === $entry['revision'] ) {
					// The current canonical terminal has the same ID, title
					// and kind. Its new body revision is not a changed edge.
					$targets[$id][$key]['revision'] = $actual['revisionId'];
				}
			}
		}
		foreach ( $targets as $id => $observations ) {
			if ( !RelationRows::observationsMatch( array_values( $observations ),
				array_map( static fn ( string $key ): array => $current[$key], array_keys( $observations ) ) ) ) {
				$mark( $id, 'target-identity-changed' );
			}
		}

		$storageCounts = [];
		if ( $storage ) {
			// Verify consulted public inputs including redirects/templates.
			$users = [];
			foreach ( $sources as $id => $key ) {
				$users[$key][$id] = true;
			}
			foreach ( [ $dependencies, $targets ] as $relations ) {
				foreach ( $relations as $id => $observations ) {
					foreach ( array_keys( $observations ) as $key ) {
						$users[$key][$id] = true;
					}
				}
			}
			foreach ( GraphInputEvidence::inspect( $db, $current, $parsedHashes ) as $key => $status ) {
				$storageCounts[$status] = ( $storageCounts[$status] ?? 0 ) + 1;
				if ( $status !== 'agrees' ) {
					foreach ( array_keys( $users[$key] ?? [] ) as $id ) {
						$mark( $id, 'storage-' . $status );
					}
				}
			}
		}
		$counts = [];
		foreach ( $issues as $reasons ) {
			foreach ( array_keys( $reasons ) as $reason ) {
				$counts[$reason] = ( $counts[$reason] ?? 0 ) + 1;
			}
		}
		ksort( $counts, SORT_STRING );
		return [
			'status' => $issues ? 'discrepancies' : 'observations-match',
			'sources' => count( $ids ), 'edges' => $edgeCount, 'issue_sources' => count( $issues ),
			'issues' => $counts, 'min_valid_until' => $minimum, 'unique_titles' => count( $titles ),
			'literal' => $literalCounts,
			'literal_unwitnessed_by_kind' => $literalUnwitnessed,
			'redirect_revisions_checked' => count( $destinations ),
			'fresh' => $freshCounts, 'fresh_unavailable' => $freshUnavailable,
			'fresh_matched_by_kind' => $freshMatchedKinds,
			'storage' => $storageCounts,
			'template_witnessed_sources' => $templateWitnessed, 'template_fetches' => $templateFetches,
		] + ( $deferTerminalStates ? [ 'deferred_terminal_occurrences' => $deferred ] : [] ) +
			( $identifyIssues ? [ 'issue_source_ids' => array_values( array_intersect( $ids, array_keys( $issues ) ) ) ] : [] );
	}

	private static function terminalClaim( array $edge, array $terminal ): array {
		$resolution = $edge['wage_resolution'];
		if ( !in_array( $resolution, [ 'argument', 'wrong-kind' ], true ) ||
			( $terminal['status'] ?? null ) !== $resolution ||
			!is_int( $terminal['id'] ?? null ) || $terminal['id'] < 1 ||
			!is_int( $terminal['revision'] ?? null ) || $terminal['revision'] < 1 ||
			!is_string( $terminal['title'] ?? null ) || $terminal['title'] === '' ||
			( $resolution === 'argument' ? $edge['wage_child'] !== $terminal['id'] : $edge['wage_child'] !== null ) ) {
			throw new \UnexpectedValueException( 'Invalid resolved identity' );
		}
		return [
			'id' => $terminal['id'], 'revision' => $terminal['revision'], 'title' => $terminal['title'],
			'kind' => $resolution === 'argument' ? RelationRows::ARGUMENT : RelationRows::DEBATE,
		];
	}

	/** Current public terminal identity, independent of historical edge metadata. */
	private static function terminalStateQuery( IDatabase $db ) {
		return $db->newSelectQueryBuilder()->select( [
			'g.wagp_page', 'g.wagp_revision', 'g.wagp_title', 'g.wagp_kind', 'g.wagp_status',
			'g.wagp_language', 'g.wagp_format', 'g.wagp_valid_until',
			'actual_revision' => 'CASE WHEN p.page_namespace=0 AND p.page_title=g.wagp_title
				AND p.page_is_redirect=0 AND p.page_content_model=\'wikitext\' AND r.rev_deleted=0 THEN p.page_latest ELSE NULL END',
		] )->from( GraphStore::PAGES, 'g' )
			->leftJoin( 'page', 'p', 'p.page_id=g.wagp_page' )
			->leftJoin( 'revision', 'r', 'r.rev_id=p.page_latest AND r.rev_page=p.page_id' );
	}

	private static function currentLiteralTerminal( ?object $row ): bool {
		return GraphRenderCache::semanticEnabled() && $row !== null &&
			(int)$row->wagp_valid_until === GraphCandidate::LITERAL_VALID_UNTIL &&
			(int)$row->wagp_revision > 0 && (int)( $row->actual_revision ?? 0 ) === (int)$row->wagp_revision;
	}

	private static function terminalStateMatches( ?object $row, array $entry, string $language, int $now ): bool {
		return $row !== null && ( (int)$row->wagp_revision === $entry['revision'] ||
			self::currentLiteralTerminal( $row ) ) &&
			$row->wagp_title === $entry['title'] && (int)$row->wagp_kind === $entry['kind'] &&
			$row->wagp_status === 'candidate' && $row->wagp_language === $language &&
			$row->wagp_format === ArgumentMapProjection::DATA_KEY && (int)$row->wagp_valid_until > $now;
	}

	/**
	 * Finish the deferred cross-batch check using compact SQL rows only.
	 * Caller owns one consistent primary snapshot, and must subsequently
	 * lock the same clean epoch before accepting this observation. No parse,
	 * no source text, no checkpoint and no permission to enable readers.
	 */
	/**
	 * Check the same terminal contract without exporting every healthy
	 * direct occurrence and every stored source to PHP. The reviewed
	 * checkpoint caller owns the exact installed schema and a fresh
	 * repeatable-read transaction. The original implementation remains
	 * the reference and the fallback outside that database boundary.
	 *
	 * Only trace-free direct claims satisfying EVERY reference check
	 * are discharged by SQL. Redirects, NULLs, malformed claims and
	 * possible mismatches are processed by the original PHP validators
	 * against bounded batches of their exact terminal states. No
	 * occurrence, state budget, deadline or discrepancy is omitted.
	 */
	public static function terminalCoverageCompact( IDatabase $db, string $language, int $now ): array {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) || $now < 1 ) {
			throw new \InvalidArgumentException( 'Invalid terminal coverage language or time' );
		}
		if ( PHP_INT_SIZE < 8 || $db->getType() !== 'mysql' || !$db->trxLevel() ) {
			return self::terminalCoverage( $db, $language, $now ) + [ 'method' => 'reference' ];
		}
		$server = (array)$db->query( 'SELECT VERSION() AS version, @@transaction_isolation AS isolation_mode',
			__METHOD__ )->fetchRow();
		if ( !str_contains( strtolower( $server['version'] ?? '' ), 'mariadb' ) ||
			( $server['isolation_mode'] ?? null ) !== 'REPEATABLE-READ' ) {
			return self::terminalCoverage( $db, $language, $now ) + [ 'method' => 'reference' ];
		}

		$stateTable = $db->tableName( GraphStore::PAGES );
		$edgeTable = $db->tableName( GraphStore::EDGES );
		$argument = RelationRows::ARGUMENT;
		$debate = RelationRows::DEBATE;
		$resolved = "e.wage_resolution IN ('argument','wrong-kind')";
		// Retain the reference's exact global budgets, even if most
		// rows would be discharged by SQL. Count inside the snapshot
		// with bounded subqueries rather than allocating PHP objects.
		$stateCount = (array)$db->query( "SELECT COUNT(*) AS n FROM (
			SELECT wagp_page FROM $stateTable LIMIT 100001
		) AS wd_terminal_state_budget", __METHOD__ )->fetchRow();
		if ( !isset( $stateCount['n'] ) ) {
			throw new \RuntimeException( 'Terminal state budget observation failed' );
		}
		$states = (int)$stateCount['n'];
		if ( $states > 100000 ) {
			return [ 'status' => 'state-budget', 'checked_occurrences' => 0,
				'coverage_certified' => false, 'method' => 'compact' ];
		}
		$edgeCount = (array)$db->query( "SELECT COUNT(*) AS n FROM (
			SELECT e.wage_parent FROM $edgeTable AS e WHERE $resolved LIMIT 250001
		) AS wd_terminal_edge_budget", __METHOD__ )->fetchRow();
		if ( !isset( $edgeCount['n'] ) ) {
			throw new \RuntimeException( 'Terminal edge budget observation failed' );
		}
		$checked = (int)$edgeCount['n'];
		if ( $checked > 250000 ) {
			return [ 'status' => 'edge-budget', 'checked_occurrences' => 250000,
				'coverage_certified' => false, 'method' => 'compact' ];
		}

		// The reviewed MariaDB schema uses unsigned integer identities
		// and binary strings. Explicit binary comparison also preserves
		// byte-exact PHP semantics. A NULL is NEVER a positive proof.
		$lang = $db->addQuotes( $language );
		$format = $db->addQuotes( ArgumentMapProjection::DATA_KEY );
		$direct = "e.wage_trace IS NULL
			AND e.wage_target_title IS NOT NULL AND OCTET_LENGTH(e.wage_target_title)>0
			AND e.wage_target_page>0 AND e.wage_target_revision>0
			AND ((BINARY e.wage_resolution='argument' AND e.wage_child=e.wage_target_page AND g.wagp_kind=$argument)
				OR (BINARY e.wage_resolution='wrong-kind' AND e.wage_child IS NULL AND g.wagp_kind=$debate))
			AND g.wagp_revision=e.wage_target_revision
			AND BINARY g.wagp_title=BINARY e.wage_target_title
			AND BINARY g.wagp_status='candidate' AND BINARY g.wagp_language=$lang
			AND BINARY g.wagp_format=$format AND g.wagp_valid_until>$now";

		$rows = $db->newSelectQueryBuilder()->select( [
			'e.wage_parent', 'e.wage_target_title', 'e.wage_target_page', 'e.wage_target_revision',
			'e.wage_child', 'e.wage_resolution', 'e.wage_trace',
		] )->from( GraphStore::EDGES, 'e' )
			->leftJoin( GraphStore::PAGES, 'g', 'g.wagp_page=e.wage_target_page' )
			->where( [ $resolved, "(CASE WHEN $direct THEN 1 ELSE 0 END)=0" ] )
			->orderBy( [ 'e.wage_parent', 'e.wage_type', 'e.wage_position' ] )->limit( 250001 )
			->caller( __METHOD__ )->fetchResultSet();

		$batch = [];
		$reviewed = $mismatches = 0;
		$badSources = [];
		$verify = static function ( array $claims ) use ( $db, $language, $now, &$mismatches, &$badSources ): void {
			$ids = [];
			foreach ( $claims as $row ) {
				if ( $row['entry'] !== null ) {
					$ids[$row['entry']['id']] = true;
				}
			}
			$states = [];
			if ( $ids ) {
				foreach ( self::terminalStateQuery( $db )->where( [ 'g.wagp_page' => array_keys( $ids ) ] )
					->caller( __METHOD__ )->fetchResultSet() as $state ) {
					$states[(int)$state->wagp_page] = $state;
				}
			}
			foreach ( $claims as $row ) {
				$entry = $row['entry'];
				if ( $entry !== null && self::terminalStateMatches(
					$states[$entry['id']] ?? null, $entry, $language, $now ) ) {
					continue;
				}
				$mismatches++;
				$badSources[$row['parent']] = true;
			}
		};
		foreach ( $rows as $row ) {
			if ( ++$reviewed > $checked ) {
				throw new \RuntimeException( 'Terminal audit snapshot count changed' );
			}
			$edge = (array)$row;
			foreach ( [ 'wage_target_page', 'wage_target_revision', 'wage_child' ] as $field ) {
				$edge[$field] = $edge[$field] === null ? null : (int)$edge[$field];
			}
			$entry = null;
			try {
				if ( RelationRows::targetObservations( [ $edge ] ) !== null ) {
					$trace = $edge['wage_trace'] === null ? [ [
						'title' => $edge['wage_target_title'], 'id' => $edge['wage_target_page'],
						'revision' => $edge['wage_target_revision'], 'status' => $edge['wage_resolution'],
					] ] : json_decode( $edge['wage_trace'], true, 512, JSON_THROW_ON_ERROR );
					$entry = self::terminalClaim( $edge, end( $trace ) );
				}
			} catch ( \JsonException | \UnexpectedValueException $error ) {
				// Same refusal as the reference: malformed is a discrepancy.
			}
			$batch[] = [ 'parent' => (int)$row->wage_parent, 'entry' => $entry ];
			if ( count( $batch ) >= 256 ) {
				$verify( $batch );
				$batch = [];
			}
		}
		if ( $batch ) {
			$verify( $batch );
		}
		return [
			'status' => $mismatches ? 'discrepancies' : 'observations-match',
			'checked_occurrences' => $checked, 'mismatch_occurrences' => $mismatches,
			'mismatch_sources' => count( $badSources ), 'source_sample' => array_slice( array_keys( $badSources ), 0, 100 ),
			'coverage_certified' => false, 'method' => 'compact',
			'sql_direct_matches' => $checked - $reviewed, 'php_reviewed_occurrences' => $reviewed,
		];
	}

	public static function terminalCoverage( IDatabase $db, string $language, int $now ): array {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) || $now < 1 ) {
			throw new \InvalidArgumentException( 'Invalid terminal coverage language or time' );
		}
		$states = [];
		foreach ( self::terminalStateQuery( $db )->limit( 100001 )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			$states[(int)$row->wagp_page] = $row;
			if ( count( $states ) > 100000 ) {
				return [ 'status' => 'state-budget', 'checked_occurrences' => 0, 'coverage_certified' => false ];
			}
		}
		$checked = $mismatches = 0;
		$badSources = [];
		foreach ( $db->newSelectQueryBuilder()->select( [
			'wage_parent', 'wage_target_title', 'wage_target_page', 'wage_target_revision',
			'wage_child', 'wage_resolution', 'wage_trace',
		] )->from( GraphStore::EDGES )->where( [ 'wage_resolution' => [ 'argument', 'wrong-kind' ] ] )
			->orderBy( [ 'wage_parent', 'wage_type', 'wage_position' ] )->limit( 250001 )
			->caller( __METHOD__ )->fetchResultSet() as $row ) {
			if ( $checked >= 250000 ) {
				return [ 'status' => 'edge-budget', 'checked_occurrences' => $checked, 'coverage_certified' => false ];
			}
			$checked++;
			$edge = (array)$row;
			foreach ( [ 'wage_target_page', 'wage_target_revision', 'wage_child' ] as $field ) {
				$edge[$field] = $edge[$field] === null ? null : (int)$edge[$field];
			}
			try {
				if ( RelationRows::targetObservations( [ $edge ] ) === null ) {
					throw new \UnexpectedValueException( 'Invalid terminal observation' );
				}
				$trace = $edge['wage_trace'] === null ? [ [
					'title' => $edge['wage_target_title'], 'id' => $edge['wage_target_page'],
					'revision' => $edge['wage_target_revision'], 'status' => $edge['wage_resolution'],
				] ] : json_decode( $edge['wage_trace'], true, 512, JSON_THROW_ON_ERROR );
				$entry = self::terminalClaim( $edge, end( $trace ) );
				if ( self::terminalStateMatches( $states[$entry['id']] ?? null, $entry, $language, $now ) ) {
					continue;
				}
			} catch ( \JsonException | \UnexpectedValueException $e ) {
				// Malformed claims are discrepancies, not omitted edges.
			}
			$mismatches++;
			$badSources[(int)$row->wage_parent] = true;
		}
		return [
			'status' => $mismatches ? 'discrepancies' : 'observations-match',
			'checked_occurrences' => $checked, 'mismatch_occurrences' => $mismatches,
			'mismatch_sources' => count( $badSources ), 'source_sample' => array_slice( array_keys( $badSources ), 0, 100 ),
			'coverage_certified' => false,
		];
	}

	/**
	 * Independent post-write comparison of a bounded freshly parsed batch.
	 * The caller owns an atomic write transaction and must roll it back if
	 * this throws. No second parse, checkpoint or claim of global coverage.
	 */
	public static function verifyPrepared( array $sources, string $language, bool $deferTerminalStates = false ): array {
		$db = GraphStore::database();
		if ( !$db->trxLevel() || !$sources || count( $sources ) > 10 ) {
			throw new \InvalidArgumentException( 'Expected a bounded prepared batch in a write transaction' );
		}
		$prepared = [];
		$excluded = [];
		foreach ( $sources as $source ) {
			$id = $source['id'];
			$candidate = $source['candidate'];
			if ( $candidate instanceof GraphCandidate ) {
				if ( !GraphCandidate::preparedProjection( $source ) ||
					( $source['template_evidence']['status'] ?? null ) !== 'agrees' ||
					$candidate->language !== $language || $candidate->identity['pageId'] !== $id ) {
					throw new \RuntimeException( 'Missing traced refresh evidence for source ' . $id );
				}
				$prepared[$id] = $source;
			} elseif ( in_array( $source['status'], [ 'missing-source', 'outside-main', 'redirect-source' ], true ) ) {
				$excluded[] = $id;
			} else {
				throw new \RuntimeException( 'Unverified refresh exclusion for source ' . $id );
			}
		}
		if ( $excluded ) {
			foreach ( [ [ GraphStore::PAGES, 'wagp_page' ], [ GraphStore::EDGES, 'wage_parent' ] ] as [ $table, $field ] ) {
				if ( $db->newSelectQueryBuilder()->select( $field )->from( $table )
					->where( [ $field => $excluded ] )->limit( 1 )->caller( __METHOD__ )->fetchField() !== false ) {
					throw new \RuntimeException( 'Excluded refresh source retained graph rows' );
				}
			}
		}
		if ( !$prepared ) {
			return [ 'sources' => 0, 'excluded' => count( $excluded ), 'edges' => 0,
				'literal' => [], 'storage' => [], 'coverage_certified' => false ];
		}
		$report = self::inspectBatch( array_keys( $prepared ), $language, MWTimestamp::time(), true, true, true,
			$prepared, $deferTerminalStates );
		$unwitnessed = array_diff_key( $report['literal_unwitnessed_by_kind'] ?? [], [ 'nonargument' => true ] );
		if ( $report['status'] !== 'observations-match' ||
			( $report['fresh']['matching-candidate'] ?? 0 ) !== count( $prepared ) ||
			( $report['template_witnessed_sources'] ?? 0 ) !== count( $prepared ) ||
			$unwitnessed ) {
			// The aggregate issues can be empty even when a positive source
			// lacks an independent literal witness. Preserve the refusal and
			// report only bounded counts and internal status codes.
			$diagnostic = [
				'status' => $report['status'],
				'issues' => $report['issues'] ?? [],
				'expected_sources' => count( $prepared ),
				'fresh_matching_sources' => $report['fresh']['matching-candidate'] ?? 0,
				'template_witnessed_sources' => $report['template_witnessed_sources'] ?? 0,
				'literal_unwitnessed_by_kind' => $unwitnessed,
			];
			throw new GraphPreparedComparisonFailure( 'Prepared refresh comparison failed for sources ' .
				implode( ',', array_keys( $prepared ) ) . ': ' . json_encode( $diagnostic, JSON_THROW_ON_ERROR ) );
		}
		return $report + [ 'excluded' => count( $excluded ), 'coverage_certified' => false ];
	}

	/**
	 * A redirect without any staged state or outgoing edge is outside stored
	 * coverage. Do not exclude redirects carrying obsolete state or orphan edges.
	 */
	private static function quarantineSourceIds( IDatabase $db, array $ids ): array {
		$states = $db->tableName( GraphStore::PAGES );
		$edges = $db->tableName( GraphStore::EDGES );
		$excluded = $db->newSelectQueryBuilder()->select( 'p.page_id' )->from( 'page', 'p' )
			->where( [
				'p.page_id' => $ids, 'p.page_namespace' => NS_MAIN, 'p.page_is_redirect' => 1,
				"NOT EXISTS (SELECT 1 FROM $states AS g WHERE g.wagp_page=p.page_id)",
				"NOT EXISTS (SELECT 1 FROM $edges AS e WHERE e.wage_parent=p.page_id)",
			] )->caller( __METHOD__ )->fetchFieldValues();
		return array_values( array_diff( $ids, array_map( 'intval', $excluded ) ) );
	}

	private static function hasPending( IDatabase $db ): bool {
		return $db->newSelectQueryBuilder()->select( 'wagc_page' )->from( GraphChangeJournal::TABLE )
			->where( 'wagc_namespace <> -1' )->limit( 1 )->caller( __METHOD__ )->fetchField() !== false;
	}

	/**
	 * Dedicated maintenance only. Short read transactions, no persisted
	 * validation cursor. Optional fresh parsing, no graph/journal updates.
	 * Context-bound mode takes the experimental final journal locks only
	 * after parsing, for the final structural/model/context observations.
	 * It can briefly block source mutations. Release before returning;
	 * the report is NOT a durable permission to publish a checkpoint.
	 * An epoch change, dirty queue or incomplete scan prevents a clean report.
	 * This fence is conditional on complete capture, not established here.
	 * Explicit quarantine observation instead binds the complete bounded dirty
	 * set across the same audit, never reports a clean journal or authorizes
	 * acknowledgement. It releases all locks before returning like clean mode.
	 */
	public static function run( string $language, int $limit = 100000, int $batchSize = 100,
		?callable $progress = null, bool $literal = false, bool $fresh = false, bool $context = false,
		bool $quarantine = false ): array {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) || $limit < 1 ||
			$batchSize < 1 || $batchSize > 100 ) {
			throw new \InvalidArgumentException( 'Invalid stored audit bounds' );
		}
		if ( $context && ( !$fresh || !$literal ) ) {
			throw new \InvalidArgumentException( 'Context-bound audit requires fresh and literal evidence' );
		}
		if ( $quarantine && ( PHP_SAPI !== 'cli' || !$context || !$literal || !$fresh || $limit > 100000 ) ) {
			throw new \InvalidArgumentException( 'Quarantine observation requires bounded fresh literal context-bound CLI audit' );
		}
		$db = GraphStore::database();
		if ( $db->trxLevel() ) {
			throw new \LogicException( 'Stored audit requires a dedicated fresh primary connection' );
		}
		if ( !GraphStore::available( $db ) || !$db->tableExists( GraphChangeJournal::TABLE, __METHOD__ ) ) {
			return [ 'status' => 'not-installed', 'coverage_certified' => false ];
		}
		$commit = static fn () => MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$modelContract = $literal ? GraphLiteralEvidence::inspectModels( $language ) : null;
		if ( $literal && $modelContract['status'] !== 'compatible-models' ) {
			$commit();
			return [ 'status' => 'unavailable-models', 'model_contract' => $modelContract, 'coverage_certified' => false ];
		}
		$contextStart = $context ? GraphValidationContext::inspect( $db ) : null;
		if ( $context && $contextStart['status'] !== 'context-observed' ) {
			$commit();
			return [ 'status' => 'context-unavailable', 'context_start' => $contextStart, 'coverage_certified' => false ];
		}
		$epoch = GraphChangeJournal::epoch( $db );
		$dirtyStart = self::hasPending( $db );
		$quarantineEntries = $quarantine ?
			GraphChangeJournal::pending( $db, GraphChangeJournal::MAX_QUARANTINE_ENTRIES + 1 ) : [];
		if ( $quarantine && ( ( $quarantineEntries[0]['namespace'] ?? null ) !== -2 ||
			count( $quarantineEntries ) > GraphChangeJournal::MAX_QUARANTINE_ENTRIES ) ) {
			$commit();
			return [
				'status' => ( $quarantineEntries[0]['namespace'] ?? null ) !== -2 ?
					'quarantine-absent' : 'quarantine-journal-budget',
				'journal_stable' => false, 'quarantine_tokens_stable' => false,
				'quarantine_entries_observed' => count( $quarantineEntries ),
				'journal_acknowledged' => 0, 'publication_authorized' => false, 'coverage_certified' => false,
			];
		}
		$modelStorage = [];
		if ( $context ) {
			// Check all six model definitions, including unused models.
			$inputs = array_map( static fn ( array $model ): array =>
				[ 'status' => 'public', 'identity' => $model['identity'] ], $modelContract['models'] );
			$modelStorage = array_count_values( GraphInputEvidence::inspect( $db, $inputs ) );
		}
		$through = $quarantine ? GraphInventory::upperBound( $db, true ) :
			(int)$db->newSelectQueryBuilder()->select( 'MAX(wagp_page)' )->from( GraphStore::PAGES )
				->caller( __METHOD__ )->fetchField();
		$inventoryScanned = $redirectsExcluded = 0;
		$issueSample = [];
		$quarantineStates = $quarantine ? self::stateDigest() : null;
		$commit();
		$after = 0;
		$totals = [
			'sources' => 0, 'edges' => 0, 'issue_sources' => 0, 'issues' => [],
			'min_valid_until' => null, 'title_lookups' => 0, 'literal' => [],
			'literal_unwitnessed_by_kind' => [], 'redirect_revisions_checked' => 0,
			'fresh' => [], 'fresh_unavailable' => [], 'fresh_matched_by_kind' => [], 'storage' => [],
			'template_witnessed_sources' => 0, 'template_fetches' => 0,
		];
		while ( $after < $through && ( $quarantine ? $inventoryScanned : $totals['sources'] ) < $limit ) {
			$remaining = min( $batchSize, $limit - ( $quarantine ? $inventoryScanned : $totals['sources'] ) );
			$ids = $quarantine ? GraphInventory::nextIds( $db, true, $after, $through, $remaining ) :
				array_map( 'intval', $db->newSelectQueryBuilder()->select( 'wagp_page' )->from( GraphStore::PAGES )
					->where( [ $db->expr( 'wagp_page', '>', $after ), $db->expr( 'wagp_page', '<=', $through ) ] )
					->orderBy( 'wagp_page' )->limit( $remaining )->caller( __METHOD__ )->fetchFieldValues() );
			if ( !$ids ) {
				$after = $through;
				$commit();
				break;
			}
			$after = end( $ids );
			if ( $quarantine ) {
				$inventoryScanned += count( $ids );
				$before = count( $ids );
				$ids = self::quarantineSourceIds( $db, $ids );
				$redirectsExcluded += $before - count( $ids );
				if ( !$ids ) {
					$commit();
					continue;
				}
			}
			$result = self::inspectBatch( $ids, $language, MWTimestamp::time(), $literal, $fresh, $context,
				null, false, $quarantine, $quarantineStates );
			if ( $quarantine ) {
				// IDs are diagnostic only. A source may be unavailable, not
				// repairable; neither this sample nor the report grants a write.
				// A refused batch budget leaves every member unverified.
				$issueSample = array_merge( $issueSample,
					array_slice( $result['issue_source_ids'] ?? $ids, 0, 100 - count( $issueSample ) ) );
			}
			foreach ( [ 'sources', 'edges', 'issue_sources' ] as $key ) {
				$totals[$key] += $result[$key];
			}
			$totals['title_lookups'] += $result['unique_titles'];
			$totals['template_witnessed_sources'] += $result['template_witnessed_sources'] ?? 0;
			$totals['template_fetches'] += $result['template_fetches'] ?? 0;
			foreach ( $result['literal'] ?? [] as $reason => $count ) {
				$totals['literal'][$reason] = ( $totals['literal'][$reason] ?? 0 ) + $count;
			}
			foreach ( $result['literal_unwitnessed_by_kind'] ?? [] as $kind => $count ) {
				$totals['literal_unwitnessed_by_kind'][$kind] =
					( $totals['literal_unwitnessed_by_kind'][$kind] ?? 0 ) + $count;
			}
			foreach ( [ 'fresh', 'fresh_unavailable', 'fresh_matched_by_kind', 'storage' ] as $field ) {
				foreach ( $result[$field] ?? [] as $reason => $count ) {
					$totals[$field][$reason] = ( $totals[$field][$reason] ?? 0 ) + $count;
				}
			}
			$totals['redirect_revisions_checked'] += $result['redirect_revisions_checked'] ?? 0;
			foreach ( $result['issues'] as $reason => $count ) {
				$totals['issues'][$reason] = ( $totals['issues'][$reason] ?? 0 ) + $count;
			}
			if ( $result['min_valid_until'] !== null ) {
				$totals['min_valid_until'] = $totals['min_valid_until'] === null ? $result['min_valid_until'] :
					min( $totals['min_valid_until'], $result['min_valid_until'] );
			}
			$commit();
			if ( $progress !== null ) {
				$progress( $totals );
			}
		}
		// All source parses and progress callbacks have finished. The
		// final consistent reads start in a fresh transaction, AFTER
		// locking the original epoch and both empty dirty-key ranges.
		// Do not accept a report or proof supplied by another invocation.
		if ( $context && $db->trxLevel() ) {
			throw new \LogicException( 'Final audit boundary requires a fresh transaction' );
		}
		$finish = static function () use (
			$db, $language, $epoch, $literal, $modelContract, $context, $quarantine, $quarantineEntries
		): array {
			$boundary = $quarantine ? GraphChangeJournal::lockQuarantineEpoch( $db, $epoch, $quarantineEntries ) :
				( $context ? GraphChangeJournal::lockCleanEpoch( $db, $epoch ) : 'not-requested' );
			$structural = GraphCoverage::inspect( $db, $language, MWTimestamp::time() );
			$endEpoch = GraphChangeJournal::epoch( $db );
			$dirtyEnd = self::hasPending( $db );
			$modelStable = !$literal || GraphLiteralEvidence::inspectModels( $language ) === $modelContract;
			$contextEnd = $context ? GraphValidationContext::inspect( $db ) : null;
			$inventoryEnd = $quarantine ? GraphInventory::upperBound( $db, true ) : null;
			return compact( 'boundary', 'structural', 'endEpoch', 'dirtyEnd', 'modelStable', 'contextEnd', 'inventoryEnd' );
		};
		$boundaryStart = hrtime( true );
		$final = $context ? $db->doAtomicSection( __METHOD__, $finish, IDatabase::ATOMIC_CANCELABLE ) : $finish();
		$commit();
		$boundaryMs = $context ? round( ( hrtime( true ) - $boundaryStart ) / 1e6, 3 ) : null;
		$structural = $final['structural'];
		$endEpoch = $final['endEpoch'];
		$dirtyEnd = $final['dirtyEnd'];
		$modelStable = $final['modelStable'];
		$contextEnd = $final['contextEnd'];
		$contextStable = !$context || ( $contextEnd['status'] === 'context-observed' &&
			$contextStart['context_sha256'] === $contextEnd['context_sha256'] );
		$complete = $after >= $through;
		$cleanStable = $epoch === $endEpoch && !$dirtyStart && !$dirtyEnd &&
			( !$context || $final['boundary'] === 'locked' );
		$quarantineStable = $quarantine && $epoch === $endEpoch && $dirtyStart && $dirtyEnd &&
			$final['boundary'] === 'quarantine-locked';
		$stable = $quarantine ? $quarantineStable : $cleanStable;
		$structuralGaps = array_filter( [
			$structural['source_gap'], $structural['obsolete_state'], $structural['orphan_edge'],
		], static fn ( ?int $value ): bool => $value !== null );
		$expired = $totals['min_valid_until'] !== null && $totals['min_valid_until'] <= MWTimestamp::time();
		$freshMissing = $fresh ? $totals['sources'] - ( $totals['fresh']['matching-candidate'] ?? 0 ) : null;
		$status = match ( true ) {
			!$complete => 'incomplete-scan',
			!$stable => 'journal-not-stable',
			$quarantine && $final['inventoryEnd'] !== $through => 'inventory-changed',
			!$modelStable => 'model-contract-changed',
			!$contextStable => 'context-changed',
			$totals['issue_sources'] > 0 || $structuralGaps || $expired || ( $fresh && $freshMissing !== 0 ) ||
				( $context && ( ( $modelStorage['agrees'] ?? 0 ) !== count( $modelContract['models'] ) ||
					$totals['template_witnessed_sources'] !== $totals['sources'] ) ) => 'discrepancies',
			// A quarantined audit cannot accept unwitnessed positive
			// sources, even when the ordinary diagnostic would report
			// matching observations. Preserve the existing clean mode.
			$quarantine && ( !$totals['sources'] || $totals['min_valid_until'] === null ||
				$totals['sources'] - ( $totals['literal']['agrees'] ?? 0 ) !==
				( $totals['literal_unwitnessed_by_kind']['nonargument'] ?? 0 ) ) => 'discrepancies',
			default => $quarantine ? 'quarantine-observations-match' : 'observations-match',
		};
		ksort( $totals['issues'], SORT_STRING );
		return [
			'status' => $status, 'complete_staged_scan' => $complete,
			'journal_stable' => $cleanStable, 'pending_at_start' => $dirtyStart, 'pending_at_end' => $dirtyEnd,
			'epoch_start' => $epoch, 'epoch_end' => $endEpoch,
			'final_boundary' => $final['boundary'], 'final_boundary_ms' => $boundaryMs,
			'structural_gaps' => [
				'source_gap' => $structural['source_gap'] !== null,
				'obsolete_state' => $structural['obsolete_state'] !== null,
				'orphan_edge' => $structural['orphan_edge'] !== null,
			],
			'expired_during_scan' => $expired,
			'literal_enabled' => $literal, 'model_contract_stable' => $modelStable,
			'fresh_enabled' => $fresh, 'fresh_sources_without_agreement' => $freshMissing,
			'context_enabled' => $context, 'context_stable' => $contextStable,
			'storage_enabled' => $context, 'model_storage' => $modelStorage,
			'context_start' => $contextStart, 'context_end' => $contextEnd,
			'model_contract_sha256' => $literal ? hash( 'sha256', serialize( $modelContract ) ) : null,
			// A clean observations audit can still have unknown source
			// witnesses. Count even uninspected/missing witnesses rather
			// than infer complete coverage from the absence of mismatches.
			'literal_sources_without_agreement' => $literal ?
				$totals['sources'] - ( $totals['literal']['agrees'] ?? 0 ) : null,
			'coverage_certified' => false,
		] + $totals + ( $quarantine ? [
			'quarantine_tokens_stable' => $quarantineStable,
			'quarantine_entries_observed' => count( $quarantineEntries ),
			'quarantine_inventory_through' => $through,
			'quarantine_inventory_scanned' => $inventoryScanned,
			'quarantine_state_sha256' => hash_final( $quarantineStates ),
			'quarantine_inventory_complete' => $complete && $final['inventoryEnd'] === $through,
			'quarantine_redirects_excluded' => $redirectsExcluded,
			'quarantine_issue_source_sample' => $issueSample,
			'quarantine_issue_sample_truncated' => $totals['issue_sources'] > count( $issueSample ),
			'journal_acknowledged' => 0, 'publication_authorized' => false,
		] : [] );
	}
}

/** A verified refresh comparison failed; the entire caller transaction must roll back. */
final class GraphPreparedComparisonFailure extends \RuntimeException {
}
