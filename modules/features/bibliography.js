/* Reuse literal bibliographic metadata in the current Page Forms instance. */
( function () {
	'use strict';

	const config = mw.config.get( 'wgWikidebatesBibliography' );
	if ( !config ) {
		return;
	}

	const doc = document;
	const api = new mw.Api();
	const aliases = new Map();
	Object.keys( config.fields ).forEach( ( field ) => {
		config.fields[ field ].forEach( ( alias ) => aliases.set( alias, field ) );
	} );
	let active = null;
	let timer = null;
	let request = null;
	let generation = 0;
	let applying = false;
	let panel = null;
	let options = [];
	let selected = -1;
	let originalAttributes = null;
	const dirty = new WeakSet();

	function normalizeName( value ) {
		return value.replace( /_/g, ' ' ).trim().toLowerCase()
			.replace( /^(?:template|modèle)\s*:\s*/, '' ).replace( /\s+/g, ' ' );
	}

	function fieldInfo( node ) {
		if ( !node || !node.matches( 'input[type="text"], input:not([type]), input[type="url"], textarea' ) ||
			node.disabled || node.readOnly || !node.name ||
			!node.form || node.form.id !== 'pfForm' ||
			node.closest( '.multipleTemplateStarter' ) ) {
			return null;
		}
		const match = /^(.*?)((?:\[[^\]]+\])*)\[([^\]]+)\]$/.exec( node.name );
		if ( !match || !Object.prototype.hasOwnProperty.call( config.templates, normalizeName( match[ 1 ] ) ) ) {
			return null;
		}
		const field = aliases.get( match[ 3 ].trim() );
		return field ? {
			field,
			prefix: match[ 1 ] + match[ 2 ],
			root: node.closest( '.multipleTemplateInstance' ) || node.form
		} : null;
	}

	// Use the same literal mapping as the server. Never normalize a
	// citation, a passage locator, a link or arbitrary wikitext.
	function keyboardValue( value, field ) {
		if ( field === 'link' || !config.keyboard || /[{}<>|\[\]\x00-\x1f\x7f]/u.test( value ) ||
			value.includes( "''" ) || /(?:[a-z][a-z0-9+.-]*:\/\/|www\.|mailto:|\/\/)/i.test( value ) ||
			Array.from( value ).length > 1000 ) {
			return value;
		}
		const converted = Array.from( value, ( char ) =>
			Object.prototype.hasOwnProperty.call( config.keyboard, char ) ? config.keyboard[ char ] : char
		).join( '' );
		if ( converted === value ) {
			return value;
		}
		const trimmed = converted.replace( /^ +| +$/g, '' );
		return !trimmed || trimmed.includes( "''" ) || Array.from( trimmed ).length > 1000 ? value : trimmed;
	}

	function normalizeEditedField( node, notifyChange ) {
		const info = fieldInfo( node );
		if ( !info || !dirty.has( node ) ) {
			return;
		}
		dirty.delete( node );
		const value = keyboardValue( node.value, info.field );
		if ( value === node.value ) {
			return;
		}
		// A touch/click on an already rendered option can blur the field
		// before activating the option. Keep that panel until selection or
		// focus actually leaves it.
		if ( node === active && !panel ) {
			close();
		}
		applying = true;
		try {
			node.value = value;
			node.dispatchEvent( new Event( 'input', { bubbles: true } ) );
			if ( notifyChange ) {
				node.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			}
		} finally {
			applying = false;
		}
	}

	function stopRequest() {
		generation++;
		clearTimeout( timer );
		timer = null;
		if ( request && typeof request.abort === 'function' ) {
			request.abort();
		}
		request = null;
	}

	function removePanel() {
		if ( panel ) {
			panel.remove();
			panel = null;
		}
		options = [];
		selected = -1;
		if ( active && originalAttributes ) {
			Object.keys( originalAttributes ).forEach( ( name ) => {
				const value = originalAttributes[ name ];
				if ( value === null ) {
					active.removeAttribute( name );
				} else {
					active.setAttribute( name, value );
				}
			} );
			originalAttributes = null;
		}
	}

	function close() {
		stopRequest();
		removePanel();
		active = null;
	}

	function choose( record ) {
		const input = active;
		const info = fieldInfo( input );
		if ( !info ) {
			close();
			return;
		}
		const updates = [];
		Array.from( input.form.elements ).forEach( ( field ) => {
			const target = fieldInfo( field );
			if ( !target || target.prefix !== info.prefix || target.root !== info.root ) {
				return;
			}
			// No reusable URL was selected: keep the contributor's current link.
			if ( target.field === 'link' && ( typeof record.link !== 'string' || record.link === '' ) ) {
				return;
			}
			const value = typeof record[ target.field ] === 'string' ?
				keyboardValue( record[ target.field ], target.field ) : '';
			if ( field.value !== value ) {
				updates.push( { field, value } );
			}
		} );
		// Choosing a suggestion is explicit; never silently discard existing
		// metadata for another edition. The search field itself is expected to change.
		if ( updates.some( ( item ) => item.field !== input && item.field.value.trim() !== '' ) &&
			!window.confirm( mw.msg( 'wikidebates-bibliography-replace' ) ) ) {
			return;
		}
		close();
		applying = true;
		try {
			updates.forEach( ( item ) => {
				dirty.delete( item.field );
				item.field.value = item.value;
				// Let Page Forms summaries, conditional fields and draft recovery
				// observe the same events as an ordinary edit.
				item.field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				item.field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
		} finally {
			applying = false;
		}
		input.focus();
	}

	function selectOption( index ) {
		if ( !options.length || !active ) {
			return;
		}
		selected = ( index + options.length ) % options.length;
		options.forEach( ( option, i ) => {
			option.setAttribute( 'aria-selected', String( i === selected ) );
		} );
		active.setAttribute( 'aria-activedescendant', options[ selected ].id );
		if ( typeof options[ selected ].scrollIntoView === 'function' ) {
			options[ selected ].scrollIntoView( { block: 'nearest' } );
		}
	}

	function render( records, field ) {
		removePanel();
		if ( !active || !Array.isArray( records ) || !records.length ) {
			return;
		}
		panel = doc.createElement( 'div' );
		panel.id = 'wk-bibliography-suggestions';
		panel.className = 'wk-bibliography-suggestions';
		panel.setAttribute( 'role', 'listbox' );
		panel.setAttribute( 'aria-label', mw.msg( 'wikidebates-bibliography-suggestions' ) );

		records.forEach( ( record ) => {
			if ( !record || typeof record[ field ] !== 'string' || !record[ field ] ) {
				return;
			}
			const option = doc.createElement( 'button' );
			option.type = 'button';
			option.id = 'wk-bibliography-option-' + options.length;
			option.tabIndex = -1;
			option.className = 'wk-bibliography-option';
			option.setAttribute( 'role', 'option' );
			option.setAttribute( 'aria-selected', 'false' );
			const title = doc.createElement( 'span' );
			title.className = 'wk-bibliography-option-title';
			title.textContent = keyboardValue( record[ field ], field );
			option.appendChild( title );
			const details = [
				field === 'work' ? 'article' : 'work', 'authors', 'publisher', 'place',
				'date', 'volume', 'number'
			].filter( ( key ) => typeof record[ key ] === 'string' && record[ key ] !== '' )
				.map( ( key ) => keyboardValue( record[ key ], key ) );
			if ( details.length ) {
				const description = doc.createElement( 'span' );
				description.className = 'wk-bibliography-option-details';
				description.textContent = details.join( ' · ' );
				option.appendChild( description );
			}
			// Keep focus in the combobox on mouse selection. Touch/click still
			// uses native button activation; nothing submits the form.
			option.addEventListener( 'mousedown', ( event ) => event.preventDefault() );
			option.addEventListener( 'click', () => choose( record ) );
			option.wkReference = record;
			panel.appendChild( option );
			options.push( option );
		} );
		if ( !options.length ) {
			panel = null;
			return;
		}
		const anchor = active.closest( '.oo-ui-inputWidget, .inputSpan' ) || active;
		anchor.insertAdjacentElement( 'afterend', panel );
		originalAttributes = {};
		[ 'role', 'aria-autocomplete', 'aria-expanded', 'aria-controls', 'aria-activedescendant' ].forEach( ( name ) => {
			originalAttributes[ name ] = active.getAttribute( name );
		} );
		active.setAttribute( 'role', 'combobox' );
		active.setAttribute( 'aria-autocomplete', 'list' );
		active.setAttribute( 'aria-expanded', 'true' );
		active.setAttribute( 'aria-controls', panel.id );
	}

	doc.addEventListener( 'input', ( event ) => {
		if ( applying || event.isComposing ) {
			return;
		}
		const input = event.target;
		const info = fieldInfo( input );
		if ( info && info.field !== 'link' ) {
			dirty.add( input );
		}
		if ( !info || ![ 'work', 'article' ].includes( info.field ) ) {
			return;
		}
		// Do not attach a second autocompleter over an existing PF widget.
		if ( input !== active && ( input.getAttribute( 'role' ) === 'combobox' ||
			input.classList.contains( 'ui-autocomplete-input' ) ) ) {
			return;
		}
		if ( input !== active ) {
			close();
		} else {
			stopRequest();
			removePanel();
		}
		active = input;
		const query = input.value.trim();
		if ( Array.from( query ).length < 3 || Array.from( query ).length > 200 ) {
			return;
		}
		const serial = generation;
		timer = setTimeout( () => {
			timer = null;
			request = api.get( {
				action: 'wikidebatesbibliography',
				q: query,
				field: info.field,
				formatversion: 2
			} );
			request.done( ( data ) => {
				if ( generation !== serial || active !== input || !input.isConnected ||
					input.value.trim() !== query || doc.activeElement !== input ) {
					return;
				}
				render( data.wikidebatesbibliography && data.wikidebatesbibliography.results, info.field );
			} );
			// Manual entry remains available if the index or network is unavailable.
		}, 250 );
	} );

	doc.addEventListener( 'keydown', ( event ) => {
		if ( event.target !== active ) {
			return;
		}
		if ( event.key === 'Escape' || event.key === 'Tab' ) {
			if ( event.key === 'Escape' && panel ) {
				event.preventDefault();
			}
			close();
			return;
		}
		if ( !panel ) {
			return;
		}
		if ( event.key === 'ArrowDown' || event.key === 'ArrowUp' ) {
			event.preventDefault();
			selectOption( selected === -1 && event.key === 'ArrowUp' ? options.length - 1 :
				selected + ( event.key === 'ArrowDown' ? 1 : -1 ) );
		} else if ( event.key === 'Enter' && selected >= 0 ) {
			event.preventDefault();
			event.stopPropagation();
			choose( options[ selected ].wkReference );
		}
	}, true );

	doc.addEventListener( 'focusin', ( event ) => {
		if ( active && event.target !== active && !( panel && panel.contains( event.target ) ) ) {
			close();
		}
	} );
	doc.addEventListener( 'pointerdown', ( event ) => {
		if ( active && event.target !== active && !( panel && panel.contains( event.target ) ) ) {
			close();
		}
	} );
	doc.addEventListener( 'change', ( event ) => {
		if ( !applying ) {
			normalizeEditedField( event.target, false );
		}
	}, true );
	doc.addEventListener( 'submit', ( event ) => {
		close();
		if ( event.target.id === 'pfForm' ) {
			Array.from( event.target.elements ).forEach( ( node ) => normalizeEditedField( node, true ) );
		}
	}, true );
}() );
