'use strict';

// Bounded anonymous HTTP observations; freshness comparisons require staging.
// No MediaWiki edits, purges, cookies or authentication. Requires Node.js 20+.
const fs = require('node:fs');
const crypto = require('node:crypto');

const SURFACE_NAMES = ['vector', 'minerva', 'fragment_vector', 'fragment_minerva'];
const DESKTOP_UA = 'Mozilla/5.0 (X11; Linux x86_64) AppleWebKit/537.36 Chrome/130.0 Safari/537.36';
const MOBILE_UA = 'Mozilla/5.0 (Linux; Android 12; Mobile) AppleWebKit/537.36 Chrome/120.0 Mobile Safari/537.36';

function parseOptions(args) {
	const allowed = new Set([
		'base', 'title', 'script-path', 'iterations', 'expect-html',
		'expect-fragment', 'baseline', 'out', 'require-changed',
		'surfaces', 'delay-ms', 'html-route'
	]);
	const input = {};
	for (const item of args) {
		if (!item.startsWith('--') || item.indexOf('=') <= 2) {
			throw new Error('Use --key=value arguments; no page mutations are supported.');
		}
		const index = item.indexOf('=');
		const key = item.slice(2, index);
		if (!allowed.has(key) || Object.hasOwn(input, key)) {
			throw new Error('Unrecognized or repeated argument: ' + key);
		}
		input[key] = item.slice(index + 1);
	}
	if (!input.base || !input.title || input.title.length > 250) {
		throw new Error('Both --base and --title are required.');
	}
	const base = new URL(input.base);
	if (base.username || base.password || base.search || base.hash ||
		base.pathname !== '/' || !base.hostname) {
		throw new Error('--base must be an origin without credentials, path or query.');
	}
	const loopback = ['localhost', '127.0.0.1', '[::1]'].includes(base.hostname);
	if (base.protocol !== 'https:' && !(base.protocol === 'http:' && loopback)) {
		throw new Error('HTTPS is mandatory outside loopback tests.');
	}
	const scriptPath = input['script-path'] || '/w';
	if (!/^\/[A-Za-z0-9_/-]+$/.test(scriptPath) ||
		scriptPath.split('/').includes('..') || scriptPath.endsWith('/')) {
		throw new Error('--script-path must be an absolute simple path, e.g. /w.');
	}
	const htmlRoute = input['html-route'] ?? 'index';
	if (!['index', 'canonical'].includes(htmlRoute)) {
		throw new Error('--html-route must be index or canonical.');
	}
	if (htmlRoute === 'canonical' && input.title.replace(/ /g, '_').split('/').some(part => part === '.' || part === '..')) {
		throw new Error('Dot segments are not supported in canonical titles.');
	}
	const iterations = input.iterations === undefined ? 2 : Number(input.iterations);
	if (!Number.isInteger(iterations) || iterations < 1 || iterations > 4) {
		throw new Error('--iterations must be 1..4.');
	}
	const surfaces = input.surfaces === undefined ? SURFACE_NAMES : input.surfaces.split(',');
	if (!surfaces.length || surfaces.some(name => !SURFACE_NAMES.includes(name)) ||
		new Set(surfaces).size !== surfaces.length) {
		throw new Error('--surfaces must contain unique names from: ' + SURFACE_NAMES.join(','));
	}
	const delayMs = input['delay-ms'] === undefined ? 0 : Number(input['delay-ms']);
	if (!Number.isInteger(delayMs) || delayMs < 0 || delayMs > 5000) {
		throw new Error('--delay-ms must be an integer from 0 to 5000.');
	}
	const requireChanged = input['require-changed']
		? input['require-changed'].split(',') : [];
	if (requireChanged.some(name => !SURFACE_NAMES.includes(name))) {
		throw new Error('--require-changed contains an unknown surface.');
	}
	if (requireChanged.some(name => !surfaces.includes(name))) {
		throw new Error('--require-changed must refer to a selected surface.');
	}
	if (requireChanged.length && !input.baseline) {
		throw new Error('--require-changed requires --baseline=previous.json.');
	}
	return {
		base: base.origin,
		title: input.title,
		scriptPath,
		htmlRoute,
		iterations,
		surfaces,
		delayMs,
		expectHtml: input['expect-html'] || null,
		expectFragment: input['expect-fragment'] || null,
		baseline: input.baseline || null,
		output: input.out || null,
		requireChanged
	};
}

function makeSurfaces(options) {
	const base = options.base;
	const pageUrl = new URL(base + options.scriptPath + '/index.php');
	const apiUrl = new URL(base + options.scriptPath + '/api.php');
	const surfaces = [];
	for (const skin of ['vector', 'minerva']) {
		const canonical = options.htmlRoute === 'canonical';
		const page = canonical
			? new URL(base + '/wiki/' + options.title.replace(/ /g, '_').split('/').map(encodeURIComponent).join('/'))
			: new URL(pageUrl);
		if (!canonical) {
			page.searchParams.set('title', options.title);
			page.searchParams.set('useskin', skin);
		}
		surfaces.push({
			name: skin,
			url: page,
			api: false,
			canonical,
			userAgent: skin === 'minerva' ? MOBILE_UA : (canonical ? DESKTOP_UA : null)
		});
		const api = new URL(apiUrl);
		api.searchParams.set('action', 'wikidebatesreading');
		api.searchParams.set('page', options.title);
		api.searchParams.set('useskin', skin);
		api.searchParams.set('format', 'json');
		api.searchParams.set('formatversion', '2');
		surfaces.push({
			name: 'fragment_' + skin,
			url: api,
			api: true,
			userAgent: skin === 'minerva' ? MOBILE_UA : null
		});
	}
	return surfaces.filter(surface => !options.surfaces || options.surfaces.includes(surface.name));
}

function elapsed(start, now) {
	return Math.round((now() - start) * 1000) / 1000;
}

function timingSummary(samples) {
	const median = key => {
		const values = samples.map(sample => sample[key]).sort((a, b) => a - b);
		const middle = Math.floor(values.length / 2);
		return values.length === 0 ? null : Math.round(
			(values.length % 2 ? values[middle] : (values[middle - 1] + values[middle]) / 2) * 1000
		) / 1000;
	};
	return {
		sample_count: samples.length,
		headers_median_ms: median('headers_ms'),
		total_median_ms: median('total_ms')
	};
}

function observedSkin(html) {
	const body = html.match(/<body\b[^>]*>/i)?.[0];
	const classes = body?.match(/\bclass\s*=\s*["']([^"']*)["']/i)?.[1];
	const skin = classes?.split(/\s+/).find(name => /^skin-(vector(?:-2022|-legacy)?|minerva)$/.test(name));
	return skin ? skin.slice(5) : null;
}

async function fetchSurface(surface, origin, fetchFn, now) {
	const started = now();
	const signal = AbortSignal.timeout(20000);
	let url = surface.url;
	let response;
	let redirects = 0;
	for (let redirect = 0; redirect <= 3; redirect++) {
		response = await fetchFn(url, {
			method: 'GET',
			redirect: 'manual',
			signal,
			headers: {
				'accept': surface.api ? 'application/json' : 'text/html',
				...(surface.userAgent ? { 'user-agent': surface.userAgent } : {})
			}
		});
		if (response.status >= 300 && response.status < 400) {
			const location = response.headers.get('location');
			await response.body?.cancel();
			if (!location) {
				throw new Error('Redirect without Location for ' + surface.name);
			}
			url = new URL(location, url);
			if (url.origin !== origin || url.username || url.password) {
				throw new Error('Cross-origin redirect refused for ' + surface.name);
			}
			redirects++;
			continue;
		}
		break;
	}
	if (!response || (response.status >= 300 && response.status < 400)) {
		throw new Error('Too many redirects for ' + surface.name);
	}
	const headersMs = elapsed(started, now);
	const challenge = response.headers.get('cf-mitigated')?.toLowerCase() === 'challenge';
	if (!response.ok || challenge) {
		const error = new Error('HTTP ' + response.status + (challenge ? ' challenge' : '') + ' for ' + surface.name);
		error.status = response.status;
		error.headers = {};
		for (const header of ['retry-after', 'cf-ray', 'cf-cache-status', 'cf-mitigated', 'server']) {
			const value = response.headers.get(header);
			if (value !== null) {
				error.headers[header] = value;
			}
		}
		await response.body?.cancel();
		throw error;
	}
	const body = await response.text();
	const totalMs = elapsed(started, now);
	let html = body;
	let source = null;
	if (surface.api) {
		let json;
		try {
			json = JSON.parse(body);
		} catch {
			throw new Error('Invalid JSON fragment for ' + surface.name);
		}
		const fragment = json.wikidebatesreading;
		if (!fragment || typeof fragment.html !== 'string') {
			throw new Error('Missing wikidebatesreading HTML for ' + surface.name);
		}
		html = fragment.html;
		source = typeof fragment.source === 'string' ? fragment.source : null;
	}
	const htmlSkin = surface.api ? null : observedSkin(html);
	if (surface.canonical && (!response.headers.get('content-type')?.toLowerCase().includes('text/html') ||
		(surface.name === 'minerva' ? htmlSkin !== 'minerva' : !htmlSkin?.startsWith('vector')))) {
		throw new Error('Unverified HTML skin or content type for ' + surface.name);
	}
	const headers = {};
	for (const header of [
		'cache-control', 'cf-cache-status', 'age', 'x-cache',
		'etag', 'last-modified', 'vary', 'content-type',
		'x-minerva-file-cache', 'x-minerva-file-cache-age', 'cdn-cache-control',
		'cloudflare-cdn-cache-control'
	]) {
		const value = response.headers.get(header);
		if (value !== null) {
			headers[header] = value;
		}
	}
	return {
		html,
		metadata: {
			status: response.status,
			headers_ms: headersMs,
			total_ms: totalMs,
			redirects,
			html_skin: htmlSkin,
			native_file_cache_marker: surface.api ? null : (html.match(/<!-- Cached(?:\/compressed)? (\d{14}) -->\s*<\/html>\s*$/i)?.[1] ?? null),
			sha256: crypto.createHash('sha256').update(html).digest('hex'),
			bytes: Buffer.byteLength(html),
			source,
			headers
		}
	};
}

async function runProbe(options, overrides = {}) {
	const fetchFn = overrides.fetchFn || fetch;
	const now = overrides.now || (() => performance.now());
	const baseline = overrides.baselineReport ||
		(options.baseline ? JSON.parse(fs.readFileSync(options.baseline, 'utf8')) : null);
	const htmlRoute = options.htmlRoute ?? 'index';
	if (baseline && (baseline.title !== options.title || baseline.base !== options.base ||
		(baseline.html_route ?? 'index') !== htmlRoute)) {
		throw new Error('Baseline title, site origin or HTML route does not match this probe.');
	}
	const results = {};
	const failures = [];
	const surfaces = makeSurfaces(options);
	const pause = overrides.sleep || (ms => new Promise(resolve => setTimeout(resolve, ms)));
	let requests = 0;
	let interrupted = false;
	for (const surface of surfaces) {
		const samples = [];
		const expected = surface.api ? options.expectFragment : options.expectHtml;
		for (let i = 0; i < options.iterations; i++) {
			if (requests > 0 && options.delayMs > 0) {
				await pause(options.delayMs);
			}
			requests++;
			let result;
			try {
				result = await fetchSurface(surface, options.base, fetchFn, now);
			} catch (error) {
				const diagnostic = Number.isInteger(error.status)
					? { status: error.status, headers: error.headers || {} }
					: { message: error.message };
				results[surface.name] = {
					stable: null, changed_from_baseline: null, samples,
					last: samples.at(-1) || null, timings: timingSummary(samples), error: diagnostic
				};
				failures.push('Request failed: ' + error.message);
				interrupted = true;
				break;
			}
			samples.push({
				...result.metadata,
				marker_present: expected === null ? null : result.html.includes(expected)
			});
		}
		if (interrupted) {
			break;
		}
		const last = samples[samples.length - 1];
		const stable = samples.every(sample => sample.sha256 === samples[0].sha256);
		const previous = baseline?.results?.[surface.name]?.last?.sha256;
		const changed = typeof previous === 'string' ? last.sha256 !== previous : null;
		if (expected !== null && samples.some(sample => !sample.marker_present)) {
			failures.push('Expected text missing in at least one response: ' + surface.name);
		}
		if (options.requireChanged.includes(surface.name) && changed !== true) {
			failures.push('Expected a changed response compared with baseline: ' + surface.name);
		}
		results[surface.name] = { stable, changed_from_baseline: changed, samples, last, timings: timingSummary(samples) };
	}
	return {
		schema_version: 1,
		type: 'semantic_http_cache_observation',
		base: options.base,
		title: options.title,
		script_path: options.scriptPath,
		html_route: htmlRoute,
		iterations: options.iterations,
		surfaces: SURFACE_NAMES.filter(name => surfaces.some(surface => surface.name === name)),
		results,
		observations_attempted: requests,
		interrupted,
		passed: failures.length === 0,
		failures,
		note: 'Anonymous GET-only observations. A failed request stops further probing without retries; 429 diagnostics include Retry-After when supplied. Unchanged hashes do not prove freshness without controlled staging edits. Timings use a monotonic clock through final fetch headers and decoded body (including redirects, possibly reused connections); not origin CPU or curl wire TTFB. A native file-cache marker is not proof of a hit.'
	};
}

async function main() {
	const opts = parseOptions(process.argv.slice(2));
	const report = await runProbe(opts);
	const rendered = JSON.stringify(report, null, 2) + '\n';
	if (opts.output) {
		fs.writeFileSync(opts.output, rendered, { mode: 0o600 });
	}
	process.stdout.write(rendered);
	if (!report.passed) {
		process.exitCode = 2;
	}
}

if (require.main === module) {
	main().catch(error => {
		process.stderr.write('Semantic HTTP probe: ' + error.message + '\n');
		process.exitCode = 1;
	});
}

module.exports = { parseOptions, makeSurfaces, runProbe };
