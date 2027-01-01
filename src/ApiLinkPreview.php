<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Api\ApiBase;
use MediaWiki\Title\Title;
use Wikimedia\ParamValidator\ParamValidator;

/** Compatibility endpoint for retired semantic link previews. */
final class ApiLinkPreview extends ApiBase {
	public function execute() {
		$raw = $this->extractRequestParams()['page'];
		$this->getMain()->setCacheMode('private');
		$title = preg_match('//u', $raw) && !str_contains($raw, "\0") ? Title::newFromText($raw) : null;
		if (!$title || $title->isExternal() || $title->getNamespace() < 0 || $title->getFragment() !== '') {
			$this->dieWithError(['apierror-invalidtitle', $raw], 'invalidtitle');
		}
		$this->getResult()->addValue(null, $this->getModuleName(), ['html' => '']);
	}

	public function getAllowedParams() {
		return [
			'page' => [ParamValidator::PARAM_TYPE => 'string', ParamValidator::PARAM_REQUIRED => true]
		];
	}
}
