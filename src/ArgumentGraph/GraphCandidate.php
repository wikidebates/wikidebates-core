<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutputLinkTypes;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\Utils\MWTimestamp;
use Wikimedia\Rdbms\IDBAccessObject;

/** An audit-only snapshot, not an authoritative or globally complete graph. */
final class GraphCandidate {
	private function __construct(
		public readonly Title $title,
		public readonly array $identity,
		public readonly array $dependencies,
		public readonly int $validUntil,
		public readonly string $language,
		public readonly int $kind,
		public readonly array $edges
	) {
	}

	public static function normalize( string $raw ): ?string {
		$title = Title::newFromText( $raw );
		return $title && $title->getNamespace() === NS_MAIN && !$title->isExternal() &&
			$title->getFragment() === '' && $title->canExist() ? $title->getDBkey() : null;
	}

	private static function publicContent( int $id, int $revisionId ): ?WikitextContent {
		$revision = MediaWikiServices::getInstance()->getRevisionLookup()->getRevisionById(
			$revisionId, IDBAccessObject::READ_LATEST
		);
		if ( !$revision || $revision->getPageId() !== $id || $revision->getVisibility() !== 0 ) {
			return null;
		}
		$content = $revision->getContent( SlotRecord::MAIN, RevisionRecord::FOR_PUBLIC );
		return $content instanceof WikitextContent ? $content : null;
	}

	/** Read-only conservative target classification. Dynamic pages stay unverified. */
	private static function lookupTarget( string $key, array $config ): array {
		$title = Title::makeTitle( NS_MAIN, $key );
		$current = AnonymousCacheSafety::forTitles( [ $title ] )[0];
		if ( $current['status'] === 'missing' ) {
			return [ 'status' => 'missing' ];
		}
		if ( $current['status'] !== 'public' ) {
			return [ 'status' => 'unverified' ];
		}
		$id = $current['identity']['pageId'];
		$revision = $current['identity']['revisionId'];
		$observed = [ 'id' => $id, 'revision' => $revision ];
		$content = self::publicContent( $id, $revision );
		if ( !$content ) {
			return [ 'status' => 'unverified' ] + $observed;
		}
		if ( $content->isRedirect() ) {
			$target = $content->getRedirectTarget();
			return [
				'status' => 'redirect',
				'redirect' => $target && $target->getNamespace() === NS_MAIN && !$target->isExternal() &&
					$target->getFragment() === '' && $target->canExist() ? $target->getDBkey() : null,
			] + $observed;
		}
		$template = TemplateSyntax::parse( $content->getText() );
		$state = 'unverified';
		if ( $template && $template['start'] === 0 ) {
			$state = match ( $template['name'] ) {
				$config['argumentTemplate'] => 'argument',
				$config['debateTemplate'] => 'wrong-kind',
				default => 'unverified',
			};
		}
		return [ 'status' => $state ] + $observed;
	}

	/** Compatible convenience wrapper; diagnostics are provided by inspect(). */
	public static function capture( Title $title ): ?self {
		return self::inspect( $title )['candidate'] ?? null;
	}

	/** No private parser, semantic read, page edit or cache publication. */
	public static function inspect( Title $title ): array {
		if ( $title->getNamespace() !== NS_MAIN || $title->isExternal() ||
			$title->getFragment() !== '' || !$title->canExist() ) {
			return [ 'status' => 'invalid-title' ];
		}
		$title = Title::makeTitle( NS_MAIN, $title->getDBkey() );
		$services = MediaWikiServices::getInstance();
		$language = $services->getContentLanguage()->getCode();
		$config = AutoParentLink::supportedConfig( $language );
		if ( !$config ) {
			return [ 'status' => 'unsupported-language' ];
		}
		$identity = AnonymousCacheSafety::forTitle( $title );
		if ( !$identity ) {
			return [ 'status' => 'not-public' ];
		}
		$page = $services->getPageStore()->getPageById( $identity['pageId'], IDBAccessObject::READ_LATEST );
		if ( !$page || $page->getLatest() !== $identity['revisionId'] || $page->isRedirect() ) {
			return [ 'status' => 'source-changed-or-redirect' ];
		}
		$content = self::publicContent( $identity['pageId'], $identity['revisionId'] );
		if ( !$content || $content->isRedirect() ) {
			return [ 'status' => 'not-current-wikitext' ];
		}
		$options = ParserOptions::newFromAnon();
		$options->setRenderReason( 'wikidebates-argument-map' );
		$output = $services->getParserCache()->get( $page, $options );
		if ( !$output || $output->expired( $identity['touched'] ) ||
			$output->getCacheRevisionId() !== $identity['revisionId'] ) {
			return [ 'status' => 'no-current-parser-output' ];
		}
		$validUntil = (int)wfTimestamp( TS_UNIX, $output->getCacheTime() ) + $output->getCacheExpiry();
		if ( $validUntil <= MWTimestamp::time() ) {
			return [ 'status' => 'expired-parser-output' ];
		}
		$projection = ArgumentMapProjection::fromOutput( $output );
		if ( $projection['status'] !== 'candidate' ) {
			return [ 'status' => 'projection-unavailable' ];
		}

		// Track the identity of every transclusion, including missing templates.
		$dependencies = [];
		$titles = [];
		foreach ( $output->getLinkList( ParserOutputLinkTypes::TEMPLATE ) as $entry ) {
			$link = $entry['link'];
			$titles[] = Title::makeTitle( $link->getNamespace(), $link->getDBkey() );
			$dependencies[] = [
				'namespace' => $link->getNamespace(), 'title' => $link->getDBkey(),
				'page' => (int)$entry['pageid'], 'revision' => (int)$entry['revid'],
			];
		}
		$current = AnonymousCacheSafety::forTitles( $titles );
		foreach ( $dependencies as $i => &$dependency ) {
			$observation = $current[$i];
			if ( $dependency['page'] === 0 && $dependency['revision'] === 0 &&
				$observation['status'] === 'missing' ) {
				$dependency['fingerprint'] = 'missing';
				continue;
			}
			$actual = $observation['identity'] ?? null;
			if ( !$actual || $actual['pageId'] !== $dependency['page'] ||
				$actual['revisionId'] !== $dependency['revision'] ) {
				return [ 'status' => 'dependency-changed' ];
			}
			$dependency['fingerprint'] = $actual['fingerprint'];
		}
		unset( $dependency );
		$rows = RelationRows::build( $projection['data'], $language, [ self::class, 'normalize' ],
			static fn ( string $key ): array => self::lookupTarget( $key, $config ) );
		if ( $rows === null ) {
			return [ 'status' => 'invalid-projection' ];
		}
		$candidate = new self( $title, $identity, $dependencies, $validUntil, $language, $rows['kind'], $rows['edges'] );
		if ( !$candidate->sourceStillCurrent() || !$candidate->targetsStillCurrent() ) {
			return [ 'status' => 'changed-observation' ];
		}
		return [ 'status' => 'candidate', 'candidate' => $candidate ];
	}

	/** Source/dependency fence. Not a global coverage fence. */
	public function sourceStillCurrent(): bool {
		if ( $this->validUntil <= MWTimestamp::time() ||
			AnonymousCacheSafety::forTitle( $this->title ) !== $this->identity ) {
			return false;
		}
		$titles = array_map( static fn ( array $dep ): Title =>
			Title::makeTitle( $dep['namespace'], $dep['title'] ), $this->dependencies );
		$current = AnonymousCacheSafety::forTitles( $titles );
		foreach ( $this->dependencies as $i => $dependency ) {
			$actual = $current[$i]['status'] === 'missing' ? 'missing' :
				( $current[$i]['identity']['fingerprint'] ?? null );
			if ( $actual !== $dependency['fingerprint'] ) {
				return false;
			}
		}
		return true;
	}

	/** Recheck every consulted target identity, including absent titles and redirects. */
	public function targetsStillCurrent(): bool {
		$observations = RelationRows::targetObservations( $this->edges );
		if ( $observations === null ) {
			return false;
		}
		$titles = array_map( static fn ( array $entry ): Title =>
			Title::makeTitle( NS_MAIN, $entry['title'] ), $observations );
		return RelationRows::observationsMatch( $observations, AnonymousCacheSafety::forTitles( $titles ) );
	}
}
