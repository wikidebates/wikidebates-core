( function () {
	'use strict';

	const form = document.getElementById( 'wk-rename-form' );
	if ( !form ) {
		return;
	}
	const boxes = Array.from( form.querySelectorAll( 'input[name="parents[]"]' ) );
	const toggle = document.getElementById( 'wk-rename-toggle' );
	const toggleLabel = toggle && toggle.querySelector( '.oo-ui-labelElement-label' );
	if ( !boxes.length || !toggleLabel ) {
		return;
	}
	function refresh() {
		const count = boxes.filter( ( box ) => box.checked ).length;
		if ( toggleLabel ) {
			toggleLabel.textContent = mw.message( count === boxes.length ?
				'wikidebates-rename-title-deselect-all' : 'wikidebates-rename-title-select-all' ).text();
		}

	}
	if ( toggle && toggleLabel ) {
		toggle.classList.remove( 'oo-ui-element-hidden' );
		toggle.addEventListener( 'click', function () {
			const checked = !boxes.every( ( box ) => box.checked );
			boxes.forEach( ( box ) => {
				box.checked = checked;
			} );
			refresh();
		} );
	}
	form.addEventListener( 'change', refresh );
	refresh();
}() );
