const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const { environment } = require( './fixture.cjs' );

test( 'debounced search displays explicit identity-bound POST buttons and drops stale results', async ( t ) => {
	const env = await environment(
		'<form id="wk-addargument-form"><input name="parent" value="10"><input name="relation" value="Pro argument">' +
		'<input id="wk-addargument-query" name="q"><input name="reviewed"><button id="wk-addargument-create">Create</button></form><form id="wk-addargument-attach"><input name="q"></form>' +
		'<div id="wk-addargument-results"></div>'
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
	assert.equal( button.name, 'child' );
	assert.equal( button.value, '20:30' );
	assert.equal( button.form.id, 'wk-addargument-attach' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).disabled, true, 'An exact match cannot offer creation' );
	assert.equal( input.form.elements.reviewed.value, 'A third possible argument' );
	assert.equal( window.document.getElementById( 'wk-addargument-attach' ).elements.q.value, 'A third possible argument' );
	type( 'Short' );
	assert.equal( input.form.elements.reviewed.value, '', 'Typing invalidates the reviewed result' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).disabled, false );
	assert.equal( results.querySelector( 'button' ), null );
	assert.equal( timers.size, 0 );
	assert.equal( results.querySelector( '.wk-addargument__status' ).dataset.state, 'short' );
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
		], searchAvailable: true }
	} );
	assert.equal( results.querySelector( '.wk-addargument__status' ).dataset.state, 'similar' );
	assert.equal( results.querySelectorAll( '.wk-addargument__candidate' ).length, 1 );
	assert.equal( input.form.dataset.state, 'similar' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).disabled, false );
	type( 'An entirely different argument' );
	fireTimer();
	requests[ 4 ].deferred.resolve( {
		wikidebatesargumentcandidates: { status: 'missing', similar: [], searchAvailable: true }
	} );
	assert.equal( results.querySelector( '.wk-addargument__status' ).dataset.state, 'no-results' );
	assert.equal( results.querySelector( 'button' ), null );
	type( 'A failed search query' );
	fireTimer();
	requests[ 5 ].deferred.reject();
	assert.equal( results.querySelector( '.wk-addargument__status' ).dataset.state, 'search-failed' );
	assert.equal( results.getAttribute( 'aria-busy' ), 'false' );
	assert.equal( window.document.getElementById( 'wk-addargument-create' ).disabled, false );
} );
