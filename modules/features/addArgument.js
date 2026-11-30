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
	const reviewed = form.elements.reviewed;
	const announcement = document.getElementById( 'wk-addargument-announcement' );
	const api = new mw.Api();
	const cache = new Map();
	let timer = null;
	let request = null;
	let requestValue = '';
	let generation = 0;
	let composing = false;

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

	function setState( state ) {
		form.dataset.state = state;
		results.setAttribute( 'aria-busy', String( state === 'searching' ) );
		if ( create ) {
			create.classList.toggle( 'cdx-button--action-progressive', state !== 'similar' );
			create.classList.toggle( 'cdx-button--weight-primary', state !== 'similar' );
		}
	}

	function status( state ) {
		setState( state );
		const title = state === 'idle' ? '' : message( state );
		if ( announcement && announcement.textContent !== title ) {
			announcement.textContent = title;
		}
		if ( state === 'idle' ) {
			results.replaceChildren();
			return;
		}
		const panel = element( 'div', 'wk-addargument__status' );
		panel.dataset.state = state;
		panel.appendChild( element( 'p', 'wk-addargument__status-title', title ) );
		if ( [ 'exact', 'similar', 'no-results', 'search-failed' ].includes( state ) ) {
			panel.appendChild( element( 'p', 'wk-addargument__status-detail', message( state + '-detail' ) ) );
		}
		results.replaceChildren( panel );
	}

	function render( data, value ) {
		if ( reviewed ) {
			reviewed.value = data.searchAvailable ? value : '';
		}
		if ( create ) {
			create.disabled = data.status !== 'missing';
		}
		status( data.status === 'exact' ? ( data.exact ? 'exact' : 'self' ) :
			data.status === 'occupied' ? 'occupied' :
			data.status === 'invalid-title' ? 'invalid-title' :
			!data.searchAvailable ? 'search-failed' :
			data.similar.length ? 'similar' : 'no-results' );
		const items = data.exact ? [ data.exact ] : data.similar;
		if ( items.length ) {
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
				if ( attach && typeof item.selection === 'string' && /^[1-9][0-9]*:[1-9][0-9]*$/.test( item.selection ) ) {
					const button = element( 'button',
						'cdx-button cdx-button--action-progressive wk-addargument__button wk-addargument__button--candidate' +
						( data.exact ? ' cdx-button--weight-primary' : '' ), message( 'attach' ) );
					button.type = 'submit';
					button.setAttribute( 'form', attach.id );
					button.name = 'child';
					button.value = item.selection;
					button.setAttribute( 'aria-label', mw.msg( 'wikidebates-addargument-attach-label', item.title ) );
					li.appendChild( button );
				}
				list.appendChild( li );
			} );
			results.appendChild( list );
		}
	}

	function search( manual = false ) {
		const value = input.value.trim();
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
		if ( create ) {
			create.disabled = value === '';
		}
		if ( attach ) {
			attach.elements.q.value = value;
		}
		// Never leave actionable candidates from the previous title visible.
		const words = value.match( /[\p{L}\p{N}]+/gu ) || [];
		if ( composing || !value ) {
			status( 'idle' );
			return;
		}
		if ( !manual && ( value.length < 15 || words.length < 3 ) ) {
			status( 'short' );
			return;
		}
		status( 'searching' );
		const current = generation;
		const run = () => {
			if ( cache.has( value ) ) {
				render( cache.get( value ), value );
				return;
			}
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
				if ( data.searchAvailable ) {
					if ( cache.size >= 20 ) {
						cache.delete( cache.keys().next().value );
					}
					cache.set( value, data );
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
			timer = setTimeout( run, 700 );
		}
	}
	if ( create && !input.value.trim() ) {
		create.disabled = true;
	}
	input.addEventListener( 'compositionstart', () => {
		composing = true;
		stop();
		if ( reviewed ) {
			reviewed.value = '';
		}
		status( 'idle' );
	} );
	input.addEventListener( 'compositionend', () => {
		composing = false;
		search();
	} );
	input.addEventListener( 'input', () => search() );
	// Keep the native GET creation handoff and POST attachment untouched.
	// Without JS the search button still performs the original GET request.
	form.addEventListener( 'submit', ( event ) => {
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
