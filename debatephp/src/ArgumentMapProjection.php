<?php

namespace MediaWiki\Extension\DebatePHP;

use MediaWiki\Parser\Parser;
use MediaWiki\Parser\ParserOutput;

/**
 * One native list projection for page rendering and on-demand argument maps.
 * Preserve order, duplicate arguments and the displayed title exactly. Warnings
 * belong to the full article, not the map. No semantic read or write here.
 */
final class ArgumentMapProjection {
	public const DATA_KEY = 'wikidebates-argument-map-v1';
	private const MULTIPLE_KEY = 'wikidebates-argument-map-multiple-v1';

	/** @return array{left:array,right:array} */
	public static function items(Context $context, string $kind, array $args): array {
		$debate = $kind === 'debate';
		$keys = $debate ? ['pro-arguments', 'con-arguments'] : ['justifications', 'objections'];
		$result = [];
		foreach (['left', 'right'] as $i => $side) {
			$raw = NativeText::field($args[$keys[$i]] ?? null);
			if ($debate && $raw !== '') {
				$raw = $context->expandField($raw, 'debate.arguments.' . ($i === 0 ? 'pro' : 'con'));
			}
			$result[$side] = SerializedData::argumentItems($raw, !$debate);
		}
		return $result;
	}

	public static function compact(string $kind, string $language, array $left, array $right): array {
		$column = static fn(array $items): array => array_map(static fn(array $item): array =>
			['page' => $item['page'], 'title' => $item['title']], $items);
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

	public static function fromOutput(ParserOutput $output): array {
		if ($output->getExtensionData(self::MULTIPLE_KEY)) {
			return ['status' => 'multiple-or-no-native-call'];
		}
		return $output->getExtensionData(self::DATA_KEY) ?? ['status' => 'multiple-or-no-native-call'];
	}
}
