<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use RuntimeException;

/**
 * Read-only editorial monitoring over exact metadata identities.
 * Findings are suggestions for review, not correction plans.
 */
final class DailyAudit {
	public const VERSION = 1;
	public const TYPE = 'bibliography-daily-audit';

	private static function typography( string $value ): string {
		$value = \Normalizer::normalize( $value, \Normalizer::FORM_D );
		if ( $value === false ) {
			throw new RuntimeException( 'Invalid Unicode metadata.' );
		}
		$value = preg_replace( '/\p{M}+/u', '', $value );
		$value = strtr( $value, [ '’' => "'", '‘' => "'", '“' => '"', '”' => '"' ] );
		return mb_strtolower( trim( preg_replace( '/\s+/u', ' ', $value ) ) );
	}

	private static function key( array $fields ): string {
		ksort( $fields, SORT_STRING );
		return json_encode( $fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR );
	}

	/**
	 * All groups are independent. Never infer equivalence by chaining them.
	 * Edition fields and source links are compared literally unless the
	 * category explicitly concerns an equivalent date or a different URL.
	 */
	private static function findings( array $references, string $language ): array {
		$blocks = [
			'link_only' => [], 'typography_or_accents' => [],
			'equivalent_date' => [], 'same_article_source' => [],
		];
		foreach ( $references as $record ) {
			$fields = $record['fields'];
			$hash = $record['hash'];
			$withoutLink = $fields;
			unset( $withoutLink['link'] );
			$blocks['link_only'][self::key( $withoutLink )][] = $hash;
			$typographic = $fields;
			foreach ( [ 'authors', 'work', 'article' ] as $key ) {
				if ( isset( $typographic[$key] ) ) {
					$typographic[$key] = self::typography( $typographic[$key] );
				}
			}
			$blocks['typography_or_accents'][self::key( $typographic )][] = $hash;
			$day = ReferenceExtractor::dateKey( $fields['date'] ?? '', $language );
			if ( $day !== null ) {
				$dated = $fields;
				$dated['date'] = $day;
				$blocks['equivalent_date'][self::key( $dated )][] = $hash;
			}
			if ( isset( $fields['article'], $fields['link'], $fields['date'] ) ) {
				$source = array_intersect_key( $fields, array_flip( [ 'article', 'link', 'date' ] ) );
				$blocks['same_article_source'][self::key( $source )][] = $hash;
			}
		}

		$findings = [];
		// A possible author separator is a review signal for one identity,
		// not evidence of equivalent references or of multiple authors.
		// Check both languages: imported references may retain foreign credits.
		// Conjunctions in corporate names are intentional false positives.
		foreach ( $references as $record ) {
			$authors = $record['fields']['authors'] ?? '';
			if ( preg_match( '/(?:\h+(?:et|and|avec|with)\h+|\h+&|&\h+|;)/iu', $authors ) !== 1 ) {
				continue;
			}
			$kind = 'possible_author_separator';
			$hash = $record['hash'];
			$id = hash( 'sha256', $kind . ':' . $hash );
			$findings[$id] = [ 'id' => $id, 'kind' => $kind, 'hashes' => [ $hash ] ];
		}
		$specific = [];
		$add = static function ( string $kind, array $hashes ) use ( &$findings, &$specific ): void {
			$hashes = array_values( array_unique( $hashes ) );
			if ( count( $hashes ) < 2 ) {
				return;
			}
			sort( $hashes, SORT_STRING );
			$membership = implode( ',', $hashes );
			// A general group identical to a specific one adds no information.
			if ( $kind === 'similar_title_or_author' && isset( $specific[$membership] ) ) {
				return;
			}
			$specific[$membership] = true;
			$id = hash( 'sha256', $kind . ':' . $membership );
			$findings[$id] = [ 'id' => $id, 'kind' => $kind, 'hashes' => $hashes ];
		};
		foreach ( $blocks as $kind => $groups ) {
			foreach ( $groups as $hashes ) {
				$add( $kind, $hashes );
			}
		}
		// Track complementary fields with the same conservative rules as
		// the autocomplete. The report remains a read-only review signal.
		$groups = ReferenceCompatibility::groupRecords( array_column( $references, null, 'hash' ), $language );
		foreach ( ReferenceCompatibility::blocks( $groups ) as $block => $members ) {
			if ( count( $members ) < 2 || str_ends_with( $block, ':' ) ) {
				continue;
			}
			$classification = ReferenceCompatibility::classifyBlock( $members, $language );
			foreach ( $classification['findings'] ?? [] as $finding ) {
				$hashes = [];
				foreach ( array_merge( [ $finding['source'] ], $finding['maximal_targets'], $finding['competing_groups'] ) as $id ) {
					$hashes = array_merge( $hashes, $members[$id]['hashes'] );
				}
				$add( 'complementary_' . $finding['status'], $hashes );
			}
		}
		foreach ( Reconciliation::candidates( $references ) as $group ) {
			$add( 'similar_title_or_author', $group['hashes'] );
		}
		ksort( $findings, SORT_STRING );
		return $findings;
	}

	private static function hashSet( $hashes ): array {
		if ( !is_array( $hashes ) || !array_is_list( $hashes ) ) {
			throw new RuntimeException( 'Invalid daily audit inventory.' );
		}
		$result = [];
		foreach ( $hashes as $hash ) {
			if ( !is_string( $hash ) || !preg_match( '/^[a-f0-9]{64}$/D', $hash ) || isset( $result[$hash] ) ) {
				throw new RuntimeException( 'Invalid or repeated daily audit identity.' );
			}
			$result[$hash] = true;
		}
		return $result;
	}

	/**
	 * The baseline is only the immediately preceding report. Keep a complete
	 * current identity inventory, but include metadata only for new findings.
	 * No hidden/deleted metadata is copied from the preceding report.
	 */
	public static function report(
		array $references, string $wiki, string $language, ?array $previous = null
	): array {
		if ( $wiki === '' || !ReferenceExtractor::config( $language ) ) {
			throw new RuntimeException( 'Invalid wiki or language.' );
		}
		$oldRefs = $oldFindings = [];
		if ( $previous !== null ) {
			if ( ( $previous['version'] ?? null ) !== self::VERSION ||
				( $previous['type'] ?? null ) !== self::TYPE ||
				( $previous['wiki'] ?? null ) !== $wiki ||
				( $previous['language'] ?? null ) !== $language ) {
				throw new RuntimeException( 'Daily audit baseline belongs to another wiki or schema.' );
			}
			$oldRefs = self::hashSet( $previous['current_hashes'] ?? null );
			$oldFindings = self::hashSet( $previous['current_finding_ids'] ?? null );
		}
		$byHash = [];
		foreach ( $references as $record ) {
			$hash = $record['hash'] ?? null;
			$fields = $record['fields'] ?? null;
			if ( !is_string( $hash ) || !preg_match( '/^[a-f0-9]{64}$/D', $hash ) ||
				isset( $byHash[$hash] ) || !is_array( $fields ) || !$fields ||
				!is_int( $record['page_count'] ?? null ) || $record['page_count'] < 1 ||
				hash( 'sha256', json_encode( $fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) ) !== $hash ) {
				throw new RuntimeException( 'Invalid exact reference identity in daily audit.' );
			}
			$byHash[$hash] = [
				'hash' => $hash, 'fields' => $fields, 'page_count' => $record['page_count'],
			];
		}
		ksort( $byHash, SORT_STRING );
		$findings = self::findings( array_values( $byHash ), $language );
		$new = array_diff_key( $findings, $oldFindings );
		$details = array_diff_key( $byHash, $oldRefs );
		$counts = [];
		foreach ( $findings as $id => $finding ) {
			$kind = $finding['kind'];
			$counts[$kind] ??= [ 'current' => 0, 'new_or_changed' => 0 ];
			$counts[$kind]['current']++;
			if ( !isset( $new[$id] ) ) {
				continue;
			}
			$counts[$kind]['new_or_changed']++;
			foreach ( $finding['hashes'] as $hash ) {
				$details[$hash] = $byHash[$hash];
			}
		}
		ksort( $counts, SORT_STRING );
		ksort( $details, SORT_STRING );
		return [
			'version' => self::VERSION, 'type' => self::TYPE,
			'wiki' => $wiki, 'language' => $language, 'baseline' => $previous !== null,
			'statistics' => [
				'distinct_references' => count( $byHash ),
				'new_references' => count( array_diff_key( $byHash, $oldRefs ) ),
				'removed_references' => count( array_diff_key( $oldRefs, $byHash ) ),
				'findings' => count( $findings ), 'new_or_changed_findings' => count( $new ),
				'removed_findings' => count( array_diff_key( $oldFindings, $findings ) ),
				'by_kind' => $counts,
			],
			'current_hashes' => array_keys( $byHash ),
			'current_finding_ids' => array_keys( $findings ),
			'new_or_changed_findings' => array_values( $new ),
			'references' => array_values( $details ),
		];
	}
}
