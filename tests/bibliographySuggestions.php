<?php

use MediaWiki\Extension\Wikidebates\Bibliography\ReferenceSuggestions;

(static function (): void {
	$ref = static function ( array $fields, array $pages ): array {
		$hash = hash( 'sha256', json_encode( $fields, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
		return [ $hash => [ 'fields' => $fields, 'pages' => array_fill_keys( $pages, true ), 'page_count' => count( $pages ) ] ];
	};
	$base = [ 'authors' => 'Ada Test', 'work' => 'A fixture book', 'publisher' => 'Press', 'date' => '2000' ];
	$source = $ref( $base + [ 'link' => 'https://example.test/book' ], [ 1, 2 ] );
	$target = $ref( $base + [ 'place' => 'Paris' ], [ 2, 3 ] );
	$blocks = ReferenceSuggestions::recordsByBlock( $source + $target );
	$block = array_key_first( $blocks );
	check( ReferenceSuggestions::coveredByTerms( $block, [ 'fixture', 'book' ] ), 'A title query covers every group in its block' );
	check( !ReferenceSuggestions::coveredByTerms( $block, [ 'ada', 'book' ] ), 'An author query can omit competing peers' );
	check( ReferenceSuggestions::needsFullBlock( $blocks[$block], 'en' ), 'Non-title queries warrant a full block lookup' );
	same( [ $base + [ 'place' => 'Paris' ] ],
		ReferenceSuggestions::results( $blocks, $blocks, 'en', 'work', 'fixture book', false ),
		'Complete observed reference preferred; do not transplant URL from incomplete source' );
	same( 2, count( ReferenceSuggestions::results( $blocks, [], 'en', 'work', 'ada', false ) ),
		'Unverified title block cannot hide an incomplete reference' );
	$capped = ReferenceSuggestions::results( $blocks, $blocks, 'en', 'work', 'fixture book', true );
	same( 2, count( $capped ), 'A capped result set cannot collapse compatible subsets' );
	check( !isset( $capped[0]['link'] ) && !isset( $capped[1]['link'] ), 'A capped set cannot establish a unique link' );

	$peer = $ref( array_diff_key( $base, [ 'authors' => true ] ) + [ 'place' => 'Rome' ], [ 4 ] );
	$complete = ReferenceSuggestions::recordsByBlock( $source + $target + $peer );
	same( 2, count( ReferenceSuggestions::results( $blocks, $complete, 'en', 'work', 'ada', false ) ),
		'Nonmatching competing peer prevents collapse but is not independently suggested' );

	$ambiguous = $ref( array_diff_key( $base, [ 'date' => true ] ), [ 5 ] ) +
		$ref( array_replace( $base, [ 'date' => '2005' ] ), [ 6 ] ) + $target;
	$editions = ReferenceSuggestions::recordsByBlock( $ambiguous );
	same( 3, count( ReferenceSuggestions::results( $editions, $editions, 'en', 'work', 'fixture book', false ) ),
		'Undated incomplete record cannot bridge distinct editions' );

	// A repeated page across a source and target must not artificially
	// increase ranking over another equally titled, more-used edition.
	$other = $ref( array_replace( $base, [ 'date' => '2005' ] ), [ 10, 11, 12, 13 ] );
	$ranking = ReferenceSuggestions::recordsByBlock( $source + $target + $other );
	$ranked = ReferenceSuggestions::results( $ranking, $ranking, 'en', 'work', 'fixture book', false );
	same( '2005', $ranked[0]['date'], 'Frequency counts distinct source pages after subset absorption' );

	$dated = [ 'authors' => 'Ada Test', 'work' => 'Date fixture', 'date' => '4 mars 2000' ];
	$iso = array_replace( $dated, [ 'date' => '2000-03-04' ] );
	$dateBlocks = ReferenceSuggestions::recordsByBlock(
		$ref( $dated + [ 'link' => 'https://example.test/one' ], [ 1, 2 ] ) +
		$ref( $iso + [ 'link' => 'https://example.test/two' ], [ 3 ] )
	);
	same( [ $dated ], ReferenceSuggestions::results( $dateBlocks, $dateBlocks, 'fr', 'work', 'date fixture', false ),
		'Equivalent dates retain a frequently observed spelling, without an arbitrary link' );
	// Article metadata belongs to the article field, never to its
	// containing work. A standalone book with the same name remains distinct.
	$articleA = [ 'authors' => 'Ada Article', 'article' => 'First article', 'work' => 'Le Figaro',
		'publisher' => 'Press A', 'date' => '2020', 'link' => 'https://example.test/a' ];
	$articleB = [ 'authors' => 'Bob Article', 'article' => 'Second article', 'work' => 'Le Figaro',
		'publisher' => 'Press B', 'date' => '2021', 'link' => 'https://example.test/b' ];
	$bare = $ref( [ 'work' => 'Le Figaro' ], [ 4 ] );
	$articles = ReferenceSuggestions::recordsByBlock( $ref( $articleA, [ 1, 2 ] ) +
		$ref( $articleB, [ 2, 3 ] ) + $bare );
	foreach ( [ false, true ] as $capped ) {
		same( [ [ 'work' => 'Le Figaro' ] ],
			ReferenceSuggestions::results( $articles, $articles, 'fr', 'work', 'Le Figaro', $capped ),
			'Containing work is a single name-only suggestion, even for capped results' );
	}
	same( [ [ 'work' => 'Le Figaro' ] ],
		ReferenceSuggestions::results( $articles, $articles, 'fr', 'work', 'FIGARO', false ),
		'Publication-name matching is case-insensitive' );
	// Matched blocks model the SQL candidate set: only the first article
	// matches its author or date, not the standalone bare work.
	$articleMatch = ReferenceSuggestions::recordsByBlock( $ref( $articleA, [ 1, 2 ] ) );
	same( [], ReferenceSuggestions::results( $articleMatch, $articles, 'fr', 'work', 'Ada Article', false ),
		'An article author does not match the publication name' );
	same( [], ReferenceSuggestions::results( $articleMatch, $articles, 'fr', 'work', 'Figaro 2020', false ),
		'Article date does not match a publication-name query' );
	same( [ $articleA, $articleB ],
		ReferenceSuggestions::results( $articles, $articles, 'fr', 'article', 'Le Figaro', false ),
		'Article search returns complete article references only' );
	$book = [ 'authors' => 'Book Author', 'work' => 'Le Figaro', 'publisher' => 'Book Press', 'date' => '1990' ];
	$combined = ReferenceSuggestions::recordsByBlock( $ref( $articleA, [ 1 ] ) + $ref( $articleB, [ 2 ] ) +
		$ref( $book, [ 3, 4, 5 ] ) );
	same( [ $book, [ 'work' => 'Le Figaro' ] ],
		ReferenceSuggestions::results( $combined, $combined, 'fr', 'work', 'Le Figaro', false ),
		'A standalone work with the same name retains its edition metadata' );

	// More than ten unrelated articles must not crowd out other publications.
	$many = [];
	for ( $i = 1; $i <= 20; $i++ ) {
		$many += $ref( [ 'article' => "Story $i", 'work' => 'Fixture Journal A' ], [ 1 ] );
	}
	$many += $ref( [ 'article' => 'Other story', 'work' => 'Fixture Journal B' ], [ 2, 3 ] );
	$journals = ReferenceSuggestions::recordsByBlock( $many );
	same( [ [ 'work' => 'Fixture Journal B' ], [ 'work' => 'Fixture Journal A' ] ],
		ReferenceSuggestions::results( $journals, $journals, 'en', 'work', 'Fixture Journal', false ),
		'Publication names group before the result limit; rank uses unique source pages' );
	echo "OK: complete bibliography suggestion blocks, observed metadata, conflicting links, ambiguity, publication names and page-union ranking\n";
})();
