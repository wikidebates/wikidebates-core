'use strict';

const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );

const root = process.env.WD_CIRRUS_LAB;
const origin = 'http://127.0.0.1:8767';
const skin = process.env.WD_CIRRUS_SKIN;
const stage = process.argv[ 2 ];
assert.equal( process.env.GITHUB_ACTIONS, 'true' );
assert.ok( root && path.basename( root ).startsWith( 'wd-cirrus-type.' ) );
assert.equal( fs.readFileSync( path.join( root, '.disposable' ), 'utf8' ), 'disposable-search' );
assert.ok( [ 'mutate', 'verify' ].includes( stage ) );

async function indexed() {
	const response = await fetch( 'http://127.0.0.1:9200/wd_cirrus_type_lab/_search?size=200' );
	assert.equal( response.status, 200 );
	const data = await response.json();
	assert.equal( data._shards.failed, 0 );
	return data.hits.hits.map( h => h._source );
}

async function api( context, args, post = false ) {
	const params = { format: 'json', formatversion: '2', ...args };
	const response = post
		? await context.request.post( origin + '/api.php', { form: params } )
		: await context.request.get( origin + '/api.php', { params } );
	assert.equal( response.status(), 200 );
	const data = await response.json();
	assert.ok( !data.error, 'API error: ' + JSON.stringify( data.error ) );
	return data;
}

async function search( page, query, type = null ) {
	const params = { title: 'Special:Search', fulltext: '1', profile: 'all', useskin: skin, search: query };
	if ( type ) {
		params.srbackend = 'WikidebatesTypedCirrusSearch';
		params.wdtype = type;
	}
	const response = await page.goto( origin + '/index.php?' + new URLSearchParams( params ),
		{ waitUntil: 'domcontentloaded' } );
	assert.equal( response.status(), 200 );
	assert.equal( new URL( page.url() ).origin, origin );
	assert.equal( await page.locator( '.errorbox, .mw-search-error' ).count(), 0 );
	return page.locator( '.wk-native-search-type-label' ).allTextContents();
}

(async () => {
	const browser = await chromium.launch( { headless: true, args: [ '--no-sandbox' ] } );
	try {
		const anon = await browser.newContext();
		const page = await anon.newPage();
		const documents = await indexed();
		const find = title => documents.filter( d => d.title === title );
		// The restricted fixture may be absent from the native index entirely;
		// if indexed, its source-derived classification must be unknown.
		assert.ok( find( 'Wdtypesecret fixture' ).every( d => d.wikidebates_type === 'unknown' ) );
		for ( const type of [ null, 'debate', 'argument', 'other' ] ) {
			assert.deepEqual( await search( page, 'intitle:Wdtypesecret', type ), [] );
			assert.equal( await page.getByText( 'Confidential fixture body.', { exact: false } ).count(), 0 );
			if ( type ) assert.equal( await page.locator( '.mw-search-result' ).count(), 0 );
		}
		if ( stage === 'mutate' ) {
			assert.equal( find( 'Wdtypedelete fixture' )[ 0 ]?.wikidebates_type, 'argument' );
			assert.equal( find( 'Wdtypemove fixture' )[ 0 ]?.wikidebates_type, 'debate' );
			assert.equal( find( 'Wdtypemetadata fixture' )[ 0 ]?.wikidebates_type, 'argument' );
			const admin = await browser.newContext();
			try {
				const login = await api( admin, { action: 'query', meta: 'tokens', type: 'login' } );
				const auth = await api( admin, { action: 'login', lgname: 'Admin',
					lgpassword: 'Disposable-search-lab-only-2026!', lgtoken: login.query.tokens.logintoken }, true );
				assert.equal( auth.login.result, 'Success' );
				const csrf = ( await api( admin, { action: 'query', meta: 'tokens' } ) ).query.tokens.csrftoken;
				const reason = 'Disposable native search lifecycle test';
				const revision = await api( admin, { action: 'query', prop: 'revisions',
					titles: 'Wdtypemetadata fixture', rvprop: 'ids' } );
				const id = revision.query.pages[ 0 ].revisions[ 0 ].revid;
				const hidden = await api( admin, { action: 'revisiondelete', type: 'revision',
					target: 'Wdtypemetadata fixture', ids: String( id ), hide: 'comment',
					token: csrf, reason }, true );
				assert.ok( hidden.revisiondelete, 'Revision visibility changed' );
				const status = await api( admin, { action: 'query', prop: 'revisions',
					titles: 'Wdtypemetadata fixture', rvprop: 'ids|comment' } );
				assert.equal( status.query.pages[ 0 ].revisions[ 0 ].commenthidden, true );
				assert.ok( ( await api( admin, { action: 'move', from: 'Wdtypemove fixture',
					to: 'Help:Wdtypemove fixture', token: csrf, reason }, true ) ).move );
				assert.ok( ( await api( admin, { action: 'delete', title: 'Wdtypedelete fixture',
					token: csrf, reason }, true ) ).delete );
			} finally {
				await admin.close();
			}
			console.log( 'PASS restricted indexing and actual API mutations' );
		} else {
			assert.equal( find( 'Wdtypedelete fixture' ).length, 0, 'Deleted page removed from index' );
			assert.equal( find( 'Wdtypemove fixture' ).length, 1, 'No stale index entry after namespace move' );
			assert.equal( find( 'Wdtypemove fixture' )[ 0 ].namespace, 12 );
			assert.equal( find( 'Wdtypemove fixture' )[ 0 ].wikidebates_type, 'other' );
			assert.equal( find( 'Wdtypemetadata fixture' )[ 0 ]?.wikidebates_type, 'unknown',
				'Hidden current revision metadata follows the strict public classifier' );
			for ( const type of [ null, 'debate', 'argument', 'other' ] ) {
				assert.deepEqual( await search( page, 'intitle:Wdtypedelete', type ), [] );
				assert.equal( await page.locator( '.mw-search-result' ).count(), 0 );
			}
			const help = process.env.WD_CIRRUS_LANGUAGE === 'fr' ? 'Aide' : 'Help';
			assert.deepEqual( await search( page, 'intitle:Wdtypemove', 'other' ), [ help ] );
			assert.deepEqual( await search( page, 'intitle:Wdtypemove', 'debate' ), [] );
			for ( const type of [ null, 'debate', 'argument', 'other' ] ) {
				assert.deepEqual( await search( page, 'intitle:Wdtypemetadata', type ), [] );
			}
			console.log( 'PASS deletion, namespace move, restricted classification, revision visibility and native update jobs' );
		}
		await anon.close();
	} finally {
		await browser.close();
	}
})().catch( error => {
	console.error( error );
	process.exitCode = 1;
});
