'use strict';

const assert = require( 'node:assert/strict' );

const mobileOptions = {
	viewport: { width: 390, height: 844 },
	isMobile: true,
	hasTouch: true,
	userAgent: 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/130.0.0.0 Mobile Safari/537.36'
};

const translations = {
	fr: {
		about: 'À propos de Wikidébats', contact: 'Contact', debates: 'Tous les débats',
		random: 'Débat au hasard', contributions: 'Portail des contributions', bistro: 'Bistro'
	},
	en: {
		about: 'About Wikidebates', contact: 'Contact', debates: 'All debates',
		random: 'Random debate', contributions: 'Contributions portal', bistro: 'Village pump'
	}
};
const destinations = {
	fr: {
		about: '/wiki/Wikid%C3%A9bats:%C3%80_propos', contact: '/wiki/Sp%C3%A9cial:Contact',
		debates: '/wiki/Portail%3AD%C3%A9bats', random: '/wiki/Special:RandomInCategory/D%C3%A9bats',
		contributions: '/wiki/Portail:Contributions', bistro: '/wiki/Wikid%C3%A9bats:Bistro'
	},
	en: {
		about: '/wiki/Wikidebates:About', contact: '/wiki/Special:Contact',
		debates: '/wiki/Portal%3ADebates', random: '/wiki/Special:RandomInCategory/Debates',
		contributions: '/wiki/Portal:Contributions', bistro: '/wiki/Wikidebates:Village_pump'
	}
};

async function snapshot( page ) {
	return page.locator( '#mw-mf-page-left' ).evaluate( menu => Array.from(
		menu.querySelectorAll( ':scope > ul' ),
		ul => ( {
			id: ul.id,
			entries: Array.from( ul.children, li => ( {
				id: li.id,
				links: Array.from( li.querySelectorAll( 'a' ), a => ( {
					label: a.querySelector( '.toggle-list-item__label' )?.textContent,
					href: a.getAttribute( 'href' ),
					classes: a.className,
					interface: a.getAttribute( 'data-mw' )
				} ) )
			} ) )
		} )
	) );
}

async function verify( page, language, ui, amcDisabled, expectInteraction ) {
	const menu = page.locator( '#mw-mf-page-left' );
	assert.equal( await menu.getAttribute( 'data-wk-native-menu' ), '1', 'Actual native HTML required' );
	assert.equal( await menu.locator( ':scope > ul.hlist' ).count(), 0, 'Legacy footer omitted' );
	assert.equal( await page.locator( 'body' ).evaluate( body => body.classList.contains( 'mw-mf-amc-disabled' ) ), amcDisabled );
	const check = async ( key, selector ) => {
		const link = menu.locator( selector );
		assert.equal( await link.count(), 1, key + ': ' + JSON.stringify( await snapshot( page ) ) );
		assert.equal( await link.locator( '.toggle-list-item__label' ).textContent(), translations[ui][key], key );
		assert.equal( await link.getAttribute( 'href' ), destinations[language][key], key );
		if ( key !== 'random' ) {
			assert.equal( await link.getAttribute( 'data-mw' ), 'interface' );
		}
	};
	await check( 'about', '#pt-about > a' );
	await check( 'contact', '#pt-contact > a' );
	await check( 'debates', '#pt-debates > a' );
	await check( 'random', '#p-navigation a.menu__item--random' );
	const groups = await snapshot( page );
	const ids = groups.map( group => group.id );
	const anchor = [ 'pt-preferences', 'p-personal', 'p-interaction', 'p-navigation' ].find( id => ids.includes( id ) );
	assert.equal( ids[ids.indexOf( anchor ) + 1], 'pt-wikidebates' );
	assert.deepEqual( groups.find( g => g.id === 'pt-wikidebates' ).entries.map( e => e.id ), [ 'pt-about', 'pt-contact' ] );
	assert.equal( groups.find( g => g.id === 'p-navigation' ).entries.at( -1 ).id, 'pt-debates' );
	if ( expectInteraction ) {
		await check( 'contributions', '#pt-contributions > a' );
		await check( 'bistro', '#pt-bistro > a' );
		const entries = groups.find( g => g.id === 'p-interaction' ).entries;
		const recent = entries.findIndex( e => e.links.some( a => a.classes.split( /\s+/ ).includes( 'menu__item--recentchanges' ) ) );
		assert.ok( recent >= 0 );
		assert.deepEqual( entries.slice( recent + 1, recent + 3 ).map( e => e.id ), [ 'pt-contributions', 'pt-bistro' ] );
		assert.equal( await menu.locator( '#p-interaction a.menu__item--specialPages, #p-interaction a.menu__item--speechBubbles' ).count(), 0 );
	} else {
		assert.equal( await menu.locator( '#pt-contributions, #pt-bistro' ).count(), 0 );
	}
	return groups;
}

async function login( context, origin ) {
	const token = await context.request.get( origin + '/api.php', {
		params: { action: 'query', meta: 'tokens', type: 'login', format: 'json' }
	} );
	assert.equal( token.status(), 200 );
	const result = await context.request.post( origin + '/api.php', {
		form: { action: 'login', lgname: 'Admin', lgpassword: 'Disposable-search-lab-only-2026!',
			lgtoken: ( await token.json() ).query.tokens.logintoken, format: 'json' }
	} );
	assert.equal( ( await result.json() ).login.result, 'Success' );
}

async function setAmc( context, origin, enabled ) {
	const token = await context.request.get( origin + '/api.php', {
		params: { action: 'query', meta: 'tokens', format: 'json' }
	} );
	const result = await context.request.post( origin + '/api.php', {
		form: { action: 'options', change: 'mf_amc_optin=' + ( enabled ? '1' : '0' ),
			token: ( await token.json() ).query.tokens.csrftoken, format: 'json' }
	} );
	const data = await result.json();
	assert.equal( data.options, 'success', JSON.stringify( data ) );
}

async function checkMinervaMenu( browser, origin, language ) {
	assert.equal( process.env.WD_NATIVE_MINERVA_MENU_TEST, '1' );
	assert.equal( origin, 'http://127.0.0.1:8767' );
	const url = ( ui, mobile = true ) => origin + '/index.php?' + new URLSearchParams( {
		title: 'Zebralab home', useskin: 'minerva', uselang: ui,
		...( mobile ? { useformat: 'mobile' } : { useformat: 'desktop' } )
	} );
	const cases = [
		{ js: false, loggedIn: false, amc: false, ui: language, mobile: true },
		{ js: true, loggedIn: false, amc: false, ui: language === 'fr' ? 'en' : 'fr', mobile: true },
		{ js: true, loggedIn: true, amc: false, ui: language, mobile: true },
		{ js: true, loggedIn: true, amc: true, ui: language, mobile: true },
		{ js: false, loggedIn: false, amc: false, ui: language, mobile: false }
	];
	for ( const c of cases ) {
		const context = await browser.newContext( {
			...( c.mobile ? mobileOptions : { viewport: { width: 1280, height: 900 } } ),
			javaScriptEnabled: c.js
		} );
		try {
			await context.route( '**/*', route => {
				const parsed = new URL( route.request().url() );
				return /^https?:$/.test( parsed.protocol ) && parsed.origin !== origin ? route.abort() : route.continue();
			} );
			if ( c.loggedIn ) {
				await login( context, origin );
				await setAmc( context, origin, c.amc );
			}
			const page = await context.newPage();
			assert.equal( ( await page.goto( url( c.ui, c.mobile ), { waitUntil: 'domcontentloaded' } ) ).status(), 200 );
			assert.equal( await page.locator( 'body.skin-minerva' ).count(), 1 );
			// Desktop Minerva may use the expanded builder even for anonymous users.
			const expanded = await page.locator( '#p-interaction a.menu__item--recentchanges' ).count() > 0;
			if ( c.amc ) assert.ok( expanded, 'AMC enables actual advanced main menu' );
			const expected = await verify( page, language, c.ui, c.mobile && !c.amc, expanded && ( !c.mobile || c.amc ) );
			if ( c.js ) {
				await page.waitForFunction( () => window.mw?.loader?.getState( 'ext.wikidebates.boot.minerva' ) === 'ready' );
				await page.locator( '#mw-mf-main-menu-button' ).click();
				await page.locator( '#pt-about > a' ).waitFor( { state: 'visible' } );
				assert.deepEqual( await snapshot( page ), expected, 'Native menu stays identical after opening' );
				assert.equal( await page.evaluate( () => typeof window.Wikidebates.wkApplyMinervaMenuPatches ), 'undefined' );
				assert.equal( await page.evaluate( () => mw.loader.getState( 'ext.wikidebates.minerva.menuFallback' ) ),
					'registered', 'Native Minerva never requests the legacy menu script' );
			}
			console.log( 'PASS actual Minerva native menu', language, JSON.stringify( c ) );
		} finally {
			await context.close();
		}
	}
}
module.exports = { checkMinervaMenu };
