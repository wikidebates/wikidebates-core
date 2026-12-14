/* Actual Chromium, ResourceLoader and native API on the disposable loopback wiki. */
'use strict';

const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const { chromium } = require( 'playwright-core' );

async function main() {
	assert.equal( process.env.CI, 'true' );
	assert.equal( process.env.GITHUB_ACTIONS, 'true' );
	assert.equal( process.env.WD_TEST_DISPOSABLE_MARIADB, '1' );
	assert.equal( process.env.WD_TEST_READING_REAL_BROWSER, '1' );
	const input = JSON.parse( fs.readFileSync( 0, 'utf8' ) );
	const { origin, language, title, neutral, reader, password, mode, transportFile } = input;
	assert.match( transportFile, /^\/tmp\/wikidebates-[a-f0-9]{16}\/graph-http\/reading-browser-transport\.jsonl$/ );
	const readTransport = () => fs.readFileSync( transportFile, 'utf8' ).split( '\n' ).filter( Boolean ).map( JSON.parse );
	async function bounded( promise, phase ) {
		let timer;
		try {
			return await Promise.race( [ promise, new Promise( ( resolve, reject ) => {
				timer = setTimeout( () => reject( new Error( 'Browser deadline: ' + phase ) ), 15000 );
			} ) ] );
		} finally { clearTimeout( timer ); }
	}
	assert.match( origin, /^http:\/\/127\.0\.0\.1:[1-9][0-9]{0,4}$/ );
	assert.ok( [ 'fr', 'en' ].includes( language ) );
	assert.ok( [ 'cold', 'blocked' ].includes( mode ) );
	assert.equal( title, 'WD native recent B child' );
	assert.equal( reader, 'WD graph reading reader' );
	const browser = await chromium.launch( {
		headless: true,
		args: [ '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE 127.0.0.1', '--disable-background-networking' ]
	} );
	try {
		const context = await browser.newContext( {
			locale: language,
			serviceWorkers: 'block'
		} );
		context.setDefaultTimeout( 20000 );
		const api = origin + '/api.php';
		const get = async ( params ) => {
			const response = await context.request.get( api, { params, maxRedirects: 0 } );
			assert.equal( response.status(), 200 );
			return response.json();
		};
		const token = ( await get( {
			action: 'query', meta: 'tokens', type: 'login', format: 'json'
		} ) ).query.tokens.logintoken;
		const login = await context.request.post( api, {
			form: { action: 'login', format: 'json', lgname: reader, lgpassword: password, lgtoken: token },
			maxRedirects: 0
		} );
		assert.equal( login.status(), 200 );
		assert.equal( ( await login.json() ).login.result, 'Success', 'Native browser cookie jar login' );
		const who = async () => ( await get( { action: 'query', meta: 'userinfo', format: 'json' } ) ).query.userinfo;
		const user = await who();
		assert.ok( user.id > 0 && user.name === reader, 'Actual MediaWiki user, not injected configuration' );

		const page = await context.newPage();
		// A neutral real page supplies the actual MW startup and server-set
		// configuration without rendering the subject being measured.
		const neutralUrl = new URL( '/index.php', origin );
		neutralUrl.searchParams.set( 'title', neutral );
		const view = await page.goto( neutralUrl.href, { waitUntil: 'domcontentloaded' } );
		assert.equal( view.status(), 200 );
		await page.waitForFunction( () => window.mw && mw.loader && mw.config &&
			typeof mw.loader.using === 'function' && mw.config.get( 'wgUserName' ) );
		await page.evaluate( () => new Promise( ( resolve, reject ) => {
			mw.loader.using( 'ext.wikidebates.common.pageParse' ).then( () => resolve(), reject );
		} ) );
		assert.deepEqual( await page.evaluate( () => ( {
			user: mw.config.get( 'wgUserName' ),
			shared: mw.config.get( 'wgWikidebatesReadingSharedFragments' ),
			enabled: mw.config.get( 'wgWikidebatesReadingFragments' ),
			api: mw.config.get( 'wgScriptPath' )
		} ) ), { user: reader, shared: true, enabled: true, api: '' } );

		const isReading = ( request ) => {
			const u = new URL( request.url() );
			return u.origin === origin && u.pathname === '/api.php' &&
				u.searchParams.get( 'action' ) === 'wikidebatesreading' &&
				u.searchParams.get( 'page' ) === title;
		};
		let requests = [];
		let responses = [];
		const observations = [];
		page.on( 'request', ( request ) => {
			if ( isReading( request ) ) requests.push( request );
		} );
		page.on( 'response', ( response ) => {
			if ( isReading( response.request() ) ) responses.push( response );
		} );
		const open = async ( skin, prefetch = false ) => {
			requests = [];
			responses = [];
			const first = readTransport().length;
			console.log( 'WD_READING_BROWSER_PHASE ' + mode + ' ' + skin + ' invoke' );
			const result = await bounded( page.evaluate( async ( { title, language, skin, prefetch } ) => {
				const wk = window.Wikidebates;
				const params = { action: 'parse', page: title, prop: 'text', useskin: skin,
					uselang: language, formatversion: 2, usearticle: 1, redirects: 1 };
				wk.wkPageParseCache.remove( wk.wkPageParseCache.key( params ) );
				const start = performance.now();
				const invoke = ( options ) => new Promise( ( resolve, reject ) => {
					wk.wkParsePage( params, options ).done( resolve ).fail( ( code ) => reject( new Error( String( code ) ) ) );
				} );
				let data;
				if ( prefetch ) {
					const [ a, b ] = await Promise.all( [ invoke( { prefetch: true } ), invoke() ] );
					if ( a.reading.html !== b.reading.html ) throw new Error( 'Prefetch and foreground content differs' );
					data = b;
				} else {
					data = await invoke();
				}
				return { reading: data.reading, elapsed: performance.now() - start };
			}, { title, language, skin, prefetch } ), 'Reading consumer' );
			console.log( 'WD_READING_BROWSER_PHASE ' + mode + ' ' + skin + ' consumer-settled' );
			const transport = readTransport().slice( first );
			assert.equal( requests.length, transport.length, 'Browser request count equals actual origin count' );
			const statuses = responses.map( ( response ) => response.status() );
			const sources = [];
			if ( mode === 'cold' ) {
				for ( const response of responses ) {
					assert.equal( response.status(), 200 );
					const data = await bounded( response.json(), 'successful response body' );
					sources.push( data.wikidebatesreading.source );
				}
			}
			// In the blocked case the actual origin's sanitized wire facts,
			// response statuses and settled private consumer prove recovery.
			// Do not await DevTools extra-info or error-body retrieval.
			assert.ok( transport.every( ( r ) => r.method === 'GET' && !r.authorization ) );
			assert.ok( result.reading.html.includes( 'WD graph readable summary' ) );
			assert.ok( Number.isSafeInteger( result.reading.revid ) && result.reading.revid > 0 );
			const facts = { skin, elapsed_ms: result.elapsed, source: result.reading.source, transport, sources, statuses };
			observations.push( facts );
			// Log only bounded transport facts, including on assertion failure.
			console.log( 'WD_READING_BROWSER_TRANSPORT ' + JSON.stringify( facts ) );
			return { result: result.reading, transport, sources, statuses };
		};
		const cold = await open( 'minerva', true );
		assert.equal( cold.transport.length, mode === 'cold' ? 2 : 3, 'Expected real request count' );
		assert.equal( cold.transport[ 0 ].noCache, false, 'No test-induced cache bypass on negotiation' );
		assert.equal( cold.transport[ 0 ].publicfill, '1', 'Actual mw.Api negotiates once' );
		assert.equal( cold.transport[ 0 ].cookie, true, 'Authenticated first request' );
		assert.equal( cold.transport[ 1 ].cookie, false, 'Actual Chromium sends no cookies on public producer' );
		assert.equal( cold.transport[ 1 ].publicfill, null );
		assert.equal( cold.transport[ 1 ].skin, 'vector' );
		assert.equal( cold.result.source, 'parser' );
		if ( mode === 'cold' ) {
			assert.equal( cold.transport.length, 2, 'Prefetch and foreground share exactly two cold requests' );
			assert.deepEqual( cold.sources, [ 'public-render-required', 'parser' ] );
			assert.ok( !cold.result.html.includes( 'PRIVATE_FIXTURE_MARKER' ) );
			for ( const skin of [ 'vector', 'minerva' ] ) {
				const hit = await open( skin );
				assert.equal( hit.result.source, 'fragment-cache' );
				assert.equal( hit.result.html, cold.result.html );
				assert.equal( hit.result.revid, cold.result.revid );
				assert.equal( hit.transport.length, 1, 'No additional request on a file HIT' );
				assert.equal( hit.transport[ 0 ].cookie, true );
				assert.deepEqual( hit.sources, [ 'fragment-cache' ] );
			}
		} else {
			assert.deepEqual( cold.statuses, [ 200, 503, 200 ], 'Only the public producer fails at the disposable origin' );
			assert.equal( cold.transport.length, 3, 'One private fallback, no retry loop' );
			assert.equal( cold.transport[ 2 ].cookie, true );
			assert.equal( cold.transport[ 2 ].publicfill, null );
			assert.equal( cold.transport[ 2 ].skin, 'minerva' );
			assert.deepEqual( cold.transport.map( ( r ) => r.blocked ), [ false, true, false ] );
			assert.ok( cold.result.html.includes( 'PRIVATE_FIXTURE_MARKER' ), 'Private fallback remains private' );
		}
		assert.equal( ( await who() ).id, user.id, 'Original browser session survives credential-free GET' );
		console.log( 'WD_READING_REAL_BROWSER ' + JSON.stringify( { mode, observations } ) );
		console.log( 'WD_READING_REAL_BROWSER_' + mode.toUpperCase() + '=PASS' );
	} finally {
		await browser.close();
	}
}

main().catch( ( error ) => {
	// Never log the input password, cookies, response HTML or login payload.
	console.error( 'WD_READING_REAL_BROWSER_FAILURE ' + error.message );
	process.exitCode = 1;
} );
