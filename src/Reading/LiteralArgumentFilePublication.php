<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache;
use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\WikiMap\WikiMap;
use Wikimedia\Rdbms\IDBAccessObject;

/**
 * Request-local original publication evidence, not a ParserCache stamp.
 * Construct only from the actual output hook or a strictly current,
 * authenticated original class HTML entry. Never serialize this object.
 */
final class LiteralArgumentFilePublication {
	private function __construct(
		private readonly string $page,
		private readonly array $identity,
		private readonly array $review,
		private readonly array $stamp,
		private readonly array $sources,
		private readonly ?array $derived = null
	) {}

	private static function publicSource(int $page, int $revision): ?string {
		$record = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById(
			$revision, IDBAccessObject::READ_LATEST);
		if (!$record || (int)$record->getPageId() !== $page || $record->getVisibility() !== 0) { return null; }
		$content = $record->getContent(SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC);
		return $content instanceof WikitextContent && !$content->isRedirect() ? $content->getText() : null;
	}

	/** The actual OutputPage metadata already contains onLanguageLinks results. */
	public static function hasNoLanguageLinks(object $out): bool {
		return method_exists($out, 'getLanguageLinks') && $out->getLanguageLinks() === [];
	}

	public static function capture($config, object $out, object $output, string $page, array $identity,
		?array $sources): ?self {
		try {
			$review = LiteralFileReplayReview::publication($config, $identity, 'html');
			$title = $out->getTitle();
			if ($review === null || !$title instanceof Title || $title->getNamespace() !== NS_MAIN ||
				$title->getPrefixedDBkey() !== $page || !self::hasNoLanguageLinks($out) ||
				!self::hasNoLanguageLinks($output) || !$output->isCacheable() ||
				$output->getCacheRevisionId() !== $identity['revision']) {
				return null;
			}
			$p = $review['publication'];
			$stamp = $output->getExtensionData(GraphRenderCache::DATA_KEY);
			if (!is_array($stamp) || ($stamp['reason'] ?? null) !== 'page-view' ||
				($stamp['contract'] ?? null) !== $p['graph_contract'] ||
				LiteralArgumentFileClass::originalStatus($sources, $p['model'],
					$output->getModules(), $output->getModuleStyles()) !== 'original-witness-compatible') {
				return null;
			}
			$text = self::publicSource($identity['pageid'], $identity['revision']);
			if ($text === null || LiteralArgumentFileClass::sourceStatus('fr', $text) !== 'literal-candidate') {
				return null;
			}
			$model = self::publicSource($p['model']['pageid'], $p['model']['revision']);
			if ($model === null || !LiteralArgumentFileClass::modelMatches($model, $p['model_sha256'])) {
				return null;
			}
			return new self($page, $identity, $review, $stamp, $sources);
		} catch (\Throwable $error) { return null; }
	}

	/** Final output boundary after skin and extension hooks. */
	public function matchesFinalOutput(object $out): bool {
		try {
			$title = $out->getTitle();
			return $this->derived === null && $title instanceof Title &&
				$title->getNamespace() === NS_MAIN && $title->getPrefixedDBkey() === $this->page &&
				self::hasNoLanguageLinks($out);
		} catch (\Throwable $error) { return false; }
	}

	/**
	 * Called exclusively on a strictly admitted prewarmEntry(..., true).
	 * The original class seal supplies historical source evidence; no current
	 * parse or pilot seal may be substituted. A new fragment must use the
	 * current publication review and the same exact historical model.
	 */
	public static function fromStrictHtml($config, Title $title, array $entry, array $proof,
		string $exactVariant): ?self {
		try {
			$i = $entry['identity'];
			$page = $title->getPrefixedDBkey();
			$review = LiteralFileReplayReview::publication($config, $i, 'html');
			if ($review === null || $title->getNamespace() !== NS_MAIN ||
				($entry['variant'] ?? null) !== $exactVariant || isset($proof['profile']) ||
				!FilePublicationSeal::verifies($entry, 'html', WikiMap::getCurrentWikiId(),
					$page, $exactVariant, $config->get('SecretKey')) ||
				LiteralFileReplayReview::forAuthenticatedEntry($config, $entry, 'html', NS_MAIN) === null ||
				$entry['retention']['transclusions'] !== [$review['publication']['model']] ||
				$proof['stamp'] !== GraphHtmlCache::stampForEntry($entry) ||
				$proof['source_sha256'] !== $entry['reviewed_proof']['body_sha256'] ||
				$proof['expires'] !== $entry['expires'] || $entry['expires'] <= time()) {
				return null;
			}
			return new self($page, $i, $review, $proof['stamp'], $entry['retention']['transclusions'], $proof);
		} catch (\Throwable $error) { return null; }
	}

	/** Recheck the exact approval and provenance against the final new entry. */
	public function epochForEntry($config, array $entry, string $kind, string $page, ?array $sources): ?string {
		try {
			$i = $entry['identity'];
			if ($page !== $this->page || $sources !== $this->sources ||
				LiteralFileReplayReview::publication($config, $i, $kind) !== $this->review) { return null; }
			if ($kind === 'html') {
				if ($this->derived !== null || $i !== $this->identity ||
					($entry['reviewed_proof']['stamp'] ?? null) !== $this->stamp) { return null; }
			} elseif ($kind === 'reading' && $this->derived !== null) {
				foreach (['pageid', 'revision', 'touched', 'coreEpoch'] as $field) {
					if ($i[$field] !== $this->identity[$field]) { return null; }
				}
				$proof = $entry['metadata']['_graph_html'] ?? null;
				if (!is_array($proof) || isset($entry['metadata']['_graph_cache']) ||
					isset($proof['profile']) || $i['graphContract'] !== $this->identity['contract'] ||
					(string)$i['sourceEpoch'] !== $this->identity['epoch'] ||
					$entry['expires'] > $this->derived['expires']) { return null; }
				unset($proof['fragment_sha256']);
				if ($proof !== $this->derived) { return null; }
			} else { return null; }
			return $this->review['epoch'];
		} catch (\Throwable $error) { return null; }
	}
}
