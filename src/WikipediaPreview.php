<?php

namespace MediaWiki\Extension\Wikidebates;

/** The public Wikipedia extract contract, without a MediaWiki parser or template. */
final class WikipediaPreview {
	public static function normalizeArticle( string $article ): ?string {
		if ( preg_match( '/[\x00-\x1f\x7f\[\]{}|<>#]/u', $article ) !== 0 ) {
			return null;
		}
		$article = trim( preg_replace( '/[ _]+/', ' ', $article ) );
		return $article !== '' && strlen( $article ) <= 255 ? $article : null;
	}

	public static function requestUrl( string $language, string $article ): string {
		if ( !in_array( $language, [ 'fr', 'en' ], true ) || self::normalizeArticle( $article ) === null ) {
			throw new \InvalidArgumentException( 'Invalid Wikipedia target' );
		}
		return 'https://' . $language . '.wikipedia.org/w/api.php?' . http_build_query( [
			'action' => 'query',
			'prop' => 'extracts',
			// Archived Wikipedia hover template: intro=true, format=text, sentences=3.
			'exintro' => 1,
			'explaintext' => 1,
			'exsentences' => 3,
			'exlimit' => 1,
			'redirects' => 1,
			'titles' => $article,
			'format' => 'json',
			'formatversion' => 2,
			'maxlag' => 5
		], '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * A nonempty array is a public main-namespace extract; [] means no preview.
	 * Null means an upstream failure or unexpected response, not a missing article.
	 */
	public static function decodeResponse( string $body ): ?array {
		if ( strlen( $body ) > 262144 ) {
			return null;
		}
		$data = json_decode( $body, true );
		$pages = $data['query']['pages'] ?? null;
		if ( isset( $data['error'] ) || !is_array( $pages ) || count( $pages ) !== 1 ) {
			return null;
		}
		$page = reset( $pages );
		if ( !is_array( $page ) ) {
			return null;
		}
		if ( isset( $page['missing'] ) || isset( $page['invalid'] ) ) {
			return [];
		}
		if ( !isset( $page['ns'] ) || !is_int( $page['ns'] ) ) {
			return null;
		}
		if ( $page['ns'] !== 0 ) {
			return [];
		}
		if ( !is_string( $page['title'] ?? null ) || self::normalizeArticle( $page['title'] ) === null ||
			!is_string( $page['extract'] ?? null ) ) {
			return null;
		}
		// TextExtracts has already applied exsentences=3, including across
		// paragraph boundaries. Do not truncate it again at a line break.
		$text = trim( $page['extract'] );
		if ( $text === '' ) {
			return [];
		}
		return [ 'title' => $page['title'], 'text' => $text ];
	}

	public static function render( string $language, array $preview, string $requestedArticle ): string {
		if ( !$preview || !in_array( $language, [ 'fr', 'en' ], true ) ) {
			return '';
		}
		$articleUrl = 'https://' . $language . '.wikipedia.org/wiki/' .
			rawurlencode( str_replace( ' ', '_', $requestedArticle ) );
		$source = $language === 'fr' ? 'Wikipédia' : 'Wikipedia';
		$label = $language === 'fr' ? 'Source : ' : 'Source: ';
		$escape = static fn ( string $value ): string => htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
		// Never insert remote HTML or interpret an extract as wikitext.
		return '<div class="mw-parser-output"><div class="interwikiextract">' .
			$escape( $preview['text'] ) . '</div><p>' . $label .
			'<a class="external text" href="' . $escape( $articleUrl ) . '">' . $source . '</a>' .
			' <small>(<a href="https://creativecommons.org/licenses/by-sa/4.0/">CC BY-SA 4.0</a>)</small></p></div>';
	}
}
