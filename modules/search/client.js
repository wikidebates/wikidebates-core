'use strict';

// Both skins share the transport and validation. Native components own rendering.
const TIMEOUT_MS = 1200;

function supports( query ) {
	return typeof query === 'string' && query.length <= 255 &&
		/^[\p{L}\p{M}\p{N}\p{Zs}\p{Pd}'’.,!?]+$/u.test( query ) &&
		( query.match( /[\p{L}\p{N}]/gu ) || [] ).length >= 2 &&
		!/\b(?:AND|OR|NOT)\b/u.test( query ) && !/(?:^|\s)-\S/u.test( query );
}

function decode( data, limit ) {
	const result = data && data.wikidebatesgroupedcompletion;
	if ( !result || result.status !== 'ok' ) {
		throw new Error( 'Grouped completion unavailable' );
	}
	const rows = [];
	const seen = new Set();
	for ( const group of [ 'debates', 'arguments' ] ) {
		const items = result[ group ];
		if ( !Array.isArray( items ) || items.length > limit ) {
			throw new Error( 'Invalid completion group' );
		}
		for ( const item of items ) {
			if ( !item || !Number.isSafeInteger( item.page_id ) || item.page_id <= 0 ||
				seen.has( item.page_id ) || typeof item.title !== 'string' ||
				!item.title.trim() || item.title.length > 255 || /[\x00-\x1f\x7f]/.test( item.title ) ) {
				throw new Error( 'Invalid completion item' );
			}
			seen.add( item.page_id );
			rows.push( { id: item.page_id, title: item.title, group: group } );
		}
	}
	return rows;
}

function label( group ) {
	return mw.msg( group === 'debates' ? 'wikidebates-native-search-debate-item' : 'wikidebates-native-search-argument-item' );
}

// Never start the native fallback after cancellation. No cached query results
// or second request on a successful, nonempty grouped response.
function search( query, limit, api, fallback, adapt ) {
	let active = null;
	let cancelled = false;
	let rejectRequest;
	const fetch = new Promise( ( resolve, reject ) => {
		rejectRequest = reject;
		function useNative() {
			if ( cancelled ) {
				return;
			}
			try {
				active = fallback();
				Promise.resolve( active.fetch ).then( resolve, reject );
			} catch ( error ) {
				reject( error );
			}
		}
		if ( !supports( query ) || !Number.isInteger( limit ) || limit < 1 || limit > 10 ) {
			useNative();
			return;
		}
		try {
			const xhr = api.get( {
				action: 'wikidebatesgroupedcompletion',
				q: query,
				limit: limit,
				formatversion: 2
			}, { timeout: TIMEOUT_MS } );
			active = { abort: () => xhr.abort() };
			Promise.resolve( xhr ).then( ( data ) => {
				if ( cancelled ) {
					return;
				}
				try {
					const rows = decode( data, limit );
					if ( !rows.length ) {
						useNative();
						return;
					}
					resolve( adapt( rows ) );
				} catch ( error ) {
					useNative();
				}
			}, useNative );
		} catch ( error ) {
			useNative();
		}
	} );
	return {
		fetch: fetch,
		abort: () => {
			if ( cancelled ) {
				return;
			}
			cancelled = true;
			rejectRequest( new Error( 'Search cancelled' ) );
			if ( active ) {
				active.abort();
			}
		}
	};
}

function vector( query, limit, fallback, generateUrl ) {
	if ( !Number.isInteger( limit ) || limit < 1 || limit > 20 || !supports( query ) ) {
		return fallback();
	}
	return search( query, Math.ceil( limit / 2 ), new mw.Api(), fallback, ( rows ) => ( {
		query: query,
		results: rows.slice( 0, limit ).map( ( row ) => ( {
			id: row.id,
			value: row.id,
			label: row.title,
			key: row.title.replace( / /g, '_' ),
			title: row.title,
			description: label( row.group ),
			url: generateUrl( { title: row.title } )
		} ) )
	} ) );
}

function mobile( query, api, nativeSearch, getPage ) {
	if ( !supports( query ) ) {
		return nativeSearch();
	}
	const request = search( query, 5, api, () => {
		const xhr = nativeSearch();
		return { fetch: xhr, abort: () => xhr.abort() };
	}, ( rows ) => ( {
		query: query,
		results: rows.map( ( row, index ) => getPage( query, {
			pageid: row.id,
			title: row.title,
			index: index + 1,
			description: label( row.group )
		} ) )
	} ) );
	// MobileFrontend's SearchOverlay requires a jQuery promise with abort().
	const deferred = $.Deferred();
	request.fetch.then( ( data ) => { deferred.resolve( data ); }, ( error ) => { deferred.reject( error ); } );
	return deferred.promise( { abort: request.abort } );
}

module.exports = { supports, search, vector, mobile };
