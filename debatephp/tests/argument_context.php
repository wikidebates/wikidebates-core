<?php
require __DIR__ . '/bootstrap.php';
if (!function_exists('frozenParentTrace')) {
	require __DIR__ . '/frozenParentTrace.php';
}
use MediaWiki\Extension\DebatePHP\{ArgumentContext,ArgumentRenderer,I18n,JsonData,SemanticProperties,SemanticReadResult,TextEscaper};

class ArgumentTestContext implements ArgumentContext {
	public array $effects = ['preprocess' => [], 'ask' => [], 'set' => [], 'seo' => [], 'variables' => []];
	private I18n $i18n;
	public function __construct(private array $case) { $this->i18n = I18n::bundled(true); }
	public function arguments(): array { return $this->case['args']; }
	public function language(array $args): string { return $this->i18n->language($args, $this->case['lang'] ?? 'fr'); }
	public function message(string $domain, string $lang, string $key, ...$args): string { return $this->i18n->message($domain, $lang, $key, ...$args); }
	public function pageVars(): array { $t = $this->case['title']; return ['rawTitle'=>$t,'encoded'=>$this->uriEncode($t,'WIKI'),'pageUrl'=>$this->fullUrl($t),'pageId'=>'42']; }
	public function dbKey(string $page): string { return str_replace(' ', '_', $page); }
	public function titleInfo(string $text): ?array { return ['prefixedText' => str_replace('_', ' ', $text)]; }
	public array $initializationLookups = [];
	public function titleByPageId(int $pageId): ?string {
		$this->initializationLookups[] = ['offset' => count($this->effects['ask']), 'id' => $pageId];
		return $pageId === 123 ? ($this->case['init_rows'][0]['fulltext'] ?? null) : null;
	}
	public function shortDescription(string $text): string { return $this->preprocess('{{SHORTDESC: ' . $text . '}}'); }
	public function htmlTag(string $name, string $content, array $attributes, bool $xml = false): string {
		$attrs=$attributes;
		if (!$xml) { ksort($attrs,SORT_STRING); }
		$source=$xml ? '<htmltag tagname="'.$name.'"' : '{{#tag:htmltag|'.$content.'|tagname='.$name;
		foreach ($attrs as $key=>$value) { $source.=$xml ? ' '.$key.'="'.$value.'"' : '|'.$key.'='.$value; }
		return $this->preprocess($source.($xml ? '>'.$content.'</htmltag>' : '}}'));
	}
	public function expandField(string $text): string { return $this->preprocess($text); }
	// The pure renderer oracle retains the legacy trace format. Integration tests exercise raw scripts.
	public function jsonLdData(array $data): string {
		return $this->jsonLd(json_encode(JsonData::value($data), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
	}
	protected function jsonLd(string $json): string {
		$protected=str_replace(['|','='],['&#124;','&#61;'],$json);
		$protected=str_replace('/','\\/',$protected);
		$protected=str_replace('}}','} }',$protected);
		return $this->htmlTag('script',$protected,['type'=>'application/ld+json','class'=>'navigation-not-searchable']);
	}
	public function publicationDate(): ?string { return $this->case['publication_date'] ?? null; }
	public function currentDate(): string { return $this->preprocess('{{CURRENTYEAR}}-{{CURRENTMONTH}}-{{CURRENTDAY2}}'); }
	public function expandQuotes(string $text): string { return $this->preprocess($text); }
	public function autoEdit(array $params): string {
		$text='{{#autoedit:';
		foreach ($params as $key=>$value) {
			$text .= $key === 'link type' ? '| link type = '.$value : ($value === true ? '| '.$key : '| '.$key.' = '.$value);
		}
		return $this->preprocess($text.'}}');
	}
	public function preprocess(string $text): string {
		$this->effects['preprocess'][] = $text;
		if ($text === ($this->case['preprocess_fail'] ?? null)) { throw new RuntimeException('expansion failed'); }
		return str_replace('{{CURRENTYEAR}}-{{CURRENTMONTH}}-{{CURRENTDAY2}}', '2026-10-18', $text);
	}
	public function nowiki(string $text): string { return '<nowiki>' . $text . '</nowiki>'; }
	public function uriEncode(string $text, string $mode = 'QUERY'): string { return TextEscaper::uriEncode($text, $mode); }
	public function fullUrl(string $page, ?array $query = null): ?string { return 'https://wiki.example/wiki/' . $this->uriEncode($page, 'WIKI') . ($query !== null ? '?' . http_build_query($query, '', '&', PHP_QUERY_RFC1738) : ''); }
	public function localUrl(string $page, ?array $query = null): ?string { return substr($this->fullUrl($page, $query), strlen('https://wiki.example')); }
	private static function answerRows($data) {
		if (!is_array($data)) { return $data; }
		$out = [];
		foreach ($data as $key => $value) { $out[is_int($key) ? $key + 1 : $key] = self::answerRows($value); }
		return $out;
	}
	public function smwAvailable(): bool { return $this->case['smw'] ?? true; }
	/** Frozen standalone oracle: supply historical map fixtures, not a production fallback. */
	public function readArgumentMap(string $page, string $language): string {
		$property = $this->message('Argument.props', $language, 'argument_map');
		$page = trim(preg_replace('/#[^\n]*$/D', '', $page), " \t\r\n\v\f");
		if (!$this->smwAvailable() || $property === '' || $page === '' || strpbrk($page, '[]{}|<>') !== false) {
			return '';
		}
		$value = $this->readSemantic([1 => '[[' . $page . ']]', 2 => '?' . $property . '=map',
			3 => 'limit=1', 4 => 'link=none'], 'cards')->rows[1]['map'] ?? null;
		if (is_string($value)) {
			return $value;
		}
		if (is_array($value)) {
			foreach (SemanticReadResult::sequence($value) as $item) {
				if (is_array($item)) {
					$item = $item['fulltext'] ?? $item['page'] ?? $item[1] ?? null;
				}
				if (is_string($item) && trim($item, " \t\r\n\v\f") !== '') {
					return $item;
				}
			}
		}
		return '';
	}
	public function readSemantic(array $query, string $origin): SemanticReadResult {
		if (preg_match('/(?:\[\[|\?)\s*(?:Argument page name|Nom de page d\'argument|Debate name|Nom de débat)\s*(?:::|=|\||$)/mu',
			implode("\n", $query))) {
			throw new LogicException('Renderer queries a retired semantic page title');
		}
		// Only the immutable oracle supplies answers keyed by historical queries.
		$trace = isset($this->case['answers']) ? frozenParentTrace($query) : $query;
		$key = implode("\n", $trace); $this->effects['ask'][] = $trace;
		return new SemanticReadResult(isset($this->case['answers'][$key]) ? self::answerRows($this->case['answers'][$key]) : null);
	}
	public function skipEmptyParentFallback(string $origin): void {
		throw new LogicException('Uncertified test rows cannot skip a parent fallback');
	}
	public function smwSet(array $data): void { if ($this->smwAvailable()) { $this->effects['set'][] = JsonData::value(SemanticProperties::present($data)); } }
	public function seoSet(array $data): void { if ($this->case['seo'] ?? true) { $this->effects['seo'][] = JsonData::value($data); } }
	public function variableSet(string $name, string $value): void { if ($this->case['vars'] ?? true) { $this->effects['variables'][$name] = trim($value); } }
	public function variableGet(string $name): ?string { return $this->effects['variables'][$name] ?? null; }
}

if (realpath($_SERVER['SCRIPT_FILENAME']) !== __FILE__) { return; }
// Parent lists must deduplicate equivalent SMW title representations before rendering.
$parentProbe = new class(new ArgumentTestContext(['args' => [], 'title' => 'Child'])) extends ArgumentRenderer {
	public function uniqueTitles(array $titles): array {
		return $this->uniqueParentTitles(array_values($titles));
	}
};
$actual = $parentProbe->uniqueTitles([
	1 => 'Parent A', 2 => 'Parent_A', 3 => '[[Parent A|label]]',
	4 => 'Parent &amp; B', 5 => 'Parent & B', 6 => 'Parent C', 7 => ''
]);
if ($actual !== ['Parent A', 'Parent & B', 'Parent C']) {
	throw new LogicException('Parent title deduplication failed: ' . json_encode($actual));
}
set_error_handler(static function($severity, $message, $file, $line) { throw new ErrorException($message, 0, $severity, $file, $line); });
// Keep every nearby root, or exactly one nearest root when all are too deep.
// Exercise the actual renderer, including both semantic properties and the visible banner.
$breadcrumbCases = [
	'none' => [[], [], false],
	'unique-near' => [['Debate A'], ['Debate A'], false],
	'unique-deep' => [['Debate A⟭A⟭B⟭C'], ['Debate A⟭A⟭B⟭C'], true],
	'boundary' => [['Debate A⟭A⟭B', 'Debate B⟭A⟭B⟭C'], ['Debate A⟭A⟭B'], false],
	'several-near' => [['Debate B⟭A⟭B', 'Debate A', 'Debate C⟭A⟭B⟭C'],
		['Debate B⟭A⟭B', 'Debate A'], false],
	'all-deep' => [['Debate A⟭A⟭B⟭C⟭D', 'Debate B⟭A⟭B⟭C'], ['Debate B⟭A⟭B⟭C'], true],
	'tie' => [['Debate B⟭A⟭B⟭C', 'Debate A⟭A⟭B⟭C'], ['Debate A⟭A⟭B⟭C'], true],
	'tie-reversed' => [['Debate A⟭A⟭B⟭C', 'Debate B⟭A⟭B⟭C'], ['Debate A⟭A⟭B⟭C'], true],
	'shortest-per-root' => [['Debate A⟭A⟭B⟭C⟭D', 'Debate B⟭A⟭B⟭C⟭E', 'Debate A⟭A⟭B⟭C'],
		['Debate A⟭A⟭B⟭C'], true],
	'descendant' => [['Debate A⟭A⟭B⟭C⟭Previous child'], ['Debate A⟭A⟭B⟭C⟭Previous child'], true],
];
foreach (['fr', 'en'] as $lang) {
	foreach ($breadcrumbCases as $name => [$available, $selected, $tooLong]) {
		$context = new class($lang, $available) extends ArgumentTestContext {
			public function __construct(string $lang, private array $available) {
				parent::__construct(['args' => ['lang' => $lang], 'title' => 'Current child']);
			}
			public function readSemantic(array $query, string $origin): SemanticReadResult {
				$this->effects['ask'][] = $query;
				return new SemanticReadResult($origin === 'breadcrumb'
					? SemanticReadResult::values(array_map(static fn(string $chain): array => ['chain' => $chain],
						$this->available))
					: null);
			}
		};
		$text = (new ArgumentRenderer($context))->render();
		$properties = $context->effects['set'][0] ?? [];
		$breadcrumb = $context->message('Argument.props', $lang, 'breadcrumb');
		$parentDebate = $context->message('Argument.props', $lang, 'parent_debate');
		$category = $context->message('Argument.categories', $lang, 'breadcrumb_too_long');
		$expectedChains = array_map(static fn(string $chain): string => $chain . '⟭Current child', $selected);
		$expectedDebates = array_map(static fn(string $chain): string => explode('⟭', $chain)[0], $selected);
		$breadcrumbReads = array_filter($context->effects['ask'],
			static fn(array $query): bool => str_ends_with($query[2] ?? '', '=chain'));
		if (($properties[$breadcrumb] ?? []) !== $expectedChains ||
			($properties[$parentDebate] ?? []) !== $expectedDebates ||
			str_contains($text, 'class="bandeau-en-tete searchaux wk-icon-before wk-icon-parent"') !== ($selected !== []) ||
			str_contains($text, '[[Category:' . $category . ']]') !== $tooLong ||
			count($breadcrumbReads) !== 1) {
			throw new LogicException('Breadcrumb selection failed: ' . $lang . '/' . $name);
		}
	}
}
require_once __DIR__ . '/frozenNumberTrace.php';
require_once __DIR__ . '/frozenSectionTrace.php';
require_once __DIR__ . '/frozenTitleTrace.php';
$cases = json_decode(stream_get_contents(STDIN), true, 512, JSON_THROW_ON_ERROR); $out = [];
foreach ($cases as $case) {
	$row = [];
	foreach ([ArgumentRenderer::class] as $renderer) {
		$c = new ArgumentTestContext($case);
		try { $r = new $renderer($c); $text = $r->render(); $c->effects['variables'] = (object)$c->effects['variables']; $row[] = ['text' => $text, 'effects' => $c->effects,
			'frozen_effects' => frozenNumberEffects(
				frozenSectionEffects(
					frozenTitleEffects($c->effects, $case, $c->language($case['args']), true),
					$case, $c->language($case['args'])),
				$c->initializationLookups, $c->language($case['args']))]; }
		catch (Throwable $e) { $row[] = ['error' => (string)$e]; }
	}
	$out[] = $row;
}
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR);
