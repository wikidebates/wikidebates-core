const test = require( 'node:test' );
const assert = require( 'node:assert/strict' );
const { environment, tick } = require( './fixture.cjs' );

for ( const skin of [ 'vector-2022', 'minerva' ] ) {
	const boot = skin === 'minerva' ? 'minerva' : 'vector';

	test( boot + ' starts once using ResourceLoader dependencies', async ( t ) => {
		const { window, run, loads, close } = await environment( '', { skin } );
		t.after( close );
		let legacyCalls = 0;
		window.Wikidebates.wkLoadI18n = () => {
			legacyCalls++;
			return Promise.resolve();
		};
		run( 'modules/features/scan.js' );
		run( 'modules/boot/' + boot + '.js' );
		run( 'modules/boot/' + boot + '.js' );
		await tick();
		assert.equal( legacyCalls, 0 );
		assert.equal( loads.filter( ( name ) => name === 'ext.wikidebates.' + boot + '.headerButtons' ).length, 1 );
		assert.ok( !loads.includes( 'ext.wikidebates.features.scan' ) );
	} );

	test( boot + ' never reloads the retired SMW tooltip engine', async ( t ) => {
		const { window, $, run, loads, close } = await environment(
			'<main><span class="smw-highlighter">Legacy cached text</span>' +
			'<span class="pf-native-info"><button type="button" popovertarget="info-1">i</button>' +
			'<span id="info-1" popover="auto" data-pf-info-popover="1">Native help</span></span></main>', { skin }
		);
		t.after( close );
		const D = window.document;
		let initialized = 0;
		window.smw = { tooltip: { init: () => initialized++ } };
		run( 'modules/features/scan.js' );
		run( 'modules/boot/' + boot + '.js' );
		window.mw.hook( 'wikipage.ready' ).fire();
		window.mw.hook( 'wikipage.content' ).fire( $( D.querySelector( 'main' ) ) );
		await tick();
		const outer = D.createElement( 'section' );
		outer.innerHTML = '<div><span class="smw-highlighter logo-aide">More</span></div>';
		D.body.appendChild( outer );
		window.mw.hook( 'wikipage.content' ).fire( $( outer ) );
		await tick();
		await tick();
		assert.equal( initialized, 0 );
		assert.ok( !loads.includes( 'ext.wikidebates.features.smwTooltips' ) );
		assert.ok( !loads.includes( 'ext.smw.tooltip' ) );
		assert.equal( D.querySelector( 'button[popovertarget]' ).getAttribute( 'popovertarget' ), 'info-1' );
		assert.equal( D.getElementById( 'info-1' ).textContent, 'Native help' );
	} );
}

// Only supported hover markup justifies loading this module.
test( 'Vector loads map, Wikipedia and local link hovers on demand', async ( t ) => {
	for ( const kind of [ 'hover-map', 'hover-wikipedia', 'hover-link' ] ) {
		const { window, run, loads, close } = await environment(
			'<span><a href="/wiki/Ordinary">Ordinary link</a></span>'
		);
		t.after( close );
		const module = 'ext.wikidebates.features.hover';
		run( 'modules/boot/vector.js' );
		await tick();
		assert.ok( !loads.includes( module ), 'ordinary links cannot trigger a module load' );
		const node = window.document.createElement( 'span' );
		node.className = kind;
		window.document.body.appendChild( node );
		window.mw.hook( 'wikipage.content' ).fire( node );
		await tick();
		assert.equal( loads.filter( ( name ) => name === module ).length, 1, kind );
	}
} );

for ( const skin of [ 'vector', 'vector-2022', 'minerva' ] ) {
	test( skin + ' only suppresses native titles on the intended hover links', async ( t ) => {
		const markup = '<span class="hover-link"><a href="/wiki/Preview" title="Preview">Link</a></span>' +
			'<span class="hover-map"><a href="/wiki/Argument" title="Argument">Map</a></span>' +
			'<a class="ordinary" href="/wiki/Ordinary" title="Ordinary">Ordinary</a>';
		const { window, run, close } = await environment( markup, { skin } );
		t.after( close );
		const D = window.document;
		run( 'modules/boot/' + ( skin === 'minerva' ? 'minerva' : 'vector' ) + '.js' );
		await tick();
		function check( root ) {
			const vector = skin !== 'minerva';
			const link = root.querySelector( '.hover-link a' );
			assert.equal( link.getAttribute( 'title' ), vector ? null : 'Preview' );
			assert.equal( link.getAttribute( 'href' ), '/wiki/Preview', 'navigation is unchanged' );
			assert.equal( root.querySelector( '.hover-map a' ).getAttribute( 'title' ), vector ? null : 'Argument' );
			assert.equal( root.querySelector( '.ordinary' ).getAttribute( 'title' ), 'Ordinary' );
		}
		check( D );
		const inserted = D.createElement( 'section' );
		inserted.innerHTML = markup;
		D.body.appendChild( inserted );
		window.mw.hook( 'wikipage.content' ).fire( inserted );
		await tick();
		check( inserted );
	} );
}

for ( const skin of [ 'vector-2022', 'minerva' ] ) {
	test( skin + ': the idle reader is still preloaded even on an empty page', async ( t ) => {
		const { run, loads, close } = await environment( '', { skin } );
		t.after( close );
		run( 'modules/features/view.ns0.idle.js' );
		assert.ok( loads.includes( 'ext.wikidebates.reading.ui.' + ( skin === 'minerva' ? 'minerva' : 'vector' ) ) );
		assert.ok( !loads.includes( 'ext.wikidebates.common.wikitextParse' ) );
	} );
}


for ( const skin of [ 'vector-2022', 'minerva' ] ) {
	test( skin + ': shared header moves keep controls unique without polling', async ( t ) => {
		const markup = '<h1 id="firstHeading">Title</h1><div id="contentSub"></div>' +
			'<div class="pre-content heading-holder"><div class="tagline"></div></div>' +
			'<div id="mw-normal-catlinks"><ul><li>Category</li></ul></div>' +
			'<div id="bodyContent"><span id="bouton-renommer"><a href="/rename">Rename</a></span>' +
			'<span id="bouton-modifier-sujet"><a href="/subject">Subject</a></span>' +
			'<span id="bouton-modifier-categories"><a href="/category">Categories</a></span></div>';
		const { window, run, close } = await environment( markup, { skin } );
		t.after( close );
		const D = window.document;
		let intervals = 0;
		const originalInterval = window.setInterval;
		window.setInterval = ( ...args ) => { intervals++; return originalInterval.apply( window, args ); };
		run( 'modules/' + ( skin === 'minerva' ? 'minerva' : 'vector' ) + '/headerButtons.js' );
		await tick();
		assert.equal( D.getElementById( 'bouton-renommer' ).parentNode.id, 'firstHeading' );
		assert.equal( D.getElementById( 'bouton-modifier-sujet' ).parentNode,
			D.querySelector( skin === 'minerva' ? '.tagline' : '#contentSub' ) );
		assert.equal( D.getElementById( 'bouton-modifier-categories' ).parentNode, D.querySelector( '#mw-normal-catlinks li' ) );
		window.mw.hook( 'wikipage.content' ).fire( D.getElementById( 'bodyContent' ) );
		await tick();
		assert.equal( D.querySelectorAll( '#bouton-renommer' ).length, 1 );
		assert.equal( intervals, 0 );
	} );
}


for ( const skin of [ 'vector-2022', 'minerva' ] ) {
	test( skin + ': a late language menu receives the existing edit link without a timer loop', async ( t ) => {
		const { window, run, close } = await environment( '<h1 id="firstHeading">Title</h1>' +
			'<span id="bouton-modifier-interlangue"><a href="/languages">Languages</a></span>', { skin } );
		t.after( close );
		const D = window.document;
		D.body.classList.add( 'ns-0', 'is-authenticated' );
		window.Wikidebates.wkMsg = key => key;
		run( 'modules/' + ( skin === 'minerva' ? 'minerva' : 'vector' ) + '/headerButtons.js' );
		await tick();
		assert.ok( D.getElementById( 'bouton-modifier-interlangue' ) );
		const menu = D.createElement( 'div' );
		menu.innerHTML = skin === 'minerva' ? '<ul id="p-tb"></ul>' : '<div id="p-lang-btn"><div class="vector-dropdown-content"></div></div>';
		D.body.appendChild( menu );
		await tick();
		assert.equal( D.getElementById( 'bouton-modifier-interlangue' ), null );
		assert.equal( menu.querySelectorAll( 'a[href$="/languages"]' ).length, 1 );
	} );
}


test( 'retired assessment auto-ID script is absent from every ResourceLoader dependency', () => {
	const fs = require( 'node:fs' );
	const path = require( 'node:path' );
	const root = path.resolve( __dirname, '../..' );
	const modules = JSON.parse( fs.readFileSync( path.join( root, 'extension.json' ), 'utf8' ) ).ResourceModules;
	const retired = 'ext.wikidebates.features.autoId';
	assert.equal( modules[ retired ], undefined );
	assert.equal( fs.existsSync( path.join( root, 'modules/features/autoId.js' ) ), false );
	for ( const module of Object.values( modules ) ) {
		assert.ok( !( module.dependencies || [] ).includes( retired ) );
		assert.ok( !( module.scripts || [] ).includes( 'features/autoId.js' ) );
	}
} );


test( 'retired SMW tooltip engine is absent from the module graph', () => {
	const fs = require( 'node:fs' );
	const path = require( 'node:path' );
	const root = path.resolve( __dirname, '../..' );
	const modules = JSON.parse( fs.readFileSync( path.join( root, 'extension.json' ), 'utf8' ) ).ResourceModules;
	const retired = 'ext.wikidebates.features.smwTooltips';
	assert.equal( modules[ retired ], undefined );
	assert.equal( fs.existsSync( path.join( root, 'modules/features/smwTooltips.js' ) ), false );
	for ( const module of Object.values( modules ) ) {
		assert.ok( !( module.dependencies || [] ).includes( retired ) );
		assert.ok( !( module.scripts || [] ).includes( 'features/smwTooltips.js' ) );
	}
} );


for ( const skin of [ 'vector-2022', 'minerva' ] ) {
	test( skin + ': native-complete page avoids the legacy header module', async ( t ) => {
		const boot = skin === 'minerva' ? 'minerva' : 'vector';
		const { window, run, loads, close } = await environment(
			'<h1 id="firstHeading" data-wk-native-header-ready="1">Title</h1>', { skin }
		);
		t.after( close );
		run( 'modules/boot/' + boot + '.js' );
		window.mw.hook( 'wikipage.ready' ).fire();
		window.mw.hook( 'wikipage.content' ).fire( window.document.body );
		await tick();
		assert.ok( !loads.includes( 'ext.wikidebates.' + boot + '.headerButtons' ) );
	} );
}
