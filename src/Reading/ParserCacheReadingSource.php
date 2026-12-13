<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Context\RequestContext;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\MediaWikiServices;
use MediaWiki\Page\WikiPage;
use MediaWiki\Title\Title;

/**
 * Canonical public fragment from an existing, currently admitted ParserOutput.
 * No ApiParse, no parser invocation, no caller-session substitution, no dirty
 * cache lookup. Native page-view provenance stays page-view provenance.
 */
final class ParserCacheReadingSource {
	public static function read(Title $title, WikiPage $page, array $identity): ?array {
		try {
			$services = MediaWikiServices::getInstance();
			$config = $services->getMainConfig();
			$hooks = $services->getHookContainer();
			// The native pipeline is public only with reviewed transformations.
			// MobileFrontend's known BeforeHTML handler is a skin presentation
			// transform, not part of this canonical reader body. A custom
			// provider or any other content transform requires separate review.
			if (!GraphRenderCache::enabled() || $config->get(FragmentService::SHARED_CONFIG) !== true ||
				$config->get('OutputPipelineStages') !== [] ||
				$hooks->isRegistered('ParserOutputPostCacheTransform') ||
				$hooks->isRegistered('MobileFrontendContentProvider') ||
				array_diff($hooks->getHandlerDescriptions('OutputPageBeforeHTML'),
					['MobileFrontendHooks::onOutputPageBeforeHTML']) ||
				array_diff($hooks->getHandlerDescriptions('ArticleParserOptions'),
					['MobileFrontendHooks::onArticleParserOptions']) ||
				\MediaWiki\Registration\ExtensionRegistry::getInstance()->isLoaded('ParserMigration') ||
				$title->getNamespace() !== NS_MAIN || $title->isRedirect() ||
				$title->getPageLanguage()->getCode() !== $config->get('LanguageCode') ||
				$services->getLanguageConverterFactory()->getLanguageConverter($title->getPageLanguage())->hasVariants()) {
				return null;
			}
			// MW 1.43 canonical options mean the anonymous user and content
			// language. Do not copy preferences, skin, tokens or cookies.
			$options = $page->makeParserOptions('canonical');
			$options->setRenderReason('page-view');
			$output = $services->getParserOutputAccess()->getCachedParserOutput($page, $options);
			if (!$output || !$output->hasText() || !$output->isCacheable() ||
				$output->getCacheRevisionId() !== (int)$identity['revision'] ||
				$output->expired((string)$identity['touched'])) {
				return null;
			}
			$stamp = $output->getExtensionData(GraphRenderCache::DATA_KEY);
			$expires = (int)wfTimestamp(TS_UNIX, $output->getCacheTime()) + $output->getCacheExpiry();
			// Do not infer sources from the current revision of any template.
			// A request-local native cache hit also needs the exact live proof.
			$sources = FileTransclusionWitness::capture($output);
			if ($expires <= time() || $sources === null ||
				!GraphRenderCache::admits($stamp, $title, (int)$identity['pageid'],
					(int)$identity['revision'], (string)$identity['touched'], 'page-view') ||
				!FileTransclusionWitness::stillPublic($sources)) {
				return null;
			}
			// Use MW's actual output pipeline (heading anchors, Cite, styles,
			// section links, etc.) on a clone in an extraneous public context.
			// No OutputPageBeforeHTML/skin/session-dependent transforms.
			$context = RequestContext::newExtraneousContext($title, [
				'action' => 'view', 'useskin' => 'vector', 'uselang' => $config->get('LanguageCode')
			]);
			$context->setLanguage($services->getContentLanguage());
			$context->setSkin($services->getSkinFactory()->makeSkin('vector'));
			$skin = $context->getSkin();
			$transformed = $output->runOutputPipeline($options, [
				'allowClone' => true, 'allowTOC' => true, 'injectTOC' => $skin->getOptions()['toc'],
				'enableSectionEditLinks' => false, 'userLang' => $services->getContentLanguage(),
				'skin' => $skin, 'includeDebugInfo' => false
			]);
			$html = FragmentExtractor::fromReviewedPage(
				'<div id="mw-content-text">' . $transformed->getContentHolderText() . '</div>');
			if ($html === '' || str_contains($html, 'data-pf-info-pending') ||
				preg_match('/<[^>]+\bnonce\s*=/i', $html) || $expires <= time()) {
				return null;
			}
			return [
				'html' => $html, 'title' => $title->getPrefixedText(), 'pageid' => (int)$identity['pageid'],
				'revid' => (int)$identity['revision'], 'source' => 'parser-cache', '_expires' => $expires,
				// Same page-view-derived envelope, with a distinct source
				// discriminator and the original ParserOutput source list.
				'_graph_html' => [
					'stamp' => $stamp, 'source_sha256' => hash('sha256', $output->getRawText()),
					'expires' => $expires, 'parser_output' => ['version' => 1, 'sources' => $sources]
				],
				'_file_transclusions' => $sources
			];
		} catch (\Throwable $error) {
			FragmentService::log($error);
			return null;
		}
	}
}
