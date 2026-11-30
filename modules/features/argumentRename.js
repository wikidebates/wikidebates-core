( function () {
	'use strict';

	const form = document.getElementById( 'wk-rename-form' );
	if ( !form ) {
		return;
	}
	const boxes = Array.from( form.querySelectorAll( 'input[name="parents[]"]' ) );
	const toggle = document.getElementById( 'wk-rename-toggle' );
	const submit = document.getElementById( 'wk-rename-submit' );
	if ( !boxes.length || !toggle || !submit ) {
		return;
	}
	function refresh() {
		const count = boxes.filter( ( box ) => box.checked ).length;
		toggle.textContent = mw.message( count === boxes.length ?
			'wikidebates-rename-title-deselect-all' : 'wikidebates-rename-title-select-all' ).text();
		submit.textContent = mw.message( 'wikidebates-rename-title-submit-count', count ).text();
		submit.disabled = count === 0;
	}
	toggle.hidden = false;
	toggle.addEventListener( 'click', function () {
		const checked = !boxes.every( ( box ) => box.checked );
		boxes.forEach( ( box ) => {
			box.checked = checked;
		} );
		refresh();
	} );
	form.addEventListener( 'change', refresh );
	refresh();
}() );
