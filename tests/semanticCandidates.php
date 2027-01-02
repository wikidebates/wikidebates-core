<?php

// Standalone doubles: no MediaWiki bootstrap, production DB, or ONNX model.
namespace Wikimedia\Rdbms {
	interface IDBAccessObject {
		public const READ_NORMAL = 0;
		public const READ_LATEST = 1;
	}
}

namespace MediaWiki\Context {
	interface IContextSource {
	}
}

namespace MediaWiki\Revision {
	class SlotRecord {
		public const MAIN = 'main';
	}
}

namespace MediaWiki\Title {
	class Title {
		public function __construct( private string $text, private int $namespace = 0 ) {
		}

		public static function newFromText( string $text ): self {
			return new self( $text );
		}

		public function getNamespace(): int { return $this->namespace; }
		public function isExternal(): bool { return false; }
		public function getFragment(): string { return ''; }
		public function getText(): string { return $this->text; }
		public function getPrefixedText(): string { return $this->text; }
		public function getDBkey(): string { return str_replace( ' ', '_', $this->text ); }
		public function getLocalURL(): string { return '/wiki/' . rawurlencode( $this->text ); }
		public function equals( self $other ): bool {
			return $this->text === $other->text && $this->namespace === $other->namespace;
		}
		public function getArticleID( int $flags = 0 ): int {
			return \MediaWiki\MediaWikiServices::getInstance()->byTitle( $this )?->id ?? 0;
		}
	}
}

namespace MediaWiki\Content {
	class WikitextContent {
		public function __construct(
			private string $text, private ?\MediaWiki\Title\Title $redirect = null
		) {
		}
		public function getText(): string { return $this->text; }
		public function getRedirectTarget(): ?\MediaWiki\Title\Title { return $this->redirect; }
	}
}

namespace MediaWiki\Extension\Wikidebates\Reading {
	class ArgumentCategory {
		public static function dbKey( $config ): string { return 'Arguments'; }
		public static function containsPage( $db, int $id, string $category ): bool { return $id > 0; }
	}
}

namespace MediaWiki\Extension\Wikidebates\Search {
	class PageTitleSuggestions {
		public static array $matches = [];
		public static function find( $context, string $kind, string $prefix, int $limit ): array {
			\same( 'arguments', $kind, 'Reuse the native argument title provider' );
			\same( 10, $limit, 'Bound the prefix candidate window' );
			return self::$matches[$prefix] ?? [];
		}
	}
}

namespace CirrusSearch {
	class CirrusSearch {
		public function __construct( private \MediaWiki\MediaWikiServices $services ) {}
		public function setNamespaces( array $namespaces ): void {}
		public function setLimitOffset( int $limit ): void {}
		public function setShowSuggestion( bool $flag ): void {}
		public function searchText( string $query ): ?\ISearchResultSet {
			return $this->services->searchText( $query );
		}
	}
}

namespace MediaWiki\Extension\Wikidebates {
	class SemanticSearchClient {
		public static int $calls = 0;
		public static string $expectedWiki = 'en';
		public static array $response = [ 'status' => 'ok', 'candidates' => [] ];
		public function __construct( string $socket, int $timeout ) {
			\same( '/private/test.sock', $socket, 'Configured socket' );
			\same( 150, $timeout, 'Configured timeout' );
		}
		public function search( string $wiki, string $query, int $limit ): array {
			self::$calls++;
			\same( self::$expectedWiki, $wiki, 'Use content language' );
			\same( 10, $limit, 'Bounded transport request' );
			return self::$response;
		}
	}
}

namespace MediaWiki {
	use MediaWiki\Title\Title;

	class MediaWikiServices {
		public array $pages = [];
		public array $lexical = [];
		public array $titleHits = [];
		public array $terms = [];
		public bool $cirrus = false;
		public bool $lexicalFailure = false;
		public string $language = 'en';
		public int $searches = 0;
		public array $config = [
			'WikidebatesSemanticSearchSocket' => false,
			'WikidebatesSemanticSearchTimeoutMs' => 150,
			'WikidebatesSemanticSearchMinScore' => 0.9,
		];

		public static function getInstance(): self {
			static $services;
			return $services ??= new self;
		}
		public function getMainConfig(): self { return $this; }
		public function get( string $key ): mixed { return $this->config[$key]; }
		public function getContentLanguage(): self { return $this; }
		public function getCode(): string { return $this->language; }
		public function getSearchEngineFactory(): self { return $this; }
		public function create(): self|\CirrusSearch\CirrusSearch { return $this->cirrus ? new \CirrusSearch\CirrusSearch( $this ) : $this; }
		public function setNamespaces( array $namespaces ): void {}
		public function setLimitOffset( int $limit ): void {}
		public function setShowSuggestion( bool $flag ): void {}
		public function searchText( string $query ): ?\ISearchResultSet {
			$this->searches++;
			$this->terms[] = $query;
			if ( $this->lexicalFailure ) {
				return null;
			}
			return new class( str_starts_with( $query, 'intitle:' ) ? $this->titleHits : $this->lexical ) implements \ISearchResultSet {
				public function __construct( private array $titles ) {}
				public function extractResults(): array {
					return array_map( static fn ( Title $title ) => new \CandidatePage( 0, $title ), $this->titles );
				}
			};
		}
		public function getConnectionProvider(): self { return $this; }
		public function getReplicaDatabase(): self { return $this; }
		public function getPrimaryDatabase(): self { return $this; }
		public function getWikiPageFactory(): self { return $this; }
		public function newFromID( int $id, int $flags ): ?\CandidatePage {
			\same( 1, $flags, 'Semantic identity must use primary' );
			return $this->pages[$id] ?? null;
		}
		public function byTitle( Title $title ): ?\CandidatePage {
			foreach ( $this->pages as $page ) {
				if ( $title->equals( $page->title ) ) {
					return $page;
				}
			}
			return null;
		}
		public function getRevisionLookup(): self { return $this; }
		public function getRevisionByTitle( Title $title, int $revision, int $flags ): ?\CandidatePage {
			return $this->byTitle( $title );
		}
	}
}

namespace {
	use MediaWiki\Content\WikitextContent;
	use MediaWiki\Context\IContextSource;
	use MediaWiki\Extension\Wikidebates\ArgumentCandidates;
	use MediaWiki\Extension\Wikidebates\Search\PageTitleSuggestions;
	use MediaWiki\Extension\Wikidebates\SemanticCandidateRanking;
	use MediaWiki\Extension\Wikidebates\SemanticSearchClient;
	use MediaWiki\MediaWikiServices;
	use MediaWiki\Title\Title;

	define( 'NS_MAIN', 0 );
	interface ISearchResultSet {}

	class CandidatePage {
		public function __construct(
			public int $id, public Title $title,
			private ?WikitextContent $content = null, private int $visibility = 0
		) {}
		public function getTitle(): Title { return $this->title; }
		public function getPageId(): int { return $this->id; }
		public function getId(): int { return $this->id + 100; }
		public function getContent( string $slot ): ?WikitextContent { return $this->content; }
		public function getVisibility(): int { return $this->visibility; }
	}

	require __DIR__ . '/bootstrap.php';

	$editorialTitles = json_decode( file_get_contents( __DIR__ . '/fixtures/editorial-title.json' ), true, 512, JSON_THROW_ON_ERROR );
	foreach ( $editorialTitles as [ $input, $expected ] ) {
		$normalized = \MediaWiki\Extension\Wikidebates\EditorialTitle::normalize( $input );
		same( $expected, $normalized, 'Editorial title normalization: ' . $input );
		same( $normalized, \MediaWiki\Extension\Wikidebates\EditorialTitle::normalize( $normalized ), 'Idempotent correction' );
	}
	same( false, \MediaWiki\Extension\Wikidebates\EditorialTitle::hasRemovablePeriod( "Etc.\u{00a0}" ),
		'Whitespace removal does not produce a misleading notice' );
	same( true, \MediaWiki\Extension\Wikidebates\EditorialTitle::wasCorrected( 'An example.', 'An example' ), 'Real correction notice' );

	$services = MediaWikiServices::getInstance();
	$context = new class implements IContextSource {
		public function getAuthority(): self { return $this; }
		public function authorizeRead( string $right, Title $title ): bool {
			return !in_array( $title->getText(), [ 'Private argument', "Private author's argument" ], true );
		}
	};
	$add = static function (
		int $id, string $title, string $text = '{{Argument|content=Example}}',
		int $visibility = 0, ?Title $redirect = null, int $namespace = 0
	) use ( $services ): Title {
		$pageTitle = new Title( $title, $namespace );
		$services->pages[$id] = new CandidatePage(
			$id, $pageTitle, new WikitextContent( $text, $redirect ), $visibility
		);
		return $pageTitle;
	};

	$parent = [ 'title' => $add( 1, 'Parent' ), 'config' => [ 'argumentTemplate' => 'Argument' ] ];
	$lexicalA = $add( 2, 'Public transport reduces traffic congestion' );
	$lexicalB = $add( 3, 'Public transport reduces pollution' );
	$semanticA = $add( 4, 'Mass transit keeps roads clear' );
	$semanticB = $add( 5, 'Fewer vehicles clog streets' );
	$semanticC = $add( 6, 'Collective mobility improves traffic flow' );
	$add( 7, 'Renamed argument' );
	$add( 8, 'Private argument' );
	$add( 9, 'Hidden revision', '{{Argument|content=Example}}', 1 );
	$add( 10, 'Not an argument', '{{Debate|content=Example}}' );
	$add( 11, 'Old alias', '', 0, $semanticA );
	$add( 12, 'Other namespace', '{{Argument}}', 0, null, 2 );
	$add( 13, 'Weak candidate' );
	$services->lexical = [ $lexicalA, $lexicalB ];
	$query = 'Public transport reduces road congestion';

	$hit = static fn ( int $id, string $title, float $score = 0.95 ): array =>
		[ 'page_id' => $id, 'title' => $title, 'score' => $score ];
	$ids = static fn ( array $result ): array => array_column( $result['similar'], 'selection' );
	$find = static fn ( string $q = '' ): array =>
		ArgumentCandidates::find( $context, $q === '' ? $query : $q, $parent );

	$off = $find();
	same( [ '2:102', '3:103' ], $ids( $off ), 'Disabled: native results unchanged' );
	same( 0, SemanticSearchClient::$calls, 'Disabled: no socket call' );

	$services->config['WikidebatesSemanticSearchSocket'] = '/private/test.sock';
	$before = $services->searches;
	same( '2:102', $find( $lexicalA->getText() )['exact']['selection'], 'Exact title' );
	same( '2:102', $find( $lexicalA->getText() . '.' )['exact']['selection'], 'Trailing period cannot bypass an exact match' );
	$legacy = $add( 70, 'A historical title.' );
	same( '70:170', $find( 'A historical title' )['exact']['selection'], 'Historical dotted spelling is an exact duplicate' );
	same( 'A historical title.', $find( 'A historical title' )['exact']['title'], 'Reuse preserves the real stored identity' );
	same( 'missing', ArgumentCandidates::exact( $context, 'A historical title', $parent )['status'], 'Literal identity lookup is unchanged' );
	$add( 71, 'A historical title' );
	same( '71:171', $find( 'A historical title.' )['exact']['selection'], 'Canonical spelling wins if both already exist' );
	$add( 72, 'Examples include etc.' );
	same( '72:172', $find( 'Examples include etc.' )['exact']['selection'], 'Abbreviation is a literal title' );
	$add( 73, 'Examples include etc' );
	same( '73:173', $find( 'Examples include etc' )['exact']['selection'], 'Protected abbreviation punctuation is not collapsed' );

	// Replay the two apostrophe spellings reported by the authenticated API.
	$pagesBeforeApostrophes = $services->pages;
	$add( 80, "La conscience ne s'explique pas par le cerveau" );
	$curlyQuery = 'La conscience ne s’explique pas par le cerveau';
	$curly = $find( $curlyQuery );
	same( 'exact', $curly['status'], 'Typographic apostrophe finds existing straight spelling' );
	same( [
		'title' => "La conscience ne s'explique pas par le cerveau",
		'url' => '/wiki/' . rawurlencode( "La conscience ne s'explique pas par le cerveau" ),
		'selection' => '80:180',
	], $curly['exact'], 'Return the stored title, URL and revision, not the input spelling' );
	same( [], $curly['similar'], 'Editorial exact match never runs similarity' );
	check( empty( $curly['additionalSimilar'] ), 'Editorial exact match never has secondary candidates' );
	same( 'missing', ArgumentCandidates::exact( $context, $curlyQuery, $parent )['status'],
		'Literal page identity remains distinct from editorial duplicate detection' );
	$add( 81, 'La langue n’influence pas la pensée' );
	same( '81:181', $find( "La langue n'influence pas la pensée" )['exact']['selection'],
		'Straight apostrophe finds existing typographic spelling' );
	$add( 82, $curlyQuery );
	same( '82:182', $find( $curlyQuery )['exact']['selection'], 'When both exist, keep the exact typed page' );
	same( '80:180', $find( "La conscience ne s'explique pas par le cerveau" )['exact']['selection'],
		'The straight literal page also keeps priority' );

	$add( 83, "L'histoire de l'art." );
	same( '83:183', $find( 'L’histoire de l’art.' )['exact']['selection'],
		'Alternate apostrophes compose with historical final period lookup' );
	same( '83:183', $find( "L'histoire de l’art" )['exact']['selection'],
		'Mixed input finds a uniform historical spelling' );
	$add( 84, 'L’histoire de l’art' );
	same( '83:183', $find( "L'histoire de l'art" )['exact']['selection'],
		'Existing same-spelling historical title has priority' );
	same( '84:184', $find( 'L’histoire de l’art.' )['exact']['selection'],
		'Undotted exact spelling keeps priority over alternatives' );

	$add( 85, "L'alias historique", '', 0, $lexicalA );
	same( '2:102', $find( 'L’alias historique' )['exact']['selection'],
		'Alternate spelling of a redirect resolves to its stored target' );
	$add( 86, "L'article ordinaire", '{{Debate}}' );
	same( 'occupied', $find( 'L’article ordinaire' )['status'], 'An occupied alternate is not a reusable argument' );
	$add( 87, "Private author's argument" );
	$privateAlternate = $find( 'Private author’s argument' );
	same( 'occupied', $privateAlternate['status'], 'Alternate lookup cannot bypass read authorization' );
	same( null, $privateAlternate['exact'], 'No inaccessible alternate title or selection is exposed' );
	// Use the terminal page as parent: alternate redirect must not offer a self-edge.
	$selfParent = [ 'title' => $lexicalA, 'config' => $parent['config'] ];
	$selfMatch = ArgumentCandidates::find( $context, 'L’alias historique', $selfParent );
	same( 'exact', $selfMatch['status'], 'Alternate self-reference remains an existing title' );
	same( null, $selfMatch['exact'], 'Alternate self-reference cannot be attached' );
	same( 'missing', ArgumentCandidates::exactForCreation( $context, 'La conscience ne s`explique pas par le cerveau', $parent )['status'],
		'Grave accent is not treated as an apostrophe' );
	same( 'missing', ArgumentCandidates::exactForCreation( $context, 'La langue n’influence pas la pensee', $parent )['status'],
		'Accent differences do not become exact identity' );
	same( 'missing', ArgumentCandidates::exactForCreation( $context, str_repeat( 'a', 250 ) . "'abc", $parent )['status'],
		'An overlong typographic alternative cannot invalidate a valid missing title' );
	// The later polarity fixtures reuse one of these literal titles with a
	// different synthetic ID. Restore the original database of doubles.
	$services->pages = $pagesBeforeApostrophes;
	same( '4:104', $find( 'Old alias' )['exact']['selection'], 'Exact redirect' );
	same( 'occupied', $find( 'Not an argument' )['status'], 'Occupied title' );
	same( 'invalid-title', $find( 'Bad#title' )['status'], 'Invalid title' );
	same( 0, SemanticSearchClient::$calls, 'Exact paths bypass semantic search' );
	same( $before, $services->searches, 'Exact paths bypass native search' );

	SemanticSearchClient::$response = [ 'status' => 'busy', 'candidates' => [] ];
	$fallback = $find();
	same( false, $fallback['cacheable'], 'Do not cache busy fallback' );
	unset( $fallback['cacheable'] );
	same( $off, $fallback, 'Busy fallback preserves original results' );

	// Separate cases keep every fake socket response within the real client limit.
	SemanticSearchClient::$response = [ 'status' => 'ok', 'candidates' => [
		$hit( 99, 'Deleted argument' ),
		$hit( 7, 'Previous title' ),
		$hit( 8, 'Private argument' ),
		$hit( 9, 'Hidden revision' ),
		$hit( 10, 'Not an argument' ),
		$hit( 11, 'Old alias' ),
		$hit( 12, 'Other namespace' ),
		$hit( 1, 'Parent' ),
		$hit( 4, $semanticA->getText() ),
		$hit( 13, 'Weak candidate', 0.89 ),
	] ];
	same( [ '4:104', '2:102', '3:103' ], $ids( $find() ), 'Reject deleted, stale, private, hidden, wrong-type, redirect, namespace, parent and low-score hits' );

	SemanticSearchClient::$response = [ 'status' => 'ok', 'candidates' => [
		$hit( 4, $semanticA->getText() ),
		$hit( 2, $lexicalA->getText() ),
		$hit( 5, $semanticB->getText() ),
		$hit( 6, $semanticC->getText() ),
	] ];
	$merged = $find();
	same( [ '4:104', '2:102', '5:105', '3:103', '6:106' ], $ids( $merged ), 'Interleave and deduplicate by page ID' );
	foreach ( $merged['similar'] as $item ) {
		same( [ 'title', 'url', 'selection' ], array_keys( $item ), 'Never expose scores or indexed metadata' );
	}

	$services->lexicalFailure = true;
	$partial = $find();
	same( true, $partial['searchAvailable'], 'Positive semantic-only results remain usable' );
	same( false, $partial['cacheable'], 'Incomplete search not cached' );
	same( [ '4:104', '2:102', '5:105', '6:106' ], $ids( $partial ), 'Semantic fallback when native search fails' );
	SemanticSearchClient::$response = [ 'status' => 'ok', 'candidates' => [] ];
	same( false, $find()['searchAvailable'], 'Incomplete negative is not reported as full search' );

	// The benchmark uses precisely the production candidate path with process-local settings.
	$services->lexicalFailure = false;
	$before = SemanticSearchClient::$calls;
	$baseline = ArgumentCandidates::find( $context, $query, $parent,
		[ 'socket' => false, 'timeout' => 150, 'minimum' => 0.9 ] );
	same( $off, $baseline, 'CLI baseline overrides enabled site without changing its configuration' );
	same( $before, SemanticSearchClient::$calls, 'Explicit lexical baseline has no socket call' );
	$services->config['WikidebatesSemanticSearchSocket'] = false;
	SemanticSearchClient::$response = [ 'status' => 'ok', 'candidates' => [
		$hit( 4, $semanticA->getText(), 0.94 ),
	] ];
	$experimental = ArgumentCandidates::find( $context, $query, $parent,
		[ 'socket' => '/private/test.sock', 'timeout' => 150, 'minimum' => 0.90 ] );
	same( [ '4:104', '2:102', '3:103' ], $ids( $experimental ), 'CLI can exercise hybrid with site disabled' );
	same( false, $services->config['WikidebatesSemanticSearchSocket'], 'Site config remains disabled' );
	$strict = ArgumentCandidates::find( $context, $query, $parent,
		[ 'socket' => '/private/test.sock', 'timeout' => 150, 'minimum' => 0.95 ] );
	same( $off, $strict, 'CLI threshold is honored' );

	// The default follows the wiki content language, not the UI language.
	$services->config['WikidebatesSemanticSearchSocket'] = '/private/test.sock';
	$services->config['WikidebatesSemanticSearchMinScore'] = null;
	SemanticSearchClient::$response = [ 'status' => 'ok', 'candidates' => [
		$hit( 4, $semanticA->getText(), 0.89 ),
	] ];
	same( [ '4:104', '2:102', '3:103' ], $ids( $find() ), 'EN default accepts 0.89' );
	$services->language = 'fr';
	SemanticSearchClient::$expectedWiki = 'fr';
	same( $off, $find(), 'FR default rejects 0.89' );
	SemanticSearchClient::$response['candidates'][0]['score'] = 0.90;
	same( [ '4:104', '2:102', '3:103' ], $ids( $find() ), 'FR default accepts 0.90' );
	SemanticSearchClient::$response['candidates'][0]['score'] = 0.89;
	$services->config['WikidebatesSemanticSearchMinScore'] = 0.88;
	same( [ '4:104', '2:102', '3:103' ], $ids( $find() ), 'Numeric site override supersedes language default' );
	$services->language = 'en';
	SemanticSearchClient::$expectedWiki = 'en';
	$services->config['WikidebatesSemanticSearchMinScore'] = null;
	SemanticSearchClient::$response['candidates'][0]['score'] = 0.88;
	same( [ '4:104', '2:102', '3:103' ], $ids( $find() ), 'EN default accepts 0.88 boundary' );
	SemanticSearchClient::$response['candidates'][0]['score'] = 0.8799;
	same( $off, $find(), 'EN default rejects lower score' );

	// Exercise the real candidate path: retain rank six and later, even after a gap.
	$services->lexical = [ $lexicalA, $lexicalB ];
	$hits = [
		$hit( 4, $semanticA->getText(), 0.98 ),
		$hit( 5, $semanticB->getText(), 0.975 ),
		$hit( 6, $semanticC->getText(), 0.94 ),
		$hit( 2, $lexicalA->getText(), 0.935 ),
	];
	for ( $id = 20; $id < 26; $id++ ) {
		$title = $add( $id, 'Extended candidate ' . $id );
		$hits[] = $hit( $id, $title->getText(), 0.93 );
	}
	SemanticSearchClient::$response = [ 'status' => 'ok', 'candidates' => $hits ];
	$partition = $find();
	same( [ '4:104', '2:102', '5:105', '3:103' ], $ids( $partition ), 'Gap keeps the E5 prefix plus lexical candidates in hybrid order' );
	same( [ '6:106', '20:120', '21:121', '22:122', '23:123', '24:124', '25:125' ],
		array_column( $partition['additionalSimilar'], 'selection' ), 'Every later valid candidate remains accessible' );
	foreach ( array_merge( $partition['similar'], $partition['additionalSimilar'] ) as $item ) {
		same( [ 'title', 'url', 'selection' ], array_keys( $item ), 'No raw E5 score in either public list' );
	}

	// All fifteen disjoint hits are accessible, but at most five are prioritized.
	$make = static fn ( int $id ): array =>
		[ 'title' => 'Title ' . $id, 'url' => '/' . $id, 'selection' => $id . ':1' ];
	$l = array_map( $make, range( 100, 104 ) );
	$s = array_map( static fn ( int $id ): array => $make( $id ) + [ 'score' => 0.94 ], range( 200, 209 ) );
	$full = SemanticCandidateRanking::partition( $l, $s );
	same( [ '200:1', '100:1', '201:1', '101:1', '202:1' ], $ids( $full ), 'No gap: preserve the old five-slot ranking' );
	same( 10, count( $full['additionalSimilar'] ), 'Fifteen distinct items minus five visible' );
	same( 15, count( array_unique( array_column( array_merge( $full['similar'], $full['additionalSimilar'] ), 'selection' ) ) ),
		'No duplicate or missing item' );
	same( [ 'similar' => $l ], SemanticCandidateRanking::partition( $l, [] ), 'Lexical-only fallback stays unchanged' );
	same( [ 'similar' => [] ], SemanticCandidateRanking::partition( [], [] ), 'Empty search has no disclosure' );
	// Five literal hits must not hide all intelligent suggestions. Keep the
	// top literal result and the old three semantic / two lexical allocation.
	$preferred = array_map( $make, range( 300, 304 ) );
	$hybrid = SemanticCandidateRanking::partition( $l, $s, $preferred );
	same( [ '300:1', '200:1', '201:1', '301:1', '202:1' ], $ids( $hybrid ),
		'Strong literal match first, three semantic results still immediately visible' );
	same( 15, count( $hybrid['additionalSimilar'] ), 'All twenty validated hits remain accessible' );
	$all = array_merge( $hybrid['similar'], $hybrid['additionalSimilar'] );
	same( 20, count( array_unique( array_column( $all, 'selection' ) ) ), 'No duplicates or lost semantic or lexical hits' );
	foreach ( $all as $item ) {
		same( [ 'title', 'url', 'selection' ], array_keys( $item ), 'No score exposed by the new hybrid partition' );
	}
	same( $preferred, SemanticCandidateRanking::partition( $l, [], $preferred )['similar'],
		'With AI unavailable, fill the visible list with literal matches' );
	$boundary = SemanticCandidateRanking::partition( [], [
		$make( 200 ) + [ 'score' => 0.98 ], $make( 201 ) + [ 'score' => 0.96 ],
	] );
	same( [ '200:1' ], $ids( $boundary ), 'A gap of 0.02 splits the visible prefix' );
	same( [ '201:1' ], array_column( $boundary['additionalSimilar'], 'selection' ), 'Boundary candidate is retained' );

	$oldItem = [ 'selection' => '8:80', 'title' => 'Old', 'url' => '/old' ];
	$newItem = [ 'selection' => '8:81', 'title' => 'New', 'url' => '/new' ];
	same( [ $newItem ], SemanticCandidateRanking::merge( [ $oldItem ], [ $newItem ] ), 'Deduplicate revisions by page identity' );

	// Direct opposition, causal voice changes and conservative unknown cases.
	$polarityCases = [
		[ 'fr', 'Le cerveau crée la conscience', 'La conscience ne s’explique pas par le cerveau', true ],
		[ 'fr', 'Le cerveau crée la conscience', 'Le cerveau ne crée pas la conscience', true ],
		[ 'fr', 'La conscience est produite par le cerveau', "La conscience n'est pas produite par le cerveau", true ],
		[ 'fr', 'Le cerveau crée la conscience', 'La conscience ne peut pas être expliquée par le cerveau', true ],
		[ 'fr', 'Le cerveau crée la conscience', 'Le cerveau produit la conscience', false ],
		[ 'fr', 'Le cerveau ne produit pas la conscience', 'La conscience ne s’explique pas par le cerveau', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'Le cerveau ne crée pas seulement la conscience', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'Le cerveau ne crée pas nécessairement la conscience', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'Le cerveau ne crée que la conscience', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'Le cerveau ne s’explique pas par la conscience', false ],
		[ 'fr', 'La conscience est indépendante du cerveau', 'La conscience ne dépend pas du cerveau', false ],
		[ 'fr', 'Le cerveau peut expliquer la conscience', 'Le cerveau ne peut pas ne pas expliquer la conscience', false ],
		[ 'en', 'The brain creates consciousness', 'Consciousness is not explained by the brain', true ],
		[ 'en', 'The brain creates consciousness', "The brain doesn't create consciousness", true ],
		[ 'en', 'The brain produces consciousness', 'The brain does not produce consciousness', true ],
		[ 'en', 'The brain can produce consciousness', 'The brain cannot produce consciousness', true ],
		[ 'en', 'Vaccines prevent disease', 'Vaccines do not prevent disease', true ],
		[ 'en', 'The policy has benefits', 'The policy does not have benefits', true ],
		[ 'en', 'The brain creates consciousness', 'The brain generates consciousness', false ],
		[ 'en', 'The brain does not create consciousness', 'Consciousness is not produced by the brain', false ],
		[ 'en', 'The brain creates consciousness', 'The brain does not only create consciousness', false ],
		[ 'en', 'The brain creates consciousness', 'The brain does not necessarily create consciousness', false ],
		[ 'en', 'Consciousness is independent of the brain', 'Consciousness does not depend on the brain', false ],
		[ 'en', 'The brain can produce consciousness', 'The brain cannot not produce consciousness', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'La conscience ne résulte pas du cerveau', true ],
		[ 'fr', 'La conscience résulte du cerveau', 'Le cerveau ne crée pas la conscience', true ],
		[ 'fr', 'Le cerveau crée la conscience', 'La conscience n’est pas due au cerveau', true ],
		[ 'fr', 'Une mutation cause la maladie', 'La maladie ne résulte pas d\'une mutation', true ],
		[ 'fr', 'L’activité neuronale crée la conscience', 'La conscience ne résulte pas de l’activité neuronale', true ],
		[ 'fr', 'La pollution cause la maladie', 'La maladie n’est pas due à la pollution', true ],
		[ 'fr', 'Les neurones produisent la conscience', 'La conscience n’est pas due aux neurones', true ],
		[ 'fr', 'Les neurones produisent la conscience', 'La conscience ne résulte pas des neurones', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'La conscience ne résulte pas seulement du cerveau', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'Le cerveau ne résulte pas de la conscience', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'La conscience résulte du cerveau', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'La conscience ne résulte pas du cerveau humain', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'La conscience ne résulte pas du seul cerveau', false ],
		[ 'fr', 'La conscience ne résulte pas du cerveau', 'La conscience n’est pas due au cerveau', false ],
		[ 'en', 'The brain creates consciousness', 'Consciousness does not result from the brain', true ],
		[ 'en', 'Consciousness results from the brain', 'The brain does not create consciousness', true ],
		[ 'en', 'The brain creates consciousness', 'Consciousness is not due to the brain', true ],
		[ 'en', 'Vaccines cause side effects', 'Side effects do not result from vaccines', true ],
		[ 'en', 'The brain creates consciousness', 'Consciousness does not necessarily result from the brain', false ],
		[ 'en', 'The brain creates consciousness', 'Consciousness is not due solely to the brain', false ],
		[ 'en', 'The brain creates consciousness', 'The brain does not result from consciousness', false ],
		[ 'en', 'The brain creates consciousness', 'Consciousness results from the brain', false ],
		[ 'en', 'The brain creates consciousness', 'Consciousness is not due to the human brain', false ],
		[ 'en', 'The brain creates consciousness', 'Consciousness is not due to the brain alone', false ],
		[ 'en', 'Consciousness does not result from the brain', 'Consciousness is not due to the brain', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'Les Expériences de Mort Imminente prouvent que la conscience est indépendante du cerveau', true ],
		[ 'fr', 'Le cerveau produit la conscience', 'Les Expériences de Mort Imminente prouvent que la conscience est indépendante du cerveau', true ],
		[ 'fr', 'Le cerveau ne produit pas la conscience', 'La conscience est une propriété émergente du cerveau', true ],
		[ 'fr', 'Le cerveau crée la conscience', 'La conscience est une propriété émergente du cerveau', false ],
		[ 'fr', 'Le cerveau ne produit pas la conscience', 'Les Expériences de Mort Imminente prouvent que la conscience est indépendante du cerveau', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'La conscience est indépendante du cerveau', true ],
		[ 'fr', 'La conscience dépend du cerveau', 'La conscience est indépendante du cerveau', true ],
		[ 'fr', 'La conscience ne dépend pas du cerveau', 'La conscience est une propriété émergente du cerveau', true ],
		[ 'fr', 'La conscience dépend du cerveau', 'Le cerveau ne produit pas la conscience', false ],
		[ 'fr', 'La conscience est indépendante du cerveau', 'Le cerveau dépend de la conscience', false ],
		[ 'fr', 'Le cerveau produit la conscience', 'Les expériences ne prouvent pas que la conscience est indépendante du cerveau', false ],
		[ 'fr', 'Le cerveau produit la conscience', 'Les chercheurs pensent que la conscience est indépendante du cerveau', false ],
		[ 'fr', 'Le cerveau produit la conscience', 'Les expériences prouvent que la conscience est partiellement indépendante du cerveau', false ],
		[ 'fr', 'Le cerveau produit la conscience', 'La conscience n\'est pas indépendante du cerveau', false ],
		[ 'fr', 'Le cerveau produit la conscience', 'La conscience est indépendante du cerveau après sa création', false ],
		[ 'fr', 'Le cerveau produit la conscience', 'La conscience est indépendante du cerveau humain', false ],
		[ 'fr', 'Le cerveau peut produire la conscience', 'La conscience est indépendante du cerveau', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'Les neurosciences s\'orientent de plus en plus vers une vision dualiste conscience/cerveau', false ],
		[ 'fr', 'Le cerveau crée la conscience', 'Les divergences religieuses viennent de la conscience ordinaire, qui crée l\'illusion de la division', false ],
		[ 'fr', 'La conscience ne s\'explique pas par le cerveau', 'Dieu explique l\'existence de la conscience', false ],
		[ 'fr', 'La conscience émerge du cerveau', 'Le cerveau ne produit pas la conscience', true ],
		[ 'fr', 'La conscience émerge du cerveau', 'La conscience est indépendante du cerveau', true ],
		[ 'fr', 'La conscience n\'est pas une propriété émergente du cerveau', 'Le cerveau produit la conscience', false ],
		[ 'fr', 'La conscience est indépendante du cerveau', 'Les expériences prouvent que la conscience ne dépend pas du cerveau', false ],
		[ 'en', 'The brain creates consciousness', 'Near-death experiences prove that consciousness is independent of the brain', true ],
		[ 'en', 'The brain produces consciousness', 'Consciousness is independent of the brain', true ],
		[ 'en', 'The brain does not produce consciousness', 'Consciousness is an emergent property of the brain', true ],
		[ 'en', 'The brain creates consciousness', 'Consciousness is an emergent property of the brain', false ],
		[ 'en', 'The brain does not produce consciousness', 'Near-death experiences prove that consciousness is independent of the brain', false ],
		[ 'en', 'Consciousness depends on the brain', 'Consciousness is independent of the brain', true ],
		[ 'en', 'Consciousness does not depend on the brain', 'Consciousness emerges from the brain', true ],
		[ 'en', 'Consciousness depends on the brain', 'The brain does not produce consciousness', false ],
		[ 'en', 'The brain creates consciousness', 'Experiments do not prove that consciousness is independent of the brain', false ],
		[ 'en', 'The brain creates consciousness', 'Researchers believe that consciousness is independent of the brain', false ],
		[ 'en', 'The brain creates consciousness', 'Consciousness is partly independent of the brain', false ],
		[ 'en', 'The brain creates consciousness', 'Consciousness is not independent of the brain', false ],
		[ 'en', 'The brain creates consciousness', 'The brain is independent of consciousness', false ],
		[ 'en', 'The brain can produce consciousness', 'Consciousness is independent of the brain', false ],
		[ 'en', 'The brain creates consciousness', 'Consciousness is independent of the brain after its creation', false ],
		[ 'en', 'The brain produces consciousness', 'Consciousness is not an emergent property of the brain', false ],
		[ 'es', 'The brain creates consciousness', 'The brain does not create consciousness', false ],
	];
	foreach ( $polarityCases as [ $language, $a, $b, $expected ] ) {
		same( $expected, \MediaWiki\Extension\Wikidebates\ArgumentCandidatePolarity::conflicts( $a, $b, $language ),
			'Polarity guard: ' . $a . ' / ' . $b );
		same( $expected, \MediaWiki\Extension\Wikidebates\ArgumentCandidatePolarity::conflicts( $b, $a, $language ),
			'Polarity is symmetric: ' . $b . ' / ' . $a );
	}

	// Run both production retrieval paths. Opposite high-scoring hits must
	// disappear even from the secondary list and after redirect resolution.
	foreach ( [
		'fr' => [
			'Le cerveau crée la conscience',
			'La conscience ne s’explique pas par le cerveau',
			'Le cerveau produit la conscience',
			'Le cerveau génère la conscience',
			'La conscience n’est pas générée par le cerveau',
			'La conscience provient du cerveau',
			'Le cerveau ne crée pas la conscience',
			'La conscience ne résulte pas du cerveau',
		],
		'en' => [
			'The brain creates consciousness',
			'Consciousness is not explained by the brain',
			'The brain produces consciousness',
			'The brain generates consciousness',
			'Consciousness is not generated by the brain',
			'Consciousness originates in the brain',
			'The brain does not create consciousness',
			'Consciousness does not result from the brain',
		],
	] as $language => [
		$positive, $opposite, $paraphrase, $alias, $oppositeOnlySemantic, $semanticParaphrase, $negative, $causalOpposite
	] ) {
		$services->language = $language;
		SemanticSearchClient::$expectedWiki = $language;
		$offset = $language === 'fr' ? 100 : 200;
		$oppositeTitle = $add( $offset + 1, $opposite );
		$paraphraseTitle = $add( $offset + 2, $paraphrase );
		$aliasTitle = $add( $offset + 3, $alias, '', 0, $oppositeTitle );
		$add( $offset + 4, $oppositeOnlySemantic );
		$add( $offset + 5, $semanticParaphrase );
		$causalTitle = $add( $offset + 6, $causalOpposite );
		$services->lexical = [ $oppositeTitle, $aliasTitle, $causalTitle, $paraphraseTitle ];
		$services->config['WikidebatesSemanticSearchSocket'] = false;
		same( 0.0, ArgumentCandidates::titleScore( $positive, $opposite, $language ), 'Opposite title scores zero' );
		check( ArgumentCandidates::titleScore( $positive, $paraphrase, $language ) > 0, 'Positive lexical paraphrase retained' );
		same( [ $paraphrase ], array_column( $find( $positive )['similar'], 'title' ),
			'Lexical-only search rejects opposite title and its misleading redirect' );

		$services->config['WikidebatesSemanticSearchSocket'] = '/private/test.sock';
		SemanticSearchClient::$response = [ 'status' => 'ok', 'candidates' => [
			$hit( $offset + 1, $opposite, 0.99 ),
			$hit( $offset + 2, $paraphrase, 0.98 ),
			$hit( $offset + 6, $causalOpposite, 0.97 ),
			$hit( $offset + 4, $oppositeOnlySemantic, 0.95 ),
			$hit( $offset + 5, $semanticParaphrase, 0.93 ),
		] ];
		$filtered = $find( $positive );
		same( [ $paraphrase ], array_column( $filtered['similar'], 'title' ), 'Opposite hits cannot occupy a visible slot' );
		same( [ $semanticParaphrase ], array_column( $filtered['additionalSimilar'], 'title' ),
			'Opposite hits cannot appear in the expanded list; valid later hit retained' );
		same( true, $filtered['searchAvailable'], 'Filtering opposition does not report a search failure' );

		$services->lexicalFailure = true;
		$semanticOnly = $find( $positive );
		same( [ $paraphrase ], array_column( $semanticOnly['similar'], 'title' ), 'Semantic fallback uses the same opposition guard' );
		same( [ $semanticParaphrase ], array_column( $semanticOnly['additionalSimilar'], 'title' ), 'Semantic fallback keeps valid secondary hit' );
		$services->lexicalFailure = false;

		$services->lexical = [ $oppositeTitle, $paraphraseTitle ];
		SemanticSearchClient::$response = [ 'status' => 'ok', 'candidates' => [
			$hit( $offset + 2, $paraphrase, 0.99 ),
			$hit( $offset + 1, $opposite, 0.98 ),
			$hit( $offset + 4, $oppositeOnlySemantic, 0.97 ),
			$hit( $offset + 6, $causalOpposite, 0.96 ),
		] ];
		$negativeResult = $find( $negative );
		$negativeTitles = array_column( array_merge( $negativeResult['similar'], $negativeResult['additionalSimilar'] ?? [] ), 'title' );
		same( [ $opposite, $oppositeOnlySemantic, $causalOpposite ], $negativeTitles, 'Negative paraphrases remain eligible; positive opposite is excluded' );
		same( $opposite, $find( $opposite )['exact']['title'], 'Exact negative title lookup remains authoritative' );
	}

	// Replay the reported production titles through both candidate paths.
	// Reset only the standalone doubles, not an actual wiki.
	$services->pages = [ 1 => $services->pages[1] ];
	foreach ( [
		'fr' => [
			'Le cerveau crée la conscience', 'Le cerveau produit la conscience', 'Le cerveau ne produit pas la conscience',
			'La conscience est une propriété émergente du cerveau',
			'Les Expériences de Mort Imminente prouvent que la conscience est indépendante du cerveau',
			"La conscience ne s'explique pas par le cerveau",
			"Les neurosciences s'orientent de plus en plus vers une vision dualiste conscience/cerveau",
			"Les divergences religieuses viennent de la conscience ordinaire, qui crée l'illusion de la division",
		],
		'en' => [
			'The brain creates consciousness', 'The brain produces consciousness', 'The brain does not produce consciousness',
			'Consciousness is an emergent property of the brain',
			'Near-death experiences prove that consciousness is independent of the brain',
			'Consciousness is not explained by the brain',
			'Neuroscience is increasingly adopting a dualist view of consciousness and the brain',
			'Religious differences arise from ordinary consciousness, which creates the illusion of division',
		],
	] as $language => [
		$creates, $produces, $deniesProduction, $emergent, $independent, $deniesExplanation, $dualism, $unrelated
	] ) {
		$services->language = $language;
		SemanticSearchClient::$expectedWiki = $language;
		$offset = $language === 'fr' ? 300 : 400;
		$pages = [];
		$hits = [];
		foreach ( [ $emergent, $independent, $deniesExplanation, $dualism, $unrelated ] as $i => $title ) {
			$pages[] = $add( $offset + $i, $title );
			$hits[] = $hit( $offset + $i, $title, 0.99 - $i * 0.01 );
		}
		$allTitles = static fn ( array $result ): array =>
			array_column( array_merge( $result['similar'], $result['additionalSimilar'] ?? [] ), 'title' );
		$services->lexical = $pages;
		$services->config['WikidebatesSemanticSearchSocket'] = false;
		foreach ( [ $creates, $produces ] as $positive ) {
			$lexical = $allTitles( $find( $positive ) );
			check( !in_array( $independent, $lexical, true ), 'Independence is not a positive lexical duplicate' );
			same( 0.0, ArgumentCandidates::titleScore( $positive, $independent, $language ),
				'Explicit independence is rejected before lexical ranking' );
		}
		$negativeLexical = $allTitles( $find( $deniesProduction ) );
		check( !in_array( $emergent, $negativeLexical, true ), 'Emergence is not a negative lexical duplicate' );
		same( 0.0, ArgumentCandidates::titleScore( $deniesProduction, $emergent, $language ),
			'Explicit emergence is rejected before lexical ranking' );

		$services->config['WikidebatesSemanticSearchSocket'] = '/private/test.sock';
		SemanticSearchClient::$response = [ 'status' => 'ok', 'candidates' => $hits ];
		foreach ( [ false, true ] as $lexicalFailure ) {
			$services->lexicalFailure = $lexicalFailure;
			foreach ( [ $creates, $produces ] as $positive ) {
				$titles = $allTitles( $find( $positive ) );
				check( in_array( $emergent, $titles, true ), 'Emergent property remains eligible for positive query' );
				check( !in_array( $independent, $titles, true ), 'Opposite independent claim excluded from both lists' );
				check( !in_array( $deniesExplanation, $titles, true ), 'Existing explicit opposition still excluded' );
				check( in_array( $dualism, $titles, true ), 'A related view is not automatically classified as a contradiction' );
			}
			$titles = $allTitles( $find( $deniesProduction ) );
			check( !in_array( $emergent, $titles, true ), 'Opposite emergent property excluded from both lists' );
			check( in_array( $independent, $titles, true ), 'Independent claim remains eligible for negative query' );
			check( in_array( $deniesExplanation, $titles, true ), 'Explicit negative paraphrase retained' );
		}
		$services->lexicalFailure = false;
		same( $deniesExplanation, $find( $deniesExplanation )['exact']['title'],
			'Exact title remains authoritative after dependency filtering' );
	}

	// Reproduce a renamed FR page whose canonical title no longer contains
	// the words of the old prefix, plus a non-prefix EN word intersection.
	$services->pages = [ 1 => $services->pages[1] ];
	$services->lexical = [];
	$services->language = 'fr';
	SemanticSearchClient::$expectedWiki = 'fr';
	$renamed = $add( 500, "Dieu n'est pas un objet, seule une rencontre permet de l'appréhender" );
	$other = $add( 501, 'Dieu dépasse nos possibilités de compréhension' );
	$hidden = $add( 502, 'Hidden prefix revision', '{{Argument}}', 1 );
	$oldAlmostFull = 'Considérer Dieu comme un objet posé devant nous est une attitude fausse, il doit être appréhendé dans une relation';
	$currentAlmostFull = "Dieu n'est pas un objet, seule une rencontre permet de l'appréhend";
	PageTitleSuggestions::$matches = [
		$oldAlmostFull => [ $renamed->getText() ],
		$currentAlmostFull => [ $renamed->getText() ],
		'Considérer Dieu comme' => [ $hidden->getText(), $renamed->getText(), $renamed->getText() ],
		"Dieu n'est pas un objet" => [ $renamed->getText() ],
	];
	SemanticSearchClient::$response = [ 'status' => 'ok', 'candidates' => [
		$hit( 501, $other->getText(), 0.99 ),
		$hit( 500, $renamed->getText(), 0.94 ),
	] ];
	foreach ( [ 'Considérer Dieu comme', 'Considérer Dieu comme...', 'Considérer Dieu comme…',
		"Dieu n'est pas un objet", $oldAlmostFull, $currentAlmostFull ] as $q ) {
		$found = $find( $q );
		same( '500:600', $found['similar'][0]['selection'], 'Literal current or historic prefix is visible first, including almost-complete input' );
		check( in_array( '501:601', $ids( $found ), true ), 'Semantic-only candidate remains immediately visible' );
		same( 1, count( array_filter( array_merge( $found['similar'], $found['additionalSimilar'] ?? [] ),
			static fn ( array $item ): bool => $item['selection'] === '500:600' ) ), 'One canonical page, not duplicate results' );
	}
	SemanticSearchClient::$response = [ 'status' => 'busy', 'candidates' => [] ];
	same( '500:600', $find( 'Considérer Dieu comme' )['similar'][0]['selection'], 'Literal prefix works with unavailable AI' );
	$services->config['WikidebatesSemanticSearchSocket'] = false;
	$services->language = 'en';
	$services->cirrus = true;
	$long = $add( 503, 'Experiments concerning quantum entanglement require large expensive carefully controlled instruments alongside extensive statistical analysis across independent laboratories' );
	$incidental = $add( 504, 'Quantum physics explains many unusual phenomena' );
	$services->titleHits = [ $incidental, $long ];
	$services->terms = [];
	same( '503:603', $find( 'quantum entanglement' )['similar'][0]['selection'], 'Title-only intersection retrieves a long title absent from full-text results' );
	same( 'intitle:"quantum" intitle:"entanglement" incategory:"Arguments"', $services->terms[0], 'Literal bounded AND title query' );
	check( ArgumentCandidates::titleScore( 'quantum entanglement', $long->getText(), 'en' ) > 0,
		'A short complete word subset is not rejected by the Dice length penalty' );
	same( 0.0, ArgumentCandidates::titleScore( 'quantum entanglement', $incidental->getText(), 'en' ),
		'Incidental overlap remains rejected' );

	echo "OK: semantic candidates, native fallback, exact priority, validation and ranking\n";
}
