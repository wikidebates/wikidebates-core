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
	const api = new mw.Api();
	const cache = new Map();
	let timer = null;
	let request = null;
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

	function paragraph( key ) {
		const p = document.createElement( 'p' );
		p.textContent = mw.msg( 'wikidebates-addargument-' + key );
		results.replaceChildren( p );
	}

	function render( data, value ) {
		if ( reviewed ) {
			reviewed.value = data.searchAvailable ? value : '';
		}
		if ( create ) {
			create.disabled = data.status !== 'missing';
		}
		if ( data.status === 'invalid-title' ) {
			results.replaceChildren();
			return;
		}
		paragraph( data.status === 'exact' ? 'exact' :
			data.status === 'occupied' ? 'occupied' :
			!data.searchAvailable ? 'search-failed' :
			data.similar.length ? 'similar' : 'no-results' );
		const items = data.exact ? [ data.exact ] : data.similar;
		if ( items.length ) {
			const list = document.createElement( 'ul' );
			items.forEach( ( item ) => {
				const li = document.createElement( 'li' );
				const a = document.createElement( 'a' );
				a.textContent = item.title;
				a.href = mw.util.getUrl( item.title );
				li.appendChild( a );
				if ( attach && typeof item.selection === 'string' && /^[1-9][0-9]*:[1-9][0-9]*$/.test( item.selection ) ) {
					const button = document.createElement( 'button' );
					button.type = 'submit';
					button.setAttribute( 'form', attach.id );
					button.name = 'child';
					button.value = item.selection;
					button.textContent = mw.msg( 'wikidebates-addargument-attach' );
					button.setAttribute( 'aria-label', mw.msg( 'wikidebates-addargument-attach-label', item.title ) );
					li.append( ' ', button );
				}
				list.appendChild( li );
			} );
			results.appendChild( list );
		}
	}

	function search() {
		stop();
		const value = input.value.trim();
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
		results.replaceChildren();
		const words = value.match( /[\p{L}\p{N}]+/gu ) || [];
		if ( composing || value.length < 15 || words.length < 3 ) {
			results.replaceChildren();
			return;
		}
		const current = generation;
		timer = setTimeout( () => {
			if ( cache.has( value ) ) {
				render( cache.get( value ), value );
				return;
			}
			paragraph( 'searching' );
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
					paragraph( 'search-failed' );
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
					paragraph( 'search-failed' );
				}
			} );
		}, 700 );
	}
	input.addEventListener( 'compositionstart', () => {
		composing = true;
		stop();
	} );
	input.addEventListener( 'compositionend', () => {
		composing = false;
		search();
	} );
	input.addEventListener( 'input', search );
	// The explicit form submission works without JS and checks short titles.
	form.addEventListener( 'submit', stop );
	if ( attach ) {
		attach.addEventListener( 'submit', stop );
	}
}() );
