'use strict';

const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );
const origin = 'http://127.0.0.1:8767';
const root = process.env.WD_NATIVE_SEARCH_LAB;
const skin = process.env.WD_NATIVE_SEARCH_SKIN;
const language = process.env.WD_NATIVE_SEARCH_LANGUAGE;
assert.ok( root && path.basename( root ).startsWith( 'wd-native-search-http.' ) &&
	fs.readFileSync( path.join( root, '.disposable' ), 'utf8' ) === 'native-search-http' );
assert.ok( [ 'vector-2022', 'minerva' ].includes( skin ) );
assert.ok( [ 'fr', 'en' ].includes( language ) );
const mobile = skin === 'minerva';
const grouped = 'wikidebatesgroupedcompletion';
const moduleName = 'ext.wikidebates.nativeSearch.client';
const mainUrl = origin + '/index.php?title=Zebralab_home&useskin=' + skin;
const isGrouped = ( response, query ) => {
	const url = new URL( response.url() );
	return url.origin === origin && url.searchParams.get( 'action' ) === grouped && url.searchParams.get( 'q' ) === query;
};

async function api( context, q, limit ) {
	const response = await context.request.get( origin + '/api.php', {
		params: { action: grouped, q, ...( limit === undefined ? {} : { limit } ), format: 'json', formatversion: 2 }
	} );
	assert.equal( response.status(), 200 );
	return { data: await response.json(), headers: response.headers() };
}

async function openSearch( page ) {
	if ( mobile ) {
		await page.waitForFunction( () => window.mw && mw.loader.getState( 'skins.minerva.scripts' ) === 'ready' );
		await page.locator( '#searchIcon:visible, #searchInput:visible, .skin-minerva-search-trigger:visible' ).first().click();
		return page.locator( '.search-overlay input[name="search"]:visible' ).first();
	}
	await page.waitForFunction( () => window.mw && mw.loader.getState( 'skins.vector.js' ) === 'ready' );
	await page.locator( '.vector-search-box input[name="search"]:visible' ).first().click();
	return page.locator( '.vector-typeahead-search input[name="search"]:visible' ).first();
}

async function checkSkin( browser, enabled ) {
	const context = await browser.newContext( {
		viewport: mobile ? { width: 390, height: 844 } : { width: 1280, height: 900 },
		isMobile: mobile, hasTouch: mobile,
		userAgent: mobile ? 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/130.0.0.0 Mobile Safari/537.36' : undefined
	} );
	try {
		await context.route( '**/*', route => {
			const url = new URL( route.request().url() );
			return /^https?:$/.test( url.protocol ) && url.origin !== origin ? route.abort() : route.continue();
		} );
		const result = await api( context, 'Zebralab topic' );
		if ( !enabled ) {
			assert.equal( result.data.error?.code, 'disabled', JSON.stringify( result.data ) );
		} else {
			const data = result.data[ grouped ];
			assert.equal( data?.status, 'ok', JSON.stringify( result.data ) );
			assert.deepEqual( ( await api( context, 'Zebralab topic', 5 ) ).data[ grouped ], data, 'Default limit equals explicit five' );
			const invalidLimit = ( await api( context, 'Zebralab topic', 0 ) ).data[ grouped ];
			assert.equal( invalidLimit?.status, 'unsupported' );
			assert.deepEqual( invalidLimit.debates, [] );
			assert.deepEqual( invalidLimit.arguments, [] );
			assert.deepEqual( data.debates.map( item => item.title ), [ 'Zebralab topic debate' ] );
			assert.deepEqual( data.arguments.map( item => item.title ), [ 'Zebralab topic argument' ] );
			assert.ok( /private|no-store/.test( result.headers[ 'cache-control' ] || '' ) );
			const alias = ( await api( context, 'Zebralab alias' ) ).data[ grouped ];
			assert.equal( alias.status, 'ok' );
			assert.deepEqual( alias.debates.map( item => item.title ), [ 'Zebralab topic debate' ] );
			assert.deepEqual( alias.arguments, [] );
			const unsupported = ( await api( context, 'intitle:Zebralab' ) ).data[ grouped ];
			assert.equal( unsupported.status, 'unsupported' );
			assert.deepEqual( unsupported.debates, [] );
			assert.deepEqual( unsupported.arguments, [] );
		}
		const page = await context.newPage();
		page.on( 'pageerror', error => console.error( 'Browser error:', error.message ) );
		const response = await page.goto( mainUrl, { waitUntil: 'domcontentloaded' } );
		assert.equal( response.status(), 200 );
		await page.waitForFunction( () => window.mw && mw.config && mw.loader );
		assert.equal( await page.evaluate( () => mw.config.get( 'wgWikidebatesNativeSearchEnabled' ) === true ), enabled );
		if ( enabled ) {
			await page.waitForFunction( name => mw.loader.getState( name ) === 'ready', moduleName );
		}
		const input = await openSearch( page );
		await input.waitFor( { state: 'visible' } );
		const scope = page.locator( mobile ? '.search-overlay' : '.vector-typeahead-search' ).filter( { visible: true } ).first();
		if ( enabled ) {
			const pending = page.waitForResponse( r => isGrouped( r, 'Zebralab topic' ) );
			await input.fill( 'Zebralab topic' );
			assert.equal( ( await pending ).status(), 200 );
			const debate = scope.getByText( 'Zebralab topic debate', { exact: true } );
			const argument = scope.getByText( 'Zebralab topic argument', { exact: true } );
			await debate.waitFor( { state: 'visible' } );
			await argument.waitFor( { state: 'visible' } );
			const order = await scope.evaluate( element => element.innerText );
			assert.ok( order.indexOf( 'Zebralab topic debate' ) < order.indexOf( 'Zebralab topic argument' ), order );
			await scope.getByText( language === 'fr' ? 'Débat' : 'Debate', { exact: true } ).waitFor( { state: 'visible' } );
			await scope.getByText( 'Argument', { exact: true } ).waitFor( { state: 'visible' } );
			assert.equal( await scope.getByText( 'Zebralab topic ordinary', { exact: true } ).count(), 0 );
			const empty = page.waitForResponse( r => isGrouped( r, 'Zebralab fallback' ) );
			await input.fill( 'Zebralab fallback' );
			const data = ( await ( await empty ).json() )[ grouped ];
			assert.equal( data.status, 'ok' );
			assert.deepEqual( data.debates, [] );
			assert.deepEqual( data.arguments, [] );
		} else {
			let groupedCalls = 0;
			page.on( 'request', request => {
				if ( new URL( request.url() ).searchParams.get( 'action' ) === grouped ) groupedCalls++;
			} );
			await input.fill( 'Zebralab fallback' );
			await scope.getByText( 'Zebralab fallback page', { exact: true } ).waitFor( { state: 'visible' } );
			assert.equal( groupedCalls, 0 );
		}
		await scope.getByText( 'Zebralab fallback page', { exact: true } ).waitFor( { state: 'visible' } );
		// SQLite is intentionally not CirrusSearch: native full search must survive
		// the enabled panel flag without a fabricated grouped section.
		const full = await page.goto( origin + '/index.php?' + new URLSearchParams( {
			title: 'Special:Search', search: 'Zebralab topic', fulltext: '1', useskin: skin
		} ) );
		assert.equal( full.status(), 200 );
		assert.equal( await page.locator( '#wk-native-search-selection' ).count(), 0 );
		if ( enabled ) {
			// The production default namespace set is the same as the implicit
			// selection, but MediaWiki 1.43 can label it advanced due to order.
			fs.writeFileSync( path.join( root, 'implicit-profile' ), '1', { flag: 'wx', mode: 0o600 } );
			const cases = [
				{ params: {}, profile: 'advanced', eligible: '1' },
				{ params: { profile: 'default' }, profile: 'default', eligible: '1' },
				{ params: { profile: 'advanced' }, profile: 'advanced', eligible: '0' },
				{ params: { ns0: '1' }, profile: 'advanced', eligible: '0' },
				{ params: { ns0: '1', ns2: '1', ns4: '1', ns12: '1' }, profile: 'advanced', eligible: '0' },
				{ params: { offset: '20' }, profile: 'advanced', eligible: '0' },
				{ params: { sort: 'relevance' }, profile: 'advanced', eligible: '0' },
				{ params: { profile: 'all' }, profile: 'all', eligible: '0' }
			];
			for ( const { params, profile, eligible } of cases ) {
				const search = await page.goto( origin + '/index.php?' + new URLSearchParams( {
					title: 'Special:Search', search: 'Zebralab topic', fulltext: '1',
					useskin: skin, ...params
				} ) );
				assert.equal( search.status(), 200 );
				const fixture = page.locator( '#wd-search-profile-fixture' );
				assert.equal( await fixture.count(), 1, JSON.stringify( params ) );
				assert.equal( await fixture.getAttribute( 'data-profile' ), profile, JSON.stringify( params ) );
				assert.equal( await fixture.getAttribute( 'data-eligible' ), eligible, JSON.stringify( params ) );
				assert.equal( await page.locator( '#wk-native-search-selection' ).count(), 0, 'SQLite fallback remains native' );
			}
			console.log( 'PASS implicit default namespace profile, explicit advanced filters and native fallback' );
		}
		if ( !enabled ) {
			const portal = origin + '/index.php?' + new URLSearchParams( {
				title: 'WD metadata portal', useskin: skin
			} );
			assert.equal( ( await page.goto( portal, { waitUntil: 'domcontentloaded' } ) ).status(), 200 );
			const cloud = page.locator( '.wk-metadata-cloud' );
			await cloud.locator( 'svg.wk-metadata-cloud-svg' ).waitFor( { state: 'visible' } );
			assert.equal( await cloud.count(), 1 );
			assert.deepEqual( await cloud.locator( '.wk-metadata-cloud-links li a' ).allTextContents(),
				[ 'alpha', 'beta', 'shared' ] );
			const tags = await cloud.locator( 'svg a' ).evaluateAll( links => links.map( link => ( {
				text: link.textContent, href: link.getAttribute( 'href' )
			} ) ) );
			assert.ok( tags.length > 0 && tags.length <= 3 );
			for ( const tag of tags ) {
				assert.ok( [ 'alpha', 'beta', 'shared' ].includes( tag.text ) );
				const url = new URL( tag.href );
				assert.equal( url.origin, origin );
				assert.ok( Array.from( url.searchParams.values() ).includes( 'wd-cloud,' + tag.text ) );
			}
			const fallback = cloud.locator( 'details.wk-metadata-cloud-fallback' );
			if ( !await fallback.evaluate( element => element.open ) ) {
				await fallback.locator( 'summary' ).click();
			}
			assert.equal( await fallback.locator( 'li a:visible' ).count(), 3 );
			const resultsUrl = ( offset ) => origin + '/index.php?' + new URLSearchParams( {
				title: 'Special:MetadataResults', type: 'arguments', keywords: 'wd-cloud',
				offset: String( offset ), useskin: skin
			} );
			const resultsResponse = await page.goto( resultsUrl( 0 ) );
			assert.equal( resultsResponse.status(), 200 );
			assert.deepEqual( await page.locator( '.wk-metadata-results .hover-map a' ).allTextContents(),
				[ 'WD metadata cloud alpha', 'WD metadata cloud beta' ] );
			assert.ok( /private|no-store|no-cache/.test( resultsResponse.headers()[ 'cache-control' ] || '' ) );
			assert.equal( ( await page.goto( resultsUrl( 1 ) ) ).status(), 200 );
			assert.equal( await page.locator( '.wk-metadata-results' ).count(), 0 );
			const noJs = await browser.newContext( { javaScriptEnabled: false } );
			try {
				const fallbackPage = await noJs.newPage();
				assert.equal( ( await fallbackPage.goto( portal ) ).status(), 200 );
				assert.equal( await fallbackPage.locator( '.wk-metadata-cloud-links li a:visible' ).count(), 3 );
			} finally {
				await noJs.close();
			}
			console.log( 'PASS native metadata cloud, link targets, no-JS fallback and further-results route' );
			const helpUrl = origin + '/index.php?' + new URLSearchParams( {
				title: 'WD native help', useskin: skin
			} );
			assert.equal( ( await page.goto( helpUrl ) ).status(), 200 );
			const note = page.locator( '#wd-help-note' );
			const trigger = note.locator( 'button.wk-native-help-trigger' );
			await trigger.waitFor( { state: 'visible' } );
			assert.equal( await trigger.getAttribute( 'aria-label' ), language === 'fr' ? 'Aide' : 'Help' );
			const panel = note.locator( '.wk-help-content' );
			assert.equal( await panel.isVisible(), false );
			await trigger.focus();
			await trigger.press( 'Enter' );
			await panel.waitFor( { state: 'visible' } );
			assert.equal( await panel.evaluate( el => el.matches( ':popover-open' ) ), true );
			const link = panel.getByText( 'help link', { exact: true } );
			assert.equal( await link.isVisible(), true );
			const bounds = await panel.boundingBox();
			const viewport = page.viewportSize();
			assert.ok( bounds.x >= 0 && bounds.y >= 0 &&
				bounds.x + bounds.width <= viewport.width + 1 &&
				bounds.y + bounds.height <= viewport.height + 1 );
			await link.focus();
			await link.press( 'Escape' );
			assert.equal( await panel.isVisible(), false );
			assert.equal( await trigger.evaluate( el => el === document.activeElement ), true );
			const banner = page.locator( '#wd-help-banner' );
			await banner.locator( 'button.wk-native-help-trigger' ).click();
			await banner.locator( '.wk-help-content' ).waitFor( { state: 'visible' } );
			await banner.locator( 'button.wk-native-help-trigger' ).click();
			assert.equal( await banner.locator( '.wk-help-content' ).isVisible(), false );
			assert.equal( await page.evaluate( () => mw.loader.getState( 'ext.smw.tooltip' ) ), null );
			const noHelpJs = await browser.newContext( { javaScriptEnabled: false } );
			try {
				const fallbackPage = await noHelpJs.newPage();
				assert.equal( ( await fallbackPage.goto( helpUrl ) ).status(), 200 );
				await fallbackPage.locator( '#wd-help-note button.wk-native-help-trigger' ).click();
				assert.equal( await fallbackPage.locator( '#wd-help-note .wk-help-content a' ).isVisible(), true );
				await fallbackPage.locator( '#wd-help-banner button.wk-native-help-trigger' ).click();
				assert.equal( await fallbackPage.locator( '#wd-help-banner .wk-help-content' ).isVisible(), true );
			} finally {
				await noHelpJs.close();
			}
			console.log( 'PASS native help popovers and accessible no-JS content without SMW' );
		}
		console.log( `PASS ${language}/${skin} ${enabled ? 'enabled' : 'disabled'}: real API, ResourceLoader and native browser search` );
	} finally {
		await context.close();
	}
}

(async () => {
	const browser = await chromium.launch( { headless: true, args: [ '--no-sandbox' ] } );
	try {
		if ( mobile && process.env.WD_NATIVE_MINERVA_MENU_TEST === '1' ) {
			await require( './minervaMenu.cjs' ).checkMinervaMenu( browser, origin, language );
		}
		await require( './authNavigation.cjs' ).checkAuthNavigation( browser, origin, language, skin, root );
		await checkSkin( browser, false );
		fs.writeFileSync( path.join( root, 'enabled' ), '1', { flag: 'wx', mode: 0o600 } );
		await checkSkin( browser, true );
	} finally {
		await browser.close();
	}
})().catch( error => {
	console.error( error );
	process.exitCode = 1;
} );
