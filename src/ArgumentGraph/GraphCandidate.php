<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Content\WikitextContent;
use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;
use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Parser\ParserOutputLinkTypes;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Revision\SlotRecord;
use MediaWiki\Title\Title;
use MediaWiki\Utils\MWTimestamp;
use Wikimedia\Rdbms\IDBAccessObject;

/** An audit-only snapshot, not an authoritative or globally complete graph. */
final class GraphCandidate {
	public const NO_NATIVE_CALL = 0;
	public const NO_CALL_STATUS = 'nonargument-candidate';
	// Reserved non-expiring value in the existing BIGINT/INTEGER column.
	// This describes literal relation evidence, not a ParserOutput or reader lease.
	public const LITERAL_VALID_UNTIL = PHP_INT_MAX;

	private function __construct(
		public readonly Title $title,
		public readonly array $identity,
		public readonly array $dependencies,
		public readonly int $validUntil,
		public readonly string $language,
		public readonly int $kind,
		public readonly array $edges,
		public readonly bool $reused = false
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

	/**
	 * An independently understood canonical root depends only on the
	 * actual wrapper and relation serializers. Never inspect a citation,
	 * summary or other editorial model to establish outgoing relations.
	 * The full native parser remains the fallback for unknown relations.
	 */
	private static function relationInput( string $source, string $language ): ?array {
		if ( GraphReadReview::configuredContract( $language ) === null ) {
			return null;
		}
		$relations = GraphLiteralEvidence::relationSource( $source, $language );
		if ( $relations === null ) {
			return null;
		}
		$models = GraphLiteralEvidence::staticModels( $relations, $language );
		if ( !$models ) {
			return null;
		}
		$titles = [];
		foreach ( $models as $model ) {
			$titles[$model] = Title::makeTitle( NS_TEMPLATE, str_replace( ' ', '_', $model ) );
		}
		$observed = AnonymousCacheSafety::forTitles( $titles );
		$dependencies = $hashes = [];
		foreach ( $titles as $model => $title ) {
			$identity = $observed[$model]['identity'] ?? null;
			$content = $identity === null ? null : self::publicContent( $identity['pageId'], $identity['revisionId'] );
			if ( !$content || $content->isRedirect() ||
				!GraphLiteralEvidence::verifyDefinition( $language, $model, $content->getText() ) ) {
				return null;
			}
			$key = $title->getDBkey();
			$dependencies[$key] = [
				'namespace' => NS_TEMPLATE, 'title' => $key, 'page' => $identity['pageId'],
				'revision' => $identity['revisionId'], 'fingerprint' => $identity['fingerprint'],
			];
			$hashes[NS_TEMPLATE . ':' . $key] = hash( 'sha256', $content->getText() );
		}
		ksort( $dependencies, SORT_STRING );
		return [
			'source' => $relations, 'projection' => GraphLiteralEvidence::project( $relations, $language ),
			'dependencies' => array_values( $dependencies ), 'hashes' => $hashes,
		];
	}

	/**
	 * A neutral native save needs only the supplied actual source and the
	 * previous graph projection. Do not fetch the uncommitted new revision
	 * again or resolve every target: independent target mutations have their
	 * own capture tokens. Verify the canonical relation models and actual
	 * stored rows; a candidate's observation revision is not a relation.
	 */
	public static function literalRelationsUnchanged( Title $title, object $state, array $edges,
		string $source, string $language ): bool {
		if ( $state->wagp_status !== 'candidate' || $state->wagp_format !== GraphStore::RELATION_FORMAT ||
			$state->wagp_language !== $language || $state->wagp_title !== $title->getDBkey() ||
			$state->wagp_edges_hash !== GraphStore::edgeHash( $edges ) ) {
			return false;
		}
		$relation = self::relationInput( $source, $language );
		if ( $relation === null ) {
			return false;
		}
		$stored = self::publicContent( (int)$state->wagp_page, (int)$state->wagp_revision );
		return $stored && !$stored->isRedirect() &&
			GraphLiteralEvidence::sameRelations( GraphLiteralEvidence::project( $stored->getText(), $language ),
				$relation['projection'] ) &&
			GraphLiteralEvidence::agrees( $relation['projection'], (int)$state->wagp_kind, $edges, [ self::class, 'normalize' ] );
	}

	/**
	 * Revalidate a previously reviewed literal projection from source bytes.
	 * For a new revision compare both complete static sources and their
	 * ordered relations. The current model identities, definitions and target
	 * resolutions must still agree. Once independently revalidated, this
	 * relation evidence has no clock expiry, even if the old ParserOutput
	 * observation expired. For an unchanged source outside that static
	 * witness, retain its existing finite observation only while all its
	 * dependency identities still match. Neither path renews a parser lease.
	 */
	public static function reuseReviewed( Title $title, object $state, array $oldEdges,
		bool $allowLiteralDelta = false ): ?array {
		$language = MediaWikiServices::getInstance()->getContentLanguage()->getCode();
		$config = AutoParentLink::supportedConfig( $language );
		$identity = AnonymousCacheSafety::forTitle( $title );
		if ( !$config || !$identity || $state->wagp_status !== 'candidate' ||
			$state->wagp_format !== GraphStore::RELATION_FORMAT || $state->wagp_language !== $language ||
			(int)$state->wagp_page !== $identity['pageId'] ||
			$state->wagp_title !== $title->getDBkey() ||
			(int)$state->wagp_valid_until < 1 ||
			$state->wagp_edges_hash !== GraphStore::edgeHash( $oldEdges ) ) {
			return null;
		}
		$sameRevision = (int)$state->wagp_revision === $identity['revisionId'];
		// A touch changes article-cache identity, not the literal source.
		// Recheck current public bytes and the complete old relation rows
		// below instead of requiring a previous presentation fingerprint.
		$content = self::publicContent( $identity['pageId'], $identity['revisionId'] );
		if ( !$content || $content->isRedirect() ) {
			return null;
		}
		$source = $content->getText();
		$relation = self::relationInput( $source, $language );
		if ( $relation !== null ) {
			$literal = $relation['projection'];
			$previous = $sameRevision ? $content : self::publicContent( $identity['pageId'], (int)$state->wagp_revision );
			$prior = $previous && !$previous->isRedirect() ?
				GraphLiteralEvidence::project( $previous->getText(), $language ) : null;
			// A request-local directional observation may compare a real
			// literal delta. Independently validate the old rows against
			// their saved source; never authorize a changed source kind.
			if ( $prior === null || $prior['kind'] !== ( $literal['kind'] ?? null ) ||
				( !$allowLiteralDelta && !GraphLiteralEvidence::sameRelations( $prior, $literal ) ) ||
				!GraphLiteralEvidence::agrees( $prior, (int)$state->wagp_kind, $oldEdges, [ self::class, 'normalize' ] ) ) {
				return null;
			}
			$rows = RelationRows::build( $literal, $language, [ self::class, 'normalize' ],
				static fn ( string $key ): array => self::lookupTarget( $key, $config ) );
			if ( $rows === null ) {
				return null;
			}
			$candidate = new self( $title, $identity, $relation['dependencies'], self::LITERAL_VALID_UNTIL,
				$language, $rows['kind'], $rows['edges'], true );
			if ( !$candidate->sourceStillCurrent() || !$candidate->targetsStillCurrent() ) {
				return null;
			}
			return [ 'status' => 'candidate', 'origin' => 'reviewed-reuse', 'candidate' => $candidate,
				'template_evidence' => [ 'status' => 'agrees', 'calls' => 0, 'hashes' =>
					$relation['hashes'] + [ NS_MAIN . ':' . $title->getDBkey() => hash( 'sha256', $source ) ] ] ];
		}
		// The early reader never reconstructs dynamic inputs or parses a source.
		if ( $allowLiteralDelta ) {
			return null;
		}
		$models = GraphLiteralEvidence::staticModels( $source, $language );
		$literal = GraphLiteralEvidence::project( $source, $language );
		$validUntil = $models === null ? (int)$state->wagp_valid_until : self::LITERAL_VALID_UNTIL;
		if ( $models === null && ( !$sameRevision || $state->wagp_fingerprint !== $identity['fingerprint'] ||
			$validUntil <= MWTimestamp::time() || $validUntil === self::LITERAL_VALID_UNTIL ) ) {
			// Unknown dynamic input cannot renew or move a previous parser
			// observation to a different source revision.
			return null;
		}
		if ( !$literal || !GraphLiteralEvidence::agrees( $literal, (int)$state->wagp_kind, $oldEdges,
			[ self::class, 'normalize' ] ) ) {
			return null;
		}
		if ( !$sameRevision ) {
			$previous = self::publicContent( $identity['pageId'], (int)$state->wagp_revision );
			if ( !$previous || $previous->isRedirect() ||
				GraphLiteralEvidence::staticModels( $previous->getText(), $language ) !== $models ||
				GraphLiteralEvidence::project( $previous->getText(), $language ) !== $literal ) {
				return null;
			}
		}
		$dependencies = json_decode( $state->wagp_dependencies, true );
		if ( !is_array( $dependencies ) || !array_is_list( $dependencies ) || !$dependencies ||
			( $models !== null && count( $dependencies ) !== count( $models ) ) ) {
			return null;
		}
		$remaining = $models === null ? [] : array_fill_keys( $models, true );
		$hashes = [ NS_MAIN . ':' . $title->getDBkey() => hash( 'sha256', $source ) ];
		foreach ( $dependencies as &$dep ) {
			if ( !is_array( $dep ) || ( $dep['namespace'] ?? null ) !== NS_TEMPLATE ||
				!is_string( $dep['title'] ?? null ) || !is_int( $dep['page'] ?? null ) ||
				!is_int( $dep['revision'] ?? null ) || !is_string( $dep['fingerprint'] ?? null ) ) {
				return null;
			}
			$name = str_replace( '_', ' ', $dep['title'] );
			if ( ( $models !== null && !isset( $remaining[$name] ) ) || $dep['page'] < 1 || $dep['revision'] < 1 ) {
				return null;
			}
			unset( $remaining[$name] );
			$model = self::publicContent( $dep['page'], $dep['revision'] );
			if ( !$model || $model->isRedirect() ||
				( $models !== null && !GraphLiteralEvidence::verifyStaticDefinition( $language, $name, $model->getText() ) ) ) {
				return null;
			}
			// Model documentation or a touch can change its ordinary
			// revision/fingerprint without changing its relation definition.
			// Independently verify the current definition, then record its
			// current identity, not the previous presentation metadata.
			$current = AnonymousCacheSafety::forTitle( Title::makeTitle( NS_TEMPLATE, $dep['title'] ) );
			if ( $models === null && ( !$current || $current['pageId'] !== $dep['page'] ||
				$current['revisionId'] !== $dep['revision'] || $current['fingerprint'] !== $dep['fingerprint'] ) ) {
				return null;
			}
			$currentModel = $current === null ? null :
				( $current['pageId'] === $dep['page'] && $current['revisionId'] === $dep['revision'] ?
					$model : self::publicContent( $current['pageId'], $current['revisionId'] ) );
			if ( !$currentModel || $currentModel->isRedirect() ||
				( $models !== null && !GraphLiteralEvidence::verifyStaticDefinition( $language, $name, $currentModel->getText() ) ) ) {
				return null;
			}
			$dep['page'] = $current['pageId'];
			$dep['revision'] = $current['revisionId'];
			$dep['fingerprint'] = $current['fingerprint'];
			$hashes[NS_TEMPLATE . ':' . $dep['title']] = hash( 'sha256', $currentModel->getText() );
		}
		unset( $dep );
		$rows = RelationRows::build( $literal, $language, [ self::class, 'normalize' ],
			static fn ( string $key ): array => self::lookupTarget( $key, $config ) );
		if ( $rows === null ) {
			return null;
		}
		$candidate = new self( $title, $identity, $dependencies, $validUntil,
			$language, $rows['kind'], $rows['edges'], true );
		if ( !$candidate->sourceStillCurrent() || !$candidate->targetsStillCurrent() ) {
			return null;
		}
		return [ 'status' => 'candidate', 'origin' => 'reviewed-reuse', 'candidate' => $candidate,
			'template_evidence' => [ 'status' => 'agrees', 'calls' => 0, 'hashes' => $hashes ] ];
	}

	/** Reused candidates can only be constructed by the bounded reviewed path. */
	public static function preparedProjection( array $source ): bool {
		$candidate = $source['candidate'] ?? null;
		return $candidate instanceof self &&
			( $source['origin'] ?? null ) === ( $candidate->reused ? 'reviewed-reuse' : 'private-projection' );
	}

	/** Compatible convenience wrapper; diagnostics are provided by inspect(). */
	public static function capture( Title $title ): ?self {
		return self::inspect( $title )['candidate'] ?? null;
	}

	/**
	 * Cache-only by default. Explicit maintenance can opt into a private
	 * projection parse; forcePrivate explicitly skips even a usable
	 * ParserCache entry. Neither mode publishes its ParserOutput or invokes
	 * a full native renderer here. Other installed parser hooks still run
	 * normally. This does NOT bypass revision/blob/template caches.
	 */
	public static function inspect( Title $title, bool $parseMissing = false, bool $forcePrivate = false,
		bool $traceTemplates = false ): array {
		if ( $traceTemplates && !$forcePrivate ) {
			throw new \InvalidArgumentException( 'Template witness requires private reconstruction' );
		}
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
		// Old ordinary ParserOutput entries may have reused an identical
		// argument-template expansion. Refuse obvious repeated direct
		// wrappers before accepting a cached candidate. This lexical check
		// is not a proof about arbitrary nested or dynamic calls.
		$nativeRoots = self::directNativeRoots( $content->getText(), $config );
		if ( !$forcePrivate ) {
			$options = ParserOptions::newFromAnon();
			$options->setRenderReason( 'wikidebates-argument-map' );
			$output = $services->getParserCache()->get( $page, $options );
			$result = $nativeRoots > 1 ?
				[ 'status' => 'ambiguous-source', 'origin' => 'parser-cache' ] :
				self::fromOutput( $title, $identity, $language, $config, $options, $output, 'parser-cache' );
			if ( !$parseMissing || $result['status'] === 'candidate' ) {
				return $result;
			}
		}

		// Avoid parsing a stale or newly hidden source. Use fresh anonymous
		// options because the failed cache lookup may have used its options.
		if ( AnonymousCacheSafety::forTitle( $title ) !== $identity ) {
			return [ 'status' => 'changed-observation', 'origin' => 'none' ];
		}
		$options = ParserOptions::newFromAnon();
		$options->setRenderReason( 'wikidebates-argument-map' );
		$trace = $traceTemplates ? new GraphTemplateEvidence() : null;
		$trace?->attach( $options );
		$relation = self::relationInput( $content->getText(), $language );
		try {
			$output = ArgumentMapProjection::parse( $relation['source'] ?? $content->getText(),
				$title, $identity['revisionId'], $options );
		} catch ( \InvalidArgumentException $e ) {
			// A malformed native function invocation is not an empty list.
			// Do not return source or exception text in aggregate reports.
			return [ 'status' => 'projection-error', 'origin' => 'private-projection' ];
		}
		$result = self::fromOutput( $title, $identity, $language, $config, $options, $output, 'private-projection', $nativeRoots );
		if ( $relation !== null && isset( $result['candidate'] ) ) {
			// The separate native parse of the relation-only input must
			// agree with the independent literal witness and exact models.
			$candidate = $result['candidate'];
			$dependencies = $candidate->dependencies;
			usort( $dependencies, static fn ( array $a, array $b ): int => strcmp( $a['title'], $b['title'] ) );
			if ( $dependencies !== $relation['dependencies'] ||
				!GraphLiteralEvidence::agrees( $relation['projection'], $candidate->kind,
					$candidate->edges, [ self::class, 'normalize' ] ) ) {
				return [ 'status' => 'relation-witness-disagrees', 'origin' => 'private-projection' ];
			}
			$result['candidate'] = new self( $title, $identity, $dependencies, self::LITERAL_VALID_UNTIL,
				$language, $candidate->kind, $candidate->edges );
		}
		if ( $trace !== null && isset( $result['candidate'] ) ) {
			$evidence = $trace->finish( $options, $result['candidate']->dependencies );
			if ( $evidence['status'] !== 'agrees' ) {
				return [ 'status' => 'template-evidence-' . $evidence['status'], 'origin' => 'private-projection' ];
			}
			// Include the exact source bytes passed to the private parser,
			// not only its later revision-service representation.
			$key = NS_MAIN . ':' . $title->getDBkey();
			$hash = hash( 'sha256', $content->getText() );
			if ( isset( $evidence['hashes'][$key] ) && $evidence['hashes'][$key] !== $hash ) {
				return [ 'status' => 'template-evidence-source-conflict', 'origin' => 'private-projection' ];
			}
			$evidence['hashes'][$key] = $hash;
			$result['template_evidence'] = $evidence;
		}
		return $result;
	}

	private static function directNativeRoots( string $source, array $config ): int {
		$count = 0;
		foreach ( TemplateSyntax::templates( $source ) as $template ) {
			$name = $template['name'];
			if ( preg_match( '/^#(?:argument|debate)\s*:/i', $name ) ) {
				$count++;
				continue;
			}
			$title = Title::newFromText( $name, NS_TEMPLATE );
			if ( $title && !$title->isExternal() && $title->getNamespace() === NS_TEMPLATE &&
				in_array( $title->getDBkey(), [ $config['argumentTemplate'], $config['debateTemplate'] ], true ) ) {
				$count++;
			}
		}
		return $count;
	}

	private static function fromOutput( Title $title, array $identity, string $language, array $config,
		ParserOptions $options, ParserOutput|false|null $output, string $origin, int $nativeRoots = 0 ): array {
		$observed = [ 'origin' => $origin ];
		if ( !$output || $output->getCacheRevisionId() !== $identity['revisionId'] ) {
			return [ 'status' => 'no-current-parser-output' ] + $observed;
		}
		$projection = ArgumentMapProjection::inspectOutput( $output );
		$negative = $origin === 'private-projection' && $projection['status'] === 'no-native-call';
		if ( $origin === 'private-projection' && !$negative && $projection['status'] !== 'candidate' ) {
			return [ 'status' => $projection['status'] ] + $observed;
		}
		// An intended native wrapper that did not actually execute cannot
		// establish even a no-call observation (missing/changed template).
		if ( $negative && ( $nativeRoots > 0 || $output->getWarnings() ) ) {
			return [ 'status' => 'unverified-no-call' ] + $observed;
		}
		if ( $origin === 'private-projection' && $nativeRoots > 1 ) {
			return [ 'status' => 'ambiguous-source' ] + $observed;
		}
		if ( $output->expired( $identity['touched'] ) ) {
			return [ 'status' => 'no-current-parser-output' ] + $observed;
		}
		$validUntil = (int)wfTimestamp( TS_UNIX, $output->getCacheTime() ) + $output->getCacheExpiry();
		if ( $validUntil <= MWTimestamp::time() || !$options->isSafeToCache( $output->getUsedOptions() ) ) {
			return [ 'status' => 'expired-or-unsafe-parser-output' ] + $observed;
		}
		if ( !$negative && $projection['status'] !== 'candidate' ) {
			return [ 'status' => 'projection-unavailable' ] + $observed;
		}

		// A parser stopped by a resource limit may have produced just one
		// native call even though further calls exist. Do not stage that
		// partial observation. The hosting audit showed that reporting can
		// be disabled for ALL pages, not only no-call sources. Every
		// freshly reconstructed source now requires all five reports.
		// Cache-only observations remain staging diagnostics, not proof.
		$limitIssues = self::parserLimitIssues( $output->getLimitReportData(), $origin === 'private-projection' );
		if ( $limitIssues ) {
			return [ 'status' => 'parser-limit', 'parser_limit_issues' => $limitIssues ] + $observed;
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
				return [ 'status' => 'dependency-changed' ] + $observed;
			}
			$dependency['fingerprint'] = $actual['fingerprint'];
		}
		unset( $dependency );
		$rows = $negative ? [ 'kind' => self::NO_NATIVE_CALL, 'edges' => [] ] :
			RelationRows::build( $projection['data'], $language, [ self::class, 'normalize' ],
				static fn ( string $key ): array => self::lookupTarget( $key, $config ) );
		if ( $rows === null ) {
			return [ 'status' => 'invalid-projection' ] + $observed;
		}
		$candidate = new self( $title, $identity, $dependencies, $validUntil, $language, $rows['kind'], $rows['edges'] );
		if ( !$candidate->sourceStillCurrent() || !$candidate->targetsStillCurrent() ) {
			return [ 'status' => 'changed-observation' ] + $observed;
		}
		return [ 'status' => $negative ? self::NO_CALL_STATUS : 'candidate', 'candidate' => $candidate ] + $observed;
	}

	/**
	 * Preserve the conservative acceptance rule, but distinguish which
	 * report caused rejection. Return fixed reason codes, never raw report
	 * data, page names, template expansion text or arbitrary warning strings.
	 */
	private static function parserLimitIssues( array $data, bool $requireReports = false ): array {
		$issues = [];
		foreach ( [
			'limitreport-ppvisitednodes', 'limitreport-postexpandincludesize',
			'limitreport-templateargumentsize', 'limitreport-expansiondepth',
			'limitreport-expensivefunctioncount',
		] as $key ) {
			if ( !isset( $data[$key] ) ) {
				if ( $requireReports ) {
					$issues[$key] = 'missing-report';
				}
				continue;
			}
			$pair = $data[$key];
			if ( !is_array( $pair ) || count( $pair ) !== 2 ||
				!is_numeric( $pair[0] ?? null ) || !is_numeric( $pair[1] ?? null ) ) {
				$issues[$key] = 'malformed-report';
			} elseif ( $pair[1] < 0 || $pair[0] < 0 ) {
				$issues[$key] = 'negative-counter';
			} elseif ( $pair[1] > 0 && $pair[0] >= $pair[1] ) {
				$issues[$key] = $pair[0] == $pair[1] ? 'at-limit' : 'over-limit';
			} elseif ( $pair[1] == 0 && $pair[0] > 0 ) {
				$issues[$key] = 'positive-use-with-zero-limit';
			}
		}
		return $issues;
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
