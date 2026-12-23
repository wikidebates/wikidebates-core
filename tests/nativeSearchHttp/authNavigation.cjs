'use strict';

const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const moduleName = 'ext.wikidebates.authNavigation';
const configName = 'wgWikidebatesAuthNavigationTargets';
const ids = [ 'login', 'signup', 'minerva-login', 'mobile', 'watch' ];
const selector = keys => keys.map( id => 'a.wd-auth-return-' + id + '[href], .wd-auth-return-' + id + ' a[href]' ).join( ', ' );

async function links( page ) {
	return page.locator( 'a[href]' ).evaluateAll( ( anchors, keys ) => anchors.map( a => ( {
		href: a.getAttribute( 'href' ),
		nodeId: a.id, ids: keys.filter( id => a.closest( '.wd-auth-return-' + id ) )
	} ) ), ids );
}

async function checkAuthNavigation( browser, origin, language, skin, root ) {
	await checkAuthNavigationCase( browser, origin, language, skin, root, 'Zebralab home', false );
	if ( skin === 'minerva' ) {
		const portal = language === 'fr' ? 'Portail' : 'Portal';
		await checkAuthNavigationCase( browser, origin, language, skin, root, portal + ':Zebralab watch', true );
	}
}

async function checkAuthNavigationCase( browser, origin, language, skin, root, article, visibleWatch ) {
	assert.equal( origin, 'http://127.0.0.1:8767' );
	assert.ok( root && path.basename( root ).startsWith( 'wd-native-search-http.' ) &&
		fs.readFileSync( path.join( root, '.disposable' ), 'utf8' ) === 'native-search-http' );
	const flag = path.join( root, 'generic-auth-navigation' );
	const mobile = skin === 'minerva';
	const view = ( title = article, extra = {} ) => origin + '/index.php?' + new URLSearchParams( {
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
			if ( mobile ) {
				const star = baseline.filter( a => a.nodeId === 'ca-watch' );
				assert.equal( star.length, 1, 'Native anonymous watchstar required' );
				assert.ok( targets.watch, 'Independent watch fallback target required' );
				assert.equal( absolute( star[ 0 ].href ), absolute( targets.watch.path + '?' + targets.watch.query ) );
			}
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
			// Check other variable URLs of these authentication families, not
			// just copies of a URL already described by the config.
			const titleOf = url => ( url.searchParams.get( 'title' ) ||
				decodeURIComponent( url.pathname.split( '/' ).pop() ) ).replace( /_/g, ' ' ).toLowerCase();
			const titles = new Set( Object.values( targets ).map( t => titleOf( new URL( t.href, origin ) ) ) );
			const isVariableAuth = a => {
				const url = new URL( a.href, origin );
				return url.origin === origin && titles.has( titleOf( url ) ) &&
					( url.searchParams.has( 'returnto' ) || url.searchParams.has( 'returntoquery' ) );
			};
			assert.ok( baseline.filter( isVariableAuth ).every( a => groups.has( absolute( a.href ) ) ),
				'Every initial variable authentication URL needs a reviewed target' );
			const checkLinks = async p => {
				const actual = await links( p );
				assert.deepEqual( actual.filter( isVariableAuth ), [], 'No remaining variable authentication links before interaction' );
				if ( mobile ) {
					const star = actual.filter( a => a.nodeId === 'ca-watch' );
					assert.equal( star.length, 1 );
					assert.equal( star[ 0 ].href, targets.watch.href );
					assert.ok( star[ 0 ].ids.includes( 'watch' ) );
				}
				for ( const g of expected ) {
					assert.equal( actual.filter( a => absolute( a.href ) === g.original ).length, 0, 'Unchanged native URL: ' + g.original );
					assert.equal( actual.filter( a => g.keys.some( id => a.ids.includes( id ) && a.href === targets[id].href ) ).length, g.count, 'All native copies rewritten' );
				}
			};
			await checkLinks( page );
			// Keep the initial DOM inventory on ordinary articles, including
			// hidden links. Test a real visible watchstar on the portal,
			// without overriding the skin's CSS or forcing the click.
			if ( visibleWatch ) {
				assert.equal( await page.locator( 'body.ns-3000.skin-minerva' ).count(), 1 );
				await page.waitForFunction( () => window.mw?.loader?.getState( 'skins.minerva.scripts' ) === 'ready' &&
					window.jQuery?.isReady );
				const originalPage = page.url();
				await page.locator( '#ca-watch' ).waitFor( { state: 'visible' } );
				await page.locator( '#ca-watch' ).click();
				await page.locator( '.cta-drawer__anchors' ).waitFor( { state: 'visible' } );
				assert.equal( page.url(), originalPage, 'Native watch CTA still intercepts navigation' );
				await page.waitForFunction( href => document.querySelector( '#ca-watch' )?.getAttribute( 'href' ) === href,
					targets.watch.href );
				const prompts = ( await links( page ) ).map( a => new URL( a.href, origin ).searchParams )
					.filter( p => p.get( 'campaign' ) === 'mobile_watchPageActionCta' );
				assert.ok( prompts.some( p => p.get( 'returntoquery' ) === 'article_action=watch' &&
					p.get( 'notice' ) === 'mobile-frontend-watchlist-purpose' && p.get( 'returnto' ) ),
					'Watch login CTA keeps its native continuation' );
				assert.ok( prompts.some( p => p.get( 'returntoquery' ) === 'article_action=watch' &&
					p.get( 'type' ) === 'signup' && p.get( 'returnto' ) ), 'Watch signup CTA preserved' );
			}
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
				await go( fallback, absolute( mobile ? targets.watch.href : targets.login.href ) );
				assert.ok( !new URL( fallback.url() ).searchParams.has( 'returnto' ) );
				assert.ok( await fallback.locator( 'input[name="wpName"]' ).count() > 0, 'Native login form without JS' );
			} finally {
				await noJs.close();
			}
		} finally {
			await c.close();
		}
		if ( mobile ) {
			const registered = await makeContext( true );
			try {
				// Only the isolated wiki above, using its disposable Admin account.
				const token = await registered.request.get( origin + '/api.php', {
					params: { action: 'query', meta: 'tokens', type: 'login', format: 'json' }
				} );
				assert.equal( token.status(), 200 );
				const response = await registered.request.post( origin + '/api.php', {
					form: { action: 'login', lgname: 'Admin', lgpassword: 'Disposable-search-lab-only-2026!',
						lgtoken: ( await token.json() ).query.tokens.logintoken, format: 'json' }
				} );
				assert.equal( ( await response.json() ).login.result, 'Success' );
				const page = await registered.newPage();
				await go( page );
				await absent( page );
				const star = page.locator( '#ca-watch' );
				assert.equal( await star.count(), 1 );
				assert.ok( [ 'watch', 'unwatch' ].includes(
					new URL( await star.getAttribute( 'href' ), origin ).searchParams.get( 'action' ) ) );
				assert.equal( await star.getAttribute( 'data-mw' ), 'interface' );
			} finally {
				await registered.close();
			}
		}
		console.log( 'PASS native generic auth navigation', language, skin, article );
	} finally {
		fs.unlinkSync( flag );
	}
}

module.exports = { checkAuthNavigation };
