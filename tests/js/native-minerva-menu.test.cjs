const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { environment, tick } = require( './fixture.cjs' );

for ( const native of [ false, true ] ) {
	test( 'Minerva menu ' + ( native ? 'native HTML skips DOM patching' : 'old cached HTML retains fallback' ), async ( t ) => {
		const markup = '<button id="mw-mf-main-menu-button"></button>' +
			'<div id="mw-mf-page-left"' + ( native ? ' data-wk-native-menu="1"' : '' ) + '>' +
			'<ul id="p-navigation"><li><a class="menu__item--random" href="/original">' +
			'<span class="toggle-list-item__label">Original</span></a></li></ul></div>';
		const { window, run, close } = await environment( markup, { skin: 'minerva' } );
		t.after( close );
		const WK = window.Wikidebates;
		WK.wkMsgD = ( key, fallback ) => fallback || key;
		let waits = 0;
		WK.wkWaitForDom = ( find, callback ) => {
			waits++;
			callback( find() );
			return { pending: false };
		};
		run( 'modules/boot/minerva.js' );
		await tick();
		const D = window.document;
		D.getElementById( 'mw-mf-main-menu-button' ).click();
		assert.equal( waits, native ? 0 : 1 );
		assert.equal( D.querySelector( '.menu__item--random' ).getAttribute( 'href' ),
			native ? '/original' : '/wiki/Special:RandomInCategory/D%C3%A9bats' );
		assert.equal( !!D.getElementById( 'pt-wikidebates' ), !native );
	} );
}
