const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { environment, tick } = require( './fixture.cjs' );

test( 'native help keeps links and content, supports click and Escape, and scans dynamic content once', async () => {
	const fixture = await environment(
		'<div id="note" class="wk-help-tooltip wk-help-icon"><span class="wk-help-content">A <a href="/wiki/A">link</a></span></div>' +
		'<div id="label" class="wk-help-tooltip"><i>Instructions</i><div class="wk-help-content"><b>Details</b></div></div>' +
		'<div id="existing" class="wk-help-tooltip"><a href="/wiki/B">Existing link</a><div class="wk-help-content">More</div></div>' +
		'<div id="malformed" class="wk-help-tooltip"><div class="wk-help-content">One</div><div class="wk-help-content">Two</div></div>'
	);
	try {
		const { window, $, run, loads } = fixture;
		window.mw.message = () => ( { text: () => 'Aide' } );
		const D = window.document;
		const note = D.querySelector( '#note .wk-help-content' );
		const link = note.querySelector( 'a' );
		assert.equal( note.hidden, false );
		run( 'modules/features/scan.js' );
		run( 'modules/features/helpTooltips.js' );
		window.mw.hook( 'wikipage.content' ).fire( $( D.body ) );
		await tick();
		assert.ok( loads.includes( 'ext.wikidebates.features.helpTooltips' ) );
		assert.equal( note.hidden, true );
		const trigger = D.querySelector( '#note button' );
		assert.equal( trigger.getAttribute( 'aria-label' ), 'Aide' );
		assert.equal( trigger.getAttribute( 'aria-controls' ), note.id );
		trigger.click();
		assert.equal( note.hidden, false );
		assert.equal( trigger.getAttribute( 'aria-expanded' ), 'true' );
		assert.equal( note.querySelector( 'a' ), link );
		link.focus();
		D.dispatchEvent( new window.KeyboardEvent( 'keydown', { key: 'Escape', bubbles: true } ) );
		assert.equal( note.hidden, true );
		assert.equal( D.activeElement, trigger );
		const label = D.querySelector( '#label button' );
		assert.equal( label.textContent, 'Instructions' );
		assert.ok( label.querySelector( 'i' ) );
		assert.equal( D.querySelectorAll( '#existing button a' ).length, 0 );
		assert.ok( D.querySelector( '#existing > a' ) );
		assert.equal( D.querySelectorAll( '#malformed button' ).length, 0 );
		trigger.click();
		label.click();
		assert.equal( note.hidden, true );
		assert.equal( D.querySelector( '#label .wk-help-content' ).hidden, false );
		label.click();
		assert.equal( D.querySelector( '#label .wk-help-content' ).hidden, true );
		const dynamic = D.createElement( 'div' );
		dynamic.className = 'wk-help-tooltip';
		dynamic.innerHTML = '<span class="wk-help-content">Dynamic content</span>';
		D.body.appendChild( dynamic );
		window.mw.hook( 'wikipage.content' ).fire( $( dynamic ) );
		window.mw.hook( 'wikipage.content' ).fire( $( D.body ) );
		await tick();
		assert.equal( dynamic.querySelectorAll( 'button' ).length, 1 );
		assert.equal( new Set( Array.from( D.querySelectorAll( '.wk-help-popover' ), el => el.id ) ).size, 4 );
		assert.equal( loads.includes( 'ext.smw.tooltip' ), false );
	} finally {
		fixture.close();
	}
} );
