'use strict';

// Opt-in Chromium-only diagnostics. Retain bounded, sanitized metadata from
// same-origin ResourceLoader GETs; never retain raw URLs, cookies, headers,
// request bodies, response bodies or identifiers from the CDP event stream.
const maxEntries = 512;

function loaderIdentity( urlString, origin ) {
	const url = new URL( urlString );
	if ( url.origin !== origin || !/\/load\.php$/.test( url.pathname ) ) return null;
	const safe = ( key, limit, pattern ) => {
		const value = url.searchParams.get( key );
		return value && value.length <= limit && pattern.test( value ) ? value : null;
	};
	const only = url.searchParams.get( 'only' );
	return {
		kind: only === 'styles' || only === 'scripts' ? only : 'combined-or-unspecified',
		packedModules: safe( 'modules', 4096, /^[A-Za-z0-9_.-]+(?:[|,][A-Za-z0-9_.-]+)*$/ ),
		version: safe( 'version', 80, /^[A-Za-z0-9_.-]+$/ ),
		language: safe( 'lang', 40, /^[A-Za-z0-9-]+$/ ),
		skin: safe( 'skin', 40, /^[A-Za-z0-9_-]+$/ )
	};
}

function cacheMetadata( headers ) {
	// Copy only bounded numeric/boolean cache properties, not arbitrary values.
	const lookup = name => Object.entries( headers || {} ).find( ( [ key ] ) => key.toLowerCase() === name )?.[1];
	const control = typeof lookup( 'cache-control' ) === 'string' ? lookup( 'cache-control' ) : '';
	const tokens = control.toLowerCase().split( ',' ).map( part => part.trim() );
	const seconds = name => {
		const item = tokens.find( token => token.startsWith( name + '=' ) );
		const value = item?.slice( name.length + 1 );
		return typeof value === 'string' && /^\d{1,10}$/.test( value ) ? Number( value ) : null;
	};
	const age = lookup( 'age' );
	const cf = String( lookup( 'cf-cache-status' ) || '' ).toUpperCase();
	return {
		maxAge: seconds( 'max-age' ), sharedMaxAge: seconds( 's-maxage' ),
		public: tokens.includes( 'public' ), private: tokens.includes( 'private' ),
		noCache: tokens.includes( 'no-cache' ), noStore: tokens.includes( 'no-store' ),
		immutable: tokens.includes( 'immutable' ),
		age: typeof age === 'string' && /^\d{1,10}$/.test( age ) ? Number( age ) : null,
		etagPresent: typeof lookup( 'etag' ) === 'string',
		lastModifiedPresent: typeof lookup( 'last-modified' ) === 'string',
		cdnStatus: [ 'HIT', 'MISS', 'DYNAMIC', 'BYPASS', 'EXPIRED', 'STALE', 'REVALIDATED', 'UPDATING' ].includes( cf ) ? cf : null
	};
}

function createLoaderObserver( origin ) {
	const rows = new Map();
	let truncated = false;
	const forRow = ( event, update ) => {
		const row = rows.get( event.requestId );
		if ( row && !row.redirected ) update( row );
	};
	const listeners = {
		'Network.requestWillBeSent': event => {
			// Redirects reuse request IDs. Do not attribute a later response to
			// an earlier URL, even if both URLs look like ResourceLoader.
			if ( rows.has( event.requestId ) ) {
				rows.get( event.requestId ).redirected = true;
				return;
			}
			if ( event.redirectResponse || event.request.method !== 'GET' ) return;
			const identity = loaderIdentity( event.request.url, origin );
			if ( !identity ) return;
			if ( rows.size >= maxEntries ) { truncated = true; return; }
			rows.set( event.requestId, {
				...identity, responseStatus: null, networkStatus: null, diskCache: false,
				browserCacheEvent: false, serviceWorker: false, redirected: false,
				encodedBytes: null, failed: false, cache: null
			} );
		},
		'Network.requestServedFromCache': event => forRow( event, row => { row.browserCacheEvent = true; } ),
		'Network.responseReceived': event => forRow( event, row => {
			const response = event.response;
			row.responseStatus = response.status;
			row.diskCache = response.fromDiskCache === true;
			row.serviceWorker = response.fromServiceWorker === true;
			row.cache = cacheMetadata( response.headers );
		} ),
		'Network.responseReceivedExtraInfo': event => forRow( event, row => {
			// Chromium may expose a cached 200 through responseReceived while
			// the actual HTTP revalidation status is 304 in ExtraInfo.
			row.networkStatus = event.statusCode;
		} ),
		'Network.loadingFinished': event => forRow( event, row => { row.encodedBytes = event.encodedDataLength; } ),
		'Network.loadingFailed': event => forRow( event, row => { row.failed = true; } )
	};
	function snapshot() {
		return {
			status: 'observed', truncated,
			requests: Array.from( rows.values(), row => ( {
				...row,
				source: row.redirected ? 'redirected-ambiguous' : row.failed ? 'failed' :
					row.networkStatus === 304 ? 'revalidated' : row.serviceWorker ? 'service-worker' :
					row.diskCache ? 'disk-cache' : row.browserCacheEvent ? 'browser-cache' :
					row.networkStatus !== null ? 'network' : 'unknown'
			} ) )
		};
	}
	return { listeners, snapshot };
}

async function observeLoaderCache( context, page, origin ) {
	let session;
	try {
		session = await context.newCDPSession( page );
		const observer = createLoaderObserver( origin );
		for ( const [ event, listener ] of Object.entries( observer.listeners ) ) session.on( event, listener );
		// Observation only: do not set cacheDisabled, bypass the service worker,
		// intercept requests, or modify any HTTP header.
		await session.send( 'Network.enable' );
		return { snapshot: observer.snapshot, close: async () => { await session.detach().catch( () => {} ); } };
	} catch ( _ ) {
		if ( session ) await session.detach().catch( () => {} );
		return { snapshot: () => ( { status: 'unavailable', truncated: false, requests: [] } ), close: async () => {} };
	}
}

// Runs in the page, with no external bindings. MediaWiki exposes these
// private fields for debugging; read only, do not call set/flush or inspect
// arbitrary modules. Only lengths and presence flags cross into the report.
function captureLoaderStore() {
	try {
		const loader = window.mw?.loader;
		const store = loader?.store;
		const registry = loader?.moduleRegistry;
		if ( !store || !registry || !store.items || typeof store.items !== 'object' ) return null;
		const number = value => Number.isSafeInteger( value ) && value >= 0 ? value : null;
		const stats = {};
		for ( const name of [ 'hits', 'misses', 'expired', 'failed' ] ) stats[name] = number( store.stats?.[name] );
		// In-memory membership is not proof of persistence: MW removes the
		// previous entry before attempting a quota-limited localStorage write.
		// Observe only its own bounded record, never write, flush or export it.
		let storageStatus = 'unavailable', persisted = null;
		try {
			if ( typeof store.key === 'string' && store.key.length <= 512 ) {
				const raw = window.localStorage.getItem( store.key );
				if ( raw === null ) {
					storageStatus = 'absent';
				} else if ( typeof raw !== 'string' || raw.length > 5 * 1024 * 1024 ) {
					storageStatus = 'oversized';
				} else {
					storageStatus = 'malformed';
					const data = JSON.parse( raw );
					if ( data && data.items && typeof data.items === 'object' && !Array.isArray( data.items ) &&
						Number.isSafeInteger( data.asOf ) && data.asOf > 0 ) {
						if ( data.vary !== store.vary ) {
							storageStatus = 'incompatible';
						} else if ( Date.now() >= data.asOf * 1e7 + 259e7 ) {
							storageStatus = 'expired';
						} else {
							storageStatus = 'valid';
							persisted = data.items;
						}
					}
				}
			}
		} catch ( _ ) {}
		const modules = {};
		for ( const name of [ 'jquery', 'vue', 'mobile.startup', 'skins.vector.search.codex.scripts', 'mediawiki.util' ] ) {
			const descriptor = registry[name];
			const state = descriptor?.state;
			const key = typeof descriptor?.version === 'string' ? name + '@' + descriptor.version : null;
			const units = typeof descriptor?.declarator === 'function' ?
				Function.prototype.toString.call( descriptor.declarator ).length : null;
			modules[name] = {
				state: [ 'registered', 'loading', 'loaded', 'executing', 'ready', 'error', 'missing' ].includes( state ) ? state : null,
				declaratorCodeUnits: units,
				withinMw143StoreSizeLimit: units === null ? null : units <= 100000,
				storedCurrentVersion: key === null ? null : Object.hasOwn( store.items, key ),
				persistedCurrentVersion: key === null ? null : persisted ?
					Object.hasOwn( persisted, key ) : storageStatus === 'absent' ? false : null
			};
		}
		return {
			enabled: typeof store.enabled === 'boolean' ? store.enabled : null,
			storageStatus, stats, queued: Array.isArray( store.queue ) ? store.queue.length : null,
			modules
		};
	} catch ( _ ) { return null; }
}

module.exports = { createLoaderObserver, observeLoaderCache, captureLoaderStore };
