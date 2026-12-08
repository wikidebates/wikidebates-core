const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { environment, tick } = require( './fixture.cjs' );

const moduleName = 'ext.wikidebates.minerva.menuFallback';
const button = '<button id="mw-mf-main-menu-button"></button>';
const menu = ( native = false ) => '<div id="mw-mf-page-left"' +
	( native ? ' data-wk-native-menu="1"' : '' ) + '>' +
	'<ul id="p-navigation"><li><a class="menu__item--random" href="/original">' +
	'<span class="toggle-list-item__label">Original</span></a></li></ul></div>';

async function setup( t, markup ) {
	const env = await environment( markup, { skin: 'minerva' } );
	t.after( env.close );
	const { window, run, $ } = env;
	const WK = window.Wikidebates, D = window.document;
	WK.wkMsgD = ( key, fallback ) => fallback || key;
	const requests = [];
	window.mw.loader.using = ( name ) => {
		assert.equal( name, moduleName );
		const request = $.Deferred();
		requests.push( request );
		return request.promise();
	};
	let waits = 0;
	const wait = WK.wkWaitForDom;
	WK.wkWaitForDom = ( ...args ) => {
		waits++;
		return wait( ...args );
	};
	run( 'modules/boot/minerva.js' );
	await tick();
	return { ...env, WK, D, requests, waits: () => waits,
		click: () => D.getElementById( 'mw-mf-main-menu-button' ).click(),
		href: () => D.querySelector( '.menu__item--random' ).getAttribute( 'href' ),
		resolve: ( index ) => {
			run( 'modules/minerva/menuFallback.js' );
			requests[ index ].resolve();
		} };
}

test( 'native menu never loads the fallback module or installs its observer', async ( t ) => {
	const e = await setup( t, button + menu( true ) );
	e.click();
	await tick();
	assert.equal( e.requests.length, 0 );
	assert.equal( e.waits(), 0 );
	assert.equal( e.href(), '/original' );
	assert.equal( typeof e.WK.wkApplyMinervaMenuPatches, 'undefined' );
} );

test( 'unmarked menu preloads the fallback and an early click joins the same request', async ( t ) => {
	const e = await setup( t, button + menu() );
	assert.equal( e.requests.length, 1 );
	e.click();
	e.click();
	await tick();
	assert.equal( e.requests.length, 1 );
	assert.equal( e.waits(), 1 );
	assert.equal( e.href(), '/original' );
	e.resolve( 0 );
	await tick();
	assert.equal( e.href(), '/wiki/Special:RandomInCategory/D%C3%A9bats' );
	assert.ok( e.D.getElementById( 'pt-wikidebates' ) );
	e.click();
	await tick();
	assert.equal( e.waits(), 1 );
	assert.equal( e.requests.length, 1 );
} );

test( 'preloading does not patch the old menu before opening', async ( t ) => {
	const e = await setup( t, button + menu() );
	e.resolve( 0 );
	await tick();
	assert.equal( e.href(), '/original' );
	assert.equal( e.D.getElementById( 'pt-wikidebates' ), null );
	e.click();
	await tick();
	assert.ok( e.D.getElementById( 'pt-wikidebates' ) );
	assert.equal( e.requests.length, 1 );
} );

test( 'late unmarked menu insertion is observed after an early click', async ( t ) => {
	const e = await setup( t, button );
	e.resolve( 0 );
	e.click();
	await tick();
	e.D.body.insertAdjacentHTML( 'beforeend', menu() );
	await tick();
	assert.ok( e.D.getElementById( 'pt-wikidebates' ) );
	assert.equal( e.waits(), 1 );
} );

test( 'a failed fallback load leaves the old menu intact and another click retries', async ( t ) => {
	const e = await setup( t, button + menu() );
	e.click();
	e.requests[ 0 ].reject( 'offline' );
	await tick();
	assert.equal( e.href(), '/original' );
	e.click();
	await tick();
	assert.equal( e.requests.length, 2 );
	e.resolve( 1 );
	await tick();
	assert.ok( e.D.getElementById( 'pt-wikidebates' ) );
} );

test( 'a native marker arriving during the fallback load prevents DOM rewriting', async ( t ) => {
	const e = await setup( t, button + menu() );
	e.click();
	e.D.getElementById( 'mw-mf-page-left' ).setAttribute( 'data-wk-native-menu', '1' );
	e.resolve( 0 );
	await tick();
	assert.equal( e.href(), '/original' );
	assert.equal( e.D.getElementById( 'pt-wikidebates' ), null );
} );
