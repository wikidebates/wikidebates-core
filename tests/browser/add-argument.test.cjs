const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );

test( 'AddArgument layout stays within the viewport and follows skin color tokens', async ( t ) => {
	const browser = await chromium.launch( {
		executablePath: process.env.CHROMIUM_PATH || '/usr/bin/chromium',
		headless: true,
		args: [ '--no-sandbox' ]
	} );
	t.after( () => browser.close() );
	for ( const width of [ 320, 390, 768, 1280 ] ) {
		const page = await browser.newPage( { viewport: { width, height: 900 } } );
		try {
			await page.setContent( '<!doctype html><meta name="viewport" content="width=device-width">' +
				'<div class="wk-addargument">' +
				'<div class="wk-addargument__context"><div class="wk-addargument__relation">Argument pour</div>' +
				'<a class="wk-addargument__parent" href="#">Un revenu de base doit-il être instauré ?</a></div>' +
				'<form class="wk-addargument__form" data-state="exact"><div class="wk-addargument__guidance">' +
				'<div class="wk-addargument__title-note">Ce titre sera celui affiché dans le débat.</div>' +
				'<h2 class="wk-addargument__recommendations-heading">Recommandations</h2><ol>' +
				'<li>Ce titre doit rendre <b>la lecture la plus fluide possible</b>.</li>' +
				'<li>Il doit présenter l’argument dans <b>sa version la plus forte et convaincante</b>.</li>' +
				'<li>Préférez les <b>formulations courtes et compréhensibles de tous</b>.</li></ol></div>' +
				'<label class="wk-addargument__label" for="query">Titre de l’argument</label>' +
				'<div class="wk-addargument__search-row"><div class="cdx-text-input"><input class="cdx-text-input__input wk-addargument__input" id="query" type="search"></div>' +
				'<button class="cdx-button wk-addargument__button">Rechercher</button></div><p class="wk-addargument__help">Suggestions automatiques.</p>' +
				'<div class="wk-addargument__results"><div class="wk-addargument__status" data-state="exact"><p class="wk-addargument__status-title">Un argument porte déjà ce titre.</p></div>' +
				'<ul class="wk-addargument__list"><li class="wk-addargument__candidate"><a class="wk-addargument__candidate-title" href="#">' +
				'Un titre très long contenant ' + 'unmotexceptionnellementlong'.repeat( 8 ) + '</a>' +
				'<button class="cdx-button cdx-button--action-progressive cdx-button--weight-primary wk-addargument__button wk-addargument__button--candidate" type="button">Réutiliser</button></li></ul></div>' +
				'<div class="wk-addargument__actions"><a class="wk-addargument__cancel" href="#">Annuler</a><button class="cdx-button cdx-button--action-progressive cdx-button--weight-primary wk-addargument__button" disabled>Créer un nouvel argument</button></div></form></div>' );
			await page.addStyleTag( { path: path.resolve( __dirname, '../../modules/features/addArgument.css' ) } );
			const metrics = await page.evaluate( () => {
				const rect = selector => document.querySelector( selector ).getBoundingClientRect();
				return {
					overflow: document.documentElement.scrollWidth > window.innerWidth,
					input: rect( '.wk-addargument__input' ).toJSON(),
					search: rect( '.wk-addargument__search-row button' ).toJSON(),
					candidate: rect( '.wk-addargument__candidate button' ).toJSON(),
					panel: rect( '.wk-addargument__form' ).toJSON()
				};
			} );
			assert.equal( metrics.overflow, false, 'No horizontal overflow at ' + width );
			assert.ok( metrics.input.width > 0 && metrics.search.height >= 44 && metrics.candidate.height >= 44 );
			assert.ok( metrics.panel.width <= 736 );
			for ( const selector of [ '.cdx-text-input', '.wk-addargument__input', '.wk-addargument__button', '.wk-addargument__context', '.wk-addargument__candidate' ] ) {
				assert.equal( await page.locator( selector ).first().evaluate( el => getComputedStyle( el ).borderRadius ), '0px' );
			}
			assert.equal( await page.locator( '.wk-addargument__title-note' ).evaluate( el => getComputedStyle( el ).fontStyle ), 'italic' );
			if ( width <= 600 ) {
				assert.ok( metrics.search.top >= metrics.input.bottom, 'Search stacks below input on mobile' );
				assert.ok( Math.abs( metrics.input.width - metrics.search.width ) < 2 );
			} else {
				assert.ok( metrics.search.left >= metrics.input.right, 'Desktop search is beside input' );
			}
			await page.addStyleTag( { content: ':root { --background-color-base: #202122; --background-color-neutral-subtle: #27292d; --color-base: #eaecf0; --color-subtle: #c8ccd1; --border-color-subtle: #54595d; --color-progressive: #88a3e8; }' } );
			assert.equal( await page.locator( '.wk-addargument__form' ).evaluate( el => getComputedStyle( el ).backgroundColor ), 'rgb(32, 33, 34)' );
			assert.equal( await page.locator( '.wk-addargument__context' ).evaluate( el => getComputedStyle( el ).backgroundColor ), 'rgb(39, 41, 45)' );
		} finally {
			await page.close();
		}
	}
} );
