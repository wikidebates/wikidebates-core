const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { environment, tick } = require( './fixture.cjs' );

const root = path.resolve( __dirname, '../..' );
const catalogs = {
	fr: JSON.parse( fs.readFileSync( path.join( root, 'i18n/fr.json' ), 'utf8' ) ),
	en: JSON.parse( fs.readFileSync( path.join( root, 'i18n/en.json' ), 'utf8' ) )
};

const html = '<section id="first"><div class="more-content-button" data-recent-debates="modified" data-recent-debates-ids="17,42,3">More A</div>' +
	'<div class="more-content-wrapper"></div></section>' +
	'<section id="second"><div class="more-content-button" data-recent-debates="created" data-recent-debates-ids="19,21">More B</div>' +
	'<div class="more-content-wrapper"></div></section>' +
	'<section id="latest-a"><h2 class="latest-changes-button">Recent contributions</h2>' +
	'<div class="latest-changes-button mw-ui-button" data-page="Debate A">Show A</div>' +
	'<div class="latest-changes-wrapper"></div></section>' +
	'<section id="latest-b"><h2 class="latest-changes-button">Recent contributions</h2>' +
	'<div class="latest-changes-button mw-ui-button" data-page="Debate B">Show B</div>' +
	'<div class="latest-changes-wrapper"></div></section>';

function response( params, html ) {
	return params.action === 'wikidebatesrecentdebates' ?
		{ wikidebatesrecentdebates: { html: html } } : { parse: { text: html } };
}

function assertRecentRequest( params, mode, ids, language = 'fr' ) {
	assert.equal( params.action, 'wikidebatesrecentdebates' );
	assert.equal( params.mode, mode );
	assert.equal( params.ids, ids );
	assert.equal( params.uselang, language );
	assert.equal( params.formatversion, 2 );
	assert.deepEqual( Object.keys( params ).sort(), [ 'action', 'formatversion', 'ids', 'mode', 'uselang' ] );
}

async function fixture( t, language = 'fr' ) {
	const env = await environment( html, {
		wgUserLanguage: language,
		wgWikidebatesWikiNames: { 'wk-param-page': 'page' }
	} );
	t.after( env.close );
	const { window, $, run } = env;
	const catalog = catalogs[ language ];
	window.mw.message = ( key ) => ( { exists: () => Object.hasOwn( catalog, key ) } );
	window.mw.msg = ( key ) => catalog[ key ];
	const calls = [];
	window.mw.Api = function () {
		this.post = ( params ) => {
			const deferred = $.Deferred();
			calls.push( { params, deferred } );
			return deferred.promise();
		};
	};
	run( 'modules/common/i18n.js' );
	run( 'modules/common/parse.js' );
	run( 'modules/features/moreContent.js' );
	run( 'modules/features/view.ns0.idle.js' );
	return { ...env, calls, catalog,
		click: ( selector ) => $( selector ).trigger( 'click' ),
		resolve: ( n, html ) => calls[ n ].deferred.resolve( response( calls[ n ].params, html ) ),
		reject: ( n ) => calls[ n ].deferred.reject( 'http' ) };
}

test( 'more content keeps the button visible during loading and restores it on error', async ( t ) => {
	const { $, calls, catalog, click, reject, resolve } = await fixture( t );
	click( '#first .more-content-button' );
	click( '#first .more-content-button' );
	await tick();
	assert.equal( calls.length, 1, 'simultaneous clicks never send duplicate requests' );
	assertRecentRequest( calls[ 0 ].params, 'modified', '17,42,3' );
	assert.equal( $( '#first .more-content-button' ).attr( 'aria-busy' ), 'true' );
	assert.notEqual( $( '#first .more-content-button' ).css( 'display' ), 'none' );
	assert.equal( $( '#first .wk-expand-status' ).text(), catalog[ 'wk-expand-loading' ] );
	reject( 0 );
	await tick();
	assert.equal( $( '#first .more-content-button' ).attr( 'aria-busy' ), undefined );
	assert.notEqual( $( '#first .more-content-button' ).css( 'display' ), 'none' );
	assert.equal( $( '#first .wk-expand-status' ).attr( 'role' ), 'alert' );
	assert.equal( $( '#first .wk-expand-status' ).text(), catalog[ 'wk-expand-load-error' ] );
	click( '#first .more-content-button' );
	await tick();
	assert.equal( calls.length, 2, 'an explicit retry bypasses the fifteen-second failure throttle' );
	assertRecentRequest( calls[ 1 ].params, 'modified', '17,42,3' );
	resolve( 1, '<div class="wk-recent-debates-extra"><p id="loaded-more">Available</p></div>' );
	await tick();
	assert.equal( $( '#loaded-more' ).text(), 'Available' );
	assert.equal( $( '#first .more-content-button' ).css( 'display' ), 'none' );
	assert.equal( $( '#first .wk-expand-status' ).length, 0 );
} );

test( 'recent changes targets only its clicked button, not the heading or other blocks', async ( t ) => {
	const { $, calls, click, reject, resolve } = await fixture( t );
	click( '#latest-b h2.latest-changes-button' );
	await tick();
	assert.equal( calls.length, 0 );
	click( '#latest-b .mw-ui-button' );
	await tick();
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].params.text, '{{#recentdebatechanges: page=Debate B|limit=100}}' );
	assert.notEqual( $( '#latest-a .mw-ui-button' ).css( 'display' ), 'none' );
	assert.equal( $( '#latest-a .wk-expand-status' ).length, 0 );
	reject( 0 );
	await tick();
	assert.notEqual( $( '#latest-b .mw-ui-button' ).css( 'display' ), 'none' );
	click( '#latest-b .mw-ui-button' );
	await tick();
	assert.equal( calls.length, 2 );
	resolve( 1, '<ul id="recent-list"><li>Changed</li></ul>' );
	await tick();
	assert.equal( $( '#latest-b #recent-list li' ).text(), 'Changed' );
	assert.equal( $( '#latest-b .mw-ui-button' ).css( 'display' ), 'none' );
	assert.notEqual( $( '#latest-a .mw-ui-button' ).css( 'display' ), 'none' );
} );

test( 'recent contributions can retry a successful HTTP response containing a parser error', async ( t ) => {
	const { $, calls, catalog, click, resolve } = await fixture( t );
	click( '#latest-b .mw-ui-button' );
	await tick();
	resolve( 0, '<div class="mw-parser-output"><div class="error">' +
		catalog[ 'wikidebates-recent-changes-error-internal' ] + '</div></div>' );
	await tick();
	assert.equal( $( '#latest-b .wk-expand-status' ).attr( 'role' ), 'alert' );
	assert.equal( $( '#latest-b .wk-expand-status' ).text(), catalog[ 'wk-expand-load-error' ] );
	assert.equal( $( '#latest-b .latest-changes-wrapper .error' ).length, 0 );
	assert.notEqual( $( '#latest-b .mw-ui-button' ).css( 'display' ), 'none' );
	assert.equal( $( '#latest-b .mw-ui-button' ).attr( 'aria-disabled' ), undefined );
	click( '#latest-b .mw-ui-button' );
	await tick();
	assert.equal( calls.length, 2, 'The same button reissues the parse request' );
	resolve( 1, '<div class="mw-parser-output"><div class="aucun-contenu">No contributions</div></div>' );
	await tick();
	assert.equal( $( '#latest-b .aucun-contenu' ).text(), 'No contributions' );
	assert.equal( $( '#latest-b .mw-ui-button' ).css( 'display' ), 'none' );
	assert.equal( $( '#latest-a .wk-expand-status' ).length, 0 );
} );

// Control only the one-second feedback timer, not AJAX or jQuery scheduling.
function feedbackTimers( window ) {
	const set = window.setTimeout.bind( window ), clear = window.clearTimeout.bind( window );
	const pending = new Map();
	let nextId = -1;
	window.setTimeout = ( callback, delay, ...args ) => {
		if ( delay !== 1000 ) return set( callback, delay, ...args );
		const id = nextId--;
		pending.set( id, () => callback( ...args ) );
		return id;
	};
	window.clearTimeout = id => id < 0 ? pending.delete( id ) : clear( id );
	return { pending, fire() {
		for ( const [ id, callback ] of pending ) {
			pending.delete( id );
			callback();
		}
	} };
}

for ( const language of [ 'fr', 'en' ] ) {
	test( language + ': recent contributions stay silent until slow, clear feedback, and retain retry', async ( t ) => {
		const { $, window, calls, catalog, click, reject, resolve } = await fixture( t, language );
		const timers = feedbackTimers( window );
		const button = $( '#latest-a .mw-ui-button' );
		const status = () => $( '#latest-a .wk-expand-status' );
		click( '#latest-a .mw-ui-button' );
		assert.equal( button.css( 'display' ), 'none', 'Hide synchronously, before any request settles' );
		click( '#latest-a .mw-ui-button' );
		await tick();
		assert.equal( calls.length, 1 );
		assert.equal( timers.pending.size, 1 );
		assert.equal( button.attr( 'aria-busy' ), 'true' );
		assert.equal( $( '#latest-a .latest-changes-wrapper' ).attr( 'aria-busy' ), 'true' );
		assert.equal( button.attr( 'aria-disabled' ), 'true' );
		assert.equal( button.css( 'display' ), 'none' );
		assert.equal( status().length, 0, 'No loading status for the fast path' );
		reject( 0 );
		await tick();
		assert.equal( timers.pending.size, 0 );
		assert.equal( status().attr( 'role' ), 'alert' );
		assert.equal( status().text(), catalog[ 'wk-expand-load-error' ] );
		assert.equal( button.attr( 'aria-disabled' ), undefined );
		assert.notEqual( button.css( 'display' ), 'none' );
		assert.equal( $( '#latest-a .latest-changes-wrapper' ).attr( 'aria-busy' ), undefined );
		click( '#latest-a .mw-ui-button' );
		assert.equal( button.css( 'display' ), 'none', 'Retry hides the trigger synchronously' );
		await tick();
		assert.equal( calls.length, 2 );
		assert.equal( status().length, 0, 'Old error clears without replacing it with loading text' );
		assert.equal( timers.pending.size, 1 );
		timers.fire();
		assert.equal( status().attr( 'role' ), 'status' );
		assert.equal( status().text(), catalog[ 'wk-expand-loading' ] );
		assert.equal( status()[ 0 ].tagName, 'DIV' );
		assert.equal( $( '#latest-b .wk-expand-status' ).length, 0 );
		assert.equal( button.css( 'display' ), 'none' );
		reject( 1 );
		await tick();
		assert.equal( status().attr( 'role' ), 'alert' );
		assert.equal( status().text(), catalog[ 'wk-expand-load-error' ] );
		assert.notEqual( button.css( 'display' ), 'none' );
		click( '#latest-a .mw-ui-button' );
		await tick();
		assert.equal( calls.length, 3 );
		resolve( 2, '<ul id="fast-contributions"><li>Changed</li></ul>' );
		await tick();
		assert.equal( timers.pending.size, 0, 'Fast success cancels delayed status' );
		timers.fire();
		assert.equal( status().length, 0 );
		assert.equal( $( '#fast-contributions' ).length, 1 );
		assert.equal( button.css( 'display' ), 'none' );
		assert.equal( button.attr( 'aria-busy' ), undefined );
		assert.equal( $( '#latest-a .latest-changes-wrapper' ).attr( 'aria-busy' ), undefined );
		click( '#latest-b .mw-ui-button' );
		await tick();
		timers.fire();
		assert.equal( $( '#latest-b .wk-expand-status' ).attr( 'role' ), 'status' );
		resolve( 3, '<ul id="slow-contributions"><li>Changed</li></ul>' );
		await tick();
		assert.equal( $( '#slow-contributions' ).length, 1 );
		assert.equal( $( '#latest-b .wk-expand-status' ).length, 0 );
	} );
}

test( 'detached contributions never receive a late loading status or response', async ( t ) => {
	const { $, window, calls, click, resolve } = await fixture( t );
	const timers = feedbackTimers( window );
	click( '#latest-a .mw-ui-button' );
	await tick();
	const detached = $( '#latest-a' ).detach();
	timers.fire();
	assert.equal( detached.find( '.wk-expand-status' ).length, 0 );
	resolve( 0, '<p id="late-contributions">Late</p>' );
	await tick();
	assert.equal( detached.find( '#late-contributions' ).length, 0 );
	assert.notEqual( detached.find( '.mw-ui-button' )[ 0 ].style.display, 'none' );
	assert.equal( detached.find( '.latest-changes-wrapper' ).attr( 'aria-busy' ), undefined );
	assert.equal( calls.length, 1 );
	assert.equal( timers.pending.size, 0 );
} );

test( 'two independent more-content buttons never share their busy state', async ( t ) => {
	const { $, calls, click, resolve } = await fixture( t );
	click( '#first .more-content-button' );
	click( '#second .more-content-button' );
	await tick();
	assert.equal( calls.length, 2 );
	assert.equal( $( '#first .more-content-button' ).attr( 'aria-busy' ), 'true' );
	assert.equal( $( '#second .more-content-button' ).attr( 'aria-busy' ), 'true' );
	assertRecentRequest( calls[ 0 ].params, 'modified', '17,42,3' );
	assertRecentRequest( calls[ 1 ].params, 'created', '19,21' );
	resolve( 1, '<div class="wk-recent-debates-extra">Second</div>' );
	await tick();
	assert.equal( $( '#second .more-content-button' ).css( 'display' ), 'none' );
	assert.equal( $( '#first .more-content-button' ).attr( 'aria-busy' ), 'true' );
	resolve( 0, '<div class="wk-recent-debates-extra">First</div>' );
	await tick();
	assert.equal( $( '#first .more-content-button' ).css( 'display' ), 'none' );
} );

test( 'the status and error use the selected UI language, without new network requests', async ( t ) => {
	const { $, calls, click, reject, catalog } = await fixture( t, 'en' );
	click( '#latest-a .mw-ui-button' );
	await tick();
	assert.equal( $( '#latest-a .wk-expand-status' ).length, 0 );
	reject( 0 );
	await tick();
	assert.equal( $( '#latest-a .wk-expand-status' ).text(), catalog[ 'wk-expand-load-error' ] );
	assert.equal( calls.length, 1 );
} );

test( 'removed content does not receive a delayed response', async ( t ) => {
	const { $, click, resolve } = await fixture( t );
	click( '#first .more-content-button' );
	await tick();
	$( '#first' ).remove();
	resolve( 0, '<div class="wk-recent-debates-extra"><p id="should-not-insert">Late</p></div>' );
	await tick();
	assert.equal( $( '#should-not-insert' ).length, 0 );
} );

test( 'unexpected successful markup insertion errors leave the original button retryable', async ( t ) => {
	const { $, window, click, resolve } = await fixture( t );
	window.Wikidebates.wkReplaceHtml = () => { throw new Error( 'insert failed' ); };
	click( '#first .more-content-button' );
	await tick();
	resolve( 0, '<div class="wk-recent-debates-extra"><p>Content</p></div>' );
	await tick();
	assert.equal( $( '#first .wk-expand-status' ).attr( 'role' ), 'alert' );
	assert.equal( $( '#first .more-content-button' ).attr( 'aria-disabled' ), undefined );
} );

test( 'native recent portal expands exact IDs, rejects malformed native HTML and keeps a working retry', async ( t ) => {
	const { $, calls, click, resolve } = await fixture( t );
	$( '#first .more-content-button' ).attr( {
		'data-recent-debates': 'modified', 'data-recent-debates-ids': '17,42,3'
	} );
	click( '#first .more-content-button' );
	await tick();
	assert.equal( calls.length, 1 );
	assertRecentRequest( calls[ 0 ].params, 'modified', '17,42,3' );
	resolve( 0, '<div class="error">Unavailable</div>' );
	await tick();
	assert.equal( $( '#first .wk-expand-status' ).attr( 'role' ), 'alert' );
	assert.notEqual( $( '#first .more-content-button' ).css( 'display' ), 'none' );
	click( '#first .more-content-button' );
	await tick();
	assert.equal( calls.length, 2 );
	resolve( 1, '<div class="wk-recent-debates-extra"><p id="native-extra">Available</p></div>' );
	await tick();
	assert.equal( $( '#native-extra' ).text(), 'Available' );
	assert.equal( $( '#first .more-content-button' ).css( 'display' ), 'none' );
	// A second independent widget must revalidate the public result on the server.
	$( '#second .more-content-button' ).attr( {
		'data-recent-debates': 'modified', 'data-recent-debates-ids': '17,42,3'
	} );
	click( '#second .more-content-button' );
	await tick();
	assert.equal( calls.length, 3, 'no persistent browser success cache for native expansions' );
	resolve( 2, '<div class="wk-recent-debates-extra"></div>' );
	await tick();
} );

test( 'native recent portal never parses arbitrary data attributes as wikitext', async ( t ) => {
	const { $, calls, click } = await fixture( t );
	$( '#first .more-content-button' ).attr( {
		'data-recent-debates': 'modified', 'data-recent-debates-ids': '1}}|{{unsafe'
	} );
	click( '#first .more-content-button' );
	await tick();
	assert.equal( calls.length, 0 );
	$( '#first .more-content-button' ).attr( {
		'data-recent-debates': 'active', 'data-recent-debates-ids': '1'
	} );
	click( '#first .more-content-button' );
	await tick();
	assert.equal( calls.length, 0 );
} );

test( 'retired generic more-content buttons do not send parse requests', async ( t ) => {
	const { $, calls, click } = await fixture( t );
	$( '#first .more-content-button' ).removeAttr( 'data-recent-debates data-recent-debates-ids' )
		.attr( 'data-page', 'Legacy portal' );
	click( '#first .more-content-button' );
	await tick();
	assert.equal( calls.length, 0 );
	assert.equal( $( '#first .wk-expand-status' ).length, 0 );
} );


test( 'recent contributions and portal expansions share a click-only wikitext loader and retry UI', async ( t ) => {
	const env = await environment( html, { wgWikidebatesWikiNames: { 'wk-param-page': 'page' } } );
	t.after( env.close );
	const { window, $, run } = env, WK = window.Wikidebates;
	window.mw.message = key => ( { exists: () => Object.hasOwn( catalogs.fr, key ) } );
	window.mw.msg = key => catalogs.fr[ key ];
	const modules = [], posts = [];
	let loading;
	window.mw.loader.using = name => {
		modules.push( name );
		loading = $.Deferred();
		return loading.promise();
	};
	window.mw.Api = function () {
		this.post = params => {
			posts.push( params );
			return $.Deferred().resolve( response( params, '<div class="wk-recent-debates-extra">Loaded</div>' ) ).promise();
		};
	};
	run( 'modules/common/i18n.js' );
	run( 'modules/common/parse-shared.js' );
	run( 'modules/common/expand.js' );
	run( 'modules/features/view.ns0.idle.js' );
	run( 'modules/features/moreContent.js' );
	assert.equal( typeof WK.wkParseWikitext, 'undefined' );
	assert.deepEqual( modules, [] );
	$( '#latest-a .mw-ui-button' ).trigger( 'click' ).trigger( 'click' );
	await tick();
	assert.deepEqual( modules, [ 'ext.wikidebates.common.wikitextParse' ] );
	assert.equal( posts.length, 0 );
	assert.equal( $( '#latest-a .wk-expand-status' ).length, 0 );
	loading.reject( 'offline' );
	await tick();
	assert.equal( $( '#latest-a .wk-expand-status' ).text(), catalogs.fr['wk-expand-load-error'] );
	$( '#latest-a .mw-ui-button' ).trigger( 'click' );
	await tick();
	assert.equal( modules.length, 2 );
	run( 'modules/common/wikitext-parse.js' );
	loading.resolve();
	await tick();
	assert.equal( posts.length, 1 );
	$( '#first .more-content-button' ).trigger( 'click' );
	await tick();
	assert.equal( posts.length, 2 );
	assert.equal( posts[ 0 ].action, 'parse' );
	assertRecentRequest( posts[ 1 ], 'modified', '17,42,3' );
	assert.equal( modules.length, 2, 'The same engine is reused for other expansions' );
} );


test( 'portal responses are parsed once, validated off-document and inserted as the original nodes', async ( t ) => {
	const { window, $, calls, click, resolve } = await fixture( t );
	const D = window.document;
	const descriptor = Object.getOwnPropertyDescriptor( window.Element.prototype, 'innerHTML' );
	const originalParse = window.DOMParser.prototype.parseFromString;
	let parses = 0, detachedParses = 0, originalNode;
	Object.defineProperty( window.Element.prototype, 'innerHTML', {
		...descriptor,
		set(value) {
			if ( String(value).includes('data-single-parse') ) {
				parses++;
				assert.equal( this.isConnected, false );
			}
			descriptor.set.call(this, value);
			if ( this.tagName === 'TEMPLATE' && String(value).includes('data-single-parse') ) {
				originalNode = this.content.querySelector('[data-single-parse]');
			}
		}
	} );
	window.DOMParser.prototype.parseFromString = function ( text, type ) {
		if ( String(text).includes('data-single-parse') ) detachedParses++;
		return originalParse.call(this, text, type);
	};
	t.after(() => {
		Object.defineProperty(window.Element.prototype, 'innerHTML', descriptor);
		window.DOMParser.prototype.parseFromString = originalParse;
	});
	click('#first .more-content-button');
	await tick();
	resolve(0, '<p data-single-parse="invalid">Missing expected class</p>');
	await tick();
	assert.equal(parses, 1);
	assert.equal(D.querySelector('[data-single-parse]'), null);
	assert.equal($('#first .wk-expand-status').attr('role'), 'alert');
	click('#first .more-content-button');
	await tick();
	assert.equal(calls.length, 2);
	parses = 0;
	resolve(1, '<div class="wk-recent-debates-extra"><p data-single-parse="valid">Available</p></div>');
	await tick();
	assert.equal(parses, 1, 'Only one HTML insertion parse for the response');
	assert.equal(detachedParses, 0, 'No separate DOMParser validation pass');
	assert.equal(D.querySelector('[data-single-parse]'), originalNode);
	assert.equal($('#first .more-content-drop').hasClass('show'), true);
	assert.equal($('#first .wk-expand-status').length, 0);
});

test( 'simultaneous expansions join one initial ResourceLoader request', async ( t ) => {
	const env=await environment(html,{wgWikidebatesWikiNames:{'wk-param-page':'page'}});
	t.after(env.close);
	const {window,$,run}=env;
	window.mw.message=key=>({exists:()=>Object.hasOwn(catalogs.fr,key)});
	window.mw.msg=key=>catalogs.fr[key];
	const moduleRequests=[],posts=[];
	const loading=$.Deferred();
	window.mw.loader.using=name=>{moduleRequests.push(name);return loading.promise();};
	window.mw.Api=function(){this.post=params=>{
		posts.push(params);
		return $.Deferred().resolve( response( params, '<div class="wk-recent-debates-extra">Loaded</div>' ) ).promise();
	};};
	run('modules/common/i18n.js');
	run('modules/common/parse-shared.js');
	run('modules/common/expand.js');
	run('modules/features/view.ns0.idle.js');
	run('modules/features/moreContent.js');
	$('#latest-a .mw-ui-button').trigger('click');
	$('#first .more-content-button').trigger('click');
	await tick();
	assert.deepEqual(moduleRequests,['ext.wikidebates.common.wikitextParse']);
	assert.equal(posts.length,0);
	run('modules/common/wikitext-parse.js');
	loading.resolve();
	await tick();
	assert.equal(posts.length,2);
	assert.equal( posts[ 0 ].action, 'parse' );
	assertRecentRequest( posts[ 1 ], 'modified', '17,42,3' );
	assert.equal($('#latest-a .wk-expand-status').length,0);
	assert.equal($('#first .wk-expand-status').length,0);
});

test( 'native snapshot validation rejects repeated and out-of-range IDs before dispatch', async ( t ) => {
	const { $, calls, click } = await fixture( t );
	for ( const ids of [ '1,1', '4294967296', '1,2,3,4,5,6,7', '01' ] ) {
		$( '#first .more-content-button' ).attr( 'data-recent-debates-ids', ids );
		click( '#first .more-content-button' );
		await tick();
	}
	assert.equal( calls.length, 0 );
} );

test( 'same pending snapshot shares the native request, while a later activation revalidates', async ( t ) => {
	const { $, calls, click, resolve, window } = await fixture( t, 'en' );
	$( '#second .more-content-button' ).attr( {
		'data-recent-debates': 'modified', 'data-recent-debates-ids': '17,42,3'
	} );
	click( '#first .more-content-button' );
	click( '#second .more-content-button' );
	await tick();
	assert.equal( calls.length, 1 );
	assertRecentRequest( calls[ 0 ].params, 'modified', '17,42,3', 'en' );
	resolve( 0, '<div class="wk-recent-debates-extra">Public</div>' );
	await tick();
	assert.equal( $( '#first .wk-recent-debates-extra' ).text(), 'Public' );
	assert.equal( $( '#second .wk-recent-debates-extra' ).text(), 'Public' );
	const pending = window.Wikidebates.wkParseWikitext( '{{#recentdebates:modified|view=extra|ids=17,42,3}}', 'latest',
		{ retry: true, recentDebates: { mode: 'modified', ids: '17,42,3' } } );
	assert.equal( calls.length, 2 );
	assertRecentRequest( calls[ 1 ].params, 'modified', '17,42,3', 'en' );
	// A legacy parse-shaped response cannot be accepted by the native route.
	calls[ 1 ].deferred.resolve( { parse: { text: 'Old response' } } );
	await assert.rejects( pending, /invalid-response/ );
} );

test( 'native and legacy requests with the same expression never coalesce', async ( t ) => {
	const { window, calls, resolve } = await fixture( t );
	const text = '{{#recentdebates:modified|view=extra|ids=17,42,3}}';
	const WK = window.Wikidebates;
	const old = WK.wkParseWikitext( text, 'latest' );
	const direct = WK.wkParseWikitext( text, 'latest', { recentDebates: { mode: 'modified', ids: '17,42,3' } } );
	assert.equal( calls.length, 2 );
	assert.equal( calls[ 0 ].params.action, 'parse' );
	assertRecentRequest( calls[ 1 ].params, 'modified', '17,42,3' );
	resolve( 0, 'Legacy' );
	resolve( 1, 'Native' );
	assert.equal( await old, 'Legacy' );
	assert.equal( await direct, 'Native' );
} );
