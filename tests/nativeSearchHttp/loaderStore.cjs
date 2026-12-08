'use strict';

const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );
const { captureLoaderStore, observeLoaderCache } = require( '../../maintenance/pagePerformanceLoaderCache.cjs' );

const root = process.env.WD_NATIVE_SEARCH_LAB;
assert.equal( process.env.WD_NATIVE_SEARCH_DISPOSABLE, '1' );
assert.equal( process.env.WD_LOADER_STORE_TEST, '1' );
assert.equal( process.env.WD_NATIVE_SEARCH_SKIN, 'vector-2022' );
assert.ok( root && path.basename( root ).startsWith( 'wd-native-search-http.' ) &&
	fs.readFileSync( path.join( root, '.disposable' ), 'utf8' ) === 'native-search-http' );
const origin = 'http://127.0.0.1:8767';

(async () => {
	const browser = await chromium.launch( { headless: true, args: [ '--no-sandbox' ] } );
	try {
		const context = await browser.newContext( { viewport: { width: 1280, height: 800 } } );
		try {
			const samples = [];
			for ( let round = 1; round <= 2; round++ ) {
				const page = await context.newPage();
				const observer = await observeLoaderCache( context, page, origin );
				try {
					const response = await page.goto( origin + '/index.php?title=Zebralab_home&useskin=vector-2022' );
					assert.equal( response.status(), 200 );
					await page.waitForFunction( () => window.mw?.loader?.getState( 'mediawiki.base' ) === 'ready' );
					const initial = await page.evaluate( captureLoaderStore );
					// These are explicit laboratory loads, not a production probe.
					await page.evaluate( () => mw.loader.using( [ 'jquery', 'vue', 'mediawiki.util' ] ) );
					const afterLoad = await page.evaluate( captureLoaderStore );
					assert.equal( afterLoad.enabled, true );
					for ( const name of [ 'jquery', 'vue', 'mediawiki.util' ] ) {
						const module = afterLoad.modules[name];
						assert.equal( module.state, 'ready' );
						assert.ok( module.declaratorCodeUnits > 0, name );
						assert.equal( module.withinMw143StoreSizeLimit, module.declaratorCodeUnits <= 100000 );
					}
					// Never flush or rewrite storage from the test. Wait for the
					// real MW debounce and idle callback with an eligible control.
					await page.waitForFunction( () => {
						const store = mw.loader.store;
						const version = mw.loader.moduleRegistry['mediawiki.util'].version;
						try {
							const data = JSON.parse( localStorage.getItem( store.key ) );
							return store.queue.length === 0 && data?.vary === store.vary &&
								Object.hasOwn( data.items || {}, 'mediawiki.util@' + version );
						} catch ( _ ) { return false; }
					}, null, { timeout: 15000 } );
					const afterIdle = await page.evaluate( captureLoaderStore );
					assert.equal( afterIdle.storageStatus, 'valid' );
					assert.equal( afterIdle.modules['mediawiki.util'].persistedCurrentVersion, true );
					for ( const name of [ 'jquery', 'vue' ] ) {
						const module = afterIdle.modules[name];
						if ( module.withinMw143StoreSizeLimit === false ) {
							assert.equal( module.persistedCurrentVersion, false, name + ' exceeds the real store limit' );
						}
					}
					if ( round === 2 ) {
						assert.equal( initial.modules['mediawiki.util'].storedCurrentVersion, true );
						assert.equal( initial.modules['mediawiki.util'].persistedCurrentVersion, true );
					}
					const network = observer.snapshot();
					assert.equal( network.status, 'observed' );
					assert.equal( network.truncated, false );
					samples.push( { round, initial, afterLoad, afterIdle, network } );
				} finally {
					await observer.close();
					await page.close();
				}
			}
			console.log( 'MW143_LOADER_STORE ' + JSON.stringify( { language: process.env.WD_NATIVE_SEARCH_LANGUAGE, browser: browser.version(), samples } ) );
		} finally {
			await context.close();
		}
	} finally {
		await browser.close();
	}
})().catch( error => {
	console.error( error );
	process.exitCode = 1;
});
