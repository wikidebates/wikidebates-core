const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const { environment } = require( './fixture.cjs' );

for ( const count of [ 1, 3 ] ) {
	test( 'Native rename controls preserve OOUI markup and selected count (' + count + ')', async ( t ) => {
		const env = await environment(
			'<form id="wk-rename-form">' +
			Array.from( { length: count }, ( _, i ) =>
				'<input type="checkbox" name="' + ( i === 0 ? 'argument' : 'parents[]' ) + '" value="' + ( i + 1 ) + '" checked>'
			).join( '' ) +
			( count > 1 ? '<span id="wk-rename-toggle" class="oo-ui-element-hidden"><button type="button"><span class="oo-ui-labelElement-label">Toggle</span></button></span>' : '' ) +
			'<span id="wk-rename-submit" class="oo-ui-widget-enabled"><button type="submit"><span class="oo-ui-iconElement-icon"></span><span class="oo-ui-labelElement-label">Update</span></button></span></form>'
		);
		t.after( env.close );
		const { window } = env;
		window.mw.message = ( key, ...args ) => ( { text: () => [ key, ...args ].join( ' ' ) } );
		const form = window.document.getElementById( 'wk-rename-form' );
		const boxes = Array.from( form.querySelectorAll( 'input' ) );
		const submit = form.querySelector( '#wk-rename-submit' );
		const button = submit.querySelector( 'button' );
		const label = submit.querySelector( '.oo-ui-labelElement-label' );
		const toggle = form.querySelector( '#wk-rename-toggle' );
		env.run( 'modules/features/argumentRename.js' );
		assert.equal( button.disabled, false );
		assert.equal( label.textContent, 'wikidebates-rename-title-submit-count ' + count );
		assert.ok( button.querySelector( '.oo-ui-iconElement-icon' ) );
		if ( toggle ) {
			assert.ok( !toggle.classList.contains( 'oo-ui-element-hidden' ) );
			toggle.querySelector( 'button' ).click();
			assert.ok( boxes.every( box => !box.checked ) );
		} else {
			boxes[0].checked = false;
			boxes[0].dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
		}
		assert.equal( button.disabled, true );
		assert.equal( submit.getAttribute( 'aria-disabled' ), 'true' );
		assert.ok( submit.classList.contains( 'oo-ui-widget-disabled' ) );
		assert.equal( label.textContent, 'wikidebates-rename-title-submit-count 0' );
		boxes[0].checked = true;
		boxes[0].dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
		assert.equal( button.disabled, false );
		assert.equal( submit.getAttribute( 'aria-disabled' ), null );
		assert.ok( submit.classList.contains( 'oo-ui-widget-enabled' ) );
		assert.equal( label.textContent, 'wikidebates-rename-title-submit-count 1' );
		if ( toggle ) {
			toggle.querySelector( 'button' ).click();
			assert.ok( boxes.every( box => box.checked ) );
			assert.equal( label.textContent, 'wikidebates-rename-title-submit-count ' + count );
		}
	} );
}
