const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const { environment, tick } = require( './fixture.cjs' );

for ( const skin of [ 'vector', 'minerva' ] ) {
	test( skin + ': a hosted activity reuses the reader and opens argument links outside it', async ( t ) => {
		const env = await environment( '<button id="opener">Open</button><div id="bodyContent"></div>', { skin } );
		t.after( env.close );
		const { window, $, run } = env;
		const D = window.document;
		window.scrollTo = () => {};
		let requests = 0, closed = 0;
		window.mw.Api = function () {
			this.get = () => { requests++; return $.Deferred().reject( 'unexpected' ).promise(); };
		};
		run( 'modules/common/parse.js' );
		run( 'modules/reading/core.js' );
		run( 'modules/reading/ui.' + skin + '.js' );
		run( 'modules/features/view.ns0.js' );
		const WK = window.Wikidebates;
		const before = window.location.href;
		D.getElementById( 'opener' ).focus();
		assert.equal( WK.wkOpenReadingActivity( {
			title: 'Fictitious activity',
			mount( content ) {
				assert.equal( WK.wkReadingRenderActivityFragment( content,
					'<h2 id="Summary">Summary</h2><ul class="argument-list is-pro">' +
					'<li class="argument level-1"><div class="argument-title"><a href="/wiki/Fictitious">Fictitious</a>' +
					'<a class="bouton-modifier" href="/w/index.php?title=Fictitious&action=edit">Modify</a></div></li></ul>' ), true );
			},
			onClose() { closed++; }
		} ), true );
		const root = D.querySelector( '#wk-reading-mode[data-wk-reading-activity]' );
		assert.ok( root );
		assert.equal( D.activeElement.id, 'wk-reading-content' );
		const heading = () => root.querySelector( skin === 'minerva' ? '.wk-reading-full-title' : '.wk-reading-h1__title' );
		let title = heading();
		assert.equal( title.textContent, 'Fictitious activity' );
		if ( skin === 'minerva' ) {
			assert.equal( title.parentElement.id, 'wk-reading-content' );
			assert.equal( root.querySelector( '.wk-reading-h1__title' ).getAttribute( 'aria-hidden' ), 'true' );
		} else assert.equal( title.closest( '#wk-reading-content' ), null );
		assert.equal( title.getAttribute( 'aria-hidden' ), null );
		assert.equal( WK.wkReadingSetActivityHeading( 'Current argument', 'con', true ), true );
		title = heading();
		assert.equal( title.textContent, 'Current argument' );
		assert.ok( title.classList.contains( 'is-con' ) );
		assert.equal( D.activeElement, title );
		assert.equal( WK.wkReadingSetActivityHeading( 'Bilan', null, false ), true );
		title = heading();
		assert.equal( title.textContent, 'Bilan' );
		assert.ok( !title.classList.contains( 'wk-icon-argument' ) );
		assert.equal( root.querySelectorAll( '.wk-reading-h1__title' ).length, 1 );
		assert.equal( root.querySelectorAll( '.wk-reading-full-title' ).length, skin === 'minerva' ? 1 : 0 );
		assert.equal( window.history.state.wkReadingActivity, 1 );
		assert.deepEqual( Object.keys( window.history.state ).sort(), [ 'wkReading', 'wkReadingActivity', 'wkReadingSession', 'wkReadingStep' ] );
		assert.equal( D.querySelectorAll( '#wk-reading-mode' ).length, 1 );
		assert.equal( D.getElementById( 'wk-reading-left' ), null );
		assert.equal( D.getElementById( 'wk-reading-navbtn' ), null );
		assert.equal( WK.wkOpenReadingActivity( { title: 'Nested', mount() {} } ), false );
		for ( const link of root.querySelectorAll( '.argument-title a' ) ) {
			assert.equal( link.target, '_blank' );
			assert.ok( link.relList.contains( 'noopener' ) );
			assert.equal( link.textContent.length > 0, true );
			const event = $.Event( 'click' );
			$( link ).triggerHandler( event );
			// Simulate the document delegation without triggering jsdom navigation.
			const bubble = $.Event( 'click' );
			$( link ).trigger( bubble );
			assert.equal( bubble.isDefaultPrevented(), false );
		}
		await tick();
		assert.equal( requests, 0 );
		assert.equal( window.location.href, before );
		const popped = new Promise( resolve => window.addEventListener( 'popstate', resolve, { once: true } ) );
		D.dispatchEvent( new window.KeyboardEvent( 'keydown', { key: 'Escape', bubbles: true, cancelable: true } ) );
		assert.equal( D.querySelector( '#wk-reading-mode' ), null );
		assert.equal( D.activeElement.id, 'opener' );
		assert.equal( D.documentElement.classList.contains( 'wk-reading-active' ), false );
		assert.equal( closed, 1 );
		assert.equal( WK.wkReadingSetActivityHeading( 'Closed', null, true ), false );
		assert.equal( WK.wkReadingRenderActivityFragment( D.body, '<p>Forbidden</p>' ), false );
		await popped;
		assert.equal( window.history.state, null );
		assert.equal( WK.wkOpenReadingActivity( { title: 'Reopen', mount() {}, onClose() { closed++; } } ), true );
		const back = new Promise( resolve => window.addEventListener( 'popstate', resolve, { once: true } ) );
		window.history.back();
		await back;
		assert.equal( D.querySelector( '#wk-reading-mode' ), null );
		assert.equal( closed, 2 );
	} );
}

test( 'Vector activity follows the vertical viewport without setting a horizontal dimension', async ( t ) => {
	const env = await environment( '<div id="bodyContent"></div>' );
	t.after( env.close );
	const { window, run } = env;
	const D = window.document;
	let adapter, frame, canceled = false;
	window.Wikidebates.wkReadingSetAdapter = next => { adapter = next; };
	window.requestAnimationFrame = callback => { frame = callback; return 42; };
	window.cancelAnimationFrame = id => { assert.equal( id, 42 ); canceled = true; };
	run( 'modules/reading/ui.vector.js' );
	const ui = adapter.ensureUi( { activity: true } );
	ui.root.style.top = '0px';
	let containerTop = -180;
	ui.root.getBoundingClientRect = () => ( { top: containerTop + parseFloat( ui.root.style.top ) } );
	frame();
	assert.equal( ui.root.style.top, '180px' );
	containerTop = -245;
	window.dispatchEvent( new window.Event( 'scroll' ) );
	assert.equal( ui.root.style.top, '245px' );
	containerTop = -200;
	D.body.dispatchEvent( new window.Event( 'scroll', { bubbles: false } ) );
	assert.equal( ui.root.style.top, '200px', 'Capture non-bubbling ancestor scroll' );
	containerTop = -210;
	ui.content.dispatchEvent( new window.Event( 'scroll', { bubbles: false } ) );
	assert.equal( ui.root.style.top, '200px', 'Internal content scroll does not reposition the root' );
	containerTop = -30;
	window.dispatchEvent( new window.Event( 'resize' ) );
	assert.equal( ui.root.style.top, '30px' );
	for ( const property of [ 'position', 'width', 'left', 'right', 'maxWidth', 'marginInline' ] ) {
		assert.equal( ui.root.style[property], '' );
	}
	adapter.closeUi();
	assert.ok( canceled );
	containerTop = -50;
	D.body.dispatchEvent( new window.Event( 'scroll', { bubbles: false } ) );
	window.dispatchEvent( new window.Event( 'scroll' ) );
	assert.equal( ui.root.style.top, '30px', 'Closed activity no longer tracks the viewport' );
	const ordinary = adapter.ensureUi();
	assert.equal( ordinary.root.style.top, '', 'Ordinary reading is not repositioned' );
	adapter.closeUi();
} );


for ( const skin of [ 'vector', 'minerva' ] ) {
	test( skin + ': hosted sibling patches preserve controls and use the latest selection callback', async ( t ) => {
		const env = await environment( '<div id="bodyContent"></div>', { skin } );
		t.after( env.close );
		const { window, run } = env, D = window.document;
		window.scrollTo = () => {};
		run( 'modules/common/parse.js' );
		run( 'modules/reading/core.js' );
		run( 'modules/reading/ui.' + skin + '.js' );
		const WK = window.Wikidebates;
		assert.equal( WK.wkOpenReadingActivity( { title: 'Assessment', siblings: true, mount() {} } ), true );
		const sidebar = D.getElementById( 'wk-reading-siblings' );
		const entries = Array.from( { length: 60 }, ( _, i ) => ( {
			id: 'a-' + i, title: 'Argument ' + i, completed: i === 2, completedLabel: 'Evaluated'
		} ) );
		const selections = [];
		const render = ( current, tag, side = 'pro', items = entries ) =>
			WK.wkReadingSetActivitySiblings( side, side, items, current, id => selections.push( [ tag, id ] ) );
		assert.equal( render( 'a-0', 'initial' ), true );
		const list = sidebar.querySelector( 'ul' );
		const rows = Array.from( list.children );
		const control = row => row.querySelector( '.wk-reading-siblings__title' ).firstElementChild;
		const controls = rows.map( control );
		const priorCheck = rows[ 2 ].querySelector( '.wk-reading-siblings__completed' );
		const observer = new window.MutationObserver( () => {} );
		observer.observe( sidebar, { subtree: true, childList: true, attributes: true, characterData: true } );
		t.after( () => observer.disconnect() );

		// The prior argument gains a check and the next becomes current.
		entries[ 0 ].completed = true;
		render( 'a-1', 'second' );
		const mutations = observer.takeRecords();
		assert.ok( mutations.length > 0 );
		assert.ok( mutations.every( change => rows[ 0 ].contains( change.target ) || rows[ 1 ].contains( change.target ) ) );
		assert.equal( sidebar.querySelector( 'ul' ), list );
		assert.ok( rows.every( ( row, i ) => list.children[ i ] === row ) );
		assert.equal( rows.slice( 2 ).filter( ( row, i ) => control( row ) === controls[ i + 2 ] ).length, 58 );
		assert.equal( rows[ 2 ].querySelector( '.wk-reading-siblings__completed' ), priorCheck );
		assert.equal( control( rows[ 0 ] ).getAttribute( 'aria-label' ), 'Argument 0 — Evaluated' );
		assert.equal( rows[ 0 ].querySelector( '.wk-reading-siblings__completed' ).getAttribute( 'aria-hidden' ), 'true' );
		assert.equal( control( rows[ 1 ] ).getAttribute( 'aria-current' ), 'location' );
		assert.equal( sidebar.querySelector( 'a' ), null );

		// A retained button must not be bound to the previous argument closure.
		controls[ 59 ].click();
		assert.deepEqual( selections, [ [ 'second', 'a-59' ] ] );
		controls[ 1 ].click();
		assert.equal( selections.length, 1, 'Detached old control has no action' );

		render( 'a-2', 'third' );
		assert.equal( rows[ 2 ].querySelector( '.wk-reading-siblings__completed' ), priorCheck );
		assert.equal( priorCheck.getAttribute( 'role' ), 'img' );
		assert.equal( priorCheck.getAttribute( 'aria-label' ), 'Evaluated' );
		assert.equal( priorCheck.hasAttribute( 'aria-hidden' ), false );
		entries[ 2 ].completed = false;
		const current = control( rows[ 2 ] );
		observer.takeRecords();
		render( 'a-2', 'partial' );
		assert.equal( control( rows[ 2 ] ), current );
		assert.equal( rows[ 2 ].querySelector( '.wk-reading-siblings__completed' ), null );
		assert.ok( observer.takeRecords().every( change => rows[ 2 ].contains( change.target ) ) );
		entries[ 0 ].completedLabel = 'Completed';
		render( 'a-2', 'label' );
		assert.equal( control( rows[ 0 ] ).getAttribute( 'aria-label' ), 'Argument 0 — Completed' );
		observer.takeRecords();
		render( 'a-2', 'latest', 'pro', entries.map( entry => ( { ...entry } ) ) );
		assert.equal( observer.takeRecords().length, 0, 'An identical snapshot performs no DOM writes' );
		controls[ 59 ].click();
		assert.deepEqual( selections.at( -1 ), [ 'latest', 'a-59' ] );

		// Switching camp and clearing the summary invalidate old controls.
		render( 'a-2', 'other camp', 'con' );
		assert.notEqual( sidebar.querySelector( 'ul' ), list );
		assert.equal( list.isConnected, false );
		assert.ok( sidebar.querySelector( 'ul' ).matches( '.is-con:not(.is-pro)' ) );
		controls[ 59 ].click();
		assert.equal( selections.length, 2 );
		const conLink = sidebar.querySelector( 'button' );
		assert.equal( WK.wkReadingSetActivitySiblings( null, '', [], null, null ), true );
		assert.equal( sidebar.children.length, 0 );
		conLink.click();
		assert.equal( selections.length, 2 );
		render( 'a-0', 'again' );
		assert.equal( sidebar.querySelectorAll( 'li' ).length, 60 );
		assert.equal( sidebar.querySelector( '[aria-current]' ).textContent, 'Argument 0' );
	} );
}


for ( const skin of [ 'vector', 'minerva' ] ) {
	test( skin + ': assessment breadcrumb preserves the debate control and patches only the active argument', async ( t ) => {
	const env = await environment( '<h1 id="firstHeading">Debate</h1><div id="bodyContent"></div>', { skin } );
	t.after( env.close );
	const { window, run } = env, D = window.document;
	window.scrollTo = () => {};
	run( 'modules/common/parse.js' );
	run( 'modules/reading/core.js' );
	run( 'modules/reading/ui.' + skin + '.js' );
	const WK = window.Wikidebates;
	let closed = 0;
	assert.equal( WK.wkOpenReadingActivity( { title: 'Assessment', debateTitle: 'Debate', siblings: true,
		mount() {}, onClose() { closed++; } } ), true );
	WK.wkReadingSetActivityHeading( 'A', 'pro', false );
	const stack = D.getElementById( 'wk-reading-stack' );
	assert.equal( stack.hidden, false );
	const [ root, current ] = Array.from( stack.children );
	const observer = new window.MutationObserver( () => {} );
	observer.observe( stack, { subtree: true, childList: true, attributes: true, characterData: true } );
	t.after( () => observer.disconnect() );
	WK.wkReadingSetActivityHeading( 'B', 'con', false );
	assert.equal( stack.children[ 0 ], root );
	assert.equal( stack.children[ 1 ], current );
	assert.equal( current.textContent, 'B' );
	assert.ok( current.matches( '.is-current.is-con:not(.is-pro)' ) );
	assert.ok( observer.takeRecords().every( change => current.contains( change.target ) ) );
	WK.wkReadingSetActivityHeading( 'B', 'con', false );
	assert.equal( observer.takeRecords().length, 0 );
	root.click();
	assert.equal( closed, 1 );
	assert.equal( D.getElementById( 'wk-reading-mode' ), null );
} );
}
