( function () {
	'use strict';

	const form = document.getElementById( 'wk-addargument-form' );
	const input = document.getElementById( 'wk-addargument-query' );
	const results = document.getElementById( 'wk-addargument-results' );
	if ( !form || !input || !results ) {
		return;
	}
	const attach = document.getElementById( 'wk-addargument-attach' );
	const create = document.getElementById( 'wk-addargument-create' );
	const createWidget = create && create.closest( '.oo-ui-buttonInputWidget' );
	const createLabel = create && create.querySelector( '.oo-ui-labelElement-label' );
	const candidateTemplate = document.getElementById( 'wk-addargument-candidate-button' );
	const reviewed = form.elements.reviewed;
	const announcement = document.getElementById( 'wk-addargument-announcement' );
	const api = new mw.Api();
	const cache = new Map();
	let timer = null;
	let request = null;
	let requestValue = '';
	let generation = 0;
	let composing = false;
	// Avoid repeating requests and DOM writes for edits that do not change
	// the trimmed query (for example a trailing space).
	let lastValue = input.value.trim();

	function stop() {
		generation++;
		clearTimeout( timer );
		if ( request ) {
			request.abort();
			request = null;
		}
	}

	function message( key ) {
		return mw.msg( 'wikidebates-addargument-' + key );
	}

	function element( tag, className, text ) {
		const node = document.createElement( tag );
		node.className = className;
		if ( text !== undefined ) {
			node.textContent = text;
		}
		return node;
	}

	function setCreateDisabled( disabled ) {
		if ( !create ) {
			return;
		}
		create.disabled = disabled;
		create.tabIndex = disabled ? -1 : 0;
		if ( createWidget ) {
			createWidget.classList.toggle( 'oo-ui-widget-disabled', disabled );
			createWidget.classList.toggle( 'oo-ui-widget-enabled', !disabled );
			if ( disabled ) {
				createWidget.setAttribute( 'aria-disabled', 'true' );
				create.setAttribute( 'aria-disabled', 'true' );
			} else {
				createWidget.removeAttribute( 'aria-disabled' );
				create.removeAttribute( 'aria-disabled' );
			}
		}
	}

	function setState( state ) {
		if ( form.dataset.state === state ) {
			return;
		}
		form.dataset.state = state;
		results.setAttribute( 'aria-busy', String( state === 'searching' ) );
		if ( createWidget ) {
			createWidget.classList.toggle( 'oo-ui-flaggedElement-progressive', state !== 'similar' );
			createWidget.classList.toggle( 'oo-ui-flaggedElement-primary', state !== 'similar' );
		}
		if ( createLabel ) {
			const label = message( state === 'similar' ? 'create' : 'continue' );
			if ( createLabel.textContent !== label ) {
				createLabel.textContent = label;
			}
		}
	}

	function status( state ) {
		setState( state );
		const title = state === 'idle' ? '' : message( state );
		if ( announcement && announcement.textContent !== title ) {
			announcement.textContent = title;
		}
		if ( state === 'idle' ) {
			if ( results.firstChild ) {
				results.replaceChildren();
			}
			return;
		}
		const panel = element( 'div', 'wk-addargument__status' );
		panel.dataset.state = state;
		panel.appendChild( element( 'p', 'wk-addargument__status-title', title ) );
		results.replaceChildren( panel );
	}

	function render( data, value ) {
		if ( reviewed ) {
			reviewed.value = data.searchAvailable ? value : '';
		}
		setCreateDisabled( data.status !== 'missing' );
		status( data.status === 'exact' ? ( data.exact ? 'exact' : 'self' ) :
			data.status === 'occupied' ? 'occupied' :
			data.status === 'invalid-title' ? 'invalid-title' :
			!data.searchAvailable ? 'search-failed' :
			data.similar.length ? 'similar' : 'no-results' );
		const items = data.exact ? [ data.exact ] : data.similar;
		if ( items.length ) {
			results.appendChild( candidateList( items, Boolean( data.exact ) ) );
		}
		if ( form.dataset.state === 'similar' && Array.isArray( data.additionalSimilar ) && data.additionalSimilar.length ) {
			const details = element( 'details', 'wk-addargument__additional' );
			details.appendChild( element( 'summary', 'wk-addargument__additional-summary',
				mw.msg( 'wikidebates-addargument-additional', data.additionalSimilar.length ) ) );
			details.appendChild( candidateList( data.additionalSimilar, false ) );
			results.appendChild( details );
		}
	}

	function candidateList( items, exact ) {
		const list = element( 'ul', 'wk-addargument__list' );
		items.forEach( ( item ) => {
			const li = element( 'li', 'wk-addargument__candidate' );
			const a = element( 'a', 'wk-addargument__candidate-title', item.title );
			a.href = mw.util.getUrl( item.title );
			a.target = '_blank';
			a.rel = 'noopener';
			const label = mw.msg( 'wikidebates-addargument-consult-label', item.title );
			a.setAttribute( 'aria-label', label );
			a.title = label;
			li.appendChild( a );
			if ( attach && candidateTemplate && typeof item.selection === 'string' && /^[1-9][0-9]*:[1-9][0-9]*$/.test( item.selection ) ) {
				const widget = candidateTemplate.content.firstElementChild.cloneNode( true );
				const button = widget.querySelector( 'button' );
				widget.classList.toggle( 'oo-ui-flaggedElement-primary', exact );
				button.type = 'submit';
				button.name = 'child';
				button.setAttribute( 'form', attach.id );
				button.value = item.selection;
				button.setAttribute( 'aria-label', mw.msg( 'wikidebates-addargument-attach-label', item.title ) );
				li.appendChild( widget );
			}
			list.appendChild( li );
		} );
		return list;
	}

	function search( manual = false ) {
		const value = input.value.trim();
		if ( !manual && value === lastValue ) {
			return;
		}
		lastValue = value;
		// An explicit search can skip the debounce or refresh a completed result,
		// but must not duplicate a request already running for the same title.
		if ( manual && request && requestValue === value ) {
			return;
		}
		stop();
		if ( manual ) {
			cache.delete( value );
		}
		if ( reviewed ) {
			reviewed.value = '';
		}
		setCreateDisabled( value === '' || composing );
		if ( attach ) {
			attach.elements.q.value = value;
		}
		// Never leave actionable candidates from the previous title visible.
		const words = value.match( /[\p{L}\p{N}]+/gu ) || [];
		if ( composing || !value || ( !manual && ( value.length < 15 || words.length < 3 ) ) ) {
			status( 'idle' );
			return;
		}
		const cached = cache.get( value );
		if ( cached && cached.expires > Date.now() ) {
			render( cached.data, value );
			return;
		}
		cache.delete( value );
		const current = generation;
		const run = () => {
			status( 'searching' );
			requestValue = value;
			request = api.get( {
				action: 'wikidebatesargumentcandidates',
				parent: form.elements.parent.value,
				relation: form.elements.relation.value,
				q: value,
				formatversion: 2
			} );
			request.done( ( response ) => {
				if ( current !== generation ) {
					return;
				}
				request = null;
				const data = response.wikidebatesargumentcandidates;
				if ( !data || !Array.isArray( data.similar ) ) {
					status( 'search-failed' );
					return;
				}
				if ( data.searchAvailable && data.cacheable !== false ) {
					if ( cache.size >= 20 ) {
						cache.delete( cache.keys().next().value );
					}
					// Limit stale suggestions after a change to the live argument index.
					cache.set( value, { data: data, expires: Date.now() + 60000 } );
				}
				render( data, value );
			} ).fail( () => {
				if ( current === generation ) {
					request = null;
					status( 'search-failed' );
				}
			} );
		};
		if ( manual ) {
			run();
		} else {
			// Remove stale actions immediately, but show loading only during
			// the actual request, not while the contributor is still typing.
			status( 'idle' );
			timer = setTimeout( run, 700 );
		}
	}
	if ( !input.value.trim() ) {
		setCreateDisabled( true );
	}
	input.addEventListener( 'compositionstart', () => {
		composing = true;
		stop();
		setCreateDisabled( true );
		if ( reviewed ) {
			reviewed.value = '';
		}
		status( 'idle' );
	} );
	input.addEventListener( 'compositionend', () => {
		composing = false;
		lastValue = null;
		search();
	} );
	input.addEventListener( 'input', () => search() );
	// Keep the native GET creation handoff and POST attachment untouched.
	// Without JS the search button still performs the original GET request.
	form.addEventListener( 'submit', ( event ) => {
		if ( composing ) {
			event.preventDefault();
			return;
		}
		if ( create && event.submitter === create ) {
			stop();
			return;
		}
		event.preventDefault();
		search( true );
	} );
	if ( attach ) {
		attach.addEventListener( 'submit', stop );
	}
}() );
