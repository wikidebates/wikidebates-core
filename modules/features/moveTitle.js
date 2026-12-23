( function () {
	'use strict';

	$( () => {
		const form = document.getElementById( 'movepage' );
		const $complex = $( '#wpNewTitle' );
		if ( !form || !$complex.length || $complex.hasClass( 'wk-move-title-enabled' ) ) {
			return;
		}

		// The core module also infuses this widget. Infusion is idempotent.
		const complex = OO.ui.infuse( $complex );
		const title = complex.title;
		if ( !title || title.suggestions || !title.$input.is( 'input[name="wpNewTitleMain"]' ) ) {
			return;
		}

		// The visible textarea must be the only named title control. Keep
		// the original widget solely for native byte limits and validation;
		// a hidden input must never submit a stale copy of the title.
		const focused = title.$input.is( ':focus' );
		const selection = [ title.$input[ 0 ].selectionStart, title.$input[ 0 ].selectionEnd ];
		const fieldName = title.$input.attr( 'name' );
		const editor = new OO.ui.MultilineTextInputWidget( {
			id: title.$element.attr( 'id' ),
			inputId: title.$input.attr( 'id' ) || 'wk-move-title-input',
			name: fieldName,
			value: title.getValue(),
			rows: 1,
			maxRows: 20,
			autosize: true,
			allowLinebreaks: false,
			autocomplete: false,
			disabled: title.isDisabled(),
			readOnly: title.isReadOnly(),
			inputFilter: ( value ) => {
				// Soft wrapping is visual only; normalize pasted line breaks
				// before the native single-line input can strip them.
				title.setValue( value.replace( /\r\n?|\n/g, ' ' ) );
				return title.getValue();
			},
			validate: () => title.getValidity().then( () => true, () => false )
		} );
		editor.$element.addClass( 'mw-widget-titleInputWidget wk-move-title' );
		editor.$input.attr( 'aria-label', mw.msg( 'newtitle' ) );

		// Keep the public IDs (and any associated label) on the visible editor.
		title.$element.removeAttr( 'id' ).hide().attr( 'aria-hidden', 'true' );
		title.$input.removeAttr( 'id name autofocus' ).attr( 'tabindex', -1 );
		editor.$element.insertAfter( title.$element );
		complex.$element.addClass( 'wk-move-title-enabled' );
		if ( focused ) {
			editor.selectRange( selection[ 0 ], selection[ 1 ] );
		}

		complex.namespace.on( 'change', () => {
			editor.setValue( editor.$input.val() );
			editor.setValidityFlag();
		} );

		// The editor, not the hidden validation widget, is authoritative.
		// Normalize at submission as well, including programmatic edits.
		form.addEventListener( 'submit', () => editor.setValue( editor.$input.val() ), true );
		form.addEventListener( 'formdata', ( event ) => {
			if ( !editor.$input.is( ':disabled' ) ) {
				editor.setValue( editor.$input.val() );
				event.formData.set( fieldName, editor.$input.val() );
			}
		} );
		form.addEventListener( 'reset', () => {
			setTimeout( () => editor.setValue( editor.$input.val() ), 0 );
		} );
		editor.on( 'enter', ( event ) => {
			// As with the original single-line field, Enter submits the form.
			// Do not submit while an IME is composing a character.
			if ( !event.originalEvent || !event.originalEvent.isComposing ) {
				const submit = form.querySelector( '[name="wpMove"][type="submit"]' );
				if ( submit ) {
					submit.click();
				}
			}
		} );

		editor.adjustSize( true );
		if ( typeof ResizeObserver === 'function' ) {
			// OOUI resizes when the value changes. Also handle rotation and
			// changes of the available width without triggering resize loops.
			let width = 0;
			new ResizeObserver( ( entries ) => {
				const next = entries[ 0 ].contentRect.width;
				if ( next > 0 && next !== width ) {
					width = next;
					editor.adjustSize( true );
				}
			} ).observe( editor.$element[ 0 ] );
		} else {
			window.addEventListener( 'resize', () => editor.adjustSize( true ) );
		}
	} );
}() );
