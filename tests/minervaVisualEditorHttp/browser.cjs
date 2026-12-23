const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );

const lab = process.env.WD_VE_LAB;
assert.ok( lab && path.basename( lab ).startsWith( 'wd-ve-http-' ) &&
	fs.readFileSync( path.join( lab, '.disposable' ), 'utf8' ) === 've-http' );
const origin = 'http://127.0.0.1:8769';

async function main() {
	const browser = await chromium.launch( { headless: true, args: [ '--no-sandbox' ] } );
	try {
		const context = await browser.newContext( {
			viewport: { width: 390, height: 844 }, isMobile: true, hasTouch: true, deviceScaleFactor: 1
		} );
		await context.route( '**/*', route =>
			new URL( route.request().url() ).origin === origin ? route.continue() : route.abort() );
		const page = await context.newPage();
		const errors = [];
		const transportFailures = [];
		const apiConversions = [];
		page.on( 'pageerror', error => errors.push( String( error ) ) );
		page.on( 'console', message => {
			if ( message.type() === 'error' ) errors.push( message.text() );
		} );
		page.on( 'requestfailed', request => transportFailures.push(
			request.method() + ' ' + new URL( request.url() ).pathname + ': ' + request.failure()?.errorText ) );
		page.on( 'response', response => {
			const request = response.request();
			const pathname = new URL( response.url() ).pathname;
			if ( response.status() >= 400 ) transportFailures.push(
				response.status() + ' ' + pathname );
			if ( request.method() === 'POST' && pathname === '/api.php' ) {
				const params = new URLSearchParams( request.postData() || '' );
				response.json().then( data => {
					apiConversions.push( {
						action: params.get( 'action' ), from: params.get( 'from' ),
						to: params.get( 'to' ), title: params.get( 'title' ),
						status: response.status(), error: data.error, errors: data.errors,
						returnedHtml: typeof data[ 'veforall-parsoid-utils' ]?.content === 'string'
					} );
				} ).catch( error => apiConversions.push( { parseError: String( error ) } ) );
			}
		} );
		const url = origin + '/index.php?' + new URLSearchParams( {
			title: 'Special:FormEdit', form: 'WDVE', target: 'WD VE target', useskin: 'minerva'
		} );
		await page.goto( url );
		await page.waitForFunction( () => window.mw &&
			mw.loader.getState( 'ext.wikidebates.boot.minerva' ) === 'ready' &&
			mw.loader.getState( 'ext.wikidebates.features.editForm' ) === 'ready' &&
			mw.loader.getState( 'ext.pageforms.main' ) === 'ready' &&
			mw.loader.getState( 'ext.veforall.main' ) === 'ready' &&
			typeof jQuery.fn.applyVisualEditor === 'function', null, { timeout: 60000 } );
		// Verify the real integrated Parsoid converter before asserting editor readiness.
		// A MediaWiki API error may arrive as HTTP 200 and never raise a browser exception.
		const conversion = await context.request.post( origin + '/api.php', { form: {
			action: 'veforall-parsoid-utils', from: 'wikitext', to: 'html',
			content: 'Initial rich text', title: 'WD VE target', format: 'json'
		} } );
		const conversionBody = await conversion.json();
		assert.ok( conversion.ok() && !conversionBody.error && !conversionBody.errors &&
			conversionBody[ 'veforall-parsoid-utils' ]?.content?.includes( 'Initial rich text' ),
			'Integrated Parsoid conversion failed: ' + JSON.stringify( {
				status: conversion.status(), error: conversionBody.error,
				errors: conversionBody.errors,
				resultKeys: Object.keys( conversionBody )
			} ) );
		const field = page.locator( '#pfForm textarea.visualeditor' );
		assert.equal( await field.count(), 1 );
		assert.ok( await field.evaluate( el => el.getBoundingClientRect().top > innerHeight + 240 ),
			'fixture editor must be below the lazy viewport' );
		assert.equal( await field.inputValue(), 'Initial rich text' );
		const before = await page.evaluate( () => ( {
			core: mw.loader.getState( 'ext.visualEditor.core' ),
			mobile: mw.loader.getState( 'ext.visualEditor.core.mobile' ),
			article: mw.loader.getState( 'ext.visualEditor.mobileArticleTarget' ),
			marks: performance.getEntriesByName( 'veforall-platform-ready' ).length,
			target: !!jQuery( '#pfForm textarea.visualeditor' ).data( 'veForAllTarget' )
		} ) );
		for ( const key of [ 'core', 'mobile', 'article' ] ) {
			assert.ok( [ 'registered', null ].includes( before[ key ] ), key + ': ' + JSON.stringify( before ) );
		}
		assert.equal( before.target, false );
		assert.equal( before.marks, 0 );
		// Diagnostic only: hold the actual API response to capture errors thrown
		// when the real VisualEditor surface is created. Never synthesize a reply.
		let releaseConversion;
		let conversionRoute;
		const blockedConversion = new Promise( resolve => { releaseConversion = resolve; } );
		await page.route( origin + '/api.php', route => {
			const post = new URLSearchParams( route.request().postData() || '' );
			if ( route.request().method() === 'POST' &&
				post.get( 'action' ) === 'veforall-parsoid-utils' ) {
				conversionRoute = route;
				releaseConversion();
			} else {
				return route.continue();
			}
		} );
		const started = Date.now();
		await field.scrollIntoViewIfNeeded();
		await Promise.race( [ blockedConversion, new Promise( ( _, reject ) =>
			setTimeout( () => reject( new Error( 'No editor conversion request' ) ), 30000 ) ) ] );
		assert.equal( await page.evaluate( () => {
			const prototype = mw.veForAll?.Target?.prototype;
			if ( !prototype?.createWithHtmlContent ) return false;
			const original = prototype.createWithHtmlContent;
			prototype.createWithHtmlContent = function ( html ) {
				try {
					return original.call( this, html );
				} catch ( error ) {
					window.__wdVeSurfaceError = String( error.stack || error );
					throw error;
				}
			};
			return true;
		} ), true, 'real target class must be loaded when conversion is requested' );
		await conversionRoute.continue();
		try {
			await page.waitForFunction( () => {
				const textarea = jQuery( '#pfForm textarea.visualeditor' );
				const target = textarea.data( 'veForAllTarget' );
				return window.__wdVeSurfaceError || ( target && target.getSurface() && !textarea.data( 'veForAllInitializing' ) &&
					performance.getEntriesByName( 'veforall-first-editor-ready' ).length > 0 );
			}, null, { timeout: 60000 } );
		} catch ( error ) {
			const diagnostics = await page.evaluate( () => {
				const field = jQuery( '#pfForm textarea.visualeditor' );
				return {
					creationError: window.__wdVeSurfaceError || null,
					configuredTargetName: mw.config.get( 'wgPageFormsTargetName' ),
					pageName: mw.config.get( 'wgPageName' ),
					pluginModules: ( mw.config.get( 'wgVisualEditorConfig' )?.pluginModules || [] )
						.map( name => [ name, mw.loader.getState( name ) ] ),
					states: Object.fromEntries( [ 'ext.veforall.main', 'ext.veforall.core',
						'ext.veforall.core.mobile', 'ext.visualEditor.core.mobile' ].map( name =>
						[ name, mw.loader.getState( name ) ] ) ),
					fieldDataKeys: Object.keys( field.data() ),
					target: !!field.data( 'veForAllTarget' ),
					pending: !!field.data( 'veForAllPendingPromise' ),
					platformMarks: performance.getEntriesByName( 'veforall-platform-ready' ).length,
					firstEditorMarks: performance.getEntriesByName( 'veforall-first-editor-ready' ).length
				};
			} );
			console.error( 'MINERVA_VE_ACTIVATION_DIAGNOSTICS ' + JSON.stringify( {
				diagnostics, errors, transportFailures, apiConversions
			} ) );
			throw error;
		}
		assert.equal( await page.evaluate( () => window.__wdVeSurfaceError || null ), null,
			'VisualEditor surface creation threw an exception' );
		const firstActivationMs = Date.now() - started;
		const ready = await page.evaluate( () => ( {
			mobile: mw.loader.getState( 'ext.visualEditor.core.mobile' ),
			article: mw.loader.getState( 'ext.visualEditor.mobileArticleTarget' ),
			realWindowManager: typeof ve.ui.MobileWindowManager === 'function' &&
				ve.ui.MobileWindowManager !== ve.ui.SurfaceWindowManager,
			surface: jQuery( '#pfForm textarea.visualeditor' ).data( 'veForAllTarget' ).getSurface().getHtml(),
			marks: performance.getEntriesByName( 'veforall-platform-ready' ).length
		} ) );
		assert.equal( ready.mobile, 'ready' );
		assert.equal( ready.realWindowManager, true );
		assert.ok( ready.surface.includes( 'Initial rich text' ) );
		assert.equal( ready.marks, 1 );
		assert.ok( [ 'registered', null ].includes( ready.article ), JSON.stringify( ready ) );
		assert.ok( await page.locator( '#pfForm .ve-ui-toolbar' ).count() );
		// Exercise the real embedded editor's source/visual conversion, not a
		// simulated VE class or full-page article target.
		await field.evaluate( el => Promise.resolve( jQuery( el ).data( 'veForAllTarget' ).switchEditor() ) );
		await field.waitFor( { state: 'visible' } );
		await field.fill( 'Edited rich text' );
		await field.evaluate( el => Promise.resolve( jQuery( el ).data( 'veForAllTarget' ).switchEditor() ) );
		await page.waitForFunction( () => {
			const target = jQuery( '#pfForm textarea.visualeditor' ).data( 'veForAllTarget' );
			return target && target.getSurface() && target.getSurface().getHtml().includes( 'Edited rich text' );
		}, null, { timeout: 30000 } );
		await page.locator( '#pfForm [name="wpSave"]' ).click();
		await page.waitForFunction( () => !document.getElementById( 'pfForm' ), null, { timeout: 30000 } );
		const result = await context.request.get( origin + '/api.php?' + new URLSearchParams( {
			action: 'query', prop: 'revisions', rvprop: 'content', rvslots: 'main',
			titles: 'WD VE target', format: 'json', formatversion: '2'
		} ) );
		const data = await result.json();
		const text = data.query.pages[ 0 ].revisions[ 0 ].slots.main.content;
		assert.ok( text.includes( 'Edited rich text' ), text );
		assert.deepEqual( errors, [] );
		console.log( 'MINERVA_VE_STARTUP ' + JSON.stringify( {
			before, mobileArticleTargetAfter: ready.article, actualMobileWindowManager: ready.realWindowManager,
			firstActivationMs, saved: true
		} ) );
		await context.close();
	} finally {
		await browser.close();
	}
}

main().catch( error => { console.error( error ); process.exitCode = 1; } );
