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
	const select2Searches = new WeakMap();

	function normalizeName( value ) {
		return value.replace( /_/g, ' ' ).trim().toLowerCase()
			.replace( /^(?:template|modèle)\s*:\s*/, '' ).replace( /\s+/g, ' ' );
	}

	function fieldInfo( node ) {
		if ( !node || !node.matches( 'input[type="text"], input:not([type]), input[type="url"], textarea, select.pfTokens[multiple], select.pfComboBox:not([multiple])' ) ||
			node.disabled || node.readOnly || !node.name ||
			!node.form || node.form.id !== 'pfForm' ||
			node.closest( '.multipleTemplateStarter, .pf-removed-instance' ) ) {
			return null;
		}
		const select = node.matches( 'select' );
		// Respect existing-only choices, mappings and dependent fields.
		if ( select && ( node.getAttribute( 'existingvaluesonly' ) === 'true' ||
			node.hasAttribute( 'mappingproperty' ) || node.hasAttribute( 'mappingtemplate' ) ||
			( mw.config.get( 'wgPageFormsDependentFields' ) || [] ).some( ( pair ) =>
				pair[ 1 ] === ( node.getAttribute( 'origname' ) || node.name ) ) ) ) {
			return null;
		}
		const name = select && node.multiple ? node.name.replace( /\[\]$/, '' ) : node.name;
		const match = /^(.*?)((?:\[[^\]]+\])*)\[([^\]]+)\]$/.exec( name );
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

	function delimiter( node ) {
		return ( node.getAttribute( 'autocompletesettings' ) || '' ).split( ',' )[ 2 ] || ',';
	}

	function fieldValue( node ) {
		return node.matches( 'select[multiple]' ) ?
			Array.from( node.selectedOptions, ( option ) => option.value ).join( delimiter( node ) + ' ' ) : node.value;
	}

	function ensureOption( node, value ) {
		let option = Array.from( node.options ).find( ( item ) => item.value === value );
		if ( !option ) {
			option = new Option( value, value, false, false );
			node.appendChild( option );
		}
		return option;
	}

	function setFieldValue( node, value, field ) {
		if ( !node.matches( 'select' ) ) {
			node.value = value;
			return;
		}
		let values = value ? [ value ] : [];
		if ( node.multiple && field === 'authors' && value ) {
			const parts = value.split( delimiter( node ) ).map( ( part ) => part.trim() );
			const max = Number( node.getAttribute( 'maxvalues' ) ) || 0;
			// Separate author tokens only when the exact serialized value survives.
			if ( parts.every( Boolean ) && new Set( parts ).size === parts.length &&
				( !max || parts.length <= max ) && parts.join( delimiter( node ) + ' ' ) === value ) {
				values = parts;
			}
		}
		Array.from( node.options ).forEach( ( option ) => { option.selected = false; } );
		values.forEach( ( item ) => {
			const option = ensureOption( node, item );
			node.appendChild( option );
			option.selected = true;
		} );
		if ( !node.multiple ) {
			node.value = value;
			// Lazy Page Forms combobox initialization reads these attributes.
			node.setAttribute( 'data-value', value );
			node.setAttribute( 'data-label', value );
		}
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

	// A bare work name is a field value, not a request to replace the
	// bibliographic record. Also guard against a mixed-version API returning
	// article metadata for a work search.
	function isWorkNameOnly( record, field ) {
		return field === 'work' && (
			( typeof record.article === 'string' && record.article !== '' ) ||
			Object.keys( record ).every( ( key ) => key === 'work' )
		);
	}

	function applyReference( input, record ) {
		const info = fieldInfo( input );
		if ( !info ) {
			return false;
		}
		const nameOnly = isWorkNameOnly( record, info.field );
		const updates = [];
		Array.from( input.form.elements ).forEach( ( field ) => {
			if ( nameOnly && field !== input ) {
				return;
			}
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
			if ( fieldValue( field ) !== value ) {
				updates.push( { field, value, key: target.field } );
			}
		} );
		// Choosing a suggestion is explicit; never silently discard existing
		// metadata for another edition. The search field itself is expected to change.
		if ( updates.some( ( item ) => item.field !== input && fieldValue( item.field ).trim() !== '' ) &&
			!window.confirm( mw.msg( 'wikidebates-bibliography-replace' ) ) ) {
			return false;
		}
		close();
		applying = true;
		try {
			updates.forEach( ( item ) => {
				dirty.delete( item.field );
				setFieldValue( item.field, item.value, item.key );
				// Let Page Forms summaries, conditional fields and draft recovery
				// observe the same events as an ordinary edit.
				item.field.dispatchEvent( new Event( 'input', { bubbles: true } ) );
				item.field.dispatchEvent( new Event( 'change', { bubbles: true } ) );
			} );
		} finally {
			applying = false;
		}
		return true;
	}

	function choose( record ) {
		const input = active;
		if ( applyReference( input, record ) ) {
			input.focus();
		}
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

	function appendDescription( container, record, field ) {
		const title = doc.createElement( 'span' );
		title.className = 'wk-bibliography-option-title';
		title.textContent = keyboardValue( record[ field ], field );
		container.appendChild( title );
		if ( isWorkNameOnly( record, field ) ) {
			return;
		}
		const details = [
			...( field === 'article' ? [ 'work' ] : [] ), 'authors', 'publisher', 'place',
			'date', 'volume', 'number'
		].filter( ( key ) => typeof record[ key ] === 'string' && record[ key ] !== '' )
			.map( ( key ) => keyboardValue( record[ key ], key ) );
		if ( details.length ) {
			const description = doc.createElement( 'span' );
			description.className = 'wk-bibliography-option-details';
			description.textContent = details.join( ' · ' );
			container.appendChild( description );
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
			appendDescription( option, record, field );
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

	// Page Forms uses Select2 for token fields and comboboxes. Its visible
	// search input is nameless; the named select is the submitted control.
	// Use the existing widget, not a second autocomplete menu. Select2 4
	// dispatches opening before calling the data adapter's query method.
	function installSelect2Search( node, $ ) {
		const info = fieldInfo( node );
		const widget = $( node ).data( 'select2' );
		if ( !info || ![ 'work', 'article' ].includes( info.field ) || !widget ||
			select2Searches.has( widget ) || !widget.dataAdapter ||
			typeof widget.dataAdapter._normalizeItem !== 'function' ) {
			return;
		}
		const adapter = widget.dataAdapter;
		const nativeQuery = adapter.query.bind( adapter );
		const nativeTemplate = widget.options.get( 'templateResult' );
		const state = {
			serial: 0,
			timer: null,
			request: null,
			reset() {
				this.serial++;
				clearTimeout( this.timer );
				this.timer = null;
				const request = this.request;
				this.request = null;
				if ( request && typeof request.abort === 'function' ) {
					request.abort();
				}
			}
		};
		select2Searches.set( widget, state );
		widget.options.set( 'templateResult', ( item, container ) => {
			if ( !item.wkReference ) {
				return typeof nativeTemplate === 'function' ? nativeTemplate( item, container ) : item.text;
			}
			const label = doc.createElement( 'span' );
			label.className = 'wk-bibliography-select2-result';
			appendDescription( label, item.wkReference, info.field );
			return label;
		} );

		adapter.query = ( params, callback ) => {
			state.reset();
			const serial = state.serial;
			const term = ( params.term || '' ).trim();
			const current = () => state.serial === serial && node.isConnected &&
				$( node ).data( 'select2' ) === widget && widget.isOpen() && !!fieldInfo( node );
			const max = Number( widget.options.get( 'maximumSelectionLength' ) ) || 0;
			const separators = Array.from( widget.options.get( 'tokenSeparators' ) || [] );
			// Preserve the native token separator and maximum-value behavior.
			if ( ( max && node.selectedOptions.length >= max ) ||
				separators.some( ( separator ) => term.includes( separator ) ) ) {
				nativeQuery( params, ( result ) => {
					if ( current() ) {
						callback( result );
					}
				} );
				return;
			}
			// Cancel any old native AJAX transport left by a separator query.
			clearTimeout( adapter._queryTimeout );
			if ( adapter._request && typeof adapter._request.abort === 'function' ) {
				adapter._request.abort();
				adapter._request = null;
			}
			const publish = ( records ) => {
				if ( !current() ) {
					return;
				}
				const results = [];
				const choices = Array.isArray( records ) ? records : [];
				const sameName = choices.some( ( record ) => record &&
					typeof record[ info.field ] === 'string' && isWorkNameOnly( record, info.field ) &&
					keyboardValue( record[ info.field ], info.field ) === keyboardValue( term, info.field ) );
				// Free entry remains available for a partial query, a book or
				// an article. An identical name-only choice already does it.
				if ( term && !sameName ) {
					results.push( { id: term, text: term, wkManual: true, wkSerial: serial } );
				}
				choices.forEach( ( record, index ) => {
					if ( !record || typeof record[ info.field ] !== 'string' || !record[ info.field ] ) {
						return;
					}
					// Distinct editions can have identical titles. These IDs
					// exist only in the result list and are never submitted.
					let id = 'wk-bibliography-' + serial + '-' + index;
					while ( id === term || Array.from( node.options ).some( ( option ) => option.value === id ) ) {
						id += '-';
					}
					results.push( {
						id, text: keyboardValue( record[ info.field ], info.field ),
						wkReference: record, wkSerial: serial
					} );
				} );
				callback( { results: results.map( ( item ) => adapter._normalizeItem( item ) ) } );
			};
			// Render free entry immediately; a delayed response must not be
			// able to select a stale recommendation or commit the form.
			publish( [] );
			if ( Array.from( term ).length < 3 || Array.from( term ).length > 200 ) {
				return;
			}
			state.timer = setTimeout( () => {
				state.timer = null;
				if ( !current() ) {
					return;
				}
				const request = api.get( {
					action: 'wikidebatesbibliography', q: term, field: info.field, formatversion: 2
				} );
				state.request = request;
				request.done( ( data ) => {
					if ( state.request === request ) {
						state.request = null;
						publish( data.wikidebatesbibliography && data.wikidebatesbibliography.results );
					}
				} );
			}, 250 );
		};
	}

	/**
	 * Keep the remove control stationary until its native Select2 click.
	 * The mobile browser trace showed that mousedown moved focus to the
	 * inline search field and scrolled the page before mouseup, changing
	 * the click target to the token list instead of the removal control.
	 * Suppress that focus default and exclude the control from sorting.
	 * Never synthesize a click or replace Select2's unselect operation.
	 */
	function protectTokenRemoval( event, $ ) {
		const remove = event.target.closest && event.target.closest( '.select2-selection__choice__remove' );
		const span = remove && remove.closest( '.inputSpan' );
		const node = span && span.querySelector( 'select.pfTokens[multiple]' );
		if ( !node || !fieldInfo( node ) ) {
			return;
		}
		// In a touch context Chromium also sends compatibility mouse
		// events. Cancel only the primary mousedown default, not the
		// touch gesture or click, so the control receives its usual click.
		if ( event.type === 'mousedown' && event.button === 0 && event.cancelable ) {
			event.preventDefault();
		}
		const instance = $( node ).data( 'pfTokensInstance' );
		const sortable = instance && instance.sortable;
		// Respect newer/custom Page Forms implementations that already
		// configure a filter. Do not change any unrelated token widgets.
		if ( sortable && typeof sortable.option === 'function' && !sortable.option( 'filter' ) ) {
			sortable.option( 'filter', '.select2-selection__choice__remove' );
			sortable.option( 'preventOnFilter', false );
		}
	}

	function bindSelect2( $ ) {
		const selector = 'select.pfTokens, select.pfComboBox';
		[ 'pointerdown', 'touchstart', 'mousedown' ].forEach( ( type ) => {
			doc.addEventListener( type, ( event ) => protectTokenRemoval( event, $ ), true );
		} );
		$( doc ).on( 'select2:opening.wkBibliography', selector, function () {
			installSelect2Search( this, $ );
		} );
		$( doc ).on( 'select2:close.wkBibliography', selector, function () {
			const state = select2Searches.get( $( this ).data( 'select2' ) );
			if ( state ) {
				state.reset();
			}
		} );
		$( doc ).on( 'select2:selecting.wkBibliography', selector, function ( event ) {
			const info = fieldInfo( this );
			const data = event.params && event.params.args && event.params.args.data;
			if ( !data ) {
				return;
			}
			if ( data.wkReference ) {
				event.preventDefault();
			}
			if ( !info || applying ) {
				return;
			}
			if ( data.wkReference || data.wkManual ) {
				const state = select2Searches.get( $( this ).data( 'select2' ) );
				if ( !state || state.serial !== data.wkSerial ) {
					event.preventDefault();
					return;
				}
			}
			if ( data.wkReference ) {
				// The native widget must never store a synthetic result ID.
				event.preventDefault();
				if ( applyReference( this, data.wkReference ) ) {
					$( this ).select2( 'close' );
				}
				return;
			}
			// Ordinary manual values remain ordinary Select2 selections.
			// Normalize only the explicitly selected value, not old tokens.
			if ( typeof data.id === 'string' ) {
				const value = keyboardValue( data.id, info.field );
				if ( data.wkManual || value !== data.id ) {
					data.id = value;
					data.text = value;
					data.element = ensureOption( this, value );
				}
			}
		} );
		// The pinned PF fork has a legacy keyup handler that copies the
		// highlighted row's textContent on Tab. Bibliographic rows contain
		// metadata as well as a title: only Enter/click may select them.
		function tokenTab( event ) {
			if ( event.key !== 'Tab' || event.isComposing || !event.target.matches( '.select2-search__field' ) ) {
				return;
			}
			const span = event.target.closest( '.inputSpan' );
			const select = span && span.querySelector( 'select.pfTokens' );
			const widget = select && $( select ).data( 'select2' );
			if ( !widget || !select2Searches.has( widget ) ) {
				return;
			}
			if ( event.type === 'keydown' && widget.isOpen() ) {
				$( select ).select2( 'close' );
			} else if ( event.type === 'keyup' ) {
				event.stopPropagation();
			}
		}
		doc.addEventListener( 'keydown', tokenTab, true );
		doc.addEventListener( 'keyup', tokenTab, true );
	}

	if ( window.jQuery ) {
		bindSelect2( window.jQuery );
	}

	doc.addEventListener( 'input', ( event ) => {
		if ( applying || event.isComposing ) {
			return;
		}
		const input = event.target;
		if ( input.matches( 'select' ) ) {
			return;
		}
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
