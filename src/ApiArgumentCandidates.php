<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Api\ApiBase;
use Wikimedia\ParamValidator\ParamValidator;

final class ApiArgumentCandidates extends ApiBase {
	public function execute() {
		$this->getMain()->setCacheMode( 'private' );
		$params = $this->extractRequestParams();
		$parent = ArgumentCandidates::parent( $this->getContext(), $params['parent'], $params['relation'] );
		if ( $parent === null ) {
			$this->dieWithError( 'wikidebates-addargument-invalid-context', 'invalidcontext' );
		}
		$result = ArgumentCandidates::find( $this->getContext(), $params['q'], $parent );
		if ( $result['exact'] === null ) {
			unset( $result['exact'] );
		}
		foreach ( [ 'similar', 'additionalSimilar' ] as $key ) {
			if ( isset( $result[$key] ) ) {
				\MediaWiki\Api\ApiResult::setArrayType( $result[$key], 'array' );
				\MediaWiki\Api\ApiResult::setIndexedTagName( $result[$key], 'argument' );
			}
		}
		$this->getResult()->addValue( null, $this->getModuleName(), $result );
	}

	public function getAllowedParams() {
		return [
			'parent' => [ ParamValidator::PARAM_TYPE => 'integer', ParamValidator::PARAM_REQUIRED => true ],
			'relation' => [ ParamValidator::PARAM_TYPE => 'string', ParamValidator::PARAM_REQUIRED => true ],
			'q' => [ ParamValidator::PARAM_TYPE => 'string', ParamValidator::PARAM_REQUIRED => true ],
		];
	}
}
