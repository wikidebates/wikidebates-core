<?php

require __DIR__ . '/../../tests/bootstrap.php';
require __DIR__ . '/frozen_contract.php';
require __DIR__ . '/argument_context.php';

use MediaWiki\Extension\DebatePHP\{ArgumentContext, ArgumentRenderer, Context, JsonData, NativeJsonContext, NativeSemanticContext, SerializedData, SemanticReadResult};

set_error_handler(static function($severity, $message, $file, $line): void { throw new ErrorException($message, 0, $severity, $file, $line); });
$assertions = 0;
$equal = static function($a, $b, string $label) use (&$assertions): void { same($a, $b, $label); $assertions++; };
$contract = new FrozenNativeContract('semantic-values-json-sequence');
mt_srand(806);
$keys = [0, 1, 2, 7, -1, '01', '1e2', '2x', 'name', 'fulltext', 'page', '0.0', 'é'];
$make = static function(int $depth = 0) use (&$make, $keys) {
	if ($depth > 2 || mt_rand(0, 2) === 0) { return [null, false, true, 0, 1.25, '', '0', 'é </script> {{x}}'][mt_rand(0, 7)]; }
	$out = [];
	for ($i = 0, $n = mt_rand(0, 12); $i < $n; $i++) { $out[$keys[mt_rand(0, count($keys) - 1)]] = $make($depth + 1); }
	return $out;
};
for ($i = 0; $i < 2500; $i++) {
	$data = $make();
	$json = JsonData::value($data);
	$contract->add($data, [SemanticReadResult::values($data), $json,
		is_array($data) ? iterator_to_array(SemanticReadResult::sequence($data)) : null,
		json_encode($json, JSON_THROW_ON_ERROR)]);
}
$contract->verify();
$data = ['@graph' => [1 => ['name' => 'é', 'values' => [1 => '0', 2 => false]]]];
$originalData = $data;
$equal(['@graph' => [['name' => 'é', 'values' => ['0', false]]]], JsonData::value($data), 'Native nested graph matches frozen conversion');
$equal($originalData, $data, 'JSON leaves remain unmodified');
$first = SerializedData::csvValues(' a,0,é,,b '); $first[1] = 'mutated'; unset($first[2]);
$again = SerializedData::csvValues(' a,0,é,,b '); $again[1] = 'second mutation';
$equal([1 => 'a', 2 => '0', 3 => 'é', 4 => 'b'], SerializedData::csvValues(' a,0,é,,b '), 'Independent native CSV results preserve order and literal zero');
$equal([1 => 'empty'], SerializedData::csvValues('empty', 'no match'), 'Missing separator leaves the value intact');
try { SerializedData::csvValues('x', ''); throw new RuntimeException('Expected ValueError'); }
catch (ValueError $e) { $equal([1 => 'x'], SerializedData::csvValues('x'), 'Failed decoding leaves subsequent results intact'); }

require_once __DIR__ . '/native_context.php';
$cases = json_decode(file_get_contents(__DIR__ . '/fixtures/argument-cases.json'), true, 512, JSON_THROW_ON_ERROR);
foreach ($cases as $case) {
	$legacy = new ArgumentTestContext($case); $native = new NativeReadTestContext($case);
	$equal((new ArgumentRenderer($legacy))->render(), (new ArgumentRenderer($native))->render(), 'Native context with optional completeness proof exact HTML/JSON: ' . $case['title']);
	$equal($legacy->effects, $native->effects, 'Native contexts preserve exact effects');
}
$case = ['title' => 'An isolated orphan', 'args' => ['lang' => 'en', 'summary' => 'Summary', 'creation-date' => '2026-01-01']];
$old = new ArgumentTestContext($case); $native = new NativeReadTestContext($case); $native->certify = true;
$renderer = new ArgumentRenderer($native);
$equal((new ArgumentRenderer($old))->render(), $renderer->render(), 'Certified empty parents preserve output');
$equal(4, count($old->effects['ask']) - count($native->effects['ask']), 'Two fallback reads skipped for each proven empty parent union');
$equal(['debate-parents' => 2, 'argument-parents' => 2], $native->skipped, 'Only certified fallbacks recorded');
$beforeCalls = count($native->effects['ask']); $renderer->render();
$equal($beforeCalls, count($native->effects['ask']) - $beforeCalls, 'Native semantic cache resets for every render');
$native->failJson = true;
try { $renderer->render(); throw new LogicException('Expected JSON failure'); }
catch (RuntimeException $e) { $equal('Synthetic JSON insertion failure', $e->getMessage(), 'JSON failures propagate'); }
$native->failJson = false;
$equal((new ArgumentRenderer(new ArgumentTestContext($case)))->render(), $renderer->render(), 'Native JSON render recovers without retained construction state');
$probe = new ReflectionMethod($renderer, 'containsTitle');
foreach ([[['label' => 'Target'], false], [[1 => 'no', 3 => 'Target'], false],
	[[1 => null, 2 => 'Target'], false], [['fulltext' => 'Target'], true], [[1 => false, 2 => 'Target'], true]] as [$value, $expected]) {
	$equal($expected, $probe->invoke($renderer, $value, 'Target'), 'Native title lookup preserves historical sequence and named-field rules');
}

// Check the final join, independently of title deduplication, for zero to four cards.
$join = new ReflectionMethod(ArgumentRenderer::class, 'joinCards');
$joinRenderer = new ArgumentRenderer(new ArgumentTestContext(['title' => 'Child', 'args' => ['lang' => 'fr']]));
foreach ([
	'' => [],
	'A' => [1 => 'A'],
	'A&#32;et&#32;B' => [1 => 'A', 2 => 'B'],
	'A, B&#32;et&#32;C' => [1 => 'A', 2 => 'B', 3 => 'C'],
	'A, B, C&#32;et&#32;D' => [1 => 'A', 2 => 'B', 3 => 'C', 4 => 'D']
] as $expected => $cards) {
	$equal($expected, $join->invoke($joinRenderer, array_values($cards), 'fr'), 'French list with ' . count($cards) . ' cards');
}

// Native list joins use zero-based arrays and never mutate their caller.
$cards = ['0', 'A', 'A', 'B'];
$equal('0, A, A&#32;and&#32;B', $join->invoke($joinRenderer, $cards, 'en'), 'English conjunction and zero');
$equal(['0', 'A', 'A', 'B'], $cards, 'Joining does not change caller list');
$equal('', $join->invoke($joinRenderer, null, 'fr'), 'No cached cards');
$equal('0', $join->invoke($joinRenderer, ['0'], 'fr'), 'Single zero card');
$articles = new ReflectionMethod(\MediaWiki\Extension\DebatePHP\DebateRenderer::class, 'joinArticles');
$debate = new \MediaWiki\Extension\DebatePHP\DebateRenderer(new ArgumentTestContext(['title' => 'Question ?', 'args' => []]));
foreach (['fr' => ' et ', 'en' => ' and '] as $language => $conjunction) {
	$equal('', $articles->invoke($debate, [], $language), 'Empty article list');
	$equal('0', $articles->invoke($debate, ['0'], $language), 'Single zero article');
	$equal('A' . $conjunction . 'B', $articles->invoke($debate, ['A', 'B'], $language), 'Two articles');
	$equal('A, B, C' . $conjunction . 'D', $articles->invoke($debate, ['A', 'B', 'C', 'D'], $language), 'Four articles, no repeated last link');
}

// Equivalent raw SMW forms must produce one link per relation, preserving order.
$parentContext = new class(['title' => 'Child', 'args' => ['lang' => 'en']]) extends ArgumentTestContext {
	public function readSemantic(array $query, string $origin): SemanticReadResult {
		$this->effects['ask'][] = $query;
		$fields = implode("\n", $query);
		if (str_contains($fields, '=pdeb')) {
			throw new LogicException('Unused inherited-parent query must not run');
		}
		if (str_contains($fields, '=pro')) {
			return new SemanticReadResult([
				1 => ['fulltext' => 'Debate A', 'pro' => 'Child', 'con' => 'Child'],
				2 => ['fulltext' => 'Debate_A', 'pro' => 'Child'],
				3 => ['fulltext' => 'Debate B', 'pro' => 'Child'],
				4 => ['fulltext' => 'Debate C', 'pro' => 'Child']
			]);
		}
		if (str_contains($fields, '=justif')) {
			return new SemanticReadResult([
				1 => ['fulltext' => 'Parent &amp; A', 'justif' => 'Child', 'obj' => 'Child'],
				2 => ['fulltext' => 'Parent & A', 'justif' => 'Child'],
				3 => ['fulltext' => 'Parent B', 'justif' => 'Child'],
				4 => ['fulltext' => 'Parent C', 'justif' => 'Child']
			]);
		}
		if (str_contains($fields, '=chain')) {
			return new SemanticReadResult([
				1 => ['chain' => 'Debate A⟭Parent A'],
				2 => ['chain' => 'Debate_A⟭Parent B'],
				3 => ['chain' => 'Debate &amp; B⟭Parent A'],
				4 => ['chain' => 'Debate & B⟭Parent B'],
				5 => ['chain' => 'Debate C⟭Parent C']
			]);
		}
		return new SemanticReadResult(null);
	}
};
foreach ([ArgumentRenderer::class] as $class) {
	$parentContext->effects['ask'] = [];
	$rendered = (new $class($parentContext))->render();
	$breadcrumbQueries = array_filter($parentContext->effects['ask'], static fn($query) => str_contains(implode("\n", $query), '=chain'));
	$equal(1, count($breadcrumbQueries), 'The used breadcrumb read remains, without the unused inherited-parent read');
	$equal([1 => '[[Justification::Child]] OR [[Objection::Child]] OR [[Pro argument::Child]] OR [[Con argument::Child]]',
		2 => '?Breadcrumb=chain', 3 => 'limit=200', 4 => 'link=none'], reset($breadcrumbQueries),
		'Raw breadcrumb query has only the required printout and no extraneous delimiters');
	$unions = array_values(array_filter($parentContext->effects['ask'], static fn($query) =>
		isset($query[3]) && (str_ends_with($query[3], '=con') || str_ends_with($query[3], '=obj'))));
	$equal(2, count($unions), 'Both direct relation union reads retained');
	foreach ($unions as $query) {
		$equal(true, str_starts_with($query[1], '[[') && str_ends_with($query[1], ']]'), 'Raw union is not parenthesized');
		$equal('limit=200', $query[4], 'Direct parent union limit unchanged');
		$equal('link=none', $query[5], 'Direct parent union link mode unchanged');
	}
	$semanticWrite = end($parentContext->effects['set']);
	$equal(['Debate A', 'Debate & B', 'Debate C'], $semanticWrite['Parent debate'], 'Inherited roots remain in semantic parent debate writes');
	preg_match_all('~<div class="bandeau-en-tete searchaux wk-icon-before [^"]+">.*?</div>~s', $rendered, $matches);
	$parentBanners = array_values(array_filter($matches[0], static fn($banner) => str_contains($banner, 'class="hover-map"')));
	$equal(5, count($parentBanners), 'All five parent relation banners remain present');
	$expected = [
		['Debate A', 'Debate & B', 'Debate C'],
		['Debate A', 'Debate B', 'Debate C'],
		['Debate A'],
		['Parent & A', 'Parent B', 'Parent C'],
		['Parent & A']
	];
	foreach ($parentBanners as $i => $banner) {
		preg_match_all('~\[\[([^\]]+)\]\]~', $banner, $links);
		$equal($expected[$i], $links[1], 'Unique ordered parent links in banner ' . $i);
	}
}

// Check the FR raw query as well; the projection is confined to the frozen tests.
$frContext = new ArgumentTestContext(['title' => 'Enfant', 'args' => ['lang' => 'fr']]);
(new ArgumentRenderer($frContext))->render();
$frBreadcrumb = array_values(array_filter($frContext->effects['ask'], static fn($query) => str_ends_with($query[2], '=chain')));
$equal([[1 => '[[Justification::Enfant]] OR [[Objection::Enfant]] OR [[Argument pour::Enfant]] OR [[Argument contre::Enfant]]',
	2 => "?Fil d'Ariane=chain", 3 => 'limit=200', 4 => 'link=none']], $frBreadcrumb, 'Raw French breadcrumb query');
$equal([1 => '([[Justification::Enfant]] OR [[Objection::Enfant]] OR [[Argument pour::Enfant]] OR [[Argument contre::Enfant]] )',
	2 => "?Fil d'Ariane=chain", 3 => '?Nom de débat=debateName', 4 => 'limit=200', 5 => 'link=none'],
	frozenParentTrace($frBreadcrumb[0]), 'Only the test projection restores the immutable trace');
$unrelated = [1 => '[[X::Y]] OR [[Z::Y]]', 2 => '?X=other', 3 => '?Z=other', 4 => 'limit=200', 5 => 'link=none'];
$equal($unrelated, frozenParentTrace($unrelated), 'Unrelated query is not projected');

// The native state distinguishes a not-yet-loaded relation from a known empty list.
$relations = new \MediaWiki\Extension\DebatePHP\ParentRelations;
$equal(null, $relations->proDebates, 'Unloaded parent relation');
$relations->proDebates = [];
$equal([], $relations->proDebates, 'Loaded empty parent relation');

$parentRenderer = new ArgumentRenderer($parentContext);
$parentRenderer->render();
$parentFields = [
	'prop_arg_pro' => 'Pro', 'prop_arg_con' => 'Con',
	'prop_justif' => 'Justif', 'prop_obj' => 'Obj',
	'prop_breadcrumb' => 'Chain'
];
$pv = $parentContext->pageVars();
$relations = new \MediaWiki\Extension\DebatePHP\ParentRelations;
(new ReflectionMethod($parentRenderer, 'ensureDebateParents'))->invoke($parentRenderer, $pv, $relations, $parentFields);
$equal(['Debate A', 'Debate B', 'Debate C'], $relations->proDebates, 'Native direct-parent list preserves canonical order');
$equal(['Debate A'], $relations->conDebates, 'Parent relation sets remain distinct');
(new ReflectionMethod($parentRenderer, 'ensureArgumentParents'))->invoke($parentRenderer, $pv, $relations, $parentFields);
$equal(['Parent & A', 'Parent B', 'Parent C'], $relations->justificationParents, 'Canonical native argument-parent order');
$breadcrumbCategories = [];
(new ReflectionMethod($parentRenderer, 'ensureBreadcrumbSelection'))->invokeArgs($parentRenderer, [$pv, $relations, &$breadcrumbCategories, 'en', $parentFields]);
$equal(['Debate A', 'Debate & B', 'Debate C'], $relations->breadcrumbDebates, 'Breadcrumb roots deduplicate equivalent titles');
$equal(true, array_is_list($relations->breadcrumbChains), 'Native breadcrumb chains are dense zero-based lists');

$lookup = new ReflectionMethod($parentRenderer, 'containsTitle');
foreach ([
	[['fulltext' => '', 'page' => 'Target'], false],
	[['fulltext' => false, 'page' => 'Target'], true],
	[['fulltext' => '0', 'page' => 'Target'], false],
	[[1 => 'Other', 3 => 'Target'], false],
	[[1 => ['name' => 'Target']], true]
] as [$input, $expected]) {
	$equal($expected, $lookup->invoke($parentRenderer, $input, 'Target'), 'Title field priority and sparse semantic lists');
}

$rowTitle = new ReflectionMethod($parentRenderer, 'semanticRowTitle');
foreach ([
	[['fulltext' => '', 'page' => 'Target'], ''],
	[['fulltext' => false, 'page' => 'Target'], 'Target'],
	[['fulltext' => null, 'page' => false, 1 => 'Target'], 'Target'],
	[['fulltext' => '0', 'page' => 'Target'], '0'],
	[[], null]
] as [$row, $expected]) {
	$equal($expected, $rowTitle->invoke($parentRenderer, $row), 'Preserve semantic title field precedence');
}

// Explicit canonical and safe title results from the validated byte grammar.
$canonical = new ReflectionMethod($parentRenderer, 'canonicalTitle');
$safe = new ReflectionMethod($parentRenderer, 'smwSafeTitle');
foreach ([
	['', '', ''],
	['0', '0', '0'],
	[" \t: [[Title|label]]\f", 'Title', 'Title'],
	['[[A_B]]', 'A B', 'A B'],
	['Title#section', 'Title#section', 'Title'],
	["Title#fragment\nline", "Title#fragment\nline", "Title#fragment\nline"],
	["Title#fragment\n", 'Title#fragment', 'Title'],
	['[[A|B]]', 'A', 'A'],
	['A]B|C', 'A]B|C', ''],
	['A<B', 'A<B', ''],
	["\xc2\xa0A\xc2\xa0", "\xc2\xa0A\xc2\xa0", "\xc2\xa0A\xc2\xa0"],
	["\0A\0", "\0A\0", "\0A\0"],
	['Title{bad}', 'Title{bad}', ''],
	['[[Title|0]]', 'Title', 'Title'],
	['::A', ':A', ':A']
] as [$input, $expected, $smw]) {
	$equal($expected, $canonical->invoke($parentRenderer, $input), 'Canonical title retains the historical byte grammar');
	$equal($smw, $safe->invoke($parentRenderer, $input), 'SMW title filtering remains unchanged');
}

// The two native catch blocks must never hide a SQL error.
$initContext = new class(['title' => 'Child argument test', 'args' => ['lang' => 'en', 'initialization' => 'Pro argument@id-123'], 'publication_date' => '2025-01-01T00:00:00Z']) extends ArgumentTestContext {
	public ?Throwable $queryFailure = null;
	public ?Throwable $editFailure = null;
	public ?Throwable $urlFailure = null;
	public int $initQueries = 0;
	public int $edits = 0;
	public function readSemantic(array $query, string $origin): SemanticReadResult {
		if ($origin === 'initialization') {
			throw new LogicException('Initialization must not query SMW');
		}
		return parent::readSemantic($query, $origin);
	}
	public function titleByPageId(int $pageId): ?string {
		$this->initQueries++;
		if ($this->queryFailure) {
			throw $this->queryFailure;
		}
		return $pageId === 123 ? 'Parent title' : null;
	}
	public function autoEdit(array $params): string {
		$this->edits++;
		if ($this->editFailure) {
			throw $this->editFailure;
		}
		return parent::autoEdit($params);
	}
	public function fullUrl(string $page, ?array $query = null): ?string {
		if ($this->urlFailure) {
			throw $this->urlFailure;
		}
		return parent::fullUrl($page, $query);
	}
};
$initRenderer = new ArgumentRenderer($initContext);
$initHtml = $initRenderer->render();
$equal(1, $initContext->initQueries, 'Initialization does one uncached lookup');
$equal(1, $initContext->edits, 'Initialization still renders its edit button');
$equal(true, str_contains($initHtml, 'Parent title'), 'Initialization shows the found parent');
$equal([], $initContext->effects['set'], 'Title-only initialization requires no semantic write');
foreach (['fr', 'en'] as $language) {
	$context = new ArgumentTestContext(['title' => 'Child', 'args' => ['lang' => $language, 'keywords' => 'One']]);
	(new ArgumentRenderer($context))->render();
	$equal([[$language === 'fr' ? 'Mot-clé' : 'Keyword' => ['One']]],
		$context->effects['set'], 'Retain the actual keyword without writing the title');
	$context = new ArgumentTestContext(['title' => 'Debate', 'args' => ['lang' => $language]]);
	(new \MediaWiki\Extension\DebatePHP\DebateRenderer($context))->render();
	$equal([[
		$language === 'fr' ? "Fil d'Ariane" : 'Breadcrumb' => 'Debate',
		$language === 'fr' ? 'Débat parent' : 'Parent debate' => 'Debate'
	]], $context->effects['set'], 'Keep debate breadcrumb and parent annotations only');
}
$initContext->queryFailure = new RuntimeException('Recoverable query');
$initContext->editFailure = new RuntimeException('Recoverable edit');
$recovered = $initRenderer->render();
$equal(false, str_contains($recovered, 'Recoverable'), 'Recoverable initialization errors remain private');
$initContext->queryFailure = null;
$initContext->editFailure = null;
foreach (['queryFailure', 'editFailure'] as $field) {
	$failure = new PDOException('SQL failure');
	$initContext->$field = $failure;
	try {
		$initRenderer->render();
		throw new LogicException('Initialization swallowed a database error');
	} catch (PDOException $error) {
		$equal($failure, $error, 'Initialization propagates the original SQL exception');
	}
	$initContext->$field = null;
}
$url = new ReflectionMethod($initRenderer, 'wkFullUrl');
$initContext->urlFailure = new RuntimeException('Recoverable URL');
$equal('', $url->invoke($initRenderer, 'Target'), 'Ordinary URL failure falls back to empty string');
$failure = new PDOException('SQL failure');
$initContext->urlFailure = $failure;
try {
	$url->invoke($initRenderer, 'Target');
	throw new LogicException('URL swallowed SQL error');
} catch (PDOException $error) {
	$equal($failure, $error, 'URL lookup propagates SQL exception');
}

// Semantic write queues preserve ordering, multiplicity, scalar replacement and literal zero.
$properties = ['first' => 'unchanged', 'multiple' => 'old'];
$semantic = \MediaWiki\Extension\DebatePHP\SemanticProperties::class;
$semantic::add($properties, 'multiple', ['0', 'x', 'x'], true);
$semantic::add($properties, 'multiple', ' y ', true);
$semantic::add($properties, 'empty', " \t ", true);
$semantic::add($properties, '', 'ignored', true);
$semantic::add($properties, false, 'ignored', false);
$semantic::add($properties, 'nil', null, false);
$semantic::add($properties, 'zero', 0, false);
$semantic::add($properties, 'false', false, false);
$semantic::add($properties, 'replace', ' old ', false);
$semantic::merge($properties, ['replace' => ' new ', 'multiple' => ['last', '0'], 'list' => ['a', 'b']]);
$expectedProperties = ['first' => 'unchanged', 'multiple' => ['old', '0', 'x', 'x', 'y', 'last', '0'],
	'zero' => 0, 'false' => false, 'replace' => 'new', 'list' => ['a', 'b']];
$equal($expectedProperties, $properties, 'Native semantic properties retain ordered and repeated values');
$equal($expectedProperties, $semantic::present($properties), 'Native write boundary preserves semantic values');
$equal(['old', '0', 'x', 'x', 'y', 'last', '0'],
	$semantic::present($properties)['multiple'], 'Native write boundary preserves zero-based sequences');
$source = ['new' => ['a']];
$semantic::merge($properties, $source);
$semantic::add($properties, 'new', 'b', true);
$equal(['new' => ['a']], $source, 'Merging native lists does not mutate the source');
$semantic::add($properties, 'new', 'scalar', false);
$equal('scalar', $properties['new'], 'Single-valued writes replace previous lists');
$semantic::add($properties, 'new', '0', true);
$equal(['scalar', '0'], $properties['new'], 'A later multi-value write retains the previous scalar');
$equal(['empty' => []], $semantic::present(['empty' => [], 'missing' => null]), 'Empty list and missing property remain distinct');


// A missing category sink suppresses only category collection, not the banner.
$categoryContext = new ArgumentTestContext(['title' => 'Category probe', 'args' => ['lang' => 'en']]);
foreach ([ArgumentRenderer::class, \MediaWiki\Extension\DebatePHP\DebateRenderer::class] as $class) {
	$renderer = new $class($categoryContext);
	$banner = new ReflectionMethod($renderer, 'renderSubsectionBanner');
	$category = new ReflectionMethod($renderer, 'subMsg');
	$key = 'reference_incomplete';
	$expected = '[[Category:' . $category->invoke($renderer, 'en', $key . '_category') . ']]';
	$categories = [];
	$html = $banner->invokeArgs($renderer, [$categoryContext->pageVars(), 'en', $key, null, &$categories]);
	$equal(true, $html !== '', 'Known reference warning renders a banner');
	$equal([$expected], $categories, 'An initially empty native category sink accepts a warning');
	$without = $banner->invoke($renderer, $categoryContext->pageVars(), 'en', $key);
	$equal($html, $without, 'Suppressing category collection leaves banner bytes unchanged');
	$banner->invokeArgs($renderer, [$categoryContext->pageVars(), 'en', $key, null, &$categories]);
	$equal([$expected, $expected], $categories, 'Category collection preserves repeated entries and order');
	$equal(true, array_is_list($categories), 'Collected categories are a zero-based list');
}


/* PageForms query construction preserves historical keys, values and insertion order. */
$formContext = new class(['title' => 'Child', 'args' => ['lang' => 'en']]) extends ArgumentTestContext {
	public array $queries = [];
	public bool $failFullUrl = false;
	public function fullUrl(string $page, ?array $query = null): ?string {
		$this->queries[] = ['full', $page, $query];
		return $this->failFullUrl ? null : parent::fullUrl($page, $query);
	}
	public function localUrl(string $page, ?array $query = null): ?string {
		$this->queries[] = ['local', $page, $query];
		return substr(parent::fullUrl($page, $query), strlen('https://wiki.example'));
	}
};
$argumentForm = new ArgumentRenderer($formContext);
$debateForm = new \MediaWiki\Extension\DebatePHP\DebateRenderer($formContext);
$argumentQuery = new ReflectionMethod($argumentForm, 'runQueryLink');
$debateQuery = new ReflectionMethod($debateForm, 'runQueryLink');
$extra = ['0' => '0', 'blank' => '', 'missing' => null, 'flag' => false, 'yes' => true, 'literal%[field]' => 'x'];
$options = ['form' => 'Search', 'field' => 'Keyword', 'value' => '0', 'label' => false, 'extra' => $extra];
$link = $argumentQuery->invoke($argumentForm, $options);
$equal(['full', 'Special:RunQuery/Search', ['Search[Keyword]' => '0', 'Search[0]' => '0',
	'Search[flag]' => 'false', 'Search[yes]' => 'true', 'literal%[field]' => 'x', '_run' => '1']],
	end($formContext->queries), 'Argument preserves exact historical extra parameter rules');
$equal(true, str_ends_with($link, ' 0]</span>'), 'False label falls back to literal zero');
$equal($extra, $options['extra'], 'Query construction does not mutate extra options');
$formContext->failFullUrl = true;
$argumentQuery->invoke($argumentForm, ['form' => 'Search', 'field' => 'Keyword', 'value' => '0']);
$equal(['local', 'Special:RunQuery/Search', ['Search[Keyword]' => '0', '_run' => '1']],
	end($formContext->queries), 'Argument keeps full-to-local URL fallback');
$formContext->failFullUrl = false;
$link = $debateQuery->invoke($debateForm, 'Search', 'Fields', 'Keyword', '0', false, '', $extra);
$equal(['full', 'Special:RunQuery/Search', ['Fields[Keyword]' => '0', 0 => '0',
	'flag' => 'false', 'yes' => 'true', 'literal%[field]' => 'x', '_run' => '']],
	end($formContext->queries), 'Debate keeps its own historical extra parameter and run flag rules');
$equal(true, str_ends_with($link, ' 0]</span>'), 'Debate false label falls back to literal zero');
foreach ([$argumentForm, $debateForm] as $renderer) {
	$button = new ReflectionMethod($renderer, 'wkRunQueryHtmlTagButton');
	$button->invoke($renderer, 'Search', '0', '', ['ID' => 0, '_run' => '1']);
	$equal(['local', 'Special:RunQuery/Search', ['ID' => 0, '_run' => '1']],
		end($formContext->queries), 'Navigation button passes native parameters intact at context boundary');
	$button->invoke($renderer, 'Search', '0', '');
	$equal(['local', 'Special:RunQuery/Search', []], end($formContext->queries), 'Absent navigation query remains an empty map');
}
$edit = new ReflectionMethod($argumentForm, 'addDataLink');
$equal(true, str_contains($edit->invoke($argumentForm, 'Edit', 'Child', '', '', true), 'bouton-modifier'), 'Native edit flag enables modifier class');
$equal(false, str_contains($edit->invoke($argumentForm, 'Edit', 'Child', '', ''), 'bouton-modifier'), 'Default link does not get modifier class');


// Native JSON context receives a recursively native graph, including documentary references.
$equal(true, is_subclass_of(Context::class, NativeJsonContext::class), 'Native JSON is a mandatory Context contract');
$equal(true, is_subclass_of(ArgumentContext::class, NativeSemanticContext::class), 'Native semantic reads are mandatory');
$equal(false, method_exists(ArgumentContext::class, 'smwAsk'), 'No renderer-facing legacy SMW result API');
$equal('array', (new ReflectionMethod(NativeSemanticContext::class, 'readSemantic'))->getParameters()[0]->getType()->getName(), 'Semantic queries require native arrays');
$equal(false, method_exists(Context::class, 'jsonEncode'), 'Renderer interface does not accept Table JSON encoding');
$equal(false, method_exists(Context::class, 'jsonLd'), 'Renderer interface does not accept externally encoded JSON');
$graphIsNative = static function($value) use (&$graphIsNative): bool {
	if (is_object($value)) {
		return false;
	}
	if (is_array($value)) {
		foreach ($value as $child) {
			if (!$graphIsNative($child)) {
				return false;
			}
		}
	}
	return true;
};
foreach ([ArgumentRenderer::class, \MediaWiki\Extension\DebatePHP\DebateRenderer::class] as $class) {
	$isArgument = $class === ArgumentRenderer::class;
	$fixture = ['title' => $isArgument ? 'An argument with references' : 'A debate with references?',
		'args' => ['lang' => 'en', 'keywords' => '0,First,Second,Third', 'sections' => 'One,Two',
			'expanded-topic' => 'the issue', 'summary' => 'Summary',
			'bibliography' => '⟭Alice, Bob⟬Article⟬Journal⟬2⟬5⟬Section⟬12⟬Publisher⟬Paris⟬2020⟬https://example.org/a⟬',
			'pro-bibliography' => '⟭Alice, Bob⟬Article⟬Journal⟬2⟬5⟬Section⟬12⟬Publisher⟬Paris⟬2020⟬https://example.org/a⟬']];
	$context = new class($fixture) extends NativeReadTestContext {
		public array $graph = [];
		public function jsonLdData(array $data): string {
			$this->graph = $data;
			return parent::jsonLdData($data);
		}
	};
	$legacy = new ArgumentTestContext($fixture);
	$equal((new $class($legacy))->render(), (new $class($context))->render(), 'Native graph renders identical bytes with either semantic adapter');
	$equal($legacy->effects, $context->effects, 'Native graph preserves all renderer effects');
	$equal(true, $graphIsNative($context->graph), 'Entire JSON graph consists of native arrays and scalar values');
	$equal($isArgument ? 5 : 4, count($context->graph['@graph']), 'Graph retains all top-level nodes');
	$node = $context->graph['@graph'][$isArgument ? 5 : 4];
	$equal('0', $node['about'][1]['name'], 'Literal zero retained in about metadata');
	$equal($isArgument ? [1] : [1, 2], array_keys($node['citation']), 'Native reference sequence retains one-based order and repeated entries');
	$equal('Article', $node['citation'][1]['@type'], 'Documentary reference retains schema type');
	$equal('PublicationIssue', $node['citation'][1]['isPartOf']['@type'], 'Article retains issue metadata');
	$equal('PublicationVolume', $node['citation'][1]['isPartOf']['isPartOf']['@type'], 'Article retains volume metadata');
	$equal(['Alice', 'Bob'], array_values(array_column($node['citation'][1]['author'], 'name')), 'Reference author sequence remains ordered');
}

echo "$assertions native-read assertions: semantic indexing, JSON bytes, CSV isolation, optional adapters and certified fallback/cache lifetimes\n";
