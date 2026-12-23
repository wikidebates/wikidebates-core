<?php

use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceStructure;

(static function (): void {
	$records = [];
	$add = static function ( array $fields ) use ( &$records ): string {
		$hash = hash( 'sha256', json_encode( $fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
		$records[] = [
			'hash' => $hash, 'fields' => $fields, 'occurrences' => 2,
			'pages' => [ [
				'id' => count( $records ) + 1, 'revision' => 100 + count( $records ),
				'occurrences' => 2, 'editable_occurrences' => 1,
			] ],
		];
		return $hash;
	};
	$url = 'https://www.example.test/news/story';
	$journal = $add( [ 'authors' => 'Ada Test', 'work' => 'Le Journal', 'link' => $url ] );
	$misplaced = $add( [ 'work' => 'Titre de l’article', 'link' => $url ] );
	$article = $add( [ 'authors' => 'Ada Test', 'article' => "Titre de l'article", 'work' => 'Le Journal', 'link' => $url ] );
	$conflict = $add( [ 'authors' => 'Another author', 'article' => 'Different article', 'work' => 'Le Journal', 'link' => $url ] );
	$chapter = $add( [ 'article' => 'Chapter', 'work' => 'A collected volume' ] );
	$book = $add( [ 'work' => 'A collected volume', 'publisher' => 'Press' ] );
	$hostOnly = $add( [ 'work' => 'Another work', 'link' => 'http://example.test/books/other' ] );
	$subdomain = $add( [ 'work' => 'Independent book', 'link' => 'https://books.example.test/item' ] );
	$bare = $add( [ 'work' => 'Unrelated book' ] );
	$homepage = $add( [ 'work' => 'Website', 'link' => 'https://other.test/' ] );
	$articleHome = $add( [ 'article' => 'Different document', 'link' => 'https://other.test/' ] );
	$separateQuery = $add( [ 'work' => 'Other query', 'link' => $url . '?id=1' ] );
	$snapshot = [
		'version' => 1, 'wiki' => 'fr-test', 'language' => 'fr', 'sample' => false,
		'statistics' => [ 'distinct_references' => count( $records ), 'occurrences' => 2 * count( $records ) ],
		'references' => $records,
	];
	$report = ReferenceStructure::audit( $snapshot );
	$stats = $report['statistics'];
	same( 8, $stats['work_only'], 'All work-only identities counted' );
	same( 1, $stats['article_without_work'], 'Missing container kept as a review signal only' );
	same( 6, $stats['work_only_with_link'], 'All linked work-only records' );
	same( 3, $stats['cross_kind_url_sources'], 'Shared URL sources counted without multiplying candidate pairs' );
	same( 1, $stats['cross_kind_title_sources'], 'Normalized title can cross the article/work boundary' );
	same( 2, $stats['known_publication_sources'], 'A periodical and a collected volume both match, not only journals' );
	same( 5, $stats['known_article_host_sources'], 'Exact host comparison except www, no arbitrary subdomain folding' );
	same( 6, $stats['work_only_with_any_signal'], 'Overlapping signals counted only once' );
	same( 1, $stats['linked_work_only_without_signal'], 'Unmatched linked work retained' );
	same( 1, $stats['unlinked_work_only_without_signal'], 'Unmatched unlinked work retained' );
	$groups = array_column( $report['cross_kind_groups'], null, 'key' );
	$expected = [ $article, $conflict ];
	sort( $expected, SORT_STRING );
	same( $expected, $groups[$url]['article_hashes'], 'Conflicting peers are not silently excluded' );
	same( true, $groups[$url]['document_path_hint'], 'Non-homepage path is a hint' );
	same( false, $groups['https://other.test/']['document_path_hint'], 'Homepage not treated as document-specific' );
	check( !isset( $groups[$url . '?id=1'] ), 'Query strings are never stripped to equate different URLs' );
	$byHash = array_column( $report['references'], null, 'hash' );
	check( isset( $byHash[$bare], $byHash[$subdomain], $byHash[$articleHome], $byHash[$conflict] ),
		'Keep review inventory and cross-kind peers even when conflicting or unmatched' );
	check( !isset( $byHash[$chapter] ), 'Do not expand large publication groups into article metadata' );
	same( 1, $byHash[$journal]['editable_occurrences'], 'Unsafe occurrences remain visible for review' );
	foreach ( $report['references'] as $record ) {
		check( !isset( $record['pages'], $record['revision'] ), 'No page identifiers or revisions in report' );
	}
	$reordered = $snapshot;
	$reordered['references'] = array_reverse( $records );
	same( $report, ReferenceStructure::audit( $reordered ), 'Deterministic output independent of input order' );
	$english = $snapshot;
	$english['language'] = 'en';
	$english['wiki'] = 'en-test';
	same( $stats, ReferenceStructure::audit( $english )['statistics'], 'Language-independent structural signals' );
	$partial = $snapshot;
	$partial['sample'] = true;
	rejects( static fn () => ReferenceStructure::audit( $partial ), 'Sample must not imply a complete audit' );
	$partial = $snapshot;
	array_pop( $partial['references'] );
	rejects( static fn () => ReferenceStructure::audit( $partial ), 'Incomplete export rejected' );
	$bad = $snapshot;
	$bad['references'][0]['fields']['work'] = 'Changed';
	rejects( static fn () => ReferenceStructure::audit( $bad ), 'Altered metadata hash rejected' );
	$bad = $snapshot;
	$bad['statistics']['occurrences']++;
	rejects( static fn () => ReferenceStructure::audit( $bad ), 'Inconsistent occurrence count rejected' );
	$empty = $snapshot;
	$empty['references'] = [];
	$empty['statistics'] = [ 'distinct_references' => 0, 'occurrences' => 0 ];
	same( [], ReferenceStructure::audit( $empty )['references'], 'Empty inventory stays empty' );
	echo "OK: read-only cross-kind bibliography audit, shared URLs and titles, publication and host hints, complete inventory\n";
})();
