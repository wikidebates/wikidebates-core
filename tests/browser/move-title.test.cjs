const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );

// A narrow contract fixture for the MediaWiki 1.43 widgets. The real title
// validation and autosizing belong to MediaWiki and OOUI, not this extension.
function installWidgets() {
	const complex = { $element: $( '#wpNewTitle' ) };
	function events( widget ) {
		const handlers = {};
		widget.on = ( name, fn ) => ( handlers[ name ] ||= [] ).push( fn );
		widget.emit = ( name, ...args ) => ( handlers[ name ] || [] ).forEach( fn => fn( ...args ) );
		return widget;
	}
	const $input = $( 'input[name="wpNewTitleMain"]' );
	const title = complex.title = events( {
		$input,
		$element: $input.parent(),
		suggestions: false,
		isDisabled: () => false,
		isReadOnly: () => false,
		getValue: () => $input.val(),
		setValue( value ) {
			while ( new TextEncoder().encode( value ).length > 255 ) {
				value = Array.from( value ).slice( 0, -1 ).join( '' );
			}
			if ( value !== $input.val() ) {
				$input.val( value );
				this.emit( 'change', value );
			}
		},
		getValidity() {
			return /[<>]/.test( this.getValue() ) ? $.Deferred().reject().promise() : $.Deferred().resolve().promise();
		}
	} );
	complex.namespace = events( {} );
	$( 'select' ).on( 'change', () => complex.namespace.emit( 'change' ) );
	window.OO = { ui: {
		infuse: () => complex,
		MultilineTextInputWidget: function ( config ) {
			events( this );
			this.$element = $( '<div>' ).attr( 'id', config.id );
			this.$input = $( '<textarea>' ).attr( { id: config.inputId, rows: config.rows, name: config.name } )
				.addClass( 'oo-ui-inputWidget-input' ).appendTo( this.$element );
			this.setValue = ( value ) => {
				this.$input.val( config.inputFilter( value ) );
				this.adjustSize();
				this.setValidityFlag();
			};
			this.adjustSize = () => {
				const node = this.$input[ 0 ];
				node.style.height = 'auto';
				if ( node.isConnected ) {
					node.style.height = ( node.scrollHeight + 2 ) + 'px';
				}
			};
			this.setValidityFlag = () => config.validate().then( valid => this.$input.attr( 'aria-invalid', String( !valid ) ) );
			this.selectRange = ( start, end ) => {
				this.$input[ 0 ].focus();
				this.$input[ 0 ].setSelectionRange( start, end );
			};
			this.$input.on( 'input', () => this.setValue( this.$input.val() ) );
			this.$input.on( 'keypress', ( event ) => {
				if ( event.which === 13 && !config.allowLinebreaks ) {
					event.preventDefault();
					this.emit( 'enter', event );
				}
			} );
			this.setValue( config.value );
			this.$input[ 0 ].defaultValue = this.$input.val();
		}
	} };
	window.mw = { msg: () => 'Nouveau titre :' };
	window.nativeTitle = title;
	window.submissions = [];
	document.querySelector( 'form' ).addEventListener( 'submit', ( event ) => {
		event.preventDefault();
		window.submissions.push( new FormData( event.target ).getAll( 'wpNewTitleMain' ) );
	} );
}

test( 'Move title wraps, keeps one native POST value and preserves native checks', async ( t ) => {
	const browser = await chromium.launch( {
		executablePath: process.env.CHROMIUM_PATH || '/usr/bin/chromium',
		headless: true,
		args: [ '--no-sandbox' ]
	} );
	t.after( () => browser.close() );
	const page = await browser.newPage( { viewport: { width: 320, height: 900 } } );
	const original = 'Dans l’expérience mystique, le sujet expérimente une réalité qui dépasse le monde sensible';
	await page.setContent( '<!doctype html><meta name="viewport" content="width=device-width">' +
		'<style>form{max-width:50em;padding:12px}textarea,input{box-sizing:border-box;width:100%;font:16px/22px sans-serif;padding:6px;border:1px solid;resize:none}.mw-widget-titleInputWidget{display:inline-block;width:100%;max-width:29.5em}</style>' +
		'<form id="movepage"><div id="wpNewTitle"><div class="mw-widget-namespaceInputWidget"><select><option>Article</option><option>Discussion</option></select></div>' +
		'<label for="old-input">Nouveau titre :</label><div id="wpNewTitleMain" class="mw-widget-titleInputWidget"><input id="old-input" name="wpNewTitleMain" value="' + original + '"></div></div>' +
		'<button name="wpMove" type="submit">Renommer</button></form>' );
	await page.addScriptTag( { path: require.resolve( 'jquery/dist/jquery.js' ) } );
	await page.evaluate( installWidgets );
	await page.addStyleTag( { path: path.resolve( __dirname, '../../modules/features/moveTitle.css' ) } );
	const script = path.resolve( __dirname, '../../modules/features/moveTitle.js' );
	await page.addScriptTag( { path: script } );
	const editor = page.locator( '.wk-move-title textarea' );
	await editor.waitFor( { state: 'visible' } );
	assert.equal( await editor.inputValue(), original );
	const tall = ( await editor.boundingBox() ).height;
	assert.ok( tall > 36 );
	assert.equal( await page.evaluate( () => document.documentElement.scrollWidth <= innerWidth ), true );
	await page.setViewportSize( { width: 1280, height: 900 } );
	await page.waitForFunction( h => document.querySelector( '.wk-move-title textarea' ).offsetHeight < h, tall );
	await editor.fill( 'Titre court' );
	const short = ( await editor.boundingBox() ).height;
	await editor.fill( 'Titre\navec\nretours' );
	assert.equal( await editor.inputValue(), 'Titre avec retours' );
	await editor.fill( 'é'.repeat( 180 ) );
	assert.equal( await editor.inputValue(), 'é'.repeat( 127 ) );
	await editor.fill( '<invalide>' );
	await page.waitForFunction( () => document.querySelector( '.wk-move-title textarea' ).getAttribute( 'aria-invalid' ) === 'true' );
	await editor.fill( 'Titre visible' );
	await page.evaluate( () => window.nativeTitle.setValue( 'Ancien titre masqué' ) );
	assert.equal( await editor.inputValue(), 'Titre visible' );
	assert.deepEqual( await page.evaluate( () => new FormData( document.querySelector( 'form' ) ).getAll( 'wpNewTitleMain' ) ), [ 'Titre visible' ] );
	assert.equal( await page.locator( '[name="wpNewTitleMain"]' ).count(), 1 );
	assert.equal( await editor.getAttribute( 'name' ), 'wpNewTitleMain' );
	await page.evaluate( () => { document.querySelector( '.wk-move-title textarea' ).value = 'Titre final'; } );
	await page.locator( 'button[name="wpMove"]' ).click();
	assert.deepEqual( await page.evaluate( () => window.submissions ), [ [ 'Titre final' ] ] );
	await editor.press( 'Enter' );
	assert.deepEqual( await page.evaluate( () => window.submissions ), [ [ 'Titre final' ], [ 'Titre final' ] ] );
	await page.evaluate( () => document.querySelector( 'form' ).reset() );
	await page.waitForFunction( value => document.querySelector( '.wk-move-title textarea' ).value === value, original );
	await editor.fill( 'Titre court' );
	assert.equal( ( await editor.boundingBox() ).height, short );
	await page.addScriptTag( { path: script } );
	await page.waitForTimeout( 50 );
	assert.equal( await editor.count(), 1 );
} );
