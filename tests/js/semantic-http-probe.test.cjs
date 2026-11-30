'use strict';

const assert = require('node:assert/strict');
const http = require('node:http');
const test = require('node:test');

const { parseOptions, makeSurfaces, runProbe } = require('../../maintenance/probeSemanticHttp.cjs');

test('HTTP cache probe reads real GET surfaces without editing pages', async () => {
	let value = 'before-marker';
	const requests = [];
	const server = http.createServer((request, response) => {
		const url = new URL(request.url, 'http://127.0.0.1');
		requests.push({ method: request.method, path: url.pathname,
			pageTitle: url.searchParams.get('title') || url.searchParams.get('page') });
		response.setHeader('Cache-Control', 'private, max-age=0');
		response.setHeader('CF-Cache-Status', 'DYNAMIC');
		response.setHeader('X-Cache', 'MISS');
		response.setHeader('Content-Type', url.pathname.endsWith('/api.php')
			? 'application/json' : 'text/html; charset=utf-8');
		if (url.pathname.endsWith('/api.php')) {
			response.end(JSON.stringify({
				wikidebatesreading: {
					html: '<div>' + value + '</div>',
					source: 'fragment-cache'
				}
			}));
		} else {
			response.end('<html><main>' + value + '</main></html>');
		}
	});
	await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
	try {
		const origin = 'http://127.0.0.1:' + server.address().port;
		const title = 'Dieu existe-t-il ?';
		const beforeOptions = parseOptions([
			'--base=' + origin, '--title=' + title, '--iterations=2',
			'--expect-html=before-marker', '--expect-fragment=before-marker'
		]);
		assert.equal(makeSurfaces(beforeOptions).length, 4);
		const before = await runProbe(beforeOptions);
		assert.equal(before.passed, true);
		assert.equal(before.results.vector.stable, true);
		assert.equal(before.results.fragment_minerva.last.source, 'fragment-cache');
		assert.equal(before.results.minerva.last.headers['cf-cache-status'], 'DYNAMIC');
		assert.equal(before.results.vector.samples.length, 2);
		assert.ok(requests.every(request => request.method === 'GET' && request.pageTitle === title));

		value = 'after-marker';
		const afterOptions = parseOptions([
			'--base=' + origin, '--title=' + title, '--iterations=2',
			'--expect-html=after-marker', '--expect-fragment=after-marker',
			'--baseline=disposable-before.json',
			'--require-changed=vector,minerva,fragment_vector,fragment_minerva'
		]);
		const after = await runProbe(afterOptions, { baselineReport: before });
		assert.equal(after.passed, true);
		for (const result of Object.values(after.results)) {
			assert.equal(result.changed_from_baseline, true);
			assert.equal(result.last.marker_present, true);
		}
		const stale = await runProbe({
			...afterOptions,
			expectHtml: 'not-present',
			expectFragment: 'not-present'
		}, { baselineReport: before });
		assert.equal(stale.passed, false);
		assert.equal(stale.failures.length, 4);
		assert.equal(requests.length, 24, 'Only anonymous GET requests were issued');
	} finally {
		await new Promise(resolve => server.close(resolve));
	}
});


test('HTTP cache probe scopes surfaces, paces requests and preserves partial 429 diagnostics', async () => {
	const opts = parseOptions([
		'--base=https://example.org', '--title=Dieu existe-t-il ?',
		'--surfaces=vector,minerva', '--iterations=2', '--delay-ms=1000'
	]);
	assert.deepEqual(makeSurfaces(opts).map(surface => surface.name), ['vector', 'minerva']);
	const requests = [];
	const delays = [];
	const fetchFn = async (url, options) => {
		requests.push({ url: String(url), method: options.method });
		if (requests.length === 2) {
			return new Response('Rate limit', {
				status: 429,
				headers: { 'retry-after': '718', 'cf-ray': 'sample-ray', server: 'cloudflare' }
			});
		}
		return new Response('<html><main>Test</main></html>', {
			status: 200, headers: { 'content-type': 'text/html' }
		});
	};
	const report = await runProbe(opts, {
		fetchFn,
		sleep: async ms => { delays.push(ms); }
	});
	assert.equal(report.passed, false);
	assert.equal(report.interrupted, true);
	assert.deepEqual(report.surfaces, ['vector', 'minerva']);
	assert.deepEqual(delays, [1000]);
	assert.equal(requests.length, 2, '429 stops further requests without retrying');
	assert.ok(requests.every(request => request.method === 'GET'));
	assert.equal(report.results.vector.samples.length, 1);
	assert.equal(report.results.vector.last.status, 200);
	assert.equal(report.results.vector.error.status, 429);
	assert.equal(report.results.vector.error.headers['retry-after'], '718');
	assert.equal(report.results.vector.error.headers['cf-ray'], 'sample-ray');
	assert.equal(report.results.minerva, undefined);
	assert.match(report.failures[0], /HTTP 429 for vector/);
});

test('HTTP cache probe can limit a Debate observation to two HTML GETs', async () => {
	const opts = parseOptions([
		'--base=https://example.org', '--title=Dieu existe-t-il ?',
		'--surfaces=vector,minerva', '--iterations=1'
	]);
	const requested = [];
	const fetchFn = async (url, options) => {
		requested.push({ url: String(url), method: options.method });
		return new Response('<html><main>Debate page</main></html>', {
			status: 200, headers: { 'content-type': 'text/html' }
		});
	};
	const report = await runProbe(opts, { fetchFn });
	assert.equal(report.passed, true);
	assert.equal(report.interrupted, false);
	assert.deepEqual(Object.keys(report.results), ['vector', 'minerva']);
	assert.equal(requested.length, 2);
	assert.ok(requested.every(request =>
		request.method === 'GET' && request.url.includes('/index.php?')));
});

test('HTTP cache probe rejects unsafe or ambiguous options', () => {
	assert.throws(() => parseOptions(['--base=http://example.org', '--title=Example']), /HTTPS/);
	assert.throws(() => parseOptions(['--base=https://example.org/secret', '--title=Example']), /origin/);
	assert.throws(() => parseOptions([
		'--base=https://example.org', '--title=Example', '--require-changed=vector'
	]), /requires --baseline/);
	assert.throws(() => parseOptions([
		'--base=https://example.org', '--title=Example', '--iterations=100'
	]), /iterations/);
	assert.throws(() => parseOptions([
		'--base=https://example.org', '--title=Example', '--script-path=/w/../admin'
	]), /script-path/);
	assert.throws(() => parseOptions([
		'--base=https://example.org', '--title=Example', '--surfaces=vector,vector'
	]), /surfaces/);
	assert.throws(() => parseOptions([
		'--base=https://example.org', '--title=Example', '--surfaces=unknown'
	]), /surfaces/);
	assert.throws(() => parseOptions([
		'--base=https://example.org', '--title=Example', '--delay-ms=-1'
	]), /delay-ms/);
	assert.throws(() => parseOptions([
		'--base=https://example.org', '--title=Example', '--delay-ms=9000'
	]), /delay-ms/);
	assert.throws(() => parseOptions([
		'--base=https://example.org', '--title=Example', '--surfaces=vector',
		'--baseline=before.json', '--require-changed=minerva'
	]), /selected surface/);
});


test('canonical probe observes public desktop/mobile routes, timings and cache evidence', async () => {
	const opts = parseOptions([
		'--base=https://example.org', '--title=Un débat / essai ?', '--html-route=canonical',
		'--surfaces=vector,minerva', '--iterations=2'
	]);
	const requests = [];
	const samples = [0, 100, 120, 200, 320, 350, 400, 450, 480, 500, 570, 600];
	const report = await runProbe(opts, {
		now: () => samples.shift(),
		fetchFn: async (url, options) => {
			requests.push({ url: String(url), headers: options.headers, method: options.method });
			const mobile = options.headers['user-agent'].includes('Android');
			return new Response('<html><body class="mediawiki skin-' + (mobile ? 'minerva' : 'vector-2022') +
				'"></body>' + (mobile ? '' : '<!-- Cached/compressed 20261130160000 -->\n') + '</html>', {
				headers: {
					'content-type': 'text/html',
					'cf-cache-status': 'DYNAMIC',
					...(mobile ? { 'x-minerva-file-cache': 'HIT', 'x-minerva-file-cache-age': '42' } : {})
				}
			});
		}
	});
	assert.equal(report.passed, true);
	assert.equal(report.html_route, 'canonical');
	assert.equal(report.observations_attempted, 4);
	assert.equal(samples.length, 0);
	assert.ok(requests.every(request => request.method === 'GET' &&
		request.url === 'https://example.org/wiki/Un_d%C3%A9bat_/_essai_%3F' &&
		!request.headers.cookie && !request.headers.authorization));
	assert.equal(report.results.vector.last.html_skin, 'vector-2022');
	assert.equal(report.results.vector.last.native_file_cache_marker, '20261130160000');
	assert.equal(report.results.minerva.last.native_file_cache_marker, null);
	assert.equal(report.results.minerva.last.headers['x-minerva-file-cache'], 'HIT');
	assert.equal(report.results.minerva.last.headers['x-minerva-file-cache-age'], '42');
	assert.deepEqual(report.results.vector.timings, {
		sample_count: 2, headers_median_ms: 110, total_median_ms: 135
	});
	assert.deepEqual(report.results.minerva.timings, {
		sample_count: 2, headers_median_ms: 60, total_median_ms: 90
	});
	assert.equal(report.results.vector.last.redirects, 0);
	await assert.rejects(runProbe(opts, { baselineReport: { ...report, html_route: undefined } }), /HTML route/);
	assert.throws(() => parseOptions([
		'--base=https://example.org', '--title=../Example', '--html-route=canonical'
	]), /Dot segments/);
	assert.throws(() => parseOptions([
		'--base=https://example.org', '--title=Example', '--html-route=unknown'
	]), /html-route/);
});

test('probe measures same-origin redirects and refuses unexpected HTML and challenges', async () => {
	const opts = parseOptions([
		'--base=https://example.org', '--title=Test', '--html-route=canonical',
		'--surfaces=vector,minerva', '--iterations=1'
	]);
	let requests = 0;
	const report = await runProbe(opts, {
		fetchFn: async () => {
			requests++;
			if (requests === 1) {
				return new Response('', { status: 302, headers: { location: '/wiki/Other' } });
			}
			return new Response('<html><body class="skin-vector"></body></html>', {
				headers: { 'content-type': 'text/html' }
			});
		}
	});
	assert.equal(report.passed, false, 'a mobile request returning Vector is not a valid Minerva sample');
	assert.equal(report.results.vector.last.redirects, 1);
	assert.ok(report.results.vector.last.headers_ms >= 0);
	assert.ok(report.results.vector.last.total_ms >= report.results.vector.last.headers_ms);
	assert.equal(report.results.minerva.timings.sample_count, 0);
	assert.equal(report.results.minerva.timings.headers_median_ms, null);
	assert.match(report.results.minerva.error.message, /Unverified HTML/);
	assert.equal(requests, 3);

	requests = 0;
	const challenge = await runProbe(opts, {
		fetchFn: async () => {
			requests++;
			return new Response('Challenge', { status: 200, headers: { 'cf-mitigated': 'challenge' } });
		}
	});
	assert.equal(challenge.passed, false);
	assert.equal(challenge.results.vector.error.status, 200);
	assert.equal(challenge.results.vector.error.headers['cf-mitigated'], 'challenge');
	assert.equal(requests, 1);
});
