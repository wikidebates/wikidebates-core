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

	/**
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
		$normalized = ReferenceExtractor::normalize( $query );
		foreach ( $matchedBlocks as $block => $matched ) {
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
				$title = ReferenceExtractor::normalize( $fields[$field] );
				$results[] = [
					'id' => $id,
					'fields' => $fields,
					'uses' => count( $group['pages'] ),
					'rank' => $title === $normalized ? 0 : ( str_starts_with( $title, $normalized ) ? 1 : 2 ),
				];
			}
		}
		usort( $results, static fn ( array $a, array $b ): int =>
			[ $a['rank'], -$a['uses'], $a['fields'][$field], $a['id'] ] <=>
			[ $b['rank'], -$b['uses'], $b['fields'][$field], $b['id'] ]
		);
		return array_map( static fn ( array $item ): array => $item['fields'], array_slice( $results, 0, 10 ) );
	}
}
