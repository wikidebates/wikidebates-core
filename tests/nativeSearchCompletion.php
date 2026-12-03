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

namespace MediaWiki\Extension\Wikidebates {
	class AutoParentLink {
		public static function supportedConfig( string $lang ): ?array {
			return $lang === 'fr' ? [ 'debateTemplate' => 'Débat', 'argumentTemplate' => 'Argument' ] : null;
		}
	}
}

namespace MediaWiki {
	use MediaWiki\Title\Title;

	class MediaWikiServices {
		public array $pages = [];
		public array $native = [];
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
	}
}

namespace {
	use MediaWiki\Content\WikitextContent;
	use MediaWiki\Context\IContextSource;
	use MediaWiki\Extension\Wikidebates\Search\DebateCompletion;
	use MediaWiki\Extension\Wikidebates\Search\GroupedCompletion;
	use MediaWiki\MediaWikiServices;
	use MediaWiki\Title\Title;

	define( 'NS_MAIN', 0 );
	require __DIR__ . '/bootstrap.php';

	class CompletionPage {
		public function __construct( private int $id, private WikitextContent $content, private int $visibility = 0 ) {}
		public function getPageId(): int { return $this->id; }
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
	$services->catalogFailure = true;
	$services->resetCache();
	$services->native = [ $arg ];
	$r = $find( 'nucl' );
	same( 'partial', $r['status'], 'Catalogue failure reported' );
	same( [ 2 ], array_column( $r['arguments'], 'page_id' ), 'Native survives catalogue failure' );
	echo "OK: native search completion ranking, cache, aliases, permissions, bounds and fallbacks\n";
}
