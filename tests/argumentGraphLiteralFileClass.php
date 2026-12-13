<?php

require __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\Wikidebates\Reading\LiteralArgumentFileClass as SourceClass;

foreach ([
	'{{Argument}}',
	" \n{{Argument\n|nom=Un argument\n|résumé=Un texte simple, même accentué.\n|justifications=\n|objections=\n}}\n__NOINDEX__\n",
	"{{Argument|nom=Une égalité a=b|mots-clés=un, deux|citations=Une citation.}}",
] as $source) {
	same('literal-candidate', SourceClass::sourceStatus('fr', $source), 'Literal root recognized');
}
foreach ([
	'{{Débat}}', '{{argument}}', '{{Argumentation}}', 'outside {{Argument}}',
	'{{Argument}}{{Argument}}', '{{Argument}}extra', '{{Argument|résumé={{#if:1|x}}}}',
	'{{Argument|résumé={{{parameter|x}}}}}', '{{Argument|résumé={{Other}}}}',
	'{{Argument|résumé=<ref>Text</ref>}}', '{{Argument|résumé=<nowiki>text</nowiki>}}',
	'{{Argument|résumé=<!-- comment -->}}', '{{Argument|résumé=[[Page]]}}',
	'{{Argument|résumé=&lt;tag&gt;}}', '{{Argument|résumé=__NOCACHE__}}',
	'{{Argument|résumé=https://example.org}}', '{{Argument|résumé=javascript:example}}',
	'{{Argument|résumé=x|résumé=y}}', '{{Argument|1=value}}', '{{Argument|unnamed}}',
	'{{Argument|lang=fr}}', '{{Argument|interlangue=en:Title}}',
	'{{Argument|débat-détaillé=Title}}', '{{Argument|justifications=Other}}',
	'{{Argument|références-bibliographiques=Text}}', '{{Argument|rubriques=Topic}}',
	"{{Argument|résumé=\x00}}", "{{Argument|résumé=\xFF}}",
	'{{Argument|résumé=' . str_repeat('x', 65536) . '}}',
] as $source) {
	check(SourceClass::sourceStatus('fr', $source) !== 'literal-candidate', 'Conservative syntax/field refusal');
}
same('unsupported-language', SourceClass::sourceStatus('en', '{{Argument}}'), 'No English promotion');

$modelText = '<noinclude>Doc</noinclude><includeonly>{{#argument:render' .
	'|justifications={{{justifications|}}}|objections={{{objections|}}}}}</includeonly>';
$hash = hash('sha256', $modelText);
check(SourceClass::modelMatches($modelText, $hash), 'Exact independently selected model');
check(!SourceClass::modelMatches($modelText . ' ', $hash), 'Different original model bytes');
check(!SourceClass::modelMatches($modelText, str_repeat('x', 64)), 'Malformed model digest');
$bad = $modelText . '{{Argument}}';
check(!SourceClass::modelMatches($bad, hash('sha256', $bad)), 'Matching hash does not excuse a different definition');

$model = ['pageid' => 17, 'revision' => 42, 'namespace' => 10, 'title' => 'Argument'];
same('original-witness-compatible', SourceClass::originalStatus([$model], $model, [], []), 'Exact original witness');
same('source-witness-unavailable', SourceClass::originalStatus(null, $model, [], []), 'No witness inferred');
same('different-source-witness', SourceClass::originalStatus([], $model, [], []), 'No empty proof substitution');
same('different-source-witness', SourceClass::originalStatus([array_replace($model, ['revision' => 43])], $model, [], []), 'Other revision');
same('different-source-witness', SourceClass::originalStatus([$model, ['pageid' => 18, 'revision' => 43,
	'namespace' => 10, 'title' => 'Other']], $model, [], []), 'Other source');
same('unreviewed-output-module', SourceClass::originalStatus([$model], $model, ['ext.Interlanguage'], []), 'Foreign output');
same('unreviewed-output-module', SourceClass::originalStatus([$model], $model, [], ['unknown.styles']), 'Unknown styles');
same('invalid-model', SourceClass::originalStatus([$model], array_replace($model, ['namespace' => 0]), [], []), 'Wrong namespace');

$ids = range(1, 1000);
$a = SourceClass::sampleIds($ids, 'independent-test', 50);
same(1000, $a['population'], 'Population counted');
same(50, count($a['ids']), 'Bounded sample');
same($a, SourceClass::sampleIds(array_reverse($ids), 'independent-test', 50), 'Order independent');
check($a !== SourceClass::sampleIds($ids, 'different-seed', 50), 'Different independent sample');
same(['population' => 0, 'ids' => []], SourceClass::sampleIds([], 'empty-test'), 'Empty population');
try {
	SourceClass::sampleIds([0], 'invalid');
	throw new LogicException('Invalid ID accepted');
} catch (RuntimeException $expected) {}
$inventory = \MediaWiki\Extension\Wikidebates\Reading\LiteralArgumentSourceInventory::class;
$profile = $inventory::profile('fr', '{{Argument|résumé=Texte [[Lien]]|rubriques=Politique|références-sitographiques={{Référence|lien=https://example.org}}|justifications=}}');
same('root-or-nested-syntax', $profile['status'], 'Inventory never broadens class admission');
same(['link-markup','nested-syntax','references','sections','summary','url'], $profile['features'], 'All overlapping source families counted');
check($profile['literal_relations'], 'Relation projection remains independently literal');
$profile = $inventory::profile('fr', '{{Argument|résumé=Texte|résumé=Autre|paramètre-inconnu=secret}}');
same(['duplicate-field','summary','unknown-field'], $profile['features'], 'Unknown names never emitted');
same(['unknown-root'], $inventory::profile('fr', 'outside') ['features'], 'Unknown root counted');
same([], $inventory::profile('fr', str_repeat('x', 65537))['features'], 'Bounded source profile');
echo "LITERAL_FILE_CLASS_EVIDENCE=PASS\n";
