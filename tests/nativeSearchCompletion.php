<?php

namespace Wikimedia\Rdbms {
	interface IDBAccessObject {
		public const READ_LATEST = 1;
	}
}

namespace MediaWiki\Context {
	interface IContextSource {
	}
}

namespace MediaWiki\Revision {
	class RevisionRecord {
		public const FOR_PUBLIC = 1;
	}
	class SlotRecord {
		public const MAIN = 'main';
	}
}

namespace MediaWiki\Title {
	class Title {
		public function __construct( private string $text, private int $namespace = 0, private string $fragment = '' ) {}
		public static function newFromText( string $text, int $namespace ): self { return new self( $text, $namespace ); }
		public static function makeTitle( int $namespace, string $dbkey ): self { return new self( str_replace( '_', ' ', $dbkey ), $namespace ); }
		public function getNamespace(): int { return $this->namespace; }
		public function isExternal(): bool { return false; }
		public function getFragment(): string { return $this->fragment; }
		public function getText(): string { return $this->text; }
		public function getDBkey(): string { return str_replace( ' ', '_', $this->text ); }
		public function getLocalURL(): string { return '/wiki/' . rawurlencode( $this->text ); }
		public function equals( self $other ): bool { return $this->text === $other->text && $this->namespace === $other->namespace; }
	}
}

namespace MediaWiki\Content {
	class WikitextContent {
		public function __construct( private string $text, private ?\MediaWiki\Title\Title $redirect = null ) {}
		public function getText(): string { return $this->text; }
		public function getRedirectTarget(): ?\MediaWiki\Title\Title { return $this->redirect; }
	}
}

namespace CirrusSearch {
	class CirrusSearch {}
}

namespace MediaWiki\Extension\Wikidebates {
	class SemanticSearchClient {
		public array $response = [ 'status' => 'busy', 'results' => [] ];
		public array $calls = [];
		public array $argumentResponse = [ 'status' => 'busy', 'candidates' => [] ];
		public array $nativeResponse = [ 'status' => 'busy', 'candidates' => [], 'debate_status' => 'busy', 'results' => [] ];
		public function search( string $wiki, string $query, int $limit ): array {
			$this->calls[] = [ 'arguments', $wiki, $query, $limit ];
			return $this->argumentResponse;
		}
		public function searchNative( string $wiki, string $query, int $limit ): array {
			$this->calls[] = [ 'native', $wiki, $query, $limit ];
			return $this->nativeResponse;
		}
		public function searchDebates( string $wiki, string $query, int $limit ): array {
			$this->calls[] = [ $wiki, $query, $limit ];
			return $this->response;
		}
	}

	class ArgumentCandidates {
		public static function resultSet( $result ) { return $result; }
	}

	class AutoParentLink {
		public static array $directTargets = [];
		public static function relationTargets( string $text, string $type, array $config ): ?array {
			return self::$directTargets[$text][$type] ?? null;
		}
		public static function supportedConfig( string $lang ): ?array {
			return $lang === 'fr' ? [ 'debateTemplate' => 'Débat', 'argumentTemplate' => 'Argument',
				'types' => [ 'Argument pour' => [ 'parentTemplate' => 'Débat' ],
					'Argument contre' => [ 'parentTemplate' => 'Débat' ], 'Objection' => [ 'parentTemplate' => 'Argument' ] ] ] : null;
		}
	}
}

namespace MediaWiki {
	use MediaWiki\Title\Title;

	class MediaWikiServices extends \CirrusSearch\CirrusSearch {
		public array $pages = [];
		public array $native = [];
		public array $textResults = [];
		public array $textCalls = [];
		public array $catalogRows = [];
		public array $aliasRows = [];
		public bool $catalogFailure = false;
		public bool $nativeFailure = false;
		public int $searches = 0;
		public int $dbReads = 0;
		private ?array $cached = null;
		private string $table = '';
		public static function getInstance(): self { static $service; return $service ??= new self; }
		public function getContentLanguage(): self { return $this; }
		public function getCode(): string { return 'fr'; }
		public function getMainWANObjectCache(): self { return $this; }
		public function makeKey( ...$parts ): string { return implode( ':', $parts ); }
		public function getWithSetCallback( $key, $ttl, $callback ): array {
			\same( 300, $ttl, 'Bounded catalogue TTL' );
			return $this->cached ??= $callback();
		}
		public function resetCache(): void { $this->cached = null; }
		public function getConnectionProvider(): self { return $this; }
		public function getReplicaDatabase(): self { return $this; }
		public function newSelectQueryBuilder(): self { return $this; }
		public function select( $fields ): self { return $this; }
		public function from( $table ): self { $this->table = $table; return $this; }
		public function join( ...$args ): self { return $this; }
		public function where( ...$args ): self { return $this; }
		public function orderBy( ...$args ): self { return $this; }
		public function limit( ...$args ): self { return $this; }
		public function caller( ...$args ): self { return $this; }
		public function fetchResultSet(): array {
			$this->dbReads++;
			if ( $this->catalogFailure ) { throw new \RuntimeException( 'DB unavailable' ); }
			return $this->table === 'categorylinks' ? $this->catalogRows : $this->aliasRows;
		}
		public function getUserFactory(): self { return $this; }
		public function newAnonymous(): self { return $this; }
		public function getPermissionManager(): self { return $this; }
		public function userCan( $right, $user, Title $title ): bool { return !str_contains( $title->getText(), 'Privé' ); }
		public function getRevisionLookup(): self { return $this; }
		public function getRevisionByTitle( Title $title, int $rev, int $flags ): ?\CompletionPage {
			\same( 1, $flags, 'Read current revision from primary' );
			return $this->pages[$title->getText()] ?? null;
		}
		public function getSearchEngineFactory(): self { return $this; }
		public function create(): self { return $this; }
		public function setNamespaces( array $namespaces ): void { \same( [ 0 ], $namespaces, 'Main namespace only' ); }
		public function setLimitOffset( int $limit ): void { \check( $limit <= 30, 'Bounded native overfetch' ); }
		public function completionSearchWithVariants( string $query ): array {
			$this->searches++;
			if ( $this->nativeFailure ) { throw new \RuntimeException( 'Native unavailable' ); }
			return $this->native;
		}
		public function extractTitles( array $suggestions ): array { return $suggestions; }
		public function setFeatureData( $key, $value ): void {}
		public function searchText( string $term ) {
			$this->textCalls[] = $term;
			if ( !array_key_exists( $term, $this->textResults ) ) {
				return null;
			}
			return new class( $this->textResults[$term] ) {
				public function __construct( private array $titles ) {}
				public function extractTitles(): array { return $this->titles; }
			};
		}
	}
}

namespace {
	use MediaWiki\Content\WikitextContent;
	use MediaWiki\Context\IContextSource;
	use MediaWiki\Extension\Wikidebates\SemanticSearchClient;
	use MediaWiki\Extension\Wikidebates\Search\DebateCompletion;
	use MediaWiki\Extension\Wikidebates\Search\GroupedCompletion;
	use MediaWiki\Extension\Wikidebates\Search\GroupedSearch;
	use MediaWiki\Extension\Wikidebates\Search\NativeSearchRanking;
	use MediaWiki\Extension\Wikidebates\Search\NativeSearchResults;
	use MediaWiki\MediaWikiServices;
	use MediaWiki\Title\Title;

	define( 'NS_MAIN', 0 );
	require __DIR__ . '/bootstrap.php';

	class CompletionPage extends \MediaWiki\Revision\RevisionRecord {
		public function __construct( private int $id, private WikitextContent $content, private int $visibility = 0 ) {}
		public function getPageId(): int { return $this->id; }
		public function getId(): int { return $this->id + 100; }
		public function getVisibility(): int { return $this->visibility; }
		public function getContent( $slot, $audience ): WikitextContent {
			same( 1, $audience, 'Public revision content only' );
			return $this->content;
		}
	}

	$rank = static fn ( string $q, array $rows ) => array_column( DebateCompletion::rank( $q, $rows ), 'page_id' );
	$sample = [ [ 'page_id' => 1, 'title' => 'Faut-il utiliser l’énergie nucléaire ?' ],
		[ 'page_id' => 2, 'title' => 'Le revenu de base est-il souhaitable ?', 'alias' => 'Revenu universel', 'alias_id' => 20 ],
		[ 'page_id' => 3, 'title' => 'On peut débattre' ], [ 'page_id' => 4, 'title' => 'Libre arbitre' ],
		[ 'page_id' => 5, 'title' => 'Le libre arbitre existe-t-il ?' ] ];
	same( [ 1 ], $rank( 'ENERGIE nucl', $sample ), 'Internal multiword prefix and accent folding' );
	same( [ 2 ], $rank( 'revenu uni', $sample ), 'Direct alias prefix' );
	same( [], $rank( 'ONU', $sample ), 'No fuzzy acronym expansion' );
	same( [ 4, 5 ], $rank( 'libre arbitre', $sample ), 'Exact title ahead of containing phrase' );
	same( [], $rank( 'incategory:Débats', $sample ), 'Do not interpret advanced search syntax' );
	same( [], $rank( 'n', $sample ), 'One-character query unsupported' );

	$services = MediaWikiServices::getInstance();
	$context = new class implements IContextSource {
		public function getAuthority(): self { return $this; }
		public function authorizeRead( $right, Title $title ): bool { return !str_contains( $title->getText(), 'Refusé' ); }
	};
	$add = static function ( int $id, string $title, string $text, ?Title $target = null, int $visibility = 0 ) use ( $services ): Title {
		$services->pages[$title] = new CompletionPage( $id, new WikitextContent( $text, $target ), $visibility );
		return new Title( $title );
	};
	$debate = $add( 1, 'Faut-il utiliser l’énergie nucléaire ?', '{{Débat|sujet=Nucléaire}}' );
	$arg = $add( 2, 'Le nucléaire est une énergie', '{{Argument|résumé=Texte}}' );
	$hidden = $add( 3, 'Nucléaire masqué', '{{Argument}}', null, 1 );
	$private = $add( 4, 'Nucléaire Privé', '{{Débat}}' );
	$denied = $add( 5, 'Nucléaire Refusé', '{{Argument}}' );
	$wrong = $add( 6, 'Nucléaire autre', '{{Autre}}' );
	$alias = $add( 7, 'Atome', '#REDIRECT', $debate );
	$staleAlias = $add( 8, 'Fission', '#REDIRECT', $arg );
	$staleTarget = $add( 9, 'Nucléaire ancien', '{{Débat}}' );
	// Indexed type projection must follow the existing strict classifier, not
	// the question mark, category membership or the language of the title.
	$indexConfig = \MediaWiki\Extension\Wikidebates\AutoParentLink::supportedConfig( 'fr' );
	$indexed = static function ( Title $title, int $namespace = NS_MAIN, bool $readable = true )
		use ( $services, $indexConfig ): string {
		return \MediaWiki\Extension\Wikidebates\Search\IndexedSearchType::fromRevision(
			$namespace, $services->pages[$title->getText()], $indexConfig, $readable );
	};
	same( 'debate', $indexed( $debate ), 'French debate index type' );
	same( 'argument', $indexed( $arg ), 'French argument index type' );
	same( 'other', $indexed( $wrong ), 'Ordinary page index type' );
	same( 'other', $indexed( $alias ), 'Redirect source is not classified as a debate' );
	same( 'other', $indexed( $debate, 12 ), 'Non-main namespace is always other' );
	same( 'unknown', $indexed( $hidden ), 'Hidden revision never yields a content type' );
	same( 'unknown', $indexed( $private, NS_MAIN, false ), 'Restricted page never yields a content type' );
	$noQuestion = new CompletionPage( 10001, new WikitextContent( '{{Debate}}' ) );
	$englishArgument = new CompletionPage( 10002, new WikitextContent( '{{Argument}}' ) );
	$categoryOnly = new CompletionPage( 10003, new WikitextContent( 'Ordinary [[Category:Debates]]' ) );
	$nested = new CompletionPage( 10004, new WikitextContent( 'Intro {{Debate}}' ) );
	$enConfig = [ 'debateTemplate' => 'Debate', 'argumentTemplate' => 'Argument' ];
	$project = static fn ( CompletionPage $rev, ?array $config = null ): string =>
		\MediaWiki\Extension\Wikidebates\Search\IndexedSearchType::fromRevision(
			NS_MAIN, $rev, $config, true );
	same( 'debate', $project( $noQuestion, $enConfig ), 'English debate uses the template' );
	same( 'argument', $project( $englishArgument, $enConfig ), 'English argument uses the template' );
	same( 'other', $project( $categoryOnly, $enConfig ), 'Category alone is not classification' );
	same( 'other', $project( $nested, $enConfig ), 'Non-initial template is not classification' );
	same( 'unknown', $project( $noQuestion ), 'Unknown language is not ordinary content' );
	same( 'argument', $project( new CompletionPage( 10001, new WikitextContent( '{{Argument}}' ) ), $enConfig ),
		'Changed type uses the supplied revision, not an earlier cached type' );
	$services->catalogRows = [ (object)[ 'page_id' => 1, 'page_title' => $debate->getDBkey() ],
		(object)[ 'page_id' => 4, 'page_title' => $private->getDBkey() ],
		(object)[ 'page_id' => 6, 'page_title' => $wrong->getDBkey() ],
		(object)[ 'page_id' => 90, 'page_title' => $staleTarget->getDBkey() ] ];
	$services->aliasRows = array_map( static fn ( $title, $id ) => (object)[ 'page_id' => $id,
		'page_title' => $title->getDBkey(), 'rd_title' => $debate->getDBkey(), 'rd_interwiki' => null, 'rd_fragment' => null ],
		[ $alias, $staleAlias ], [ 7, 8 ] );
	$services->native = [ $arg, $hidden, $private, $denied, $wrong, $alias, $arg ];
	$find = static fn ( string $q ) => GroupedCompletion::find( $context, $q );
	$r = $find( 'nucl' );
	same( 'ok', $r['status'], 'Both paths ran' );
	same( [ 1 ], array_column( $r['debates'], 'page_id' ), 'Independent debate catalogue; stale and private candidates rejected' );
	same( [ 2 ], array_column( $r['arguments'], 'page_id' ), 'Native arguments verified and deduplicated' );
	same( 2, $services->dbReads, 'One category query and one alias query' );
	$services->native = [];
	same( [ 1 ], array_column( $find( 'atome' )['debates'], 'page_id' ), 'Verified direct alias' );
	same( [], $find( 'fission' )['debates'], 'Stale redirect never used' );
	same( 2, $services->dbReads, 'Catalogue cache reused' );
	$before = $services->searches;
	same( 'unsupported', $find( 'intitle:nucléaire' )['status'], 'Advanced query remains native' );
	same( $before, $services->searches, 'Unsupported query does not call native engine' );
	$services->nativeFailure = true;
	$r = $find( 'nucl' );
	same( 'partial', $r['status'], 'Native exception is not a successful empty search' );
	same( [ 1 ], array_column( $r['debates'], 'page_id' ), 'Catalogue survives native failure' );
	$services->nativeFailure = false;

	// Use only the already verified, selected argument candidates; retain
	// Cirrus ordering and count distinct canonical pages, not aliases.
	$euth1 = $add( 9101, 'Une euthanasie exige le consentement', '{{Argument}}' );
	$euth2 = $add( 9102, 'Les personnes euthanasiées doivent consentir', '{{Argument}}' );
	$euth3 = $add( 9103, 'Le consentement est indispensable', '{{Argument}}' );
	$euch = $add( 9104, 'Des miracles eucharistiques filmés', '{{Argument}}' );
	$euthAlias = $add( 9105, 'Éuthanasie sous contrôle', '#REDIRECT', $euth3 );
	$duplicateAlias = $add( 9106, 'Euthanasie et consentement', '#REDIRECT', $euth1 );
	$euthHidden = $add( 9107, 'Euthanasie masquée', '{{Argument}}', null, 1 );
	$euthPrivate = $add( 9108, 'Euthanasie Privé', '{{Argument}}' );
	$euth4 = $add( 9109, 'L’euthanasie est encadrée', '{{Argument}}' );
	$services->native = [ $euth1, $euch, $euth2, $euthAlias, $duplicateAlias, $euthHidden, $euthPrivate ];
	$r = $find( 'eutha' );
	same( [ 9101, 9102, 9103 ], array_column( $r['arguments'], 'page_id' ),
		'Three literal matches suppress fuzzy padding; verified accent-folded alias retains its canonical target' );
	same( 'ok', $r['status'], 'Filtering remains a successful search' );
	same( [], $r['debates'], 'Argument filter does not manufacture debates' );
	foreach ( [ 'eutah', 'euthanazie', 'eu', 'eutha?', 'une euthanasie exige le' ] as $q ) {
		same( [ 9101, 9104, 9102, 9103 ], array_column( $find( $q )['arguments'], 'page_id' ),
			'Preserve typo fallback, short or complex query: ' . $q );
	}
	same( [ 9101, 9104 ], array_column( GroupedCompletion::find( $context, 'eutha', 2 )['arguments'], 'page_id' ),
		'Small requested limit keeps native ordering' );
	$services->native = [ $euth1, $euch, $euth2, $duplicateAlias, $euthHidden, $euthPrivate ];
	same( [ 9101, 9104, 9102 ], array_column( $find( 'eutha' )['arguments'], 'page_id' ),
		'Two literal canonical pages plus duplicate alias do not trigger filtering' );
	$services->native = [ $euth1, $euch, $euth2, $euthAlias, $euth4 ];
	same( [ 9101, 9102, 9103, 9109 ], array_column( $find( 'EUTHA' )['arguments'], 'page_id' ),
		'Preserve all selected literal matches in original order' );
	$services->catalogFailure = true;
	$services->resetCache();
	same( [ 9101, 9104, 9102, 9103, 9109 ], array_column( $find( 'eutha' )['arguments'], 'page_id' ),
		'Partial search retains native arguments' );

	$services->catalogFailure = true;
	$services->resetCache();
	$services->native = [ $arg ];
	$r = $find( 'nucl' );
	same( 'partial', $r['status'], 'Catalogue failure reported' );
	same( [ 2 ], array_column( $r['arguments'], 'page_id' ), 'Native survives catalogue failure' );
	echo "OK: native search completion ranking, cache, aliases, permissions, bounds and fallbacks\n";
	// Full search must not let an OR fallback manufacture unrelated results.
	$hit = static fn ( int $id, string $title ) => [ 'page_id' => $id, 'title' => $title ];
	$exact = $hit( 21, 'Énergie nucléaire' );
	$phrase = $hit( 22, 'Faut-il utiliser l’énergie nucléaire ?' );
	$content = $hit( 23, 'La transition énergétique' );
	$loose = $hit( 24, 'Les armes nucléaires' );
	same( [ $exact, $phrase, $content ], NativeSearchRanking::rank( 'energie nucleaire', 'fr',
		[ $content, $phrase ], [ $exact, $loose, $phrase ], 5 ), 'Title evidence, native content retained, loose OR discarded' );
	same( [], NativeSearchRanking::rank( 'qzxvbn introuvable', 'fr', [], [ $loose ], 5 ), 'No manufactured group' );
	same( '("energie" OR "nucleaire")', NativeSearchRanking::relaxedTerm( 'L’énergie nucléaire', 'fr' ), 'Literal bounded relaxation' );
	same( null, NativeSearchRanking::relaxedTerm( 'nucléaire', 'fr' ), 'No pointless single-word OR search' );
	foreach ( [ 'incategory:Débats', 'a OR b', 'énergie -nucléaire', '"énergie nucléaire"' ] as $q ) {
		same( false, NativeSearchRanking::supports( $q ), 'Advanced query remains native' );
	}

	$term = 'énergie nucléaire';
	$relax = '("energie" OR "nucleaire")';
	$services->textResults = [
		$term . ' incategory:"Débats"' => [ $private, $wrong, $arg ],
		$relax . ' incategory:"Débats"' => [ $debate, $private, $wrong ],
		$term . ' incategory:"Arguments"' => [ $arg, $hidden, $debate, $arg ],
		$relax . ' incategory:"Arguments"' => [ $denied, $arg ],
	];
	$result = GroupedSearch::find( $context, $term );
	same( 'ok', $result['status'], 'Both filtered paths completed' );
	same( [ 1 ], array_column( $result['debates'], 'page_id' ), 'Filtered debates verified independently' );
	same( [ 2 ], array_column( $result['arguments'], 'page_id' ), 'Filtered arguments verified independently' );
	same( 4, count( $services->textCalls ), 'Maximum four bounded searches' );
	$services->textCalls = [];
	$result = GroupedSearch::find( $context, $term, 1 );
	same( 3, count( $services->textCalls ), 'Do not relax a full native group' );
	unset( $services->textResults[$term . ' incategory:"Arguments"'] );
	$result = GroupedSearch::find( $context, $term );
	same( 'partial', $result['status'], 'Unavailable native path reported' );
	same( [ 1 ], array_column( $result['debates'], 'page_id' ), 'Other group survives failure' );
	$before = count( $services->textCalls );
	same( 'unsupported', GroupedSearch::find( $context, 'intitle:nucléaire' )['status'], 'No interception of advanced query' );
	same( $before, count( $services->textCalls ), 'No calls for unsupported query' );

	// Hybrid debate ranking: exact titles, corroboration, original ranks, lexical fallback.
	$entry = static fn ( int $id, string $title ) => [ 'page_id' => $id, 'title' => $title, 'url' => '/wiki/' . $id ];
	$semanticEntry = static fn ( array $item, float $score, int $rank ) => $item + [ 'score' => $score, 'rank' => $rank ];
	$modes = NativeSearchRanking::DEBATE_MODES;
	$target = $entry( 31, 'L’intelligence artificielle va-t-elle révolutionner la société ?' );
	$nativeContent = $entry( 32, 'Le travail est-il nécessaire ?' );
	$sem = array_fill_keys( $modes, [ $semanticEntry( $target, 0.90, 1 ) ] );
	same( [ $target, $nativeContent ], NativeSearchRanking::rankDebates( 'Les robots vont-ils supprimer des emplois ?', 'fr',
		[ $nativeContent ], [], $sem, 5 ), 'Corroborated reformulation plus native content' );
	$sem['passage-metadata'] = [];
	same( [ $nativeContent ], NativeSearchRanking::rankDebates( 'Les robots vont-ils supprimer des emplois ?', 'fr',
		[ $nativeContent ], [], $sem, 5 ), 'Two title representations alone insufficient' );
	$sem = array_fill_keys( $modes, [ $semanticEntry( $target, 0.80, 1 ) ] );
	same( [], NativeSearchRanking::rankDebates( 'qzxvbn introuvable', 'fr', [], [], $sem, 5 ), 'Low semantic scores do not force results' );
	$sem = array_fill_keys( $modes, [ $semanticEntry( $target, 0.96, 6 ) ] );
	same( [], NativeSearchRanking::rankDebates( 'Les robots vont-ils supprimer des emplois ?', 'fr', [], [], $sem, 5 ), 'Rejected candidates must not promote semantic ranks' );
	$sem = array_fill_keys( $modes, [ $semanticEntry( $target, 0.86, 1 ) ] );
	$strongTitle = $entry( 33, 'Des robots vont-ils supprimer des emplois ?' );
	same( [ $strongTitle, $target ], NativeSearchRanking::rankDebates( 'robots supprimer emplois', 'fr',
		[ $strongTitle ], [], $sem, 5 ), 'Complete title evidence beats semantic consensus' );
	$typo = $entry( 34, 'Immigration et frontières' );
	same( [ $typo ], NativeSearchRanking::rankDebates( 'immigraton', 'fr', [], [],
		[ 'query-title' => [ $semanticEntry( $typo, 0.80, 8 ) ] ], 5 ), 'Bounded single-edit title evidence' );
	// Calibration variants change only the admission/ranking of debate candidates.
	$variantQuery = 'Les robots vont-ils supprimer des emplois ?';
	$variantSecond = $entry( 35, 'Le progrès technique est-il souhaitable ?' );
	$variantThird = $entry( 36, 'La société industrielle est-elle viable ?' );
	$variantSem = [
		'query-title' => [ $semanticEntry( $target, 0.94, 1 ), $semanticEntry( $variantSecond, 0.93, 2 ),
			$semanticEntry( $variantThird, 0.92, 3 ) ],
		'passage-title' => [ $semanticEntry( $target, 0.94, 1 ), $semanticEntry( $variantThird, 0.93, 2 ),
			$semanticEntry( $variantSecond, 0.92, 3 ) ],
		'passage-metadata' => [ $semanticEntry( $target, 0.94, 1 ), $semanticEntry( $variantSecond, 0.93, 2 ),
			$semanticEntry( $variantThird, 0.92, 3 ) ],
	];
	$variantRank = static fn ( string $mode ) => NativeSearchRanking::rankDebates(
		$variantQuery, 'fr', [ $nativeContent ], [ $variantSecond ], $variantSem, 5, $mode );
	same( NativeSearchRanking::rankDebates( $variantQuery, 'fr', [ $nativeContent ], [ $variantSecond ], $variantSem, 5 ),
		$variantRank( 'reference' ), 'Explicit reference preserves existing caller default' );
	same( 4, count( $variantRank( 'reference' ) ), 'All three consensus candidates and native result admitted' );
	same( [ $target, $nativeContent ], $variantRank( 'cap-1' ), 'Cap also applies to unsupported relaxed OR candidates' );
	same( 3, count( $variantRank( 'cap-2' ) ), 'Two consensus-only candidates plus native result' );
	same( [ $target, $nativeContent ], $variantRank( 'strict-consensus' ), 'Only top-three agreement including rank one' );
	foreach ( [ 'fr' => [ 0.86, 0.83, 0.83 ], 'en' => [ 0.84, 0.82, 0.82 ] ] as $lang => $scores ) {
		$variantThresholds = [];
		foreach ( $modes as $i => $mode ) {
			$variantThresholds[$mode] = [ $semanticEntry( $target, $scores[$i], 1 ) ];
		}
		$thresholdQuery = $lang === 'fr' ? $variantQuery : 'Will robots eliminate jobs?';
		same( [ $target ], NativeSearchRanking::rankDebates( $thresholdQuery, $lang, [], [], $variantThresholds, 5,
			'floors-01' ), 'Inclusive raised floors for ' . $lang );
		same( [], NativeSearchRanking::rankDebates( $thresholdQuery, $lang, [], [], $variantThresholds, 5,
			'floors-02' ), 'Higher floor rejects insufficient consensus for ' . $lang );
	}
	foreach ( NativeSearchRanking::DEBATE_VARIANTS as $mode ) {
		same( [ $typo ], NativeSearchRanking::rankDebates( 'immigraton', 'fr', [], [],
			[ 'query-title' => [ $semanticEntry( $typo, 0.80, 8 ) ] ], 5, $mode ),
			'All variants preserve direct typo evidence: ' . $mode );
		same( [ $nativeContent ], NativeSearchRanking::rankDebates( $variantQuery, 'fr', [ $nativeContent ],
			[], [], 5, $mode ), 'All variants keep lexical fallback: ' . $mode );
	}
	// Final selection: require native and first-ranked metadata evidence for
	// the anchor, and preserve every independently supported secondary item.
	$focusAnchor = $entry( 9201, 'Faut-il légaliser l’euthanasie ?' );
	$focusWeak = $entry( 9202, 'Un débat sans rapport' );
	$focusLiteral = $entry( 9203, 'Les euthanasies sont-elles réglementées ?' );
	$focusRelated = $entry( 9204, 'Pour ou contre le suicide assisté ?' );
	$focusOther = $entry( 9205, 'Un autre débat sémantique' );
	$focusSelected = [ $focusAnchor, $focusWeak, $focusLiteral, $focusRelated, $focusOther ];
	$focusNative = [ $focusWeak, $focusAnchor, $focusLiteral, $focusRelated ];
	$focusSemantic = [
		'query-title' => [ $semanticEntry( $focusAnchor, 0.89, 1 ), $semanticEntry( $focusRelated, 0.70, 9 ) ],
		'passage-title' => [ $semanticEntry( $focusAnchor, 0.86, 1 ) ],
		'passage-metadata' => [ $semanticEntry( $focusAnchor, 0.82, 1 ) ],
	];
	$focus = static fn ( string $q, string $lang, array $native, array $semantic ) =>
		NativeSearchRanking::focusDebates( $q, $lang, $focusSelected, $native, $semantic );
	same( [ $focusAnchor, $focusLiteral, $focusRelated, $focusOther ],
		$focus( 'eutha', 'fr', $focusNative, $focusSemantic ),
		'Only native padding without literal prefix or any semantic membership is removed; order preserved' );
	same( $focusSelected, $focus( 'eutha', 'fr', [ $focusWeak ], $focusSemantic ),
		'No filtering when the first debate is semantic-only' );
	foreach ( [ 'eut', 'eutha?', 'Faut-il légaliser l’euthanasie ?', 'intitle:eutha' ] as $q ) {
		same( $focusSelected, $focus( $q, 'fr', $focusNative, $focusSemantic ), 'Preserve complex or short queries: ' . $q );
	}
	foreach ( [ [], [ $semanticEntry( $focusAnchor, 0.819, 1 ) ], [ $semanticEntry( $focusAnchor, 0.90, 2 ) ] ] as $metadata ) {
		same( $focusSelected, $focus( 'eutha', 'fr', $focusNative,
			array_replace( $focusSemantic, [ 'passage-metadata' => $metadata ] ) ), 'Missing or weak anchor leaves selection unchanged' );
	}
	same( $focusSelected, $focus( 'eutha', 'fr', $focusNative,
		array_replace( $focusSemantic, [ 'query-title' => [] ] ) ), 'Missing representation leaves selection unchanged' );
	same( [ $focusAnchor, $focusLiteral, $focusRelated, $focusOther ],
		$focus( 'eutha', 'en', $focusNative,
			array_replace( $focusSemantic, [ 'passage-metadata' => [ $semanticEntry( $focusAnchor, 0.81, 1 ) ] ] ) ),
		'English metadata floor is inclusive' );

	foreach ( [ 'ONU', '2026', 'le', 'intitle:nucléaire' ] as $q ) {
		same( false, NativeSearchRanking::shouldUseSemantic( $q, 'fr', [], [] ), 'Short or unsupported queries skip inference' );
	}
	same( false, NativeSearchRanking::shouldUseSemantic( $target['title'], 'fr', [ $target ], [] ), 'Exact title skips inference' );
	$client = new SemanticSearchClient();
	$q = 'Les robots remplacent les salariés';
	$rterm = NativeSearchRanking::relaxedTerm( $q, 'fr' );
	$semanticPage = $add( 11, 'L’intelligence artificielle va-t-elle révolutionner la société ?', '{{Débat}}' );
	$services->textResults = [
		$q . ' incategory:"Débats"' => [],
		$rterm . ' incategory:"Débats"' => [],
		$q . ' incategory:"Arguments"' => [ $arg ],
		$rterm . ' incategory:"Arguments"' => [],
	];
	$base = GroupedSearch::find( $context, $q );
	$r = GroupedSearch::find( $context, $q, 5, $client );
	same( 'busy', $r['semantic_status'], 'Busy service is a lexical fallback, not partial search' );
	same( $base['debates'], $r['debates'], 'Lexical debates unchanged on busy' );
	same( $base['arguments'], $r['arguments'], 'Arguments unchanged on busy' );
	same( 'ok', $r['status'], 'Successful lexical search remains successful' );
	$raw = static fn ( int $id, Title $title, int $revision ) => [ 'page_id' => $id, 'title' => $title->getText(),
		'revision_id' => $revision, 'score' => 0.94 ];
	// Wrong type, hidden/private page, stale revision, wrong ID, and a valid new debate.
	$rows = [ $raw( 11, $semanticPage, 111 ), $raw( 2, $arg, 102 ), $raw( 4, $private, 104 ),
		$raw( 3, $hidden, 103 ), $raw( 1, $debate, 999 ), $raw( 99, $staleTarget, 109 ),
		$raw( 7, $alias, 107 ), $raw( 5, $denied, 105 ) ];
	$client->response = [ 'status' => 'ok', 'results' => array_fill_keys( $modes, $rows ) ];
	$debateAudit = null;
	$r = GroupedSearch::find( $context, $q, 5, $client, false, true, null, false,
		static function ( array $evidence ) use ( &$debateAudit ): void { $debateAudit = $evidence; } );
	same( 'ok', $debateAudit['status'], 'Debate audit records semantic success' );
	same( true, $debateAudit['lexical_complete'], 'Debate audit records complete lexical retrieval' );
	same( 24, $debateAudit['semantic_received'], 'Debate audit counts received rows' );
	foreach ( $modes as $mode ) {
		same( [ 11 ], array_column( $debateAudit['semantic'][$mode], 'page_id' ),
			'Audit exposes only permission- and revision-verified candidates' );
		same( [ 1 ], array_column( $debateAudit['semantic'][$mode], 'rank' ), 'Audit preserves original semantic ranks' );
		same( [ 0.94 ], array_column( $debateAudit['semantic'][$mode], 'score' ), 'Audit preserves semantic scores' );
	}
	same( $r['debates'], NativeSearchRanking::rankDebates( $q, 'fr', $debateAudit['native'],
		$debateAudit['relaxed'], $debateAudit['semantic'], 5, 'reference' ), 'Reference replay matches actual output' );
	same( [ 11 ], array_column( $r['debates'], 'page_id' ), 'Only current verified debate can be added' );
	same( [ 'page_id', 'title', 'url' ], array_keys( $r['debates'][0] ), 'No internal scores or revisions leak to presentation' );
	same( $base['arguments'], $r['arguments'], 'Semantic debates cannot change argument ranking' );
	same( [ [ 'fr', $q, 10 ], [ 'fr', $q, 10 ] ], $client->calls, 'One bounded daemon request per eligible search' );
	$exactQuery = $semanticPage->getText();
	$services->textResults[ $exactQuery . ' incategory:"Débats"' ] = [ $semanticPage ];
	$services->textResults[ $exactQuery . ' incategory:"Arguments"' ] = [];
	$exactRelax = NativeSearchRanking::relaxedTerm( $exactQuery, 'fr' );
	$services->textResults[ $exactRelax . ' incategory:"Débats"' ] = [];
	$services->textResults[ $exactRelax . ' incategory:"Arguments"' ] = [];
	$r = GroupedSearch::find( $context, $exactQuery, 5, $client );
	same( 'skipped', $r['semantic_status'], 'Known exact debate bypasses daemon' );
	same( 2, count( $client->calls ), 'No semantic call for exact title' );
	echo "OK: hybrid debate fusion, revision verification, lexical fallback and exact-title bypass\n";

	// General argument ranking has different admission criteria from duplicate detection.
	$unconfirmed = [ $entry( 51, 'L’automatisation transforme les professions' ),
		$entry( 52, 'Les machines prennent la place des humains' ), $entry( 53, 'Une autre reformulation' ) ];
	$semanticArgs = array_map( static fn ( $item, $i ) => $semanticEntry( $item, 0.94, $i + 1 ),
		$unconfirmed, [ 0, 1, 2 ] );
	$rankedArgs = NativeSearchRanking::rankArguments( 'Les robots remplacent les salariés', 'fr',
		[ $nativeContent ], [], $semanticArgs, [], 5 );
	same( [ 32, 51, 52 ], array_column( $rankedArgs, 'page_id' ), 'Native hit retained and at most two unconfirmed additions' );
	same( [], NativeSearchRanking::rankArguments( 'qzxvbn introuvable', 'fr', [], [],
		[ $semanticEntry( $unconfirmed[0], 0.845, 1 ) ], [ 51 => true ], 5 ), 'Weak negative result cannot enter via parent bonus' );
	same( [], NativeSearchRanking::rankArguments( 'qzxvbn nonexistent', 'en', [], [],
		[ $semanticEntry( $unconfirmed[0], 0.855, 1 ) ], [], 5 ), 'English negative control below standalone floor' );
	same( [], NativeSearchRanking::rankArguments( 'Platon', 'fr', [], [], $semanticArgs, [], 5 ),
		'One-word query cannot introduce uncorroborated semantic results' );
	same( [ 51 ], array_column( NativeSearchRanking::rankArguments( 'Les robots remplacent les salariés', 'fr',
		[], [ $unconfirmed[0] ], [ $semanticEntry( $unconfirmed[0], 0.87, 5 ) ], [], 5 ), 'page_id' ),
		'Moderate similarity admitted only with lexical corroboration' );
	same( [], NativeSearchRanking::rankArguments( 'Les robots remplacent les salariés', 'fr', [], [],
		[ $semanticEntry( $unconfirmed[0], 0.87, 5 ) ], [], 5 ), 'Moderate standalone similarity excluded' );

	$linked = $add( 12, 'Le système fonctionne', '{{Argument}}' );
	$unlinked = $add( 13, 'Une autre approche', '{{Argument}}' );
	$extraArg = $add( 14, 'Les machines remplacent les travailleurs', '{{Argument}}' );
	\MediaWiki\Extension\Wikidebates\AutoParentLink::$directTargets = [
		'{{Débat|sujet=Nucléaire}}' => [ 'Argument pour' => [ $linked->getText() ], 'Argument contre' => [],
			'Objection' => [ $unlinked->getText() ] ]
	];
	$q = 'énergie nucléaire';
	$rterm = NativeSearchRanking::relaxedTerm( $q, 'fr' );
	$services->textResults = [
		$q . ' incategory:"Débats"' => [ $debate ],
		$rterm . ' incategory:"Débats"' => [],
		$q . ' incategory:"Arguments"' => [ $unlinked, $linked ],
		$rterm . ' incategory:"Arguments"' => [],
	];
	$client->calls = [];
	$argRow = static fn ( int $id, Title $title, float $score ) => [
		'page_id' => $id, 'title' => $title->getText(), 'score' => $score ];
	$argRows = [ $argRow( 12, $linked, 0.80 ), $argRow( 13, $unlinked, 0.80 ),
		$argRow( 1, $debate, 0.99 ), $argRow( 3, $hidden, 0.99 ), $argRow( 5, $denied, 0.99 ),
		$argRow( 999, $extraArg, 0.99 ), $argRow( 4, $private, 0.99 ), $argRow( 7, $alias, 0.99 ) ];
	$client->argumentResponse = [ 'status' => 'ok', 'candidates' => $argRows ];
	$lexicalOnly = GroupedSearch::find( $context, $q );
	same( [ 13, 12 ], array_column( $lexicalOnly['arguments'], 'page_id' ), 'Original native order' );
	$r = GroupedSearch::find( $context, $q, 5, $client, true, false );
	same( [ 12, 13 ], array_column( $r['arguments'], 'page_id' ), 'Verified direct debate relation breaks close ranking; invalid candidates excluded' );
	same( 'disabled', $r['semantic_status'], 'Independent argument opt-in' );
	same( 'ok', $r['argument_semantic_status'], 'Argument service success' );
	same( [ [ 'arguments', 'fr', $q, 20 ] ], $client->calls, 'Argument-only search uses existing protocol once' );
	same( [ 'page_id', 'title', 'url' ], array_keys( $r['arguments'][0] ), 'No scores or internal parent signal exposed' );
	// Private observer shares the candidate pool and does not change public results or inference.
	$observed = [];
	$client->calls = [];
	$observer = static function ( array $data ) use ( &$observed ): void {
		$observed[] = $data;
	};
	$audited = GroupedSearch::find( $context, $q, 5, $client, true, false, $observer );
	same( $r, $audited, 'Audit does not change public result' );
	same( 1, count( $client->calls ), 'Audit uses the same inference' );
	same( 1, count( $observed ), 'Exactly one observation' );
	same( [ 12, 13 ], array_column( $observed[0]['semantic'], 'page_id' ), 'Only verified socket candidates are recorded' );
	same( [ 1, 2 ], array_column( $observed[0]['semantic'], 'rank' ), 'Original semantic ranks retained' );
	same( count( $argRows ), $observed[0]['semantic_received'], 'Raw candidate count only' );
	same( [ 12 ], $observed[0]['parent_ids'], 'Direct parent evidence recorded' );
	same( [ 13, 12 ], array_column( $observed[0]['without_parent'], 'page_id' ), 'Ablation isolates the parent bonus' );
	same( $lexicalOnly['arguments'], $observed[0]['lexical'], 'Lexical baseline uses same pool' );
	$client->argumentResponse = [ 'status' => 'busy', 'candidates' => [] ];
	$busyAudit = GroupedSearch::find( $context, $q, 5, $client, true, false, $observer );
	same( $lexicalOnly['arguments'], $busyAudit['arguments'], 'Busy audited call remains lexical' );
	same( 'busy', $observed[1]['status'], 'Unavailable semantic evidence is not treated as an empty successful list' );
	same( false, isset( $observed[1]['semantic'] ), 'No fabricated semantic evidence on busy' );
	same( false, isset( $observed[1]['without_parent'] ), 'No fabricated ablation on busy' );
	$client->nativeResponse = [ 'status' => 'ok', 'candidates' => $argRows, 'debate_status' => 'unavailable', 'results' => [] ];
	$client->calls = [];
	$r = GroupedSearch::find( $context, $q, 5, $client, true, true );
	same( [ [ 'native', 'fr', $q, 20 ] ], $client->calls, 'Combined search uses exactly one call' );
	same( [ 12, 13 ], array_column( $r['arguments'], 'page_id' ), 'Arguments enriched without debate snapshot' );
	same( $lexicalOnly['debates'], $r['debates'], 'Missing debate snapshot preserves lexical debates' );
	$client->nativeResponse = [ 'status' => 'busy', 'candidates' => [], 'debate_status' => 'busy', 'results' => [] ];
	$r = GroupedSearch::find( $context, $q, 5, $client, true, true );
	same( $lexicalOnly['arguments'], $r['arguments'], 'Busy combined request preserves lexical arguments' );
	same( $lexicalOnly['debates'], $r['debates'], 'Busy combined request preserves lexical debates' );
	same( 2, count( $client->calls ), 'No retry on combined failure' );
	echo "OK: hybrid argument ranking, direct parents, bounded combined inference and isolation\n";

	// V2 is a CLI experiment. Preserve V1/default behaviour and bounded sources.
	$auto = $entry( 61, 'Automation is causing unemployment to surge' );
	$unrelated = $entry( 62, 'An unrelated native content hit' );
	$q2 = 'Will robots take our jobs?';
	same( [ 61, 62 ], array_column( NativeSearchRanking::rankArgumentsV2( $q2, 'en', [ $unrelated ], [ $auto ],
		[ $semanticEntry( $auto, 0.844, 2 ) ], [], 5 ), 'page_id' ), 'Moderate EN similarity corroborated by relaxed retrieval' );
	same( [], NativeSearchRanking::rankArgumentsV2( 'qzxvbn nonexistent', 'en', [], [],
		[ $semanticEntry( $auto, 0.855, 1 ) ], [], 5 ), 'No lower standalone semantic floor' );
	same( [ 61 ], array_column( NativeSearchRanking::rankArgumentsV2( 'automatio', 'en', [], [],
		[], [ $auto, $unrelated ], 5 ), 'page_id' ), 'Strict prefix rescue without daemon' );
	$typoHit = $entry( 63, 'Immigration et frontières' );
	same( [ 63 ], array_column( NativeSearchRanking::rankArgumentsV2( 'immigraton', 'fr', [], [],
		[], [ $typoHit, $unrelated ], 5 ), 'page_id' ), 'Single completed-word typo rescue' );
	same( [], NativeSearchRanking::rankArgumentsV2( 'x immigration', 'fr', [], [], [], [ $unrelated ], 5 ),
		'Unrelated completion candidate never admitted' );
	same( [], NativeSearchRanking::rankArgumentsV2( 'immigraton frontieres', 'fr', [], [],
		[], [ $entry( 64, 'Immigration et frontierez' ) ], 5 ), 'Two typos do not create title evidence' );
	same( [ 51, 52, 32 ], array_column( NativeSearchRanking::rankArgumentsV2( 'Les robots remplacent les salariés', 'fr',
		[ $nativeContent ], [], $semanticArgs, [], 5 ), 'page_id' ), 'Strong semantic before weak native, two standalone additions' );
	same( [ $nativeContent ], NativeSearchRanking::rankArgumentsV2( 'Les robots remplacent les salariés', 'fr',
		[ $nativeContent ], [], [], [], 5 ), 'No extra evidence leaves original lexical ranking' );
	foreach ( [ 'ONU', '2026', 'Will robots take our jobs?', 'intitle:nucléaire' ] as $term ) {
		same( false, NativeSearchRanking::supportsArgumentCompletion( $term ), 'Bounded simple completion queries only' );
	}
	same( true, NativeSearchRanking::supportsArgumentCompletion( 'libre ar' ), 'Multiword final prefix eligible' );
	$completionArg = $add( 15, 'Le nucléaire est une énergie d’avenir', '{{Argument}}' );
	$services->native = [ $hidden, $private, $denied, $debate, $completionArg, $completionArg, $unlinked ];
	$services->textResults = [ 'nucl incategory:"Débats"' => [], 'nucl incategory:"Arguments"' => [] ];
	$before = $services->searches;
	$client->calls = [];
	$client->argumentResponse = [ 'status' => 'busy', 'candidates' => [] ];
	$original = GroupedSearch::find( $context, 'nucl', 5, $client, true, false );
	same( [], $original['arguments'], 'Default ranking unchanged' );
	same( $before, $services->searches, 'No additional completion in V1' );
	$experimental = GroupedSearch::find( $context, 'nucl', 5, $client, true, false, null, true );
	same( [ 15 ], array_column( $experimental['arguments'], 'page_id' ), 'Only verified strict argument completion; works on busy socket' );
	same( 'busy', $experimental['argument_semantic_status'], 'Original service status retained' );
	same( $original['debates'], $experimental['debates'], 'Experiment does not change debate group' );
	same( $before + 1, $services->searches, 'Exactly one extra native completion call' );
	same( 2, count( $client->calls ), 'No extra model inference' );
	$services->nativeFailure = true;
	$experimental = GroupedSearch::find( $context, 'nucl', 5, $client, true, false, null, true );
	same( $original, $experimental, 'Optional completion failure preserves lexical fallback' );
	$services->nativeFailure = false;
	echo "OK: experimental argument ranking, strict completion, conditional semantic floors and fallbacks\n";

	// Profiling must preserve the real V2 result, verification and source call counts.
	$q = 'énergie nucléaire';
	$rterm = NativeSearchRanking::relaxedTerm( $q, 'fr' );
	$services->textResults = [
		$q . ' incategory:"Débats"' => [ $debate ],
		$rterm . ' incategory:"Débats"' => [],
		$q . ' incategory:"Arguments"' => [ $unlinked, $linked ],
		$rterm . ' incategory:"Arguments"' => [],
	];
	$client->nativeResponse = [ 'status' => 'ok', 'candidates' => $argRows, 'debate_status' => 'ok',
		'results' => array_fill_keys( $modes, $rows ) ];
	$services->textCalls = [];
	$client->calls = [];
	$plain = GroupedSearch::find( $context, $q, 5, $client, true, true, null, true );
	$plainTextCalls = $services->textCalls;
	$plainSocketCalls = $client->calls;
	$services->textCalls = [];
	$client->calls = [];
	$profile = new \MediaWiki\Extension\Wikidebates\Search\SearchProfile();
	$profiled = GroupedSearch::find( $context, $q, 5, $client, true, true, null, true, null, $profile );
	same( $plain, $profiled, 'Profiling does not change public V2 results or statuses' );
	same( $plainTextCalls, $services->textCalls, 'Profiling does not add text searches' );
	same( $plainSocketCalls, $client->calls, 'Profiling does not add socket calls' );
	$measured = $profile->snapshot();
	$stages = $measured['stages'];
	$counters = $measured['counters'];
	same( count( $plainTextCalls ), $stages['cirrus.text']['calls'], 'Count text retrievals' );
	same( 2, $stages['rank.lexical']['calls'], 'Measure both lexical ranks' );
	same( 1, $stages['semantic.socket']['calls'], 'Measure one combined socket request' );
	same( 24, $counters['semantic.debates.received'], 'Count raw semantic debate rows, not unique pages' );
	same( 3, $counters['semantic.debates.verified'], 'Count verified debate rows in all three modes' );
	same( 2, $counters['semantic.arguments.verified'], 'Count only verified semantic arguments' );
	same( $counters['page.cache_miss'], $counters['page.checked_unique'], 'Count distinct checked titles' );
	same( $counters['page.cache_miss'] + $counters['page.cache_hit'], $stages['page.read']['calls'],
		'Distinguish repeated reads from actual verification' );
	same( 1, $stages['rank.arguments_v2']['calls'], 'Measure the selected argument ranking' );
	foreach ( $stages as $stage ) {
		check( $stage['ms'] >= 0, 'Nonnegative monotonic stage duration' );
	}
	// All experimental classification modes preserve the verified result and source calls.
	foreach ( [ 'reference', 'fast', 'fast-memo' ] as $mode ) {
		$services->textCalls = [];
		$client->calls = [];
		$profile = new \MediaWiki\Extension\Wikidebates\Search\SearchProfile();
		$optimized = GroupedSearch::find( $context, $q, 5, $client, true, true, null, true, null, $profile, $mode );
		same( $plain, $optimized, 'Classification variant preserves grouped results and statuses: ' . $mode );
		same( $plainTextCalls, $services->textCalls, 'Classification variant preserves lexical calls' );
		same( $plainSocketCalls, $client->calls, 'Classification variant preserves semantic calls' );
		$optimizedCounters = $profile->snapshot()['counters'];
		$optimizedStages = $profile->snapshot()['stages'];
		foreach ( $counters as $name => $value ) {
			if ( !str_starts_with( $name, 'page.classification_' ) ) {
				same( $value, $optimizedCounters[$name] ?? null, 'Unchanged verified counts: ' . $name );
			}
		}
		same( $stages['page.classify']['calls'], $optimizedStages['page.classify']['calls'], 'Same classification requests' );
		$cacheHits = $optimizedCounters['page.classification_cache_hit'] ?? 0;
		same( $optimizedStages['page.classify']['calls'], $optimizedCounters['page.classification_executed'] + $cacheHits,
			'Count actual parses separately from classification cache hits' );
		check( $mode === 'fast-memo' ? $cacheHits > 0 : $cacheHits === 0, 'Only memoized mode reuses classification' );
	}

	// Source replay receives exactly the already verified V2 evidence.
	$services->textCalls = [];
	$client->calls = [];
	$profile = new \MediaWiki\Extension\Wikidebates\Search\SearchProfile();
	$sources = null;
	$audited = GroupedSearch::find( $context, $q, 5, $client, true, true, null, true, null, $profile,
		'fast-memo', static function ( array $data ) use ( &$sources ) { $sources = $data; } );
	same( $plain, $audited, 'Source observer leaves search result unchanged' );
	same( $plainTextCalls, $services->textCalls, 'Source observer adds no lexical calls' );
	same( $plainSocketCalls, $client->calls, 'Source observer adds no semantic calls' );
	same( [ 'debates', 'arguments' ], array_keys( $sources ), 'Both source groups captured' );
	same( 2, count( $sources['arguments']['semantic'] ), 'Only verified semantic argument rows' );
	same( 3, array_sum( array_map( 'count', $sources['debates']['semantic'] ) ), 'Only verified semantic debate rows' );
	$study = \MediaWiki\Extension\Wikidebates\Search\SearchRelaxationStudy::class;
	$replayStages = $profile->snapshot()['stages'];
	$replayed = $study::replay( $q, 'fr', $sources, $replayStages, 'reference' );
	same( $plain['debates'], $replayed['debates'], 'Reference replay reproduces debate ranking' );
	same( $plain['arguments'], $replayed['arguments'], 'Reference replay reproduces V2 argument ranking' );
	foreach ( $study::MODES as $mode ) {
		$replayed = $study::replay( $q, 'fr', $sources, $replayStages, $mode );
		same( true, $replayed['comparable'], 'Empty relaxed sources do not change eligibility' );
		same( $plain['debates'], $replayed['debates'], 'Empty relaxed source contributes no debate evidence' );
		same( $plain['arguments'], $replayed['arguments'], 'Empty relaxed source contributes no argument evidence' );
	}

	// Omitting an exact title changes whether E5 is needed: do not fake a replay.
	$replayQuery = 'énergie nucléaire';
	$replaySources = [
		'debates' => [
			'native' => [], 'relaxed' => [ $entry( 81, $replayQuery ) ], 'complete' => true,
			'semantic' => [], 'semantic_status' => 'skipped',
		],
		'arguments' => [
			'native' => [], 'relaxed' => [], 'complete' => true, 'semantic' => [],
			'semantic_status' => 'ok', 'completion' => [],
		],
	];
	$syntheticStages = [ 'lexical.debates.relaxed' => [ 'calls' => 1, 'ms' => 12.5 ] ];
	$replayed = $study::replay( $replayQuery, 'fr', $replaySources, $syntheticStages, 'no-relaxed-debates' );
	same( false, $replayed['comparable'], 'Removed exact title requires fresh semantic evidence' );
	same( [ 'debates' ], $replayed['changed_eligibility'], 'Report group with changed eligibility' );
	same( [], $study::replay( $replayQuery, 'fr', $replaySources, $syntheticStages, 'empty-native' )['omitted_groups'],
		'Keep relaxation if no native result in empty-native policy' );
	$replaySources['debates']['relaxed'] = [ $entry( 82, 'Faut-il utiliser énergie nucléaire ?' ) ];
	$replaySources['debates']['semantic_status'] = 'ok';
	$replayed = $study::replay( $replayQuery, 'fr', $replaySources, $syntheticStages, 'reference' );
	same( [ 82 ], array_column( $replayed['debates'], 'page_id' ), 'Relaxed title evidence is admitted by reference' );
	$replayed = $study::replay( $replayQuery, 'fr', $replaySources, $syntheticStages, 'no-relaxed' );
	same( [], $replayed['debates'], 'Replay detects lost results rather than assuming equivalence' );
	same( 12.5, $replayed['gross_removed_ms'], 'Count measured omitted stage exactly once' );
	$replaySources['debates']['native'] = [ $entry( 83, 'Un autre débat' ) ];
	$replayed = $study::replay( $replayQuery, 'fr', $replaySources, $syntheticStages, 'empty-native' );
	same( [ 'debates' ], $replayed['omitted_groups'], 'Skip relaxation only when a verified native hit exists' );
	same( [ 83 ], array_column( $replayed['debates'], 'page_id' ), 'Retain native result after omitting relaxation' );
	echo "OK: verified source replay, semantic eligibility, exact-title guard and relaxed evidence loss\n";

	// Memoization includes negative classifications and is isolated by revision and request.
	$config = [ 'debateTemplate' => 'Débat', 'argumentTemplate' => 'Argument' ];
	$profile = new \MediaWiki\Extension\Wikidebates\Search\SearchProfile();
	$classifier = new \MediaWiki\Extension\Wikidebates\Search\SearchPageClassifier( 'fast-memo', $config, $profile );
	$record = [ 'id' => 999, 'revision' => 1, 'content' => new WikitextContent( '{{Autre}}' ) ];
	same( null, $classifier->classify( $record ), 'Wrong template remains excluded' );
	same( null, $classifier->classify( $record ), 'Negative result cached' );
	$record['revision'] = 2;
	$record['content'] = new WikitextContent( '{{Argument}}' );
	same( 'arguments', $classifier->classify( $record ), 'New revision classified independently' );
	$record['revision'] = 3;
	$record['content'] = new WikitextContent( '{{Débat|x=<nowiki>}}' );
	same( null, $classifier->classify( $record ), 'Malformed model remains excluded' );
	$record['revision'] = 4;
	$record['content'] = new WikitextContent( '{{Argument}}', $debate );
	same( null, $classifier->classify( $record ), 'Redirect remains excluded' );
	same( 1, $profile->snapshot()['counters']['page.classification_cache_hit'], 'Only repeated identical revision hits' );
	$nextProfile = new \MediaWiki\Extension\Wikidebates\Search\SearchProfile();
	$nextClassifier = new \MediaWiki\Extension\Wikidebates\Search\SearchPageClassifier( 'fast-memo', $config, $nextProfile );
	same( null, $nextClassifier->classify( $record ), 'New request still verifies classification' );
	same( 0, $nextProfile->snapshot()['counters']['page.classification_cache_hit'] ?? 0, 'No cross-request reuse' );
	echo "OK: grouped classification variants, revision isolation, negative memoization and redirects\n";

	$client->nativeResponse = [ 'status' => 'busy', 'candidates' => [], 'debate_status' => 'busy', 'results' => [] ];
	$plain = GroupedSearch::find( $context, $q, 5, $client, true, true, null, true );
	$profile = new \MediaWiki\Extension\Wikidebates\Search\SearchProfile();
	same( $plain, GroupedSearch::find( $context, $q, 5, $client, true, true, null, true, null, $profile ),
		'Busy fallback unchanged with profiling' );
	$stages = $profile->snapshot()['stages'];
	check( isset( $stages['semantic.socket'] ) && !isset( $stages['semantic.verify_debates'] ) &&
		!isset( $stages['semantic.verify_arguments'] ), 'Do not invent semantic verification on busy' );
	echo "OK: grouped V2 profiling, source counts, cache accounting and busy fallback\n";

	// Deferred debate relaxation is V2-only and never removes argument OR retrieval.
	$runPolicy = static function ( string $policy, ?SemanticSearchClient $active, bool $debatesEnabled = true )
		use ( $context, $services, $client, $q ): array {
		$services->textCalls = [];
		$client->calls = [];
		$profile = new \MediaWiki\Extension\Wikidebates\Search\SearchProfile();
		$result = GroupedSearch::find( $context, $q, 5, $active, true, $debatesEnabled,
			null, true, null, $profile, 'fast-memo', null, $policy );
		return [
			'result' => $result, 'profile' => $profile->snapshot(),
			'text' => $services->textCalls, 'socket' => $client->calls,
		];
	};
	$debateNativeKey = $q . ' incategory:"Débats"';
	$debateRelaxedKey = $rterm . ' incategory:"Débats"';
	$argumentRelaxedKey = $rterm . ' incategory:"Arguments"';
	$services->textResults[$debateNativeKey] = [];
	$services->textResults[$debateRelaxedKey] = [];
	$client->nativeResponse = [ 'status' => 'ok', 'candidates' => $argRows, 'debate_status' => 'ok',
		'results' => array_fill_keys( $modes, $rows ) ];
	$reference = $runPolicy( 'reference', $client );
	$deferred = $runPolicy( 'deferred', $client );
	same( [ 11 ], array_column( $deferred['result']['debates'], 'page_id' ), 'Verified semantic debate survives' );
	same( $reference['result'], $deferred['result'], 'Deferred success with redundant OR preserves results' );
	same( array_values( array_diff( $reference['text'], [ $debateRelaxedKey ] ) ), $deferred['text'],
		'Only debate OR call is removed' );
	check( in_array( $argumentRelaxedKey, $deferred['text'], true ), 'Argument relaxation retained' );
	same( $reference['socket'], $deferred['socket'], 'One combined inference, no retry' );
	same( 1, $deferred['profile']['counters']['relaxation.omitted'], 'Successful omission measured' );
	check( !isset( $deferred['profile']['stages']['lexical.debates.relaxed'] ), 'Omitted stage does not execute' );

	$rescuePage = $add( 501, 'Une énergie nucléaire est-elle souhaitable ?', '{{Débat}}' );
	$services->textResults[$debateRelaxedKey] = [ $rescuePage, $private, $hidden, $wrong, $alias ];
	foreach ( [ 'busy', 'timeout', 'unavailable' ] as $status ) {
		$client->nativeResponse = [ 'status' => 'ok', 'candidates' => $argRows,
			'debate_status' => $status, 'results' => [] ];
		$reference = $runPolicy( 'reference', $client );
		$deferred = $runPolicy( 'deferred', $client );
		same( $reference['result'], $deferred['result'], 'Lexical rescue on ' . $status );
		same( [ 501 ], array_column( $deferred['result']['debates'], 'page_id' ),
			'Rescue keeps only authorized valid debates' );
		same( 1, $deferred['profile']['counters']['relaxation.restored'], 'Rescue measured' );
		same( 1, count( $deferred['socket'] ), 'Rescue never retries inference' );
		same( 1, count( array_filter( $deferred['text'], static fn ( $key ) => $key === $debateRelaxedKey ) ),
			'Rescue executes one debate OR call' );
	}
	$weak = $raw( 11, $semanticPage, 111 );
	$weak['score'] = 0.01;
	foreach ( [ [], [ $raw( 11, $semanticPage, 999 ) ], [ $weak ] ] as $semanticRows ) {
		$client->nativeResponse = [ 'status' => 'ok', 'candidates' => $argRows,
			'debate_status' => 'ok', 'results' => array_fill_keys( $modes, $semanticRows ) ];
		$reference = $runPolicy( 'reference', $client );
		$deferred = $runPolicy( 'deferred', $client );
		same( $reference['result'], $deferred['result'], 'Rescue for empty, stale or unrankable semantic evidence' );
		same( [ 501 ], array_column( $deferred['result']['debates'], 'page_id' ), 'Useful relaxed debate recovered' );
		same( 1, $deferred['profile']['counters']['relaxation.restored'], 'Empty semantic ranking restores OR' );
	}
	foreach ( [ [ null, true ], [ $client, false ] ] as [ $active, $enabled ] ) {
		$reference = $runPolicy( 'reference', $active, $enabled );
		$deferred = $runPolicy( 'deferred', $active, $enabled );
		same( $reference['result'], $deferred['result'], 'Disabled semantics retains lexical behavior' );
		same( $reference['text'], $deferred['text'], 'Disabled semantics retains original text calls' );
		same( $reference['socket'], $deferred['socket'], 'Disabled semantics retains original socket calls' );
		check( !isset( $deferred['profile']['counters']['relaxation.deferred'] ), 'No deferral when disabled' );
	}

	// An exact title can exist only in the relaxed source. If rescue finds it,
	// use the original lexical ranking and preserve the skipped debate status.
	$exactRescue = $add( 502, $q, '{{Débat}}' );
	$services->textResults[$debateRelaxedKey] = [ $exactRescue ];
	$client->argumentResponse = [ 'status' => 'ok', 'candidates' => $argRows ];
	$client->nativeResponse = [ 'status' => 'ok', 'candidates' => $argRows,
		'debate_status' => 'busy', 'results' => [] ];
	$reference = $runPolicy( 'reference', $client );
	$deferred = $runPolicy( 'deferred', $client );
	same( $reference['result'], $deferred['result'], 'Rescued exact title bypasses debate fusion' );
	same( 'skipped', $deferred['result']['semantic_status'], 'Recovered exact title has lexical status' );
	same( [ 502 ], array_column( $deferred['result']['debates'], 'page_id' ), 'Exact debate recovered' );

	$services->textResults[$debateNativeKey] = [ $exactRescue ];
	$reference = $runPolicy( 'reference', $client );
	$deferred = $runPolicy( 'deferred', $client );
	same( $reference['result'], $deferred['result'], 'Native exact title keeps original policy' );
	same( $reference['text'], $deferred['text'], 'No deferral for native exact title' );
	same( $reference['socket'], $deferred['socket'], 'No additional semantic call for native exact title' );

	$services->textResults[$debateNativeKey] = [];
	unset( $services->textResults[$debateRelaxedKey] );
	$reference = $runPolicy( 'reference', $client );
	$deferred = $runPolicy( 'deferred', $client );
	same( $reference['result'], $deferred['result'], 'Failed rescue retains partial lexical status' );
	same( 'partial', $deferred['result']['status'], 'Cirrus failure remains visible' );
	same( 1, $deferred['profile']['counters']['errors.lexical'], 'Failed rescue counted' );
	echo "OK: deferred debate relaxation, argument isolation, semantic failure rescue and exact titles\n";

	// Optional full-search prefix rescue shares the verified autocomplete catalogue.
	$services->catalogFailure = false;
	$services->resetCache();
	$prefixHidden = $add( 601, 'Nucléaire invisible', '{{Débat}}', null, 1 );
	$prefixDenied = $add( 602, 'Nucléaire Refusé', '{{Débat}}' );
	$services->catalogRows[] = (object)[ 'page_id' => 601, 'page_title' => $prefixHidden->getDBkey() ];
	$services->catalogRows[] = (object)[ 'page_id' => 602, 'page_title' => $prefixDenied->getDBkey() ];
	$services->native = [ $arg ];
	$client->nativeResponse = [ 'status' => 'ok', 'candidates' => $argRows, 'debate_status' => 'ok',
		'results' => array_fill_keys( $modes, [] ) ];
	$client->response = [ 'status' => 'ok', 'results' => array_fill_keys( $modes, [] ) ];
	$client->argumentResponse = [ 'status' => 'ok', 'candidates' => $argRows ];
	$preparePrefix = static function ( string $term ) use ( $services, $arg ): void {
		$services->textResults = [
			$term . ' incategory:"Débats"' => [],
			$term . ' incategory:"Arguments"' => [ $arg ],
		];
		$relaxed = NativeSearchRanking::relaxedTerm( $term, 'fr' );
		if ( $relaxed !== null ) {
			$services->textResults[$relaxed . ' incategory:"Débats"'] = [];
			$services->textResults[$relaxed . ' incategory:"Arguments"'] = [];
		}
	};
	$runPrefix = static function ( string $term, bool $enabled, bool $focus = false ) use ( $context, $services, $client ): array {
		$services->textCalls = [];
		$client->calls = [];
		$profile = new \MediaWiki\Extension\Wikidebates\Search\SearchProfile();
		$sources = null;
		$result = GroupedSearch::find( $context, $term, 5, $client, true, true, null, true, null, $profile,
			'fast-memo', static function ( array $data ) use ( &$sources ) { $sources = $data; }, 'deferred', $enabled, $focus );
		return [
			'result' => $result, 'profile' => $profile->snapshot(), 'sources' => $sources,
			'text' => $services->textCalls, 'socket' => $client->calls,
		];
	};
	foreach ( [ 'nucl', 'ENERGIE nucl', 'atom' ] as $term ) {
		$preparePrefix( $term );
		$reference = $runPrefix( $term, false );
		$candidate = $runPrefix( $term, true );
		same( [], $reference['result']['debates'], 'Fixture has no native or semantic debate result' );
		same( [ 1 ], array_column( $candidate['result']['debates'], 'page_id' ), 'Strict prefix or current alias recovers only public debate' );
		$expected = $reference['result'];
		$expected['debates'] = $candidate['result']['debates'];
		same( $expected, $candidate['result'], 'Rescue changes only empty debate group' );
		same( $reference['sources']['arguments'], $candidate['sources']['arguments'], 'Argument sources unchanged' );
		same( $candidate['result']['debates'], $candidate['sources']['debates']['prefix'], 'Only verified prefix evidence recorded' );
		same( $reference['text'], $candidate['text'], 'No added text search' );
		same( $reference['socket'], $candidate['socket'], 'No added inference' );
		same( 1, $candidate['profile']['counters']['prefix.recovered'], 'Record prefix rescue' );
	}
	foreach ( [ 'fissi', 'qzxvbn introuvable' ] as $term ) {
		$preparePrefix( $term );
		$reference = $runPrefix( $term, false );
		$candidate = $runPrefix( $term, true );
		same( $reference['result'], $candidate['result'], 'Stale alias and unrelated prefixes cannot enter' );
		same( 1, $candidate['profile']['counters']['prefix.attempted'], 'Eligible prefix lookup attempted' );
	}
	$preparePrefix( 'nucl' );
	$services->textResults['nucl incategory:"Débats"'] = [ $debate ];
	$reference = $runPrefix( 'nucl', false );
	$before = $services->dbReads;
	$candidate = $runPrefix( 'nucl', true );
	same( $reference['result'], $candidate['result'], 'Nonempty debate group is never reordered or extended' );
	same( $before, $services->dbReads, 'No catalogue access when a debate already exists' );
	check( !isset( $candidate['profile']['counters']['prefix.attempted'] ), 'No rescue for nonempty debate group' );

	foreach ( [ 'ONU', 'Faut-il utiliser l’énergie nucléaire ?' ] as $term ) {
		$preparePrefix( $term );
		$reference = $runPrefix( $term, false );
		$candidate = $runPrefix( $term, true );
		same( $reference['result'], $candidate['result'], 'Short acronyms and questions keep reference policy' );
		check( !isset( $candidate['profile']['counters']['prefix.attempted'] ), 'Unsupported prefix shape skips catalogue' );
	}
	$preparePrefix( 'nucl' );
	$services->catalogFailure = true;
	$services->resetCache();
	$reference = $runPrefix( 'nucl', false );
	$candidate = $runPrefix( 'nucl', true );
	same( $reference['result'], $candidate['result'], 'Optional catalogue failure retains result and status' );
	same( 1, $candidate['profile']['counters']['errors.debate_prefix'], 'Optional failure recorded' );
	$services->catalogFailure = false;
	$services->resetCache();
	unset( $services->textResults['nucl incategory:"Débats"'] );
	$candidate = $runPrefix( 'nucl', true );
	same( 'partial', $candidate['result']['status'], 'Partial lexical result not concealed' );
	check( !isset( $candidate['profile']['counters']['prefix.attempted'] ), 'No rescue for partial retrieval' );
	echo "OK: strict debate prefix rescue, current aliases, permissions, no extra inference or CirrusSearch\n";

	// The web policy is a final filter: no retrieval, argument or prefix
	// changes, including when a semantic candidate cannot be verified.
	$preparePrefix( 'nucléaire' );
	$focusPage = $add( 9210, 'Un débat sans rapport', '{{Débat}}' );
	$services->textResults['nucléaire incategory:"Débats"'] = [ $debate, $focusPage ];
	$focusRows = [ $raw( 1, $debate, 101 ) ];
	$client->nativeResponse = [ 'status' => 'ok', 'candidates' => $argRows, 'debate_status' => 'ok',
		'results' => array_fill_keys( $modes, $focusRows ) ];
	$reference = $runPrefix( 'nucléaire', true );
	$candidate = $runPrefix( 'nucléaire', true, true );
	same( [ 1, 9210 ], array_column( $reference['result']['debates'], 'page_id' ), 'Original native padding is present' );
	same( [ 1 ], array_column( $candidate['result']['debates'], 'page_id' ), 'Final web selection drops only the padding' );
	$expected = $reference['result'];
	$expected['debates'] = $candidate['result']['debates'];
	same( $expected, $candidate['result'], 'Argument results and statuses unchanged' );
	same( $reference['sources'], $candidate['sources'], 'Identical verified retrieval evidence' );
	same( $reference['text'], $candidate['text'], 'No additional CirrusSearch calls' );
	same( $reference['socket'], $candidate['socket'], 'No additional E5 calls' );
	same( $reference['profile']['counters']['page.checked_unique'],
		$candidate['profile']['counters']['page.checked_unique'], 'No additional page verification' );
	same( 1, $candidate['profile']['counters']['focus.debates.removed'], 'One secondary item removed' );
	$client->nativeResponse['results'] = array_fill_keys( $modes,
		[ ...$focusRows, $raw( 9210, $focusPage, 999 ) ] );
	$reference = $runPrefix( 'nucléaire', true );
	$candidate = $runPrefix( 'nucléaire', true, true );
	same( $reference['result'], $candidate['result'], 'Any rejected semantic row disables filtering' );
	$client->nativeResponse['debate_status'] = 'busy';
	$client->nativeResponse['results'] = [];
	$reference = $runPrefix( 'nucléaire', true );
	$candidate = $runPrefix( 'nucléaire', true, true );
	same( $reference['result'], $candidate['result'], 'Busy semantic service retains lexical fallback' );
	echo "OK: focused debate selection, complete evidence and unchanged retrieval/fallbacks\n";

	// No web search feature is enabled by the default preset.
	$manifest = json_decode( file_get_contents( dirname( __DIR__ ) . '/extension.json' ), true, 64, JSON_THROW_ON_ERROR );
	foreach ( [ 'WikidebatesNativeSearchArgumentRankingV2Enabled', 'WikidebatesNativeSearchResultsEnabled',
		'WikidebatesNativeSearchSemanticArgumentsEnabled', 'WikidebatesNativeSearchSemanticDebatesEnabled',
		'WikidebatesNativeSearchEnabled' ] as $flag ) {
		same( null, $manifest['config'][$flag]['value'], 'Search feature uses the selected preset: ' . $flag );
	}

	$eligible = static fn ( array $params = [], string $profile = 'default', array $ns = [ 0, 4, 2, 12 ],
		string $prefix = '', string $method = 'GET', string $query = 'nucléaire',
		array $defaults = [] ) =>
		NativeSearchResults::eligible( $method, $profile, $ns, $prefix, $params, $query, $defaults );
	same( true, $eligible( [ 'search' => 'nucléaire', 'fulltext' => '1', 'wprov' => 'abc', 'offset' => '0' ] ), 'Normal first page' );
	same( false, $eligible( [ 'offset' => 20 ] ), 'Pagination remains native' );
	same( false, $eligible( [], 'advanced' ), 'Unknown defaults must not admit advanced profile' );
	$defaults = [ 0, 4, 2, 12 ];
	$implicit = [ 'title' => 'Special:Search', 'search' => 'nucléaire', 'fulltext' => '1', 'useskin' => 'vector-2022' ];
	same( true, $eligible( $implicit, 'advanced', [ 0, 2, 4, 12 ], defaults: $defaults ), 'Implicit advanced with the same default namespaces, independent of order' );
	same( true, $eligible( $implicit, 'advanced', $defaults, defaults: $defaults ), 'Implicit advanced with identical namespace order' );
	same( false, $eligible( $implicit + [ 'profile' => 'advanced' ], 'advanced', $defaults, defaults: $defaults ), 'Explicit advanced profile remains native' );
	same( false, $eligible( $implicit + [ 'profile' => '' ], 'advanced', $defaults, defaults: $defaults ), 'An explicitly provided profile is not implicit' );
	same( false, $eligible( $implicit, 'advanced', [ 0 ], defaults: $defaults ), 'Custom saved namespace selection remains native' );
	same( false, $eligible( $implicit, 'advanced', [ 0, 2, 4, 6, 12 ], defaults: $defaults ), 'Additional namespaces remain native' );
	same( false, $eligible( $implicit, 'advanced', [ 2, 4, 12 ], defaults: [ 2, 4, 12 ] ), 'A default set without the main namespace remains native' );
	foreach ( [ [ 'offset' => '20' ], [ 'ns0' => '1' ], [ 'sort' => 'relevance' ],
		[ 'advancedSearch-current' => '{}' ], [ 'prefix' => 'Topic' ], [ 'nsRemember' => '1' ],
		[ 'search' => [ 'nucléaire' ] ] ] as $filter ) {
		same( false, $eligible( array_replace( $implicit, $filter ), 'advanced', $defaults, defaults: $defaults ),
			'Implicit profile recovery must preserve parameter guard: ' . array_key_first( $filter ) );
	}
	same( false, $eligible( $implicit, 'advanced', $defaults, 'Topic', defaults: $defaults ), 'Implicit profile with title prefix remains native' );
	same( false, $eligible( $implicit, 'advanced', $defaults, method: 'POST', defaults: $defaults ), 'Implicit POST remains native' );
	same( false, $eligible( $implicit, 'advanced', $defaults, query: 'incategory:Débats', defaults: $defaults ), 'Implicit operator query remains native' );
	same( false, $eligible( $implicit, 'all', $defaults, defaults: $defaults ), 'Other search profiles remain native' );
	same( false, $eligible( [], 'default', [ 4 ] ), 'No main namespace requested' );
	same( false, $eligible( [], 'default', [ 0 ], 'Prefix' ), 'Explicit prefix remains native' );
	same( false, $eligible( [ 'sort' => 'relevance' ] ), 'Explicit sort remains native' );
	same( false, $eligible( [ 'advancedSearch-current' => '{}' ] ), 'AdvancedSearch parameters remain native' );
	same( false, $eligible( [], 'default', [ 0 ], '', 'POST' ), 'POST untouched' );
	same( false, $eligible( [], 'default', [ 0 ], '', 'GET', 'incategory:Débats' ), 'Operator query remains native' );
	echo "OK: grouped full search ranking, filtered retrieval, permissions, limits, fallbacks and eligibility\n";

}
