<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Api\ApiBase;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview;
use Wikimedia\ParamValidator\ParamValidator;

class ApiReadingFragment extends ApiBase {
	/**
	 * Invoked only by the reviewed external native ApiMain JSON boundary,
	 * after normal method, permission and printer setup checks. Ordinary
	 * execute() and internal API callers remain unchanged.
	 */
	public function tryWikidebatesReadingReplay(callable $serialize, callable $handoff): bool {
		if ($this->getMain()->isInternalMode() ||
			!InterlanguageReadingReplay::enabled($this->getConfig())) { return false; }
		$params = $this->extractRequestParams();
		$this->getMain()->setCacheMode('private');
		$this->getMain()->setCacheMaxAge(0);
		return InterlanguageReadingReplay::serve($this->getContext(), $params['page'],
			function (array $result) use ($serialize): string {
				if (!$this->getResult()->addValue(null, $this->getModuleName(), $result)) {
					throw new \RuntimeException('Reading result exceeds native API limit');
				}
				return $serialize();
			}, $handoff);
	}

	public function execute() {
		$params = $this->extractRequestParams();
		$this->getMain()->setCacheMode('private');
		if (GraphReadReview::enabled()) { $this->getMain()->setCacheMaxAge(0); }
		$preparation = null;
		try { $result = FragmentService::read($this->getContext(), $params['page'], $params['useskin'], null, $preparation, true, $params['publicfill']); }
		catch (\InvalidArgumentException $e) { $this->dieWithError('apierror-invalidtitle', 'invalidtitle'); }
		unset($result['_expires']);
		$this->getResult()->addValue(null, $this->getModuleName(), $result);
	}
	public function getAllowedParams() {
		return ['page' => [ParamValidator::PARAM_TYPE => 'string', ParamValidator::PARAM_REQUIRED => true],
			'useskin' => [ParamValidator::PARAM_TYPE => ['vector', 'minerva'], ParamValidator::PARAM_DEFAULT => 'vector'],
			'publicfill' => [ParamValidator::PARAM_TYPE => 'boolean', ParamValidator::PARAM_DEFAULT => false]];
	}
}
