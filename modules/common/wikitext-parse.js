/* On-demand wikitext, map and hover pool. */
( function () {
	'use strict';

	var W = window;
	var WK = W.Wikidebates || ( W.Wikidebates = {} );
	if ( WK.wkParseWikitext ) return;
	var wkGetApi = WK.parseShared.getApi;
	var wkCacheGetLRU = WK.parseShared.getLRU;
	var wkCacheSetLRU = WK.parseShared.setLRU;

	var WK_PARSE_CONCURRENCY = 2;

	var WK_PARSE_CACHE_MAX = {
		bc: 80,
		arg: 160,
		hover: 120,
		def: 80
	};

	var wkParseCacheBC = new Map();
	var wkParseCacheArg = new Map();
	var wkParseCacheHover = new Map();
	var wkParseCacheDef = new Map();

	var wkParseInFlight = new Map();
	var wkParseQueue = [];
	var wkParseActive = 0;
	var wkParseActiveMap = 0;
	var WK_MAP_CACHE_TTL_MS = 60000;
	var WK_WIKIPEDIA_CACHE_TTL_MS = 300000;
	var wkParsePumping = false;
	var WK_PARSE_FAIL_TTL_MS = 15000;
	var WK_PARSE_FAIL_MAX = 128;
	var wkParseFailUntil = new Map();

	// Explicit clicks outrank speculative hover work only while queued.
	// Running requests are never aborted; FIFO is retained within a priority.
	var WK_PARSE_PRIORITY = {
		latest: 0,
		bc: 1,
		arg: 2,
		def: 3,
		hover: 4
	};

	function wkGetBucketCache( bucket ) {
		if ( bucket === 'bc' ) return wkParseCacheBC;
		if ( bucket === 'arg' ) return wkParseCacheArg;
		if ( bucket === 'hover' ) return wkParseCacheHover;
		return wkParseCacheDef;
	}

	function wkIsMapQuery( bucket, text ) {
		return bucket === 'hover' && text.indexOf( '{{#argumentmap:render|' ) === 0;
	}

	function wkIsWikipediaQuery( bucket, text ) {
		return bucket === 'hover' && text.indexOf( 'wikipedia-preview:' ) === 0;
	}

	function wkCachedParse( bucket, text, language ) {
		if ( bucket === 'latest' ) return null;
		var cache = wkGetBucketCache( bucket );
		var key = JSON.stringify( [ language, text ] );
		var cached = wkCacheGetLRU( cache, key );
		if ( cached === null || ( !wkIsMapQuery( bucket, text ) && !wkIsWikipediaQuery( bucket, text ) ) ) return cached;
		if ( cached.expires <= Date.now() ) {
			cache.delete( key );
			return null;
		}
		return cached.html;
	}

	function wkGetCachedMap( text ) {
		return wkCachedParse( 'hover', text, mw.config.get( 'wgUserLanguage' ) );
	}

	function wkGetCachedWikipedia( text ) {
		return wkCachedParse( 'hover', text, mw.config.get( 'wgUserLanguage' ) );
	}

	// A repeated hover can subscribe immediately to work already dispatched.
	// This is a read-only lookup: no enqueue, promotion, or network request.
	function wkGetActiveHover( text ) {
		var cacheKey = JSON.stringify( [ mw.config.get( 'wgUserLanguage' ), text ] );
		return wkParseInFlight.get( JSON.stringify( [ 'hover', cacheKey ] ) );
	}

	function wkGetActiveMap( text ) {
		var job = wkGetActiveHover( text );
		return job && job.isMap && job.started ? job.promise : null;
	}

	function wkGetActiveWikipedia( text ) {
		var job = wkGetActiveHover( text );
		return job && job.wikipediaPreview && job.started ? job.promise : null;
	}

	function wkPruneParseFailures() {
		var now = Date.now();
		wkParseFailUntil.forEach( function ( until, key ) {
			if ( until <= now ) wkParseFailUntil.delete( key );
		} );
	}

	function wkFailIsHot( key ) {
		wkPruneParseFailures();
		return wkParseFailUntil.has( key );
	}

	function wkFailTouch( key ) {
		wkPruneParseFailures();
		// Bound failed requests only, never the reader's successful fragments.
		wkCacheSetLRU( wkParseFailUntil, WK_PARSE_FAIL_MAX, key, Date.now() + WK_PARSE_FAIL_TTL_MS );
	}

	function wkParseCancel( bucket, wikitext ) {
		var keyLocal = String( wikitext || '' );
		bucket = bucket || 'def';

		// Leaving a hover cancels every queued language variant, never active work.
		for ( var i = wkParseQueue.length - 1; i >= 0; i-- ) {
			var job = wkParseQueue[ i ];
			if ( job.bucket !== bucket || job.keyLocal !== keyLocal ) continue;
			wkParseQueue.splice( i, 1 );
			job.finished = true;
			if ( wkParseInFlight.get( job.inFlightKey ) === job ) wkParseInFlight.delete( job.inFlightKey );
			job.reject( new Error( 'wkParse:cancelled' ) );
		}
	}

	function wkParseWikitext( wikitext, bucket, options ) {
		bucket = bucket || 'def';

		// Recent changes must not reuse the browser's tooltip data cache.
		var keyLocal = String( wikitext || '' );
		var language = mw.config.get( 'wgUserLanguage' );
		// Native recent-portal requests share the existing concurrency and retry
		// pool, but cannot reuse HTML from another route or a success cache.
		var recentDebates = options && options.recentDebates;
		if ( recentDebates && bucket !== 'latest' ) return Promise.reject( new Error( 'wkParse:invalid-recent-bucket' ) );
		var cacheKey = JSON.stringify( recentDebates ? [ language, recentDebates.mode, recentDebates.ids ] : [ language, keyLocal ] );
		var inFlightKey = JSON.stringify( recentDebates ? [ bucket, cacheKey, 'recent-debates' ] : [ bucket, cacheKey ] );

		var cached = wkCachedParse( bucket, keyLocal, language );
		if ( cached !== null ) return Promise.resolve( cached );
		// Explicit user retries must not be blocked by the 15-second failure throttle.
		// Background and speculative requests still respect the throttle.
		if ( options && options.retry === true ) wkParseFailUntil.delete( inFlightKey );
		if ( wkFailIsHot( inFlightKey ) ) return Promise.reject( new Error( 'wkParse:fail-cached' ) );
		if ( wkParseInFlight.has( inFlightKey ) ) return wkParseInFlight.get( inFlightKey ).promise;

		var job = {
			inFlightKey: inFlightKey, keyLocal: keyLocal, cacheKey: cacheKey,
			bucket: bucket, language: language, finished: false,
			isMap: wkIsMapQuery( bucket, keyLocal ), map: options && options.map,
			linkPreview: options && options.linkPreview,
			wikipediaPreview: options && options.wikipediaPreview,
			recentDebates: recentDebates ? { mode: recentDebates.mode, ids: recentDebates.ids } : null
		};
		job.promise = new Promise( function ( resolve, reject ) {
			job.resolve = resolve;
			job.reject = reject;
		} );
		// Register before dispatch. Cleanup is synchronous, not a later finally
		// that could delete a replacement submitted immediately after cancellation.
		wkParseInFlight.set( inFlightKey, job );
		wkParseQueue.push( job );
		wkParsePump();
		return job.promise;
	}

	function wkParseQueuePickNext() {
		if ( !wkParseQueue.length ) return null;

		var bestIdx = -1;
		var bestPri = 999;

		for ( var i = 0; i < wkParseQueue.length; i++ ) {
			var job = wkParseQueue[ i ];
			if ( !job || ( job.isMap && wkParseActiveMap >= 1 ) ) continue;

			var b = job.bucket || 'def';
			var pri = ( typeof WK_PARSE_PRIORITY[ b ] === 'number' ) ? WK_PARSE_PRIORITY[ b ] : WK_PARSE_PRIORITY.def;

			if ( pri < bestPri ) {
				bestPri = pri;
				bestIdx = i;
				if ( bestPri === 0 ) break;
			}
		}

		if ( bestIdx < 0 ) return null;

		return wkParseQueue.splice( bestIdx, 1 )[ 0 ];
	}

	function wkParseFinish( job, success, value ) {
		if ( job.finished ) return;
		job.finished = true;
		if ( wkParseInFlight.get( job.inFlightKey ) === job ) wkParseInFlight.delete( job.inFlightKey );
		wkParseActive--;
		if ( job.isMap ) wkParseActiveMap--;
		try {
			if ( success ) {
				job.resolve( value );
			} else {
				wkFailTouch( job.inFlightKey );
				job.reject( value );
			}
		} finally {
			wkParsePump();
		}
	}

	function wkParseStart( job ) {
		job.started = true;
		wkParseActive++;
		if ( job.isMap ) wkParseActiveMap++;
		try {
			var params = {
				action: 'parse',
				contentmodel: 'wikitext',
				text: job.keyLocal,
				formatversion: 2,
				usearticle: 1,
				redirects: 1,
				useskin: 'vector',
				uselang: job.language
			};
			// The map consumes only HTML. Skip MediaWiki's default link, section,
			// category, template and other metadata, and the discarded debug report.
			// Other generic parse clients keep their contract.
			if ( job.isMap ) {
				params.prop = 'text';
				params.disablelimitreport = 1;
			}
			var request;
			if ( job.recentDebates ) {
				// POST plus the private, zero-age API response: every new activation
				// rechecks public visibility. Never send text or fall back on error.
				request = wkGetApi().post( {
					action: 'wikidebatesrecentdebates', mode: job.recentDebates.mode,
					ids: job.recentDebates.ids, uselang: job.language, formatversion: 2
				} );
			} else if ( job.isMap && job.map ) {
				request = wkGetApi().get( {
					action: 'wikidebatesargumentmap', page: job.map.page, source: job.map.source,
					mode: job.map.mode, uselang: job.language, formatversion: 2
				} ).then( function ( data ) {
					return { parse: { text: data && data.wikidebatesargumentmap && data.wikidebatesargumentmap.html } };
				} );
			} else if ( job.wikipediaPreview ) {
				request = wkGetApi().get( {
					action: 'wikidebateswikipediapreview', article: job.wikipediaPreview.article,
					language: job.wikipediaPreview.language, uselang: job.language, formatversion: 2
				} ).then( function ( data ) {
					return { parse: { text: data && data.wikidebateswikipediapreview && data.wikidebateswikipediapreview.html } };
				} );
			} else if ( job.linkPreview ) {
				request = wkGetApi().get( {
					action: 'wikidebateslinkpreview', page: job.linkPreview,
					uselang: job.language, formatversion: 2
				} ).then( function ( data ) {
					return { parse: { text: data && data.wikidebateslinkpreview && data.wikidebateslinkpreview.html } };
				} );
			} else {
				request = wkGetApi().post( params );
			}
			request.done( function ( data ) {
				if ( job.finished ) return;
				var html;
				try {
					if ( job.recentDebates ) {
						html = data && data.wikidebatesrecentdebates && data.wikidebatesrecentdebates.html;
					} else {
						html = data && data.parse && data.parse.text;
						if ( html && typeof html === 'object' ) html = html[ '*' ];
					}
					if ( typeof html !== 'string' ) throw new Error( 'wkParse:invalid-response' );
					html = html.replace( /<!--[\S\s]*?-->/gm, '' );
					if ( job.bucket !== 'latest' && !( job.wikipediaPreview && html === '' ) ) {
						var cache = wkGetBucketCache( job.bucket );
						var max = WK_PARSE_CACHE_MAX[ job.bucket ];
						if ( typeof max !== 'number' ) max = WK_PARSE_CACHE_MAX.def;
						var ttl = job.isMap ? WK_MAP_CACHE_TTL_MS : job.wikipediaPreview ? WK_WIKIPEDIA_CACHE_TTL_MS : 0;
						wkCacheSetLRU( cache, max, job.cacheKey, ttl ?
							{ html: html, expires: Date.now() + ttl } : html );
					}
				} catch ( error ) {
					wkParseFinish( job, false, error );
					return;
				}
				wkParseFinish( job, true, html );
			} ).fail( function ( error ) {
				wkParseFinish( job, false, error );
			} );
		} catch ( error ) {
			// Construction/dispatch failures must not permanently consume a slot.
			wkParseFinish( job, false, error );
		}
	}

	function wkParsePump() {
		if ( wkParsePumping ) return;
		wkParsePumping = true;
		try {
			while ( wkParseActive < WK_PARSE_CONCURRENCY && wkParseQueue.length ) {
				var job = wkParseQueuePickNext();
				if ( !job ) break;
				wkParseStart( job );
			}
		} finally {
			wkParsePumping = false;
		}
	}

	WK.wkParseWikitext = wkParseWikitext;
	WK.wkGetCachedMap = wkGetCachedMap;
	WK.wkGetCachedWikipedia = wkGetCachedWikipedia;
	WK.wkGetActiveMap = wkGetActiveMap;
	WK.wkGetActiveWikipedia = wkGetActiveWikipedia;
	WK.wkParseCancel = wkParseCancel;
	W.wkParseWikitext = wkParseWikitext;
	W.wkParseCancel = wkParseCancel;
}() );
