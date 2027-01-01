<?php

namespace MediaWiki\Extension\DebatePHP;

use MediaWiki\MediaWikiServices;
use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOptions;
use MediaWiki\Parser\ParserOutput;
use MediaWiki\Title\Title;

/**
 * One native list projection for page rendering and on-demand argument maps.
 * Preserve order, duplicate arguments and displayed titles, apart from stray
 * edge LRM characters copied into title fields. Warnings
 * belong to the full article, not the map. No semantic read or write here.
 */
final class ArgumentMapProjection {
	public const DATA_KEY = 'wikidebates-argument-map-v3';
	private const MULTIPLE_KEY = 'wikidebates-argument-map-multiple-v3';

	/** @return array{left:array,right:array} */
	public static function items(Context $context, string $kind, array $args, bool $resolve = true): array {
		$debate = $kind === 'debate';
		$keys = $debate ? ['pro-arguments', 'con-arguments'] : ['justifications', 'objections'];
		$result = [];
		foreach (['left', 'right'] as $i => $side) {
			$raw = NativeText::field($args[$keys[$i]] ?? null);
			if ($debate && $raw !== '') {
				$raw = $context->expandField($raw, 'debate.arguments.' . ($i === 0 ? 'pro' : 'con'));
			}
			$result[$side] = SerializedData::argumentItems($raw, !$debate, true);
		}
		return $resolve && $context instanceof MediaWikiContext
			? $context->resolveArgumentDisplayedTitles( $result ) : $result;
	}

	/**
	 * Strip accidental left-to-right marks at field boundaries (often copied
	 * from MediaWiki lists). Do not alter internal bidi marks, joiners, accents
	 * or other intentional label text. No dependency on SMW normalization.
	 */
	private static function mapField(string $value): string {
		if (!str_contains($value, "\u{200E}")) {
			return $value;
		}
		return preg_replace('/\A\x{200E}+|\x{200E}+\z/u', '', $value) ?? $value;
	}

	public static function compact(string $kind, string $language, array $left, array $right): array {
		// Store origin, not a mutable canonical destination. Old map cache
		// entries cannot be reused under the new projection schema.
		$column = static fn( array $items ): array => array_map( static function ( array $item ): array {
			$page = self::mapField( $item['page'] );
			if ( ( $item['automaticTitle'] ?? false ) === true ) {
				$result = [ 'page' => $page, 'title' => $page ];
				// Do not introduce a redirect lookup by stripping unsafe marks.
				if ( $page === $item['page'] ) {
					$result['automaticTitle'] = true;
				}
				return $result;
			}
			return [ 'page' => $page, 'title' => self::mapField( $item['title'] ) ];
		}, $items );
		return ['kind' => $kind, 'language' => $language, 'left' => $column($left), 'right' => $column($right)];
	}

	/** Strip markers are parser-local tokens, not portable wikitext or cache data. */
	public static function isPortable(array $projection): bool {
		foreach (['left', 'right'] as $side) {
			foreach ($projection[$side] as $item) {
				foreach (['page', 'title'] as $key) {
					if (str_contains($item[$key], Parser::MARKER_PREFIX) ||
						str_contains($item[$key], Parser::MARKER_SUFFIX)) {
						return false;
					}
				}
			}
		}
		return true;
	}

	/**
	 * Record parser-owned data only. Do not write to a shared cache during
	 * expansion (the parse may be a preview, a historical revision or fail).
	 * Multiple invocations are ambiguous, even if their lists happen to match.
	 */
	public static function record(ParserOutput $output, array $projection): void {
		if ($output->getExtensionData(self::DATA_KEY) !== null) {
			$output->setExtensionData(self::MULTIPLE_KEY, true);
			return;
		}
		$output->setExtensionData(self::DATA_KEY, self::isPortable($projection)
			? ['status' => 'candidate', 'data' => $projection]
			: ['status' => 'strip-markers']);
	}

	/**
	 * Use a private, ordinary legacy parser so template expansion, strip
	 * markers, limits, option tracking and expiry keep MediaWiki semantics.
	 * Intercept only the two native render callbacks: no full argument/debate
	 * HTML, parent queries or native semantic annotations are generated.
	 * Other functions in the source still obey their normal parser contracts.
	 *
	 * A map used inside a projection is deliberately not evaluated recursively.
	 * Reject the entire candidate in that case, never cache a partial result.
	 */
	public static function parse(string $source, Title $title, int $revisionId, ParserOptions $options): ParserOutput {
		$parser = MediaWikiServices::getInstance()->getParserFactory()->create();
		// Parser::parse initializes the parser state; hooks are registered by the factory.
		foreach (['argument' => 'Argument', 'debate' => 'Debate'] as $kind => $module) {
			$parser->setFunctionHook($kind, static function(Parser $parser, $frame, array $nodes) use ($kind, $module): array {
				// Record every invocation: an empty cached transclusion expansion
				// must not hide a second call. Keep the v3 raw-title projection.
				$frame->setVolatile();
				$entry = isset($nodes[0]) ? trim($frame->expand($nodes[0]), NativeText::ASCII_WHITESPACE) : '';
				if ($entry !== '' && $entry !== 'render') {
					throw new \InvalidArgumentException('#' . $kind . ': expected render');
				}
				unset($nodes[0]);
				$context = new MediaWikiContext($parser, $frame, $nodes, false, null, $module);
				$args = $context->arguments();
				$items = self::items($context, $kind, $args, false);
				self::record($parser->getOutput(), self::compact($kind, $context->language($args),
					$items['left'], $items['right']));
				return ['', 'noparse' => true, 'isHTML' => false];
			}, Parser::SFH_OBJECT_ARGS);
		}
		$nestedMap = false;
		$parser->setFunctionHook('argumentmap', static function() use (&$nestedMap): array {
			$nestedMap = true;
			return ['', 'noparse' => true, 'isHTML' => false];
		}, Parser::SFH_OBJECT_ARGS);
		$started = wfTimestampNow();
		$output = $parser->parse($source, $title, $options, true, true, $revisionId);
		$output->setCacheTime($started);
		$output->setCacheRevisionId($revisionId);
		if (!$options->isSafeToCache($output->getUsedOptions())) {
			$output->updateCacheExpiry(0);
		}
		if ($nestedMap) {
			// Reject this projection, preserving any independent expiry veto for the caller.
			$output->setExtensionData(self::DATA_KEY, ['status' => 'nested-map', 'linkOnly' => $output->isCacheable()]);
			$output->updateCacheExpiry(0);
		}
		return $output;
	}

	/** Detailed staging diagnostic; the public v3 map contract is unchanged. */
	public static function inspectOutput( ParserOutput $output ): array {
		if ( $output->getExtensionData( self::MULTIPLE_KEY ) ) {
			return [ 'status' => 'multiple-native-calls' ];
		}
		return $output->getExtensionData( self::DATA_KEY ) ?? [ 'status' => 'no-native-call' ];
	}

	public static function fromOutput(ParserOutput $output): array {
		if ($output->getExtensionData(self::MULTIPLE_KEY)) {
			return ['status' => 'multiple-or-no-native-call'];
		}
		// An absent map permits a plain link. Multiple calls above remain ambiguous.
		return $output->getExtensionData(self::DATA_KEY) ??
			['status' => 'multiple-or-no-native-call', 'linkOnly' => $output->isCacheable()];
	}
}
