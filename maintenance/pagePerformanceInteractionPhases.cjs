'use strict';

// Optional laboratory observation only. Do not patch site handlers, intercept
// requests, force modules, or retain targets, titles, URLs or response bodies.
async function armPhase( locator, kind, sectionLocator = null ) {
	const sectionHandle = sectionLocator ? await sectionLocator.elementHandle() : null;
	try {
		await locator.evaluate( ( target, { name, section } ) => {
			const rows = window.__wdInteractionPhases ||= {};
			const row = rows[name] = { initiallyReady: false, pointerDown: null,
				eventStart: null, capture: null, readyFrame: null, followingFrame: null };
			if ( name === 'menu' ) row.firstVisibleFrame = null;
			const visible = el => {
				if ( !el || el.closest( '[hidden], [inert]' ) ||
					getComputedStyle( el ).visibility !== 'visible' ) return false;
				const rect = el.getBoundingClientRect();
				return rect.width > 0 && rect.height > 0;
			};
			const ready = () => {
				if ( name === 'section' ) {
					return !!section && Array.from( section.querySelectorAll( '.argument-title a[href]' ) ).some( visible );
				}
				if ( name === 'argument' ) {
					const el = document.getElementById( 'wk-reading-content' );
					return visible( el ) && !el.hasAttribute( 'aria-busy' ) && el.childNodes.length > 0;
				}
				const menu = document.getElementById( 'mw-mf-page-left' );
				const input = document.getElementById( 'main-menu-input' );
				if ( !input?.checked || !menu?.querySelector( '#pt-about > a' ) ||
					getComputedStyle( menu ).visibility !== 'visible' ) return false;
				const rect = menu.getBoundingClientRect();
				if ( row.capture !== null && row.firstVisibleFrame === null &&
					rect.width > 0 && rect.right > 0 && rect.left < innerWidth ) {
					row.firstVisibleFrame = performance.now();
				}
				return rect.width > 0 && rect.left >= -1 && rect.right > 0;
			};
			row.initiallyReady = !!ready();
			const matches = event => event.isTrusted && event.composedPath().includes( target );
			const pointer = event => {
				if ( matches( event ) && row.pointerDown === null ) row.pointerDown = event.timeStamp;
			};
			const clicked = event => {
				if ( !matches( event ) ) return;
				window.removeEventListener( 'pointerdown', pointer, true );
				window.removeEventListener( 'click', clicked, true );
				row.eventStart = event.timeStamp;
				row.capture = performance.now();
				// A pre-existing ready surface cannot prove this click opened it.
				if ( row.initiallyReady ) return;
				const check = () => {
					const now = performance.now();
					if ( now - row.capture > 15000 ) return;
					if ( ready() ) {
						row.readyFrame = performance.now();
						requestAnimationFrame( () => { row.followingFrame = performance.now(); } );
					} else {
						requestAnimationFrame( check );
					}
				};
				requestAnimationFrame( check );
			};
			window.addEventListener( 'pointerdown', pointer, true );
			window.addEventListener( 'click', clicked, true );
		}, { name: kind, section: sectionHandle } );
	} finally {
		if ( sectionHandle ) await sectionHandle.dispose();
	}
}

const MAX_READING_DIAGNOSTIC_BYTES = 4 * 1024 * 1024;
const READING_SOURCES = new Set( [ 'fragment-cache', 'parser', 'vector-file', 'minerva-file' ] );

function readingSourceFromBody( body ) {
	if ( !Buffer.isBuffer( body ) || body.length > MAX_READING_DIAGNOSTIC_BYTES ) return null;
	try {
		const data = JSON.parse( body.toString( 'utf8' ) )?.wikidebatesreading;
		return typeof data?.html === 'string' && READING_SOURCES.has( data.source ) ? data.source : null;
	} catch ( _ ) {
		return null;
	}
}

// Match only the browser-observable subset of FragmentService::read's
// request guards. This is not a server-side eligibility decision: sessions,
// graph review, permissions, proxy transformations and storage remain unknown.
const READING_QUERY_KEYS = new Set( [ 'action', 'page', 'useskin', 'uselang', 'format',
	'formatversion', 'maxlag', 'requestid', 'errorformat', 'errorlang', 'errorsuselocal', 'origin' ] );

function readingRequestPolicy( method, url, headers ) {
	let unexpectedQuery = null;
	if ( method === 'GET' ) {
		try {
			unexpectedQuery = Array.from( new URL( url ).searchParams.keys() )
				.some( key => !READING_QUERY_KEYS.has( key ) );
		} catch ( _ ) {}
	}
	const present = name => headers === null ? null : !!headers[name];
	return {
		cookiePresent: present( 'cookie' ),
		authorizationPresent: present( 'authorization' ),
		rangePresent: present( 'range' ),
		cacheControlVeto: headers === null ? null : /no-cache|no-store/i.test( headers['cache-control'] || '' ),
		unexpectedQuery
	};
}

// Diagnostic categories only: these are NOT an allowlist for cache admission.
// Do not retain raw names, values, prefixes, identity or arbitrary header text.
function summarizeReadingCookies( header, prefix ) {
	if ( typeof header !== 'string' || header.length > 32768 ) return null;
	const prefixKnown = typeof prefix === 'string' && /^[A-Za-z0-9_.-]{0,128}$/.test( prefix );
	const counts = {
		session: 0, identity: 0, clientPreferences: 0, anonymousClientId: 0,
		mobilePreferences: 0, forceHttps: 0, possibleMediaWiki: 0, other: 0, malformed: 0
	};
	if ( header.trim() ) {
		for ( const pair of header.split( ';' ) ) {
			const eq = pair.indexOf( '=' );
			const name = eq > 0 ? pair.slice( 0, eq ).trim() : '';
			if ( !name || !/^[!#$%&'*+.^_`|~0-9A-Za-z-]+$/.test( name ) ) {
				counts.malformed++;
				continue;
			}
			const key = prefixKnown && name.startsWith( prefix ) ? name.slice( prefix.length ) : null;
			if ( key === '_session' ) counts.session++;
			else if ( [ 'UserID', 'UserName', 'Token', 'LoggedOut' ].includes( key ) ) counts.identity++;
			else if ( key === 'mwclientpreferences' || name === 'mwclientpreferences' ) counts.clientPreferences++;
			else if ( key === 'mwuser-sessionId' || name === 'mwuser-sessionId' ) counts.anonymousClientId++;
			else if ( [ 'optin', 'stopMobileRedirect', 'mf_useformat' ].includes( name ) ) counts.mobilePreferences++;
			else if ( name === 'forceHTTPS' ) counts.forceHttps++;
			else if ( !prefixKnown && /(?:_session|UserID|UserName|Token|LoggedOut|mwclientpreferences|mwuser-sessionId)$/.test( name ) ) counts.possibleMediaWiki++;
			else counts.other++;
		}
	}
	return { prefixKnown, counts };
}

async function observeReadingPolicy( request, row, cookiePrefix ) {
	if ( row.redirected || !row.finished || row.failed ) return null;
	let headers = null;
	try {
		// Playwright's ordinary headers() omits Cookie and other security
		// headers. Read the actual recorded headers, once, only to reduce them
		// to booleans. Never log or retain a header value or parameter name.
		headers = await request.allHeaders();
	} catch ( _ ) {}
	return {
		...readingRequestPolicy( row.method, request.url(), headers ),
		cookieSummary: headers === null ? null : summarizeReadingCookies( headers.cookie || '', cookiePrefix )
	};
}

async function observeReadingSource( request, row ) {
	if ( !row.finished || row.failed || row.redirected || row.status !== 200 ) return null;
	try {
		const response = await request.response();
		if ( !response || !/^application\/json(?:\s*;|$)/i.test( response.headers()['content-type'] || '' ) ) return null;
		const size = ( await request.sizes() ).responseBodySize;
		if ( !Number.isFinite( size ) || size < 0 || size > MAX_READING_DIAGNOSTIC_BYTES ) return null;
		// Retrieve only the already completed response, after timing is frozen.
		// No extra HTTP request; neither response nor its HTML is retained.
		return readingSourceFromBody( await response.body() );
	} catch ( _ ) {
		return null;
	}
}

function observeReadingRequests( page, classify ) {
	const rows = new Map();
	let truncated = false;
	page.on( 'request', request => {
		if ( classify( request ) !== 'reading' ) return;
		if ( rows.size >= 32 ) { truncated = true; return; }
		const method = request.method();
		rows.set( request, { status: null, failed: false, finished: false,
			method: [ 'GET', 'POST' ].includes( method ) ? method : null } );
	} );
	page.on( 'response', response => {
		const row = rows.get( response.request() );
		if ( row ) row.status = response.status();
	} );
	page.on( 'requestfinished', request => {
		const row = rows.get( request );
		if ( row ) row.finished = true;
	} );
	page.on( 'requestfailed', request => {
		const row = rows.get( request );
		if ( row ) row.failed = true;
	} );
	return async function snapshot() {
		const clock = await page.evaluate( () => ( {
			origin: performance.timeOrigin, now: performance.now(),
			phases: window.__wdInteractionPhases || {},
			cookiePrefix: window.mw?.config?.get( 'wgCookiePrefix' ) ?? null
		} ) );
		const observed = Array.from( rows, ( [ request, row ] ) => ( {
			request,
			row: readingTiming( row, request.timing(), clock, clock.phases.argument,
				!!( request.redirectedFrom() || request.redirectedTo() ) )
		} ) );
		const reading = [];
		for ( const { request, row } of observed ) {
			reading.push( { ...row, source: await observeReadingSource( request, row ),
				requestPolicy: await observeReadingPolicy( request, row, clock.cookiePrefix ) } );
		}
		return {
			truncated, phases: clock.phases, reading,
			note: 'Browser-clock event capture and first ready animation-frame observation, not guaranteed paint. Request timings include network/server/browser effects. Later requests are observed only in a bounded window, not attributed to the click.'
		};
	};
}

function readingTiming( row, timing, clock, click, redirected ) {
	// Playwright request startTime is epoch milliseconds; offsets are relative
	// to that start. Never subtract Node performance.now() from browser time.
	const offset = timing.startTime - clock.origin;
	const validStart = Number.isFinite( offset ) && offset >= 0 && offset <= clock.now + 1;
	const point = value => validStart && Number.isFinite( value ) && value >= 0 ? offset + value : null;
	const start = validStart ? offset : null;
	const requestStart = point( timing.requestStart );
	const responseStart = point( timing.responseStart );
	const responseEnd = row.finished ? point( timing.responseEnd ) : null;
	let window = 'unclassified';
	if ( start !== null && Number.isFinite( click?.eventStart ) && !redirected ) {
		if ( start < click.eventStart ) window = 'before-click';
		else if ( Number.isFinite( click.readyFrame ) ) {
			window = start <= click.readyFrame ? 'click-to-ready' : 'after-ready';
		} else window = 'after-click-unresolved';
	}
	return { ...row, redirected, window, start, requestStart, responseStart, responseEnd };
}

module.exports = { armPhase, observeReadingRequests, readingTiming, readingSourceFromBody, readingRequestPolicy, summarizeReadingCookies };
