<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use RuntimeException;

/**
 * Read-only cross-kind audit. A shared title, URL, publication or host is
 * evidence to examine, never an instruction to move or replace a field.
 */
final class ReferenceStructure {
	private static function host( string $url ): ?string {
		if ( !filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return null;
		}
		$parts = parse_url( $url );
		if ( !in_array( strtolower( $parts['scheme'] ?? '' ), [ 'http', 'https' ], true ) ||
			empty( $parts['host'] ) || isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return null;
		}
		// Only the common www alias is stripped, not arbitrary subdomains.
		// The full URL is still compared literally in the cross-kind groups.
		return preg_replace( '/^www\./', '', strtolower( $parts['host'] ) );
	}

	private static function documentPathHint( string $url ): bool {
		$path = trim( parse_url( $url, PHP_URL_PATH ) ?? '', '/' );
		return $path !== '' && !in_array( strtolower( basename( $path ) ),
			[ 'index', 'index.html', 'index.htm', 'index.php', 'home', 'accueil' ], true );
	}

	/** Block by key once rather than materializing a cartesian product. */
	private static function crossGroups(
		array $works, array $articles, string $kind, array &$included, array &$sources
	): array {
		$groups = [];
		$common = array_intersect_key( $works, $articles );
		ksort( $common, SORT_STRING );
		foreach ( $common as $key => $hashes ) {
			$targets = $articles[$key];
			$row = [
				'kind' => $kind, 'key' => (string)$key,
				'work_hashes' => $hashes, 'article_hashes' => $targets,
			];
			if ( $kind === 'same_url' ) {
				// Collections, catalogues and PDF issues can also have a
				// non-homepage path. This flag is only a review hint.
				$row['document_path_hint'] = self::documentPathHint( (string)$key );
			}
			$groups[] = $row;
			foreach ( $hashes as $hash ) {
				$sources[$hash] = true;
			}
			foreach ( $targets as $hash ) {
				$included[$hash] = true;
			}
		}
		return $groups;
	}

	private static function names( array $counts ): array {
		ksort( $counts, SORT_STRING );
		$result = [];
		foreach ( $counts as $name => $count ) {
			$result[] = [ 'name' => (string)$name, 'article_references' => $count ];
		}
		return $result;
	}

	public static function audit( array $snapshot ): array {
		$refs = Reconciliation::snapshot( $snapshot );
		if ( ( $snapshot['sample'] ?? null ) !== false ||
			( $snapshot['statistics']['distinct_references'] ?? null ) !== count( $refs ) ) {
			throw new RuntimeException( 'Expected a complete, non-sampled bibliography export.' );
		}
		ksort( $refs, SORT_STRING );

		$records = $included = $workOnly = $articleWithoutWork = [];
		$workTitles = $articleTitles = $workUrls = $articleUrls = [];
		$workHosts = $articleHosts = $publications = $linkedWorks = [];
		$occurrences = 0;
		foreach ( $refs as $hash => $ref ) {
			$fields = $ref['fields'];
			$count = array_sum( array_column( $ref['pages'], 'occurrences' ) );
			$occurrences += $count;
			$records[$hash] = [
				'hash' => $hash, 'fields' => $fields,
				'page_count' => count( $ref['pages'] ), 'occurrences' => $count,
				'editable_occurrences' => array_sum( array_column( $ref['pages'], 'editable_occurrences' ) ),
			];
			$article = isset( $fields['article'] );
			$link = $fields['link'] ?? '';
			$host = self::host( $link );
			$work = $fields['work'] ?? '';
			$workKey = ReferenceExtractor::normalize( $work );
			if ( !$article ) {
				$workOnly[$hash] = $included[$hash] = true;
				$workTitles[$workKey][] = $hash;
				if ( $link !== '' ) {
					$linkedWorks[$hash] = true;
				}
				if ( $host !== null ) {
					$workUrls[$link][] = $hash;
					$workHosts[$host][] = $hash;
				}
				continue;
			}
			$titleKey = ReferenceExtractor::normalize( $fields['article'] );
			if ( $titleKey !== '' ) {
				$articleTitles[$titleKey][] = $hash;
			}
			if ( $work === '' ) {
				$articleWithoutWork[$hash] = $included[$hash] = true;
			}
			if ( $workKey !== '' ) {
				$publications[$workKey][$work] = ( $publications[$workKey][$work] ?? 0 ) + 1;
			}
			if ( $host !== null ) {
				$articleUrls[$link][] = $hash;
				$articleHosts[$host]['count'] = ( $articleHosts[$host]['count'] ?? 0 ) + 1;
				if ( $work !== '' ) {
					$articleHosts[$host]['names'][$work] =
						( $articleHosts[$host]['names'][$work] ?? 0 ) + 1;
				}
			}
		}
		if ( ( $snapshot['statistics']['occurrences'] ?? null ) !== $occurrences ) {
			throw new RuntimeException( 'Inconsistent export occurrence count.' );
		}

		$urlSources = $titleSources = $publicationSources = $hostSources = [];
		$groups = array_merge(
			self::crossGroups( $workUrls, $articleUrls, 'same_url', $included, $urlSources ),
			self::crossGroups( $workTitles, $articleTitles, 'same_primary_title', $included, $titleSources )
		);
		$publicationMatches = [];
		$common = array_intersect_key( $workTitles, $publications );
		ksort( $common, SORT_STRING );
		foreach ( $common as $key => $hashes ) {
			$publicationMatches[] = [
				'normalized_name' => (string)$key, 'work_hashes' => $hashes,
				'article_publications' => self::names( $publications[$key] ),
			];
			foreach ( $hashes as $hash ) {
				$publicationSources[$hash] = true;
			}
		}

		$hostMatches = [];
		$common = array_intersect_key( $workHosts, $articleHosts );
		ksort( $common, SORT_STRING );
		foreach ( $common as $host => $hashes ) {
			$hostMatches[] = [
				'host' => (string)$host, 'work_hashes' => $hashes,
				'article_references' => $articleHosts[$host]['count'],
				'article_publications' => self::names( $articleHosts[$host]['names'] ?? [] ),
			];
			foreach ( $hashes as $hash ) {
				$hostSources[$hash] = true;
			}
		}

		// These sets overlap. A normalized title or observed host cannot
		// establish document identity, and a book can contain real chapters.
		$matched = $urlSources + $titleSources + $publicationSources + $hostSources;
		return [
			'version' => 1, 'type' => 'bibliography-structure-audit',
			'wiki' => $snapshot['wiki'], 'language' => $snapshot['language'],
			'source_exported_at' => $snapshot['exported_at'] ?? null,
			'source_statistics' => $snapshot['statistics'],
			'statistics' => [
				'distinct_references' => count( $refs ),
				'work_only' => count( $workOnly ),
				'with_article' => count( $refs ) - count( $workOnly ),
				'article_without_work' => count( $articleWithoutWork ),
				'work_only_with_link' => count( $linkedWorks ),
				'cross_kind_url_sources' => count( $urlSources ),
				'cross_kind_title_sources' => count( $titleSources ),
				'known_publication_sources' => count( $publicationSources ),
				'known_article_host_sources' => count( $hostSources ),
				'work_only_with_any_signal' => count( $matched ),
				'linked_work_only_without_signal' => count( array_diff_key( $linkedWorks, $matched ) ),
				'unlinked_work_only_without_signal' => count( array_diff_key( $workOnly, $linkedWorks, $matched ) ),
			],
			'work_only_hashes' => array_keys( $workOnly ),
			'article_without_work_hashes' => array_keys( $articleWithoutWork ),
			'cross_kind_groups' => $groups,
			'publication_name_matches' => $publicationMatches,
			'host_matches' => $hostMatches,
			// No page or revision IDs, wikitext or quotations leave the
			// export. Keep the work-only inventory for manual inspection,
			// including unknown hosts and titles without a match.
			'references' => array_values( array_intersect_key( $records, $included ) ),
		];
	}
}
