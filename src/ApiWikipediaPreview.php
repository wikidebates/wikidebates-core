<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Api\ApiBase;
use MediaWiki\MediaWikiServices;
use Wikimedia\ParamValidator\ParamValidator;

/** Fetch one public article extract, only when requested by the hover client. */
final class ApiWikipediaPreview extends ApiBase {
	public function execute() {
		$params = $this->extractRequestParams();
		$language = $params['language'];
		$article = WikipediaPreview::normalizeArticle( $params['article'] );
		$this->getMain()->setCacheMode( 'private' );
		if ( $article === null ) {
			$this->dieWithError( [ 'apierror-invalidtitle', $params['article'] ], 'invalidtitle' );
		}

		$services = MediaWikiServices::getInstance();
		$cache = $services->getMainWANObjectCache();
		$key = $cache->makeGlobalKey( 'wikidebates', 'wikipedia-preview', '2', $language, sha1( $article ) );
		$preview = $cache->getWithSetCallback( $key, 86400,
			function ( $oldValue, &$ttl ) use ( $services, $language, $article ) {
				if ( $this->getUser()->pingLimiter( 'wikidebateswikipediapreview' ) ) {
					$this->dieWithError( 'apierror-ratelimited', 'ratelimited' );
				}
				$body = $services->getHttpRequestFactory()->get(
					WikipediaPreview::requestUrl( $language, $article ), [
						'timeout' => 4,
						'connectTimeout' => 2,
						'followRedirects' => false,
						'userAgent' => 'Wikidebates/1.0 (https://fr.wikidebates.org/; https://github.com/wikidebates/wikidebates-core)'
					], __METHOD__
				);
				$result = is_string( $body ) ? WikipediaPreview::decodeResponse( $body ) : null;
				if ( $result === null ) {
					// Briefly suppress repeated failures; do not cache them as missing articles.
					$ttl = 30;
					return [ 'unavailable' => true ];
				}
				if ( !$result ) {
					$ttl = 300;
				}
				return $result;
			}, [ 'lockTSE' => 10 ] );
		if ( !is_array( $preview ) || isset( $preview['unavailable'] ) ) {
			$this->dieWithError( 'wikidebates-wikipedia-preview-unavailable', 'unavailable' );
		}
		$this->getResult()->addValue( null, $this->getModuleName(), [
			'html' => WikipediaPreview::render( $language, $preview, $article )
		] );
	}

	public function getAllowedParams() {
		return [
			'language' => [ ParamValidator::PARAM_TYPE => [ 'fr', 'en' ], ParamValidator::PARAM_REQUIRED => true ],
			'article' => [ ParamValidator::PARAM_TYPE => 'string', ParamValidator::PARAM_REQUIRED => true ]
		];
	}
}
