const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const config = require( '../../resources/bibliography-fields.json' );
const { environment } = require( './fixture.cjs' );

function row( template, index, language, value = '', textarea = true ) {
	const names = language === 'fr' ?
		[ 'ouvrage', 'auteurs', 'édition', 'date', 'page', 'citation', 'numéro', 'localisation', 'avertissements', 'lien' ] :
		[ 'work', 'authors', 'publisher', 'date', 'page', 'quote', 'issue', 'location', 'warnings', 'link' ];
	return '<div class="multipleTemplateInstance">' + names.map( ( name, i ) => {
		const field = template + '[' + index + '][' + name + ']';
		const text = i === 4 ? '42' : i === 5 ? 'Do not change' : i === 7 ? 'Chapter' : i === 8 ? 'Warning' : i === 1 ? value : '';
		return textarea ?
			'<span class="inputSpan" data-input-type="text"><textarea class="createboxInput autoGrow pf-singleline-text" rows="1" name="' + field + '">' + text + '</textarea></span>' :
			'<input type="text" name="' + field + '" value="' + text + '">';
	} ).join( '' ) + '</div>';
}

async function setup( t, language ) {
	const template = language === 'fr' ? 'Citation' : 'Quote';
	const env = await environment(
		'<form id="pfForm">' + row( template, '0a', language ) + row( template, '1a', language, 'Existing author' ) +
		'<input name="Other[work]"></form>',
		{ wgWikidebatesBibliography: config[ language ] }
	);
	t.after( env.close );
	const { window, $ } = env;
	const timers = new Map();
	const calls = [];
	let serial = 0;
	window.setTimeout = ( callback, delay ) => {
		assert.equal( delay, 250 );
		timers.set( ++serial, callback );
		return serial;
	};
	window.clearTimeout = ( id ) => timers.delete( id );
	window.mw.msg = ( key ) => key;
	window.mw.Api = function () {
		this.get = ( params ) => {
			const deferred = $.Deferred();
			const request = deferred.promise();
			request.abort = () => { request.aborted = true; };
			calls.push( { params, deferred, request } );
			return request;
		};
	};
	env.run( 'modules/features/bibliography.js' );
	function type( node, value ) {
		node.focus();
		node.value = value;
		node.dispatchEvent( new window.Event( 'input', { bubbles: true } ) );
	}
	function fireTimer() {
		const callbacks = [ ...timers.values() ];
		timers.clear();
		callbacks.forEach( ( callback ) => callback() );
	}
	function reply( i, fields ) {
		calls[ i ].deferred.resolve( { wikidebatesbibliography: { results: [ fields ] } } );
	}
	const rows = () => Array.from( window.document.querySelectorAll( '.multipleTemplateInstance' ) );
	const fields = ( i ) => Array.from( rows()[ i ].querySelectorAll( 'input, textarea' ) );
	return { ...env, template, rows, fields, timers, calls, type, fireTimer, reply };
}

const candidate = { work: 'Économie', authors: 'Ada', publisher: 'Press', date: '2020', number: 'IV' };

test( 'FR: stale requests cannot populate suggestions; selection updates only current instance', async ( t ) => {
	const env = await setup( t, 'fr' );
	const { window, fields, type, fireTimer, reply, calls, timers } = env;
	const first = fields( 0 );
	const second = fields( 1 );
	type( first[ 0 ], 'Éc' );
	assert.equal( timers.size, 0 );
	type( first[ 0 ], 'Éco' );
	fireTimer();
	type( first[ 0 ], 'Écon' );
	assert.equal( calls[ 0 ].request.aborted, true );
	reply( 0, { work: 'Stale' } );
	assert.equal( window.document.querySelector( '.wk-bibliography-option' ), null );
	fireTimer();
	assert.equal( calls[ 1 ].params.field, 'work' );
	reply( 1, candidate );
	const suggestion = window.document.querySelector( '.wk-bibliography-option' );
	assert.ok( suggestion );
	let changes = 0;
	first[ 1 ].addEventListener( 'change', () => changes++ );
	suggestion.click();
	assert.deepEqual( first.map( ( node ) => node.value ), [ 'Économie', 'Ada', 'Press', '2020', '42', 'Do not change', 'IV', 'Chapter', 'Warning', '' ] );
	assert.equal( second[ 1 ].value, 'Existing author' );
	assert.equal( changes, 1 );
	assert.equal( timers.size, 0, 'No recursive request after filling fields' );
} );

test( 'EN: keyboard selection, explicit confirmation and dynamic Page Forms instances', async ( t ) => {
	const env = await setup( t, 'en' );
	const { window, fields, type, fireTimer, reply, template, calls } = env;
	const second = fields( 1 );
	type( second[ 0 ], 'Eco' );
	fireTimer();
	reply( 0, candidate );
	const key = ( value ) => second[ 0 ].dispatchEvent( new window.KeyboardEvent( 'keydown', {
		key: value, bubbles: true, cancelable: true
	} ) );
	window.confirm = () => false;
	key( 'ArrowDown' );
	assert.equal( second[ 0 ].getAttribute( 'aria-activedescendant' ), 'wk-bibliography-option-0' );
	key( 'Enter' );
	assert.equal( second[ 1 ].value, 'Existing author' );
	window.confirm = () => true;
	key( 'Enter' );
	assert.equal( second[ 1 ].value, 'Ada' );
	assert.equal( second[ 4 ].value, '42' );
	assert.equal( second[ 5 ].value, 'Do not change' );
	const form = window.document.getElementById( 'pfForm' );
	form.insertAdjacentHTML( 'beforeend', row( template, 2, 'en', '', false ) );
	const third = fields( 2 );
	type( third[ 0 ], 'Eco' );
	fireTimer();
	reply( 1, candidate );
	window.document.querySelector( '.wk-bibliography-option' ).click();
	assert.equal( third[ 1 ].value, 'Ada' );
	assert.equal( third[ 6 ].value, 'IV', 'Canonical English issue field' );
	assert.equal( third[ 7 ].value, 'Chapter' );
	assert.equal( third[ 8 ].value, 'Warning' );
	assert.equal( calls.length, 2 );
} );


test( 'Grouped suggestions without a unique URL preserve the existing link', async ( t ) => {
	const env = await setup( t, 'fr' );
	const { window, fields, type, fireTimer, reply } = env;
	const first = fields( 0 );
	first[ 9 ].value = 'https://example.test/quoted-passage#page=42';
	window.confirm = () => { throw new Error( 'No unrelated nonempty field should be overwritten' ); };
	type( first[ 0 ], 'Eco' );
	fireTimer();
	reply( 0, candidate );
	window.document.querySelector( '.wk-bibliography-option' ).click();
	assert.equal( first[ 9 ].value, 'https://example.test/quoted-passage#page=42' );
	assert.equal( first[ 4 ].value, '42' );
	assert.equal( first[ 1 ].value, 'Ada' );
} );

test( 'A unique reusable URL fills an empty link field', async ( t ) => {
	const env = await setup( t, 'en' );
	const { window, fields, type, fireTimer, reply } = env;
	const first = fields( 0 );
	type( first[ 0 ], 'Eco' );
	fireTimer();
	reply( 0, { ...candidate, link: 'https://example.test/edition' } );
	window.document.querySelector( '.wk-bibliography-option' ).click();
	assert.equal( first[ 9 ].value, 'https://example.test/edition' );
} );


test( 'Keyboard variants normalize on explicit selection and manual change only', async ( t ) => {
	const env = await setup( t, 'fr' );
	const { window, fields, type, fireTimer, reply } = env;
	const first = fields( 0 );
	const second = fields( 1 );
	first[ 5 ].value = 'Texte d’auteur…';
	first[ 9 ].value = 'https://example.test/œ';
	second[ 0 ].value = 'Œuvre ancienne';
	type( first[ 0 ], 'Oeu' );
	fireTimer();
	reply( 0, { work: 'L’œuvre d’Émile «Æ» – Œ…', authors: 'Émile' } );
	const option = window.document.querySelector( '.wk-bibliography-option' );
	assert.equal( option.querySelector( '.wk-bibliography-option-title' ).textContent, "L'oeuvre d'Émile «Ae» - Oe..." );
	option.click();
	assert.equal( first[ 0 ].value, "L'oeuvre d'Émile «Ae» - Oe..." );
	assert.equal( first[ 5 ].value, 'Texte d’auteur…' );
	assert.equal( first[ 9 ].value, 'https://example.test/œ' );
	assert.equal( second[ 0 ].value, 'Œuvre ancienne' );
	type( first[ 1 ], 'Lʼauteur\u202f— Émile Gérardin‑Laverge' );
	first[ 1 ].dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
	assert.equal( first[ 1 ].value, "L'auteur - Émile Gérardin-Laverge" );
	type( first[ 1 ], "L’'auteur" );
	first[ 1 ].dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
	assert.equal( first[ 1 ].value, "L’'auteur" );
	type( first[ 5 ], 'Autre citation…' );
	first[ 5 ].dispatchEvent( new window.Event( 'change', { bubbles: true } ) );
	assert.equal( first[ 5 ].value, 'Autre citation…' );
	type( first[ 1 ], '«Auteur» “Émile” "Ada" – L’œuvre' );
	window.document.getElementById( 'pfForm' ).dispatchEvent( new window.Event( 'submit', { bubbles: true, cancelable: true } ) );
	assert.equal( first[ 1 ].value, "«Auteur» “Émile” \"Ada\" - L'oeuvre" );
	assert.equal( second[ 0 ].value, 'Œuvre ancienne' );
} );


test( 'Work-name suggestions only change the selected field, including when other metadata exists', async ( t ) => {
	for ( const language of [ 'fr', 'en' ] ) {
		const env = await setup( t, language );
		const { window, fields, type, fireTimer, reply, template, rows } = env;
		const first = fields( 0 );
		const article = window.document.createElement( 'textarea' );
		article.name = template + '[0a][article]';
		article.value = 'Existing article';
		rows()[ 0 ].appendChild( article );
		first[ 1 ].value = 'Existing author';
		first[ 2 ].value = 'Existing press';
		first[ 3 ].value = '1999';
		first[ 6 ].value = '8';
		first[ 9 ].value = 'https://example.test/existing';
		const before = fields( 0 ).slice( 1 ).map( node => node.value );
		window.confirm = () => { throw new Error( 'Selecting a publication must not replace unrelated fields' ); };
		let unrelatedChanges = 0;
		fields( 0 ).slice( 1 ).forEach( node => node.addEventListener( 'change', () => unrelatedChanges++ ) );
		for ( const [ index, record ] of [
			[ 0, { work: 'Le Figaro' } ],
			[ 1, { work: 'Le Monde', article: 'Other article', authors: 'Other author', date: '2021',
				link: 'https://example.test/other' } ]
		] ) {
			type( first[ 0 ], record.work );
			fireTimer();
			reply( index, record );
			const choice = window.document.querySelector( '.wk-bibliography-option' );
			assert.equal( choice.textContent, record.work );
			assert.equal( choice.querySelector( '.wk-bibliography-option-details' ), null );
			choice.click();
			assert.equal( first[ 0 ].value, record.work );
			assert.deepEqual( fields( 0 ).slice( 1 ).map( node => node.value ), before );
			assert.equal( fields( 1 )[ 1 ].value, 'Existing author' );
		}
		assert.equal( unrelatedChanges, 0 );
	}
} );


test( 'Bibliographic token removal preserves native click by excluding the control from dragging', async ( t ) => {
	const env = await setup( t, 'en' );
	const { window, $, rows } = env;
	const span = window.document.createElement( 'span' );
	span.className = 'inputSpan';
	span.innerHTML = '<select multiple class="pfTokens" name="Quote[0a][article][]"></select>' +
		'<ul><li><span class="select2-selection__choice__remove">×</span></li></ul>';
	rows()[ 0 ].appendChild( span );
	const token = span.querySelector( 'select' );
	const remove = span.querySelector( '.select2-selection__choice__remove' );
	const options = { filter: null, preventOnFilter: true };
	$( token ).data( 'pfTokensInstance', {
		sortable: { option( name, value ) {
			if ( arguments.length === 2 ) {
				options[ name ] = value;
			}
			return options[ name ];
		} }
	} );
	let nativeReached = false;
	span.querySelector( 'ul' ).addEventListener( 'touchstart', event => {
		nativeReached = true;
		assert.equal( options.filter, '.select2-selection__choice__remove' );
		assert.equal( options.preventOnFilter, false );
		assert.equal( event.defaultPrevented, false );
	} );
	remove.dispatchEvent( new window.Event( 'touchstart', { bubbles: true, cancelable: true } ) );
	assert.equal( nativeReached, true, 'Do not swallow the native event' );
	// Existing/custom filters are not overwritten.
	options.filter = '.custom-filter';
	options.preventOnFilter = true;
	remove.dispatchEvent( new window.Event( 'pointerdown', { bubbles: true, cancelable: true } ) );
	assert.deepEqual( options, { filter: '.custom-filter', preventOnFilter: true } );
	// Cancel focus/scroll on the remove control, not the eventual click,
	// other mouse buttons, or the rest of the token.
	const primary = new window.MouseEvent( 'mousedown', { button: 0, bubbles: true, cancelable: true } );
	remove.dispatchEvent( primary );
	assert.equal( primary.defaultPrevented, true );
	const click = new window.MouseEvent( 'click', { button: 0, bubbles: true, cancelable: true } );
	remove.dispatchEvent( click );
	assert.equal( click.defaultPrevented, false );
	const secondary = new window.MouseEvent( 'mousedown', { button: 2, bubbles: true, cancelable: true } );
	remove.dispatchEvent( secondary );
	assert.equal( secondary.defaultPrevented, false );
	const other = new window.MouseEvent( 'mousedown', { button: 0, bubbles: true, cancelable: true } );
	span.querySelector( 'li' ).dispatchEvent( other );
	assert.equal( other.defaultPrevented, false );
} );
