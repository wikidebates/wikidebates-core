<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use RuntimeException;

// Also load the formatter in standalone preview and test worktrees.
if ( !class_exists( ReferenceFormatting::class, false ) ) {
	require_once __DIR__ . '/ReferenceFormatting.php';
}

/**
 * Offline reconciliation. A candidate is not an equivalence decision.
 * The current wiki content is still authoritative.
 */
final class Reconciliation {
	public const VERSION = 1;
	public const STRUCTURE_PLAN = 'bibliography-structure-plan';
	public const ENRICHMENT_PLAN = 'bibliography-enrichment-plan';
	public const METADATA_PLAN = 'bibliography-metadata-plan';

	/** The export contains metadata and revision identities, never quote text. */
	public static function addPage( array &$references, array $scan, int $id, int $revision ): void {
		foreach ( $scan['occurrences'] as $record ) {
			$hash = $record['hash'];
			$references[$hash] ??= [
				'hash' => $hash, 'fields' => $record['fields'],
				'pages' => [], 'occurrences' => 0,
			];
			$entry = &$references[$hash];
			$entry['pages'][$id] ??= [
				'id' => $id, 'revision' => $revision,
				'occurrences' => 0, 'editable_occurrences' => 0,
				'empty_metadata_occurrences' => 0, 'empty_metadata_parameters' => 0,
			];
			$empty = count( $record['empty_metadata'] ?? [] );
			$entry['pages'][$id]['empty_metadata_occurrences'] += (int)( $empty > 0 );
			$entry['pages'][$id]['empty_metadata_parameters'] += $empty;
			$entry['pages'][$id]['occurrences']++;
			$entry['pages'][$id]['editable_occurrences'] += (int)$record['editable'];
			$entry['occurrences']++;
			unset( $entry );
		}
	}

	public static function finish( array $references ): array {
		ksort( $references, SORT_STRING );
		foreach ( $references as &$reference ) {
			ksort( $reference['pages'], SORT_NUMERIC );
			$reference['pages'] = array_values( $reference['pages'] );
		}
		unset( $reference );
		return array_values( $references );
	}

	/**
	 * Linear-ish candidate blocking, not an all-pairs comparison. Exact title
	 * groups preserve edition conflicts; author+title-token groups catch
	 * some title variants. Overlapping groups MUST NOT be transitively merged.
	 */
	public static function candidates( array $references ): array {
		$blocks = [];
		foreach ( $references as $record ) {
			$fields = $record['fields'];
			$kind = isset( $fields['article'] ) ? 'article' : 'work';
			$title = ReferenceExtractor::normalize( $fields[$kind] ?? '' );
			if ( $title === '' ) {
				continue;
			}
			$hash = $record['hash'];
			$blocks['title:' . $kind . ':' . $title][$hash] = $hash;
			$authors = array_values( array_unique( explode( ' ',
				ReferenceExtractor::normalize( $fields['authors'] ?? '' )
			) ) );
			$words = array_values( array_unique( explode( ' ', $title ) ) );
			// Limit pathological inputs; exact-title blocking still works.
			foreach ( array_slice( $authors, 0, 12 ) as $author ) {
				if ( mb_strlen( $author ) < 4 ) {
					continue;
				}
				foreach ( array_slice( $words, 0, 12 ) as $word ) {
					if ( mb_strlen( $word ) < 4 ) {
						continue;
					}
					$blocks['author-title:' . $kind . ':' . $author . ':' . $word][$hash] = $hash;
				}
			}
		}
		ksort( $blocks, SORT_STRING );
		$groups = [];
		$seen = [];
		foreach ( $blocks as $key => $hashes ) {
			if ( count( $hashes ) < 2 ) {
				continue;
			}
			sort( $hashes, SORT_STRING );
			$signature = hash( 'sha256', implode( ',', $hashes ) );
			// Do not output the same set of candidates for every shared word.
			if ( isset( $seen[$signature] ) ) {
				$groups[$seen[$signature]]['keys'][] = $key;
				continue;
			}
			$seen[$signature] = count( $groups );
			$groups[] = [ 'keys' => [ $key ], 'hashes' => $hashes ];
		}
		usort( $groups, static fn ( array $a, array $b ): int =>
			[ count( $b['hashes'] ), $a['keys'][0] ] <=> [ count( $a['hashes'] ), $b['keys'][0] ]
		);
		return $groups;
	}

	/** Validate the snapshot before accepting any plan. */
	public static function snapshot( array $data ): array {
		if ( ( $data['version'] ?? null ) !== self::VERSION ||
			!is_string( $data['wiki'] ?? null ) || $data['wiki'] === '' ||
			!is_string( $data['language'] ?? null ) ||
			!ReferenceExtractor::config( $data['language'] ) ||
			!is_array( $data['references'] ?? null ) || !array_is_list( $data['references'] ) ) {
			throw new RuntimeException( 'Invalid bibliography snapshot.' );
		}
		$refs = [];
		$fields = ReferenceExtractor::config( $data['language'] )['fields'];
		foreach ( $data['references'] as $record ) {
			$hash = $record['hash'] ?? '';
			$metadata = $record['fields'] ?? null;
			if ( !is_string( $hash ) || !preg_match( '/^[a-f0-9]{64}$/D', $hash ) ||
				isset( $refs[$hash] ) || !is_array( $metadata ) ||
				array_diff_key( $metadata, $fields ) ||
				!is_array( $record['pages'] ?? null ) || !array_is_list( $record['pages'] ) ||
				!$record['pages'] ) {
				throw new RuntimeException( 'Invalid reference identity or pages.' );
			}
			// Hash the canonical field order, independently of JSON key order.
			$ordered = [];
			foreach ( $fields as $key => $_ ) {
				if ( !array_key_exists( $key, $metadata ) ) {
					continue;
				}
				$value = $metadata[$key];
				if ( !is_string( $value ) || $value === '' || $value !== trim( $value ) ||
					mb_strlen( $value ) > 1000 || preg_match( '/[{}<>|\[\]\x00-\x1f\x7f]/u', $value ) ) {
					throw new RuntimeException( 'Invalid literal reference field.' );
				}
				$ordered[$key] = $value;
			}
			if ( hash( 'sha256', json_encode( $ordered, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ) !== $hash ||
				( ReferenceExtractor::normalize( $ordered['work'] ?? '' ) === '' &&
					ReferenceExtractor::normalize( $ordered['article'] ?? '' ) === '' ) ) {
				throw new RuntimeException( 'Snapshot field hash mismatch.' );
			}
			$pages = [];
			foreach ( $record['pages'] as $page ) {
				$id = $page['id'] ?? null;
				$revision = $page['revision'] ?? null;
				$count = $page['occurrences'] ?? null;
				$editable = $page['editable_occurrences'] ?? null;
				if ( !is_int( $id ) || $id <= 0 || isset( $pages[$id] ) ||
					!is_int( $revision ) || $revision <= 0 ||
					!is_int( $count ) || $count <= 0 ||
					!is_int( $editable ) || $editable < 0 || $editable > $count ) {
					throw new RuntimeException( 'Invalid page/revision identity.' );
				}
				// Old exports remain valid for ordinary plans. Cleanup needs
				// fresh per-page counts; never guess them from identity hashes.
				if ( array_key_exists( 'empty_metadata_occurrences', $page ) ||
					array_key_exists( 'empty_metadata_parameters', $page ) ) {
					$empty = $page['empty_metadata_occurrences'] ?? null;
					$parameters = $page['empty_metadata_parameters'] ?? null;
					if ( !is_int( $empty ) || $empty < 0 || $empty > $count ||
						!is_int( $parameters ) || $parameters < $empty ||
						$parameters > $empty * count( $fields ) ) {
						throw new RuntimeException( 'Invalid empty metadata counts.' );
					}
				}
				$pages[$id] = $page;
			}
			$refs[$hash] = [ 'fields' => $ordered, 'pages' => $pages ];
		}
		return $refs;
	}

	/**
	 * Each explicit plan maps one observed reference to another observed
	 * reference. No new facts or free-form wikitext can be generated by an AI.
	 * An incomplete source must not silently acquire a different edition.
	 *
	 * @return array Per-page actions with frozen revision IDs.
	 */
	public static function plan( array $snapshot, string $digest, array $plan ): array {
		$refs = self::snapshot( $snapshot );
		if ( ( $plan['version'] ?? null ) !== self::VERSION ||
			( $plan['wiki'] ?? null ) !== $snapshot['wiki'] ||
			( $plan['snapshot_sha256'] ?? null ) !== $digest ||
			!is_array( $plan['corrections'] ?? null ) || !array_is_list( $plan['corrections'] ) ) {
			throw new RuntimeException( 'Plan does not match the exported snapshot.' );
		}
		$keyboard = $plan['keyboard_normalization'] ?? false;
		if ( !is_bool( $keyboard ) ) {
			throw new RuntimeException( 'Invalid keyboard normalization option.' );
		}
		if ( ( $plan['type'] ?? null ) === self::ENRICHMENT_PLAN ) {
			if ( $keyboard || ( $snapshot['sample'] ?? null ) !== false ) {
				throw new RuntimeException( 'Enrichment requires a separate plan and a full export.' );
			}
			return self::enrichmentPlan( $refs, $plan, $snapshot['language'] );
		}
		if ( ( $plan['type'] ?? null ) === self::STRUCTURE_PLAN ) {
			if ( $keyboard || ( $snapshot['sample'] ?? null ) !== false ) {
				throw new RuntimeException( 'Structure corrections require a full export and a separate plan.' );
			}
			return self::structurePlan( $refs, $plan, $snapshot['language'] );
		}
		if ( ( $plan['type'] ?? null ) === self::METADATA_PLAN ) {
			if ( $keyboard || ( $snapshot['sample'] ?? null ) !== false ||
				array_diff_key( $plan, array_flip( [
					'version', 'type', 'wiki', 'snapshot_sha256', 'corrections', 'keyboard_normalization',
				] ) ) ) {
				throw new RuntimeException( 'Reviewed metadata requires a separate plan and a full export.' );
			}
			return self::metadataPlan( $refs, $plan, $snapshot['language'] );
		}
		$sources = [];
		$targets = [];
		$actions = [];
		foreach ( $plan['corrections'] as $correction ) {
			$from = $correction['from'] ?? null;
			$to = $correction['to'] ?? null;
			$reason = $correction['reason'] ?? null;
			if ( !is_string( $from ) || !is_string( $to ) ||
				!isset( $refs[$from], $refs[$to] ) || $from === $to ||
				isset( $sources[$from] ) || !is_string( $reason ) || trim( $reason ) === '' ) {
				throw new RuntimeException( 'Invalid, unknown or repeated correction.' );
			}
			$sources[$from] = true;
			$targets[$to] = true;
			$before = $refs[$from]['fields'];
			$after = $refs[$to]['fields'];
			if ( isset( $before['article'] ) !== isset( $after['article'] ) ) {
				throw new RuntimeException( 'Cannot reconcile a book with an article.' );
			}
			foreach ( [ 'date', 'volume', 'number' ] as $key ) {
				if ( !isset( $before[$key], $after[$key] ) || $before[$key] === $after[$key] ) {
					continue;
				}
				if ( $key === 'date' ) {
					$day = ReferenceExtractor::dateKey( $before[$key], $snapshot['language'] );
					if ( $day !== null && $day === ReferenceExtractor::dateKey( $after[$key], $snapshot['language'] ) ) {
						continue;
					}
				}
				throw new RuntimeException( 'Conflicting or ambiguous edition field: ' . $key );
			}
			$changes = [];
			foreach ( $after as $key => $value ) {
				if ( $key !== 'link' && ( $before[$key] ?? null ) !== $value ) {
					$changes[$key] = $value;
				}
			}
			foreach ( $before as $key => $value ) {
				if ( $key !== 'link' && !isset( $after[$key] ) ) {
					throw new RuntimeException( 'Target omits an existing bibliographic field: ' . $key );
				}
			}
			if ( !$changes ) {
				throw new RuntimeException( 'No metadata change (links are always preserved).' );
			}
			// Human approval is always required. Explicit evidence is also
			// required when supplying missing edition-specific information.
			$editionFields = [ 'date', 'volume', 'number', 'publisher', 'place' ];
			$editionChanges = array_intersect_key( $changes, array_flip( $editionFields ) );
			if ( $editionChanges && ( !is_string( $correction['edition_evidence'] ?? null ) ||
				trim( $correction['edition_evidence'] ) === '' ) ) {
				throw new RuntimeException( 'Edition-specific changes require explicit evidence.' );
			}
			$pages = self::selectedPages( $refs[$from]['pages'], $correction );
			foreach ( $pages as $id => $page ) {
				$actions[$id] ??= [ 'revision' => $page['revision'], 'rules' => [] ];
				if ( $actions[$id]['revision'] !== $page['revision'] ) {
					throw new RuntimeException( 'Conflicting snapshot revisions for one page.' );
				}
				$actions[$id]['rules'][$from] = [
					'changes' => $changes, 'count' => $page['occurrences'],
					'editable' => $page['editable_occurrences'], 'to' => $to,
				];
			}
		}
		if ( array_intersect_key( $sources, $targets ) ) {
			throw new RuntimeException( 'Chained or cyclic plans are refused.' );
		}
		if ( $keyboard ) {
			$actions = self::keyboardActions( $refs, $actions, $snapshot['language'] );
		}
		ksort( $actions, SORT_NUMERIC );
		return $actions;
	}

	private static function selectedPages( array $pages, array $correction ): array {
		if ( !array_key_exists( 'pages', $correction ) ) {
			return $pages;
		}
		$ids = $correction['pages'];
		if ( !is_array( $ids ) || !array_is_list( $ids ) || !$ids ) {
			throw new RuntimeException( 'Invalid selected page list.' );
		}
		$selected = [];
		foreach ( $ids as $id ) {
			if ( !is_int( $id ) || !isset( $pages[$id] ) || isset( $selected[$id] ) ) {
				throw new RuntimeException( 'Unknown or duplicate selected page.' );
			}
			$selected[$id] = $pages[$id];
		}
		return $selected;
	}

	/**
	 * Missing authors and optional empty metadata cleanup only. A cleanup
	 * rule can retain the same exact identity but change the source bytes.
	 * Evidence is reviewed outside the writer; no network access here.
	 */
	private static function enrichmentPlan( array $refs, array $plan, string $language ): array {
		$cleanup = $plan['remove_empty_metadata'] ?? false;
		if ( !is_bool( $cleanup ) ) {
			throw new RuntimeException( 'Invalid empty metadata cleanup option.' );
		}
		$actions = $sources = $targets = [];
		$allowed = array_flip( [ 'from', 'authors', 'reason', 'evidence', 'pages' ] );
		foreach ( $plan['corrections'] as $correction ) {
			if ( !is_array( $correction ) || array_diff_key( $correction, $allowed ) ) {
				throw new RuntimeException( 'Enrichment accepts only reviewed missing authors.' );
			}
			$from = $correction['from'] ?? null;
			$evidence = $correction['evidence'] ?? null;
			if ( !is_string( $from ) || !isset( $refs[$from] ) || isset( $sources[$from] ) ||
				isset( $refs[$from]['fields']['authors'] ) ||
				!is_string( $correction['reason'] ?? null ) || trim( $correction['reason'] ) === '' ||
				!is_array( $evidence ) ) {
				throw new RuntimeException( 'Unknown, repeated or already attributed source.' );
			}
			$authors = self::structureValue( $correction['authors'] ?? null, $language );
			if ( !ReferenceAuthorAudit::usableAuthors( $authors, $language ) ) {
				throw new RuntimeException( 'Missing, generic or unsafe author attribution.' );
			}
			if ( ( $evidence['kind'] ?? null ) === 'corpus' ) {
				$donors = $evidence['donors'] ?? null;
				if ( !is_array( $donors ) || !array_is_list( $donors ) || !$donors || count( $donors ) > 256 ) {
					throw new RuntimeException( 'Missing exact corpus attribution evidence.' );
				}
				foreach ( $donors as $donor ) {
					if ( !is_array( $donor ) || !is_string( $donor['wiki'] ?? null ) || $donor['wiki'] === '' ||
						!is_string( $donor['hash'] ?? null ) || !preg_match( '/^[a-f0-9]{64}$/D', $donor['hash'] ) ) {
						throw new RuntimeException( 'Invalid corpus donor identity.' );
					}
				}
			} elseif ( ( $evidence['kind'] ?? null ) === 'external' ) {
				$url = $evidence['url'] ?? null;
				if ( !is_string( $url ) || strlen( $url ) > 4096 ||
					!filter_var( $url, FILTER_VALIDATE_URL ) || !preg_match( '~^https?://~i', $url ) ||
					parse_url( $url, PHP_URL_USER ) !== null || parse_url( $url, PHP_URL_PASS ) !== null ||
					!is_string( $evidence['note'] ?? null ) || trim( $evidence['note'] ) === '' ) {
					throw new RuntimeException( 'External attribution requires an explicit source and justification.' );
				}
			} else {
				throw new RuntimeException( 'Unknown attribution evidence kind.' );
			}
			$after = $refs[$from]['fields'] + [ 'authors' => $authors ];
			$ordered = [];
			foreach ( ReferenceExtractor::config( $language )['fields'] as $key => $_ ) {
				if ( isset( $after[$key] ) ) {
					$ordered[$key] = $after[$key];
				}
			}
			$to = hash( 'sha256', json_encode( $ordered, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
			$sources[$from] = $targets[$to] = true;
			foreach ( self::selectedPages( $refs[$from]['pages'], $correction ) as $id => $page ) {
				$actions[$id] ??= [ 'revision' => $page['revision'], 'rules' => [] ];
				if ( $actions[$id]['revision'] !== $page['revision'] ) {
					throw new RuntimeException( 'Conflicting snapshot revisions for one page.' );
				}
				$actions[$id]['rules'][$from] = [
					'changes' => [ 'authors' => $authors ], 'count' => $page['occurrences'],
					'editable' => $page['editable_occurrences'], 'to' => $to,
					'structure' => 'complete_authors',
				];
			}
		}
		if ( array_intersect_key( $sources, $targets ) ) {
			throw new RuntimeException( 'Chained or cyclic plans are refused.' );
		}
		if ( $cleanup ) {
			foreach ( $refs as $hash => $ref ) {
				foreach ( $ref['pages'] as $id => $page ) {
					if ( !isset( $page['empty_metadata_occurrences'], $page['empty_metadata_parameters'] ) ) {
						throw new RuntimeException( 'Empty metadata cleanup requires a fresh export with counts.' );
					}
					if ( $page['editable_occurrences'] !== $page['occurrences'] ) {
						continue;
					}
					if ( !$page['empty_metadata_occurrences'] ) {
						continue;
					}
					$actions[$id] ??= [ 'revision' => $page['revision'], 'rules' => [] ];
					if ( $actions[$id]['revision'] !== $page['revision'] ) {
						throw new RuntimeException( 'Conflicting snapshot revisions for one page.' );
					}
					$actions[$id]['rules'][$hash] ??= [
						'changes' => [], 'count' => $page['occurrences'],
						'editable' => $page['editable_occurrences'], 'to' => $hash,
						'structure' => 'remove_empty_metadata',
						'changed_count' => $page['empty_metadata_occurrences'],
					];
					$actions[$id]['rules'][$hash]['clean_empty_metadata'] = true;
				}
			}
		}
		ksort( $actions, SORT_NUMERIC );
		foreach ( $actions as &$action ) {
			ksort( $action['rules'], SORT_STRING );
		}
		unset( $action );
		return $actions;
	}

	/** New structural metadata must be literal and already keyboard-normalized. */
	private static function structureValue( $value, string $language ): string {
		if ( !is_string( $value ) || $value === '' || $value !== trim( $value ) ||
			!preg_match( '//u', $value ) || mb_strlen( $value ) > 1000 ||
			preg_match( '/[{}<>|\[\]\x00-\x1f\x7f]/u', $value ) ||
			str_contains( $value, "''" ) || str_contains( $value, '~~~' ) ||
			preg_match( '~(?:[a-z][a-z0-9+.-]*://|www\.|mailto:|//)~i', $value ) ||
			ReferenceExtractor::hasKeyboardVariants( $value, $language ) ||
			ReferenceExtractor::normalize( $value ) === '' ) {
			throw new RuntimeException( 'Invalid literal structural metadata.' );
		}
		return $value;
	}

	/**
	 * Explicitly reviewed structural corrections are a different plan type.
	 * Derive a small set of title movements or missing fields, never accept
	 * arbitrary field patches. All unrelated metadata, including the link,
	 * stays byte-for-byte identical. The cited evidence is an editorial
	 * assertion to review, not a document fetched or verified by this code.
	 */
	private static function structurePlan( array $refs, array $plan, string $language ): array {
		$sources = $targets = $actions = [];
		$allowed = [
			'complete_article' => [ 'article' ],
			'complete_work' => [ 'publication' ],
			'work_to_article' => [ 'publication' ],
			'article_to_work' => [],
			'article_to_work_and_publisher' => [],
		];
		$common = array_flip( [ 'from', 'operation', 'reason', 'evidence', 'source_url', 'pages' ] );
		foreach ( $plan['corrections'] as $correction ) {
			if ( !is_array( $correction ) ) {
				throw new RuntimeException( 'Invalid structural correction.' );
			}
			$from = $correction['from'] ?? null;
			$operation = $correction['operation'] ?? null;
			$url = $correction['source_url'] ?? null;
			if ( !is_string( $from ) || !isset( $refs[$from] ) || isset( $sources[$from] ) ||
				!is_string( $operation ) || !isset( $allowed[$operation] ) ||
				array_diff_key( $correction, $common + array_flip( $allowed[$operation] ) ) ||
				!is_string( $correction['reason'] ?? null ) || trim( $correction['reason'] ) === '' ||
				!is_string( $correction['evidence'] ?? null ) || trim( $correction['evidence'] ) === '' ||
				!is_string( $url ) || strlen( $url ) > 2048 || !filter_var( $url, FILTER_VALIDATE_URL ) ||
				!preg_match( '~^https?://~i', $url ) ||
				parse_url( $url, PHP_URL_USER ) !== null || parse_url( $url, PHP_URL_PASS ) !== null ) {
				throw new RuntimeException( 'Invalid, unknown or repeated structural correction or missing evidence.' );
			}
			$before = $refs[$from]['fields'];
			$article = $before['article'] ?? null;
			$work = $before['work'] ?? null;
			$after = $before;
			switch ( $operation ) {
				case 'complete_article':
					if ( $article !== null || $work === null ) {
						throw new RuntimeException( 'Expected a publication without an article title.' );
					}
					$after['article'] = self::structureValue( $correction['article'] ?? null, $language );
					break;
				case 'complete_work':
					if ( $article === null || $work !== null ) {
						throw new RuntimeException( 'Expected an article without a publication.' );
					}
					$after['work'] = self::structureValue( $correction['publication'] ?? null, $language );
					break;
				case 'work_to_article':
					if ( $article !== null || $work === null ) {
						throw new RuntimeException( 'Expected an article title misplaced in work.' );
					}
					$after['article'] = self::structureValue( $work, $language );
					$after['work'] = self::structureValue( $correction['publication'] ?? null, $language );
					break;
				case 'article_to_work':
					// Only an empty or redundant work value can disappear.
					if ( $article === null || ( $work !== null && $work !== $article &&
						$work !== ( $before['publisher'] ?? null ) ) ) {
						throw new RuntimeException( 'Reclassification would discard a distinct work value.' );
					}
					$after['work'] = self::structureValue( $article, $language );
					unset( $after['article'] );
					break;
				case 'article_to_work_and_publisher':
					if ( $article === null || $work === null || $work === $article ||
						isset( $before['publisher'] ) ) {
						throw new RuntimeException( 'Expected a misplaced publisher and an empty publisher field.' );
					}
					$after['work'] = self::structureValue( $article, $language );
					$after['publisher'] = self::structureValue( $work, $language );
					unset( $after['article'] );
					break;
			}
			if ( isset( $after['article'], $after['work'] ) &&
				ReferenceExtractor::normalize( $after['article'] ) === ReferenceExtractor::normalize( $after['work'] ) ) {
				throw new RuntimeException( 'Article and publication must remain distinct in this plan.' );
			}
			$ordered = $changes = [];
			foreach ( ReferenceExtractor::config( $language )['fields'] as $key => $_ ) {
				if ( isset( $after[$key] ) ) {
					$ordered[$key] = $after[$key];
				}
				if ( ( $before[$key] ?? null ) !== ( $after[$key] ?? null ) ) {
					// Only the title of a reclassified autonomous work
					// is cleared; the original title survives in work.
					$changes[$key] = $after[$key] ?? '';
				}
			}
			$to = hash( 'sha256', json_encode( $ordered, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
			if ( !$changes || $to === $from ) {
				throw new RuntimeException( 'No structural change.' );
			}
			$sources[$from] = $targets[$to] = true;
			foreach ( self::selectedPages( $refs[$from]['pages'], $correction ) as $id => $page ) {
				$actions[$id] ??= [ 'revision' => $page['revision'], 'rules' => [] ];
				if ( $actions[$id]['revision'] !== $page['revision'] ) {
					throw new RuntimeException( 'Conflicting snapshot revisions for one page.' );
				}
				$actions[$id]['rules'][$from] = [
					'changes' => $changes, 'count' => $page['occurrences'],
					'editable' => $page['editable_occurrences'], 'to' => $to,
					'structure' => $operation, 'clean_empty_metadata' => true,
				];
			}
		}
		if ( array_intersect_key( $sources, $targets ) ) {
			throw new RuntimeException( 'Chained or cyclic plans are refused.' );
		}
		ksort( $actions, SORT_NUMERIC );
		return $actions;
	}

	/**
	 * Compare edition fields without inferring precision, chronology or
	 * equivalence between distinct editions.
	 */
	private static function sameEditionValue( string $key, string $a, string $b, string $language ): bool {
		if ( $a === $b ) {
			return true;
		}
		if ( $key !== 'date' ) {
			return false;
		}
		$day = ReferenceExtractor::dateKey( $a, $language );
		return $day !== null && $day === ReferenceExtractor::dateKey( $b, $language );
	}

	private static function compatibleEditionMetadata( array $a, array $b, string $language ): bool {
		foreach ( [ 'date', 'volume', 'number' ] as $key ) {
			if ( isset( $a[$key], $b[$key] ) &&
				!self::sameEditionValue( $key, $a[$key], $b[$key], $language ) ) {
				return false;
			}
		}
		foreach ( [ 'publisher', 'place' ] as $key ) {
			if ( isset( $a[$key], $b[$key] ) &&
				ReferenceExtractor::normalize( $a[$key] ) !== ReferenceExtractor::normalize( $b[$key] ) ) {
				return false;
			}
		}
		return true;
	}

	/**
	 * Corpus evidence is an exact observed value, not an arbitrary donor.
	 * The reviewer still decides identity: even one URL can host several
	 * publications. Without an identical URL require a complete matching
	 * author/title/date/publisher anchor.
	 */
	private static function compatibleMetadataDonor( array $before, array $donor, string $language ): bool {
		$kind = isset( $before['article'] ) ? 'article' : 'work';
		if ( isset( $before['article'] ) !== isset( $donor['article'] ) ||
			!isset( $before[$kind], $donor[$kind] ) ||
			ReferenceExtractor::normalize( $before[$kind] ) !== ReferenceExtractor::normalize( $donor[$kind] ) ) {
			return false;
		}
		if ( !self::compatibleEditionMetadata( $before, $donor, $language ) ) {
			return false;
		}
		if ( isset( $before['link'], $donor['link'] ) && $before['link'] === $donor['link'] ) {
			return true;
		}
		foreach ( [ 'authors', 'date', 'publisher' ] as $key ) {
			if ( !isset( $before[$key], $donor[$key] ) ||
				!self::sameEditionValue( $key, $before[$key], $donor[$key], $language ) ) {
				return false;
			}
		}
		// With different URLs the containing publication is also significant.
		return $kind === 'work' || ( isset( $before['work'], $donor['work'] ) &&
			$before['work'] === $donor['work'] );
	}

	/**
	 * Explicit, reviewed literal field replacements or completions.
	 * A new identity may be constructed from several observed references or
	 * external evidence, but no field is deleted, no link is changed and no
	 * conflicting date/volume/issue is overwritten. Evidence URLs are
	 * editorial assertions, never fetched by the writer.
	 */
	private static function metadataPlan( array $refs, array $plan, string $language ): array {
		$actions = $sources = $targets = $donorFields = $changedFields = [];
		$allowed = array_flip( [ 'from', 'changes', 'reason', 'evidence', 'pages' ] );
		$fields = ReferenceExtractor::config( $language )['fields'];
		$editableFields = array_diff_key( $fields, [ 'link' => true ] );
		foreach ( $plan['corrections'] as $correction ) {
			if ( !is_array( $correction ) || array_diff_key( $correction, $allowed ) ) {
				throw new RuntimeException( 'Invalid reviewed metadata correction.' );
			}
			$from = $correction['from'] ?? null;
			$changes = $correction['changes'] ?? null;
			$evidence = $correction['evidence'] ?? null;
			if ( !is_string( $from ) || !isset( $refs[$from] ) || isset( $sources[$from] ) ||
				!is_array( $changes ) || !$changes || array_diff_key( $changes, $editableFields ) ||
				!is_array( $evidence ) || array_diff_key( $evidence, $changes ) ||
				array_diff_key( $changes, $evidence ) ||
				!is_string( $correction['reason'] ?? null ) || trim( $correction['reason'] ) === '' ) {
				throw new RuntimeException( 'Unknown or repeated source, invalid fields or missing field evidence.' );
			}
			$before = $refs[$from]['fields'];
			$after = $before;
			$donors = [];
			foreach ( $changes as $key => $raw ) {
				$value = self::structureValue( $raw, $language );
				$old = $before[$key] ?? null;
				if ( $old === $value || ( $key === 'article' && $old === null ) ||
					( $old !== null && ReferenceExtractor::quotationMarks( $old ) !==
						ReferenceExtractor::quotationMarks( $value ) ) ||
					( $key === 'authors' && !ReferenceAuthorAudit::usableAuthors( $value, $language ) ) ) {
					throw new RuntimeException( 'No change, protected quotation marks, kind or unsafe attribution.' );
				}
				if ( $old !== null && in_array( $key, [ 'date', 'volume', 'number' ], true ) &&
					!self::sameEditionValue( $key, $old, $value, $language ) ) {
					throw new RuntimeException( 'Conflicting or ambiguous edition field: ' . $key );
				}
				$proof = $evidence[$key];
				if ( !is_array( $proof ) || !is_string( $proof['note'] ?? null ) || trim( $proof['note'] ) === '' ) {
					throw new RuntimeException( 'Each field requires reviewed evidence.' );
				}
				if ( ( $proof['kind'] ?? null ) === 'corpus' ) {
					$donor = $proof['hash'] ?? null;
					if ( array_diff_key( $proof, array_flip( [ 'kind', 'hash', 'note' ] ) ) ||
						!is_string( $donor ) || $donor === $from || !isset( $refs[$donor] ) ||
						( $refs[$donor]['fields'][$key] ?? null ) !== $value ||
						!self::compatibleMetadataDonor( $before, $refs[$donor]['fields'], $language ) ) {
						throw new RuntimeException( 'Corpus evidence is not an exact value from a compatible reference.' );
					}
					$donorFields[$donor][$key] = true;
					$donors[$donor] = $refs[$donor]['fields'];
				} elseif ( ( $proof['kind'] ?? null ) === 'date_equivalence' ) {
					// No bibliographic fact is supplied: both literals must prove the same day.
					if ( $key !== 'date' || $old === null ||
						array_diff_key( $proof, array_flip( [ 'kind', 'note' ] ) ) ||
						( $day = ReferenceExtractor::dateKey( $old, $language ) ) === null ||
						$day !== ReferenceExtractor::dateKey( $value, $language ) ) {
						throw new RuntimeException( 'Date equivalence requires the same unambiguous full calendar day.' );
					}
				} elseif ( ( $proof['kind'] ?? null ) === 'external' ) {
					$url = $proof['url'] ?? null;
					if ( array_diff_key( $proof, array_flip( [ 'kind', 'url', 'note' ] ) ) ||
						!is_string( $url ) || strlen( $url ) > 4096 ||
						!filter_var( $url, FILTER_VALIDATE_URL ) || !preg_match( '~^https?://~i', $url ) ||
						parse_url( $url, PHP_URL_USER ) !== null || parse_url( $url, PHP_URL_PASS ) !== null ) {
						throw new RuntimeException( 'External field evidence requires a valid source URL.' );
					}
				} else {
					throw new RuntimeException( 'Unknown field evidence kind.' );
				}
				$after[$key] = $value;
				$changedFields[$from][$key] = true;
			}
			// Check the resulting edition and every pair of donors, not only
			// the original (possibly incomplete) reference.
			$editionCandidates = [ $after ];
			foreach ( $donors as $donor ) {
				foreach ( $editionCandidates as $candidate ) {
					if ( !self::compatibleEditionMetadata( $candidate, $donor, $language ) ) {
						throw new RuntimeException( 'Conflicting edition evidence in combined metadata.' );
					}
				}
				$editionCandidates[] = $donor;
			}
			if ( ( isset( $changes['article'] ) || isset( $changes['work'] ) ) &&
				isset( $after['article'], $after['work'] ) &&
				ReferenceExtractor::normalize( $after['article'] ) === ReferenceExtractor::normalize( $after['work'] ) ) {
				throw new RuntimeException( 'Article and publication must remain distinct in this plan.' );
			}
			// The complete post-edit identity includes the original link and
			// untouched fields. Reparse it after every page rewrite.
			$ordered = $orderedChanges = [];
			foreach ( $fields as $key => $_ ) {
				if ( isset( $after[$key] ) ) {
					$ordered[$key] = $after[$key];
				}
				if ( isset( $changes[$key] ) ) {
					$orderedChanges[$key] = $changes[$key];
				}
			}
			$to = hash( 'sha256', json_encode( $ordered, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
			$sources[$from] = $targets[$to] = true;
			foreach ( self::selectedPages( $refs[$from]['pages'], $correction ) as $id => $page ) {
				$actions[$id] ??= [ 'revision' => $page['revision'], 'rules' => [] ];
				if ( $actions[$id]['revision'] !== $page['revision'] ) {
					throw new RuntimeException( 'Conflicting snapshot revisions for one page.' );
				}
				$actions[$id]['rules'][$from] = [
					'changes' => $orderedChanges, 'count' => $page['occurrences'],
					'editable' => $page['editable_occurrences'], 'to' => $to,
					'structure' => 'reviewed_metadata', 'clean_empty_metadata' => true,
				];
			}
		}
		if ( array_intersect_key( $sources, $targets ) ) {
			throw new RuntimeException( 'Chained or cyclic plans are refused.' );
		}
		foreach ( $donorFields as $hash => $keys ) {
			if ( array_intersect_key( $keys, $changedFields[$hash] ?? [] ) ) {
				throw new RuntimeException( 'A donor field cannot be replaced in the same plan.' );
			}
		}
		ksort( $actions, SORT_NUMERIC );
		foreach ( $actions as &$action ) {
			ksort( $action['rules'], SORT_STRING );
		}
		unset( $action );
		return $actions;
	}

	/**
	 * Compose observed editorial corrections with deterministic character
	 * conversion on the CURRENT snapshot. An already-applied editorial
	 * correction is not undone; pure typographic changes may become no-ops.
	 * Only rules derived here may create an unobserved metadata spelling.
	 */
	private static function keyboardActions( array $refs, array $actions, string $language ): array {
		$result = [];
		foreach ( $refs as $hash => $reference ) {
			$before = $reference['fields'];
			foreach ( $reference['pages'] as $id => $page ) {
				$existing = $actions[$id]['rules'][$hash]['changes'] ?? [];
				$after = array_replace( $before, $existing );
				$ordered = [];
				foreach ( ReferenceExtractor::config( $language )['fields'] as $key => $_ ) {
					if ( !isset( $after[$key] ) ) {
						continue;
					}
					$value = $after[$key];
					// Keep the source field when a historical editorial target
					// changes its quotation marks. Other field corrections and
					// the approved keyboard substitutions can still proceed.
					if ( $key !== 'link' && isset( $before[$key] ) &&
						ReferenceExtractor::quotationMarks( $before[$key] ) !==
						ReferenceExtractor::quotationMarks( $value ) ) {
						$value = $before[$key];
					}
					$ordered[$key] = $key === 'link' ? $value :
						ReferenceExtractor::keyboardValue( $value, $language );
				}
				$changes = [];
				foreach ( $ordered as $key => $value ) {
					if ( $key !== 'link' && ( $before[$key] ?? null ) !== $value ) {
						if ( ReferenceExtractor::hasKeyboardVariants( $value, $language ) ) {
							throw new RuntimeException( 'Protected keyboard variant in an editorial target; review that proposal.' );
						}
						$changes[$key] = $value;
					}
				}
				if ( !$changes ) {
					continue;
				}
				$result[$id] ??= [ 'revision' => $page['revision'], 'rules' => [] ];
				if ( $result[$id]['revision'] !== $page['revision'] ) {
					throw new RuntimeException( 'Conflicting snapshot revisions for one page.' );
				}
				$result[$id]['rules'][$hash] = [
					'changes' => $changes, 'count' => $page['occurrences'],
					'editable' => $page['editable_occurrences'],
					'to' => hash( 'sha256', json_encode( $ordered, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ),
				];
			}
		}
		return $result;
	}

	/**
	 * Rebind earlier reviewed proposals to fresh exact identities and
	 * original source page IDs. Report unavailable pairs instead of
	 * guessing. No previous preview or approval is reused.
	 */
	public static function rebaseKeyboardPlan(
		array $original, string $originalDigest, array $oldPlan, array $current, string $currentDigest
	): array {
		if ( in_array( $oldPlan['type'] ?? null, [ self::STRUCTURE_PLAN, self::ENRICHMENT_PLAN, self::METADATA_PLAN ], true ) ) {
			throw new RuntimeException( 'Structure, enrichment and reviewed metadata plans must be reviewed again against the new export.' );
		}
		self::plan( $original, $originalDigest, $oldPlan );
		if ( $original['wiki'] !== $current['wiki'] || $original['language'] !== $current['language'] ||
			!empty( $original['sample'] ) || !empty( $current['sample'] ) ) {
			throw new RuntimeException( 'Use full snapshots of the same wiki.' );
		}
		$old = self::snapshot( $original );
		$now = self::snapshot( $current );
		$plan = [
			'version' => self::VERSION, 'wiki' => $current['wiki'], 'snapshot_sha256' => $currentDigest,
			'keyboard_normalization' => true, 'corrections' => [],
		];
		$skipped = [];
		foreach ( $oldPlan['corrections'] as $correction ) {
			$from = $correction['from'];
			$to = $correction['to'];
			if ( !isset( $now[$from], $now[$to] ) ) {
				$skipped[] = [ 'from' => $from, 'to' => $to,
					'reason' => !isset( $now[$from] ) ? 'source_absent' : 'target_absent' ];
				continue;
			}
			$ids = $correction['pages'] ?? array_keys( $old[$from]['pages'] );
			$ids = array_values( array_filter( $ids, static fn ( int $id ): bool =>
				isset( $now[$from]['pages'][$id] )
			) );
			if ( !$ids ) {
				$skipped[] = [ 'from' => $from, 'to' => $to, 'reason' => 'no_original_source_pages' ];
				continue;
			}
			$correction['pages'] = $ids;
			$plan['corrections'][] = $correction;
		}
		return [ 'plan' => $plan, 'skipped' => $skipped ];
	}

	/** Readable metadata differences, grouped without exposing quote text. */
	public static function keyboardReview( array $snapshot, string $digest, array $plan ): array {
		$refs = self::snapshot( $snapshot );
		$actions = self::plan( $snapshot, $digest, $plan );
		$groups = [];
		$occurrences = $unsafePages = 0;
		foreach ( $actions as $id => $action ) {
			$unsafe = false;
			foreach ( $action['rules'] as $hash => $rule ) {
				$before = array_intersect_key( $refs[$hash]['fields'], $rule['changes'] );
				$key = $hash . ':' . $rule['to'];
				$groups[$key] ??= [
					'from' => $hash, 'to' => $rule['to'],
					'context' => array_intersect_key( $refs[$hash]['fields'],
						array_flip( [ 'authors', 'work', 'article' ] ) ),
					'before' => $before, 'after' => $rule['changes'],
					'pages' => 0, 'occurrences' => 0,
				];
				$groups[$key]['pages']++;
				$groups[$key]['occurrences'] += $rule['count'];
				$occurrences += $rule['count'];
				$unsafe = $unsafe || $rule['count'] !== $rule['editable'];
			}
			$unsafePages += (int)$unsafe;
		}
		return [
			'pages' => count( $actions ), 'occurrences' => $occurrences,
			'unsafe_pages' => $unsafePages, 'groups' => array_values( $groups ),
		];
	}

	/**
	 * Byte-preserving preview. Refuse an entire page if even one selected
	 * occurrence is missing or unsafe. Do not modify the source link,
	 * passage, quotation, warnings, unrelated parameters or other templates.
	 */
	public static function rewrite( string $text, string $language, array $rules ): array {
		$config = ReferenceExtractor::config( $language );
		$metadataNames = array_flip( array_merge( ...array_values( $config['fields'] ) ) );
		$scan = ReferenceExtractor::scan( $text, $language );
		$edits = [];
		$counts = $changedCounts = [];
		$structural = false;
		$expectedHashes = [];
		foreach ( $scan['occurrences'] as $record ) {
			$expected = $rules[$record['hash']] ?? null;
			$structural = $structural || isset( $expected['structure'] );
			$expectedHashes[] = $expected['to'] ?? $record['hash'];
			$hash = $record['hash'];
			if ( !isset( $rules[$hash] ) ) {
				continue;
			}
			$rule = $rules[$hash];
			if ( !$record['editable'] || $rule['editable'] !== $rule['count'] ) {
				throw new RuntimeException( 'Unsafe reference layout.' );
			}
			$counts[$hash] = ( $counts[$hash] ?? 0 ) + 1;
			$parts = $record['template']['parts'];
			$changes = [];
			foreach ( $rule['changes'] as $key => $value ) {
				if ( $key === 'link' || !isset( $config['fields'][$key] ) ) {
					throw new RuntimeException( 'Forbidden field.' );
				}
				if ( $key === 'authors' && ReferenceFormatting::hasAuthorAnnotations( $value ) ) {
					throw new RuntimeException( 'The author field must contain names only, without secondary credits or role labels.' );
				}
				if ( $key === 'date' && ReferenceFormatting::forbiddenDate( $value, $language ) ) {
					throw new RuntimeException( 'French numeric date must not be written with day-first hyphens; prepare a new plan.' );
				}
				$changes[$config['fields'][$key][0]] = $value;
			}
			foreach ( $parts as $index => $part ) {
				if ( $index === 0 ) {
					continue;
				}
				$eq = TemplateSyntax::equalsOffset( $part );
				if ( $eq === null ) {
					throw new RuntimeException( 'Ambiguous unnamed parameter.' );
				}
				$key = trim( substr( $part, 0, $eq ) );
				$raw = substr( $part, $eq + 1 );
				if ( !array_key_exists( $key, $changes ) ) {
					if ( !empty( $rule['clean_empty_metadata'] ) && isset( $metadataNames[$key] ) &&
						trim( $raw ) === '' ) {
						unset( $parts[$index] );
					}
					continue;
				}
				// Clearing a structural field means removing the parameter,
				// never writing an explicit empty article or other value.
				if ( $changes[$key] === '' ) {
					unset( $parts[$index], $changes[$key] );
					continue;
				}
				preg_match( '/^(\s*)(.*?)(\s*)$/sD', $raw, $spacing );
				$parts[$index] = substr( $part, 0, $eq + 1 ) .
					( trim( $raw ) === '' ? $changes[$key] . $raw :
						$spacing[1] . $changes[$key] . $spacing[3] );
				unset( $changes[$key] );
			}
			// Insert missing fields at their template-specific canonical position.
			$isQuote = $record['slot'] === ( $language === 'fr' ? 'citations' : 'quotes' );
			$parts = ReferenceFormatting::insert( $parts, $changes, $language, $isQuote );
			// Normalize simple page prefixes only on an occurrence that already has
			// an approved metadata change. Preview hashes cover the exact result.
			if ( $rule['changes'] && $parts !== $record['template']['parts'] ) {
				$parts = ReferenceFormatting::tidy( $parts, $language, $isQuote, false, false )['parts'];
			}
			$replacement = implode( '|', $parts ) . '}}';
			$original = substr( $text, $record['start'], $record['end'] - $record['start'] );
			if ( $original !== implode( '|', $record['template']['parts'] ) . '}}' ) {
				throw new RuntimeException( 'Unexpected source offsets.' );
			}
			if ( $replacement !== $original ) {
				$changedCounts[$hash] = ( $changedCounts[$hash] ?? 0 ) + 1;
				$edits[] = [ 'start' => $record['start'], 'length' => strlen( $original ), 'text' => $replacement ];
			}
		}
		foreach ( $rules as $hash => $rule ) {
			if ( ( $counts[$hash] ?? 0 ) !== $rule['count'] ||
				( $changedCounts[$hash] ?? 0 ) !== ( $rule['changed_count'] ?? $rule['count'] ) ) {
				throw new RuntimeException( 'Occurrence count differs from the reviewed snapshot.' );
			}
		}
		usort( $edits, static fn ( array $a, array $b ): int => $b['start'] <=> $a['start'] );
		$end = strlen( $text );
		foreach ( $edits as $edit ) {
			if ( $edit['start'] + $edit['length'] > $end ) {
				throw new RuntimeException( 'Overlapping edits.' );
			}
			$text = substr_replace( $text, $edit['text'], $edit['start'], $edit['length'] );
			$end = $edit['start'];
		}
		if ( $structural ) {
			// Unlike ordinary observed-target plans, structural plans
			// compute the exact new identity with the original link.
			// Reparse the whole page to catch even a single misplaced or
			// lost metadata field or a changed extraction layout.
			$after = ReferenceExtractor::scan( $text, $language );
			$actualHashes = array_column( $after['occurrences'], 'hash' );
			sort( $expectedHashes, SORT_STRING );
			sort( $actualHashes, SORT_STRING );
			if ( $expectedHashes !== $actualHashes || $after['skipped'] !== $scan['skipped'] ) {
				throw new RuntimeException( 'Reclassified metadata differs from the reviewed identity.' );
			}
		}
		return [ 'text' => $text, 'occurrences' => count( $edits ) ];
	}

	/**
	 * Bind an explicitly approved preview to the original plan. Reconstruct
	 * every rule from the export, rather than trusting rules supplied by a
	 * report or an AI. Validate the whole report before any page is saved.
	 */
	public static function approvedActions(
		array $snapshot, string $snapshotDigest, array $plan, string $planDigest,
		array $preview, string $previewDigest, string $approval
	): array {
		if ( !preg_match( '/^[a-f0-9]{64}$/D', $approval ) || !hash_equals( $previewDigest, $approval ) ) {
			throw new RuntimeException( 'Explicit approval must match the preview file SHA-256.' );
		}
		$actions = self::plan( $snapshot, $snapshotDigest, $plan );
		if ( ( $preview['version'] ?? null ) !== self::VERSION ||
			( $preview['wiki'] ?? null ) !== $snapshot['wiki'] ||
			( $preview['snapshot_sha256'] ?? null ) !== $snapshotDigest ||
			( $preview['plan_sha256'] ?? null ) !== $planDigest ||
			!is_array( $preview['pages'] ?? null ) || !array_is_list( $preview['pages'] ) ||
			count( $preview['pages'] ) !== count( $actions ) ) {
			throw new RuntimeException( 'Preview does not match the original snapshot and plan.' );
		}
		$refs = self::snapshot( $snapshot );
		$approved = [];
		$seen = [];
		foreach ( $preview['pages'] as $row ) {
			$id = $row['id'] ?? null;
			$status = $row['status'] ?? null;
			if ( !is_int( $id ) || !isset( $actions[$id] ) || isset( $seen[$id] ) ||
				!in_array( $status, [ 'ready', 'stale_or_unavailable', 'not_wikitext', 'refused' ], true ) ) {
				throw new RuntimeException( 'Invalid, unknown or duplicate preview page.' );
			}
			$seen[$id] = true;
			if ( $status !== 'ready' ) {
				continue;
			}
			$action = $actions[$id];
			$count = 0;
			foreach ( $action['rules'] as $hash => $rule ) {
				if ( $rule['editable'] !== $rule['count'] ) {
					throw new RuntimeException( 'Approved page contains unsafe occurrences.' );
				}
				foreach ( $rule['changes'] as $key => $value ) {
					$before = $refs[$hash]['fields'][$key] ?? null;
					// Structural rules are reconstructed above from explicit
					// operations that preserve the literal moved title.
					// Ordinary same-field quote protection stays unchanged.
					if ( !isset( $rule['structure'] ) && $before !== null &&
						ReferenceExtractor::quotationMarks( $before ) !== ReferenceExtractor::quotationMarks( $value ) ) {
						throw new RuntimeException( 'Approved correction would change quotation marks; prepare a new plan.' );
					}
					if ( ReferenceExtractor::hasKeyboardVariants( $value, $snapshot['language'] ) ) {
						throw new RuntimeException( 'Approved correction would write non-keyboard characters; prepare a new normalized plan.' );
					}
				}
				$count += $rule['changed_count'] ?? $rule['count'];
			}
			if ( ( $row['revision'] ?? null ) !== $action['revision'] ||
				( $row['rules'] ?? null ) !== $action['rules'] ||
				( $row['occurrences'] ?? null ) !== $count ) {
				throw new RuntimeException( 'Preview rules or revision differ from the original plan.' );
			}
			foreach ( [ 'old_sha256', 'new_sha256' ] as $key ) {
				if ( !is_string( $row[$key] ?? null ) || !preg_match( '/^[a-f0-9]{64}$/D', $row[$key] ) ) {
					throw new RuntimeException( 'Invalid preview content digest.' );
				}
			}
			if ( $row['old_sha256'] === $row['new_sha256'] ) {
				throw new RuntimeException( 'No actual change in an approved page.' );
			}
			$approved[$id] = $action + [
				'old_sha256' => $row['old_sha256'], 'new_sha256' => $row['new_sha256'],
				'occurrences' => $count,
			];
		}
		ksort( $approved, SORT_NUMERIC );
		return $approved;
	}

	public static function readJson( string $path ): array {
		$raw = file_get_contents( $path );
		if ( $raw === false ) {
			throw new RuntimeException( 'Cannot read JSON input.' );
		}
		$data = json_decode( $raw, true, 512, JSON_THROW_ON_ERROR );
		if ( !is_array( $data ) ) {
			throw new RuntimeException( 'Expected a JSON object.' );
		}
		return [ 'data' => $data, 'sha256' => hash( 'sha256', $raw ) ];
	}

	/** Never overwrite a previous snapshot or plan. */
	public static function writeJson( string $path, array $data ): void {
		$json = json_encode( $data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE |
			JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR ) . "\n";
		$handle = fopen( $path, 'xb' );
		if ( $handle === false ) {
			throw new RuntimeException( 'Cannot create output (file must not exist).' );
		}
		try {
			if ( fwrite( $handle, $json ) !== strlen( $json ) ) {
				throw new RuntimeException( 'Incomplete JSON output.' );
			}
		} finally {
			fclose( $handle );
		}
	}
}
