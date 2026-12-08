/* Page-reading response pool. No wikitext expansion code. */
( function () {
	'use strict';

	var W = window;
	var WK = W.Wikidebates || ( W.Wikidebates = {} );
	if ( WK.wkPageParseCache ) return;
	var wkGetApi = WK.parseShared.getApi;
	var wkCacheGetLRU = WK.parseShared.getLRU;
	var wkCacheSetLRU = WK.parseShared.setLRU;

	var wkReadingEndpointUnavailable = false;
	var wkPageParseCache = new Map();
	var wkPageParseInFlight = new Map();
	var wkPageParseQueue = [];
	var wkPageParseActive = 0;
	var wkPagePrefetchActive = 0;
	var wkPageParsePumping = false;
	var WK_PAGE_PARSE_CONCURRENCY = 2;
	var WK_PAGE_PREFETCH_CONCURRENCY = 1;
	var WK_PAGE_PARSE_CACHE_MAX = 50;

	function wkPageParseKey( params ) {
		return JSON.stringify( Object.keys( params ).sort().map( function ( key ) {
			return [ key, params[ key ] ];
		} ) );
	}

	/* Foreground, sibling prefetch and swipe preview share the same promise. */
	function wkParsePage( params, options ) {
		var key = wkPageParseKey( params );
		var cached = wkCacheGetLRU( wkPageParseCache, key );
		if ( cached !== null ) {
			return jQuery.Deferred().resolve( cached ).promise();
		}
		var prefetch = !!( options && options.prefetch );
		var job = wkPageParseInFlight.get( key );
		if ( job ) {
			// A click promotes the queued request instead of downloading it twice.
			if ( !prefetch ) job.prefetch = false;
			wkPageParsePump();
			return job.promise;
		}
		job = {
			key: key, params: Object.assign( {}, params ), prefetch: prefetch,
			deferred: jQuery.Deferred(), startedAsPrefetch: false, finished: false
		};
		job.promise = job.deferred.promise();
		// Register before dispatch, including for synchronously settled API doubles.
		wkPageParseInFlight.set( key, job );
		wkPageParseQueue.push( job );
		wkPageParsePump();
		return job.promise;
	}

	function wkPageParseFinish( job, success, context, args ) {
		if ( job.finished ) return;
		job.finished = true;
		wkPageParseInFlight.delete( job.key );
		wkPageParseActive--;
		if ( job.startedAsPrefetch ) wkPagePrefetchActive--;
		try {
			var data = args[ 0 ];
			if ( success ) {
				if ( data && ( data.parse || data.reading ) ) {
					wkCacheSetLRU( wkPageParseCache, WK_PAGE_PARSE_CACHE_MAX, job.key, data );
				}
				job.deferred.resolveWith( context, args );
				if ( data && ( data.parse || data.reading ) ) mw.hook( 'wikidebates.pageParsed' ).fire( job.key );
			} else {
				job.deferred.rejectWith( context, args );
			}
		} finally {
			wkPageParsePump();
		}
	}

	function wkPageParseStart( job ) {
		wkPageParseActive++;
		job.startedAsPrefetch = job.prefetch;
		if ( job.startedAsPrefetch ) wkPagePrefetchActive++;
		var request;
		try {
			request = wkPageParseRequest( job.params );
		} catch ( error ) {
			wkPageParseFinish( job, false, null, [ 'http', { exception: error } ] );
			return;
		}
		request.done( function () {
			wkPageParseFinish( job, true, this, arguments );
		} ).fail( function () {
			wkPageParseFinish( job, false, this, arguments );
		} );
	}

	function wkPageParsePump() {
		if ( wkPageParsePumping ) return;
		wkPageParsePumping = true;
		try {
			while ( wkPageParseActive < WK_PAGE_PARSE_CONCURRENCY && wkPageParseQueue.length ) {
				var index = wkPageParseQueue.findIndex( function ( job ) { return !job.prefetch; } );
				if ( index === -1 ) {
					// Leave one slot available to a reader even during background work.
					if ( wkPagePrefetchActive >= WK_PAGE_PREFETCH_CONCURRENCY ) break;
					index = 0;
				}
				wkPageParseStart( wkPageParseQueue.splice( index, 1 )[ 0 ] );
			}
		} finally {
			wkPageParsePumping = false;
		}
	}

	function wkCancelPagePrefetch( keepKeys ) {
		var keep = new Set( keepKeys || [] );
		var cancelled = [];
		wkPageParseQueue = wkPageParseQueue.filter( function ( job ) {
			if ( !job.prefetch || keep.has( job.key ) ) return true;
			wkPageParseInFlight.delete( job.key );
			cancelled.push( job );
			return false;
		} );
		// Never abort an active request or a request promoted by another consumer.
		cancelled.forEach( function ( job ) {
			job.deferred.reject( 'wikidebates-prefetch-cancelled' );
		} );
	}

	function wkPageParseRequest( params ) {
		var useFragment = mw.config.get( 'wgWikidebatesReadingFragments' ) !== false && !wkReadingEndpointUnavailable &&
			params.action === 'parse' && params.page && params.prop === 'text' &&
			params.formatversion === 2 && params.usearticle === 1 && params.redirects === 1 &&
			( !params.useskin || params.useskin === 'vector' || params.useskin === 'minerva' ) &&
			Object.keys( params ).every( function ( name ) {
				return [ 'action', 'page', 'prop', 'useskin', 'uselang', 'formatversion', 'usearticle', 'redirects' ].indexOf( name ) !== -1;
			} );
		var requestParams = useFragment ? {
			action: 'wikidebatesreading', page: params.page, useskin: params.useskin || 'vector',
			uselang: params.uselang, formatversion: 2
		} : params;
		var request = wkGetApi().get( requestParams );
		if ( useFragment ) {
			request = request.then( function ( data ) {
				if ( !data || !data.wikidebatesreading || typeof data.wikidebatesreading.html !== 'string' ) {
					return jQuery.Deferred().reject( 'invalid-reading-response' ).promise();
				}
				return { reading: data.wikidebatesreading };
			}, function ( code, details ) {
				var error = details && details.error;
				if ( code === 'unknown_action' || ( code === 'badvalue' && error &&
					( error.parameter === 'action' || /action.*wikidebatesreading/.test( error.info || '' ) ) ) ) {
					// A rolling deployment can briefly route to an older backend.
					wkReadingEndpointUnavailable = true;
					return wkGetApi().get( params );
				}
				return jQuery.Deferred().reject( code, details ).promise();
			} );
		}
		return request;
	}

	WK.wkParsePage = wkParsePage;
	WK.wkCancelPagePrefetch = wkCancelPagePrefetch;
	WK.wkPageParseCache = {
		key: wkPageParseKey,
		get: function ( key ) { return wkCacheGetLRU( wkPageParseCache, key ); },
		// Explicit retry may discard an unusable response without cancelling shared work.
		remove: function ( key ) { wkPageParseCache.delete( key ); },
		// Diagnostic reads must not change which response is evicted next.
		state: function ( key ) {
			return wkPageParseCache.has( key ) ? 'response' :
				( wkPageParseInFlight.has( key ) ? 'pending' : 'network' );
		},
		stats: function () {
			var codeUnits = 0;
			wkPageParseCache.forEach( function ( data ) {
				var text = data.reading ? data.reading.html : ( data.parse.text || '' );
				codeUnits += ( typeof text === 'string' ? text : ( text[ '*' ] || '' ) ).length;
			} );
			return { entries: wkPageParseCache.size, htmlCodeUnits: codeUnits };
		}
	};

}() );
