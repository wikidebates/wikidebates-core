'use strict';

const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const moduleName = 'ext.wikidebates.authNavigation';
const configName = 'wgWikidebatesAuthNavigationTargets';
const ids = [ 'login', 'signup', 'minerva-login', 'mobile' ];
const selector = keys => keys.map( id => 'a.wd-auth-return-' + id + '[href], .wd-auth-return-' + id + ' a[href]' ).join( ', ' );

async function links( page ) {
	return page.locator( 'a[href]' ).evaluateAll( ( anchors, keys ) => anchors.map( a => ( {
		href: a.getAttribute( 'href' ), ids: keys.filter( id => a.closest( '.wd-auth-return-' + id ) )
	} ) ), ids );
}

async function checkAuthNavigation( browser, origin, language, skin, root ) {
	assert.equal( origin, 'http://127.0.0.1:8767' );
	assert.ok( root && path.basename( root ).startsWith( 'wd-native-search-http.' ) &&
		fs.readFileSync( path.join( root, '.disposable' ), 'utf8' ) === 'native-search-http' );
	const flag = path.join( root, 'generic-auth-navigation' );
	const mobile = skin === 'minerva';
	const view = ( title = 'Zebralab home', extra = {} ) => origin + '/index.php?' + new URLSearchParams( {
		title, useskin: skin, ...( mobile ? { useformat: 'mobile' } : {} ), ...extra
	} );
	const absolute = href => new URL( href, origin ).href;
	const makeContext = async javaScriptEnabled => {
		const c = await browser.newContext( {
			javaScriptEnabled, viewport: mobile ? { width: 390, height: 844 } : { width: 1280, height: 900 },
			isMobile: mobile, hasTouch: mobile,
			userAgent: mobile ? 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/130.0.0.0 Mobile Safari/537.36' : undefined
		} );
		await c.route( '**/*', route => {
			const url = new URL( route.request().url() );
			return /^https?:$/.test( url.protocol ) && url.origin !== origin ? route.abort() : route.continue();
		} );
		return c;
	};
	const go = async ( page, url = view() ) => {
		assert.equal( ( await page.goto( url, { waitUntil: 'domcontentloaded' } ) ).status(), 200 );
	};
	const absent = async page => {
		await page.waitForFunction( () => window.mw?.config && mw.loader );
		assert.ok( !await page.evaluate( name => mw.config.get( name ), configName ) );
		assert.equal( await page.locator( selector( ids ) ).count(), 0 );
	};
	assert.ok( !fs.existsSync( flag ) );
	const baselineContext = await makeContext( false );
	let baseline;
	try {
		const page = await baselineContext.newPage();
		await go( page );
		baseline = await links( page );
		assert.ok( baseline.every( a => !a.ids.length ) );
	} finally {
		await baselineContext.close();
	}
	fs.writeFileSync( flag, '1', { flag: 'wx', mode: 0o600 } );
	try {
		const c = await makeContext( true );
		try {
			const page = await c.newPage();
			await go( page );
			await page.waitForFunction( name => window.mw?.loader?.getState( name ) === 'ready', moduleName );
			const targets = await page.evaluate( name => mw.config.get( name ), configName );
			assert.ok( targets?.login );
			const groups = new Map();
			for ( const id of ids ) {
				const t = targets[id];
				if ( !t ) continue;
				const original = absolute( t.path + '?' + t.query );
				assert.equal( new URL( original ).origin, origin );
				assert.ok( new URL( original ).searchParams.get( 'returnto' ) );
				assert.ok( !new URL( absolute( t.href ) ).searchParams.has( 'returnto' ) );
				assert.ok( !new URL( absolute( t.href ) ).searchParams.has( 'returntoquery' ) );
				if ( !groups.has( original ) ) groups.set( original, [] );
				groups.get( original ).push( id );
			}
			const expected = Array.from( groups, ( [ original, keys ] ) => ( {
				original, keys, count: baseline.filter( a => absolute( a.href ) === original ).length
			} ) ).filter( group => group.count );
			assert.ok( expected.some( g => g.keys.includes( 'login' ) || g.keys.includes( 'minerva-login' ) ), 'Native baseline login required' );
			const checkLinks = async p => {
				const actual = await links( p );
				for ( const g of expected ) {
					assert.equal( actual.filter( a => absolute( a.href ) === g.original ).length, 0, 'Unchanged native URL: ' + g.original );
					assert.equal( actual.filter( a => g.keys.some( id => a.ids.includes( id ) && a.href === targets[id].href ) ).length, g.count, 'All native copies rewritten' );
				}
			};
			await checkLinks( page );
			for ( const keyboard of [ false, true ] ) {
				await go( page );
				await page.waitForFunction( name => window.mw?.loader?.getState( name ) === 'ready', moduleName );
				let visible = page.locator( selector( [ 'login', 'minerva-login' ] ) ).filter( { visible: true } );
				if ( !await visible.count() && mobile ) {
					await page.locator( '#mw-mf-main-menu-button' ).click();
					visible = page.locator( selector( [ 'login', 'minerva-login' ] ) ).filter( { visible: true } );
				}
				const link = visible.first();
				await link.waitFor( { state: 'visible' } );
				const key = await link.evaluate( a => [ 'login', 'minerva-login' ].find( id => a.closest( '.wd-auth-return-' + id ) ) );
				assert.ok( key && targets[key] );
				const original = absolute( targets[key].path + '?' + targets[key].query );
				const previousUrl = page.url();
				const [ request ] = await Promise.all( [
					page.waitForRequest( r => r.isNavigationRequest() && r.frame() === page.mainFrame() ),
					page.waitForURL( url => url.href !== previousUrl, { waitUntil: 'domcontentloaded' } ),
					keyboard ? link.press( 'Enter' ) : link.click()
				] );
				assert.equal( request.url(), original, 'Actual browser navigation restores native return URL' );
				await page.locator( 'input[name="wpName"]' ).waitFor( { state: 'visible' } );
				await absent( page );
			}
			for ( const url of [ view( 'Special:RecentChanges' ), view( 'Zebralab home', { action: 'edit' } ),
				view( 'Zebralab home', { returnto: 'Zebralab topic ordinary' } ) ] ) {
				await go( page, url );
				await absent( page );
			}
			const noJs = await makeContext( false );
			try {
				const fallback = await noJs.newPage();
				await go( fallback );
				await checkLinks( fallback );
				await go( fallback, absolute( targets.login.href ) );
				assert.ok( !new URL( fallback.url() ).searchParams.has( 'returnto' ) );
				assert.ok( await fallback.locator( 'input[name="wpName"]' ).count() > 0, 'Native login form without JS' );
			} finally {
				await noJs.close();
			}
		} finally {
			await c.close();
		}
		console.log( 'PASS native generic auth navigation', language, skin );
	} finally {
		fs.unlinkSync( flag );
	}
}

module.exports = { checkAuthNavigation };
