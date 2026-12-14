const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const { environment, tick } = require( './fixture.cjs' );

const markup = '<div id="hover" class="hover-map" data-argument="Context A">' +
	'<a href="/wiki/Argument_A">Argument A</a></div>';

async function fixture( t, config = {} ) {
	const env = await environment( markup, config );
	t.after( env.close );
	const { window, $, run } = env;
	const el = window.document.getElementById( 'hover' );
	// jsdom does not calculate layout, but the production listener checks it.
	$.expr.pseudos.hidden = () => false;
	Object.defineProperty( el, 'offsetParent', { get: () => window.document.body } );
	el.getBoundingClientRect = () => ( { top: 10, bottom: 30 } );
	const oldSetTimeout = window.setTimeout.bind( window );
	let holdHoverTimer = false;
	window.setTimeout = ( fn, delay, ...args ) => oldSetTimeout( fn,
		delay === 140 ? ( holdHoverTimer ? 60000 : 0 ) : delay, ...args );

	let language = 'fr';
	const get = window.mw.config.get;
	window.mw.config.get = ( key ) => key === 'wgUserLanguage' ? language : get( key );
	const calls = [];
	window.mw.Api = function () {
		const request = ( method, params ) => {
			const pending = $.Deferred();
			calls.push( { method, params, pending } );
			return pending.promise();
		};
		this.post = ( params ) => request( 'POST', params );
		this.get = ( params ) => request( 'GET', params );
	};
	run( 'modules/common/i18n.js' );
	run( 'modules/common/parse.js' );
	run( 'modules/features/hover.js' );
	return {
		...env, calls,
		holdTimer: () => { holdHoverTimer = true; },
		setLanguage: ( value ) => { language = value; },
		enter: async () => { $( el ).trigger( 'mouseenter' ); await tick(); },
		leave: () => $( el ).trigger( 'mouseleave' ),
		reply: async ( index, html ) => {
			const call = calls[ index ];
			call.pending.resolve( call.params.action === 'wikidebatesargumentmap' ?
				{ wikidebatesargumentmap: { html } } : call.params.action === 'wikidebateslinkpreview' ?
				{ wikidebateslinkpreview: { html } } : call.params.action === 'wikidebateswikipediapreview' ?
				{ wikidebateswikipediapreview: { html } } : { parse: { text: html } } );
			await tick();
		},
		contents: () => $( el ).find( '.hover-wrapper' ).html() || ''
	};
}

test( 'the element-local tooltip cache never crosses user languages', async ( t ) => {
	const { calls, enter, leave, reply, contents, setLanguage } = await fixture( t );
	await enter();
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].params.uselang, 'fr' );
	assert.equal( calls[ 0 ].method, 'GET' );
	assert.equal( calls[ 0 ].params.action, 'wikidebatesargumentmap' );
	assert.equal( Object.hasOwn( calls[ 0 ].params, 'text' ), false );
	await reply( 0, '<strong>Francais</strong>' );
	assert.match( contents(), /Francais/ );
	leave();

	setLanguage( 'en' );
	await enter();
	assert.equal( calls.length, 2, 'a new language must not reuse the French tooltip' );
	assert.equal( calls[ 1 ].params.uselang, 'en' );
	await reply( 1, '<strong>English</strong>' );
	assert.match( contents(), /English/ );
	leave();

	await enter();
	assert.equal( calls.length, 2, 'the same language and query reuse the local cache' );
	assert.match( contents(), /English/ );
	leave();

	setLanguage( 'fr' );
	await enter();
	assert.equal( calls.length, 2, 'the shared parse cache still retains the original French response' );
	await tick();
	assert.match( contents(), /Francais/ );
} );

test( 'a response from the previous language cannot be displayed or cached', async ( t ) => {
	const { calls, enter, leave, reply, contents, setLanguage } = await fixture( t );
	await enter();
	assert.equal( calls.length, 1 );
	setLanguage( 'en' );
	await reply( 0, '<strong>Ancienne langue</strong>' );
	assert.doesNotMatch( contents(), /Ancienne langue/ );
	leave();
	await enter();
	assert.equal( calls.length, 2 );
	await reply( 1, '<strong>New language</strong>' );
	assert.match( contents(), /New language/ );
} );

test( 'a response to a changed query cannot overwrite the current tooltip', async ( t ) => {
	const { window, calls, enter, leave, reply, contents } = await fixture( t );
	await enter();
	assert.equal( calls.length, 1 );
	const wrap = window.document.getElementById( 'hover' );
	wrap.dataset.argument = 'Context B';
	await reply( 0, '<strong>Old context</strong>' );
	assert.doesNotMatch( contents(), /Old context/ );
	leave();
	await enter();
	assert.equal( calls.length, 2 );
	assert.equal( calls[ 1 ].params.source, 'Context B' );
	await reply( 1, '<strong>New context</strong>' );
	assert.match( contents(), /New context/ );
} );

test( 'a hover that has ended never displays its late response', async ( t ) => {
	const { calls, enter, leave, reply, contents } = await fixture( t );
	await enter();
	assert.equal( calls.length, 1 );
	leave();
	await reply( 0, '<strong>Too late</strong>' );
	assert.doesNotMatch( contents(), /Too late/ );
} );

test( 'map hover sends literal titles through the typed API', async ( t ) => {
	const { window, calls, enter, leave, reply } = await fixture( t );
	const wrap = window.document.getElementById( 'hover' );
	const link = wrap.querySelector( 'a' );
	link.title = 'C++ et 100% = été';
	wrap.dataset.argument = 'L%27%C3%A9t%C3%A9%2B100%25';
	await enter();
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].params.action, 'wikidebatesargumentmap' );
	assert.equal( calls[ 0 ].params.page, 'C++ et 100% = été' );
	assert.equal( calls[ 0 ].params.source, "L'été+100%" );
	assert.equal( calls[ 0 ].params.mode, 'argument' );
	await reply( 0, '<div>map</div>' );
	leave();
	delete wrap.dataset.argument;
	wrap.dataset.debate = 'WD+parent';
	await enter();
	assert.equal( calls[ 1 ].params.page, 'C++ et 100% = été' );
	assert.equal( calls[ 1 ].params.source, 'WD parent' );
	assert.equal( calls[ 1 ].params.mode, 'debate' );
	await reply( 1, '<div>debate</div>' );
	leave();
	delete wrap.dataset.debate;
	await enter();
	assert.equal( calls[ 2 ].params.page, 'C++ et 100% = été' );
	assert.equal( calls[ 2 ].params.source, '' );
	assert.equal( calls[ 2 ].params.mode, 'full' );
	await reply( 2, '<div>fallback</div>' );
} );

test( 'other hover parse clients keep their existing API parameters', async ( t ) => {
	const { window, calls, reply } = await fixture( t );
	const query = '{{Wikipedia preview|Test}}';
	const pending = window.Wikidebates.wkParseWikitext( query, 'hover' );
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].params.text, query );
	assert.equal( Object.hasOwn( calls[ 0 ].params, 'prop' ), false );
	assert.equal( Object.hasOwn( calls[ 0 ].params, 'disablelimitreport' ), false );
	await reply( 0, '<div>preview</div>' );
	assert.equal( await pending, '<div>preview</div>' );
} );

test( 'typed map API failure never switches transport or retries the generic parser', async ( t ) => {
	const { calls, enter, leave, contents, window } = await fixture( t );
	await enter();
	assert.equal( calls[ 0 ].method, 'GET' );
	assert.equal( calls[ 0 ].params.action, 'wikidebatesargumentmap' );
	assert.equal( calls[ 0 ].params.page, 'Argument A' );
	assert.equal( calls[ 0 ].params.source, 'Context A' );
	assert.equal( calls[ 0 ].params.mode, 'argument' );
	calls[ 0 ].pending.reject( 'unknown_action' );
	await tick();
	assert.equal( calls.length, 1, 'no automatic fallback request' );
	assert.doesNotMatch( contents(), /Fallback/ );
	leave();
	window.document.getElementById( 'hover' ).dataset.argument = 'Context B';
	await enter();
	assert.equal( calls.length, 2 );
	assert.equal( calls[ 1 ].method, 'GET', 'a previous failure cannot disable the dedicated API' );
	assert.equal( calls[ 1 ].params.action, 'wikidebatesargumentmap' );
	calls[ 1 ].pending.resolve( { wikidebatesargumentmap: { html: '<b>New map</b>' } } );
	await tick();
	assert.match( contents(), /New map/ );
} );

test( 'typed API returns HTML without a generic parse request', async ( t ) => {
	const { calls, enter, contents } = await fixture( t );
	await enter();
	calls[ 0 ].pending.resolve( { wikidebatesargumentmap: { html: '<b>Typed</b>' } } );
	await tick();
	assert.equal( calls.length, 1 );
	assert.match( contents(), /Typed/ );
} );

test( 'maps reuse one shared cache immediately and expire after 60 seconds', async ( t ) => {
	const { window, $, calls, enter, leave, contents, reply } = await fixture( t );
	let now = 100000;
	window.Date.now = () => now;
	await enter();
	await reply( 0, '<b>Cached</b>' );
	leave();
	$( '#hover' ).trigger( 'mouseenter' );
	assert.match( contents(), /Cached/, 'cached map is synchronous, before the hover timer' );
	assert.equal( calls.length, 1 );
	leave();
	now += 60001;
	await enter();
	assert.equal( calls.length, 2, 'expired map is fetched again' );
	await reply( 1, '<b>Fresh</b>' );
	assert.match( contents(), /Fresh/ );
} );


test( 'reentering an active map displays the response without another hover delay', async ( t ) => {
	const { calls, enter, leave, reply, contents, holdTimer } = await fixture( t );
	await enter();
	assert.equal( calls.length, 1 );
	leave();
	holdTimer();
	await enter();
	assert.equal( calls.length, 1, 'reentry cannot start a second request' );
	await reply( 0, '<b>Already active</b>' );
	assert.match( contents(), /Already active/, 'the active response is displayed before the held timer' );
	leave();
} );

test( 'a quick hover over a new map still starts no request', async ( t ) => {
	const { calls, enter, leave, holdTimer } = await fixture( t );
	holdTimer();
	await enter();
	leave();
	await tick();
	assert.equal( calls.length, 0, 'new work still requires the dwell delay' );
} );

test( 'active map reuse is limited to the exact query and language', async ( t ) => {
	const { calls, enter, leave, reply, contents, setLanguage, holdTimer } = await fixture( t );
	await enter();
	assert.equal( calls.length, 1 );
	leave();
	holdTimer();
	setLanguage( 'en' );
	await enter();
	await reply( 0, '<b>Previous language</b>' );
	assert.doesNotMatch( contents(), /Previous language/ );
	assert.equal( calls.length, 1, 'a different language does not bypass the delay' );
	leave();
} );

test( 'leaving the reentered map before its response still prevents insertion', async ( t ) => {
	const { calls, enter, leave, reply, contents, holdTimer } = await fixture( t );
	await enter();
	leave();
	holdTimer();
	await enter();
	leave();
	assert.equal( calls.length, 1 );
	await reply( 0, '<b>Late shared response</b>' );
	assert.doesNotMatch( contents(), /Late shared response/ );
} );

function linkPreviewConfig( property = 'Contenu à afficher' ) {
	return { wgWikidebatesWikiNames: {
		'wk-param-page': 'page',
		'wk-tpl-hover-wikipedia': 'Survol de lien Wikipédia',
		'wk-prop-hover-content': property
	} };
}

function setLinkPreview( window, href = '/wiki/Portail:Exemple' ) {
	const wrap = window.document.getElementById( 'hover' );
	wrap.className = 'hover-link';
	const link = wrap.querySelector( 'a' );
	link.setAttribute( 'href', href );
	return link;
}

test( 'internal link previews send only the literal title and reuse the language-scoped hover cache', async ( t ) => {
	const { window, calls, enter, leave, reply, contents, setLanguage } = await fixture( t, linkPreviewConfig() );
	const link = setLinkPreview( window, '/wiki/Portail:C%2B%2B_et_100%25' );
	link.title = 'Wrong title';
	await enter();
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].method, 'GET' );
	assert.equal( calls[ 0 ].params.action, 'wikidebateslinkpreview' );
	assert.equal( calls[ 0 ].params.page, 'Portail:C++ et 100%' );
	assert.equal( Object.hasOwn( calls[ 0 ].params, 'text' ), false );
	assert.equal( Object.hasOwn( calls[ 0 ].params, 'property' ), false );
	await reply( 0, '<div class="mw-parser-output"><b>French content</b></div>' );
	assert.match( contents(), /French content/ );
	leave();
	await enter();
	assert.equal( calls.length, 1 );
	assert.match( contents(), /French content/ );
	leave();
	setLanguage( 'en' );
	await enter();
	assert.equal( calls.length, 2 );
	assert.equal( calls[ 1 ].params.page, calls[ 0 ].params.page, 'title is independent of UI language' );
	assert.equal( calls[ 1 ].params.uselang, 'en' );
	await reply( 1, '<b>English UI</b>' );
	assert.match( contents(), /English UI/ );
} );

test( 'the API does not depend on browser property configuration or SMW query syntax', async ( t ) => {
	const { window, calls, enter, reply } = await fixture( t );
	setLinkPreview( window, '/wiki/Name%3A%3AExample' );
	await enter();
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].params.action, 'wikidebateslinkpreview' );
	assert.equal( calls[ 0 ].params.page, 'Name::Example' );
	assert.equal( Object.hasOwn( calls[ 0 ].params, 'property' ), false );
	await reply( 0, '<p>Local wiki</p>' );
} );

test( 'local preview ignores external, red, non-view and malformed links', async ( t ) => {
	const { window, calls, enter, leave } = await fixture( t, linkPreviewConfig() );
	const link = setLinkPreview( window );
	for ( const href of [ 'https://other.test/wiki/Example', '/wiki/A%7CB',
		'/w/index.php?title=Example&action=edit', '/w/index.php?title=Example&oldid=3',
		'/w/index.php?title=Example&redlink=1' ] ) {
		link.setAttribute( 'href', href );
		await enter();
		leave();
	}
	link.setAttribute( 'href', '/wiki/Example' );
	link.className = 'new';
	await enter();
	leave();
	assert.equal( calls.length, 0 );
} );

test( 'empty or erroneous internal previews leave the hover hidden', async ( t ) => {
	const { window, $, calls, enter, leave, reply, contents } = await fixture( t, linkPreviewConfig() );
	setLinkPreview( window );
	await enter();
	await reply( 0, '<div class="mw-parser-output"><p> </p></div>' );
	assert.equal( $( '#hover .hover-wrapper' ).attr( 'aria-hidden' ), 'true' );
	assert.equal( contents(), '' );
	leave();
	setLinkPreview( window, '/wiki/Other' );
	await enter();
	await reply( 1, '<div class="error">Query failed</div>' );
	assert.equal( $( '#hover .hover-wrapper' ).attr( 'aria-hidden' ), 'true' );
	assert.equal( contents(), '' );
	assert.equal( calls.length, 2 );
} );

test( 'an internal preview does not display a response after the link changes or mouse leaves', async ( t ) => {
	const { window, calls, enter, leave, reply, contents } = await fixture( t, linkPreviewConfig() );
	const link = setLinkPreview( window );
	await enter();
	link.setAttribute( 'href', '/wiki/Other' );
	await reply( 0, '<b>Old title</b>' );
	assert.doesNotMatch( contents(), /Old title/ );
	leave();
	await enter();
	assert.equal( calls.length, 2 );
	leave();
	await reply( 1, '<b>Late reply</b>' );
	assert.doesNotMatch( contents(), /Late reply/ );
} );

test( 'Wikipedia uses its native API and the language and literal article of the link', async ( t ) => {
	const { window, calls, enter, leave, reply, contents, setLanguage } = await fixture( t, linkPreviewConfig() );
	const link = setLinkPreview( window, 'https://fr.wikipedia.org/wiki/C%2B%2B_et_100%25#Section' );
	link.parentElement.className = 'hover-wikipedia';
	link.textContent = 'Different label';
	setLanguage( 'en' );
	assert.equal( calls.length, 0, 'No request without a hover' );
	await enter();
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].method, 'GET' );
	assert.equal( calls[ 0 ].params.action, 'wikidebateswikipediapreview' );
	assert.equal( calls[ 0 ].params.article, 'C++ et 100%' );
	assert.equal( calls[ 0 ].params.language, 'fr' );
	assert.equal( calls[ 0 ].params.uselang, 'en' );
	assert.equal( Object.hasOwn( calls[ 0 ].params, 'text' ), false );
	await reply( 0, '<b>French Wikipedia</b>' );
	assert.match( contents(), /French Wikipedia/ );
	leave();
	await enter();
	assert.equal( calls.length, 1, 'Same Wikipedia target uses cached HTML' );
	leave();
	link.href = 'https://en.wikipedia.org/wiki/C%2B%2B_et_100%25';
	await enter();
	assert.equal( calls.length, 2 );
	assert.equal( calls[ 1 ].params.language, 'en' );
	await reply( 1, '<b>English Wikipedia</b>' );
	assert.match( contents(), /English Wikipedia/ );
} );

test( 'Wikipedia preview rejects untrusted or malformed link targets', async ( t ) => {
	const { window, calls, enter, leave } = await fixture( t );
	const link = setLinkPreview( window );
	link.parentElement.className = 'hover-wikipedia';
	for ( const href of [ 'https://example.test/wiki/Test', 'https://fr.wikipedia.org.example.test/wiki/Test',
		'https://fr.wikipedia.org:8443/wiki/Test', 'https://user@fr.wikipedia.org/wiki/Test',
		'https://fr.wikipedia.org/w/index.php?title=Test', 'https://fr.wikipedia.org/wiki/A%7CB',
		'https://fr.wikipedia.org/wiki/%ZZ', 'https://de.wikipedia.org/wiki/Test' ] ) {
		link.setAttribute( 'href', href );
		await enter();
		leave();
	}
	assert.equal( calls.length, 0 );
} );

test( 'empty Wikipedia previews remain hidden and are not permanently cached', async ( t ) => {
	const { window, $, calls, enter, leave, reply, contents } = await fixture( t );
	const link = setLinkPreview( window, 'https://en.wikipedia.org/wiki/Example' );
	link.parentElement.className = 'hover-wikipedia';
	await enter();
	await reply( 0, '' );
	assert.equal( $( '#hover .hover-wrapper' ).attr( 'aria-hidden' ), 'true' );
	assert.equal( contents(), '' );
	leave();
	await enter();
	assert.equal( calls.length, 2 );
	await reply( 1, '<p>Found later</p>' );
	assert.match( contents(), /Found later/ );
} );

test( 'a failed Wikipedia preview never invokes the generic parser', async ( t ) => {
	const { window, calls, enter, leave, contents } = await fixture( t );
	const link = setLinkPreview( window, 'https://en.wikipedia.org/wiki/Example' );
	link.parentElement.className = 'hover-wikipedia';
	await enter();
	calls[ 0 ].pending.reject( 'unavailable' );
	await tick();
	assert.equal( calls.length, 1 );
	assert.equal( contents(), '' );
	leave();
	link.href = 'https://en.wikipedia.org/wiki/Another';
	await enter();
	assert.equal( calls.length, 2 );
	assert.equal( calls[ 1 ].params.action, 'wikidebateswikipediapreview' );
} );

test( 'native link preview failure never falls back to action=parse', async ( t ) => {
	const { window, calls, enter, leave, contents } = await fixture( t );
	setLinkPreview( window );
	await enter();
	assert.equal( calls[ 0 ].params.action, 'wikidebateslinkpreview' );
	calls[ 0 ].pending.reject( 'unknown_action' );
	await tick();
	assert.equal( calls.length, 1 );
	assert.equal( contents(), '' );
	leave();
	setLinkPreview( window, '/wiki/Other' );
	await enter();
	assert.equal( calls.length, 2 );
	assert.equal( calls[ 1 ].params.action, 'wikidebateslinkpreview' );
} );


test( 'Wikipedia shared cache is immediate and expires even on the same element', async ( t ) => {
	const { window, $, calls, enter, leave, reply, contents } = await fixture( t, linkPreviewConfig() );
	const link = setLinkPreview( window, 'https://fr.wikipedia.org/wiki/Example' );
	link.parentElement.className = 'hover-wikipedia';
	let now = 100000;
	window.Date.now = () => now;
	await enter();
	await reply( 0, '<div class="interwikiextract"><p>Cached <b>extract</b></p></div>' );
	leave();
	$( '#hover' ).trigger( 'mouseenter' );
	assert.match( contents(), /Cached <b>extract<\/b>/, 'Cache hit opens synchronously' );
	assert.equal( calls.length, 1 );
	leave();
	now += 300001;
	await enter();
	assert.equal( calls.length, 2, 'The same element cannot bypass the shared TTL' );
	await reply( 1, '<p>Fresh extract</p>' );
	assert.match( contents(), /Fresh extract/ );
} );


test( 'legacy See also Wikipedia markup routes the actual link to the native preview and shares its cache', async ( t ) => {
	const { window, $, calls, enter, leave, reply, contents, holdTimer } = await fixture( t, linkPreviewConfig() );
	const wrap = window.document.getElementById( 'hover' );
	wrap.className = 'hover-link';
	wrap.dataset.template = 'Wikipedia link hover';
	wrap.dataset.parameter1 = 'Displayed label, not the article title';
	wrap.dataset.position = 'hover-top';
	wrap.innerHTML = '<span><a href="https://en.wikipedia.org/wiki/Climate_change#History">Climate</a></span>' +
		'<span class="hover-content-wrapper"></span>';
	assert.equal( calls.length, 0, 'Legacy markup does not prefetch on initial rendering' );
	await enter();
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].method, 'GET' );
	assert.equal( calls[ 0 ].params.action, 'wikidebateswikipediapreview' );
	assert.equal( calls[ 0 ].params.article, 'Climate change' );
	assert.equal( calls[ 0 ].params.language, 'en' );
	assert.equal( Object.hasOwn( calls[ 0 ].params, 'text' ), false );
	await reply( 0, '<p>Native extract</p>' );
	assert.match( contents(), /Native extract/ );
	leave();
	holdTimer();
	$( wrap ).trigger( 'mouseenter' );
	assert.match( contents(), /Native extract/, 'Legacy hover also opens synchronously from cache' );
	assert.equal( calls.length, 1 );
	leave();
	wrap.className = 'hover-wikipedia';
	delete wrap.dataset.template;
	delete wrap.dataset.parameter1;
	$( wrap ).trigger( 'mouseenter' );
	assert.match( contents(), /Native extract/, 'Canonical markup shares the same cache entry' );
	assert.equal( calls.length, 1 );
	leave();
} );

test( 'legacy hover data cannot choose a remote host or turn a local link into a template invocation', async ( t ) => {
	const { window, calls, enter, leave, reply } = await fixture( t );
	const link = setLinkPreview( window, 'https://en.wikipedia.org.example.test/wiki/Article' );
	link.parentElement.dataset.template = 'Wikipedia link hover';
	link.parentElement.dataset.parameter1 = 'Injected template name';
	await enter();
	assert.equal( calls.length, 0 );
	leave();
	link.href = '/wiki/Article';
	await enter();
	assert.equal( calls.length, 1 );
	assert.equal( calls[ 0 ].params.action, 'wikidebateslinkpreview' );
	assert.equal( calls[ 0 ].params.page, 'Article' );
	assert.equal( Object.hasOwn( calls[ 0 ].params, 'text' ), false );
	await reply( 0, '<p>Local content</p>' );
} );


test( 'reentering an active Wikipedia hover reuses its response before a held timer', async ( t ) => {
	const { window, calls, enter, leave, reply, contents, holdTimer } = await fixture( t, linkPreviewConfig() );
	const link = setLinkPreview( window, 'https://en.wikipedia.org/wiki/Example_title' );
	link.parentElement.className = 'hover-wikipedia';
	await enter();
	assert.equal( calls.length, 1 );
	leave();
	holdTimer();
	link.href = 'https://en.wikipedia.org/wiki/Example__%20title';
	await enter();
	assert.equal( calls.length, 1, 'Reentry with equivalent title does not dispatch a second request' );
	await reply( 0, '<p>Already active Wikipedia extract</p>' );
	assert.match( contents(), /Already active Wikipedia extract/ );
	leave();
} );

test( 'in-flight Wikipedia hover reuse keeps query and language guards', async ( t ) => {
	const { window, calls, enter, leave, reply, contents, holdTimer, setLanguage } = await fixture( t, linkPreviewConfig() );
	const link = setLinkPreview( window, 'https://en.wikipedia.org/wiki/Example' );
	link.parentElement.className = 'hover-wikipedia';
	await enter();
	leave();
	holdTimer();
	setLanguage( 'en' );
	await enter();
	await reply( 0, '<p>Old language response</p>' );
	assert.doesNotMatch( contents(), /Old language response/ );
	assert.equal( calls.length, 1 );
	leave();
} );
