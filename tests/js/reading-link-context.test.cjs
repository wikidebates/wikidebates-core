const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const { environment, tick } = require( './fixture.cjs' );

async function waitFor( predicate ) {
	for ( let i = 0; i < 100; i++ ) {
		if ( predicate() ) return;
		await tick();
	}
	assert.ok( predicate(), 'Expected reading state was reached' );
}

const parentPage = 'Parent A';
const childPage = 'Hausse de 10 %';
const siblingPage = 'Sibling C';
const parentEdit = '/wiki/Special:FormEdit/Debate/Root?section=pro';
const childEdit = '/wiki/Special:FormEdit/Argument/Parent_A?section=objections';
const parentHref = '/w/index.php?title=Parent_A';
const childHref = '/w/index.php?title=' + encodeURIComponent( childPage );
const heading = ( edit ) => '<h2><span class="bouton-modifier"><a href="' + edit + '">Edit list</a></span></h2>';
const children = heading( childEdit ) + '<ul class="argument-list contre">' +
	'<li class="argument"><div class="argument-title" id="child-title"><a href="' + childHref + '">Child label</a></div></li>' +
	'<li class="argument"><div class="argument-title"><a href="/wiki/Sibling_C">Sibling label</a></div></li></ul>';
const source = '<h1 id="firstHeading">Debate</h1><div id="bodyContent">' + heading( parentEdit ) +
	'<ul class="argument-list pour"><li class="argument level-1">' +
	'<div class="argument-title" id="parent-title"><a href="' + parentHref + '">Parent label</a></div>' +
	'<div class="argument-wrapper">' + children + '</div></li></ul></div>';

async function reader( t, skin ) {
	const env = await environment( source, { skin, wgWikidebatesReadingFragments: true } );
	t.after( env.close );
	const { window, $, run } = env;
	const requests = [];
	window.scrollTo = () => {};
	window.mw.Api = function () {
		this.get = ( params ) => {
			const deferred = $.Deferred();
			requests.push( { params, deferred } );
			return deferred.promise();
		};
	};
	run( 'modules/common/parse.js' );
	run( 'modules/reading/core.js' );
	run( 'modules/reading/ui.' + skin + '.js' );
	const WK = window.Wikidebates, D = window.document;
	const copied = [];
	Object.defineProperty( window.navigator, 'clipboard', { configurable: true,
		value: { writeText: ( value ) => { copied.push( value ); return Promise.resolve(); } } } );
	const reply = ( request = requests.at( -1 ), html ) => request.deferred.resolve( {
		wikidebatesreading: { html: html || '<p>Content</p>' + children }
	} );
	const ready = () => waitFor( () => D.querySelector( '.wk-reading-h1' ) &&
		!D.querySelector( '#wk-reading-content' ).hasAttribute( 'aria-busy' ) );
	function expectLinks( page, detail, edit ) {
		assert.equal( WK.WK_READING.state._wkCurrentPage, page );
		assert.equal( WK.WK_READING.state.h1Links.detailHref, detail );
		assert.equal( WK.WK_READING.state.h1Links.editHref, edit );
		assert.equal( D.querySelector( '#wk-reading-panel' ).dataset.wkDetailHref, detail );
		assert.equal( D.querySelector( '#wk-reading-panel' ).dataset.wkEditTitleHref, edit );
		assert.equal( D.querySelector( '.wk-h1-menu__detail' ).getAttribute( 'href' ), detail );
		assert.equal( D.querySelector( skin === 'minerva' ? '.wk-h1-menu__edit' : '.bouton-modifier.wk-h1-btn a' ).getAttribute( 'href' ), edit );
	}
	return { ...env, WK, D, requests, reply, ready, copied, expectLinks };
}

for ( const skin of [ 'vector', 'minerva' ] ) {
	test( skin + ': direct nested opening captures ancestor actions and parent return updates pending controls and copied URL', async ( t ) => {
		const { WK, D, window, requests, reply, ready, copied, expectLinks } = await reader( t, skin );
		WK.wkOpenReadingModeFromTitleEl( D.getElementById( 'child-title' ) );
		assert.equal( requests[ 0 ].params.page, childPage, 'query-string % title opens the correct page' );
		reply(); await ready();
		expectLinks( childPage, childHref, childEdit );
		assert.equal( window.history.state.chain[ 1 ].editHref, parentEdit );
		D.querySelector( '#wk-reading-stack [data-page="Parent A"]' ).click();
		expectLinks( parentPage, parentHref, parentEdit );
		assert.equal( D.querySelector( '#wk-reading-content' ).getAttribute( 'aria-busy' ), 'true' );
		assert.equal( window.history.state.h1Links.detailHref, parentHref, 'history is saved after action synchronization' );
		reply(); await ready();
		D.querySelector( '.wk-icon-more' ).click();
		D.querySelector( '.wk-h1-menu__copy' ).click();
		await waitFor( () => copied.length === 1 );
		assert.equal( copied[ 0 ], new URL( parentHref, window.location.href ).href );
	} );

	test( skin + ': nested clicks, siblings and real history back/forward retain the right editable list', async ( t ) => {
		const { WK, D, window, reply, ready, expectLinks } = await reader( t, skin );
		WK.wkOpenReadingModeFromTitleEl( D.getElementById( 'parent-title' ) );
		reply(); await ready();
		WK.wkOpenReadingModeFromTitleEl( D.querySelector( '#wk-reading-content #child-title' ) );
		reply(); await ready();
		expectLinks( childPage, childHref, childEdit );
		D.querySelector( '.wk-reading-siblings__link[data-page="Sibling C"]' ).click();
		reply( undefined, '' ); await ready();
		expectLinks( siblingPage, '/wiki/Sibling%20C', childEdit );
		for ( const [ direction, page, detail, edit ] of [
			[ 'back', childPage, childHref, childEdit ],
			[ 'back', parentPage, parentHref, parentEdit ],
			[ 'forward', childPage, childHref, childEdit ],
			[ 'forward', siblingPage, '/wiki/Sibling%20C', childEdit ]
		] ) {
			window.history[ direction ]();
			await waitFor( () => WK.WK_READING.state._wkCurrentPage === page );
			await ready();
			expectLinks( page, detail, edit );
		}
	} );
}

test( 'same argument occurrences preserve independent edit context; direct unknown context never inherits an old edit', async ( t ) => {
	const { WK, window, D, reply, ready, expectLinks } = await reader( t, 'vector' );
	const first = [ { page: parentPage, title: 'First list', type: 'pour', editHref: '/edit/first', detailHref: parentHref } ];
	WK.wkOpenReadingModeFromPageTitle( parentPage, first );
	first[ 0 ].editHref = '/mutated';
	reply(); await ready();
	WK.wkOpenReadingModeFromPageTitle( parentPage, [ { ...first[ 0 ], editHref: '/edit/second' } ] );
	await ready(); expectLinks( parentPage, parentHref, '/edit/second' );
	window.history.back();
	await waitFor( () => WK.WK_READING.state.h1Links.editHref === '/edit/first' );
	await ready(); expectLinks( parentPage, parentHref, '/edit/first' );
	WK.wkOpenReadingModeFromPageTitle( 'Unknown', [ { page: 'Unknown', title: 'Unknown' } ], { history: false } );
	assert.equal( D.querySelector( '.wk-h1-menu__detail' ).getAttribute( 'href' ), '/wiki/Unknown' );
	assert.equal( WK.WK_READING.state.h1Links.editHref, '#' );
} );

test( 'older history restores matching current context but never guesses an unknown ancestor or uses stale child links', async ( t ) => {
	const { WK, window, D, reply, ready, expectLinks } = await reader( t, 'vector' );
	const restore = ( page, chain, h1Links ) => window.dispatchEvent( new window.PopStateEvent( 'popstate', {
		state: { wkReading: 1, wkReadingVersion: 2, page, chain, h1Links }
	} ) );
	const chain = [ { page: parentPage, title: 'Parent' }, { page: childPage, title: 'Child' } ];
	restore( childPage, chain, { detailHref: childHref, editHref: childEdit } );
	reply(); await ready(); expectLinks( childPage, childHref, childEdit );
	D.querySelector( '#wk-reading-stack button[data-page="Parent A"]' ).click();
	reply(); await ready(); expectLinks( parentPage, '/wiki/Parent%20A', '#' );
	restore( parentPage, [ chain[ 0 ] ], { detailHref: childHref, editHref: childEdit } );
	await ready(); expectLinks( parentPage, '/wiki/Parent%20A', '#' );
} );

test( 'late child response and retry cannot restore an obsolete action context', async ( t ) => {
	const { WK, D, requests, reply, ready, expectLinks, window } = await reader( t, 'vector' );
	WK.wkOpenReadingModeFromTitleEl( D.getElementById( 'child-title' ) );
	const childRequest = requests[ 0 ];
	D.querySelector( '#wk-reading-stack button[data-page="Parent A"]' ).click();
	requests.at( -1 ).deferred.reject( 'http' );
	await ready(); expectLinks( parentPage, parentHref, parentEdit );
	const historyLength = window.history.length;
	D.querySelector( '.wk-reading-retry' ).click();
	reply(); await ready();
	reply( childRequest, '<p>Late child</p>' );
	await tick(); await tick();
	expectLinks( parentPage, parentHref, parentEdit );
	assert.equal( window.history.length, historyLength );
	assert.doesNotMatch( D.querySelector( '#wk-reading-content' ).textContent, /Late child/ );
} );


// Large native lists exercise the common renderer through real ordinary
// navigation and browser history, rather than a separate test-only renderer.
for ( const skin of [ 'vector', 'minerva' ] ) {
	test( skin + ': ordinary sibling navigation retains all unchanged DOM rows and links', async ( t ) => {
		const { WK, D, window, reply, ready } = await reader( t, skin );
		const entries = Array.from( { length: 60 }, ( _, i ) => ( { page: 'Fixture ' + i, title: 'Argument ' + i } ) );
		const state = WK.WK_READING.state;
		state.siblingsByDepth[ 1 ] = entries;
		const open = ( i, side = 'pour' ) => WK.wkOpenReadingModeFromPageTitle( entries[ i ].page,
			[ { page: '', title: 'Debate' }, { ...entries[ i ], type: side } ] );
		open( 0 );
		reply(); await ready();
		const sidebar = D.getElementById( 'wk-reading-siblings' );
		const list = sidebar.querySelector( 'ul' );
		const label = sidebar.querySelector( '.wk-reading-siblings__label' );
		const rows = Array.from( list.children );
		const controls = rows.map( row => row.querySelector( '.wk-reading-siblings__title' ).firstElementChild );
		const observer = new window.MutationObserver( () => {} );
		observer.observe( sidebar, { subtree: true, childList: true, attributes: true, characterData: true } );
		t.after( () => observer.disconnect() );

		// Real link activation goes through the normal delegated click handler.
		controls[ 1 ].click();
		const mutations = observer.takeRecords();
		assert.ok( mutations.length > 0 );
		assert.ok( mutations.every( change => rows[ 0 ].contains( change.target ) || rows[ 1 ].contains( change.target ) ),
			'Only the old and new current rows may mutate' );
		assert.equal( sidebar.querySelector( 'ul' ), list );
		assert.equal( sidebar.querySelector( '.wk-reading-siblings__label' ), label );
		assert.ok( rows.every( ( row, i ) => list.children[ i ] === row ), 'All sixty list items are retained' );
		assert.equal( controls.slice( 2 ).filter( ( control, i ) => rows[ i + 2 ].contains( control ) ).length, 58 );
		assert.equal( list.querySelector( '[aria-current="location"]' ).textContent, 'Argument 1' );
		assert.equal( rows[ 0 ].querySelector( 'a' ).dataset.page, 'Fixture 0' );
		assert.equal( rows[ 0 ].querySelector( 'a' ).getAttribute( 'href' ), '/wiki/Fixture%200' );
		assert.equal( list.querySelector( '.wk-reading-siblings__completed' ), null );
		assert.equal( state._wkCurrentPage, 'Fixture 1' );
		reply(); await ready();

		// History restores a cloned snapshot. It must not rebuild the list.
		window.history.back();
		await waitFor( () => state._wkCurrentPage === 'Fixture 0' );
		await ready();
		assert.equal( sidebar.querySelector( 'ul' ), list );
		assert.ok( rows.every( ( row, i ) => list.children[ i ] === row ) );
		assert.equal( list.querySelector( '[aria-current="location"]' ).textContent, 'Argument 0' );
		assert.equal( rows[ 59 ].querySelector( 'a' ), controls[ 59 ] );

		// A renamed title patches text only, and an identical render is a no-op.
		state.siblingsByDepth[ 1 ] = entries.map( ( entry, i ) => i === 59 ? { ...entry, title: 'Renamed argument' } : entry );
		observer.takeRecords();
		WK.wkOpenReadingModeFromPageTitle( 'Fixture 0', state.chain, { history: false } );
		const renamed = observer.takeRecords();
		assert.ok( renamed.length > 0 );
		assert.ok( renamed.every( change => rows[ 59 ].contains( change.target ) ) );
		assert.equal( rows[ 59 ].querySelector( 'a' ), controls[ 59 ] );
		assert.equal( controls[ 59 ].textContent, 'Renamed argument' );
		WK.wkOpenReadingModeFromPageTitle( 'Fixture 0', state.chain, { history: false } );
		assert.equal( observer.takeRecords().length, 0, 'Identical render does not write to the sidebar' );
		await ready();

		// A different ordered list at the same depth, or another camp, needs
		// a fresh list. This covers navigation into another branch of the tree.
		state.siblingsByDepth[ 1 ] = [ entries[ 0 ], entries[ 2 ] ];
		open( 0 );
		const changed = sidebar.querySelector( 'ul' );
		assert.notEqual( changed, list );
		assert.deepEqual( Array.from( changed.children, row => row.textContent ), [ 'Argument 0', 'Argument 2' ] );
		open( 0, 'contre' );
		const con = sidebar.querySelector( 'ul' );
		assert.notEqual( con, changed );
		assert.ok( con.matches( '.is-con:not(.is-pro)' ) );
		assert.equal( con.querySelector( '[aria-current]' ).textContent, 'Argument 0' );
		await ready();
	} );
}


for ( const skin of [ 'vector', 'minerva' ] ) {
	test( skin + ': breadcrumb updates retain ancestors and use the latest navigation context', async ( t ) => {
		const { WK, D, window, reply, ready, expectLinks } = await reader( t, skin );
		const root = { page: '', title: 'Debate' };
		const parent = { page: parentPage, title: 'Parent', type: 'pour', detailHref: parentHref, editHref: '/edit/first' };
		const child = { page: childPage, title: 'Child', type: 'contre', detailHref: childHref, editHref: childEdit };
		const open = chain => WK.wkOpenReadingModeFromPageTitle( chain.at( -1 ).page, chain, { history: false } );
		open( [ root, parent, child ] );
		reply(); await ready();
		const stack = D.getElementById( 'wk-reading-stack' );
		const [ rootNode, parentNode, current ] = Array.from( stack.children );
		const observer = new window.MutationObserver( () => {} );
		observer.observe( stack, { subtree: true, childList: true, attributes: true, characterData: true } );
		t.after( () => observer.disconnect() );
		open( [ root, { ...parent, editHref: '/edit/latest' }, child ] );
		assert.equal( observer.takeRecords().length, 0, 'Identical visible trail performs no DOM writes' );
		assert.equal( stack.children[ 0 ], rootNode );
		assert.equal( stack.children[ 1 ], parentNode );
		assert.equal( stack.children[ 2 ], current );
		await ready();
		const sibling = { page: siblingPage, title: 'Sibling', type: 'contre', editHref: childEdit };
		open( [ root, { ...parent, editHref: '/edit/latest' }, sibling ] );
		const mutations = observer.takeRecords();
		assert.ok( mutations.length > 0 );
		assert.ok( mutations.every( change => current.contains( change.target ) ) );
		assert.equal( stack.children[ 0 ], rootNode );
		assert.equal( stack.children[ 1 ], parentNode );
		assert.equal( stack.children[ 2 ], current );
		assert.equal( current.textContent, 'Sibling' );
		assert.equal( current.dataset.page, siblingPage );
		reply(); await ready();

		parentNode.click();
		assert.equal( stack.children.length, 2 );
		assert.equal( stack.children[ 0 ], rootNode );
		assert.equal( stack.children[ 1 ].getAttribute( 'aria-current' ), 'location' );
		assert.notEqual( stack.children[ 1 ], parentNode, 'An ancestor becoming current uses a non-button' );
		assert.equal( parentNode.isConnected, false );
		expectLinks( parentPage, parentHref, '/edit/latest' );
		reply(); await ready();
		parentNode.click();
		assert.equal( WK.WK_READING.state._wkCurrentPage, parentPage );
	} );
}
