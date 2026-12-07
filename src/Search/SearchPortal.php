<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\DebatePHP\DatabaseFailure;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Extension\Wikidebates\PortalPages;
use MediaWiki\Html\Html;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\PPFrame;
use MediaWiki\SpecialPage\SpecialPage;
use MediaWiki\Title\Title;
use SMW\Query\PrintRequest;
use SMW\Query\QueryProcessor;
use SMW\Query\QueryResult;
use SMW\Services\ServicesFactory;

/**
 * PHP search/navigation behind the existing Page Forms contracts.
 * Keep SMW's category result printer and SRF's wordcloud widget, not a second
 * approximation of their collation, pagination, dimensions or client behavior.
 */
final class SearchPortal {
	public static function register( Parser $parser ): void {
		$parser->setFunctionHook( 'wksearch', [ self::class, 'render' ], Parser::SFH_OBJECT_ARGS );
	}

	public static function render( Parser $parser, PPFrame $frame, array $args ): string {
		$lang = MessageCatalog::language(
			MediaWikiServices::getInstance()->getContentLanguage()->getCode()
		);
		try {
			$mode = isset( $args[0] ) ? trim( $frame->expand( $args[0] ) ) : '';
			if ( $mode === 'result' ) {
				// SMW's category renderer emits a numbered field |1=title.
				$page = isset( $args[1] ) ? trim( $frame->expand( $args[1] ) ) : '';
				if ( str_starts_with( $page, '1=' ) ) {
					$page = substr( $page, 2 );
				}
				return self::result( $parser, $page );
			}
			if ( $mode === 'cloud-keyword' ) {
				// SRF emits |userparam=context|keyword|#=row. Reading the
				// expanded keyword as a positional parser-function argument
				// also preserves an equals sign inside the keyword.
				$context = isset( $args[1] ) ? trim( $frame->expand( $args[1] ) ) : '';
				if ( !str_starts_with( $context, 'userparam=' ) ) {
					throw new \InvalidArgumentException( 'Missing SRF cloud context' );
				}
				$keyword = isset( $args[2] ) ? trim( $frame->expand( $args[2] ) ) : '';
				$criteria = SearchCriteria::fromCloudContext( substr( $context, 10 ), $lang );
				try {
					$html = self::keywordLink( $criteria, $keyword );
				} catch ( \InvalidArgumentException $e ) {
					// Keep an unsearchable stored value visible as plain text.
					$html = htmlspecialchars( $keyword, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
				}
				return $parser->insertStripItem( $html );
			}
			if ( $mode === 'section-bar' ) {
				return $parser->insertStripItem( self::sectionBar( $parser, $lang ) );
			}
			$params = [];
			foreach ( array_slice( $args, 1 ) as $arg ) {
				$pair = explode( '=', $frame->expand( $arg ), 2 );
				if ( count( $pair ) === 2 ) {
					$params[trim( $pair[0] )] = trim( $pair[1] );
				}
			}
			// The old tree displays nothing for an unspecified type.
			if ( $mode === 'keyword-tree' && trim( $params['type'] ?? '' ) === '' ) {
				return '';
			}
			$criteria = SearchCriteria::fromParams( $params, $lang );
			return match ( $mode ) {
				'keyword-tree' => $parser->insertStripItem( self::keywordTree( $parser, $criteria ) ),
				'advanced' => self::advanced( $parser, $criteria ),
				'keywords' => self::keywordSearch( $parser, $criteria ),
				'cloud' => self::cloudSearch( $parser, $criteria ),
				'native-advanced', 'native-keywords', 'native-cloud' =>
					$parser->insertStripItem( self::native( $parser, $criteria, $mode ) ),
				default => throw new \InvalidArgumentException( 'Unknown search renderer' ),
			};
		} catch ( \InvalidArgumentException $e ) {
			$parser->getOutput()->updateCacheExpiry( 0 );
			return $parser->insertStripItem( Html::element( 'span', [ 'class' => 'error' ],
				self::message( 'invalid', $lang ) ) );
		} catch ( \Throwable $e ) {
			DatabaseFailure::rethrow( $e );
			$parser->getOutput()->updateCacheExpiry( 0 );
			wfDebugLog( 'Wikidebates', 'Search portal failed: ' . get_class( $e ) );
			return $parser->insertStripItem( Html::element( 'span', [ 'class' => 'error' ],
				self::message( 'unavailable', $lang ) ) );
		}
	}

	private static function message( string $key, string $language ): string {
		return MessageCatalog::plainMessage( 'wikidebates-search-' . $key, $language );
	}

	private static function result( Parser $parser, string $page ): string {
		$title = Title::newFromText( trim( $page ) );
		if ( !$title || !$title->canExist() || $title->getNamespace() !== NS_MAIN ||
			$title->isExternal() || $title->hasFragment() ) {
			return '';
		}
		// The current extension recognizes hover-map, unlike the retired
		// "Survol de carte des arguments" template callback.
		// Keep a normal wiki link so MediaWiki can batch existence checks.
		return '<span class="hover-map">[[' .
			htmlspecialchars( $title->getPrefixedText(), ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8' ) .
			']]</span>';
	}

	private static function formLink( string $lang, string $form, string $type,
		string $label, string $tooltip, array $keywords = [], array $sections = [] ): string {
		// Match the production Page Forms #queryformlink route. Passing a
		// query array to Title::getLocalURL() instead would switch short URLs
		// to index.php?title=..., and retain spaces in the field prefix.
		$url = SpecialPage::getTitleFor( 'RunQuery' )->getLocalURL() . '/' .
			str_replace( ' ', '_', $form );
		$query = http_build_query( SearchCriteria::queryParams( $lang, $form, $type, $keywords, $sections ),
			'', '&', PHP_QUERY_RFC3986 );
		return Html::element( 'a', [
			'href' => $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . $query,
			'title' => $tooltip,
			'target' => '_self',
		], $label );
	}

	private static function sectionBar( Parser $parser, string $lang ): string {
		$names = SearchCriteria::names( $lang );
		$sections = array_map( static fn ( array $labels ): string => $labels[$lang],
			array_values( MessageCatalog::json( 'resources/debate-portal-sections.json' ) ) );
		$collator = new \Collator( $lang );
		usort( $sections, static fn ( string $a, string $b ): int =>
			$collator->compare( $a, $b ) ?: strcmp( $a, $b ) );
		$items = [];
		foreach ( $sections as $section ) {
			$items[] = Html::rawElement( 'li', [], self::formLink(
				$lang, $names['advanced-form'], 'debates', $section,
				self::message( 'section-tooltip', $lang ), [], [ $section ]
			) );
		}
		$label = self::message( 'sections', $lang );
		$category = Title::makeTitle( NS_CATEGORY, $label );
		return Html::rawElement( 'div', [ 'class' => 'catlinks', 'style' => 'margin: 1em 0;' ],
			Html::rawElement( 'div', [ 'class' => 'mw-normal-catlinks' ],
				PortalPages::link( $parser, $category, $label ) . ' : ' .
				Html::rawElement( 'ul', [ 'style' => 'margin-left: 0;' ], implode( '', $items ) )
			)
		);
	}

	private static function keywordTree( Parser $parser, SearchCriteria $criteria ): string {
		$lang = $criteria->language;
		$names = SearchCriteria::names( $lang );
		$label = self::message( 'all-' . $criteria->type, $lang );
		if ( !$criteria->keywords ) {
			$body = Html::element( 'b', [], $label );
		} else {
			if ( $criteria->type === 'debates' ) {
				$target = Title::newFromText( self::message( 'debates-portal', $lang ) );
				if ( !$target ) {
					throw new \RuntimeException( 'Invalid debates portal' );
				}
				$body = PortalPages::link( $parser, $target, $label );
			} else {
				$body = self::formLink( $lang, $names['keyword-form'], 'arguments', $label,
					self::message( 'arguments-portal-tooltip', $lang ) );
			}
			$prefix = [];
			$last = count( $criteria->keywords ) - 1;
			foreach ( $criteria->keywords as $index => $keyword ) {
				$prefix[] = $keyword;
				$body .= '&#160;&gt; ' . ( $index === $last ?
					htmlspecialchars( $keyword, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' ) :
					self::formLink( $lang, $names['keyword-form'], $criteria->type, $keyword,
						self::message( $criteria->type . '-theme-tooltip', $lang ), $prefix ) );
			}
		}
		return Html::rawElement( 'div', [ 'class' => 'barre-arborescence' ], $body );
	}

	private static function keywordLink( SearchCriteria $criteria, string $keyword ): string {
		$keyword = trim( html_entity_decode( $keyword, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		SearchCriteria::assertLiteral( $keyword );
		$names = SearchCriteria::names( $criteria->language );
		// The old link intentionally retains type and prefix only.
		return self::formLink( $criteria->language, $names['keyword-form'], $criteria->type,
			$keyword, self::message( 'keyword-tooltip', $criteria->language ),
			[ ...$criteria->keywords, $keyword ] );
	}

	private static function prefix( Parser $parser, SearchCriteria $criteria ): string {
		$html = $criteria->sectionBar ? self::sectionBar( $parser, $criteria->language ) : '';
		return $html . self::keywordTree( $parser, $criteria );
	}

	/** Candidate-only entry points; the existing template modes remain on SMW. */
	private static function native( Parser $parser, SearchCriteria $criteria, string $mode ): string {
		// The reader checks both public and current-request permissions.
		// Never persist this user-sensitive result in a shared parser cache.
		$parser->getOutput()->updateCacheExpiry( 0 );
		$context = RequestContext::getMain();
		$read = static function ( string $kind ) use ( $parser, $context, $criteria ): array {
			if ( !$parser->incrementExpensiveFunctionCount() ) {
				throw new \RuntimeException( 'Native search function limit exceeded' );
			}
			return MetadataSearchRenderer::read( $context, $criteria, $kind );
		};
		$advanced = $read( 'advanced' );
		$html = '';
		$link = static function ( string $keyword ) use ( $criteria ): string {
			try {
				SearchCriteria::assertLiteral( $keyword );
				if ( str_contains( $keyword, ',' ) || count( $criteria->keywords ) >= 32 ) {
					throw new \InvalidArgumentException( 'Unrepresentable keyword list' );
				}
				$names = SearchCriteria::names( $criteria->language );
				return self::formLink( $criteria->language, $names['keyword-form'], $criteria->type,
					$keyword, self::message( 'keyword-tooltip', $criteria->language ),
					[ ...$criteria->keywords, $keyword ] );
			} catch ( \InvalidArgumentException $e ) {
				return htmlspecialchars( $keyword, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
			}
		};
		if ( $mode !== 'native-advanced' ) {
			$html = self::prefix( $parser, $criteria );
		}
		if ( $mode === 'native-keywords' && $criteria->keywords ) {
			$values = SearchCriteria::related( array_column( $read( 'related' )['keywords'], 'keyword' ),
				$criteria->keywords );
			if ( $values ) {
				$html .= Html::rawElement( 'div', [ 'style' => 'margin: 1em 0;' ],
					Html::element( 'b', [], self::message( 'related', $criteria->language ) ) .
					' : ' . implode( ', ', array_map( $link, $values ) ) );
			}
		} elseif ( $mode === 'native-cloud' ) {
			$cloud = MetadataSearchRenderer::cloud( $criteria, $read( 'cloud' )['keywords'], $link );
			if ( $cloud !== '' ) {
				$parser->getOutput()->addModules( [ 'ext.wikidebates.metadataSearch.cloud' ] );
				$html .= $cloud;
			}
		}
		$parser->getOutput()->addModuleStyles( [ 'ext.wikidebates.metadataSearch.styles' ] );
		return $html . MetadataSearchRenderer::results( $criteria, $advanced['pages'], 0, $parser );
	}

	/** Call the supported SMW hook definition in PHP, retaining query profiling,
	 * dependencies, parser context, limits, and native result-printer output. */
	private static function askRaw( Parser $parser, array $raw ): mixed {
		if ( !class_exists( ServicesFactory::class ) ) {
			throw new \RuntimeException( 'SMW unavailable' );
		}
		$factory = ServicesFactory::getInstance()->newParserFunctionFactory();
		[ , $callback ] = $factory->getAskParserFunctionDefinition();
		return $callback( $parser, ...$raw );
	}

	private static function ask( Parser $parser, array $raw ): string {
		$output = self::askRaw( $parser, $raw );
		if ( is_string( $output ) ) {
			return $output;
		}
		if ( is_array( $output ) && is_string( $output[0] ?? null ) && ( $output['isHTML'] ?? false ) ) {
			return $parser->insertStripItem( $output[0] );
		}
		throw new \RuntimeException( 'Unexpected SMW printer output' );
	}

	private static function advanced( Parser $parser, SearchCriteria $criteria ): string {
		$names = SearchCriteria::names( $criteria->language );
		$condition = $criteria->condition( 'advanced' );
		$count = SearchCriteria::parseCount( self::askRaw( $parser, [
			$condition, '?' . $names['keyword'], 'format=count',
		] ) );
		$prefix = $count === 0 ? '' : ( $count === 1 ? '1 page' :
			Html::element( 'p', [], $count . ' pages' ) );
		$result = self::ask( $parser, [
			$condition, 'link=none', 'format=category', 'columns=1',
			'template=#wksearch:result', 'limit=250',
			"default=''" . self::message( 'none', $criteria->language ) . "''",
		] );
		return ( $prefix === '' ? '' : $parser->insertStripItem( $prefix ) ) . $result;
	}

	/** Read values in the same inline-query context and with the historical format
	 * defaults, without rendering arrays or mutating Variables/Arrays state. */
	private static function keywordValues( Parser $parser, SearchCriteria $criteria, string $mode ): array {
		if ( !class_exists( ServicesFactory::class ) || !$parser->incrementExpensiveFunctionCount() ) {
			throw new \RuntimeException( 'Semantic keyword query unavailable' );
		}
		$factory = ServicesFactory::getInstance();
		if ( !$factory->getSettings()->get( 'smwgQEnabled' ) ) {
			throw new \RuntimeException( 'Semantic queries disabled' );
		}
		$names = SearchCriteria::names( $criteria->language );
		$raw = [ $criteria->condition( $mode ), '?' . $names['keyword'] ];
		if ( $mode === 'related' ) {
			$raw = [ ...$raw, 'format=array', 'order=desc', 'mainlabel=-', 'headers=hide',
				'sep=,', 'manysep=,', 'default=' ];
		} else {
			$raw = [ ...$raw, 'format=tagcloud', 'mincount=1',
				'excludetags=' . implode( ';', $criteria->keywords ) ];
		}
		[ $query, $processed ] = QueryProcessor::getQueryAndParamsFromFunctionParams(
			$raw, SMW_OUTPUT_WIKI, QueryProcessor::INLINE_QUERY, false
		);
		$source = $factory->getQuerySourceFactory()->get( $processed['source']->getValue() );
		$result = $source->getQueryResult( $query );
		if ( !$result instanceof QueryResult || $query->getErrors() || $result->getErrors() ) {
			throw new \RuntimeException( 'Invalid semantic keyword query' );
		}
		$values = [];
		while ( ( $fields = $result->getNext() ) !== false ) {
			foreach ( $fields as $field ) {
				if ( $field->getPrintRequest()->getMode() === PrintRequest::PRINT_THIS ) {
					continue;
				}
				while ( ( $value = $field->getNextDataValue() ) !== false ) {
					$text = $value->getShortText( SMW_OUTPUT_WIKI, null );
					$text = trim( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
					if ( $mode === 'related' ) {
						// Legacy array output used commas as both value and item separator.
						foreach ( explode( ',', $text ) as $part ) {
							$values[] = trim( $part );
						}
					} else {
						$values[] = $text;
					}
				}
			}
		}
		// Like the other PHP portals, direct reads follow the existing page-local
		// parser-cache snapshot policy; no new cache or cross-page purge is added.
		return SearchCriteria::related( $values, $criteria->keywords );
	}

	private static function keywordSearch( Parser $parser, SearchCriteria $criteria ): string {
		$html = self::prefix( $parser, $criteria );
		if ( $criteria->keywords ) {
			$links = [];
			foreach ( self::keywordValues( $parser, $criteria, 'related' ) as $keyword ) {
				try {
					$links[] = self::keywordLink( $criteria, $keyword );
				} catch ( \InvalidArgumentException $e ) {
					// Stored values may contain operators not accepted as literal filters.
					// Still show the text, never emit a broader executable search.
					$links[] = htmlspecialchars( $keyword, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
				}
			}
			if ( $links ) {
				$html .= Html::rawElement( 'div', [ 'style' => 'margin: 1em 0;' ],
					Html::element( 'b', [], self::message( 'related', $criteria->language ) ) .
					' : ' . implode( ', ', $links ) );
			}
		}
		return $parser->insertStripItem( $html ) . self::advanced( $parser, $criteria );
	}

	private static function cloudSearch( Parser $parser, SearchCriteria $criteria ): string {
		$prefix = $parser->insertStripItem( self::prefix( $parser, $criteria ) );
		$values = self::keywordValues( $parser, $criteria, 'cloud' );
		$cloud = '';
		if ( $values ) {
			[ $height, $width, $min, $max ] = SearchCriteria::cloudDimensions( count( $values ) );
			$names = SearchCriteria::names( $criteria->language );
			$cloud = self::ask( $parser, [
				$criteria->condition( 'cloud' ), '?' . $names['keyword'],
				'format=tagcloud', 'mincount=1', 'excludetags=' . implode( ';', $criteria->keywords ),
				'link=all', 'widget=wordcloud', 'template=#wksearch:cloud-keyword',
				'userparam=' . $criteria->cloudContext(), 'tagorder=alphabetical', 'increase=log',
				'height=' . $height, 'width=' . $width, 'minsize=' . $min, 'maxsize=' . $max,
			] );
		}
		return $prefix . $cloud . self::advanced( $parser, $criteria );
	}
}
