const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const { environment } = require( './fixture.cjs' );

test( 'debounced search displays explicit identity-bound POST buttons and drops stale results', async ( t ) => {
	const env = await environment(
		'<form id="wk-addargument-form"><input name="parent" value="10"><input name="relation" value="Pro argument"><input name="intent" value="create">' +
		'<input id="wk-addargument-query" name="q"><input name="reviewed"><span class="oo-ui-buttonInputWidget oo-ui-widget-enabled oo-ui-flaggedElement-primary oo-ui-flaggedElement-progressive"><button id="wk-addargument-create"><span class="oo-ui-labelElement-label">Continue</span></button></span></form><form id="wk-addargument-attach"><input name="q"></form>' +
		'<div id="wk-addargument-announcement"></div><div id="wk-addargument-results"></div>' +
		'<template id="wk-addargument-candidate-button"><span class="oo-ui-buttonInputWidget oo-ui-flaggedElement-progressive">' +
		'<button type="button"><span class="oo-ui-labelElement-label">Reuse</span></button></span></template>'
	);
	t.after( env.close );
	const { window, $ } = env;
	const input = window.document.getElementById( 'wk-addargument-query' );
	const results = window.document.getElementById( 'wk-addargument-results' );
	const requests = [];
	const timers = new Map();
	let serial = 0;
	window.setTimeout = ( callback, delay ) => {
		assert.equal( delay, 700 );
		timers.set( ++serial, callback );
		return serial;
	};
	window.clearTimeout = ( id ) => timers.delete( id );
	window.mw.msg = ( key, ...args ) => [ key, ...args ].join( ' ' );
	window.mw.Api = function () {
		this.get = ( params ) => {
			const deferred = $.Deferred();
			const request = deferred.promise();
			request.abort = () => { request.aborted = true; };
			requests.push( { params, deferred, request } );
			return request;
		};
	};
	env.run( 'modules/features/addArgument.js' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).disabled, true, 'An empty title disables creation with JavaScript' );
	function type( value ) {
		input.value = value;
		input.dispatchEvent( new window.Event( 'input' ) );
	}
	function fireTimer() {
		const callbacks = [ ...timers.values() ];
		timers.clear();
		callbacks.forEach( ( callback ) => callback() );
	}
	function reply( index, title, selection ) {
		requests[ index ].deferred.resolve( {
			wikidebatesargumentcandidates: { status: 'exact', exact: { title, selection }, similar: [], searchAvailable: true }
		} );
	}
	type( 'A first possible argument' );
	type( 'A second possible argument' );
	assert.equal( timers.size, 1 );
	assert.equal( results.textContent, '', 'No loading message while the contributor is typing' );
	fireTimer();
	assert.equal( requests.length, 1 );
	assert.equal( results.querySelector( '.wk-addargument__status' ).dataset.state, 'searching' );
	assert.equal( results.getAttribute( 'aria-busy' ), 'true' );
	type( 'A third possible argument' );
	assert.equal( requests[ 0 ].request.aborted, true );
	reply( 0, 'Stale argument', '4:5' );
	assert.equal( results.querySelector( 'button' ), null );
	fireTimer();
	reply( 1, 'Existing argument', '20:30' );
	const button = results.querySelector( 'button' );
	assert.equal( results.querySelector( '.wk-addargument__status' ).dataset.state, 'exact' );
	assert.equal( results.getAttribute( 'aria-busy' ), 'false' );
	assert.ok( button.closest( '.wk-addargument__candidate' ) );
	assert.equal( results.querySelector( '.wk-addargument__candidate-title' ).textContent, 'Existing argument' );
	assert.ok( button.parentElement.classList.contains( 'oo-ui-flaggedElement-primary' ) );
	const link = results.querySelector( '.wk-addargument__candidate-title' );
	assert.equal( link.target, '_blank' );
	assert.equal( link.rel, 'noopener' );
	assert.match( link.getAttribute( 'aria-label' ), /consult-label Existing argument/ );
	assert.equal( window.document.getElementById( 'wk-addargument-announcement' ).textContent, 'wikidebates-addargument-exact' );
	assert.equal( button.type, 'submit' );
	assert.equal( button.name, 'child' );
	const templateButton = window.document.getElementById( 'wk-addargument-candidate-button' ).content.querySelector( 'button' );
	assert.equal( templateButton.type, 'button' );
	assert.equal( templateButton.hasAttribute( 'name' ), false );
	assert.equal( templateButton.hasAttribute( 'form' ), false );
	assert.equal( button.value, '20:30' );
	assert.equal( button.form.id, 'wk-addargument-attach' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).disabled, true, 'An exact match cannot offer creation' );
	assert.equal( input.form.elements.reviewed.value, 'A third possible argument' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).parentElement.classList.contains( 'oo-ui-widget-disabled' ), true );
	type( 'A third possible argument ' );
	assert.equal( results.querySelector( 'button' ), button, 'Whitespace does not invalidate identical results' );
	assert.equal( timers.size, 0 );
	assert.equal( window.document.getElementById( 'wk-addargument-attach' ).elements.q.value, 'A third possible argument' );
	type( 'Short' );
	assert.equal( input.form.elements.reviewed.value, '', 'Typing invalidates the reviewed result' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).disabled, false );
	assert.equal( results.querySelector( 'button' ), null );
	assert.equal( timers.size, 0 );
	assert.equal( results.textContent, '', 'Short titles remain silent until Continue' );
	assert.equal( input.form.dataset.state, 'idle' );
	type( 'Dieu est' );
	assert.equal( timers.size, 1, 'Two-word partial titles start a debounced search' );
	type( 'Short' );
	assert.equal( timers.size, 0, 'Returning to one word cancels the queued request' );
	type( 'A third possible argument' );
	assert.equal( results.querySelector( '.wk-addargument__status' ).dataset.state, 'exact', 'Cached results render without another debounce' );
	assert.equal( requests.length, 2 );
	assert.equal( timers.size, 0 );
	type( 'An invalid argument title' );
	fireTimer();
	requests[ 2 ].deferred.resolve( {
		wikidebatesargumentcandidates: { status: 'invalid-title', similar: [], searchAvailable: true }
	} );
	assert.equal( results.querySelector( '.wk-addargument__status' ).dataset.state, 'invalid-title' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).disabled, true );
	type( 'Another potential argument title' );
	fireTimer();
	requests[ 3 ].deferred.resolve( {
		wikidebatesargumentcandidates: { status: 'missing', similar: [
			{ title: 'A related argument', selection: '21:31' }
		], additionalSimilar: [
			{ title: 'A secondary argument', selection: '23:33' },
			{ title: 'Another secondary argument', selection: '24:34' }
		], searchAvailable: true }
	} );
	assert.equal( results.querySelector( '.wk-addargument__status' ).dataset.state, 'similar' );
	assert.equal( results.querySelectorAll( '.wk-addargument__candidate' ).length, 3 );
	const details = results.querySelector( 'details.wk-addargument__additional' );
	assert.ok( details );
	assert.equal( details.open, false, 'Secondary suggestions are collapsed on each new result' );
	assert.equal( details.querySelector( 'summary' ).textContent, 'wikidebates-addargument-additional 2' );
	const secondaryButton = details.querySelector( 'button' );
	assert.equal( secondaryButton.value, '23:33' );
	assert.equal( secondaryButton.form.id, 'wk-addargument-attach' );
	assert.equal( secondaryButton.type, 'submit' );
	assert.equal( secondaryButton.parentElement.classList.contains( 'oo-ui-flaggedElement-primary' ), false );
	details.open = true;
	type( 'Another potential argument title ' );
	assert.equal( results.querySelector( 'details' ), details, 'Trim-equivalent input preserves the expanded disclosure' );
	assert.equal( details.open, true );
	assert.equal( details.querySelector( 'button' ), secondaryButton, 'Expansion does not recreate attachment controls' );
	assert.equal( requests.length, 4, 'Opening suggestions sends no request' );
	assert.equal( input.form.dataset.state, 'similar' );
	assert.equal( window.document.querySelector( '#wk-addargument-create .oo-ui-labelElement-label' ).textContent, 'Continue', 'Similar results do not change the localized handoff label' );
	assert.equal( results.querySelectorAll( '.wk-addargument__status p' ).length, 1, 'One concise result message' );
	assert.equal( results.querySelector( 'button' ).parentElement.classList.contains( 'oo-ui-flaggedElement-primary' ), false );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).parentElement.classList.contains( 'oo-ui-flaggedElement-primary' ), true, 'Continue remains primary' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).parentElement.classList.contains( 'oo-ui-flaggedElement-progressive' ), true, 'Continue remains progressive' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).disabled, false );
	assert.equal( submit( window.document.getElementById( 'wk-addargument-create' ) ), false,
		'A reviewed similar result can proceed without another API request' );
	assert.equal( requests.length, 4 );

	type( 'An entirely different argument' );
	assert.equal( results.querySelector( 'details' ), null, 'New input removes the entire old list immediately' );
	fireTimer();
	requests[ 4 ].deferred.resolve( {
		wikidebatesargumentcandidates: { status: 'missing', similar: [], searchAvailable: true }
	} );
	assert.equal( results.querySelector( '.wk-addargument__status' ).dataset.state, 'no-results' );
	assert.equal( window.document.querySelector( '#wk-addargument-create .oo-ui-labelElement-label' ).textContent, 'Continue', 'No results do not change the handoff label' );
	assert.equal( results.querySelector( 'button' ), null );
	type( 'A failed search query' );
	fireTimer();
	requests[ 5 ].deferred.reject();
	assert.equal( results.querySelector( '.wk-addargument__status' ).dataset.state, 'search-failed' );
	assert.equal( results.getAttribute( 'aria-busy' ), 'false' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).disabled, false );

	function submit( submitter ) {
		const event = new window.SubmitEvent( 'submit', { cancelable: true, submitter } );
		input.form.dispatchEvent( event );
		return event.defaultPrevented;
	}
	const create = window.document.getElementById( 'wk-addargument-create' );
	const handoffs = [];
	input.form.requestSubmit = ( button ) => {
		assert.equal( button, create );
		assert.equal( submit( button ), false, 'Automatic handoff reuses the native form' );
		handoffs.push( { value: input.value.trim(), reviewed: input.form.elements.reviewed.value } );
	};
	assert.equal( submit( create ), false, 'Failed automatic search falls back to native GET' );

	function resolve( index, similar = [], extra = {} ) {
		requests[ index ].deferred.resolve( {
			wikidebatesargumentcandidates: { status: 'missing', similar, searchAvailable: true, ...extra }
		} );
	}
	type( 'Short' );
	assert.equal( submit( create ), true, 'Continue searches even a short title before handoff' );
	assert.equal( requests.length, 7 );
	assert.equal( requests[ 6 ].params.q, 'Short' );
	assert.equal( timers.size, 0 );
	assert.equal( submit(), true );
	assert.equal( requests.length, 7, 'Enter adopts the same pending search' );
	reply( 6, 'Short', '22:32' );
	assert.equal( handoffs.length, 0, 'Exact title found by Continue cannot hand off' );
	assert.equal( create.disabled, true );
	assert.equal( submit( create ), true, 'Blocked title remains blocked' );

	type( 'A new title for creation' );
	assert.equal( timers.size, 1 );
	assert.equal( submit( create ), true, 'Continue skips a pending debounce' );
	assert.equal( timers.size, 0 );
	assert.equal( requests.length, 8 );
	resolve( 7, [ { title: 'A new title', selection: '25:35' } ] );
	assert.equal( handoffs.length, 0, 'New suggestions must be shown before handoff' );
	assert.equal( input.form.dataset.state, 'similar' );
	assert.equal( submit( create ), false, 'A second Continue accepts the reviewed suggestions' );
	assert.equal( requests.length, 8 );

	type( 'An unmatched title for creation' );
	fireTimer();
	assert.equal( submit( create ), true, 'Continue waits for the ongoing automatic search' );
	assert.equal( requests.length, 9 );
	assert.equal( requests[ 8 ].request.aborted, undefined );
	resolve( 8 );
	assert.deepEqual( handoffs, [ { value: 'An unmatched title for creation', reviewed: 'An unmatched title for creation' } ] );
	assert.equal( requests.length, 9, 'No repeat search when no candidates are found' );

	type( 'A title changed before completion' );
	fireTimer();
	assert.equal( submit( create ), true );
	type( 'A newer title after submission' );
	assert.equal( requests[ 9 ].request.aborted, true );
	resolve( 9 );
	assert.equal( handoffs.length, 1, 'An obsolete pending search cannot navigate' );
	fireTimer();
	resolve( 10 );
	assert.equal( handoffs.length, 1, 'Editing cancels the queued handoff' );
	assert.equal( submit(), false, 'Enter on a reviewed title uses the same native intent' );

	type( 'Another failed search query' );
	assert.equal( submit( create ), true );
	requests[ 11 ].deferred.reject();
	assert.deepEqual( handoffs[ 1 ], { value: 'Another failed search query', reviewed: '' },
		'An API error retries through the authoritative server GET' );

	type( 'A malformed search response' );
	assert.equal( submit( create ), true );
	requests[ 12 ].deferred.resolve( {} );
	assert.deepEqual( handoffs[ 2 ], { value: 'A malformed search response', reviewed: '' } );

	type( 'An unavailable similarity service' );
	assert.equal( submit( create ), true );
	resolve( 13, [], { searchAvailable: false } );
	assert.deepEqual( handoffs[ 3 ], { value: 'An unavailable similarity service', reviewed: '' },
		'Unavailable search is not treated as an authoritative negative' );

	type( 'A pending title during composition' );
	assert.equal( submit( create ), true );
	input.dispatchEvent( new window.Event( 'compositionstart' ) );
	assert.equal( create.disabled, true );
	assert.equal( requests[ 14 ].request.aborted, true );
	resolve( 14 );
	assert.equal( handoffs.length, 4 );
	assert.equal( submit(), true, 'Do not submit an unfinished IME composition' );
	input.dispatchEvent( new window.Event( 'compositionend' ) );
	assert.equal( timers.size, 1, 'Composition end schedules the completed title' );

	type( '' );
	assert.equal( create.disabled, true );
	assert.equal( submit(), true, 'Whitespace/empty titles cannot submit' );
} );

// Run the same FR/EN policy corpus as the standalone PHP tests, using the
// actual AddArgument browser controller and the server-exported pattern.
test( 'editorial punctuation is normalized for search and corrected only on Continue', async ( t ) => {
	// A one-word title still takes the immediate Continue path after the
	// automatic search threshold changes to two words.
	const cases = [ ...require( '../fixtures/editorial-title.json' ), [ 'Science.', 'Science' ] ];
	const policy = require( '../../resources/editorial-title.json' );
	const env = await environment(
		'<form id="wk-addargument-form" data-state="idle"><input name="parent" value="10"><input name="relation" value="Pro argument">' +
		'<input name="intent" value="create"><input name="reviewed"><input name="wktitleoriginal">' +
		'<input id="wk-addargument-query" name="q"><button id="wk-addargument-create">Continue</button>' +
		'<p id="wk-addargument-period-notice" hidden></p><div id="wk-addargument-announcement"></div><div id="wk-addargument-results"></div></form>'
	);
	t.after( env.close );
	const { window, $ } = env;
	const form = window.document.getElementById( 'wk-addargument-form' );
	form.dataset.periodProtectedEnd = policy.protectedEnd;
	const input = form.elements.q;
	const create = window.document.getElementById( 'wk-addargument-create' );
	const notice = window.document.getElementById( 'wk-addargument-period-notice' );
	const requests = [];
	const timers = new Map();
	let serial = 0;
	window.setTimeout = ( callback ) => {
		timers.set( ++serial, callback );
		return serial;
	};
	window.clearTimeout = ( id ) => timers.delete( id );
	window.mw.msg = ( key ) => key;
	window.mw.Api = function () {
		this.get = ( params ) => {
			const deferred = $.Deferred();
			const request = deferred.promise();
			request.abort = () => {};
			requests.push( { params, deferred } );
			return request;
		};
	};
	env.run( 'modules/features/addArgument.js' );
	function submit() {
		const event = new window.SubmitEvent( 'submit', { cancelable: true, submitter: create } );
		form.dispatchEvent( event );
		return event.defaultPrevented;
	}
	let handoffs = 0;
	form.requestSubmit = ( button ) => {
		assert.equal( button, create );
		assert.equal( submit(), false, 'Reviewed title submits natively' );
		handoffs++;
	};
	function type( value ) {
		input.value = value;
		input.dispatchEvent( new window.Event( 'input' ) );
	}
	function resolve() {
		requests.at( -1 ).deferred.resolve( {
			wikidebatesargumentcandidates: { status: 'missing', similar: [], searchAvailable: true }
		} );
	}
	for ( const [ original, expected ] of cases ) {
		type( '' );
		// Avoid relying on native input handling of newline/control characters.
		type( original );
		assert.equal( input.value, original, 'Typing is not rewritten' );
		assert.equal( notice.hidden, true );
		const before = requests.length;
		const callbacks = [ ...timers.values() ];
		timers.clear();
		callbacks.forEach( callback => callback() );
		if ( requests.length > before ) {
			assert.equal( requests.at( -1 ).params.q, expected, 'Automatic search uses normalized title' );
			resolve();
		}
		const wasPrevented = submit();
		if ( wasPrevented ) {
			assert.equal( requests.at( -1 ).params.q, expected, 'Immediate search uses normalized title' );
			resolve();
		}
		assert.equal( input.value.trim(), expected, 'Continue applies punctuation policy' );
		const corrected = original.trim() !== expected;
		assert.equal( notice.hidden, !corrected );
		assert.equal( form.elements.wktitleoriginal.value, corrected ? original.trim() : '' );
		if ( corrected ) {
			assert.equal( notice.textContent, 'wikidebates-title-period-removed' );
		}
		assert.equal( form.elements.reviewed.value, expected );
	}
	assert.ok( handoffs > 0, 'Short titles also reach the native handoff' );
} );
