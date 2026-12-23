'use strict';
const assert=require('node:assert/strict');
const test=require('node:test');
const {parseOptions}=require('../../maintenance/probePagePerformance.cjs');
test('performance probe accepts bounded canonical anonymous navigation only',()=>{
	const options=parseOptions(['--url=https://wiki.test/wiki/Debate','--skin=minerva','--rounds=3','--argument=no']);
	assert.equal(options.rounds,3);
	assert.equal(options.argument,false);
	assert.equal(options.skin,'minerva');
	assert.equal(options.cache,'sequence');
	assert.equal(options.interaction,'none');
	assert.equal(options.loaderCache,false);
	assert.equal(options.interactionPhases,false);
	assert.equal(parseOptions(['--url=https://wiki.test/wiki/Debate','--interaction-phases=yes']).interactionPhases,true);
	assert.equal(parseOptions(['--url=https://wiki.test/wiki/Debate','--loader-cache=yes']).loaderCache,true);
	assert.equal(parseOptions(['--url=https://wiki.test/wiki/Debate','--skin=minerva','--interaction=menu','--cache=fresh']).cache,'fresh');
	for(const args of [
		['--url=https://name:pass@wiki.test/wiki/Debate'],
		['--url=https://wiki.test/wiki/Debate?action=purge'],
		['--url=http://wiki.test/wiki/Debate'],
		['--url=https://wiki.test/wiki/Debate','--rounds=4'],
		['--url=https://wiki.test/wiki/Debate','--rounds=1','--rounds=2'],
		['--url=https://wiki.test/wiki/Debate','--skin=unknown'],
		['--url=https://wiki.test/wiki/Debate','--cache=unknown'],
		['--url=https://wiki.test/wiki/Debate','--loader-cache=unknown'],
		['--url=https://wiki.test/wiki/Debate','--interaction-phases=unknown'],
		['--url=https://wiki.test/wiki/Debate','--interaction-phases=yes','--interaction=none'],
		['--url=https://wiki.test/wiki/Debate','--interaction-phases=yes','--loader-cache=yes'],
		['--url=https://wiki.test/wiki/Debate','--interaction=menu'],
		['--url=https://wiki.test/wiki/Debate','--interaction=unknown'],
		['--url=https://wiki.test/wiki/Debate','--argument=yes','--interaction=none']
	])assert.throws(()=>parseOptions(args));
});

const { summarizeExperience, requestKind, assetKind, summarizeAssets, requestSnapshot } = require('../../maintenance/probePagePerformance.cjs');

test( 'CLS uses session windows, excludes recent input and reports unsupported data as null', () => {
	const probe = { clsSupported: true, eventSupported: false, shifts: [
		{ startTime: 0, value: 0.1 }, { startTime: 900, value: 0.2 },
		{ startTime: 1000, value: 1, hadRecentInput: true },
		{ startTime: 2000, value: 0.25 }
	], events: [] };
	assert.ok( Math.abs( summarizeExperience( probe ).cls - 0.3 ) < 1e-10 );
	assert.equal( summarizeExperience( { ...probe, clsSupported: false } ).cls, null );
	assert.equal( summarizeExperience( { ...probe, truncated: true } ).cls, null );
	assert.equal( summarizeExperience( { ...probe, shifts: Array.from( { length: 7 }, ( _, i ) => ( { startTime: i * 900, value: 1 } ) ) } ).cls, 6 );
} );

test( 'interaction estimate groups events and does not invent an unobserved latency', () => {
	const probe = { clsSupported: true, eventSupported: true, shifts: [], events: [
		{ interactionId: 7, duration: 40 }, { interactionId: 7, duration: 80 },
		{ interactionId: 14, duration: 32 }, { interactionId: 0, duration: 900 }
	], interactionCount: 2 };
	assert.equal( summarizeExperience( probe ).inpEstimateMs, 80 );
	assert.equal( summarizeExperience( { ...probe, interactionCount: 50 } ).inpEstimateMs, 32 );
	assert.equal( summarizeExperience( { ...probe, events: [] } ).inpEstimateMs, null );
	assert.equal( summarizeExperience( { ...probe, eventSupported: false } ).inpEstimateMs, null );
} );

test( 'counts GET and POST API calls and keeps CSS distinct from JS loader requests', () => {
	const origin = 'https://wiki.test';
	assert.equal( requestKind( origin + '/w/api.php?action=parse', 'GET', null, origin ), 'parse' );
	assert.equal( requestKind( origin + '/w/api.php', 'POST', 'action=wikidebatesreading', origin ), 'reading' );
	assert.equal( requestKind( origin + '/w/api.php', 'POST', 'action=wikidebatesrecentdebates', origin ), 'recent-debates' );
	assert.equal( requestKind( origin + '/w/rest.php/v1/page/Test', 'GET', null, origin ), 'rest' );
	assert.equal( requestKind( 'https://other.test/w/api.php?action=parse', 'GET', null, origin ), 'external' );
	assert.equal( requestKind( 'data:text/plain,test', 'GET', null, origin ), 'other' );
	assert.equal( assetKind( origin + '/w/load.php?only=styles', 'script' ), 'css' );
	assert.equal( assetKind( origin + '/w/load.php?only=scripts', 'link' ), 'javascript' );
	assert.deepEqual( summarizeAssets( [
		{ name: origin + '/w/load.php?only=styles', transferSize: 200 },
		{ name: origin + '/w/load.php?only=scripts', transferSize: 100 },
		{ name: 'https://other.test/main.js', transferSize: 0 }
	], new Map(), origin ), { javascriptTransferBytes: 100, cssTransferBytes: 200, unknownAssetTransferCount: 1 } );
	assert.deepEqual( requestSnapshot( { 'page-resource': 5, external: 2, api: 1, parse: 3, reading: 1, rest: 1, other: 2 } ),
		{ httpRequests: 13, apiRequests: 6, recentDebateRequests: 0, parseRequests: 3, readingRequests: 1, externalRequests: 2 } );
} );

const { summarizeLoaderBundles, summarizeLongTasks } = require('../../maintenance/pagePerformanceProbeMetrics.cjs');

test( 'loader bundles preserve aggregate packed labels, never arbitrary URL or query values', () => {
	const origin = 'https://wiki.test';
	const bundles = summarizeLoaderBundles( [
		{ name: origin + '/w/load.php?modules=ext.foo.a,b%7Cjquery&only=scripts&secret=private', transferSize: 100, encodedBodySize: 80, decodedBodySize: 200 },
		{ name: origin + '/w/load.php?only=scripts&modules=ext.foo.a,b%7Cjquery', transferSize: 0, encodedBodySize: 80, decodedBodySize: 200 },
		{ name: origin + '/w/load.php?only=styles&modules=ext.foo.a,b%7Cjquery', transferSize: 20 },
		{ name: origin + '/w/load.php?modules=https%3A%2F%2Fprivate.test%2Fhidden', transferSize: 50 },
		{ name: 'https://external.test/w/load.php?modules=other', transferSize: 500 }
	], origin );
	assert.deepEqual( bundles, [
		{ kind: 'scripts', packedModules: 'ext.foo.a,b|jquery', entries: 2, transferBytes: 100, encodedBodyBytes: 160, decodedBodyBytes: 400 },
		{ kind: 'styles', packedModules: 'ext.foo.a,b|jquery', entries: 1, transferBytes: 20, encodedBodyBytes: 0, decodedBodyBytes: 0 },
		{ kind: 'combined-or-unspecified', packedModules: null, entries: 1, transferBytes: 50, encodedBodyBytes: 0, decodedBodyBytes: 0 }
	] );
	assert.doesNotMatch( JSON.stringify( bundles ), /private|secret|https:/ );
} );

test( 'long tasks retain the blocking portion and never invent unsupported data', () => {
	const probe = { longTaskSupported: true, longTasks: [ { duration: 60 }, { duration: 100 } ] };
	assert.deepEqual( summarizeLongTasks( probe ), { count: 2, totalDurationMs: 160, blockingPortionMs: 60, maxDurationMs: 100 } );
	assert.equal( summarizeLongTasks( { ...probe, truncated: true } ), null );
	assert.equal( summarizeLongTasks( { ...probe, longTaskSupported: false } ), null );
	assert.deepEqual( summarizeLongTasks( { ...probe, longTasks: [] } ), { count: 0, totalDurationMs: 0, blockingPortionMs: 0, maxDurationMs: 0 } );
} );

const { createLoaderObserver } = require( '../../maintenance/pagePerformanceLoaderCache.cjs' );

test( 'loader cache diagnostics distinguish a revalidated cached 200 and never retain raw data', () => {
	const origin = 'https://wiki.test';
	const observer = createLoaderObserver( origin );
	const emit = ( event, data ) => observer.listeners[ 'Network.' + event ]( data );
	emit( 'requestWillBeSent', { requestId: 'private-id', request: {
		method: 'GET', url: origin + '/w/load.php?modules=jquery&version=abc123&lang=fr&skin=vector&token=secret'
	} } );
	emit( 'responseReceivedExtraInfo', { requestId: 'private-id', statusCode: 304, headers: { 'Set-Cookie': 'secret' } } );
	emit( 'responseReceived', { requestId: 'private-id', response: {
		status: 200, fromDiskCache: true, headers: {
			'Cache-Control': 'public, max-age=600, immutable', 'Age': '12', 'ETag': '"secret"',
			'Set-Cookie': 'secret', 'CF-Cache-Status': 'HIT'
		}
	} } );
	emit( 'loadingFinished', { requestId: 'private-id', encodedDataLength: 310 } );
	emit( 'requestWillBeSent', { requestId: 'external', request: { method: 'GET', url: 'https://other.test/load.php?modules=secret' } } );
	emit( 'requestWillBeSent', { requestId: 'post', request: { method: 'POST', url: origin + '/w/load.php?modules=secret' } } );
	const report = observer.snapshot();
	assert.equal( report.requests.length, 1 );
	assert.equal( report.requests[0].source, 'revalidated' );
	assert.equal( report.requests[0].responseStatus, 200 );
	assert.equal( report.requests[0].networkStatus, 304 );
	assert.equal( report.requests[0].cache.maxAge, 600 );
	assert.equal( report.requests[0].cache.age, 12 );
	assert.equal( report.requests[0].cache.etagPresent, true );
	assert.equal( report.requests[0].version, 'abc123' );
	assert.doesNotMatch( JSON.stringify( report ), /secret|private-id|https:|Set-Cookie/ );
} );

test( 'loader cache observer reports browser cache, redirects, failures and a bounded buffer', () => {
	const origin = 'https://wiki.test';
	const observer = createLoaderObserver( origin );
	const emit = ( event, data ) => observer.listeners[ 'Network.' + event ]( data );
	const request = requestId => emit( 'requestWillBeSent', { requestId, request: { method: 'GET', url: origin + '/load.php?modules=vue' } } );
	request( 'cache' );
	emit( 'requestServedFromCache', { requestId: 'cache' } );
	request( 'redirect' );
	emit( 'requestWillBeSent', { requestId: 'redirect', redirectResponse: {}, request: { method: 'GET', url: origin + '/other' } } );
	emit( 'responseReceivedExtraInfo', { requestId: 'redirect', statusCode: 200 } );
	request( 'failure' );
	emit( 'loadingFailed', { requestId: 'failure', errorText: 'private detail' } );
	for ( let i = 0; i < 520; i++ ) request( String( i ) );
	const report = observer.snapshot();
	assert.equal( report.truncated, true );
	assert.equal( report.requests.length, 512 );
	assert.deepEqual( report.requests.slice( 0, 3 ).map( row => row.source ), [ 'browser-cache', 'redirected-ambiguous', 'failed' ] );
	assert.equal( report.requests[1].networkStatus, null );
	assert.doesNotMatch( JSON.stringify( report ), /private detail/ );
} );

test( 'module-store diagnosis returns only selected states, sizes and current-version membership', () => {
	const vm = require( 'node:vm' );
	const { captureLoaderStore } = require( '../../maintenance/pagePerformanceLoaderCache.cjs' );
	const jquery = function () { return 'private code'; };
	const result = vm.runInNewContext( '(' + captureLoaderStore.toString() + ')()', {
		window: { mw: { loader: {
			store: { enabled: true, items: { 'jquery@current': 'private implementation', 'vue@old': 'private implementation', 'other@x': 'private implementation' },
				stats: { hits: 3, misses: 4, expired: 1, failed: 0 }, queue: [ 'other' ] },
			moduleRegistry: { jquery: { state: 'ready', version: 'current', declarator: jquery },
				vue: { state: 'registered', version: 'new' } }
		} } }
	} );
	assert.equal( result.modules.jquery.state, 'ready' );
	assert.equal( result.modules.jquery.declaratorCodeUnits, jquery.toString().length );
	assert.equal( result.modules.jquery.storedCurrentVersion, true );
	assert.equal( result.modules.vue.storedCurrentVersion, false );
	assert.equal( result.modules.vue.declaratorCodeUnits, null );
	assert.equal( result.modules['mobile.startup'].state, null );
	assert.equal( result.stats.hits, 3 );
	assert.equal( result.queued, 1 );
	assert.doesNotMatch( JSON.stringify( result ), /private code|private implementation|current@|other/ );
	assert.equal( vm.runInNewContext( '(' + captureLoaderStore.toString() + ')()', { window: {} } ), null );
} );

test( 'store diagnosis distinguishes memory membership from persisted reusable modules', () => {
	const vm = require( 'node:vm' );
	const { captureLoaderStore } = require( '../../maintenance/pagePerformanceLoaderCache.cjs' );
	const inspect = ( raw, fail = false ) => vm.runInNewContext( '(' + captureLoaderStore.toString() + ')()', {
		window: {
			localStorage: {
				getItem: key => {
					assert.equal( key, 'private-storage-key' );
					if ( fail ) throw new Error( 'blocked' );
					return raw;
				}
			},
			mw: { loader: {
				store: { enabled: true, key: 'private-storage-key', vary: 'private-vary',
					items: { 'jquery@current': 'private-memory-code' }, queue: [], stats: {} },
				moduleRegistry: { jquery: { version: 'current', state: 'ready' },
					vue: { version: 'current', state: 'registered' } }
			} }
		}
	} );
	const record = { vary: 'private-vary', asOf: Math.ceil( Date.now() / 1e7 ),
		items: { 'vue@current': 'private-disk-code', 'jquery@old': 'private-old-code' } };
	const valid = inspect( JSON.stringify( record ) );
	assert.equal( valid.storageStatus, 'valid' );
	assert.equal( valid.modules.jquery.storedCurrentVersion, true );
	assert.equal( valid.modules.jquery.persistedCurrentVersion, false );
	assert.equal( valid.modules.vue.persistedCurrentVersion, true );
	assert.doesNotMatch( JSON.stringify( valid ), /private-|@current|@old/ );
	assert.equal( inspect( null ).modules.jquery.persistedCurrentVersion, false );
	assert.equal( inspect( null ).storageStatus, 'absent' );
	assert.equal( inspect( null, true ).storageStatus, 'unavailable' );
	assert.equal( inspect( '{' ).storageStatus, 'malformed' );
	assert.equal( inspect( 'x'.repeat( 5 * 1024 * 1024 + 1 ) ).storageStatus, 'oversized' );
	assert.equal( inspect( JSON.stringify( { ...record, vary: 'other' } ) ).storageStatus, 'incompatible' );
	assert.equal( inspect( JSON.stringify( { ...record, asOf: record.asOf - 300 } ) ).storageStatus, 'expired' );
	assert.equal( inspect( '{' ).modules.jquery.persistedCurrentVersion, null );
} );

const { readingTiming, readingSourceFromBody, readingRequestPolicy, summarizeReadingCookies } = require( '../../maintenance/pagePerformanceInteractionPhases.cjs' );

test( 'reading request policy reports booleans only and preserves unknown evidence', () => {
	const url = 'https://wiki.test/w/api.php?action=wikidebatesreading&page=private-title&requestid=private-id';
	assert.deepEqual( readingRequestPolicy( 'GET', url, { 'x-requested-with': 'XMLHttpRequest' } ), {
		cookiePresent: false, authorizationPresent: false, rangePresent: false,
		cacheControlVeto: false, unexpectedQuery: false
	} );
	const result = readingRequestPolicy( 'GET', url + '&private-key=private-value', {
		cookie: 'private-cookie', authorization: 'private-auth', range: 'bytes=0-9',
		'cache-control': 'max-age=0, NO-CACHE'
	} );
	assert.deepEqual( result, {
		cookiePresent: true, authorizationPresent: true, rangePresent: true,
		cacheControlVeto: true, unexpectedQuery: true
	} );
	assert.doesNotMatch( JSON.stringify( result ), /private-|XMLHttpRequest|https:|bytes=|NO-CACHE/ );
	assert.equal( readingRequestPolicy( 'GET', url, { 'cache-control': 'max-age=0' } ).cacheControlVeto, false );
	assert.equal( readingRequestPolicy( 'GET', url, { 'cache-control': 'no-store' } ).cacheControlVeto, true );
	assert.equal( readingRequestPolicy( 'POST', url, {} ).unexpectedQuery, null );
	assert.deepEqual( readingRequestPolicy( 'GET', 'invalid', null ), {
		cookiePresent: null, authorizationPresent: null, rangePresent: null,
		cacheControlVeto: null, unexpectedQuery: null
	} );
} );

test( 'reading provenance is limited to known response sources and bounded valid JSON', () => {
	const body = source => Buffer.from( JSON.stringify( {
		wikidebatesreading: { source, html: 'private fixture html', title: 'private fixture title' }
	} ) );
	for ( const source of [ 'fragment-cache', 'parser', 'vector-file', 'minerva-file' ] ) {
		assert.equal( readingSourceFromBody( body( source ) ), source );
	}
	assert.equal( readingSourceFromBody( body( 'private source' ) ), null );
	assert.equal( readingSourceFromBody( Buffer.from( '{' ) ), null );
	assert.equal( readingSourceFromBody( Buffer.from( '{"wikidebatesreading":{"source":"parser"}}' ) ), null );
	assert.equal( readingSourceFromBody( Buffer.alloc( 4 * 1024 * 1024 + 1 ) ), null );
} );
test( 'interaction network timeline uses browser time origin, preserves incomplete and post-ready observations', () => {
	const clock = { origin: 1700000000000, now: 1000 };
	const click = { eventStart: 100, readyFrame: 250 };
	const row = { status: 200, finished: true, failed: false };
	const timing = { startTime: clock.origin + 120, requestStart: 5, responseStart: 75, responseEnd: 100 };
	assert.deepEqual( readingTiming( row, timing, clock, click, false ),
		{ ...row, redirected: false, window: 'click-to-ready', start: 120, requestStart: 125,
			responseStart: 195, responseEnd: 220 } );
	assert.equal( readingTiming( row, { ...timing, startTime: clock.origin + 300 }, clock, click, false ).window, 'after-ready' );
	assert.equal( readingTiming( row, { ...timing, startTime: clock.origin + 40 }, clock, click, false ).window, 'before-click' );
	assert.equal( readingTiming( row, timing, clock, { eventStart: 100, readyFrame: null }, false ).window, 'after-click-unresolved' );
	assert.equal( readingTiming( row, timing, clock, click, true ).window, 'unclassified' );
	assert.equal( readingTiming( row, { ...timing, startTime: -1 }, clock, click, false ).start, null );
	assert.equal( readingTiming( { ...row, finished: false }, timing, clock, click, false ).responseEnd, null );
	assert.equal( readingTiming( row, { ...timing, responseStart: -1 }, clock, click, false ).responseStart, null );
} );

test( 'reading cookie inventory reduces names and values to fixed diagnostic categories', () => {
	const summary = summarizeReadingCookies(
		'privateprefix_session=private-session; privateprefixUserID=private-id; ' +
		'privateprefixmwclientpreferences=private-preference; privateprefixmwuser-sessionId=private-anon; ' +
		'mf_useformat=private-format; forceHTTPS=private-https; private-other=secret; malformed',
		'privateprefix'
	);
	assert.deepEqual( summary, {
		prefixKnown: true,
		counts: { session: 1, identity: 1, clientPreferences: 1, anonymousClientId: 1,
			mobilePreferences: 1, forceHttps: 1, possibleMediaWiki: 0, other: 1, malformed: 1 }
	} );
	assert.doesNotMatch( JSON.stringify( summary ), /private|secret/ );
	assert.equal( summarizeReadingCookies( 'wiki_session=secret', null ).counts.possibleMediaWiki, 1 );
	assert.equal( summarizeReadingCookies( 'wiki_session=secret', 'other' ).counts.other, 1 );
	assert.equal( summarizeReadingCookies( 'mwclientpreferences=x', '' ).counts.clientPreferences, 1 );
	assert.equal( summarizeReadingCookies( '', null ).counts.other, 0 );
	assert.equal( summarizeReadingCookies( 'x'.repeat( 32769 ), 'wiki' ), null );
} );
