<?php

namespace MediaWiki\Extension\Wikidebates\Bibliography;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiResult;
use Wikimedia\ParamValidator\ParamValidator;

final class ApiReferenceSearch extends ApiBase {
	public function execute() {
		$this->getMain()->setCacheMode( 'private' );
		$params = $this->extractRequestParams();
		$results = ReferenceIndex::search( $params['q'], $params['field'], $this->getUser() );
		ApiResult::setArrayType( $results, 'array' );
		ApiResult::setIndexedTagName( $results, 'reference' );
		$this->getResult()->addValue( null, $this->getModuleName(), [ 'results' => $results ] );
	}

	public function getAllowedParams() {
		return [
			'q' => [ ParamValidator::PARAM_TYPE => 'string', ParamValidator::PARAM_REQUIRED => true ],
			'field' => [ ParamValidator::PARAM_TYPE => [ 'work', 'article' ], ParamValidator::PARAM_DEFAULT => 'work' ],
		];
	}
}
