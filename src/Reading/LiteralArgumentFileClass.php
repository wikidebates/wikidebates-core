<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;

/**
 * Conservative first scalable source class. A classification is evidence,
 * NOT approval to publish or replay any file. In particular it says nothing
 * about sources injected by skin hooks, messages or other output handlers.
 *
 * The exact reviewed template revision and the actual original ParserOutput
 * must be checked separately. Do not infer the original source list from a
 * later parse or the current templatelinks table.
 */
final class LiteralArgumentFileClass {
	public const NAME = 'fr-literal-argument-v1';
	private const MAX_BYTES = 65536;

	// Nonempty fields are deliberately narrower than the editorial schema.
	// An empty unsupported field is harmless only under the exact reviewed
	// direct-forwarding Argument model. Relation data and references require
	// another reviewed class, rather than a permissive wikitext regex.
	private const TEXT_FIELDS = [
		'nom', 'résumé', 'mots-clés', 'citations',
	];
	private const EMPTY_FIELDS = [
		'initialisation', 'avertissements-titre', 'avertissements-argument',
		'avertissements-résumé', 'avertissements-références',
		'références-bibliographiques', 'références-sitographiques',
		'références-vidéographiques', 'avertissements-justifications',
		'justifications', 'avertissements-objections', 'objections',
		'débat-détaillé', 'rubriques', 'interlangue', 'date-création',
	];

	/** Pure bounded classification of the entire saved wikitext, not a parser. */
	public static function sourceStatus(string $language, string $source): string {
		if ($language !== 'fr') { return 'unsupported-language'; }
		if (strlen($source) > self::MAX_BYTES || !preg_match('//u', $source)) {
			return 'invalid-source';
		}
		// Exact root and optional reviewed trailing indexing instruction.
		// Braces inside the root are refused even inside protected text.
		if (!preg_match('/\A[ \t\r\n]*\{\{Argument[ \t\r\n]*(\|[^{}]*)?\}\}[ \t\r\n]*(?:__NOINDEX__[ \t\r\n]*)?\z/uD',
			$source, $match)) {
			return 'root-or-nested-syntax';
		}
		$body = $match[1] ?? '';
		// Refuse any tag, bracket, magic word, encoded markup or URL syntax.
		// Plain punctuation and Unicode editorial text remain supported.
		if (preg_match('/[<>\[\]&\x00-\x08\x0B\x0C\x0E-\x1F\x7F]|__|:\/\/|(?:mailto|javascript|data):/iu', $body)) {
			return 'unreviewed-markup';
		}
		$seen = [];
		foreach ($body === '' ? [] : explode('|', substr($body, 1)) as $part) {
			$offset = strpos($part, '=');
			if ($offset === false) { return 'unnamed-field'; }
			$key = trim(substr($part, 0, $offset));
			$value = trim(substr($part, $offset + 1));
			if (!in_array($key, self::TEXT_FIELDS, true) && !in_array($key, self::EMPTY_FIELDS, true)) {
				return 'unknown-field';
			}
			if (isset($seen[$key])) { return 'duplicate-field'; }
			$seen[$key] = true;
			if ($value !== '' && in_array($key, self::EMPTY_FIELDS, true)) {
				return 'unreviewed-field';
			}
		}
		return 'literal-candidate';
	}

	/** Exact administrative model evidence, never approve an observed hash. */
	public static function modelMatches(string $source, string $expectedHash): bool {
		return strlen($source) <= self::MAX_BYTES &&
			preg_match('/\A[a-f0-9]{64}\z/D', $expectedHash) === 1 &&
			hash_equals($expectedHash, hash('sha256', $source)) &&
			GraphLiteralEvidence::verifyDefinition('fr', 'Argument', $source);
	}

	/**
	 * Pure check of the actual historical source manifest and actual output
	 * modules. Unknown modules/styles are not silently accepted. A missing
	 * output or manifest is not a negative classification of the page.
	 * The caller is responsible for current strict parser admission and
	 * historical source visibility; this method grants no read authority.
	 */
	public static function originalStatus(?array $sources, array $model, array $modules, array $styles): string {
		if (!FileTransclusionWitness::valid([$model]) ||
			$model['namespace'] !== 10 || $model['title'] !== 'Argument') {
			return 'invalid-model';
		}
		if ($sources === null) { return 'source-witness-unavailable'; }
		if ($sources !== [$model]) { return 'different-source-witness'; }
		// Initially permit no extra modules/styles. Expand only with explicit
		// review and integration tests of the exact source-producing hooks.
		if ($modules !== [] || $styles !== []) { return 'unreviewed-output-module'; }
		return 'original-witness-compatible';
	}

	/** Stable independent sample without loading all titles or content. */
	public static function sampleIds(iterable $ids, string $seed, int $size = 200): array {
		if (!preg_match('/\A[a-zA-Z0-9_-]{1,64}\z/D', $seed) || $size < 1 || $size > 200) {
			throw new \InvalidArgumentException('Invalid source class sample');
		}
		$sample = [];
		$population = 0;
		foreach ($ids as $id) {
			if (!is_int($id) || $id < 1 || ++$population > 100000) {
				throw new \RuntimeException('Invalid or oversized class population');
			}
			$rank = hash('sha256', $seed . ':' . $id) . ':' . $id;
			$sample[$rank] = $id;
			if (count($sample) > $size) {
				ksort($sample, SORT_STRING);
				array_pop($sample);
			}
		}
		ksort($sample, SORT_STRING);
		return ['population' => $population, 'ids' => array_values($sample)];
	}
}
