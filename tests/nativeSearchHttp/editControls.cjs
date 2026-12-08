'use strict';

// Baseline contract for the server-rendered H2 edit links. This is intentionally
// independent of any proposed header-control migration. No real edit or form
// submission; only a disposable wiki and intercepted navigation.
const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );
const root = process.env.WD_NATIVE_SEARCH_LAB;
const skin = process.env.WD_NATIVE_SEARCH_SKIN;
const language = process.env.WD_NATIVE_SEARCH_LANGUAGE;
const origin = 'http://127.0.0.1:8767';
assert.ok( root && path.basename( root ).startsWith( 'wd-native-search-http.' ) &&
	fs.readFileSync( path.join( root, '.disposable' ), 'utf8' ) === 'native-search-http' );
assert.equal( process.env.WD_NATIVE_EDIT_CONTROLS, '1' );
assert.ok( [ 'vector-2022', 'minerva' ].includes( skin ) );
assert.ok( [ 'fr', 'en' ].includes( language ) );
const mobile = skin === 'minerva';
const headings = 'h2.section-modifiable';
const mobileHeading = 'h2.section-modifiable.section-heading, .section-heading:has(h2.section-modifiable)';
const editLink = '.wk-adddata-link a[href], a.wk-adddata-link[href]';

function viewUrl( kind ) {
	return origin + '/index.php?' + new URLSearchParams( {
		title: 'WD edit controls ' + kind,
		useskin: skin,
		...( mobile ? { useformat: 'mobile' } : {} )
	} );
}

function routeTarget( href ) {
	const url = new URL( href, origin );
	assert.equal( url.origin, origin );
	return ( url.searchParams.get( 'title' ) || decodeURIComponent( url.pathname ) ).replaceAll( '_', ' ' );
}

async function newContext( browser, options = {} ) {
	const context = await browser.newContext( {
		viewport: mobile ? { width: 390, height: 844 } : { width: 1280, height: 900 },
		isMobile: mobile, hasTouch: mobile,
		userAgent: mobile ? 'Mozilla/5.0 (Linux; Android 14; Pixel 8) AppleWebKit/537.36 Chrome/130.0.0.0 Mobile Safari/537.36' : undefined,
		...options
	} );
	await context.route( '**/*', route => {
		const url = new URL( route.request().url() );
		return /^https?:$/.test( url.protocol ) && url.origin !== origin ? route.abort() : route.continue();
	} );
	return context;
}

async function logIn( context ) {
	const token = await context.request.get( origin + '/api.php', {
		params: { action: 'query', meta: 'tokens', type: 'login', format: 'json' }
	} );
	assert.equal( token.status(), 200 );
	const login = await context.request.post( origin + '/api.php', {
		form: { action: 'login', lgname: 'Admin', lgpassword: 'Disposable-search-lab-only-2026!',
			lgtoken: ( await token.json() ).query.tokens.logintoken, format: 'json' }
	} );
	assert.equal( ( await login.json() ).login.result, 'Success', 'Only use the disposable editor account' );
}

async function snapshot( page ) {
	return page.locator( headings ).evaluateAll( ( elements, selector ) => elements.map( h => {
		const heading = h.closest( '.section-heading, .mw-heading' ) || h;
		const links = Array.from( heading.querySelectorAll( selector ) );
		return {
			id: h.id || h.querySelector( '.mw-headline' )?.id || '',
			text: h.textContent.trim(),
			links: links.map( a => ( { href: a.href, title: a.title, label: a.getAttribute( 'aria-label' ), isRedLink: a.classList.contains( 'new' ) } ) ),
			sectionId: heading.nextElementSibling?.id || null,
			sectionTag: heading.nextElementSibling?.tagName || null,
			isMobileSection: heading.classList.contains( 'section-heading' )
		};
	} ), editLink );
}

function verifyLinks( rows, kind ) {
	assert.ok( rows.length >= 2, 'Expected multiple real editable H2 headings: ' + JSON.stringify( rows ) );
	for ( const row of rows ) {
		assert.equal( row.links.length, 1, 'Exactly one editor per heading: ' + JSON.stringify( row ) );
		const link = row.links[ 0 ];
		assert.equal( link.isRedLink, false, 'PageForms must register the AddData special-page alias' );
		assert.ok( link.title.trim(), 'Native HTML title required' );
		assert.ok( link.label && link.label.trim(), 'Accessible name required for the icon-only editor' );
		const target = routeTarget( link.href );
		assert.ok( /(?:^|:)AddData\/[^/]+\//i.test( target ), target );
		assert.ok( target.endsWith( '/WD edit controls ' + kind ), target );
		if ( mobile ) {
			assert.ok( row.isMobileSection, 'MobileFormatter must actually run' );
			assert.equal( row.sectionTag, 'SECTION' );
			assert.ok( row.sectionId, 'Section content identity must survive' );
		}
	}
}

async function readState( heading ) {
	return heading.evaluate( el => ( {
		open: el.classList.contains( 'open-block' ),
		hidden: el.nextElementSibling.getAttribute( 'hidden' ),
		section: el.nextElementSibling.id
	} ) );
}

async function observeEditClick( page, heading, mode ) {
	const before = await readState( heading );
	const link = heading.locator( editLink ).first();
	const href = await link.evaluate( a => a.href );
	// Return 204 instead of preventing the click event. This preserves the
	// document while proving the actual form navigation was not cancelled.
	// Document-bubble listeners are unreliable for links in mobile headings.
	await page.route( url => url.href === href, route => route.fulfill( { status: 204 } ) );
	try {
		await page.evaluate( () => {
			window.__wdEditEvents = [];
		} );
		const request = page.waitForRequest( req => req.url() === href && req.isNavigationRequest(), { timeout: 8000 } );
		const action = async () => {
			if ( mode === 'keyboard' ) {
				await link.focus();
				await link.press( 'Enter' );
			} else if ( mode === 'touch' ) {
				await link.tap();
			} else {
				await link.click();
			}
		};
		try {
			await Promise.all( [ request, action() ] );
		} catch ( error ) {
			const events = await page.evaluate( () => window.__wdEditEvents );
			throw new Error( 'Expected navigation for ' + mode + ' to ' + href + ': ' +
				JSON.stringify( { before, after: await readState( heading ), events } ), { cause: error } );
		}
		assert.deepEqual( await readState( heading ), before, 'Edit action must not toggle the section: ' + mode );
	} finally {
		await page.unroute( url => url.href === href );
	}
}

async function exerciseMobile( page ) {
	const heading = page.locator( mobileHeading ).first();
	await page.waitForFunction( selector => document.querySelector( selector )?.classList.contains( 'collapsible-heading' ), mobileHeading );
	await heading.locator( editLink ).first().waitFor( { state: 'visible' } );
	const before = await readState( heading );
	await page.evaluate( () => {
		window.__wdEditEvents = [];
		for ( const name of [ 'click', 'keydown', 'keypress', 'touchend' ] ) {
			document.addEventListener( name, ev => {
				const target = ev.target;
				window.__wdEditEvents.push( {
					type: name, target: target.tagName, className: String( target.className || '' ),
					href: target.closest( 'a[href]' )?.href || null,
					key: ev.key || null
				} );
				queueMicrotask( () => {
					window.__wdEditEvents.push( { type: name + '-after', prevented: ev.defaultPrevented } );
				} );
			}, true );
		}
	} );
	for ( const mode of [ 'pointer', 'keyboard', 'touch' ] ) {
		await observeEditClick( page, heading, mode );
	}
	await heading.locator( '.indicator' ).first().tap();
	const after = await readState( heading );
	assert.notEqual( after.open, before.open, 'Tapping the heading must still toggle it' );
	assert.equal( after.section, before.section, 'Do not replace the section container' );
	for ( const mode of [ 'pointer', 'keyboard', 'touch' ] ) {
		await observeEditClick( page, heading, mode );
	}
	await heading.locator( '.indicator' ).first().tap();
	assert.deepEqual( await readState( heading ), before, 'Second tap restores previous state' );
}

async function checkBeforeRuntime( browser ) {
	if ( !mobile ) return;
	const context = await newContext( browser );
	try {
		await logIn( context );
		// Withhold external script downloads; the server's inline interim
		// MobileFrontend handler can still run. Record baseline behaviour only.
		await context.route( '**/*', route => route.request().resourceType() === 'script' ?
			route.abort() : route.fallback() );
		const page = await context.newPage();
		assert.equal( ( await page.goto( viewUrl( 'debate' ) ) ).status(), 200 );
		const heading = page.locator( mobileHeading ).first();
		const result = await heading.evaluate( ( el, selector ) => {
			const link = el.querySelector( selector );
			const before = el.classList.contains( 'open-block' );
			const handler = el.getAttribute( 'onclick' );
			document.addEventListener( 'click', ev => ev.preventDefault(), { once: true } );
			link.click();
			return {
				handler, interimFunction: typeof window.mfTempOpenSection === 'function',
				openedByLink: el.classList.contains( 'open-block' ) !== before
			};
		}, editLink );
		console.log( 'BASELINE interim toggle (not yet a migration acceptance criterion): ' + JSON.stringify( result ) );
	} finally {
		await context.close();
	}
}

async function run( browser ) {
	for ( const kind of [ 'debate', 'argument' ] ) {
		const noJs = await newContext( browser, { javaScriptEnabled: false } );
		let initial;
		try {
			await logIn( noJs );
			const page = await noJs.newPage();
			assert.equal( ( await page.goto( viewUrl( kind ) ) ).status(), 200 );
			initial = await snapshot( page );
			verifyLinks( initial, kind );
			// Prove the editor is an ordinary HTML anchor and sends the expected
			// navigation, without relying on or submitting a real form.
			const link = page.locator( headings ).first().locator( editLink ).first();
			const href = await link.evaluate( a => a.href );
			let visited = false;
			await page.route( url => url.href === href, route => {
				visited = true;
				return route.fulfill( { status: 200, contentType: 'text/html', body: '<p>Intercepted form destination</p>' } );
			} );
			await Promise.all( [ page.waitForURL( href ), link.click() ] );
			assert.equal( visited, true, 'Editor works before scripts' );
		} finally {
			await noJs.close();
		}
		const context = await newContext( browser );
		try {
			await logIn( context );
			const page = await context.newPage();
			assert.equal( ( await page.goto( viewUrl( kind ) ) ).status(), 200 );
			await page.waitForFunction( () => window.mw && mw.loader );
			assert.equal( await page.evaluate( () => mw.config.get( 'wgUserName' ) ), 'Admin' );
			if ( mobile ) {
				await exerciseMobile( page );
			} else {
				await page.waitForFunction( () => mw.loader.getState( 'skins.vector.js' ) === 'ready' );
			}
			const rendered = await snapshot( page );
			verifyLinks( rendered, kind );
			assert.deepEqual( rendered.map( x => x.links ), initial.map( x => x.links ),
				'No changed, lost or duplicated form link after scripts start' );
			console.log( 'PASS H2 native edit controls ' + language + '/' + skin + '/' + kind + ': ' + JSON.stringify( rendered ) );
		} finally {
			await context.close();
		}
	}
	await checkBeforeRuntime( browser );
}
(async () => {
	const browser = await chromium.launch( { headless: true, args: [ '--no-sandbox' ] } );
	try {
		await run( browser );
	} finally {
		await browser.close();
	}
})().catch( error => {
	console.error( error );
	process.exitCode = 1;
});
