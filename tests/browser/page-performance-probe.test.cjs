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
		skin: 'vector', rounds: 2, argument: true } );
	assert.equal( result.schema, 2 );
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
		assert.ok( sample.firstArgument.readyMs >= 0 );
		assert.ok( sample.interactionExperience.observedInteractionCount >= 1 );
		assert.ok( sample.interactionExperience.inpEstimateMs >= 16 );
	}
	assert.ok( cold.measurements.javascriptTransferBytes > 0 );
	assert.ok( cold.measurements.cssTransferBytes > 0 );
	assert.equal( warm.measurements.javascriptTransferBytes, 0 );
	assert.equal( warm.measurements.cssTransferBytes, 0 );
	assert.deepEqual( counts, { css: 1, js: 1, api: 2 } );
	console.log( 'PASS real loopback Chromium probe: cold/warm CSS/JS and actual POST interaction' );
} );
