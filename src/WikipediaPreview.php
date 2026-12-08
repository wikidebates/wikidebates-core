<?php

namespace MediaWiki\Extension\Wikidebates;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use MediaWiki\Extension\DebatePHP\MessageCatalog;

/** The public Wikipedia extract contract, without a MediaWiki parser or template. */
final class WikipediaPreview {
	public const MAX_RESPONSE_BYTES = 262144;

	// No remote attributes, links, CSS, executable elements, or resource loads.
	private const SAFE_TAGS = [
		'p', 'div', 'span', 'b', 'strong', 'i', 'em', 'small', 'sub', 'sup', 'br',
		'abbr', 'cite', 's', 'u', 'blockquote', 'ul', 'ol', 'li', 'dl', 'dt', 'dd',
		'bdi', 'bdo', 'ruby', 'rt', 'rp'
	];
	private const DROP_TAGS = [
		'script', 'style', 'template', 'svg', 'math', 'iframe', 'object', 'embed',
		'link', 'meta', 'head', 'form', 'input', 'button', 'textarea', 'select', 'noscript'
	];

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
			// InterwikiExtracts::getText() returns HTML unless plaintext is set.
			// Neither archived FR/EN template sets plaintext; retain rich extracts.
			'exintro' => 1,
			'exsentences' => 3,
			'exlimit' => 1,
			'redirects' => 1,
			'titles' => $article,
			'format' => 'json',
			'formatversion' => 2,
			// Identical anonymous GETs may reuse Wikimedia's edge cache.
			'maxage' => 60,
			'smaxage' => 60,
			'uselang' => 'content',
			'maxlag' => 5
		], '', '&', PHP_QUERY_RFC3986 );
	}

	/**
	 * A nonempty array is a public main-namespace extract; [] means no preview.
	 * Null means an upstream failure or unexpected response, not a missing article.
	 */
	public static function decodeResponse( string $body ): ?array {
		if ( strlen( $body ) > self::MAX_RESPONSE_BYTES ) {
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
		// Keep the legacy exsentences=3 request; TextExtracts only approximates
		// sentences for HTML. Sanitize the returned fragment on a
		// cold cache miss only, retaining the original paragraphs and emphasis.
		$html = self::sanitizeExtract( $page['extract'] );
		if ( $html === '' ) {
			return [];
		}
		return [ 'title' => $page['title'], 'html' => $html ];
	}

	private static function escape( string $value ): string {
		return htmlspecialchars( $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8' );
	}

	private static function sanitizeExtract( string $extract ): string {
		if ( trim( $extract ) === '' ) {
			return '';
		}
		$document = new DOMDocument();
		if ( !$document->loadHTML( '<!DOCTYPE html><html><head><meta charset="UTF-8"></head><body>' .
			$extract . '</body></html>', LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_COMPACT ) ) {
			return '';
		}
		$body = $document->getElementsByTagName( 'body' )->item( 0 );
		$html = $body ? self::safeChildren( $body, 0 ) : '';
		$visible = html_entity_decode( strip_tags( $html ), ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		return preg_match( '/[^\s\p{Z}]/u', $visible ) === 1 ? trim( $html ) : '';
	}

	private static function safeChildren( DOMNode $parent, int $depth ): string {
		if ( $depth >= 64 ) {
			return '';
		}
		$html = '';
		foreach ( $parent->childNodes as $node ) {
			if ( $node instanceof DOMText ) {
				$html .= self::escape( $node->nodeValue );
			} elseif ( $node instanceof DOMElement ) {
				$tag = strtolower( $node->tagName );
				if ( in_array( $tag, self::DROP_TAGS, true ) ) {
					continue;
				}
				if ( $tag === 'br' ) {
					$html .= '<br>';
					continue;
				}
				$children = self::safeChildren( $node, $depth + 1 );
				$html .= in_array( $tag, self::SAFE_TAGS, true ) ?
					'<' . $tag . '>' . $children . '</' . $tag . '>' : $children;
			}
		}
		return $html;
	}

	public static function render( string $language, array $preview, string $requestedArticle ): string {
		if ( !$preview || !in_array( $language, [ 'fr', 'en' ], true ) ) {
			return '';
		}
		$articleUrl = 'https://' . $language . '.wikipedia.org/wiki/' .
			rawurlencode( str_replace( ' ', '_', $requestedArticle ) );
		$source = MessageCatalog::plainMessage( 'wikidebates-wikipedia-preview-name', $language );
		$label = MessageCatalog::plainMessage( 'wikidebates-wikipedia-preview-source', $language );
		$link = '<a class="external text" href="' . self::escape( $articleUrl ) . '">' .
			self::escape( $source ) . '</a>';
		$licenseLabel = self::escape( MessageCatalog::plainMessage( 'wikidebates-wikipedia-preview-license', $language ) );
		// The visible source stays compact; retain the license and modification notice
		// in an explicitly labelled, keyboard-accessible link.
		$license = '<small><a class="wk-wikipedia-license" rel="license" href="https://creativecommons.org/licenses/by-sa/4.0/"' .
			' title="' . $licenseLabel . '" aria-label="' . $licenseLabel . '">ⓘ</a></small>';
		// The source message is escaped before inserting the generated article link.
		// Only the previously sanitized, versioned cache payload is rendered.
		return '<div class="mw-parser-output"><div class="interwikiextract">' .
			$preview['html'] . '</div><p>' . str_replace( '$1', $link, self::escape( $label ) ) .
			' ' . $license . '</p></div>';
	}
}
