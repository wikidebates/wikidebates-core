<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Context\IContextSource;
use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Wikidebates\Reading\ArgumentCategory;
use MediaWiki\Extension\Wikidebates\Search\PageTitleSuggestions;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Status\Status;
use MediaWiki\Title\Title;
use Wikimedia\Rdbms\IDBAccessObject;

/** Bounded, read-only duplicate candidates. Only existing literal argument pages are suggested. */
final class ArgumentCandidates {
	private const LIMIT = 5;
	private const SEMANTIC_LIMIT = 10;
	private const SEARCH_LIMIT = 30;
	private const MAX_SEARCH_WORDS = 8;
	private const MIN_TITLE_SCORE = 0.35;
	private const STOP_WORDS = [
		'fr' => [ 'avec', 'aux', 'ces', 'cette', 'dans', 'des', 'doit', 'doivent', 'donc', 'est', 'être', 'les', 'leur',
			'leurs', 'mais', 'nous', 'ont', 'par', 'pas', 'peut', 'peuvent', 'plus', 'pour', 'que', 'qui', 'sans',
			'ses', 'son', 'sont', 'sur', 'tout', 'tous', 'une', 'vous' ],
		'en' => [ 'and', 'are', 'but', 'can', 'could', 'for', 'from', 'has', 'have', 'into', 'does', 'must',
			'not', 'should', 'that', 'the', 'their', 'them', 'there', 'these', 'they', 'this', 'those',
			'was', 'were', 'which', 'will', 'with', 'would', 'you' ],
	];

	public static function title( string $value ): ?Title {
		if ( $value === '' || strlen( $value ) > 255 || strpbrk( $value, '{}[]|<>#' ) !== false ) {
			return null;
		}
		$title = Title::newFromText( $value );
		return $title && $title->getNamespace() === NS_MAIN && !$title->isExternal()
			&& $title->getFragment() === '' ? $title : null;
	}

	/** Read only public revision text and require permission even for title-only results. */
	private static function read( IContextSource $context, Title $title, int $flags ): ?array {
		if ( !$context->getAuthority()->authorizeRead( 'read', $title ) ) {
			return null;
		}
		$rev = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionByTitle( $title, 0, $flags );
		$content = $rev ? $rev->getContent( SlotRecord::MAIN ) : null;
		if ( !$content instanceof WikitextContent ) {
			return null;
		}
		return [ 'revision' => $rev, 'content' => $content ];
	}

	public static function parent( IContextSource $context, int $parentId, string $type ): ?array {
		$services = MediaWikiServices::getInstance();
		$config = AutoParentLink::supportedConfig( $services->getContentLanguage()->getCode() );
		if ( $parentId < 1 || $config === null || !isset( $config['types'][$type] ) ) {
			return null;
		}
		$page = $services->getWikiPageFactory()->newFromID( $parentId, IDBAccessObject::READ_LATEST );
		if ( !$page ) {
			return null;
		}
		$title = $page->getTitle();
		if ( $title->getNamespace() !== NS_MAIN ||
			!$context->getAuthority()->authorizeWrite( 'edit', $title ) ) {
			return null;
		}
		$record = self::read( $context, $title, IDBAccessObject::READ_LATEST );
		if ( $record === null || $record['revision']->getPageId() !== $parentId ) {
			return null;
		}
		$template = TemplateSyntax::parse( $record['content']->getText() );
		if ( $template === null || $template['start'] !== 0 ||
			$template['name'] !== $config['types'][$type]['parentTemplate'] ) {
			return null;
		}
		return [ 'title' => $title, 'config' => $config ] + $record;
	}

	/**
	 * Resolve local redirects with a hard bound and recheck all read permissions.
	 * Distinguish genuinely missing leaves from hidden, malformed or nonargument
	 * pages; the latter cannot be treated as proof of an acyclic graph.
	 */
	public static function resolveArgument(
		IContextSource $context, Title $title, array $config, int $flags, ?array &$trace = null,
		bool $reportNonArgument = false
	): array {
		$visited = [];
		// The maintenance writer requests a public, revision-bound trace of
		// the entire chain. Ordinary candidate lookups need no extra reads.
		$services = $trace === null ? null : MediaWikiServices::getInstance();
		$anonymous = $services?->getUserFactory()->newAnonymous();
		for ( $i = 0; $i < 6; $i++ ) {
			if ( isset( $visited[$title->getDBkey()] ) ||
				!$context->getAuthority()->authorizeRead( 'read', $title ) ) {
				return [ 'status' => 'invalid' ];
			}
			$visited[$title->getDBkey()] = true;
			if ( $services && !$services->getPermissionManager()->userCan( 'read', $anonymous, $title ) ) {
				return [ 'status' => 'invalid' ];
			}
			$record = self::read( $context, $title, $flags );
			if ( $record === null ) {
				return $title->getArticleID( $flags ) === 0
					? [ 'status' => 'missing', 'title' => $title ] : [ 'status' => 'invalid' ];
			}
			if ( $trace !== null ) {
				if ( $record['revision']->getVisibility() !== 0 ) {
					return [ 'status' => 'invalid' ];
				}
				$trace[] = [
					'title' => $title->getDBkey(),
					'id' => (int)$record['revision']->getPageId(),
					'revision' => (int)$record['revision']->getId(),
				];
			}
			$target = $record['content']->getRedirectTarget();
			if ( $target !== null ) {
				if ( $target->isExternal() || $target->getNamespace() !== NS_MAIN || $target->getFragment() !== '' ) {
					return [ 'status' => 'invalid' ];
				}
				$title = $target;
				continue;
			}
			$template = TemplateSyntax::parse( $record['content']->getText() );
			if ( !$template || $template['start'] !== 0 || $template['name'] !== $config['argumentTemplate'] ) {
				// A redirect edit also needs to distinguish an ordinary
				// public terminal from an unavailable or malformed argument.
				// Keep every existing caller's literal argument contract.
				$source = $record['content']->getText();
				if ( $reportNonArgument && $trace !== null &&
					( $template === null ? !str_contains( $source, '{{' ) :
						$template['name'] !== $config['argumentTemplate'] &&
						!str_contains( $template['name'], '{' ) ) &&
					!preg_match( '/^\s*\{\{\s*' . preg_quote( $config['argumentTemplate'], '/' )
						. '(?=[\s|}]|$)/u', $source ) ) {
					return [ 'status' => 'nonargument', 'title' => $title ] + $record;
				}
				return [ 'status' => 'invalid' ];
			}
			return [ 'status' => 'argument', 'title' => $title ] + $record;
		}
		return [ 'status' => 'invalid' ];
	}

	private static function item( array $argument ): array {
		$title = $argument['title'];
		$revision = $argument['revision'];
		return [
			'title' => $title->getPrefixedText(),
			'url' => $title->getLocalURL(),
			'selection' => $revision->getPageId() . ':' . $revision->getId(),
		];
	}

	/**
	 * The exact lookup does not depend on the search index. Similarity is a
	 * best-effort native title search, not semantic equivalence.
	 */
	public static function exact( IContextSource $context, string $query, array $parent ): array {
		$result = [ 'status' => 'invalid-title', 'exact' => null, 'similar' => [], 'searchAvailable' => true ];
		$title = self::title( trim( $query ) );
		if ( $title === null ) {
			return $result;
		}
		$config = $parent['config'];
		$result['status'] = 'missing';
		if ( !$context->getAuthority()->authorizeRead( 'read', $title ) ||
			$title->getArticleID( IDBAccessObject::READ_LATEST ) > 0 ) {
			$exact = self::resolveArgument( $context, $title, $config, IDBAccessObject::READ_LATEST );
			$result['status'] = $exact['status'] === 'argument' ? 'exact' : 'occupied';
			if ( $exact['status'] === 'argument' && !$exact['title']->equals( $parent['title'] ) ) {
				$result['exact'] = self::item( $exact );
			}
		}
		return $result;
	}

	/** Only a proposed new title is editorially normalized; identity lookups stay literal. */
	public static function creationTitle( string $query ): ?Title {
		$title = self::title( EditorialTitle::normalize( $query ) );
		return $title ? self::title( EditorialTitle::normalize( $title->getText() ) ) : null;
	}

	/**
	 * Editorial duplicate lookup only. Preserve literal MediaWiki identity:
	 * prefer the requested spelling (including its historical final period),
	 * then try uniform straight and typographic apostrophes. Never rename a
	 * page or turn an existing redirect into a different selection.
	 */
	public static function exactForCreation( IContextSource $context, string $query, array $parent ): array {
		$title = self::creationTitle( $query );
		$result = self::exact( $context, $title ? $title->getText() : '', $parent );
		if ( $result['status'] !== 'missing' || !$title ) {
			return $result;
		}
		$canonical = $title->getText();
		// At most three spellings, not an exponential enumeration of mixed
		// punctuation. An invalid or overlong alternative is not a match.
		$spellings = array_unique( [
			$canonical,
			str_replace( '’', "'", $canonical ),
			str_replace( "'", '’', $canonical ),
		] );
		foreach ( $spellings as $spelling ) {
			if ( $spelling !== $canonical ) {
				if ( !self::title( $spelling ) ) {
					continue;
				}
				$alternate = self::exact( $context, $spelling, $parent );
				if ( $alternate['status'] !== 'missing' ) {
					return $alternate;
				}
			}
			$legacy = $spelling . '.';
			if ( EditorialTitle::normalize( $legacy ) === $spelling && self::title( $legacy ) ) {
				$alternate = self::exact( $context, $legacy, $parent );
				if ( $alternate['status'] !== 'missing' ) {
					return $alternate;
				}
			}
		}
		return $result;
	}

	/** Literal, distinct title terms. Do not pass user-supplied query syntax to CirrusSearch. */
	public static function words( string $text, string $language ): array {
		preg_match_all( '/[\p{L}\p{N}]+/u', mb_strtolower( $text, 'UTF-8' ), $matches );
		$words = array_values( array_unique( $matches[0] ?? [] ) );
		$stop = self::STOP_WORDS[$language] ?? [];
		$significant = array_values( array_filter( $words,
			static fn( string $word ): bool => mb_strlen( $word, 'UTF-8' ) >= 3 && !in_array( $word, $stop, true ) ) );
		return $significant ?: array_values( array_filter( $words,
			static fn( string $word ): bool => mb_strlen( $word, 'UTF-8' ) >= 2 ) );
	}

	/**
	 * CirrusSearch REL1_43 implements searchText(), not searchTitle().
	 * Query a bounded set of significant literal words and push the verified
	 * category into its native index filter. Other native engines receive plain text.
	 */
	public static function searchTerm( string $query, string $language, string $category, bool $cirrus ): string {
		$words = self::words( $query, $language );
		if ( !$words ) {
			return '';
		}
		usort( $words, static fn( string $a, string $b ): int =>
			mb_strlen( $b, 'UTF-8' ) <=> mb_strlen( $a, 'UTF-8' ) );
		$words = array_slice( $words, 0, self::MAX_SEARCH_WORDS );
		if ( !$cirrus ) {
			return implode( ' ', $words );
		}
		$term = implode( ' OR ', array_map( static fn( string $word ): string => '"' . $word . '"', $words ) );
		// The category name is configuration, not user input. Do not inject a
		// filter if its characters are not representable by this literal syntax.
		if ( preg_match( '/^[\p{L}\p{N}_ -]+$/uD', $category ) ) {
			$term = '(' . $term . ') incategory:"' . str_replace( '_', ' ', $category ) . '"';
		}
		return $term;
	}

	/** Native engines may return a result set directly or wrapped in Status. */
	public static function resultSet( $result ): ?\ISearchResultSet {
		if ( $result instanceof Status ) {
			$result = $result->isOK() ? $result->getValue() : null;
		}
		return $result instanceof \ISearchResultSet ? $result : null;
	}

	/**
	 * Normalize only for ranking, not for canonical page identity or the
	 * Cirrus query. Accents and a conservative trailing plural s should
	 * not prevent suggestions of otherwise close titles.
	 */
	private static function comparisonWords( string $text, string $language ): array {
		$words = self::words( $text, $language );
		foreach ( $words as &$word ) {
			$decomposed = \Normalizer::normalize( $word, \Normalizer::FORM_D );
			if ( $decomposed !== false ) {
				$word = preg_replace( '/\p{Mn}+/u', '', $decomposed ) ?? $word;
			}
			if ( mb_strlen( $word, 'UTF-8' ) >= 5 && str_ends_with( $word, 's' ) &&
				!str_ends_with( $word, 'ss' ) ) {
				$word = substr( $word, 0, -1 );
			}
		}
		unset( $word );
		return array_values( array_unique( $words ) );
	}

	/**
	 * Conservative lexical similarity, not equivalence of reasoning.
	 * Reject incidental overlap: a multiword query must share at least
	 * two significant terms and at least half of its terms with the title.
	 * A one-term query can still suggest a short, closely matching title.
	 * The Dice score also penalizes long, weakly related titles.
	 */
	public static function titleScore( string $query, string $title, string $language ): float {
		if ( ArgumentCandidatePolarity::conflicts( $query, $title, $language ) ) {
			return 0.0;
		}
		$a = self::comparisonWords( $query, $language );
		$b = self::comparisonWords( $title, $language );
		$shared = count( array_intersect( $a, $b ) );
		$required = max( min( 2, count( $a ) ), (int)ceil( count( $a ) / 2 ) );
		if ( $shared === 0 || $shared < $required ) {
			return 0.0;
		}
		$score = ( 2 * $shared ) / ( count( $a ) + count( $b ) );
		// A few typed words are an incomplete title, not a complete claim.
		// Do not reject an otherwise exact word subset merely for its length.
		if ( count( $a ) >= 2 && count( $a ) <= 3 && $shared === count( $a ) ) {
			return max( $score, self::MIN_TITLE_SCORE );
		}
		return $score >= self::MIN_TITLE_SCORE ? $score : 0.0;
	}

	/**
	 * Explicit settings are only for internal callers such as the CLI comparison.
	 * The web API and special page always use the site's configuration.
	 */
	public static function find(
		IContextSource $context, string $query, array $parent, ?array $settings = null
	): array {
		$query = EditorialTitle::normalize( $query );
		$result = self::exactForCreation( $context, $query, $parent );
		if ( $result['status'] !== 'missing' ) {
			return $result;
		}
		$titleSearchAvailable = true;
		$preferred = self::findTitleMatches( $context, $query, $parent, $titleSearchAvailable );
		$result = self::findLexical( $context, $query, $parent, $result );
		$result['searchAvailable'] = $result['searchAvailable'] && $titleSearchAvailable;
		$services = MediaWikiServices::getInstance();
		$config = $services->getMainConfig();
		$socket = $settings === null
			? $config->get( 'WikidebatesSemanticSearchSocket' ) : $settings['socket'];
		if ( $socket === false || $socket === '' ) {
			return self::combine( $result, [], $preferred );
		}
		try {
			$timeout = $settings === null
				? $config->get( 'WikidebatesSemanticSearchTimeoutMs' ) : $settings['timeout'];
			$minimum = $settings === null
				? $config->get( 'WikidebatesSemanticSearchMinScore' ) : $settings['minimum'];
			$semantic = self::findSemantic( $context, $query, $parent, $socket, $timeout, $minimum );
		} catch ( \Throwable ) {
			// A supplementary, local service must never prevent lexical search.
			$semantic = null;
		}
		if ( $semantic === null ) {
			// Do not keep a degraded response in the browser's similarity cache.
			$result['cacheable'] = false;
		}
		return self::combine( $result, $semantic ?? [], $preferred );
	}

	private static function combine( array $result, array $semantic, array $preferred ): array {
		$result = array_replace( $result, SemanticCandidateRanking::partition( $result['similar'], $semantic, $preferred ) );
		if ( !$result['searchAvailable'] ) {
			$result['cacheable'] = false;
			// Partial positive results remain actionable. Do not turn an incomplete
			// negative search into an assertion that no similar arguments exist.
			if ( $result['similar'] ) {
				$result['searchAvailable'] = true;
			}
		}
		return $result;
	}

	/**
	 * Independent literal completion: current titles and direct historic aliases
	 * on the primary, plus a bounded title-only intersection for short queries.
	 * A renamed target need not share the old title's words to be reusable.
	 */
	private static function findTitleMatches(
		IContextSource $context, string $query, array $parent, bool &$available
	): array {
		$prefix = trim( preg_replace( '/(?:\.{2,}|…+)$/u', '', $query ) ?? $query );
		if ( mb_strlen( $prefix, 'UTF-8' ) < 6 ||
			preg_match_all( '/[\p{L}\p{N}]+/u', $prefix ) < 2 ) {
			return [];
		}
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$items = [];
		$append = static function ( Title $title ) use ( $context, $query, $parent, $language, &$items ): void {
			if ( $title->getNamespace() !== NS_MAIN || $title->isExternal() ||
				$title->equals( $parent['title'] ) ||
				ArgumentCandidatePolarity::conflicts( $query, $title->getText(), $language ) ) {
				return;
			}
			$argument = self::resolveArgument( $context, $title, $parent['config'], IDBAccessObject::READ_LATEST );
			if ( $argument['status'] !== 'argument' || !$argument['title']->equals( $title ) ||
				$argument['revision']->getVisibility() !== 0 ) {
				return;
			}
			$items[$argument['revision']->getPageId()] = self::item( $argument );
		};
		try {
			// Request a few extra names to allow for self, hidden or repurposed pages.
			foreach ( PageTitleSuggestions::find( $context, 'arguments', $prefix, self::LIMIT * 2 ) as $name ) {
				$title = self::title( $name );
				if ( $title ) {
					$append( $title );
				}
				if ( count( $items ) >= self::LIMIT ) {
					return array_values( $items );
				}
			}
		} catch ( \Throwable ) {
			$available = false;
		}
		// In contrast to the normal broad full-text OR retrieval, require all
		// significant words in the title for two- or three-term partial input.
		$words = self::words( $prefix, $language );
		if ( count( $words ) < 2 || count( $words ) > 3 ) {
			return array_values( $items );
		}
		try {
			$engine = $services->getSearchEngineFactory()->create();
			if ( !$engine instanceof \CirrusSearch\CirrusSearch ) {
				return array_values( $items );
			}
			$category = ArgumentCategory::dbKey( $services->getMainConfig() );
			if ( !preg_match( '/^[\p{L}\p{N}_ -]+$/uD', $category ) ) {
				return array_values( $items );
			}
			$term = implode( ' ', array_map( static fn ( string $word ): string =>
				'intitle:"' . $word . '"', $words ) ) . ' incategory:"' . str_replace( '_', ' ', $category ) . '"';
			$engine->setNamespaces( [ NS_MAIN ] );
			$engine->setLimitOffset( self::SEARCH_LIMIT );
			$engine->setShowSuggestion( false );
			$matches = self::resultSet( $engine->searchText( $term ) );
			if ( $matches === null ) {
				$available = false;
				return array_values( $items );
			}
			$db = $services->getConnectionProvider()->getPrimaryDatabase();
			$expected = self::comparisonWords( $prefix, $language );
			foreach ( array_slice( $matches->extractResults(), 0, self::SEARCH_LIMIT ) as $match ) {
				$title = $match->getTitle();
				// Cirrus may match a historical redirect: do not infer literal
				// containment from that index hit alone.
				if ( !$title || $title->getNamespace() !== NS_MAIN || $title->isExternal() ||
					array_diff( $expected, self::comparisonWords( $title->getText(), $language ) ) ||
					!ArgumentCategory::containsPage( $db, $title->getArticleID( IDBAccessObject::READ_LATEST ), $category ) ) {
					continue;
				}
				$append( $title );
				if ( count( $items ) >= self::LIMIT ) {
					break;
				}
			}
		} catch ( \Throwable ) {
			$available = false;
		}
		return array_values( $items );
	}

	/** Null means the supplementary search was unavailable; [] means no validated hits. */
	private static function findSemantic(
		IContextSource $context, string $query, array $parent, mixed $socket, mixed $timeout, mixed $minimum
	): ?array {
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		// Calibrated pilot defaults for the two content languages. A numeric
		// site-specific or CLI override remains available.
		$minimum ??= match ( $language ) {
			'fr' => 0.90,
			'en' => 0.88,
			default => null,
		};
		if ( !is_string( $socket ) || !is_int( $timeout ) ||
			( !is_int( $minimum ) && !is_float( $minimum ) ) ||
			!is_finite( (float)$minimum ) || $minimum < -1 || $minimum > 1 ) {
			return null;
		}
		$client = new SemanticSearchClient( $socket, $timeout );
		$response = $client->search( $language, trim( $query ), self::SEMANTIC_LIMIT );
		if ( $response['status'] !== 'ok' ) {
			return null;
		}
		$items = [];
		foreach ( $response['candidates'] as $candidate ) {
			if ( $candidate['score'] < $minimum ) {
				continue;
			}
			// Resolve by current page identity on the primary, not by an indexed title.
			// A deleted, moved, hidden or repurposed page must not be suggested.
			$page = $services->getWikiPageFactory()->newFromID(
				$candidate['page_id'], IDBAccessObject::READ_LATEST
			);
			if ( !$page ) {
				continue;
			}
			$title = $page->getTitle();
			if ( $title->getNamespace() !== NS_MAIN || $title->isExternal() ||
				$title->getText() !== $candidate['title'] || $title->equals( $parent['title'] ) ||
				ArgumentCandidatePolarity::conflicts( $query, $title->getText(), $language ) ) {
				continue;
			}
			$argument = self::resolveArgument( $context, $title, $parent['config'], IDBAccessObject::READ_LATEST );
			if ( $argument['status'] !== 'argument' || !$argument['title']->equals( $title ) ||
				$argument['revision']->getPageId() !== $candidate['page_id'] ||
				$argument['revision']->getVisibility() !== 0 ) {
				continue;
			}
			// The score is internal to the partitioner, never part of a public item.
			$items[] = self::item( $argument ) + [ 'score' => $candidate['score'] ];
			if ( count( $items ) >= self::SEMANTIC_LIMIT ) {
				break;
			}
		}
		return $items;
	}

	private static function findLexical(
		IContextSource $context, string $query, array $parent, array $result
	): array {
		$config = $parent['config'];
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		try {
			$category = ArgumentCategory::dbKey( $services->getMainConfig() );
			$engine = $services->getSearchEngineFactory()->create();
			$term = self::searchTerm( $query, $language, $category, $engine instanceof \CirrusSearch\CirrusSearch );
			if ( $term === '' ) {
				return $result;
			}
			$engine->setNamespaces( [ NS_MAIN ] );
			$engine->setLimitOffset( self::SEARCH_LIMIT );
			$engine->setShowSuggestion( false );
			$matches = self::resultSet( $engine->searchText( $term ) );
			if ( $matches === null ) {
				$result['searchAvailable'] = false;
				return $result;
			}
			$db = $services->getConnectionProvider()->getReplicaDatabase();
			$seen = [];
			$ranked = [];
			foreach ( array_slice( $matches->extractResults(), 0, self::SEARCH_LIMIT ) as $match ) {
				$candidate = $match->getTitle();
				if ( !$candidate || $candidate->isExternal() || $candidate->getNamespace() !== NS_MAIN ) {
					continue;
				}
				// Cheap title filter before any category or revision reads.
				$score = self::titleScore( $query, $candidate->getText(), $language );
				if ( $score <= 0 ) {
					continue;
				}
				$ranked[] = [ 'title' => $candidate, 'score' => $score ];
			}
			// Stable PHP sort preserves Cirrus relevance on equal title scores.
			usort( $ranked, static fn( array $a, array $b ): int => $b['score'] <=> $a['score'] );
			foreach ( $ranked as $candidate ) {
				if ( !ArgumentCategory::containsPage( $db, $candidate['title']->getArticleID(), $category ) ) {
					continue;
				}
				$argument = self::resolveArgument( $context, $candidate['title'], $config, IDBAccessObject::READ_NORMAL );
				if ( $argument['status'] !== 'argument' || $argument['title']->equals( $parent['title'] ) ||
					isset( $seen[$argument['title']->getDBkey()] ) ||
					ArgumentCandidatePolarity::conflicts( $query, $argument['title']->getText(), $language ) ) {
					continue;
				}
				$seen[$argument['title']->getDBkey()] = true;
				$result['similar'][] = self::item( $argument );
				if ( count( $result['similar'] ) >= self::LIMIT ) {
					break;
				}
			}
		} catch ( \Exception $e ) {
			// A broken index must never be reported as a successful negative search.
			$result['searchAvailable'] = false;
		}
		return $result;
	}
}
