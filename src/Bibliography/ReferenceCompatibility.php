<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use RuntimeException;

/**
 * Read-only inventory of potentially redundant suggestions.
 * Comparison keys are not stored identities or approved correction targets.
 */
final class ReferenceCompatibility {
	private const MAX_TITLE_BLOCK = 256;

	public static function key( array $fields ): string {
		ksort( $fields, SORT_STRING );
		return hash( 'sha256', json_encode( $fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
	}

	public static function comparisonFields( array $fields, string $language ): array {
		unset( $fields['link'] );
		$primary = isset( $fields['article'] ) ? 'article' : 'work';
		foreach ( $fields as $field => $value ) {
			$converted = $field === 'date' ?
				( ReferenceExtractor::dateKey( $value, $language ) ?? ReferenceExtractor::keyboardValue( $value, $language ) ) :
				ReferenceExtractor::keyboardValue( $value, $language );
			// A complete title block must be retrievable using the existing
			// search column. Keep rare keyboard variants that change its
			// normalized primary title separate until the source is corrected.
			if ( $field !== $primary || ReferenceExtractor::normalize( $value ) === ReferenceExtractor::normalize( $converted ) ) {
				$fields[$field] = $converted;
			}
		}
		ksort( $fields, SORT_STRING );
		return $fields;
	}

	/** All known values must survive, including the distinction between an article and a book. */
	private static function contained( array $source, array $target ): bool {
		foreach ( $source as $key => $value ) {
			if ( ( $target[$key] ?? null ) !== $value ) {
				return false;
			}
		}
		return true;
	}

	/** A looser comparison can prevent a recommendation, never establish one. */
	private static function possiblyCompatible( array $left, array $right ): bool {
		foreach ( $left as $key => $value ) {
			if ( !isset( $right[$key] ) || $right[$key] === $value ) {
				continue;
			}
			if ( $key === 'date' ) {
				// A year may refer to a more precise date within that year.
				// An unrecognized date format is not evidence of conflict.
				$leftYear = preg_match( '/^([1-9][0-9]{3})(?: [0-9]{2} [0-9]{2})?$/D', $value, $a );
				$rightYear = preg_match( '/^([1-9][0-9]{3})(?: [0-9]{2} [0-9]{2})?$/D', $right[$key], $b );
				if ( !$leftYear || !$rightYear ||
					( $a[1] === $b[1] && ( strlen( $value ) === 4 || strlen( $right[$key] ) === 4 ) ) ) {
					continue;
				}
			}
			return false;
		}
		return true;
	}

	/** Primary title and kind use the normalization already stored in wbr_search. */
	public static function blockKey( array $fields ): string {
		$kind = isset( $fields['article'] ) ? 'article' : 'work';
		return $kind . ':' . ReferenceExtractor::normalize( $fields[$kind] ?? '' );
	}

	/** Group exact public identities without inventing a representative's values. */
	public static function groupRecords( array $references, string $language, bool $equivalent = true ): array {
		$groups = [];
		foreach ( $references as $hash => $record ) {
			$fields = $record['fields'];
			$comparison = $equivalent ? self::comparisonFields( $fields, $language ) :
				array_diff_key( $fields, [ 'link' => true ] );
			$id = self::key( $comparison );
			$groups[$id] ??= [
				'fields' => $comparison, 'block' => self::blockKey( $fields ),
				'hashes' => [], 'links' => [],
			];
			$groups[$id]['hashes'][] = $hash;
			if ( isset( $fields['link'] ) ) {
				$groups[$id]['links'][$fields['link']] = true;
			}
		}
		ksort( $groups, SORT_STRING );
		foreach ( $groups as &$group ) {
			sort( $group['hashes'], SORT_STRING );
			$representative = $group['hashes'][0];
			foreach ( $group['hashes'] as $hash ) {
				if ( $references[$hash]['page_count'] > $references[$representative]['page_count'] ) {
					$representative = $hash;
				}
			}
			$group['representative_hash'] = $representative;
		}
		unset( $group );
		return $groups;
	}

	private static function sharedDocumentUrl( array $source, array $target ): bool {
		if ( count( $source['links'] ) !== 1 || count( $target['links'] ) !== 1 ||
			array_key_first( $source['links'] ) !== array_key_first( $target['links'] ) ) {
			return false;
		}
		$url = array_key_first( $source['links'] );
		$parts = parse_url( $url );
		$path = trim( $parts['path'] ?? '', '/' );
		if ( !in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true ) ||
			$path === '' || in_array( strtolower( basename( $path ) ),
				[ 'index', 'index.html', 'index.htm', 'index.php', 'home', 'accueil' ], true ) ) {
			return false;
		}
		return true;
	}

	/** Both source and target share these anchors because source is contained in target. */
	private static function evidence( array $source, array $target, string $language ): ?string {
		$fields = $source['fields'];
		$date = $fields['date'] ?? '';
		$container = isset( $fields['article'] ) ? 'work' : 'publisher';
		if ( isset( $fields['authors'], $fields[$container] ) &&
			( preg_match( '/^[1-9][0-9]{3}$/D', $date ) || ReferenceExtractor::dateKey( $date, $language ) !== null ) ) {
			return 'shared_author_date_and_' . $container;
		}
		// A missing author/date may be precisely the redundant variant.
		// Require the same literal document title, at least one additional
		// shared metadata field, and a single non-homepage URL on both sides.
		// This is evidence for prioritizing suggestions, NOT a proof of
		// edition identity or permission to rewrite historical citations.
		if ( count( $fields ) >= 2 && self::sharedDocumentUrl( $source, $target ) ) {
			return 'shared_title_metadata_and_unique_document_url';
		}
		return null;
	}

	/**
	 * Classify one complete normalized primary-title block, never a partial
	 * top-ten result list. Null indicates a deliberately unassessed block.
	 * Callers using a preliminary subset may use the result only to decide
	 * whether a complete lookup is worthwhile, not to hide suggestions.
	 */
	public static function classifyBlock( array $groups, string $language ): ?array {
		if ( count( $groups ) > self::MAX_TITLE_BLOCK ) {
			return null;
		}
		$ids = array_keys( $groups );
		$loose = [];
		foreach ( $groups as $id => $group ) {
			$loose[$id] = array_map( [ ReferenceExtractor::class, 'normalize' ], $group['fields'] );
		}
		$pairs = 0;
		$findings = [];
		$supersets = [];
		foreach ( $ids as $i => $left ) {
			for ( $j = $i + 1; $j < count( $ids ); $j++ ) {
				$right = $ids[$j];
				$pairs++;
				$a = $groups[$left]['fields'];
				$b = $groups[$right]['fields'];
				if ( count( $a ) < count( $b ) && self::contained( $a, $b ) ) {
					$supersets[$left][] = $right;
				} elseif ( count( $b ) < count( $a ) && self::contained( $b, $a ) ) {
					$supersets[$right][] = $left;
				}
			}
		}
		foreach ( $supersets as $source => $targets ) {
			$maximal = array_values( array_filter( $targets, static fn ( string $id ): bool => !isset( $supersets[$id] ) ) );
			sort( $maximal, SORT_STRING );
			$target = count( $maximal ) === 1 ? $maximal[0] : null;
			$competitors = [];
			$evidence = null;
			if ( $target !== null ) {
				foreach ( $ids as $peer ) {
					if ( $peer !== $source && $peer !== $target &&
						self::possiblyCompatible( $loose[$source], $loose[$peer] ) &&
						!self::contained( $groups[$peer]['fields'], $groups[$target]['fields'] ) ) {
						$competitors[] = $peer;
					}
				}
				$evidence = self::evidence( $groups[$source], $groups[$target], $language );
			}
			$status = $target === null || $competitors ? 'ambiguous' :
				( $evidence !== null ? 'strong_unique' : 'weak_unique' );
			$findings[$source] = [
				'source' => $source, 'status' => $status,
				'maximal_targets' => $maximal, 'competing_groups' => $competitors,
				'added_fields' => $target === null ? [] :
					array_diff_key( $groups[$target]['fields'], $groups[$source]['fields'] ),
				'evidence' => $evidence,
			];
		}
		ksort( $findings, SORT_STRING );
		return [ 'findings' => $findings, 'compared_pairs' => $pairs ];
	}

	public static function blocks( array $groups ): array {
		$blocks = [];
		foreach ( $groups as $id => $group ) {
			$blocks[$group['block']][$id] = $group;
		}
		ksort( $blocks, SORT_STRING );
		return $blocks;
	}

	/**
	 * Consume a complete daily index report, not a delta. This never reads
	 * pages, changes the live index or returns an executable correction plan.
	 */
	public static function fromDaily( array $daily ): array {
		$language = $daily['language'] ?? '';
		$config = is_string( $language ) ? ReferenceExtractor::config( $language ) : null;
		if ( !$config || ( $daily['version'] ?? null ) !== 1 ||
			( $daily['type'] ?? null ) !== 'bibliography-daily-audit' ||
			( $daily['baseline'] ?? null ) !== false ||
			!is_string( $daily['wiki'] ?? null ) || $daily['wiki'] === '' ||
			!is_array( $daily['references'] ?? null ) || !array_is_list( $daily['references'] ) ||
			!is_array( $daily['current_hashes'] ?? null ) || !array_is_list( $daily['current_hashes'] ) ) {
			throw new RuntimeException( 'Expected a full DailyBibliographyAudit report without --previous.' );
		}
		$refs = [];
		$exactWithoutLink = [];
		foreach ( $daily['references'] as $record ) {
			$hash = $record['hash'] ?? null;
			$fields = $record['fields'] ?? null;
			if ( !is_string( $hash ) || isset( $refs[$hash] ) || !is_array( $fields ) || !$fields ||
				array_diff_key( $fields, $config['fields'] ) ||
				!is_int( $record['page_count'] ?? null ) || $record['page_count'] < 1 ) {
				throw new RuntimeException( 'Invalid reference identity or frequency.' );
			}
			foreach ( $fields as $value ) {
				if ( !is_string( $value ) || $value === '' || mb_strlen( $value ) > 1000 ) {
					throw new RuntimeException( 'Invalid literal reference field.' );
				}
			}
			if ( hash( 'sha256', json_encode( $fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ) !== $hash ) {
				throw new RuntimeException( 'Reference hash mismatch.' );
			}
			$refs[$hash] = [ 'hash' => $hash, 'fields' => $fields, 'page_count' => $record['page_count'] ];
			$exactWithoutLink[self::key( array_diff_key( $fields, [ 'link' => true ] ) )] = true;
			if ( str_ends_with( self::blockKey( $fields ), ':' ) ) {
				throw new RuntimeException( 'Missing primary reference title.' );
			}
		}
		$inventory = $daily['current_hashes'];
		if ( array_filter( $inventory, static fn ( $id ): bool => !is_string( $id ) ) ) {
			throw new RuntimeException( 'Invalid daily inventory.' );
		}
		sort( $inventory, SORT_STRING );
		ksort( $refs, SORT_STRING );
		if ( $inventory !== array_keys( $refs ) ||
			( $daily['statistics']['distinct_references'] ?? null ) !== count( $refs ) ) {
			throw new RuntimeException( 'Incomplete or inconsistent daily inventory.' );
		}

		$groups = self::groupRecords( $refs, $language );
		$blocks = self::blocks( $groups );
		$included = [];
		foreach ( $groups as $id => $group ) {
			if ( count( $group['hashes'] ) > 1 ) {
				$included[$id] = true;
			}
		}

		$findings = [];
		$oversized = [];
		$counts = [ 'strong_unique' => 0, 'weak_unique' => 0, 'ambiguous' => 0 ];
		$pairs = 0;
		foreach ( $blocks as $block => $members ) {
			if ( count( $members ) < 2 ) {
				continue;
			}
			$classification = self::classifyBlock( $members, $language );
			if ( $classification === null ) {
				$oversized[] = [ 'block' => $block, 'groups' => count( $members ) ];
				continue;
			}
			$pairs += $classification['compared_pairs'];
			foreach ( $classification['findings'] as $source => $finding ) {
				$counts[$finding['status']]++;
				$findings[$source] = $finding;
				foreach ( array_merge( [ $source ], $finding['maximal_targets'], $finding['competing_groups'] ) as $id ) {
					$included[$id] = true;
				}
			}
		}
		ksort( $findings, SORT_STRING );
		$visibleGroups = [];
		$visibleRefs = [];
		foreach ( array_intersect_key( $groups, $included ) as $id => $group ) {
			$visibleGroups[] = [
				'id' => $id, 'comparison_fields' => $group['fields'],
				'representative_hash' => $group['representative_hash'], 'hashes' => $group['hashes'],
			];
			foreach ( $group['hashes'] as $hash ) {
				$visibleRefs[$hash] = $refs[$hash];
			}
		}
		ksort( $visibleRefs, SORT_STRING );
		return [
			'version' => 1, 'type' => 'bibliography-compatibility-audit',
			'wiki' => $daily['wiki'], 'language' => $language,
			'statistics' => [
				'distinct_exact_references' => count( $refs ),
				'exact_groups_without_links' => count( $exactWithoutLink ),
				'comparison_groups' => count( $groups ),
				'equivalent_metadata_reduction' => count( $exactWithoutLink ) - count( $groups ),
				'strict_subset_sources' => count( $findings ),
				'strong_unique_sources' => $counts['strong_unique'],
				'weak_unique_sources' => $counts['weak_unique'],
				'ambiguous_sources' => $counts['ambiguous'],
				'title_blocks' => count( $blocks ),
				'compared_pairs' => $pairs,
				'skipped_oversized_blocks' => count( $oversized ),
				'skipped_groups' => array_sum( array_column( $oversized, 'groups' ) ),
			],
			'findings' => array_values( $findings ),
			'groups' => $visibleGroups,
			'references' => array_values( $visibleRefs ),
			'oversized_blocks' => $oversized,
		];
	}
}
