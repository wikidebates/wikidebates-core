<?php

require dirname(__DIR__, 2) . '/src/Reading/FragmentStore.php';
require dirname(__DIR__, 2) . '/src/Reading/FragmentExtractor.php';
require dirname(__DIR__, 2) . '/src/Reading/ReadingCookiePolicy.php';
require dirname(__DIR__, 2) . '/src/Reading/FilePublicationSeal.php';
require dirname(__DIR__, 2) . '/src/Reading/FileTransclusionWitness.php';
use MediaWiki\Extension\Wikidebates\Reading\FragmentStore as Store;
use MediaWiki\Extension\Wikidebates\Reading\FragmentExtractor;
use MediaWiki\Extension\Wikidebates\Reading\ReadingCookiePolicy;
use MediaWiki\Extension\Wikidebates\Reading\FilePublicationSeal;

$assertions = 0;
function check($value, string $message): void {
	global $assertions;
	if (!$value) { throw new RuntimeException($message); }
	$assertions++;
}
$dir = sys_get_temp_dir() . '/minerva-store-unit-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);
try {
	$metadata = json_decode(file_get_contents(dirname(__DIR__, 2) . '/extension.json'), true, 512, JSON_THROW_ON_ERROR);
	check($metadata['config']['WikidebatesReadingCacheTTL']['value'] === 0,
		'Reading fragments do not expire by default');
	check($metadata['config'][ReadingCookiePolicy::CONFIG]['value'] === [], 'Cookie replay disabled by default');
	$approved = ['cf_clearance', '_ga', '_ga_TEST123'];
	$header = 'cf_clearance=fixture-token; _ga=GA1.1.fixture; _ga_TEST123=fixture';
	check(ReadingCookiePolicy::allows($header, $approved, []), 'Exact configured external cookie names');
	check(ReadingCookiePolicy::allows('_ga=fixture', $approved, []), 'A subset of approved names');
	foreach (['', '0', '_ga=', '_ga=one; _ga=two', '_ga=one; unknown=two', '_ga=one; _ga_OTHER=two',
		'%5Fga=one', '_ga=one,unknown=two', '_ga="one"', "_ga=one\r\n", '_ga=one;', str_repeat('x', 8193)] as $bad) {
		check(!ReadingCookiePolicy::allows($bad, $approved, []), 'Unknown, ambiguous or malformed cookie rejected');
	}
	foreach ([false, [], ['_ga*'], ['_ga', '_ga'], ['wiki_session'], ['_ga', 1], ['name' => '_ga']] as $bad) {
		check(!ReadingCookiePolicy::allows('_ga=fixture', $bad, []), 'Invalid or missing explicit policy rejected');
	}
	check(!ReadingCookiePolicy::allows($header, $approved, ['cf_clearance']), 'MediaWiki/extension vary cookie veto');
	$chronology = 'cpPosIndex=1%401796775000%23' . str_repeat('a', 32);
	check(!ReadingCookiePolicy::allows($header . '; ' . $chronology, $approved, []), 'Chronology denied without single-primary proof');
	check(ReadingCookiePolicy::allows($header . '; ' . $chronology, $approved, [], true), 'Single-primary native encoded chronology marker');
	check(ReadingCookiePolicy::allows(rawurldecode($chronology), $approved, [], true), 'Native raw chronology marker');
	check(!ReadingCookiePolicy::allows($chronology, [], [], true), 'Chronology does not enable default-off replay');
	check(!ReadingCookiePolicy::allows($chronology, $approved, ['cpPosIndex'], true), 'Chronology vary-cookie veto');
	foreach ([$chronology . '; ' . $chronology, $chronology . '; UseDC=master', $chronology . '; wiki_session=fixture',
		'cpPosIndex=broken', 'cpPosIndex=0%401796775000%23' . str_repeat('a', 32), '%63pPosIndex=fixture'] as $bad) {
		check(!ReadingCookiePolicy::allows($bad, $approved, [], true), 'Malformed, duplicate, session or routing cookie denied');
	}
	$store = new Store($dir, 'wiki-one', 300, 4096);
	check($store->readExisting('Not created', 'android', []) === null && glob($dir . '/*') === [],
		'Read-only cache miss creates no directory or generation');
	$identity = ['revision' => 1, 'touched' => '20261022000000'];
	$generation = $store->generation('A');
	$first = $store->read('A', 'android', $identity);
	check($generation === $first['generation'], 'Generation-only and normal cold snapshots agree');
	check($first['entry'] === null, 'Cold read misses');
	$fill = $store->startFill('A');
	check(is_resource($fill) && $store->startFill('A') === false, 'Concurrent cache fills are excluded');
	check($store->publish('A', 'android', $identity, $first['generation'], '<html>Résumé</html>', ['revid' => 1], time() + 300), 'Atomic publication succeeds');
	fclose($fill);
	check($store->read('A', 'android', $identity)['entry']['body'] === '<html>Résumé</html>', 'Body bytes round-trip exactly');
	check($store->readExisting('A', 'android', $identity)['body'] === '<html>Résumé</html>', 'Existing snapshot replay');
	check($store->readExisting('A', 'android', ['revision' => 2]) === null, 'Existing snapshot checks identity');
	check($store->read('A', 'iphone', $identity)['entry'] === null, 'User agent variants are isolated');
	check($store->read('A', 'android', ['revision' => 2])['entry'] === null, 'Revision identity invalidates a file');
	$other = new Store($dir, 'wiki-two', 300, 4096);
	check($other->read('A', 'android', $identity)['entry'] === null, 'Wikis are isolated');
	$store->invalidate('A');
	check($store->generation('A') !== $generation, 'Generation-only snapshots detect invalidation');
	check(!$store->publish('A', 'android', $identity, $first['generation'], 'STALE', [], time() + 300), 'Invalidation prevents an in-flight stale writer from publishing');
	check($store->read('A', 'android', $identity)['entry'] === null, 'Invalidation removes all variants');
	$new = $store->read('A', 'android', $identity);
	check(!$store->publish('A', 'android', $identity, $new['generation'], str_repeat('x', 4097), [], time() + 300), 'Oversize bodies are not cached');
	check($store->publish('A', 'android', $identity, $new['generation'], 'CURRENT', [], time() + 300), 'New generation can publish');
	$paths = glob($dir . '/*/*/*/*.cache');
	$path = $paths[0];
	clearstatcache(true, $path);
	check(filemtime($path) > time(), 'New payload carries an expiration mtime for cheap pruning');
	check($store->prune() === 0 && is_file($path), 'Pruning preserves live payloads');
	check($store->read('A', 'android', $identity)['entry']['body'] === 'CURRENT', 'Pruning cannot alter reading behavior');
	$entry = json_decode(gzdecode(file_get_contents($path)), true);
	$entry['created'] = time() - 301;
	file_put_contents($path, gzencode(json_encode($entry)));
	check($store->read('A', 'android', $identity)['entry'] === null, 'Expired entries miss');
	check($store->prune() === 1 && !is_file($path), 'Cleanup removes expired payloads');
	$store->publish('A', 'android', $identity, $new['generation'], 'CURRENT', [], time() + 300);
	file_put_contents($path, 'corrupt payload');
	@touch($path, time() + 120);
	check($store->read('A', 'android', $identity)['entry'] === null, 'Corrupt entries miss even with a future pruning hint');
	@touch($path, time() - 120);
	check($store->prune() === 1 && !is_file($path), 'Pruning removes due corrupt entries');
	check($store->publish('A', 'android', $identity, $new['generation'], 'LEGACY', [], time() + 300), 'A new payload is available for legacy migration');
	@touch($path, time());
	check($store->prune() === 0, 'Pruning migrates valid legacy payloads without deleting them');
	clearstatcache(true, $path);
	check(filemtime($path) > time(), 'Legacy payload receives an expiration mtime');
	check($store->read('A', 'android', $identity)['entry']['body'] === 'LEGACY', 'Migrated legacy data remains valid');
	foreach (json_decode(file_get_contents(__DIR__ . '/extractor-cases.json'), true) as $case) {
		check(FragmentExtractor::extract($case['html']) === $case['expected'], 'PHP matches the actual JavaScript extractor');
	}
	$alias = new Store($dir . '/../' . basename($dir), 'wiki-one', 300, 4096);
	$snapshot = $alias->read('A', 'canonical-path', $identity);
	check($alias->publish('A', 'canonical-path', $identity, $snapshot['generation'], 'CANONICAL', [], time() + 300),
		'Equivalent noncanonical directory paths still publish atomically');
	$body = '<p>Résumé</p><blockquote>Citation</blockquote><sup class="reference"><a href="#cite_note-1">1</a></sup>' .
		'<ol class="references"><li id="cite_note-1">Référence</li></ol>' .
		'<h3>Justifications</h3><a class="wk-reading-link" data-page="Argument">Justification</a><h3>Objections</h3><p>Objection</p>';
	$vector = '<h2><span id="Summary">Summary</span></h2>' . $body . '<h2><span id="Parent_debates">Parents</span></h2>';
	$mobile = '<section id="mf-section-0"></section><h2 class="section-heading" onclick="mfTempOpenSection(1)">' .
		'<span class="indicator mf-icon"></span><span id="Summary">Summary</span></h2><section id="mf-section-1" class="collapsible-block">' .
		$body . '</section><h2><span id="Parent_debates">Parents</span></h2>';
	check(FragmentExtractor::canonical($vector) === FragmentExtractor::canonical($mobile), 'Skin scaffolding normalizes without losing any reader content');
	check(str_contains(FragmentExtractor::canonical($mobile), 'data-page="Argument"'), 'Reader interactions and attributes survive');
	check(!str_contains(FragmentExtractor::canonical($mobile), 'collapsible-block'), 'No mobile collapsible block requires CSS masking');
	check(FragmentExtractor::canonical(str_replace('<p>Résumé', '<p nonce="x">Résumé', $vector)) === '', 'Nonce-bearing full documents fail closed');
	$long = new Store($dir, 'long-wiki', 99999999, 4096);
	$snapshot = $long->read('A', 'common', $identity);
	$long->publish('A', 'common', $identity, $snapshot['generation'], 'LONG', [], time() + 99999999);
	$entry = $long->read('A', 'common', $identity)['entry'];
	check($entry['expires'] === $entry['created'] + 99999999,
		'Explicit fragment TTL is honored without a fixed 30-day cap');

	// No explicit TTL: even an old file bearing a historical 30-day
	// expiry remains valid until this page is invalidated.
	$unlimited = new Store($dir, 'unlimited-reading', 0, 4096);
	$shot = $unlimited->read('Old', 'common', $identity);
	check($unlimited->publish('Old', 'common', $identity, $shot['generation'],
		'STABLE_FRAGMENT', [], time() + 2), 'Unlimited reading fragment is eligible');
	$oldPath = glob($dir . '/' . hash('sha256', 'unlimited-reading') . '/*/*/*.cache')[0];
	$legacy = json_decode(gzdecode(file_get_contents($oldPath)), true, 512, JSON_THROW_ON_ERROR);
	$legacy['created'] = time() - 86400 * 90;
	$legacy['expires'] = $legacy['created'] + 2592000;
	file_put_contents($oldPath, gzencode(json_encode($legacy, JSON_THROW_ON_ERROR)));
	check($unlimited->read('Old', 'common', $identity)['entry']['body'] === 'STABLE_FRAGMENT',
		'Legacy fragment still loads after its old 30-day deadline');
	check($unlimited->prune() === 0 && is_file($oldPath),
		'Unlimited pruning retains old fragments');
	check($unlimited->read('Old', 'common', ['revision' => 3])['entry'] === null,
		'Unlimited fragments still obey page identity');
	$reader = '<div class="mw-parser-output"><h2><span id="Summary">Résumé</span></h2>' .
		'<p>Débat public</p><h2><span id="Parent_debates">Débats parents</span></h2></div>';
	$fullPage = '<html><body><aside><h2 id="Summary">Navigation</h2></aside>' .
		'<div id="mw-content-text">' . $reader . '</div></body></html>';
	$extracted = FragmentExtractor::fromReviewedPage($fullPage);
	check($extracted !== '' && $extracted === FragmentExtractor::canonical($reader) &&
		!str_contains($extracted, 'Navigation'), 'Reviewed extraction is confined to the article parser region');
	check(FragmentExtractor::fromReviewedPage(str_replace($reader, $reader . $reader, $fullPage)) === '',
		'Ambiguous parser region is rejected');
	check(FragmentExtractor::fromReviewedPage(str_replace('<p>Débat public</p>',
		'<p id="Summary">Débat public</p>', $fullPage)) === '', 'Duplicate section marker is rejected');
	check(FragmentExtractor::fromReviewedPage(str_replace('<p>Débat public</p>',
		'<p class="lazy-image-placeholder">Débat public</p>', $fullPage)) === '', 'Lossy mobile transform is rejected');
	check(FragmentExtractor::fromReviewedPage(str_replace('<p>Débat public</p>',
		'<p nonce="secret">Débat public</p>', $fullPage)) === '', 'Nonce-bearing page is rejected');
	$derived = $unlimited->read('Derived', 'common', $identity);
	$deadline = time() + 300;
	check($unlimited->publish('Derived', 'common', $identity, $derived['generation'],
		'DERIVED', ['_graph_html' => ['expires' => $deadline]], $deadline),
		'Derived fragment is stored under the source deadline');
	$entry = $unlimited->read('Derived', 'common', $identity)['entry'];
	check($entry['expires'] === $deadline, 'Derived deadline is not extended by unlimited TTL');
	$derivedPath = $dir . '/' . hash('sha256', 'unlimited-reading') . '/' .
		substr(hash('sha256', 'Derived'), 0, 2) . '/' . hash('sha256', 'Derived') . '/' .
		hash('sha256', 'common') . '.cache';
	$entry['expires'] = time() - 1;
	file_put_contents($derivedPath, gzencode(json_encode($entry, JSON_THROW_ON_ERROR)));
	check($unlimited->read('Derived', 'common', $identity)['entry'] === null,
		'Expired derived fragment misses even with unlimited configured TTL');
	clearstatcache(true, $derivedPath);
	check($unlimited->prune() === 0 && is_file($derivedPath),
		'Unlimited legacy maintenance does not scan without opt-in');
	check($unlimited->prune(true) === 1 && !is_file($derivedPath) && is_file($oldPath),
		'Reviewed cleanup removes expired derived data without pruning legacy fragments');
	$live = $unlimited->read('LiveDerived', 'common', $identity);
	check($unlimited->publish('LiveDerived', 'common', $identity, $live['generation'],
		'LIVE', ['_graph_html' => ['expires' => $deadline]], $deadline),
		'Fresh derived fragment can publish with an unlimited TTL');
	check($unlimited->prune(true) === 0 &&
		$unlimited->read('LiveDerived', 'common', $identity)['entry']['body'] === 'LIVE',
		'Reviewed cleanup preserves fresh derived data');
	$direct = $unlimited->read('ReviewedApi', 'common', $identity);
	check($unlimited->publish('ReviewedApi', 'common', $identity, $direct['generation'],
		'API', ['_graph_cache' => ['version' => 2]], $deadline), 'V2 direct API keeps independent parser expiry');
	$directPath = $dir . '/' . hash('sha256', 'unlimited-reading') . '/' .
		substr(hash('sha256', 'ReviewedApi'), 0, 2) . '/' . hash('sha256', 'ReviewedApi') . '/' .
		hash('sha256', 'common') . '.cache';
	$directEntry = $unlimited->readExisting('ReviewedApi', 'common', $identity);
	check($directEntry['expires'] === $deadline, 'V2 API deadline obeys parser expiry despite TTL zero');
	$directEntry['expires'] = time() - 1;
	file_put_contents($directPath, gzencode(json_encode($directEntry, JSON_THROW_ON_ERROR)));
	check($unlimited->readExisting('ReviewedApi', 'common', $identity) === null, 'Expired reviewed API cannot replay');
	check($unlimited->prune(true) === 1 && !is_file($directPath) && is_file($oldPath), 'Cleanup preserves legacy unlimited fragments');
	// Future reviewed proof versions must also obey parser expiry. Exercise
	// both reader paths, publication, pruning and finite TTL's lower bound.
	foreach ([0, 3600, 60] as $ttl) {
		foreach ([2, 3, 4] as $version) {
			$wiki = 'reviewed-api-' . $ttl . '-' . $version;
			$reviewed = new Store($dir, $wiki, $ttl, 4096);
			$shot = $reviewed->read('A', 'common', $identity);
			$expiry = time() + 300;
			check($reviewed->publish('A', 'common', $identity, $shot['generation'],
				'API', ['_graph_cache' => ['version' => $version]], $expiry),
				'Reviewed proof can publish with configured TTL');
			$entry = $reviewed->readExisting('A', 'common', $identity);
			$expected = $ttl === 0 ? $expiry : min($expiry, $entry['created'] + $ttl);
			check($entry['expires'] === $expected, 'Reviewed API preserves the earlier source/TTL deadline');
			$path = glob($dir . '/' . hash('sha256', $wiki) . '/*/*/*.cache')[0];
			clearstatcache(true, $path);
			check(filemtime($path) === $expected, 'Pruning hint preserves the same reviewed deadline');
			$entry['expires'] = time() - 1;
			file_put_contents($path, gzencode(json_encode($entry, JSON_THROW_ON_ERROR)));
			touch($path, time() - 1);
			check($reviewed->readExisting('A', 'common', $identity) === null,
				'Expired reviewed proof misses the existing-only cookie reader');
			check($reviewed->read('A', 'common', $identity)['entry'] === null,
				'Expired reviewed proof also misses the ordinary reader');
			check($reviewed->prune(true) === 1 && !is_file($path),
				'Reviewed pruning removes expired proof independent of configured TTL');
		}
	}
	$limitedDerived = new Store($dir, 'limited-derived', 3600, 4096);
	$shot = $limitedDerived->read('A', 'common', $identity);
	check($limitedDerived->publish('A', 'common', $identity, $shot['generation'],
		'LIMITED', ['_graph_html' => ['expires' => $deadline]], $deadline),
		'Derived fragment has its own deadline even with a finite longer TTL');
	$limitedPath = glob($dir . '/' . hash('sha256', 'limited-derived') . '/*/*/*.cache')[0];
	$limitedEntry = json_decode(gzdecode(file_get_contents($limitedPath)), true, 512, JSON_THROW_ON_ERROR);
	$limitedEntry['expires'] = time() - 1;
	file_put_contents($limitedPath, gzencode(json_encode($limitedEntry, JSON_THROW_ON_ERROR)));
	touch($limitedPath, time() - 1);
	check($limitedDerived->prune() === 1 && !is_file($limitedPath),
		'Normal finite-TTL cleanup honors a shorter derived source deadline');
	// Real MACs cover the original deadline. A later configuration change
	// must not shorten or extend those independently revocable publications.
	$durableIdentity = ['format' => 5, 'pageid' => 12, 'revision' => 34,
		'touched' => '20261212090000', 'epoch' => 'one', 'coreEpoch' => 'one',
		'graphContract' => str_repeat('a', 64), 'sourceEpoch' => null];
	$secret = str_repeat('fixture-secret-', 4);
	$security = str_repeat('b', 64);
	$durableFacts = static function (string $path): array {
		clearstatcache(true, $path);
		return [hash_file('sha256', $path), fileinode($path), filemtime($path), filesize($path)];
	};
	foreach ([2, 3] as $sealVersion) {
		foreach ([false, true] as $derived) {
			$wiki = 'immutable-reading-' . $sealVersion . '-' . (int)$derived;
			$metadata = $derived
				? ['_graph_html' => ['stamp' => ['version' => 3], 'expires' => time() + 240]]
				: ['_graph_cache' => ['version' => 3]];
			$publisher = new Store($dir, $wiki, 300, 8192);
			$shot = $publisher->read('A', 'common', $durableIdentity);
			$deadline = time() + 200;
			$seal = static fn(array $entry): ?array => FilePublicationSeal::create(
				$entry, 'reading', $wiki, 'A', 'common', $secret, $security, $sealVersion === 3 ? [] : null);
			check($publisher->publish('A', 'common', $durableIdentity, $shot['generation'],
				'DURABLE', $metadata, $deadline, $seal), 'Publish actual sealed Reading fixture');
			$path = glob($dir . '/' . hash('sha256', $wiki) . '/*/*/*.cache')[0];
			$entry = $publisher->readSealedCandidate('A', 'common');
			check($entry !== null && FilePublicationSeal::verifies($entry, 'reading', $wiki, 'A', 'common', $secret),
				'Original publication authenticates');
			// A second independent synthetic past publication, with its own
			// authentic original seal, avoids wall-clock sleeps in unit tests.
			unset($entry['retention']);
			$entry['created'] = time() - 10;
			$entry['retention'] = $seal($entry);
			file_put_contents($path, gzencode(json_encode($entry, JSON_THROW_ON_ERROR)));
			touch($path, time() - 100);
			$facts = $durableFacts($path);
			foreach ([1, 3600, 0] as $configuredTtl) {
				$reader = new Store($dir, $wiki, $configuredTtl, 8192);
				check($reader->readExisting('A', 'common', $durableIdentity) === $entry,
					'Exact reviewed publication survives changed TTL');
				$candidate = $reader->readSealedCandidate('A', 'common');
				check($candidate === $entry && FilePublicationSeal::verifies($candidate, 'reading', $wiki, 'A', 'common', $secret),
					'Original sealed candidate and MAC survive changed TTL');
				check($reader->prune(true) === 0 && $durableFacts($path) === $facts,
					'Reviewed cleanup preserves hash/inode/mtime/size');
			}
			$control = $entry;
			unset($control['retention']);
			file_put_contents($path, gzencode(json_encode($control, JSON_THROW_ON_ERROR)));
			check((new Store($dir, $wiki, 1, 8192))->readExisting('A', 'common', $durableIdentity) === null,
				'Unsealed reviewed control retains old TTL behavior');
			$entry['expires'] = time() - 1;
			unset($entry['retention']);
			$entry['retention'] = $seal($entry);
			file_put_contents($path, gzencode(json_encode($entry, JSON_THROW_ON_ERROR)));
			touch($path, time() + 240);
			$reader = new Store($dir, $wiki, 3600, 8192);
			check($reader->readSealedCandidate('A', 'common') === null &&
				$reader->prune(true) === 1 && !is_file($path),
				'Longer TTL cannot extend expired sealed Reading');
		}
	}
	echo "READING_IMMUTABLE_DEADLINE=PASS\n";

	// Neutral Reading is a different proof shape, not a way to promote
	// arbitrary V2 graph data or a mismatched render reason to durable files.
	// The store is tested only as a candidate filter; the integration lab
	// must still prove real publication, MAC, subject and visibility checks.
	$neutralStamp = ['namespace' => 0, 'title' => 'A', 'revision' => 34,
		'reason' => 'wikidebates-current-api-parse', 'version' => 2,
		'contract' => $durableIdentity['graphContract'], 'epoch' => null,
		'valid_until' => null, 'nodes' => [], 'recent_sample' => null];
	foreach ([false, true] as $derived) {
		$wiki = 'neutral-reading-filter-' . (int)$derived;
		$store = new Store($dir, $wiki, 300, 8192);
		$stamp = array_replace($neutralStamp, ['reason' => $derived ? 'page-view' : 'wikidebates-current-api-parse']);
		$deadline = time() + 200;
		$metadata = static fn(array $proof): array => $derived
			? ['_graph_html' => ['stamp' => $proof, 'expires' => $deadline]]
			: ['_graph_cache' => $proof];
		$publish = static function (array $metadata, int $version) use (
			$store, $wiki, $secret, $security, $deadline, $durableIdentity
		): void {
			$shot = $store->read('A', 'common', $durableIdentity);
			$seal = static fn(array $entry): ?array => FilePublicationSeal::create(
				$entry, 'reading', $wiki, 'A', 'common', $secret, $security, $version === 3 ? [] : null);
			check($store->publish('A', 'common', $durableIdentity, $shot['generation'],
				'NEUTRAL', $metadata, $deadline, $seal), 'Disposable candidate-filter publication');
		};
		$publish($metadata($stamp), 3);
		$entry = $store->readSealedCandidate('A', 'common');
		check($entry !== null && FilePublicationSeal::verifies($entry, 'reading', $wiki, 'A', 'common', $secret),
			'Authentic V3 neutral candidate, exact direct/derived reason');
		$store->invalidateIndirect('A');
		check($store->readSealedCandidate('A', 'common') === null &&
			$store->readSealedCandidate('A', 'common', true) === $entry,
			'Only explicitly enabled source-bearing neutral candidate crosses indirect fence');
		$publish($metadata($stamp), 2);
		check($store->readSealedCandidate('A', 'common') === null, 'V2 seal cannot introduce neutral replay');
		foreach ([
			'epoch' => 1, 'valid_until' => 1, 'recent_sample' => str_repeat('f', 64),
			'nodes' => [['id' => 12, 'revision' => 34, 'title' => 'A']],
			'reason' => $derived ? 'wikidebates-current-api-parse' : 'page-view',
		] as $field => $value) {
			$publish($metadata(array_replace($stamp, [$field => $value])), 3);
			check($store->readSealedCandidate('A', 'common') === null, 'Refuse non-neutral proof: ' . $field);
		}
		$missing = $stamp;
		unset($missing['recent_sample']);
		$publish($metadata($missing), 3);
		check($store->readSealedCandidate('A', 'common') === null, 'Refuse incomplete neutral proof');
		$publish(['_graph_cache' => $neutralStamp, '_graph_html' => ['stamp' => $stamp]], 3);
		check($store->readSealedCandidate('A', 'common') === null, 'Refuse ambiguous direct/derived proof');
	}
	echo "READING_NEUTRAL_CANDIDATE_FILTER=PASS\n";
	// Real immutable second-slot storage; the HTTP lab separately tests
	// live proof admission and historical source revocation.
	$wiki = 'ordinary-reading-replacement';
	$store = new Store($dir, $wiki, 300, 8192);
	$metadata = ['_graph_cache' => ['version' => 3]];
	$seal = static fn(array $entry): ?array => FilePublicationSeal::create(
		$entry, 'reading', $wiki, 'A', 'common', $secret, $security, []);
	$shot = $store->read('A', 'common', $durableIdentity);
	$deadline = time() + 200;
	check(!$store->publish('A', 'common', $durableIdentity, $shot['generation'],
		'NO ORIGINAL', $metadata, $deadline, $seal, false, true), 'Second slot requires original');
	check($store->publish('A', 'common', $durableIdentity, $shot['generation'],
		'ORIGINAL', $metadata, $deadline, $seal), 'Publish original Reading');
	$path = glob($dir . '/' . hash('sha256', $wiki) . '/*/*/*.cache')[0];
	$facts = $durableFacts($path);
	$store->invalidateIndirect('A');
	$shot = $store->read('A', 'common', $durableIdentity);
	check(!$store->publish('A', 'common', $durableIdentity, $shot['generation'],
		'UNSEALED', $metadata, $deadline, null, false, true), 'Second slot requires its own V3 seal');
	check($store->publish('A', 'common', $durableIdentity, $shot['generation'],
		'SUCCESSOR', $metadata, $deadline, $seal, false, true), 'Independent second slot published');
	$second = $store->readExisting('A', 'common', $durableIdentity, true);
	check($second['body'] === 'SUCCESSOR' &&
		FilePublicationSeal::verifies($second, 'reading', $wiki, 'A', 'common', $secret),
		'Second file authenticates with its own deadline and body');
	check($store->readSealedCandidate('A', 'common', true)['body'] === 'ORIGINAL' &&
		$durableFacts($path) === $facts, 'Original facts unchanged');
	check(!$store->publish('A', 'common', $durableIdentity, $shot['generation'],
		'OVERWRITE', $metadata, $deadline, $seal, false, true) &&
		$store->readExisting('A', 'common', $durableIdentity, true) === $second,
		'Living second seal remains immutable');
	$store->invalidate('A');
	check($store->readSealedCandidate('A', 'common', true) === null &&
		$store->readSealedCandidate('A', 'common', true, true) === null &&
		!$store->publish('A', 'common', $durableIdentity, $shot['generation'],
			'STALE', $metadata, $deadline, $seal, false, true), 'Hard invalidation removes both slots and fences writes');
	echo "READING_REPLACEMENT_SLOT=PASS\n";

	$unlimited->invalidate('Derived');
	$unlimited->invalidate('Old');
	check($unlimited->read('Old', 'common', $identity)['entry'] === null,
		'Direct page invalidation still removes unlimited fragments');
	try {
		new Store($dir, 'negative-ttl', -1, 4096);
		throw new RuntimeException('Negative TTL accepted');
	} catch (RuntimeException $e) {
		check($e->getMessage() === 'Cache directory or limits are not usable',
			'Negative fragment TTL remains invalid');
	}

	// Maintenance scope is not a cache-admission exception. Use the real
	// filesystem queue and injected PRIMARY snapshots to exercise the races.
	require_once dirname(__DIR__, 2) . '/src/Reading/CachePreparationQueue.php';
	require_once dirname(__DIR__, 2) . '/src/Reading/CachePreparationCoordinator.php';
	if (!defined('NS_FILE')) { define('NS_FILE', 6); }
	if (!defined('NS_MEDIAWIKI')) { define('NS_MEDIAWIKI', 8); }
	if (!defined('NS_USER')) { define('NS_USER', 2); }
	$queue = new \MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue($dir, 'scope-test');
	$scope = \MediaWiki\Extension\Wikidebates\Reading\CachePreparationCoordinator::class;
	foreach ([0, 1, 2, 4, 7, 9, 10, 14, 102, 3201] as $ns) {
		check(!$scope::isExcludedNamespace($ns), 'Other namespaces retain normal preparation');
	}
	check($scope::isExcludedNamespace(NS_FILE) && $scope::isExcludedNamespace(NS_MEDIAWIKI) &&
		$scope::isExcludedNamespace(3200), 'File, interface and Archive pages excluded from maintenance');
	$primary = new class {
		public array $row = ['page_id' => 1747, 'page_latest' => 101,
			'page_namespace' => 4, 'page_content_model' => 'flow-board'];
		public function selectRow($table, $fields, $where, $caller) {
			check($table === 'page' && $fields === ['page_namespace', 'page_content_model'] &&
				array_keys($where) === ['page_id', 'page_latest'], 'Exact PRIMARY scope lookup');
			return array_intersect_key($this->row, $where) === $where
				? (object)array_intersect_key($this->row, array_flip($fields)) : false;
		}
	};
	check($scope::isExcludedPage($primary, 1747, 101), 'Flow board excluded even outside Archive');
	check(!$scope::isExcludedPage($primary, 1747, 100) && !$scope::isExcludedPage($primary, 1748, 101),
		'No exclusion for a different revision or page');
	$primary->row['page_content_model'] = 'wikitext';
	check(!$scope::isExcludedPage($primary, 1747, 101), 'Ordinary project page remains in scope');
	$primary->row['page_namespace'] = 3200;
	check($scope::isExcludedPage($primary, 1747, 101), 'Archive wikitext excluded too');
	$primary->row['page_content_model'] = 'Scribunto';
	check($scope::isExcludedPage($primary, 1747, 101), 'Archived Lua excluded');
	$primary->row['page_namespace'] = 828;
	check(!$scope::isExcludedPage($primary, 1747, 101), 'No generic Scribunto exclusion');
	$primary->row['page_namespace'] = NS_USER;
	foreach (['css', 'javascript'] as $model) {
		$primary->row['page_content_model'] = $model;
		check($scope::isExcludedPage($primary, 1747, 101), 'User code excluded by current model');
		check(!$scope::isExcludedPage($primary, 1747, 100), 'Stale user code revision not excluded');
	}
	$primary->row['page_content_model'] = 'wikitext';
	check(!$scope::isExcludedPage($primary, 1747, 101), 'Ordinary user page remains in scope');
	$primary->row['page_namespace'] = 0;
	$primary->row['page_content_model'] = 'css';
	check(!$scope::isExcludedPage($primary, 1747, 101), 'No generic CSS exclusion outside user namespace');
	$namespace = NS_FILE;
	$revision = 101;
	$latest = static function (int $id) use (&$revision): int { return $revision; };
	$excluded = static function (int $id, int $expected) use (&$namespace, &$revision, $scope): bool {
		return $expected === $revision && $scope::isExcludedNamespace($namespace);
	};
	$identity = static fn(int $id): string => 'public-fixture';
	$phases = [];
	$prepare = static function (string $phase, int $id) use (&$phases): array {
		$phases[] = $phase;
		return ['ok' => true, 'status' => 'HIT'];
	};
	$coordinator = new $scope($queue, null, $excluded);
	$queue->enqueue(1, 101);
	$result = $coordinator->process($queue->current(1), $latest, $prepare, $identity);
	check($result['state'] === 'discarded-out-of-scope' && $result['phases'] === [] &&
		$queue->current(1) === null && $phases === [], 'Existing File request discarded without rendering');
	$namespace = NS_MEDIAWIKI;
	$result = $coordinator->processUnqueued(2, 101, $latest, $prepare, $identity);
	check($result['state'] === 'skipped-out-of-scope' && $phases === [],
		'Historical interface page skipped without rendering');
	// Exercise actual scope lookup, not just the namespace-only fixture.
	$actualScope = new $scope($queue, null,
		static fn(int $id, int $revision): bool => $scope::isExcludedPage($primary, $id, $revision));
	foreach ([[3200, 'Scribunto'], [3200, 'wikitext'], [4, 'flow-board'],
		[NS_USER, 'css'], [NS_USER, 'javascript']] as [$ns, $model]) {
		$primary->row['page_namespace'] = $ns;
		$primary->row['page_content_model'] = $model;
		$queue->enqueue(1747, 101);
		$result = $actualScope->process($queue->current(1747), $latest, $prepare, $identity);
		check($result['state'] === 'discarded-out-of-scope' && $result['phases'] === [] &&
			$queue->current(1747) === null && $phases === [], 'Excluded request needs no renderer');
		$result = $actualScope->processUnqueued(1747, 101, $latest, $prepare, $identity);
		check($result['state'] === 'skipped-out-of-scope' && $result['phases'] === [] && $phases === [],
			'Excluded historical page needs no renderer');
	}
	$namespace = 0;
	$queue->enqueue(3, 101);
	$result = $coordinator->process($queue->current(3), $latest, $prepare, $identity);
	check($result['state'] === 'acknowledged' && $phases === $scope::PHASES,
		'Main namespace still requires all phases');
	$phases = [];
	$queue->enqueue(4, 101);
	$refused = static fn(string $phase, int $id): array =>
		['ok' => false, 'status' => 'BYPASS-parser-revision'];
	$result = $coordinator->process($queue->current(4), $latest, $refused, $identity);
	check($result['state'] === 'retry' && $queue->current(4) !== null,
		'Parser revision refusal on a normal page remains a retry');
	$namespace = NS_FILE;
	$queue->enqueue(5, 101);
	$checks = 0;
	$move = static function () use (&$checks): bool { return ++$checks === 1; };
	$racing = new $scope($queue, null, $move);
	$result = $racing->process($queue->current(5), $latest, $prepare, $identity);
	check($result['state'] === 'superseded' && $queue->current(5) !== null && $phases === [],
		'Move into scope before locked removal keeps the request');
	$checks = 0;
	$result = $racing->processUnqueued(6, 101, $latest, $prepare, $identity);
	check($result['state'] === 'retry-page-changed' && $phases === [],
		'Historical move into scope is not checkpointed as excluded');
	$queue->enqueue(7, 101);
	$old = $queue->current(7);
	$queue->recordRestoredPage(7, $latest);
	$result = $coordinator->process($old, $latest, $prepare, $identity);
	check($result['state'] === 'superseded' && $queue->current(7)['generation'] !== $old['generation'],
		'Excluded namespace cannot remove a newer queue generation');
	$queue->enqueue(8, 101);
	$revision = 102;
	$result = $coordinator->process($queue->current(8), $latest, $prepare, $identity);
	check($result['state'] === 'revision-changed-or-deleted' && $queue->current(8)['revisionId'] === 102,
		'Obsolete request reconciles before exclusion');
	$revision = 101;
	// Standalone Reading can skip only a positively witnessed no-cache policy.
	$vectorPolicy = ['ok' => true, 'status' => 'SKIPPED_CACHE_POLICY'];
	$mobilePolicy = ['ok' => true, 'status' => 'BYPASS-parser-expiry'];
	foreach ([
		[$vectorPolicy, $mobilePolicy, true],
		[$vectorPolicy, ['ok' => true, 'status' => 'android=BYPASS-parser-expiry;iphone=BYPASS-parser-expiry'], true],
		[$vectorPolicy, ['ok' => true, 'status' => 'android=BYPASS-parser-expiry;iphone=HIT'], false],
		[$vectorPolicy, ['ok' => true, 'status' => 'BYPASS-header-set-cookie'], false],
		[$vectorPolicy, ['ok' => false, 'status' => 'BYPASS-parser-expiry'], false],
		[['ok' => true, 'status' => 'SKIPPED_NONCONTENT'], $mobilePolicy, false],
		[['ok' => false, 'status' => 'RETRY_REVIEWED_PARSER_EXPIRY'], $mobilePolicy, false],
		[['ok' => true, 'status' => 'CREATED'], $mobilePolicy, false],
	] as [$vectorOutcome, $mobileOutcome, $expected]) {
		$probes = [];
		$confirmed = $scope::confirmReadingNoCache(static fn(): bool => true,
			static function (string $phase) use (&$probes, $vectorOutcome, $mobileOutcome): array {
				$probes[] = $phase;
				return $phase === 'vector' ? $vectorOutcome : $mobileOutcome;
			});
		check($confirmed === $expected, 'Only explicit concordant Reading no-cache evidence advances');
		check($probes === ($vectorOutcome === $vectorPolicy ? ['vector', 'minerva'] : ['vector']),
			'No unnecessary mobile probe without desktop policy evidence');
	}
	foreach ([1, 2, 3] as $breakAt) {
		$checks = 0;
		check(!$scope::confirmReadingNoCache(static function () use (&$checks, $breakAt): bool {
			return ++$checks < $breakAt;
		}, static fn(string $phase): array => $phase === 'vector' ? $vectorPolicy : $mobilePolicy),
			'Changed graph or public revision never authorizes a Reading skip');
	}
	echo "CACHE_PREPARATION_SCOPE=PASS\n";

	// Exercise the real observer before publication; no MediaWiki services
	// are needed for these refusals. The fake output exposes only its proof,
	// cache lifetime and revision, like the actual ParserOutput boundary.
	require_once dirname(__DIR__, 2) . '/src/ArgumentGraph/GraphRenderCache.php';
	require_once dirname(__DIR__, 2) . '/src/Reading/GraphHtmlCache.php';
	require_once dirname(__DIR__, 2) . '/src/Reading/VectorCacheEligibility.php';
	require_once dirname(__DIR__, 2) . '/src/Reading/CachePreparationResults.php';
	$htmlCache = \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::class;
	$results = \MediaWiki\Extension\Wikidebates\Reading\CachePreparationResults::class;
	$vector = \MediaWiki\Extension\Wikidebates\Reading\VectorCacheEligibility::class;
	$candidates = new ReflectionProperty($htmlCache, 'candidates');
	$out = new class {
		public int $revision = 101;
		public function getRevisionId(): int { return $this->revision; }
	};
	$state = (object)['identity' => ['revision' => 101], 'seen' => false, 'stamp' => null, 'blocked' => null];
	$map = new WeakMap();
	$map[$out] = $state;
	$candidates->setValue(null, $map);
	$output = new class {
		public mixed $proof = ['status' => 'blocked'];
		public function getExtensionData(string $key): mixed { return $this->proof; }
		public ?int $revision = 101;
		public bool $cacheable = false;
		public function isCacheable(): bool { return $this->cacheable; }
		public function getCacheRevisionId(): ?int { return $this->revision; }
	};
	$htmlCache::observeOutput($out, $output);
	check($state->blocked === 'parser-proof-blocked', 'Explicit graph refusal outranks zero parser lifetime');
	$output->proof = null;
	$htmlCache::observeOutput($out, $output);
	check($state->blocked === 'parser-proof-blocked', 'Later parser expiry cannot conceal graph refusal');
	$state->blocked = null;
	$htmlCache::observeOutput($out, $output);
	check($state->blocked === 'parser-expiry', 'Ordinary zero parser lifetime retains its distinct diagnostic');
	$output->revision = 100;
	$htmlCache::observeOutput($out, $output);
	check($state->blocked === 'parser-revision', 'A stale zero-lifetime parser output is not a cache-policy skip');
	$output->revision = 101;
	$htmlCache::observeOutput($out, $output);
	check($state->blocked === 'parser-revision', 'Later expiry cannot mask a stale revision');
	$state->blocked = null;
	$output->revision = null;
	$htmlCache::observeOutput($out, $output);
	check($state->blocked === 'parser-expiry', 'Fresh uncached native output uses the exact Article revision');
	$state->blocked = null;
	$out->revision = 100;
	$htmlCache::observeOutput($out, $output);
	check($state->blocked === 'parser-revision', 'Uncached output with wrong Article revision cannot skip');
	$state->blocked = null;
	$out->revision = 101;
	$output->cacheable = true;
	$htmlCache::observeOutput($out, $output);
	check($state->blocked === 'parser-revision', 'Cacheable output must still provide exact parser revision');
	$candidates->setValue(null, null);
	$status = $vector::reviewedResponseFailure('BYPASS; reason=parser-proof-blocked', []);
	check($status === 'RETRY_REVIEWED_PARSER_BLOCKED', 'Vector reports the precise proof refusal');
	$report = json_encode(['pageId' => 101, 'state' => $status]);
	check($results::knownVectorFailure(101, $report) === $status &&
		$results::interpret('vector', 101, 0, $report) === ['ok' => false, 'status' => $status],
		'Vector proof refusal is not an acknowledgement even on exit zero');
	$report = 'Completed 1 pages; ' . json_encode(['BYPASS' => 1, 'bypassReasons' => ['parser-proof-blocked' => 1]]);
	check($results::interpret('minerva', 101, 0, $report) ===
		['ok' => false, 'status' => 'BYPASS-parser-proof-blocked'], 'Minerva proof refusal is not a safe skip');
	foreach ([$status, 'BYPASS-parser-proof-blocked', 'BYPASS-retained-file', 'deferred-reviewed-html'] as $index => $reason) {
		$id = 101 + $index;
		$queue->enqueue($id, 101);
		$record = $queue->current($id);
		check($queue->deferRetry($record, $reason, 1700000000) &&
			$queue->current($id)['retryReason'] === $reason &&
			$queue::retryDeferred($queue->current($id), 1700000899) &&
			!$queue::retryDeferred($queue->current($id), 1700000900),
			'Proof or retained-file retry uses bounded cooldown: ' . $reason);
	}
	echo "CACHE_REFUSAL_CLASSIFICATION=PASS\n";

	$private = 'private, no-store, max-age=0';
	$desktop = '<html><body class="skin-vector-2022">No cache</body></html>';
	$expiry = 'BYPASS; reason=parser-expiry';
	check($vector::reviewedNoCachePolicy(200, $expiry, $private, $desktop, 'vector-2022', false, []),
		'Exact complete reviewed zero-lifetime desktop response is a policy skip');
	$chronology = 'cpPosIndex=1%402%23' . str_repeat('a', 32) . '; Path=/';
	check($vector::reviewedNoCachePolicy(200, $expiry, $private, $desktop, 'vector-2022', false, [$chronology]),
		'Native chronology-only cookie does not prevent an explicit no-cache skip');
	check(!$vector::reviewedNoCachePolicy(200, $expiry, $private, $desktop, 'vector-2022', false, [$chronology, 'x=y']) &&
		!$vector::reviewedNoCachePolicy(200, $expiry, $private, $desktop, 'vector-2022', false, ['cpPosIndex=invalid']) &&
		!$vector::reviewedNoCachePolicy(200, 'BYPASS; reason=parser-proof-blocked', $private, $desktop,
			'vector-2022', false, [$chronology]), 'Additional or malformed cookie and proof refusal remain retries');
	check($vector::reviewedResponseState(200, $expiry, $private, $desktop, 'vector-2022') ===
		'RETRY_REVIEWED_RESPONSE', 'Policy skip is never a successful reviewed HTML publication');
	foreach (['parser-deadline-elapsed', 'parser-proof-blocked', 'parser-proof-missing',
		'parser-revision', 'retained-file', 'security-fence', 'storage-error'] as $reason) {
		check(!$vector::reviewedNoCachePolicy(200, 'BYPASS; reason=' . $reason, $private, $desktop,
			'vector-2022', false, []), 'Do not reclassify refusal: ' . $reason);
	}
	check(!$vector::reviewedNoCachePolicy(503, $expiry, $private, $desktop, 'vector-2022', false, []) &&
		!$vector::reviewedNoCachePolicy(200, $expiry, 'public', $desktop, 'vector-2022', false, []) &&
		!$vector::reviewedNoCachePolicy(200, $expiry, $private, '<body class="skin-vector-2022">',
			'vector-2022', false, []) &&
		!$vector::reviewedNoCachePolicy(200, $expiry, $private, $desktop, 'vector', false, []) &&
		!$vector::reviewedNoCachePolicy(200, $expiry, $private, $desktop, 'vector-2022', true, []) &&
		!$vector::reviewedNoCachePolicy(200, $expiry, $private, $desktop, 'vector-2022', false, ['x=y']),
		'Unverified transport, document, skin, legacy header and cookie remain refusals');
	$coordinator = new $scope($queue);
	$phases = [];
	$policy = static function (string $phase, int $id) use (&$phases, $results): array {
		$phases[] = $phase;
		return match ($phase) {
			'vector' => $results::interpret('vector', $id, 0,
				json_encode(['pageId' => $id, 'state' => 'SKIPPED_CACHE_POLICY', 'mode' => 'reviewed-http'])),
			'minerva' => $results::interpret('minerva', $id, 0, 'Completed 1 pages; ' .
				json_encode(['BYPASS' => 1, 'bypassReasons' => ['parser-expiry' => 1]])),
			default => throw new RuntimeException('No-cache Reading must not render'),
		};
	};
	$queue->enqueue(201, 101);
	$result = $coordinator->process($queue->current(201), $latest, $policy, $identity);
	check($result['state'] === 'acknowledged' && $queue->current(201) === null &&
		$result['phases']['reading'] === 'skipped-cache-policy' && $phases === ['vector', 'minerva'],
		'Confirmed explicit policy acknowledges queue without rendering Reading');
	$phases = [];
	$result = $coordinator->processUnqueued(202, 101, $latest, $policy, $identity);
	check($result['state'] === 'skipped-cache-policy' && $phases === ['vector', 'minerva'],
		'Confirmed no-cache policy checkpoints the daily cursor');
	$queue->enqueue(203, 101);
	$noMobileProof = static fn(string $phase, int $id): array => $phase === 'vector' ?
		['ok' => true, 'status' => 'SKIPPED_CACHE_POLICY'] :
		['ok' => false, 'status' => 'BYPASS-parser-proof-blocked'];
	$result = $coordinator->process($queue->current(203), $latest, $noMobileProof, $identity);
	check($result['state'] === 'retry' && $queue->current(203) !== null &&
		!isset($result['phases']['reading']), 'Desktop policy must not acknowledge mobile graph refusal');
	echo "REVIEWED_ZERO_PARSER_EXPIRY=PASS\n";



	// A local hit is the only result that may omit a real targeted child.
	require_once dirname(__DIR__, 2) . '/src/Reading/CachePreparationCommands.php';
	require_once dirname(__DIR__, 2) . '/src/Reading/ParallelBackfillState.php';
	require_once dirname(__DIR__, 2) . '/src/Reading/ParallelBackfillJournal.php';
	$commandClass = \MediaWiki\Extension\Wikidebates\Reading\CachePreparationCommands::class;
	$calls = 0;
	$fallback = static function () use (&$calls): array {
		$calls++;
		return ['ok' => false, 'status' => 'retry'];
	};
	foreach (['vector' => 'LOCAL_HIT', 'minerva' => 'LOCAL_HIT', 'reading' => 'already-valid'] as $phase => $hit) {
		check($commandClass::preferLocal($phase, static fn() => $hit, $fallback) ===
			['ok' => true, 'status' => $hit], 'Local certified phase avoids targeted child');
		foreach ([null, 'missing', 'SKIPPED_CACHE_POLICY', 'BYPASS-parser-expiry', 'created'] as $miss) {
			check($commandClass::preferLocal($phase, static fn() => $miss, $fallback) ===
				['ok' => false, 'status' => 'retry'], 'Non-hit uses the unchanged fallback result');
		}
	}
	check($calls === 15, 'Only misses ran targeted children');
	check($commandClass::preferLocal('reading', static function () {
		throw new RuntimeException('probe unavailable');
	}, $fallback)['ok'] === false && $calls === 16, 'Probe errors cannot acknowledge a page');

	$laneClass = \MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillState::class;
	$journalClass = \MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillJournal::class;
	$before = $laneClass::create(0, 100, 3)->completed(0, 12)->exhausted(1)->completed(2, 80);
	$after = $before->expanded(6);
	$remaining = static function ($state): array {
		$ids = [];
		foreach ($state->lanes() as $lane) {
			if (!$lane['done'] && $lane['after'] < $lane['end']) {
				array_push($ids, ...range($lane['after'] + 1, $lane['end']));
			}
		}
		return $ids;
	};
	check(count($after->lanes()) === 6 && $remaining($before) === $remaining($after) &&
		$before->contiguousAfter() === $after->contiguousAfter(), 'Expansion retains exactly the unfinished IDs');
	$expQueue = new \MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue($dir, 'expansion-test');
	$expJournal = new $journalClass($expQueue, 'expansion-test');
	$signature = str_repeat('a', 64);
	$old = $expJournal->activate(0, 100, 3, $signature);
	foreach (range(0, 2) as $lane) { $expJournal->exhausted($old['run_id'], $lane); }
	$expJournal->markComplete($old['run_id']);
	$expQueue->saveDailyCursor(9);
	$run = $expJournal->activate(0, 100, 3, $signature, true, true, false, null, 9,
		false, $journalClass::MAIN_SCOPE);
	$expJournal->completed($run['run_id'], 0, 12, 'complete', ['vector' => 'LOCAL_HIT']);
	$expJournal->exhausted($run['run_id'], 1);
	$expJournal->completed($run['run_id'], 2, 80, 'complete', ['reading' => 'already-valid']);
	$expJournal->stop();
	$expJournal->markPaused($run['run_id']);
	$paused = $expJournal->snapshot();
	$resume = static fn(bool $expand) => $expJournal->activate(0, 120, 6, $signature,
		false, true, false, null, 9, false, $journalClass::MAIN_SCOPE, $expand);
	$refused = false;
	try { $resume(false); } catch (RuntimeException $error) { $refused = true; }
	check($refused && $expJournal->snapshot() === $paused, 'Implicit lane changes remain refused');
	$held = $expJournal->tryLockLane(63);
	$refused = false;
	try { $resume(true); } catch (RuntimeException $error) { $refused = true; }
	finally { fclose($held); }
	check($refused && $expJournal->snapshot() === $paused, 'A live queue child blocks lane expansion');
	$expanded = $resume(true);
	check($expanded['run_id'] !== $paused['run_id'] && $expanded['metrics'] === $paused['metrics'] &&
		$expanded['high_watermark'] === 100 && $expQueue->dailyCursor() === 9 &&
		$remaining(new $laneClass($expanded['lanes'])) === $remaining(new $laneClass($paused['lanes'])),
		'Explicit paused expansion preserves counters, high-water mark, daily cursor and unfinished IDs');
	echo "REVIEWED_LOCAL_AND_LANE_EXPANSION=PASS\n";

	echo json_encode(['assertions' => $assertions, 'result' => 'PASS']) . "\n";
} finally {
	$iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
	foreach ($iterator as $path) { $path->isDir() ? rmdir($path->getPathname()) : unlink($path->getPathname()); }
	rmdir($dir);
}
