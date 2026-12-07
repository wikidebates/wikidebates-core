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
