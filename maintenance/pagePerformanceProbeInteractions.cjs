'use strict';

const { armPhase } = require( './pagePerformanceInteractionPhases.cjs' );

const ARGUMENT = '.argument-title a[href]';
const VISIBLE = ':not([hidden] *):not([inert] *):visible';

function delta( before, after ) {
	return Object.fromEntries( Object.keys( after ).map( key => [ key, after[key] - before[key] ] ) );
}

async function prepareArgument( page, phases ) {
	const visible = page.locator( ARGUMENT + VISIBLE ).first();
	if ( await visible.count() ) return { target: visible, sectionOpened: false };
	if ( !await page.locator( 'body.skin-minerva' ).count() ) return null;

	// MobileFrontend REL1_43 wraps collapsed content in a section following
	// its heading. Open only a section known to contain an argument; never
	// click a heading's edit link or mutate the hidden/open state ourselves.
	const sections = page.locator( 'section.collapsible-block, section[id^="mf-section-"]' )
		.filter( { has: page.locator( ARGUMENT ) } );
	for ( let i = 0, count = Math.min( await sections.count(), 20 ); i < count; i++ ) {
		const section = sections.nth( i );
		const heading = section.locator( 'xpath=preceding-sibling::*[1]' );
		if ( !await heading.count() || !await heading.evaluate( el => el.matches( '.section-heading' ) ) ) continue;
		const toggle = heading.locator( '.indicator:visible, .mw-headline:visible' ).first();
		if ( !await toggle.count() ) continue;
		if ( phases ) await armPhase( toggle, 'section', section );
		await toggle.click( { timeout: 5000 } );
		const target = section.locator( ARGUMENT + VISIBLE ).first();
		await target.waitFor( { state: 'visible', timeout: 5000 } );
		return { target, sectionOpened: true };
	}
	return null;
}

async function measureInteraction( page, type, snapshotRequests, phases = false ) {
	if ( type === 'none' ) return { type, status: 'not-requested' };
	const beforePreparation = snapshotRequests();
	const prepStart = performance.now();
	let stage = 'preparation', preparation = null, start = null;
	let before = null;
	const originalUrl = page.url();
	try {
		let target, sectionOpened = false;
		if ( type === 'argument' ) {
			const prepared = await prepareArgument( page, phases );
			if ( !prepared ) return { type, status: 'missing-target' };
			( { target, sectionOpened } = prepared );
		} else if ( type === 'menu' ) {
			target = page.locator( '#mw-mf-main-menu-button:visible' ).first();
			if ( !await target.count() ) return { type, status: 'missing-target' };
			if ( await page.locator( '#main-menu-input:checked' ).count() ) return { type, status: 'already-open' };
		} else {
			const mode = type === 'portal-modified' ? 'modified' : 'created';
			target = page.locator( '.more-content-button[data-recent-debates="' + mode + '"]' + VISIBLE ).first();
			if ( !await target.count() ) return { type, status: 'missing-target' };
		}
		preparation = {
			sectionOpened, elapsedMs: performance.now() - prepStart,
			...delta( beforePreparation, snapshotRequests() )
		};
		// A portal expansion is local to the clicked button's parent, not
		// another already expanded list. Keep the handle even if it is hidden.
		const portalButton = type.startsWith( 'portal-' ) ? await target.elementHandle() : null;
		if ( phases ) await armPhase( target, type );
		before = snapshotRequests();
		start = performance.now();
		stage = 'click';
		await target.click( { timeout: 5000 } );
		const clickCommandMs = phases ? performance.now() - start : null;
		stage = 'ready';
		let error = false;
		if ( type === 'argument' ) {
			await page.locator( '#wk-reading-content' ).waitFor( { state: 'visible', timeout: 15000 } );
			await page.waitForFunction( () => {
				const el = document.getElementById( 'wk-reading-content' );
				return el && !el.hasAttribute( 'aria-busy' ) && el.childNodes.length > 0;
			}, null, { timeout: 15000 } );
			error = await page.locator( '#wk-reading-content .wk-reading-retry' ).count() > 0;
		} else if ( type === 'menu' ) {
			await page.waitForFunction( () => {
				const menu = document.getElementById( 'mw-mf-page-left' );
				const link = menu?.querySelector( '#pt-about > a' );
				const input = document.getElementById( 'main-menu-input' );
				if ( !input?.checked || !link || getComputedStyle( menu ).visibility !== 'visible' ) return false;
				const rect = menu.getBoundingClientRect();
				return rect.width > 0 && rect.left >= -1 && rect.right > 0;
			}, null, { timeout: 15000 } );
		} else {
			await page.waitForFunction( button => {
				if ( !button?.isConnected ) return false;
				const parent = button.parentElement;
				const alert = button.nextElementSibling;
				return ( getComputedStyle( button ).display === 'none' &&
					!!parent.querySelector( '.more-content-wrapper .wk-recent-debates-extra' ) ) ||
					alert?.matches( '.wk-expand-status[role="alert"]' );
			}, portalButton, { timeout: 15000 } );
			error = await portalButton.evaluate( button => !!button.nextElementSibling?.matches( '.wk-expand-status[role="alert"]' ) );
		}
		if ( page.url() !== originalUrl ) return { type, status: 'unexpected-navigation', preparation };
		const metrics = { readyMs: performance.now() - start, ...delta( before, snapshotRequests() ), error };
		if ( phases ) metrics.clickCommandMs = clickCommandMs;
		if ( type === 'menu' ) {
			metrics.nativeMenu = await page.locator( '#mw-mf-page-left' ).getAttribute( 'data-wk-native-menu' ) === '1';
			metrics.fallbackState = await page.evaluate( () => window.mw?.loader?.getState?.( 'ext.wikidebates.minerva.menuFallback' ) ?? null );
		}
		return { type, status: error ? 'error' : 'ready', preparation, metrics };
	} catch ( error ) {
		// No retry, force click, error-page content, raw URL or error message
		// is retained. A failed interaction must not discard the page sample.
		return {
			type, status: page.url() !== originalUrl ? 'unexpected-navigation' : error.name === 'TimeoutError' ? 'timeout' : 'failed',
			stage, preparation, elapsedMs: performance.now() - ( start ?? prepStart )
		};
	}
}

module.exports = { measureInteraction };
