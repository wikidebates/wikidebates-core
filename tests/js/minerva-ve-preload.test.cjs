const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { environment, tick } = require( './fixture.cjs' );

async function setup( t, options = {} ) {
	const field = '<div class="ve-area-wrapper"><textarea class="visualeditor">Text</textarea></div>';
	const form = options.nonForm ? field : '<form id="pfForm">' + field + '</form>';
	const e = await environment( options.noField ? '<form id="pfForm"></form>' : form, {
		skin: options.skin || 'minerva', wgNamespaceNumber: -1,
		wgVEForAllLazyPageForms: options.lazy
	} );
	t.after( e.close );
	const { window, run, loads, $ } = e;
	window.Wikidebates.wkEnv = () => ( { action: 'view', isFormEdit: options.formEdit !== false } );
	const requests = [];
	const SurfaceWindowManager = function () {};
	window.ve = { ui: { SurfaceWindowManager } };
	window.mw.loader.getState = name => options.missing === name ? null : 'registered';
	window.mw.loader.using = modules => {
		requests.push( Array.from( modules ) );
		return $.Deferred().resolve().promise();
	};
	run( 'modules/boot/minerva.js' );
	await tick();
	return { loads, requests, ui: window.ve.ui, SurfaceWindowManager };
}

test( 'lazy PageForms mobile provider owns VE loading, even when a textarea is present', async ( t ) => {
	const e = await setup( t, { lazy: true } );
	assert.deepEqual( e.loads, [] );
	assert.deepEqual( e.requests, [] );
	assert.equal( e.ui.MobileWindowManager, undefined );
} );

test( 'explicit eager mode and missing provider keep the old compatibility preload', async ( t ) => {
	for ( const options of [
		{ lazy: false }, {}, { lazy: true, missing: 'ext.veforall.core.mobile' },
		{ lazy: true, missing: 'ext.veforall.main' },
		{ lazy: true, missing: 'ext.visualEditor.core.mobile' }, { lazy: true, nonForm: true }
	] ) {
		const e = await setup( t, options );
		assert.equal( e.loads.length, 1 );
		assert.ok( Array.from( e.loads[ 0 ] ).includes( 'ext.visualEditor.mobileArticleTarget' ) );
		assert.equal( e.requests.length, 1 );
		assert.equal( e.ui.MobileWindowManager, e.SurfaceWindowManager );
	}
} );

test( 'ordinary pages and forms without rich text do not preload VE', async ( t ) => {
	for ( const options of [ { formEdit: false }, { noField: true }, { skin: 'vector-2022' } ] ) {
		const e = await setup( t, options );
		assert.deepEqual( e.loads, [] );
		assert.deepEqual( e.requests, [] );
	}
} );
