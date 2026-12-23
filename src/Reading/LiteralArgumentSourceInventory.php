<?php

namespace MediaWiki\Extension\Wikidebates\Reading;

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphLiteralEvidence;
use MediaWiki\Extension\Wikidebates\TemplateSyntax;

/**
 * Diagnostic only. Count overlapping source families, never authorize a
 * publication or reinterpret an earlier seal. Keep this out of HIT paths.
 */
final class LiteralArgumentSourceInventory {
	private const GROUPS = [
		'justifications' => 'relations', 'objections' => 'relations',
		'références-bibliographiques' => 'references', 'références-sitographiques' => 'references',
		'références-vidéographiques' => 'references', 'bibliography' => 'references',
		'webliography' => 'references', 'videography' => 'references',
		'citations' => 'quotes', 'quotes' => 'quotes',
		'rubriques' => 'sections', 'sections' => 'sections',
		'interlangue' => 'interlanguage', 'interlanguage' => 'interlanguage',
		'débat-détaillé' => 'dedicated-debate', 'dedicated-debate' => 'dedicated-debate',
		'initialisation' => 'initialization', 'date-création' => 'creation-date',
		'nom' => 'name', 'résumé' => 'summary', 'summary' => 'summary',
		'mots-clés' => 'keywords', 'keywords' => 'keywords',
	];

	public static function profile(string $language, string $source): array {
		$status = LiteralArgumentFileClass::sourceStatus($language, $source);
		$features = [];
		$literalRelations = false;
		if ($status !== 'invalid-source' && $language === 'fr') {
			$root = TemplateSyntax::parse($source, true);
			if ($root === null || $root['name'] !== 'Argument') {
				$features['unknown-root'] = true;
			} else {
				if (trim(substr($source, 0, $root['start'])) !== '' ||
					!in_array(trim(substr($source, $root['end'])), ['', '__NOINDEX__'], true)) {
					$features['outside-root'] = true;
				}
				$seen = [];
				foreach (array_slice($root['parts'], 1) as $part) {
					$offset = TemplateSyntax::equalsOffset($part);
					if ($offset === null) {
						$features['unnamed-field'] = true;
						continue;
					}
					$key = trim(substr($part, 0, $offset));
					$value = trim(substr($part, $offset + 1));
					if (isset($seen[$key])) { $features['duplicate-field'] = true; }
					$seen[$key] = true;
					if ($value === '') { continue; }
					$group = self::GROUPS[$key] ?? (str_starts_with($key, 'avertissements-') ? 'warnings' : 'unknown-field');
					$features[$group] = true;
					foreach ([
						'nested-syntax' => '/[{}]/',
						'link-markup' => '/[\[\]]/',
						'tag-markup' => '/[<>]/',
						'entity-markup' => '/&/',
						'magic-word' => '/__/',
						'url' => '/:\/\/|(?:mailto|javascript|data):/i',
					] as $feature => $pattern) {
						if (preg_match($pattern, $value)) { $features[$feature] = true; }
					}
				}
				$projection = GraphLiteralEvidence::project($source, $language);
				$literalRelations = ($projection['kind'] ?? null) === 'argument';
			}
		}
		ksort($features);
		return ['status' => $status, 'features' => array_keys($features), 'literal_relations' => $literalRelations];
	}
}
