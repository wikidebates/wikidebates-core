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
		D.dispatchEvent( new window.KeyboardEvent( 'keydown', { key: 'Escape', bubbles: true, cancelable: true } ) );
		assert.equal( D.querySelector( '#wk-reading-mode' ), null );
		assert.equal( D.activeElement.id, 'opener' );
		assert.equal( D.documentElement.classList.contains( 'wk-reading-active' ), false );
		assert.equal( closed, 1 );
		assert.equal( WK.wkReadingRenderActivityFragment( D.body, '<p>Forbidden</p>' ), false );
	} );
}
