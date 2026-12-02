const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );
const config = require( '../../resources/bibliography-fields.json' );

test( 'Bibliography suggestions fit desktop and touch screens and fill only the selected textarea group', async ( t ) => {
	const browser = await chromium.launch( {
		executablePath: process.env.CHROMIUM_PATH || '/usr/bin/chromium',
		headless: true,
		args: [ '--no-sandbox' ]
	} );
	t.after( () => browser.close() );
	for ( const width of [ 320, 390, 1280 ] ) {
		const mobile = width < 600;
		const page = await browser.newPage( {
			viewport: { width, height: 900 },
			hasTouch: mobile,
			isMobile: mobile
		} );
		try {
			const row = ( index ) => '<div class="multipleTemplateInstance">' +
				[ 'ouvrage', 'auteurs', 'édition', 'page', 'citation' ].map( ( name, i ) =>
					'<div class="pf-formlayout-row"><label>' + name + '</label><span class="inputSpan" data-input-type="text">' +
					'<textarea class="createboxInput autoGrow pf-singleline-text" rows="1" name="Citation[' + index + '][' + name + ']">' +
					( i === 3 ? '42' : i === 4 ? 'Passage à conserver' : '' ) + '</textarea></span></div>'
				).join( '' ) + '</div>';
			await page.setContent( '<!doctype html><meta name="viewport" content="width=device-width">' +
				'<body class="' + ( mobile ? 'skin-minerva' : 'skin-vector-2022' ) + '"><main><form id="pfForm">' +
				row( '0a' ) + row( '1a' ) + '</form></main></body>' );
			await page.addStyleTag( { content: 'body { margin: 0; padding: 12px; } main { max-width: 700px; } ' +
				'.pf-formlayout-row { margin-bottom: 5px; } .pf-formlayout-row label { display: block; } ' +
				'textarea { box-sizing: border-box; width: 100%; max-width: 100%; } .inputSpan { display: block; }' } );
			await page.addStyleTag( { path: path.resolve( __dirname, '../../modules/features/bibliography.css' ) } );
			const candidate = {
				work: 'L’économie ' + 'ouvrageexceptionnellementlong'.repeat( 10 ),
				authors: 'Ada', publisher: 'Press'
			};
			await page.evaluate( ( { schema, candidate } ) => {
				window.mw = {
					config: { get: () => schema },
					msg: ( key ) => key,
					Api: function () {
						this.get = () => ( {
							done( callback ) {
								callback( { wikidebatesbibliography: { results: [ candidate ] } } );
								return this;
							},
							abort() {}
						} );
					}
				};
			}, { schema: config.fr, candidate } );
			await page.addScriptTag( { path: path.resolve( __dirname, '../../modules/features/bibliography.js' ) } );
			const work = page.locator( 'textarea[name="Citation[0a][ouvrage]"]' );
			await work.fill( 'L’éco' );
			const option = page.locator( '.wk-bibliography-option' );
			await option.waitFor( { state: 'visible' } );
			assert.equal( await page.evaluate( () => document.documentElement.scrollWidth > window.innerWidth ), false,
				'No horizontal overflow at ' + width );
			if ( mobile ) {
				assert.ok( ( await option.boundingBox() ).height >= 44, 'Comfortable touch target' );
				await option.tap();
			} else {
				await work.press( 'ArrowDown' );
				await work.press( 'Enter' );
			}
			assert.equal( await work.inputValue(), candidate.work.replace( '’', "'" ) );
			assert.equal( await page.locator( 'textarea[name="Citation[0a][auteurs]"]' ).inputValue(), 'Ada' );
			assert.equal( await page.locator( 'textarea[name="Citation[0a][édition]"]' ).inputValue(), 'Press' );
			assert.equal( await page.locator( 'textarea[name="Citation[0a][page]"]' ).inputValue(), '42' );
			assert.equal( await page.locator( 'textarea[name="Citation[0a][citation]"]' ).inputValue(), 'Passage à conserver' );
			assert.equal( await page.locator( 'textarea[name="Citation[1a][auteurs]"]' ).inputValue(), '' );
			assert.equal( await option.count(), 0, 'Suggestion panel closed after selection' );
		} finally {
			await page.close();
		}
	}
} );
