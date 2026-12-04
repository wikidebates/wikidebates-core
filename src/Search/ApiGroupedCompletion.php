<?php

namespace MediaWiki\Extension\Wikidebates\Search;

use MediaWiki\Api\ApiBase;
use MediaWiki\Api\ApiResult;
use Wikimedia\ParamValidator\ParamValidator;

final class ApiGroupedCompletion extends ApiBase {
	public function execute() {
		$this->getMain()->setCacheMode( 'private' );
		if ( !$this->getConfig()->get( 'WikidebatesNativeSearchEnabled' ) ) {
			$this->dieWithError( 'wikidebates-native-search-disabled', 'disabled' );
		}
		$params = $this->extractRequestParams();
		$result = GroupedCompletion::find( $this->getContext(), $params['q'], $params['limit'] );
		foreach ( [ 'debates', 'arguments' ] as $group ) {
			ApiResult::setArrayType( $result[$group], 'array' );
			ApiResult::setIndexedTagName( $result[$group], 'page' );
		}
		$this->getResult()->addValue( null, $this->getModuleName(), $result );
	}

	public function getAllowedParams() {
		return [
			'q' => [ ParamValidator::PARAM_TYPE => 'string', ParamValidator::PARAM_REQUIRED => true ],
			'limit' => [ ParamValidator::PARAM_TYPE => 'integer', ParamValidator::PARAM_DEFAULT => 5 ],
		];
	}
}
