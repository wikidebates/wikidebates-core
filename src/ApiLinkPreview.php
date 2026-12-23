<?php

namespace MediaWiki\Extension\Wikidebates;

use MediaWiki\Api\ApiBase;
use MediaWiki\Extension\DebatePHP\MessageCatalog;
use MediaWiki\Linker\Linker;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use SMW\DataItems\Property;
use SMW\DataItems\WikiPage;
use SMW\DataValueFactory;
use SMW\Localizer\Message;
use SMW\Services\ServicesFactory;
use Wikimedia\ParamValidator\ParamValidator;

/** One readable local page and one configured property; never accept arbitrary queries. */
final class ApiLinkPreview extends ApiBase {
	public function execute() {
		$raw = $this->extractRequestParams()['page'];
		$this->getMain()->setCacheMode('private');
		$title = preg_match('//u', $raw) && !str_contains($raw, "\0") ? Title::newFromText($raw) : null;
		if (!$title || $title->isExternal() || $title->getNamespace() < 0 || $title->getFragment() !== '') {
			$this->dieWithError(['apierror-invalidtitle', $raw], 'invalidtitle');
		}
		$html = $this->renderPreview($title);
		$this->getResult()->addValue(null, $this->getModuleName(), ['html' => $html]);
	}

	private function renderPreview(Title $title): string {
		if (!class_exists(ServicesFactory::class)) {
			return '';
		}
		$services = MediaWikiServices::getInstance();
		$title = $this->readableTarget($title, $services);
		if ($title === null) {
			return '';
		}

		$subject = WikiPage::newFromTitle($title);
		$store = ServicesFactory::getInstance()->getStore();
		// SMW can retain a semantic redirect until its deferred update finishes.
		// Never deliberately follow an obsolete semantic alias to a different page.
		if (!$store->getRedirectTarget($subject)->equals($subject)) {
			return '';
		}

		$propertyName = MessageCatalog::siteNames(
			$services->getContentLanguage()->getCode(), ['wk-prop-hover-content']
		)['wk-prop-hover-content'];
		$factory = DataValueFactory::getInstance();
		$definition = $factory->newPropertyValueByLabel($propertyName);
		$property = $definition->getDataItem();
		if (!$definition->isValid() || !$property instanceof Property ||
			$property->isInverse() || !$property->isUserDefined()) {
			return '';
		}

		// Exactly one subject/property lookup, without a query parser or result set.
		$items = $store->getPropertyValues($subject, $property);
		if (!$items) {
			return '';
		}

		// The single-column #show default in SMW is plainlist with short wiki
		// values. Reuse its native datatype formatter and localized separator;
		// do not escape stored markup as plain text or insert it as trusted HTML.
		$parseTitle = Title::newFromText('API');
		$contextPage = WikiPage::newFromTitle($parseTitle);
		$linker = ($GLOBALS['smwgQDefaultLinking'] ?? 'all') !== 'none' ? new Linker() : null;
		$values = [];
		foreach ($items as $item) {
			$value = $factory->newDataValueByItem($item, $property, false, $contextPage);
			if ($value->isValid()) {
				$values[] = $value->getShortText(SMW_OUTPUT_WIKI, $linker);
			}
		}
		$text = implode(Message::get('smw-format-list-value-separator'), $values);
		if (trim($text) === '') {
			return '';
		}

		$context = $this->getContext();
		$options = ParserOptions::newFromContext($context);
		$options->setRenderReason('api-parse');
		$options->setWrapOutputClass('mw-parser-output');
		$parser = $services->getParserFactory()->create();
		// Insert the formatted value at the same expansion stage as the old
		// parser function. Parsing it as input source could re-expand literal
		// template syntax stored in a value. The callback exists only on this
		// private, single-use parser; no public parser function is registered.
		$parser->setFunctionHook('wdlinkpreviewvalue', static fn () => $text);
		$output = $parser->parse('{{#wdlinkpreviewvalue:}}', $parseTitle, $options);
		return $output->runOutputPipeline($options, [
			'allowClone' => false, 'wrapperDivClass' => 'mw-parser-output',
			'userLang' => $context->getLanguage(), 'includeDebugInfo' => false
		])->getContentHolderText();
	}

	/** Check the live revision and read permission of every actual redirect target. */
	private function readableTarget(Title $title, MediaWikiServices $services): ?Title {
		$db = $services->getConnectionProvider()->getPrimaryDatabase();
		$seen = [];
		for ($hop = 0; $hop < 10; $hop++) {
			$key = $title->getPrefixedDBkey();
			if ($title->isExternal() || !$title->canExist() || $title->getNamespace() < 0 || isset($seen[$key])) {
				return null;
			}
			$seen[$key] = true;
			if (!$this->getContext()->getAuthority()->authorizeRead('read', $title)) {
				$this->dieWithError('apierror-permissiondenied', 'permissiondenied');
			}
			// READ_LATEST on a revision object can still reuse request-local
			// metadata. RevDel changes rev_deleted without changing page_latest.
			// Read one authoritative snapshot, not cached revision/redirect objects.
			$row = $db->newSelectQueryBuilder()
				->select(['page_is_redirect', 'rev_deleted', 'rd_namespace', 'rd_title', 'rd_interwiki'])
				->from('page')
				->join('revision', null, 'rev_id = page_latest AND rev_page = page_id')
				->leftJoin('redirect', null, 'rd_from = page_id')
				->where([
					'page_namespace' => $title->getNamespace(),
					'page_title' => $title->getDBkey()
				])
				->caller(__METHOD__)->fetchRow();
			if (!$row || ((int)$row->rev_deleted & RevisionRecord::DELETED_TEXT) !== 0) {
				return null;
			}
			if (!(int)$row->page_is_redirect) {
				return $title;
			}
			// Missing, external or inconsistent redirect metadata fails closed.
			if ($row->rd_namespace === null || $row->rd_title === null ||
				(string)$row->rd_interwiki !== '' || (int)$row->rd_namespace < 0) {
				return null;
			}
			$title = Title::makeTitleSafe((int)$row->rd_namespace, $row->rd_title);
			if (!$title) {
				return null;
			}
		}
		return null;
	}

	public function getAllowedParams() {
		return [
			'page' => [ParamValidator::PARAM_TYPE => 'string', ParamValidator::PARAM_REQUIRED => true]
		];
	}
}
