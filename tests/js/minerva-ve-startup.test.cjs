const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { environment, tick } = require( './fixture.cjs' );

for ( const skin of [ 'minerva', 'minervaneue', 'minervaNeue' ] ) {
	test( skin + ': form boot delegates VisualEditor loading to its field owner', async ( t ) => {
		const { window, run, loads, close } = await environment(
			'<form id="pfForm"><div class="ve-area-wrapper"><textarea class="visualeditor">Text</textarea></div></form>',
			{ skin, wgNamespaceNumber: -1 }
		);
		t.after( close );
		window.document.body.classList.add( 'mw-special-FormEdit' );
		const requested = [];
		window.mw.loader.getState = () => 'registered';
		window.mw.loader.using = modules => {
			requested.push( ...[].concat( modules ) );
			return Promise.resolve();
		};
		function SurfaceWindowManager() {}
		window.ve = { ui: { SurfaceWindowManager } };
		run( 'modules/features/scan.js' );
		run( 'modules/boot/minerva.js' );
		run( 'modules/boot/minerva.js' );
		await tick();
		assert.ok( loads.includes( 'ext.wikidebates.features.editForm' ) );
		assert.deepEqual( loads.flat().filter( name => /^ext\.(visualEditor|veforall)\./.test( name ) ), [] );
		assert.deepEqual( requested.filter( name => /^ext\.(visualEditor|veforall)\./.test( name ) ), [] );
		assert.equal( window.ve.ui.MobileWindowManager, undefined, 'do not alias a missing VE class from skin boot' );
	} );
}
