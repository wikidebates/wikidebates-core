<?php
require __DIR__ . '/../../tests/bootstrap.php';
require __DIR__ . '/frozen_contract.php';
require __DIR__ . '/frozenCacheKey.php';

use MediaWiki\Extension\DebatePHP\{CacheKey, DecodedReferences, JsonData};

$checks = 0;
foreach ([null, false, true, 0, '0', '', 'é', "\0:\n"] as $input) {
	try { CacheKey::semantic($input); throw new LogicException('Scalar query should be rejected'); }
	catch (TypeError $error) { $checks++; }
}
$contract = new FrozenNativeContract('cache-key-json');
mt_srand(805);
$keys = [-5, -1, 0, 1, 2, 3, 20, '', '01', '02', '-0', '0.0', '1e0', '2x', 'name', '@type', 'a', ' 0', "\0", 'é'];
$values = [null, false, true, 0, '0', '', 'name', 'é', "a\nb:c\0", 1.25];
for ($sample = 0; $sample < 2000; $sample++) {
	$a = []; $node = [];
	for ($i = 0; $i < mt_rand(1, 30); $i++) {
		$key = $keys[mt_rand(0, count($keys) - 1)];
		$a[$key] = $values[mt_rand(0, count($values) - 1)];
		$node[$key] = $i % 3 ? $a[$key] : [3 => ['name' => 'é'], 1 => '0', 2 => false];
	}
	$before = $node;
	$actual = JsonData::value($node);
	$contract->add([$a, $before], [CacheKey::semantic($a), $actual, json_encode($actual, JSON_THROW_ON_ERROR)]);
	same($before, $node, 'Native conversion preserves input');
	$checks++;
}
$contract->verify();
foreach ([[[], []], [[1 => 'é', 2 => '0'], ['é', '0']],
	[['@type' => 'Thing', 'name' => ['@id' => 'x']], ['@type' => 'Thing', 'name' => ['@id' => 'x']]]] as [$input, $expected]) {
	same($expected, JsonData::value($input), 'Dense and mapping fast paths'); $checks++;
}

$decoder = new DecodedReferences;
$native = $decoder->values('bibliography', 'A⟬B⟭C⟬D');
check(is_array($native[1]), 'Native records have no Table wrapper');
$native[1]['authors'] = 'mutation'; $native[3] = ['authors' => 'new'];
$again = $decoder->values('bibliography', 'A⟬B⟭C⟬D');
same('A', $again[1]['authors'], 'Caller cannot poison native cached list');
same(2, count($again), 'Caller cannot add records to the cached list');
$again[1]['authors'] = 'second mutation';
$combined = $decoder->values('bibliography', 'A⟬B');
same('A', $combined[1]['authors'], 'Cached blocks are isolated across lists');
same(['decoded_blocks' => 2, 'reused_blocks' => 1], $decoder->statistics(), 'Native lists still share decoded blocks');
$checks += 5;

// The shared lookup retains message order, last-label wins, and the different
// fallback policies of page-level and subsection warnings.
$warningProbe = new class {
	use \MediaWiki\Extension\DebatePHP\WarningLabels;
	public array $calls = [];
	protected function subMsg($lang, $key): string {
		$this->calls[] = [$lang, $key];
		return ['first_label' => " \tMême\f", 'second_label' => 'Même', 'zero_label' => '0'][$key] ?? '';
	}
	protected function bannerMsg($lang, $key): string { return $this->subMsg($lang, $key); }
	public function labels($lang, $keys): array { return $this->buildSummaryLabelLookup($lang, $keys); }
	public function banners($lang, $keys): array { return $this->buildBannerLabelLookup($lang, $keys); }
	public function resolve($raw, $lookup, $allowed, $aliases): string { return $this->resolveKeyFromLookup($raw, $lookup, $allowed, $aliases); }
	public function resolveBanner($raw, $lookup): string { return $this->resolveBannerKeyFromLookup($raw, $lookup); }
};
$keys = ['first', 'missing', 'second', 'zero'];
$lookup = $warningProbe->labels('fr', $keys);
same(['Même' => 'second', 0 => 'zero'], $lookup, 'Localized labels are trimmed, including literal zero');
same(array_map(static fn($k) => ['fr', $k . '_label'], $keys), $warningProbe->calls, 'Message order and count remain unchanged');
same($lookup, $warningProbe->banners('fr', $keys), 'Banner and subsection label construction agree');
same('second', $warningProbe->resolve(' Même ', $lookup, $keys, ['Même' => 'first']), 'Localized label takes priority over alias');
same('first', $warningProbe->resolve('alias', $lookup, $keys, ['alias' => 'first']), 'Explicit alias');
same('second', $warningProbe->resolve('second', $lookup, $keys, []), 'Canonical subsection key');
same('', $warningProbe->resolveBanner('second', $lookup), 'No canonical-key fallback for page banners');
same('zero', $warningProbe->resolveBanner('0', $lookup), 'Zero is a valid localized label');
same('', $warningProbe->resolve(null, $lookup, $keys, []), 'Missing warning');
same('', $warningProbe->resolve(false, $lookup, $keys, []), 'False warning');
same('', $warningProbe->resolve('unknown', $lookup, $keys, []), 'Unknown warning');
same('', $warningProbe->resolveBanner('', ['' => 'second']), 'Empty labels are never resolved');
$checks += 12;

trait NativeBannerProbe {
	public function __construct() { $this->REFERENCE_WARNING_BANNER_KEYS = ['dead_link']; }
	protected function buildSummaryLabelLookup($lang = null, array $keys = []): array { return ['dead_link' => 'dead_link']; }
	protected function renderSubsectionBanner($pv = null, $lang = null, $key = null, ?array $opts = null, ?array &$cats = null) {
		$cats[] = 'category effect';
		return '<banner>';
	}
	public function append(&$out, array &$cats): void { $this->renderReferenceItemBanners('dead_link,dead_link', null, 'en', $cats, $out); }
}
foreach ([new class extends \MediaWiki\Extension\DebatePHP\DebateRenderer { use NativeBannerProbe; },
	new class extends \MediaWiki\Extension\DebatePHP\ArgumentRenderer { use NativeBannerProbe; }] as $probe) {
	$parts = ['prefix']; $categories = [];
	$probe->append($parts, $categories);
	same(['prefix', '<banner>', '<banner>'], $parts, 'Banner append mutates caller native fragments');
	same(['category effect', 'category effect'], $categories, 'Banner category effects stay ordered');
	$empty = []; $categories = [];
	$probe->append($empty, $categories);
	same(['<banner>', '<banner>'], $empty, 'Native fragment list preserves duplicates and order');
	$legacyParts = (object)['values' => [1 => 'prefix']];
	try {
		$probe->append($legacyParts, $categories);
		throw new LogicException('Object fragment must be rejected');
	} catch (TypeError $error) {
		same([1 => 'prefix'], $legacyParts->values, 'No mutation through rejected object boundary');
	}
	$checks += 4;
}
echo "$checks native-path assertions: exact cache keys, JSON shape/order, native input isolation and warning labels\n";
