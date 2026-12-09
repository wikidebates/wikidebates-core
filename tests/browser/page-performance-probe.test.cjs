'use strict';
const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const http = require( 'node:http' );
const { run } = require( '../../maintenance/probePagePerformance.cjs' );

test( 'Browser performance probe reports separate resource costs and actual interactions', { timeout: 90000 }, async ( t ) => {
	const counts = { css: 0, js: 0, api: 0 };
	const server = http.createServer( ( req, res ) => {
		const url = new URL( req.url, 'http://127.0.0.1' );
		const reply = ( type, body, cache = 'no-store' ) => {
			res.writeHead( 200, { 'Content-Type': type, 'Cache-Control': cache } );
			res.end( body );
		};
		if ( url.pathname === '/wiki/Test' ) {
			reply( 'text/html; charset=utf-8', '<!doctype html><meta name="viewport" content="width=device-width">' +
				'<link rel="stylesheet" href="/w/load.php?only=styles"><body class="skin-vector skin-vector-2022">' +
				'<h1>Performance lab</h1><div class="argument-title"><a href="#open">Open argument</a></div>' +
				'<div id="wk-reading-content" hidden></div><script src="/w/load.php?only=scripts"></script>' );
		} else if ( url.pathname === '/w/load.php' && url.searchParams.get( 'only' ) === 'styles' ) {
			counts.css++;
			reply( 'text/css', 'body { font: 20px sans-serif; }', 'public, max-age=600' );
		} else if ( url.pathname === '/w/load.php' && url.searchParams.get( 'only' ) === 'scripts' ) {
			counts.js++;
			reply( 'application/javascript', 'document.querySelector(".argument-title a").addEventListener("click", async event => {' +
				'event.preventDefault(); const until = performance.now() + 60; while (performance.now() < until) {};' +
				'const target = document.querySelector("#wk-reading-content"); target.hidden = false; target.setAttribute("aria-busy","true");' +
				'const result = await fetch("/w/api.php", {method:"POST",body:new URLSearchParams({action:"wikidebatesreading"})});' +
				'target.textContent = await result.text(); target.removeAttribute("aria-busy");});', 'public, max-age=600' );
		} else if ( url.pathname === '/w/api.php' && req.method === 'POST' ) {
			counts.api++;
			req.resume();
			req.on( 'end', () => reply( 'text/plain', 'Rendered argument' ) );
		} else {
			res.writeHead( 404 );
			res.end();
		}
	} );
	await new Promise( ( resolve, reject ) => {
		server.once( 'error', reject );
		server.listen( 0, '127.0.0.1', resolve );
	} );
	t.after( () => new Promise( resolve => server.close( resolve ) ) );
	const result = await run( { url: 'http://127.0.0.1:' + server.address().port + '/wiki/Test',
		skin: 'vector', rounds: 2, argument: true, loaderCache: true } );
	assert.equal( result.schema, 3 );
	assert.equal( result.cacheStrategy, 'sequence' );
	assert.ok( result.samples.every( sample => !Object.hasOwn( sample, 'interactionPhases' ) ) );
	assert.equal( result.samples.length, 2 );
	const [ cold, warm ] = result.samples;
	for ( const sample of result.samples ) {
		assert.equal( sample.skin, 'skin-vector-2022' );
		assert.ok( sample.measurements.httpRequests >= 3 );
		assert.equal( sample.measurements.apiRequests, 0 );
		assert.equal( sample.measurements.resourceTimingTruncated, false );
		assert.ok( Number.isFinite( sample.measurements.cls ) );
		assert.equal( sample.firstArgument.requests, 1 );
		assert.equal( sample.firstArgument.apiRequests, 1 );
		assert.equal( sample.firstArgument.readingRequests, 1 );
		assert.equal( sample.firstArgument.error, false );
		assert.equal( sample.interaction.status, 'ready' );
		assert.equal( sample.interaction.preparation.sectionOpened, false );
		assert.ok( sample.interactionExperience.longTasks.count >= 1 );
		assert.ok( sample.firstArgument.readyMs >= 0 );
		assert.ok( sample.interactionExperience.observedInteractionCount >= 1 );
		assert.ok( sample.interactionExperience.inpEstimateMs >= 16 );
	}
	assert.ok( cold.measurements.javascriptTransferBytes > 0 );
	assert.ok( cold.measurements.cssTransferBytes > 0 );
	assert.equal( warm.measurements.javascriptTransferBytes, 0 );
	assert.equal( warm.measurements.cssTransferBytes, 0 );
	assert.deepEqual( counts, { css: 1, js: 1, api: 2 } );
	for ( const sample of [ cold, warm ] ) {
		assert.equal( sample.measurements.resourceLoaderCache.status, 'observed' );
		assert.equal( sample.measurements.resourceLoaderCache.truncated, false );
		assert.equal( sample.measurements.resourceLoaderCache.requests.length, 2 );
		assert.ok( sample.measurements.resourceLoaderCache.requests.every( row => row.cache?.maxAge === 600 ) );
	}
	assert.ok( warm.measurements.resourceLoaderCache.requests.every( row => ['disk-cache', 'browser-cache'].includes( row.source ) ) );
	console.log( 'PASS real loopback Chromium probe: cold/warm CSS/JS and actual POST interaction' );
} );

test( 'Minerva section preparation, actual menu and portal interactions, independent fresh contexts', { timeout: 120000 }, async ( t ) => {
	const counts = { js: 0, reading: 0, recent: 0 };
	const server = http.createServer( ( req, res ) => {
		const url = new URL( req.url, 'http://127.0.0.1' );
		const reply = ( type, body, cache = 'no-store', extra = {} ) => {
			res.writeHead( 200, { 'Content-Type': type, 'Cache-Control': cache, ...extra } );
			res.end( body );
		};
		if ( url.pathname === '/wiki/Test' ) {
			reply( 'text/html; charset=utf-8', '<!doctype html><meta name="viewport" content="width=device-width">' +
				'<style>#mw-mf-page-left{visibility:hidden;position:fixed;left:-200px;top:0;width:180px;background:white;transition:left 250ms linear}' +
				'#main-menu-input:checked ~ #mw-mf-page-left{visibility:visible;left:0}</style>' +
				'<body class="skin-minerva"><label id="mw-mf-main-menu-button" for="main-menu-input">Menu</label>' +
				'<input type="checkbox" id="main-menu-input" hidden><div id="mw-mf-page-left" data-wk-native-menu="1"><ul><li id="pt-about"><a href="#about">About</a></li></ul></div>' +
				'<h2 class="section-heading"><span class="mw-headline section-heading" role="button">Arguments</span></h2>' +
				'<section id="mf-section-1" class="collapsible-block" hidden="until-found"><div class="argument-title" hidden><a href="#hidden">Hidden argument</a></div><div class="argument-title"><a href="#open">Open argument</a></div></section>' +
				'<div id="wk-reading-content" hidden></div>' +
				'<div><button class="more-content-button" data-recent-debates="created">More</button><div class="more-content-wrapper"></div></div>' +
				'<script src="/w/load.php?only=scripts&modules=ext.probe.fixture"></script>', 'no-store',
				{ 'Set-Cookie': 'wd_probe=private-cookie-fixture; Path=/; HttpOnly; SameSite=Lax' } );
		} else if ( url.pathname === '/w/load.php' ) {
			counts.js++;
			reply( 'application/javascript', 'document.querySelector(".section-heading").addEventListener("click",()=>document.querySelector("section").removeAttribute("hidden"));' +
				'document.querySelector(".argument-title a[href=\'#open\']").addEventListener("click",async e=>{e.preventDefault();const el=document.querySelector("#wk-reading-content");el.hidden=false;el.setAttribute("aria-busy","true");' +
				'el.textContent=(await (await fetch("/w/api.php",{method:"POST",headers:{"Cache-Control":"no-cache"},body:new URLSearchParams({action:"wikidebatesreading"})})).json()).wikidebatesreading.html;el.removeAttribute("aria-busy");});' +
				'document.querySelector(".more-content-button").addEventListener("click",async e=>{const el=e.currentTarget;const html=await (await fetch("/w/api.php",{method:"POST",body:new URLSearchParams({action:"wikidebatesrecentdebates"})})).text();' +
				'el.parentElement.querySelector(".more-content-wrapper").innerHTML=html;el.style.display="none";});', 'public, max-age=600' );
		} else if ( url.pathname === '/w/api.php' && req.method === 'POST' ) {
			let body = '';
			req.on( 'data', chunk => body += chunk );
			req.on( 'end', () => {
				if ( new URLSearchParams( body ).get( 'action' ) === 'wikidebatesrecentdebates' ) {
					counts.recent++;
					reply( 'text/html', '<div class="wk-recent-debates-extra">More debates</div>' );
				} else {
					counts.reading++;
					assert.equal( req.headers.cookie, 'wd_probe=private-cookie-fixture' );
					assert.match( req.headers['cache-control'], /no-cache/i );
					reply( 'application/json; charset=utf-8', JSON.stringify( {
						wikidebatesreading: { html: 'Private fixture text', title: 'Private fixture title', source: 'fragment-cache' }
					} ) );
				}
			} );
		} else {
			res.writeHead( 404 );
			res.end();
		}
	} );
	await new Promise( ( resolve, reject ) => {
		server.once( 'error', reject );
		server.listen( 0, '127.0.0.1', resolve );
	} );
	t.after( () => new Promise( resolve => server.close( resolve ) ) );
	const options = { url: 'http://127.0.0.1:' + server.address().port + '/wiki/Test', skin: 'minerva', rounds: 1, cache: 'fresh' };
	const result = await run( { ...options, rounds: 2, interaction: 'argument', interactionPhases: true } );
	for ( const sample of result.samples ) {
		assert.equal( sample.browserCache, 'fresh context' );
		assert.equal( sample.interaction.status, 'ready' );
		assert.equal( sample.interaction.preparation.sectionOpened, true );
		const report = sample.interactionPhases;
		assert.equal( report.truncated, false );
		for ( const name of [ 'section', 'argument' ] ) {
			const phase = report.phases[name];
			assert.equal( phase.initiallyReady, false );
			assert.ok( Number.isFinite( phase.eventStart ) );
			assert.ok( Number.isFinite( phase.capture ) );
			assert.ok( Number.isFinite( phase.readyFrame ) && phase.readyFrame >= phase.capture );
			assert.ok( Number.isFinite( phase.followingFrame ) && phase.followingFrame >= phase.readyFrame );
		}
		assert.equal( report.reading.length, 1 );
		assert.equal( report.reading[0].status, 200 );
		assert.equal( report.reading[0].method, 'POST' );
		assert.equal( report.reading[0].source, 'fragment-cache' );
		assert.deepEqual( report.reading[0].requestPolicy, {
			cookiePresent: true, authorizationPresent: false, rangePresent: false,
			cacheControlVeto: true, unexpectedQuery: null,
			cookieSummary: {
				prefixKnown: false,
				counts: { session: 0, identity: 0, clientPreferences: 0, anonymousClientId: 0,
					mobilePreferences: 0, forceHttps: 0, possibleMediaWiki: 0, other: 1, malformed: 0 }
			}
		} );
		assert.doesNotMatch( JSON.stringify( report ), /Private fixture|private-cookie-fixture|wd_probe=/ );
		assert.equal( report.reading[0].finished, true );
		assert.equal( report.reading[0].window, 'click-to-ready' );
		assert.ok( Number.isFinite( report.reading[0].responseEnd ) );
		assert.ok( sample.interaction.metrics.clickCommandMs >= 0 );
		assert.equal( sample.interaction.preparation.apiRequests, 0 );
		assert.equal( sample.firstArgument.requests, 1 );
		assert.ok( sample.measurements.resourceLoaderBundles.some( bundle => bundle.packedModules === 'ext.probe.fixture' && bundle.transferBytes > 0 ) );
	}
	assert.equal( counts.js, 2, 'independent contexts do not share the HTTP cache' );
	const [ menu ] = ( await run( { ...options, interaction: 'menu', interactionPhases: true } ) ).samples;
	assert.equal( menu.interaction.status, 'ready' );
	assert.equal( menu.interaction.metrics.nativeMenu, true );
	assert.equal( menu.firstArgument, null );
	assert.equal( menu.interactionPhases.reading.length, 0 );
	assert.ok( Number.isFinite( menu.interactionPhases.phases.menu.firstVisibleFrame ) );
	assert.ok( Number.isFinite( menu.interactionPhases.phases.menu.readyFrame ) );
	assert.ok( menu.interactionPhases.phases.menu.firstVisibleFrame <= menu.interactionPhases.phases.menu.readyFrame );
	assert.ok( Number.isFinite( menu.interactionPhases.phases.menu.followingFrame ) );
	const [ portal ] = ( await run( { ...options, interaction: 'portal-created' } ) ).samples;
	assert.equal( portal.interaction.status, 'ready' );
	assert.equal( portal.interaction.metrics.recentDebateRequests, 1 );
	assert.equal( portal.interaction.metrics.parseRequests, 0 );
	const [ missing ] = ( await run( { ...options, interaction: 'portal-modified' } ) ).samples;
	assert.equal( missing.interaction.status, 'missing-target' );
	assert.equal( missing.firstArgument, null );
	assert.deepEqual( counts, { js: 5, reading: 2, recent: 1 } );
} );
