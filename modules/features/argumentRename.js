( function () {
	'use strict';

	const form = document.getElementById( 'wk-rename-form' );
	if ( !form ) {
		return;
	}
	const boxes = Array.from( form.querySelectorAll( 'input[name="parents[]"], input[name="argument"]' ) );
	const toggle = document.getElementById( 'wk-rename-toggle' );
	const submit = document.getElementById( 'wk-rename-submit' );
	if ( !boxes.length || !submit ) {
		return;
	}
	const submitButton = submit.querySelector( 'button' );
	const submitLabel = submit.querySelector( '.oo-ui-labelElement-label' );
	const toggleLabel = toggle && toggle.querySelector( '.oo-ui-labelElement-label' );
	if ( !submitButton || !submitLabel ) {
		return;
	}
	function refresh() {
		const count = boxes.filter( ( box ) => box.checked ).length;
		if ( toggleLabel ) {
			toggleLabel.textContent = mw.message( count === boxes.length ?
				'wikidebates-rename-title-deselect-all' : 'wikidebates-rename-title-select-all' ).text();
		}
		submitLabel.textContent = mw.message( 'wikidebates-rename-title-submit-count', count ).text();
		submitButton.disabled = count === 0;
		submit.classList.toggle( 'oo-ui-widget-disabled', count === 0 );
		submit.classList.toggle( 'oo-ui-widget-enabled', count !== 0 );
		if ( count === 0 ) {
			submit.setAttribute( 'aria-disabled', 'true' );
		} else {
			submit.removeAttribute( 'aria-disabled' );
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
