const { test } = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const client = require( '../../modules/search/client.js' );

const good = { wikidebatesgroupedcompletion: { status: 'ok', debates: [ { page_id: 1, title: 'Énergie nucléaire' } ], arguments: [ { page_id: 2, title: 'Un argument' } ] } };
function pending() {
	let resolve, reject;
	let aborted = 0;
	const fetch = new Promise( ( a, b ) => { resolve = a; reject = b; } );
	fetch.abort = () => { aborted++; reject( new Error( 'aborted' ) ); };
	return { fetch, resolve, reject, abort: fetch.abort, aborted: () => aborted };
}
function setup( data = good ) {
	let calls = 0, fallbacks = 0;
	const api = { get( params, options ) {
		calls++;
		assert.equal( params.action, 'wikidebatesgroupedcompletion' );
		assert.equal( params.formatversion, 2 );
		assert.equal( options.timeout, 1200 );
		const result = Promise.resolve( data );
		result.abort = () => {};
		return result;
	} };
	const fallback = () => { fallbacks++; return { fetch: Promise.resolve( 'native' ), abort() {} }; };
	return { api, fallback, calls: () => calls, fallbacks: () => fallbacks };
}

test( 'query boundary', () => {
	for ( const q of [ 'nucl', 'éducation', 'L’énergie nucléaire ?', 'ONU' ] ) {
		assert.equal( client.supports( q ), true );
	}
	for ( const q of [ '', 'a', 'intitle:nucl', 'a OR b', 'énergie -nucléaire', '"phrase"', 'x'.repeat( 256 ) ] ) {
		assert.equal( client.supports( q ), false );
	}
} );
test( 'one grouped request in stable group order, no native call', async () => {
	const s = setup();
	const rows = await client.search( 'nucl', 5, s.api, s.fallback, ( items ) => items ).fetch;
	assert.deepEqual( rows.map( ( r ) => [ r.id, r.group ] ), [ [ 1, 'debates' ], [ 2, 'arguments' ] ] );
	assert.equal( s.calls(), 1 );
	assert.equal( s.fallbacks(), 0 );
} );
test( 'partial, empty, malformed and duplicate results fall back', async () => {
	for ( const result of [ { status: 'partial' }, { status: 'unsupported' }, { status: 'ok', debates: [], arguments: [] }, { status: 'ok', debates: [ { page_id: 0, title: 'X' } ], arguments: [] }, { status: 'ok', debates: good.wikidebatesgroupedcompletion.debates, arguments: good.wikidebatesgroupedcompletion.debates }, { status: 'ok', debates: {}, arguments: [] } ] ) {
		const s = setup( { wikidebatesgroupedcompletion: result } );
		assert.equal( await client.search( 'nucl', 5, s.api, s.fallback, () => {} ).fetch, 'native' );
		assert.equal( s.fallbacks(), 1 );
	}
} );
test( 'unsupported query makes no grouped request', async () => {
	const s = setup();
	assert.equal( await client.search( 'intitle:nucl', 5, s.api, s.fallback, () => {} ).fetch, 'native' );
	assert.equal( s.calls(), 0 );
} );
test( 'network or adapter failure falls back once', async () => {
	const s = setup();
	const api = { get() { const p = Promise.reject( new Error( 'timeout' ) ); p.abort = () => {}; return p; } };
	assert.equal( await client.search( 'nucl', 5, api, s.fallback, () => {} ).fetch, 'native' );
	assert.equal( await client.search( 'nucl', 5, s.api, s.fallback, () => { throw new Error( 'adapter' ); } ).fetch, 'native' );
	assert.equal( s.fallbacks(), 2 );
} );
test( 'abort cancels grouped request and never starts fallback', async () => {
	const p = pending();
	const s = setup();
	const r = client.search( 'nucl', 5, { get: () => p.fetch }, s.fallback, () => {} );
	r.abort();
	await assert.rejects( r.fetch, /cancelled/ );
	await Promise.resolve();
	assert.equal( p.aborted(), 1 );
	assert.equal( s.fallbacks(), 0 );
} );
test( 'abort also cancels already running native fallback', async () => {
	const p = pending();
	const s = setup( {} );
	const r = client.search( 'nucl', 5, s.api, () => p, () => {} );
	await Promise.resolve();
	r.abort();
	await assert.rejects( r.fetch, /cancelled/ );
	assert.equal( p.aborted(), 1 );
} );
test( 'Vector keeps native result shape and canonical title navigation', async () => {
	const s = setup();
	global.mw = { Api: function () { return s.api; }, msg: ( key ) => key };
	const data = await client.vector( 'nucl', 10, s.fallback, ( p ) => '/wiki/' + p.title ).fetch;
	assert.equal( data.query, 'nucl' );
	assert.equal( data.results[ 0 ].label, 'Énergie nucléaire' );
	assert.equal( data.results[ 0 ].value, 1 );
	assert.equal( data.results[ 0 ].key, 'Énergie_nucléaire' );
	assert.equal( data.results[ 0 ].url, '/wiki/Énergie nucléaire' );
	assert.equal( data.results[ 1 ].description, 'wikidebates-native-search-argument-item' );
} );
test( 'Minerva delegates Page creation to native gateway', async () => {
	const s = setup();
	global.mw = { msg: ( key ) => key };
	global.$ = { Deferred() { const p = pending(); return { resolve: p.resolve, reject: p.reject, promise( extra ) { return Object.assign( p.fetch, extra ); } }; } };
	const xhr = client.mobile( 'nucl', s.api, () => { throw new Error( 'unexpected fallback' ); }, ( q, p ) => ( { q, ...p } ) );
	assert.equal( typeof xhr.abort, 'function' );
	const data = await xhr;
	assert.deepEqual( data.results.map( ( p ) => p.pageid ), [ 1, 2 ] );
	assert.equal( data.results[ 0 ].description, 'wikidebates-native-search-debate-item' );
	assert.equal( data.results[ 1 ].index, 2 );
} );
test( 'Minerva cancellation rejects without a second request', async () => {
	const p = pending();
	let fallbacks = 0;
	const xhr = client.mobile( 'nucl', { get: () => p.fetch }, () => { fallbacks++; }, () => {} );
	xhr.abort();
	await assert.rejects( xhr, /cancelled/ );
	assert.equal( fallbacks, 0 );
} );
