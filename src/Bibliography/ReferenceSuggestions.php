<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

/**
 * Presentation-only reconciliation over current visible index records.
 * Original index identities, source pages and exact metadata remain intact.
 */
final class ReferenceSuggestions {
	public static function recordsByBlock( array $records ): array {
		$blocks = [];
		foreach ( $records as $hash => $record ) {
			$blocks[ReferenceCompatibility::blockKey( $record['fields'] )][$hash] = $record;
		}
		ksort( $blocks, SORT_STRING );
		return $blocks;
	}

	public static function blockTitle( string $block ): string {
		return substr( $block, strpos( $block, ':' ) + 1 );
	}

	/** If all search terms occur in the title, every row in that block matched. */
	public static function coveredByTerms( string $block, array $terms ): bool {
		$title = self::blockTitle( $block );
		if ( $title === '' ) {
			return false;
		}
		foreach ( $terms as $term ) {
			if ( !str_contains( $title, $term ) ) {
				return false;
			}
		}
		return true;
	}

	/** A preliminary subset can trigger a full lookup, never justify a collapse. */
	public static function needsFullBlock( array $records, string $language ): bool {
		if ( count( $records ) < 2 ) {
			return false;
		}
		$exact = ReferenceCompatibility::groupRecords( $records, $language, false );
		if ( count( $exact ) < 2 ) {
			return false;
		}
		$groups = ReferenceCompatibility::groupRecords( $records, $language );
		if ( count( $groups ) < count( $exact ) ) {
			return true;
		}
		$classification = ReferenceCompatibility::classifyBlock( $groups, $language );
		return !empty( $classification['findings'] );
	}

	/** A publication name is a scalar choice, not a reference to any of its articles. */
	private static function addWorkName( array &$names, string $work, array $pages ): void {
		$id = ReferenceCompatibility::key( [ 'work' => $work ] );
		$names[$id] ??= [ 'fields' => [ 'work' => $work ], 'pages' => [] ];
		$names[$id]['pages'] += $pages;
	}

	private static function rank( string $title, string $normalized ): int {
		$title = ReferenceExtractor::normalize( $title );
		return $title === $normalized ? 0 : ( str_starts_with( $title, $normalized ) ? 1 : 2 );
	}

	/**
	 * Article-backed references are projected to names only for work searches.
	 * Only complete blocks permit metadata normalization or subset collapse.
	 * Unverified/capped blocks retain exact metadata grouping apart from URLs.
	 * Every returned representative is an observed reference, not a union of
	 * complementary fields. Nonmatching peers participate in the decision
	 * but are not independently added to the suggestions.
	 */
	public static function results(
		array $matchedBlocks, array $completeBlocks, string $language,
		string $field, string $query, bool $capped
	): array {
		$results = [];
		$workNames = [];
		$normalized = ReferenceExtractor::normalize( $query );
		$terms = ReferenceExtractor::terms( $query );
		foreach ( $matchedBlocks as $block => $matched ) {
			if ( $field === 'work' && str_starts_with( $block, 'article:' ) ) {
				// An article is the primary reference. Its containing work
				// can be reused only as a name, without any of its metadata.
				// Match the name itself, not the article's author or title.
				foreach ( $matched as $record ) {
					$work = $record['fields']['work'] ?? '';
					if ( $work !== '' && self::coveredByTerms(
						'work:' . ReferenceExtractor::normalize( $work ), $terms
					) ) {
						self::addWorkName( $workNames, $work, $record['pages'] );
					}
				}
				continue;
			}
			if ( !str_starts_with( $block, $field . ':' ) ) {
				continue;
			}
			$complete = !$capped && isset( $completeBlocks[$block] ) &&
				!array_diff_key( $matched, $completeBlocks[$block] );
			$records = $complete ? $completeBlocks[$block] : $matched;
			$groups = ReferenceCompatibility::groupRecords( $records, $language, $complete && count( $records ) > 1 );
			foreach ( $groups as &$group ) {
				$group['display'] = array_diff_key(
					$records[$group['representative_hash']]['fields'], [ 'link' => true ]
				);
				$group['matched'] = false;
				$group['pages'] = [];
				$group['own_links'] = $group['links'];
				foreach ( $group['hashes'] as $hash ) {
					$group['pages'] += $records[$hash]['pages'];
					$group['matched'] = $group['matched'] ||
						( isset( $matched[$hash] ) && !empty( $matched[$hash]['fields'][$field] ) );
				}
			}
			unset( $group );
			if ( $complete && count( $groups ) > 1 ) {
				$classification = ReferenceCompatibility::classifyBlock( $groups, $language );
				foreach ( $classification['findings'] ?? [] as $source => $finding ) {
					if ( $finding['status'] !== 'strong_unique' ) {
						continue;
					}
					$target = $finding['maximal_targets'][0];
					// Maximal targets are never themselves subset sources.
					$groups[$target]['matched'] = $groups[$target]['matched'] || $groups[$source]['matched'];
					$groups[$target]['pages'] += $groups[$source]['pages'];
					$groups[$target]['links'] += $groups[$source]['links'];
					unset( $groups[$source] );
				}
			}
			foreach ( $groups as $id => $group ) {
				if ( !$group['matched'] || empty( $group['display'][$field] ) ) {
					continue;
				}
				$fields = $group['display'];
				// A link must be attached to the observed representative's
				// metadata group and unique across every absorbed variant.
				// Never transplant a link belonging only to an incomplete
				// source, nor choose between conflicting URLs.
				if ( !$capped && count( $group['links'] ) === 1 && count( $group['own_links'] ) === 1 ) {
					$fields['link'] = array_key_first( $group['own_links'] );
				}
				// A bare work also observed as a publication name needs only
				// one scalar choice. Real standalone editions stay distinct.
				if ( $field === 'work' && count( $fields ) === 1 ) {
					self::addWorkName( $workNames, $fields['work'], $group['pages'] );
					continue;
				}
				$results[] = [
					'id' => $id,
					'fields' => $fields,
					'uses' => count( $group['pages'] ),
					'rank' => self::rank( $fields[$field], $normalized ),
				];
			}
		}
		// Deduplicate names across all articles before ranking and the
		// ten-result limit, including when the candidate row cap is reached.
		foreach ( $workNames as $id => $name ) {
			$results[] = [
				'id' => $id,
				'fields' => $name['fields'],
				'uses' => count( $name['pages'] ),
				'rank' => self::rank( $name['fields']['work'], $normalized ),
			];
		}
		usort( $results, static fn ( array $a, array $b ): int =>
			[ $a['rank'], -$a['uses'], $a['fields'][$field], $a['id'] ] <=>
			[ $b['rank'], -$b['uses'], $b['fields'][$field], $b['id'] ]
		);
		return array_map( static fn ( array $item ): array => $item['fields'], array_slice( $results, 0, 10 ) );
	}
}
