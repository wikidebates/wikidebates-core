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

	test( boot + ' coalesces SMW tooltip initialization', async ( t ) => {
		const { window, $, run, close } = await environment(
			'<main><span class="smw-highlighter">Tip</span></main>', { skin }
		);
		t.after( close );
		const D = window.document;
		const initialized = [];
		window.smw = { tooltip: { init: ( root ) => initialized.push( root[ 0 ] ) } };
		run( 'modules/features/smwTooltips.js' );
		run( 'modules/boot/' + boot + '.js' );
		window.mw.hook( 'wikipage.ready' ).fire();
		window.mw.hook( 'wikipage.content' ).fire( $( D.querySelector( 'main' ) ) );
		await tick();
		await tick();
		await tick();
		assert.deepEqual( initialized, [ D ] );

		const outer = D.createElement( 'section' );
		outer.innerHTML = '<div><span class="smw-highlighter">More</span></div>';
		D.body.appendChild( outer );
		window.mw.hook( 'wikipage.content' ).fire( $( outer.firstChild ) );
		window.mw.hook( 'wikipage.content' ).fire( $( outer ) );
		await tick();
		await tick();
		await tick();
		assert.deepEqual( initialized, [ D, outer ] );
	} );
}

// Only the two supported native hover types justify loading this module.
test( 'Vector ignores retired hover markup and loads native map and Wikipedia hovers', async ( t ) => {
	for ( const kind of [ 'hover-map', 'hover-wikipedia' ] ) {
		const { window, run, loads, close } = await environment(
			'<span class="hover-link"><a href="/wiki/Legacy">Legacy</a></span>'
		);
		t.after( close );
		const module = 'ext.wikidebates.features.hover';
		run( 'modules/boot/vector.js' );
		await tick();
		assert.ok( !loads.includes( module ), 'retired markup cannot trigger a module load' );
		const node = window.document.createElement( 'span' );
		node.className = kind;
		window.document.body.appendChild( node );
		window.mw.hook( 'wikipage.content' ).fire( node );
		await tick();
		assert.equal( loads.filter( ( name ) => name === module ).length, 1, kind );
	}
} );
