/* Shared transport instance and LRU primitives. */
( function () {
	'use strict';

	var W = window;
	var WK = W.Wikidebates || ( W.Wikidebates = {} );
	if ( WK.parseShared ) return;
	var wkApi = null;

	function wkGetApi() {
		if ( wkApi ) return wkApi;
		wkApi = new mw.Api();
		return wkApi;
	}

	function wkCacheGetLRU( cache, key ) {
		if ( !cache || !cache.has || !cache.size ) return null;
		if ( !cache.has( key ) ) return null;

		var v = cache.get( key );
		cache.delete( key );
		cache.set( key, v );

		return v;
	}

	function wkCacheSetLRU( cache, max, key, value ) {
		if ( !cache || typeof max !== 'number' || max <= 0 ) return;

		if ( cache.has( key ) ) cache.delete( key );
		cache.set( key, value );

		while ( cache.size > max ) {
			var firstKey = cache.keys().next().value;
			if ( typeof firstKey === 'undefined' ) break;
			cache.delete( firstKey );
		}
	}

	WK.parseShared = { getApi: wkGetApi, getLRU: wkCacheGetLRU, setLRU: wkCacheSetLRU };
	WK.wkGetApi = W.wkGetApi = wkGetApi;
}() );
