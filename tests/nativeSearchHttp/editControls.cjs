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
const headerPlacement = process.env.WD_NATIVE_HEADER_PLACEMENT === '1';
const headerMenus = process.env.WD_NATIVE_HEADER_MENUS === '1';
const headings = 'h2.section-modifiable';
const mobileHeading = 'h2.section-modifiable.section-heading, .section-heading:has(h2.section-modifiable)';
const editLink = '.wk-adddata-link a[href], a.wk-adddata-link[href]';
let formEditAliases;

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
	// Real PageForms canonicalizes the historical AddData alias to the
	// local primary alias (e.g. AjouterDonnees in French). Verify the
	// installed MediaWiki alias table, not a hardcoded English spelling.
	if ( !formEditAliases ) {
		const response = await context.request.get( origin + '/api.php', {
			params: { action: 'query', meta: 'siteinfo', siprop: 'specialpagealiases', format: 'json' }
		} );
		const aliases = ( await response.json() ).query.specialpagealiases.find( row => row.realname === 'FormEdit' );
		assert.ok( aliases, 'Real PageForms special page must be registered' );
		formEditAliases = new Set( [ aliases.realname, ...aliases.aliases ].map( x => x.replaceAll( '_', ' ' ).toLowerCase() ) );
	}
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
		const match = target.match( /^[^:]+:([^/]+)\/[^/]+\// );
		assert.ok( match && formEditAliases.has( match[ 1 ].toLowerCase() ), target );
		assert.ok( target.endsWith( '/WD edit controls ' + kind ), target );
		if ( mobile ) {
			assert.ok( row.isMobileSection, 'MobileFormatter must actually run' );
			assert.equal( row.sectionTag, 'SECTION' );
			assert.ok( row.sectionId, 'Section content identity must survive' );
		}
	}
}

async function verifyHeaderPlacement( page, kind ) {
	if ( !headerPlacement ) return;
	const rows = await page.evaluate( isMobile => {
		const ids = [ 'bouton-renommer', 'bouton-modifier-sujet', 'bouton-modifier-categories' ];
		return Object.fromEntries( ids.map( id => {
			const els = Array.from( document.querySelectorAll( '[id="' + id + '"]' ) );
			const element = els[ 0 ];
			const link = element?.querySelector( 'a[href]' );
			const target = id === ids[ 0 ] ? '#firstHeading' :
				id === ids[ 1 ] ? ( isMobile ? '.pre-content .tagline' : '#contentSub' ) :
					'#mw-normal-catlinks ul li:last-child';
			return [ id, {
				count: els.length,
				targetExists: !!document.querySelector( target ),
				placed: !!element?.closest( target ),
				inBody: !!element?.closest( '#mw-content-text' ),
				href: link?.href || null,
				title: link?.title || null,
				label: link?.getAttribute( 'aria-label' ) || null
			} ];
		} ) );
	}, mobile );
	for ( const [ id, row ] of Object.entries( rows ) ) {
		if ( id === 'bouton-modifier-sujet' && kind === 'argument' && row.count === 0 ) continue;
		assert.equal( row.count, 1, JSON.stringify( rows ) );
		assert.ok( row.href && row.title, JSON.stringify( rows ) );
		assert.equal( new URL( row.href ).origin, origin );
		if ( row.targetExists ) {
			assert.ok( row.placed && !row.inBody, 'Expected final skin position before JS: ' + JSON.stringify( rows ) );
		} else {
			// Never silently lose a marker if a skin suppresses its category
			// region (e.g. Minerva with categories disabled).
			assert.equal( id, 'bouton-modifier-categories', JSON.stringify( rows ) );
			assert.equal( row.inBody, true, JSON.stringify( rows ) );
		}
	}
	assert.ok( !await page.locator( 'head title' ).textContent().then( t => /Rename|Renommer/.test( t ) ), 'Plain document title unaffected' );
	console.log( 'PASS native header placement ' + language + '/' + skin + '/' + kind + ': ' + JSON.stringify( rows ) );
	return rows;
}

async function verifyHeaderMenus( page, kind ) {
	if ( !headerMenus ) return;
	const menu = await page.evaluate( isMobile => {
		const link = document.getElementById( 'modifier-langues-lien' );
		const native = document.getElementById( 'wk-ca-form-edit' );
		const overflow = document.querySelector( '#p-tb .menu__item--page-actions-overflow-editfull' );
		return {
			language: link ? { href: link.href, title: link.title, label: link.getAttribute( 'aria-label' ),
				menu: !!link.closest( isMobile ? '#p-tb' : '#p-lang-btn .vector-dropdown-content' ),
				count: document.querySelectorAll( '#modifier-langues-lien' ).length } : null,
			source: !!document.querySelector( '#bouton-modifier-interlangue' ),
			ready: document.getElementById( 'firstHeading' )?.getAttribute( 'data-wk-native-header-ready' ) || null,
			hasMenu: !!document.querySelector( isMobile ? '#p-tb' : '#p-lang-btn .vector-dropdown-content' ),
			fullEdit: native ? { href: native.href, form: native.getAttribute( 'data-wk-native-edit' ),
				count: document.querySelectorAll( '#wk-ca-form-edit' ).length } : null,
			wikicode: overflow ? { href: overflow.href, icon: !!overflow.querySelector( '.minerva-icon--wikicode' ) } : null
		};
	}, mobile );
	if ( kind === 'debate' ) {
		assert.ok( menu.hasMenu, 'The fixture must exercise the real language menu: ' + JSON.stringify( menu ) );
		assert.ok( menu.language && menu.language.menu && !menu.source, 'Expected language editor in native menu: ' + JSON.stringify( menu ) );
		assert.equal( menu.language.count, 1 );
		assert.ok( menu.language.title && menu.language.label );
		assert.ok( routeTarget( menu.language.href ).endsWith( '/WD edit controls debate' ) );
	}
	assert.equal( menu.ready, '1', 'Fully native output must advertise readiness' );
	if ( mobile ) {
		assert.ok( menu.fullEdit && menu.fullEdit.form === '1', 'Expected native full-form pencil: ' + JSON.stringify( menu ) );
		assert.equal( menu.fullEdit.count, 1 );
		const form = kind === 'argument' ? 'Argument' : language === 'fr' ? 'Débat' : 'Debate';
		const title = routeTarget( menu.fullEdit.href );
		const alias = title.match( /^[^:]+:([^/]+)\// );
		assert.ok( alias && formEditAliases.has( alias[ 1 ].toLowerCase() ), title );
		assert.ok( title.endsWith( '/' + form + '/WD edit controls ' + kind ), title );
		assert.equal( new URL( menu.fullEdit.href ).searchParams.has( 'section' ), false, 'MobileFrontend must not rewrite this form URL' );
		if ( menu.wikicode ) {
			assert.ok( menu.wikicode.icon );
			assert.equal( new URL( menu.wikicode.href ).searchParams.get( 'action' ), 'edit' );
		}
	}
	console.log( 'PASS native header menus ' + language + '/' + skin + '/' + kind + ': ' + JSON.stringify( menu ) );
	return menu;
}

async function verifyOtherUsers( browser ) {
	if ( !headerMenus || !mobile ) return;
	const anonymous = await newContext( browser, { javaScriptEnabled: false } );
	try {
		const page = await anonymous.newPage();
		assert.equal( ( await page.goto( viewUrl( 'debate' ) ) ).status(), 200 );
		assert.equal( await page.locator( '#wk-ca-form-edit' ).count(), 0, 'No authenticated full edit on anonymous output' );
		assert.equal( await page.locator( '#p-tb #modifier-langues-lien' ).count(), 0, 'No authenticated language editor on anonymous output' );
	} finally { await anonymous.close(); }
	const context = await newContext( browser );
	try {
		await logIn( context );
		const page = await context.newPage();
		const url = origin + '/index.php?' + new URLSearchParams( { title: 'User:Admin', useskin: skin, useformat: 'mobile' } );
		assert.equal( ( await page.goto( url ) ).status(), 200 );
		const pencil = page.locator( '#wk-ca-form-edit' );
		assert.equal( await pencil.count(), 1, 'User page has its own form pencil' );
		const title = routeTarget( await pencil.evaluate( a => a.href ) );
		assert.ok( title.endsWith( '/' + ( language === 'fr' ? "Page d'utilisateur" : 'User page' ) + '/' +
			( language === 'fr' ? 'Utilisateur:Admin' : 'User:Admin' ) ), title );
	} finally { await context.close(); }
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
	const firstLink = heading.locator( editLink ).first();
	const verifyVisible = async state => {
		// The historical private skin deliberately hides the old pencil
		// while collapsed. Baseline coverage documents that behavior.
		// Opted-in migration must keep the new pencil usable in BOTH states.
		if ( !headerPlacement && !state.open && !await firstLink.isVisible() ) {
			console.log( 'BASELINE: legacy editor hidden in collapsed section' );
			return false;
		}
		try {
				await firstLink.waitFor( { state: 'visible', timeout: 8000 } );
		} catch ( error ) {
				const info = await firstLink.evaluate( element => {
						const result = [];
						for ( let n = element; n && result.length < 10; n = n.parentElement ) {
								const style = getComputedStyle( n );
								const r = n.getBoundingClientRect();
								result.push( { tag: n.tagName, className: n.className, display: style.display,
										visibility: style.visibility, width: r.width, height: r.height, hidden: n.hidden } );
						}
						return result;
				} );
				throw new Error( 'Actual form link hidden: ' + JSON.stringify( info ), { cause: error } );
		}
		if ( headerPlacement ) {
			assert.ok( await firstLink.evaluate( link =>
				!!link.closest( '.wk-native-section-editor' ) && !link.closest( '.mw-headline' )
			), 'Native editor must not be a nested link in the toggle label' );
		}
		return true;
	};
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
	if ( await verifyVisible( before ) ) {
		for ( const mode of [ 'pointer', 'keyboard', 'touch' ] ) {
			await observeEditClick( page, heading, mode );
		}
	}
	await heading.locator( '.indicator' ).first().tap();
	const after = await readState( heading );
	assert.notEqual( after.open, before.open, 'Tapping the heading must still toggle it' );
	assert.equal( after.section, before.section, 'Do not replace the section container' );
	if ( await verifyVisible( after ) ) {
		for ( const mode of [ 'pointer', 'keyboard', 'touch' ] ) {
			await observeEditClick( page, heading, mode );
		}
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
		if ( headerPlacement ) {
			assert.equal( result.openedByLink, false, 'Interim native section handler must not open the editor section' );
			console.log( 'PASS guarded interim toggle: ' + JSON.stringify( result ) );
		} else {
			console.log( 'BASELINE interim toggle: ' + JSON.stringify( result ) );
		}
	} finally {
		await context.close();
	}
}

async function run( browser ) {
	for ( const kind of [ 'debate', 'argument' ] ) {
		const noJs = await newContext( browser, { javaScriptEnabled: false } );
		let initial, initialHeaders, initialMenus;
		try {
			await logIn( noJs );
			const page = await noJs.newPage();
			assert.equal( ( await page.goto( viewUrl( kind ) ) ).status(), 200 );
			initial = await snapshot( page );
			verifyLinks( initial, kind );
			initialHeaders = await verifyHeaderPlacement( page, kind );
			initialMenus = await verifyHeaderMenus( page, kind );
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
			if ( headerPlacement ) {
				assert.deepEqual( await verifyHeaderPlacement( page, kind ), initialHeaders,
					'Legacy fallback must not disturb already placed header controls' );
			}
			if ( headerMenus ) {
				assert.deepEqual( await verifyHeaderMenus( page, kind ), initialMenus, 'Menus unchanged after client startup' );
				const boot = mobile ? 'minerva' : 'vector';
				await page.waitForFunction( boot => mw.loader.getState( 'ext.wikidebates.boot.' + boot ) === 'ready', boot );
				assert.ok( ![ 'loading', 'loaded', 'executing', 'ready' ].includes(
					await page.evaluate( boot => mw.loader.getState( 'ext.wikidebates.' + boot + '.headerButtons' ), boot )
				), 'Native pages do not load the legacy header module' );
				if ( mobile ) {
					const pencil = page.locator( '#wk-ca-form-edit' );
					const href = await pencil.evaluate( a => a.href );
					await page.route( url => url.href === href, route => route.fulfill( { status: 204 } ) );
					try {
						await Promise.all( [
							page.waitForRequest( req => req.url() === href && req.isNavigationRequest(), { timeout: 8000 } ),
							pencil.tap()
						] );
					} finally { await page.unroute( url => url.href === href ); }
				}
			}
			assert.deepEqual( rendered.map( x => x.links ), initial.map( x => x.links ),
				'No changed, lost or duplicated form link after scripts start' );
			console.log( 'PASS H2 native edit controls ' + language + '/' + skin + '/' + kind + ': ' + JSON.stringify( rendered ) );
		} finally {
			await context.close();
		}
	}
	await checkBeforeRuntime( browser );
	await verifyOtherUsers( browser );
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
