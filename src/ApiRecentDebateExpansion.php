<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Api\ApiBase;
use MediaWiki\Extension\DebatePHP\DatabaseFailure;
use Wikimedia\ParamValidator\ParamValidator;

/** Bounded, public snapshot expansion. Never accepts wikitext or runs a parser. */
final class ApiRecentDebateExpansion extends ApiBase {

	public function execute() {
		$this->getMain()->setCacheMode( 'private' );
		$this->getMain()->setCacheMaxAge( 0 );
		$params = $this->extractRequestParams();
		try {
			$html = RecentDebatePortal::renderExpansion( $params['mode'], $params['ids'] );
		} catch ( \InvalidArgumentException $e ) {
			$this->dieWithError( 'wikidebates-debate-portal-invalid-filter', 'invalidsnapshot' );
		} catch ( \Throwable $e ) {
			DatabaseFailure::rethrow( $e );
			wfDebugLog( 'Wikidebates', 'Recent debate expansion failed: ' . get_class( $e ) );
			$this->dieWithError( 'wikidebates-debate-portal-unavailable', 'unavailable' );
		}
		$this->getResult()->addValue( null, $this->getModuleName(), [ 'html' => $html ] );
	}

	public function getAllowedParams() {
		return [
			'mode' => [
				ParamValidator::PARAM_TYPE => [ 'modified', 'created' ],
				ParamValidator::PARAM_REQUIRED => true,
			],
			'ids' => [
				ParamValidator::PARAM_TYPE => 'string',
				ParamValidator::PARAM_REQUIRED => true,
			],
		];
	}
}
