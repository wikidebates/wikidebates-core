<?php

/** Isolated end-to-end comparison of the real stored SMW values and API envelopes. */
$language = $argv[1] ?? '';
if (!in_array($language, ['fr', 'en'], true)) {
	throw new RuntimeException('Expected fr or en');
}
define('WD_FULLSTACK_TEST', true);
define('WD_TEST_LINK_PREVIEW', true);
putenv('WD_TEST_LANGUAGE=' . $language);
putenv('WD_TEST_EXTENSIONS=SemanticMediaWiki,ParserFunctions');
require __DIR__ . '/mediawikiEnvironment.php';
require __DIR__ . '/fullstackSupport.php';

use MediaWiki\MediaWikiServices;
use MediaWiki\Revision\RevisionRecord;
use MediaWiki\Title\Title;
use MediaWiki\User\User;
use SMW\Services\ServicesFactory;

$services = MediaWikiServices::getInstance();
$store = ServicesFactory::getInstance()->getStore();
check($store instanceof \SMW\SQLStore\SQLStore && $store->setup(false), 'Real SMW SQL store');
$schema = $GLOBALS;
(new \SMW\SetupFile)->loadSchema($schema);
\SMW\Globals::replace($schema);
check(\SMW\Site::isReady(), 'SMW ready');
same('7.4.1', SMW_VERSION, 'Pinned release');
$fsUser = User::newSystemUser('WD link preview writer', ['steal' => false]);
check($fsUser !== null, 'Synthetic writer');
$property = $language === 'fr' ? 'Contenu à afficher' : 'Content to display';
$other = $language === 'fr' ? 'Content to display' : 'Contenu à afficher';
// Use the registered namespace and localized labels of this SMW installation,
// not guessed translations of the property namespace or the built-in type.
$typeProperty = new \SMW\DataItems\Property('_TYPE');
$typeLabel = \SMW\DataTypeRegistry::getInstance()->findTypeLabel('_txt');
check($typeProperty->getLabel() !== '' && $typeLabel !== '', 'Registered SMW type labels');
$type = '[[' . $typeProperty->getLabel() . '::' . $typeLabel . ']]';
foreach ([$property, $other] as $name) {
	$title = Title::makeTitle(SMW_NS_PROPERTY, $name);
	fsSave($title->getPrefixedText(), $type);
}
fsFlush();
$store->clear();
foreach ([$property, $other] as $name) {
	same('_txt', \SMW\DataItems\Property::newFromUserLabel($name)->findPropertyValueType(),
		'Text datatype declared for ' . $name . ' using ' . $type);
}
check(in_array('urldecode', $services->getParser()->getFunctionHooks(), true),
	'Legacy parser function urldecode really available');

$fixtures = [
	'WD Preview plain' => ['Café & 100% = été'],
	'WD Preview rich' => ["'''Bold''' and ''italic'' [[WD Preview plain|label]] <span class=\"wd-preview\">HTML</span>"],
	'WD Preview list' => ["* Alpha\n* Beta\n* Gamma"],
	'WD Preview long' => [str_repeat('Long content é. ', 60) . 'END'],
	'WD Preview multiple' => ['Zeta', 'Alpha', '0'],
	'WD Preview C++ 100%' => ['Literal title'],
	'WD Preview empty' => []
];
// Use the same typed SMW write path as the extension, so the fixture really
// contains the literal stored wiki markup (including pipes and HTML attributes).
// A #set invocation reconstructed from raw wiki syntax is not a literal write.
$installFixture = static function ($parser) use ($fixtures, $property, $other): void {
	$parser->setHook('wd-preview-fixture', static function ($input, $args, $parser, $frame) use ($fixtures, $property, $other): string {
		$page = trim($input);
		check(array_key_exists($page, $fixtures), 'Known preview fixture');
		$context = new \MediaWiki\Extension\DebatePHP\MediaWikiContext($parser, $frame, []);
		$context->smwSet([$other => 'WRONG LANGUAGE', $property => $fixtures[$page]]);
		return '';
	});
};
$services->getHookContainer()->register('ParserFirstCallInit', $installFixture);
$installFixture($services->getParser());
foreach ($fixtures as $page => $values) {
	fsSave($page, '<wd-preview-fixture>' . $page . '</wd-preview-fixture>');
}
fsSave('WD Preview alias', '#REDIRECT [[WD Preview rich]]');
fsSave('WD Preview loop A', '#REDIRECT [[WD Preview loop B]]');
fsSave('WD Preview loop B', '#REDIRECT [[WD Preview loop A]]');
fsFlush();
foreach ($fixtures as $page => $values) {
	$expectedValues = array_map(static fn ($value) => [2, $value], $values);
	sort($expectedValues);
	same($expectedValues, fsValues($page, $property), 'Actual literal property values: ' . $page);
}

$call = static function (array $params, bool $post = false): array {
	$api = new ApiMain(new FauxRequest($params + ['formatversion' => 2], $post));
	$api->execute();
	return $api->getResult()->getResultData([], ['Strip' => 'all']);
};
$legacy = static function (string $page, string $ui) use ($call, $property): array {
	return $call([
		'action' => 'parse', 'contentmodel' => 'wikitext',
		'text' => '{{#show: {{#urldecode: ' . rawurlencode($page) . '}}|?' . $property . '|default=}}',
		'usearticle' => 1, 'redirects' => 1, 'useskin' => 'vector', 'uselang' => $ui
	], true);
};
$native = static function (string $page, string $ui) use ($call): array {
	return $call(['action' => 'wikidebateslinkpreview', 'page' => $page, 'uselang' => $ui]);
};
$extract = static function (array $response, bool $direct): string {
	$html = $direct ? ($response['wikidebateslinkpreview']['html'] ?? null) : ($response['parse']['text'] ?? null);
	check(is_string($html), 'API returns a string: ' . json_encode($response, JSON_UNESCAPED_UNICODE));
	return $html;
};
$visible = static function (string $html): string {
	$html = preg_replace('/<!--[\s\S]*?-->/', '', $html);
	if (trim(strip_tags($html)) === '' && !preg_match('/<(?:img|svg|video|audio|iframe|object|hr)\b/i', $html)) {
		return '';
	}
	return trim(preg_replace('/>\s+</', '><', $html));
};
$cases = array_keys($fixtures);
$cases[] = 'WD Preview alias';
$cases[] = 'WD Preview missing';
$stats = [];
foreach ($cases as $page) {
	foreach (['fr', 'en'] as $ui) {
		$before = $legacy($page, $ui);
		$after = $native($page, $ui);
		$expected = $visible($extract($before, false));
		$actual = $visible($extract($after, true));
		same($expected, $actual, 'Same visible HTML: ' . $language . '/' . $ui . '/' . $page);
		check(!str_contains($actual, 'WRONG LANGUAGE'), 'Content language chooses the property');
		if ($page === 'WD Preview empty' || $page === 'WD Preview missing') {
			same('', $extract($after, true), 'No property means no parsing');
		} else {
			check($actual !== '', 'Nonempty actual preview: ' . $page);
		}
		if ($page === 'WD Preview rich') {
			check(str_contains($actual, '<b>Bold</b>') && str_contains($actual, 'label') &&
				str_contains($actual, 'wd-preview'), 'Rich markup and links survive');
		}
		if ($page === 'WD Preview long') {
			check(str_contains($actual, 'END'), 'Long text is not truncated');
		}
		$times = ['legacy' => [], 'native' => []];
		foreach (range(0, 7) as $round) {
			foreach ($round % 2 === 0 ? ['legacy', 'native'] : ['native', 'legacy'] as $mode) {
				// Reset request-local SMW caches before each sample, not the DB.
				$store->clear();
				$start = hrtime(true);
				$response = $mode === 'legacy' ? $legacy($page, $ui) : $native($page, $ui);
				$encoded = json_encode($response, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
				$times[$mode][] = (hrtime(true) - $start) / 1e6;
				same($expected, $visible($extract($response, $mode === 'native')), 'Measured rendering unchanged');
			}
		}
		$sample = ['language' => $language, 'ui' => $ui, 'page' => $page];
		foreach ($times as $mode => $values) {
			sort($values);
			$sample[$mode] = [
				'median_ms' => round(($values[3] + $values[4]) / 2, 4),
				'max_ms' => round($values[7], 4),
				'bytes' => strlen(json_encode($mode === 'legacy' ? $before : $after, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR))
			];
		}
		$stats[] = $sample;
		echo 'LINK_PREVIEW_BENCHMARK ' . json_encode($sample, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR) . "\n";
	}
}

same('', $extract($native('WD Preview loop A', $language), true), 'Circular redirects are ignored');
fsSave('WD Preview plain', '{{#set:' . $property . '=Updated value}}');
fsFlush();
$store->clear();
check(str_contains($extract($native('WD Preview plain', $language), true), 'Updated value'), 'Fresh stored property after edit');
fsSave('WD Preview plain', 'Property removed');
fsFlush();
$store->clear();
same('', $extract($native('WD Preview plain', $language), true), 'Removed property is no longer returned');

$hidden = Title::newFromText('WD Preview rich');
$revId = $hidden->getLatestRevID();
// Warm the API and revision lookup first; changing only rev_deleted must
// immediately prevent exposure even if request-local caches retain metadata.
check($revId > 0, 'Existing current revision to hide');
check($extract($native('WD Preview rich', $language), true) !== '', 'Visible target before hiding');
check($extract($native('WD Preview alias', $language), true) !== '', 'Visible alias before hiding');
$services->getRevisionLookup()->getRevisionByTitle($hidden);
$db = $services->getConnectionProvider()->getPrimaryDatabase();
$db->newUpdateQueryBuilder()->update('revision')->set(['rev_deleted' => RevisionRecord::DELETED_TEXT])
	->where(['rev_id' => $revId])->caller(__METHOD__)->execute();
try {
	same('', $extract($native('WD Preview rich', $language), true), 'Do not reveal hidden revision data');
	same('', $extract($native('WD Preview alias', $language), true), 'Do not reveal hidden redirect destination');
} finally {
	$db->newUpdateQueryBuilder()->update('revision')->set(['rev_deleted' => 0])
		->where(['rev_id' => $revId])->caller(__METHOD__)->execute();
}
// Also hide the alias itself, without changing its target or latest ID.
$aliasId = Title::newFromText('WD Preview alias')->getLatestRevID();
check($aliasId > 0, 'Existing alias revision to hide');
$db->newUpdateQueryBuilder()->update('revision')->set(['rev_deleted' => RevisionRecord::DELETED_TEXT])
	->where(['rev_id' => $aliasId])->caller(__METHOD__)->execute();
try {
	same('', $extract($native('WD Preview alias', $language), true), 'Do not reveal hidden redirect source');
	check($extract($native('WD Preview rich', $language), true) !== '', 'Public destination still visible directly');
} finally {
	$db->newUpdateQueryBuilder()->update('revision')->set(['rev_deleted' => 0])
		->where(['rev_id' => $aliasId])->caller(__METHOD__)->execute();
}
foreach (['[Invalid]', 'Special:Version', 'WD Preview rich#Section'] as $title) {
	$rejected = false;
	try {
		$result = $native($title, $language);
		$rejected = !isset($result['wikidebateslinkpreview']) && isset($result['error']);
	} catch (\MediaWiki\Api\ApiUsageException $error) {
		$rejected = true;
	}
	check($rejected, 'Invalid or nonlocal target rejected: ' . $title);
}
echo 'OK: link preview HTML, direct API, freshness and visibility; ' . count($stats) . " paired benchmark cases\n";
