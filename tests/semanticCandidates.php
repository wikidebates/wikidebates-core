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
		public function create(): self { return $this; }
		public function setNamespaces( array $namespaces ): void {}
		public function setLimitOffset( int $limit ): void {}
		public function setShowSuggestion( bool $flag ): void {}
		public function searchText( string $query ): ?\ISearchResultSet {
			$this->searches++;
			if ( $this->lexicalFailure ) {
				return null;
			}
			return new class( $this->lexical ) implements \ISearchResultSet {
				public function __construct( private array $titles ) {}
				public function extractResults(): array {
					return array_map( static fn ( Title $title ) => new \CandidatePage( 0, $title ), $this->titles );
				}
			};
		}
		public function getConnectionProvider(): self { return $this; }
		public function getReplicaDatabase(): self { return $this; }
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
			return $title->getText() !== 'Private argument';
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
	$boundary = SemanticCandidateRanking::partition( [], [
		$make( 200 ) + [ 'score' => 0.98 ], $make( 201 ) + [ 'score' => 0.96 ],
	] );
	same( [ '200:1' ], $ids( $boundary ), 'A gap of 0.02 splits the visible prefix' );
	same( [ '201:1' ], array_column( $boundary['additionalSimilar'], 'selection' ), 'Boundary candidate is retained' );

	$oldItem = [ 'selection' => '8:80', 'title' => 'Old', 'url' => '/old' ];
	$newItem = [ 'selection' => '8:81', 'title' => 'New', 'url' => '/new' ];
	same( [ $newItem ], SemanticCandidateRanking::merge( [ $oldItem ], [ $newItem ] ), 'Deduplicate revisions by page identity' );
	echo "OK: semantic candidates, native fallback, exact priority, validation and ranking\n";
}
