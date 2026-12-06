<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use RuntimeException;

// Standalone attribution preparation also uses the shared literal refusal rule.
if ( !class_exists( ReferenceFormatting::class, false ) ) {
	require_once __DIR__ . '/ReferenceFormatting.php';
}

/**
 * Offline attribution proposals across complete FR/EN inventories.
 * No document is fetched and no wiki content is changed.
 */
final class ReferenceAuthorAudit {
	private const MAX_BLOCK = 256;

	public static function usableAuthors( string $value, string $language ): bool {
		$normalized = ReferenceExtractor::normalize( $value );
		return $value !== '' && $value === trim( $value ) && preg_match( '//u', $value ) &&
			mb_strlen( $value ) <= 1000 && !preg_match( '/[{}<>|\[\]\x00-\x1f\x7f]/u', $value ) &&
			!str_contains( $value, "''" ) && !str_contains( $value, '~~~' ) &&
			!preg_match( '~(?:[a-z][a-z0-9+.-]*://|www\.|mailto:|//)~i', $value ) &&
			!ReferenceExtractor::hasKeyboardVariants( $value, $language ) &&
			!ReferenceFormatting::hasAuthorAnnotations( $value ) &&
			preg_match( '/\p{L}/u', $normalized ) &&
			!in_array( $normalized, [
				'anonyme', 'anonymous', 'inconnu', 'unknown', 'auteur inconnu', 'unknown author',
				'non renseigne', 'non precise', 'not specified', 'not available', 'n a', 'na',
				'admin', 'administrator', 'webmaster', 'sans auteur', 'no author', 's n', 's a',
				'et al', 'et autres', 'collectif non identifie',
			], true );
	}

	private static function title( array $record ): string {
		$fields = $record['fields'];
		return $fields['article'] ?? $fields['work'] ?? '';
	}

	private static function block( array $record ): string {
		return ( isset( $record['fields']['article'] ) ? 'article:' : 'work:' ) .
			ReferenceExtractor::normalize( self::title( $record ) );
	}

	private static function exact( array $a, array $b, string $key ): bool {
		$x = $a['fields'][$key] ?? null;
		$y = $b['fields'][$key] ?? null;
		if ( $x === null || $y === null ) {
			return false;
		}
		if ( $key === 'date' ) {
			$day = ReferenceExtractor::dateKey( $x, $a['language'] );
			if ( $day !== null && $day === ReferenceExtractor::dateKey( $y, $b['language'] ) ) {
				return true;
			}
		}
		return ReferenceExtractor::keyboardValue( $x, $a['language'] ) ===
			ReferenceExtractor::keyboardValue( $y, $b['language'] );
	}

	private static function year( array $record ): ?string {
		$date = $record['fields']['date'] ?? '';
		if ( preg_match( '/^[1-9][0-9]{3}$/D', $date ) ) {
			return $date;
		}
		$day = ReferenceExtractor::dateKey( $date, $record['language'] );
		return $day === null ? null : substr( $day, 0, 4 );
	}

	/** Broad compatibility only to retain competitors; never to establish identity. */
	private static function compatible( array $a, array $b ): bool {
		foreach ( [ 'work', 'publisher', 'place', 'volume', 'number', 'date' ] as $key ) {
			// The work of an autonomous reference is already the title block.
			if ( $key === 'work' && !isset( $a['fields']['article'] ) ) {
				continue;
			}
			if ( !isset( $a['fields'][$key], $b['fields'][$key] ) || self::exact( $a, $b, $key ) ) {
				continue;
			}
			if ( $key === 'date' ) {
				$x = ReferenceExtractor::dateKey( $a['fields']['date'], $a['language'] );
				$y = ReferenceExtractor::dateKey( $b['fields']['date'], $b['language'] );
				if ( $x !== null && $y !== null ) {
					return false;
				}
				$yearA = self::year( $a );
				$yearB = self::year( $b );
				if ( $yearA !== null && $yearB !== null && $yearA !== $yearB ) {
					return false;
				}
				continue;
			}
			if ( ReferenceExtractor::normalize( $a['fields'][$key] ) !==
				ReferenceExtractor::normalize( $b['fields'][$key] ) ) {
				return false;
			}
		}
		return true;
	}

	private static function documentUrl( string $url ): bool {
		if ( !filter_var( $url, FILTER_VALIDATE_URL ) || !preg_match( '~^https?://~i', $url ) ||
			parse_url( $url, PHP_URL_USER ) !== null || parse_url( $url, PHP_URL_PASS ) !== null ) {
			return false;
		}
		$path = trim( parse_url( $url, PHP_URL_PATH ) ?? '', '/' );
		return $path !== '' && !in_array( strtolower( basename( $path ) ),
			[ 'index', 'index.html', 'index.htm', 'index.php', 'home', 'accueil' ], true );
	}

	/** Strong proposal anchors, all based on existing exact values. */
	private static function anchor( array $source, array $target, array $urlBlocks ): ?string {
		$article = isset( $source['fields']['article'] );
		$primary = $article ? 'article' : 'work';
		if ( !self::exact( $source, $target, $primary ) ||
			mb_strlen( ReferenceExtractor::normalize( self::title( $source ) ) ) < 8 ) {
			return null;
		}
		foreach ( [ 'work', 'publisher', 'place', 'volume', 'number', 'date' ] as $key ) {
			if ( isset( $source['fields'][$key], $target['fields'][$key] ) &&
				!self::exact( $source, $target, $key ) ) {
				return null;
			}
		}
		$url = $source['fields']['link'] ?? '';
		if ( $url !== '' && $url === ( $target['fields']['link'] ?? null ) &&
			self::documentUrl( $url ) && count( $urlBlocks[$url] ?? [] ) === 1 ) {
			return 'exact_title_and_document_url';
		}
		if ( $article && self::exact( $source, $target, 'work' ) &&
			isset( $source['fields']['date'], $target['fields']['date'] ) ) {
			$day = ReferenceExtractor::dateKey( $source['fields']['date'], $source['language'] );
			if ( $day !== null &&
				$day === ReferenceExtractor::dateKey( $target['fields']['date'], $target['language'] ) ) {
				return 'exact_article_publication_and_day';
			}
		}
		if ( !$article && self::exact( $source, $target, 'publisher' ) &&
			self::year( $source ) !== null && self::year( $source ) === self::year( $target ) &&
			self::exact( $source, $target, 'date' ) ) {
			return 'exact_work_publisher_and_date';
		}
		return null;
	}

	/**
	 * External collection is deliberately separate from the wiki process.
	 * Recheck the requested URL, title, known metadata and author consensus
	 * before converting structured evidence into a proposal.
	 */
	private static function externalAttribution( array $record, array $row, array $names ): array {
		$url = $row['final_url'] ?? null;
		$candidates = $row['candidates'] ?? [];
		if ( !is_string( $url ) || !self::documentUrl( $url ) ||
			!is_array( $candidates ) || !array_is_list( $candidates ) || count( $candidates ) > 64 ) {
			return [ 'status' => 'external_unavailable' ];
		}
		$title = ReferenceExtractor::normalize( self::title( $record ) );
		if ( mb_strlen( $title ) < 8 ) {
			return [ 'status' => 'external_title_too_short' ];
		}
		$matches = [];
		$conflicts = false;
		foreach ( $candidates as $candidate ) {
			if ( !is_array( $candidate ) || !is_string( $candidate['title'] ?? null ) ||
				ReferenceExtractor::normalize( $candidate['title'] ) !== $title ||
				!is_string( $candidate['authors'] ?? null ) ) {
				continue;
			}
			$authors = ReferenceExtractor::keyboardValue( $candidate['authors'], $record['language'] );
			if ( !self::usableAuthors( $authors, $record['language'] ) ) {
				$conflicts = true;
				continue;
			}
			$fields = [];
			foreach ( [ 'date', 'publisher' ] as $field ) {
				if ( is_string( $candidate[$field] ?? null ) && $candidate[$field] !== '' ) {
					$fields[$field] = $candidate[$field];
				}
			}
			if ( isset( $record['fields']['article'] ) && is_string( $candidate['publication'] ?? null ) &&
				$candidate['publication'] !== '' ) {
				$fields['work'] = $candidate['publication'];
			}
			$peer = [ 'fields' => $fields, 'language' => $record['language'] ];
			if ( !self::compatible( $record, $peer ) ) {
				$conflicts = true;
				continue;
			}
			$matches[$authors][] = $candidate;
		}
		if ( $conflicts || count( $matches ) > 1 ) {
			return [ 'status' => 'external_conflict' ];
		}
		if ( !$matches ) {
			return [ 'status' => 'external_title_not_matched' ];
		}
		$authors = (string)array_key_first( $matches );
		if ( array_diff_key( $names, [ $authors => true ] ) ) {
			return [ 'status' => 'external_corpus_conflict' ];
		}
		foreach ( $matches[$authors] as $candidate ) {
			if ( !in_array( $candidate['method'] ?? null, [ 'jsonld', 'highwire' ], true ) ) {
				continue;
			}
			return [
				'status' => 'external_unique', 'authors' => $authors,
				'evidence' => [
					'kind' => 'external', 'url' => $url,
					'note' => 'Explicit author metadata on the linked document, matching its title without a known metadata conflict.',
					'requested_url' => $row['requested_url'], 'metadata' => $candidate,
				],
			];
		}
		return [ 'status' => 'external_weak_byline' ];
	}

	/**
	 * Inputs are keyed by fr/en. Preserve both inventories: a hash can
	 * legitimately occur on both wikis. Do not copy page IDs into review.
	 */
	public static function prepare( array $inputs, ?array $external = null ): array {
		if ( array_keys( $inputs ) !== [ 'fr', 'en' ] ) {
			throw new RuntimeException( 'Expected complete FR and EN exports.' );
		}
		$records = $blocks = $urlBlocks = $plans = $refsByWiki = $statistics = [];
		foreach ( $inputs as $language => $input ) {
			$snapshot = $input['data'];
			$digest = $input['sha256'];
			$refs = Reconciliation::snapshot( $snapshot );
			if ( $snapshot['language'] !== $language || ( $snapshot['sample'] ?? null ) !== false ||
				( $snapshot['statistics']['distinct_references'] ?? null ) !== count( $refs ) ||
				!is_string( $digest ) || !preg_match( '/^[a-f0-9]{64}$/D', $digest ) ||
				isset( $refsByWiki[$snapshot['wiki']] ) ) {
				throw new RuntimeException( 'Expected distinct, full and current-format exports.' );
			}
			$wiki = $snapshot['wiki'];
			$refsByWiki[$wiki] = $refs;
			$plans[$language] = [
				'version' => Reconciliation::VERSION, 'type' => Reconciliation::ENRICHMENT_PLAN,
				'wiki' => $wiki, 'snapshot_sha256' => $digest, 'remove_empty_metadata' => true,
				'corrections' => [],
			];
			$stats = [
				'distinct_references' => count( $refs ), 'missing_authors' => 0,
				'missing_authors_occurrences' => 0, 'missing_authors_with_link' => 0,
				'proposed_authors' => 0, 'proposed_authors_occurrences' => 0,
				'external_proposed_authors' => 0,
				'empty_metadata_occurrences' => 0, 'empty_metadata_parameters' => 0,
				'unsafe_empty_metadata_occurrences' => 0, 'unsafe_empty_metadata_parameters' => 0,
				'statuses' => [],
			];
			$occurrences = 0;
			ksort( $refs, SORT_STRING );
			foreach ( $refs as $hash => $ref ) {
				$key = $language . ':' . $hash;
				$count = array_sum( array_column( $ref['pages'], 'occurrences' ) );
				$occurrences += $count;
				$record = [
					'wiki' => $wiki, 'language' => $language, 'hash' => $hash,
					'fields' => $ref['fields'], 'page_count' => count( $ref['pages'] ),
					'occurrences' => $count,
				];
				$records[$key] = $record;
				$block = self::block( $record );
				$blocks[$block][] = $key;
				if ( isset( $ref['fields']['link'] ) ) {
					$urlBlocks[$ref['fields']['link']][$block] = true;
				}
				foreach ( $ref['pages'] as $page ) {
					if ( !isset( $page['empty_metadata_occurrences'], $page['empty_metadata_parameters'] ) ) {
						throw new RuntimeException( 'Re-export with the current empty metadata counters.' );
					}
					$empty = $page['empty_metadata_occurrences'];
					$parameters = $page['empty_metadata_parameters'];
					$stats['empty_metadata_occurrences'] += $empty;
					$stats['empty_metadata_parameters'] += $parameters;
					if ( $page['editable_occurrences'] !== $page['occurrences'] ) {
						$stats['unsafe_empty_metadata_occurrences'] += $empty;
						$stats['unsafe_empty_metadata_parameters'] += $parameters;
					}
				}
			}
			foreach ( [ 'empty_metadata_occurrences', 'empty_metadata_parameters' ] as $field ) {
				if ( ( $snapshot['statistics'][$field] ?? null ) !== $stats[$field] ) {
					throw new RuntimeException( 'Inconsistent empty metadata totals.' );
				}
			}
			if ( ( $snapshot['statistics']['occurrences'] ?? null ) !== $occurrences ) {
				throw new RuntimeException( 'Inconsistent occurrence total.' );
			}
			$statistics[$language] = $stats;
		}
		$externalRows = [];
		$digests = array_map( static fn ( array $input ): string => $input['sha256'], $inputs );
		if ( $external !== null ) {
			if ( ( $external['version'] ?? null ) !== 1 ||
				( $external['type'] ?? null ) !== 'bibliography-author-evidence' ||
				( $external['source_sha256'] ?? null ) !== $digests ||
				!is_array( $external['results'] ?? null ) || !array_is_list( $external['results'] ) ) {
				throw new RuntimeException( 'External evidence belongs to another export or schema.' );
			}
			foreach ( $external['results'] as $row ) {
				$language = $row['language'] ?? null;
				$hash = $row['hash'] ?? null;
				if ( !is_string( $language ) || !is_string( $hash ) ) {
					throw new RuntimeException( 'Invalid external evidence identity.' );
				}
				$key = $language . ':' . $hash;
				$source = $records[$key] ?? null;
				if ( !$source || isset( $source['fields']['authors'] ) || isset( $externalRows[$key] ) ||
					$source['wiki'] !== ( $row['wiki'] ?? null ) ||
					!isset( $source['fields']['link'] ) ||
					$source['fields']['link'] !== ( $row['requested_url'] ?? null ) ) {
					throw new RuntimeException( 'Unknown, repeated or mismatched external evidence.' );
				}
				$externalRows[$key] = $row;
			}
		}
		$findings = [];
		foreach ( $records as $key => $record ) {
			if ( isset( $record['fields']['authors'] ) ) {
				continue;
			}
			$language = $record['language'];
			$stats = &$statistics[$language];
			$stats['missing_authors']++;
			$stats['missing_authors_occurrences'] += $record['occurrences'];
			$stats['missing_authors_with_link'] += (int)isset( $record['fields']['link'] );
			$peers = $blocks[self::block( $record )];
			$candidates = [];
			$names = [];
			$strong = [];
			if ( count( $peers ) > self::MAX_BLOCK ) {
				$status = 'oversized_block';
			} else {
				foreach ( $peers as $peerKey ) {
					$peer = $records[$peerKey];
					if ( !isset( $peer['fields']['authors'] ) ) {
						continue;
					}
					$compatible = self::compatible( $record, $peer );
					// A conflicting author on the very same document URL
					// cannot be ignored just because its other fields differ.
					$url = $record['fields']['link'] ?? '';
					$sameDocument = $url !== '' && $url === ( $peer['fields']['link'] ?? null ) &&
						self::documentUrl( $url );
					if ( !$compatible && !$sameDocument ) {
						continue;
					}
					$authors = ReferenceExtractor::keyboardValue( $peer['fields']['authors'], $language );
					$anchor = $compatible ? self::anchor( $record, $peer, $urlBlocks ) : null;
					$candidates[] = $peer + [ 'anchor' => $anchor, 'metadata_conflict' => !$compatible ];
					// Even a nonusable or differently spelled attribution
					// remains a competitor; never silently drop it.
					$names[$authors] = true;
					if ( $anchor !== null && self::usableAuthors( $authors, $language ) ) {
						$strong[] = [ 'wiki' => $peer['wiki'], 'hash' => $peer['hash'], 'anchor' => $anchor ];
					}
				}
				$status = count( $names ) > 1 ? 'ambiguous' : ( $strong ? 'strong_unique' :
					( $candidates ? 'weak_unique' : 'no_corpus_match' ) );
			}
			$proposed = null;
			$evidence = null;
			$authors = null;
			if ( $status === 'strong_unique' ) {
				$authors = (string)array_key_first( $names );
				$evidence = [ 'kind' => 'corpus', 'donors' => $strong ];
			} elseif ( $status !== 'oversized_block' && isset( $externalRows[$key] ) ) {
				$externalMatch = self::externalAttribution( $record, $externalRows[$key], $names );
				$status = $externalMatch['status'];
				$authors = $externalMatch['authors'] ?? null;
				$evidence = $externalMatch['evidence'] ?? null;
			}
			if ( $authors !== null && $evidence !== null ) {
				$pages = $refsByWiki[$record['wiki']][$record['hash']]['pages'];
				$safe = array_filter( $pages, static fn ( array $page ): bool =>
					$page['editable_occurrences'] === $page['occurrences'] );
				if ( $safe ) {
					$proposed = $authors;
					$correction = [
						'from' => $record['hash'], 'authors' => $authors,
						'reason' => $evidence['kind'] === 'corpus' ?
							'Unique compatible corpus attribution with exact document anchors.' :
							'Explicit author metadata on the matching original linked document.',
						'evidence' => $evidence,
					];
					if ( count( $safe ) !== count( $pages ) ) {
						$correction['pages'] = array_keys( $safe );
					}
					$plans[$language]['corrections'][] = $correction;
					$stats['proposed_authors']++;
					$stats['external_proposed_authors'] += (int)( $evidence['kind'] === 'external' );
					$stats['proposed_authors_occurrences'] += array_sum( array_column( $safe, 'occurrences' ) );
				} else {
					$status = 'unsafe_layout';
				}
			}
			$stats['statuses'][$status] = ( $stats['statuses'][$status] ?? 0 ) + 1;
			$findings[] = $record + [
				'status' => $status, 'proposed_authors' => $proposed, 'candidates' => $candidates,
				'proposal_evidence' => $proposed !== null ? $evidence : null,
				'external' => $externalRows[$key] ?? null,
			];
			unset( $stats );
		}
		foreach ( $inputs as $language => $input ) {
			$actions = Reconciliation::plan( $input['data'], $input['sha256'], $plans[$language] );
			$stats = &$statistics[$language];
			$stats['planned_pages'] = count( $actions );
			$stats['planned_occurrences'] = 0;
			foreach ( $actions as $action ) {
				foreach ( $action['rules'] as $rule ) {
					$stats['planned_occurrences'] += $rule['changed_count'] ?? $rule['count'];
				}
			}
			ksort( $stats['statuses'], SORT_STRING );
			unset( $stats );
		}
		return [
			'plans' => $plans,
			'report' => [
				'version' => 1, 'type' => 'bibliography-author-audit',
				'source_sha256' => array_map( static fn ( array $input ): string => $input['sha256'], $inputs ),
				'statistics' => $statistics, 'findings' => $findings,
			],
		];
	}
}
