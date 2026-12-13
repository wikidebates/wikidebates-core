const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { JSDOM } = require( 'jsdom' );
const jquery = require( 'jquery' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );

const script = fs.readFileSync( path.join( __dirname, '../../modules/common/parse.js' ), 'utf8' );
const parse = {
	action: 'parse', page: 'Public argument', prop: 'text', useskin: 'minerva',
	uselang: 'fr', formatversion: 2, usearticle: 1, redirects: 1
};
const required = { source: 'public-render-required', title: 'Public argument', pageid: 42, revid: 101 };
function result( source, changes = {} ) {
	return { wikidebatesreading: { ...required, source, html: '<h2>Public summary</h2>', ...changes } };
}

function fixture( t, apiResponses, publicResponse, settings = {}, controls = {} ) {
	const dom = new JSDOM( '', { url: 'https://wiki.example.test/wiki/Debate', runScripts: 'outside-only' } );
	t.after( () => dom.window.close() );
	const w = dom.window;
	const $ = jquery( w );
	const requests = [];
	const fetches = [];
	if ( controls.shortDeadline ) {
		const setTimeout = w.setTimeout.bind( w );
		w.setTimeout = ( callback, ms, ...args ) => setTimeout( callback, ms === 10000 ? 5 : ms, ...args );
	}
	if ( controls.noAbortController ) w.AbortController = undefined;
	const config = {
		wgWikidebatesReadingFragments: true, wgWikidebatesReadingSharedFragments: true,
		wgUserName: 'Reader', wgScriptPath: '/w', ...settings
	};
	w.jQuery = $;
	w.mw = { config: { get: ( key ) => config[ key ] }, hook: () => ( { fire() {} } ) };
	w.Wikidebates = { parseShared: {
		getApi: () => ( { get( params ) {
			requests.push( { ...params } );
			const response = apiResponses.shift();
			const d = $.Deferred();
			if ( response instanceof Error ) return d.reject( 'http', response ).promise();
			return d.resolve( response ).promise();
		} } ),
		getLRU: ( cache, key ) => cache.has( key ) ? cache.get( key ) : null,
		setLRU: ( cache, limit, key, value ) => cache.set( key, value )
	} };
	w.fetch = ( url, options ) => {
		fetches.push( { url, options } );
		if ( publicResponse instanceof Error ) return Promise.reject( publicResponse );
		if ( typeof publicResponse === 'function' ) return publicResponse( options );
		return Promise.resolve( { ok: true, json: () => Promise.resolve( publicResponse ) } );
	};
	w.eval( script );
	return { requests, fetches, open: ( p = parse, options ) => new Promise( ( resolve, reject ) => {
		w.Wikidebates.wkParsePage( p, options ).done( resolve ).fail( reject );
	} ) };
}

test( 'all four shared sources answer in one authenticated request', async ( t ) => {
	for ( const source of [ 'fragment-cache', 'vector-file', 'minerva-file', 'parser-cache' ] ) {
		const f = fixture( t, [ result( source ) ] );
		const data = await f.open();
		assert.equal( data.reading.source, source );
		assert.equal( f.requests.length, 1 );
		assert.equal( f.requests[ 0 ].publicfill, 1 );
		assert.equal( f.fetches.length, 0 );
	}
} );

test( 'complete miss negotiates one credential-free same-origin request and shares it with prefetch', async ( t ) => {
	const f = fixture( t, [ { wikidebatesreading: required } ], result( 'parser' ) );
	const [ first, second ] = await Promise.all( [ f.open( parse, { prefetch: true } ), f.open() ] );
	assert.equal( first.reading.html, second.reading.html );
	assert.equal( first.reading.source, 'parser' );
	assert.equal( f.requests.length, 1 );
	assert.equal( f.fetches.length, 1 );
	const { url, options } = f.fetches[ 0 ];
	const u = new URL( url );
	assert.equal( u.origin, 'https://wiki.example.test' );
	assert.equal( u.pathname, '/w/api.php' );
	assert.equal( u.searchParams.get( 'page' ), parse.page );
	assert.equal( u.searchParams.get( 'action' ), 'wikidebatesreading' );
	assert.equal( u.searchParams.get( 'useskin' ), 'vector' );
	assert.equal( u.searchParams.get( 'format' ), 'json' );
	assert.equal( u.searchParams.has( 'publicfill' ), false );
	assert.equal( u.searchParams.has( 'assertuser' ), false );
	assert.equal( options.credentials, 'omit' );
	assert.equal( options.mode, 'same-origin' );
	assert.equal( options.redirect, 'error' );
	assert.equal( options.headers, undefined );
	assert.equal( options.signal.aborted, false );
	await f.open();
	assert.equal( f.requests.length, 1 );
	assert.equal( f.fetches.length, 1 );
} );

test( 'stale, redirected, denied, empty or failed public response retries once with original credentials', async ( t ) => {
	for ( const response of [
		result( 'parser', { revid: 100 } ), result( 'parser', { pageid: 43 } ),
		result( 'parser', { title: 'Other argument' } ), result( 'parser', { html: '' } ),
		result( 'parser', { html: '   ' } ), result( 'parser', { html: 'x'.repeat( 4194305 ) } ),
		result( 'unknown-source' ), { ...result( 'parser' ), error: { code: 'permissiondenied' } },
		{ error: { code: 'permissiondenied' } }, new Error( 'network' )
	] ) {
		const f = fixture( t, [ { wikidebatesreading: required }, result( 'parser', { html: 'Private fallback' } ) ], response );
		const data = await f.open();
		assert.equal( data.reading.html, 'Private fallback' );
		assert.equal( f.fetches.length, 1 );
		assert.equal( f.requests.length, 2 );
		assert.equal( f.requests[ 1 ].publicfill, undefined );
		assert.equal( f.requests[ 1 ].useskin, 'minerva' );
	}
} );

test( 'no negotiation on an anonymous page or when the shared cache feature is off', async ( t ) => {
	for ( const settings of [ { wgUserName: null }, { wgWikidebatesReadingSharedFragments: false } ] ) {
		const f = fixture( t, [ result( 'parser' ) ], undefined, settings );
		await f.open();
		assert.equal( f.requests[ 0 ].publicfill, undefined );
		assert.equal( f.requests.length, 1 );
		assert.equal( f.fetches.length, 0 );
	}
} );

test( 'malformed negotiation and nonlocal API path never trigger a public request', async ( t ) => {
	for ( const [ signal, settings ] of [
		[ { ...required, pageid: '42' }, {} ],
		[ required, { wgScriptPath: '//other.example.test/w' } ]
	] ) {
		const f = fixture( t, [ { wikidebatesreading: signal }, result( 'parser' ) ], undefined, settings );
		await f.open();
		assert.equal( f.requests.length, 2 );
		assert.equal( f.requests[ 1 ].publicfill, undefined );
		assert.equal( f.fetches.length, 0 );
	}
} );

test( 'stalled public fetch or body releases the shared consumer and retries privately exactly once', async ( t ) => {
	for ( const phase of [ 'fetch', 'body' ] ) {
		let release;
		let aborts = 0;
		const f = fixture( t, [ { wikidebatesreading: required },
			result( 'parser', { html: 'Private fallback after deadline' } ) ], ( options ) => {
			options.signal.addEventListener( 'abort', () => { aborts++; }, { once: true } );
			const stalled = new Promise( ( resolve ) => { release = resolve; } );
			return phase === 'fetch' ? stalled : Promise.resolve( { ok: true, json: () => stalled } );
		}, {}, { shortDeadline: true } );
		const [ prefetch, foreground ] = await Promise.all( [ f.open( parse, { prefetch: true } ), f.open() ] );
		assert.equal( prefetch.reading.html, 'Private fallback after deadline' );
		assert.equal( foreground.reading.html, prefetch.reading.html );
		assert.equal( f.fetches.length, 1 );
		assert.equal( f.requests.length, 2 );
		assert.equal( f.requests[ 1 ].publicfill, undefined );
		assert.equal( f.requests[ 1 ].useskin, 'minerva' );
		assert.equal( aborts, 1 );
		assert.equal( f.fetches[ 0 ].options.signal.aborted, true );
		// Even a transport that ignores abort cannot override the private
		// result or consume another slot when its public response arrives.
		const late = result( 'parser', { html: 'Late public response' } );
		release( phase === 'fetch' ? { ok: true, json: () => Promise.resolve( late ) } : late );
		await new Promise( ( resolve ) => setTimeout( resolve, 10 ) );
		assert.equal( ( await f.open() ).reading.html, 'Private fallback after deadline' );
		assert.equal( f.requests.length, 2 );
		assert.equal( f.fetches.length, 1 );
	}
} );

test( 'abort-related rejection after timeout cannot trigger a second authenticated retry', async ( t ) => {
	const f = fixture( t, [ { wikidebatesreading: required }, result( 'parser', { html: 'Private fallback' } ) ],
		( options ) => new Promise( ( resolve, reject ) => {
			options.signal.addEventListener( 'abort', () => reject( new Error( 'aborted' ) ), { once: true } );
		} ), {}, { shortDeadline: true } );
	assert.equal( ( await f.open() ).reading.html, 'Private fallback' );
	await new Promise( ( resolve ) => setTimeout( resolve, 10 ) );
	assert.equal( f.requests.length, 2 );
	assert.equal( f.fetches.length, 1 );
} );

test( 'without AbortController the old authenticated path is used directly', async ( t ) => {
	const f = fixture( t, [ result( 'parser' ) ], undefined, {}, { noAbortController: true } );
	assert.equal( ( await f.open() ).reading.source, 'parser' );
	assert.equal( f.requests.length, 1 );
	assert.equal( f.requests[ 0 ].publicfill, undefined );
	assert.equal( f.fetches.length, 0 );
} );
