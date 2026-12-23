const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const { environment } = require( './fixture.cjs' );

test( 'Minerva pageParsed events reach only the attached reading content', async ( t ) => {
	const { window, run } = await environment( '', { skin: 'minerva' } );
	const D = window.document;
	t.after( () => window.close() );
	run( 'modules/common/parse.js' );
	run( 'modules/reading/core.js' );
	run( 'modules/reading/ui.minerva.js' );
	const M = window.Wikidebates.minervaReading;
	const events = [];
	function createReader( name ) {
		const root = D.createElement( 'div' );
		const content = D.createElement( 'div' );
		const siblings = D.createElement( 'div' );
		const panel = D.createElement( 'div' );
		content.id = M.ids.contentId;
		panel.appendChild( content );
		root.append( panel, siblings );
		D.body.appendChild( root );
		M.bindGestures( { root, content, siblings, panel } );
		assert.equal( typeof content._wkReadingParseCacheHook, 'function' );
		content._wkReadingParseCacheHook = key => events.push( name + ':' + key );
		return root;
	}
	const hook = window.mw.hook( 'wikidebates.pageParsed' );
	const first = createReader( 'first' );
	hook.fire( 'one' );
	first.remove();
	hook.fire( 'closed' );
	const second = createReader( 'second' );
	hook.fire( 'two' );
	second.remove();
	hook.fire( 'closed again' );
	assert.deepEqual( events, [ 'first:one', 'second:two' ] );
} );

test( 'speculative Minerva neighbors respect data saving without blocking an explicit preview', async ( t ) => {
	const { window, $, run } = await environment( '', { skin: 'minerva' } );
	t.after( () => window.close() );
	const D = window.document;
	const WK = window.Wikidebates;
	const requests = [];
	run( 'modules/common/parse.js' );
	run( 'modules/reading/core.js' );
	WK.minervaReading = {};
	WK.wkParsePage = ( params, options ) => {
		requests.push( params.page );
		assert.equal( options.prefetch, true );
		return $.Deferred().resolve().promise();
	};
	run( 'modules/reading/minerva/prefetch.js' );
	const root = D.createElement( 'div' );
	const siblings = D.createElement( 'div' );
	siblings.innerHTML = '<ul class="wk-reading-siblings__list">' +
		'<li class="wk-reading-siblings__item"><a class="wk-reading-siblings__link" data-page="Previous">Previous</a></li>' +
		'<li class="wk-reading-siblings__item"><span class="wk-reading-siblings__title is-current">Current</span></li>' +
		'<li class="wk-reading-siblings__item"><a class="wk-reading-siblings__link" data-page="Next">Next</a></li></ul>';
	root.appendChild( siblings );
	D.body.appendChild( root );
	D.documentElement.classList.add( 'wk-reading-active' );
	const navigation = WK.minervaReading.createNavigation( { root, siblings } );
	for ( const connection of [ { saveData: true, effectiveType: '4g' }, { effectiveType: '2g' }, { effectiveType: 'slow-2g' } ] ) {
		Object.defineProperty( window.navigator, 'connection', { configurable: true, value: connection } );
		navigation.prefetchSiblings();
	}
	assert.deepEqual( requests, [] );
	navigation.prefetchPage( 'Next' );
	assert.deepEqual( requests.splice( 0 ), [ 'Next' ], 'a deliberate swipe may still request a preview' );
	Object.defineProperty( window.navigator, 'connection', { configurable: true, value: { effectiveType: '4g' } } );
	navigation.prefetchSiblings();
	assert.deepEqual( requests.splice( 0 ), [ 'Next', 'Previous' ] );
	delete window.navigator.connection;
	navigation.prefetchSiblings();
	assert.deepEqual( requests, [ 'Next', 'Previous' ], 'unsupported network information API keeps normal behavior' );
} );

test( 'Minerva schedules optional neighbors after the current fragment and skips obsolete or hidden readers', async ( t ) => {
	const { window, run } = await environment( '', { skin: 'minerva' } );
	t.after( () => window.close() );
	const D = window.document;
	const WK = window.Wikidebates;
	const requests = [];
	WK.minervaReading = {};
	WK.WK_READING = { state: { _wkOpenSeq: 1 } };
	WK.wkReadingCanPrefetch = () => true;
	WK.wkReadingPrefetchPage = ( page ) => {
		requests.push( page );
		return Promise.resolve();
	};
	run( 'modules/reading/minerva/prefetch.js' );
	const root = D.createElement( 'div' );
	const content = D.createElement( 'div' );
	const siblings = D.createElement( 'div' );
	siblings.innerHTML = '<ul class="wk-reading-siblings__list">' +
		'<li class="wk-reading-siblings__item"><span class="wk-reading-siblings__title is-current">Current</span></li>' +
		'<li class="wk-reading-siblings__item"><a class="wk-reading-siblings__link" data-page="Next">Next</a></li></ul>';
	root.append( content, siblings );
	D.body.appendChild( root );
	D.documentElement.classList.add( 'wk-reading-active' );
	Object.defineProperty( D, 'visibilityState', { configurable: true, value: 'visible' } );
	const nav = WK.minervaReading.createNavigation( { root, content, siblings } );
	const timers = new Map();
	let lastTimer = 0;
	const setTimeout = window.setTimeout;
	const clearTimeout = window.clearTimeout;
	window.setTimeout = ( callback, delay ) => {
		assert.equal( delay, 750 );
		timers.set( ++lastTimer, callback );
		return lastTimer;
	};
	window.clearTimeout = ( id ) => timers.delete( id );
	t.after( () => {
		window.setTimeout = setTimeout;
		window.clearTimeout = clearTimeout;
	} );
	function flush() {
		const callbacks = Array.from( timers.values() );
		timers.clear();
		callbacks.forEach( ( callback ) => callback() );
	}
	nav.scheduleSiblings( 1 );
	nav.scheduleSiblings( 1 );
	assert.equal( timers.size, 1, 'coalesce repeated scheduling' );
	assert.deepEqual( requests, [], 'no automatic request on the critical path' );
	nav.prefetchPage( 'Next' );
	assert.deepEqual( requests.splice( 0 ), [ 'Next' ], 'explicit swipe is immediate' );
	flush();
	assert.deepEqual( requests.splice( 0 ), [ 'Next' ] );
	nav.scheduleSiblings( 1 );
	WK.WK_READING.state._wkOpenSeq = 2;
	flush();
	assert.deepEqual( requests, [], 'a newer navigation invalidates the old timer' );
	for ( const blocked of [ 'busy', 'hidden', 'activity', 'data', 'closed' ] ) {
		nav.scheduleSiblings( 2 );
		if ( blocked === 'busy' ) content.setAttribute( 'aria-busy', 'true' );
		if ( blocked === 'hidden' ) Object.defineProperty( D, 'visibilityState', { configurable: true, value: 'hidden' } );
		if ( blocked === 'activity' ) root.setAttribute( 'data-wk-reading-activity', '' );
		if ( blocked === 'data' ) WK.wkReadingCanPrefetch = () => false;
		if ( blocked === 'closed' ) root.remove();
		flush();
		assert.deepEqual( requests, [], blocked );
		content.removeAttribute( 'aria-busy' );
		Object.defineProperty( D, 'visibilityState', { configurable: true, value: 'visible' } );
		root.removeAttribute( 'data-wk-reading-activity' );
		WK.wkReadingCanPrefetch = () => true;
	}
} );
