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
				'<body class="wk-addargument-page skin-vector-2022"><main id="content">' +
				'<header class="vector-page-titlebar"><h1 id="firstHeading">Entrez le titre de votre argument</h1></header>' +
				'<div class="vector-page-toolbar">Outils</div><div class="vector-column-end">' +
				'<nav class="vector-page-tools-landmark">Outils épinglés</nav><nav class="vector-appearance-landmark">Apparence</nav></div>' +
				'<div id="bodyContent"><div class="wk-addargument">' +
				'<form class="wk-addargument__form" data-state="exact"><div class="wk-addargument__guidance">' +
				'<div class="wk-addargument__title-note">Ce titre sera celui affiché dans le débat.</div>' +
				'<div class="wk-addargument__context"><div class="wk-addargument__relation">Argument pour</div>' +
				'<a class="wk-addargument__parent" href="#">Un revenu de base doit-il être instauré ?</a></div>' +
				'<h2 class="wk-addargument__recommendations-heading">Recommandations</h2><ol>' +
				'<li>Ce titre doit rendre <b>la lecture la plus fluide possible</b>.</li>' +
				'<li>Il doit présenter l’argument dans <b>sa version la plus forte et convaincante</b>.</li>' +
				'<li>Préférez les <b>formulations courtes et compréhensibles de tous</b>.</li></ol></div>' +
				'<label class="mw-visually-hidden" for="query" style="position:absolute;clip-path:inset(50%);width:1px;height:1px;overflow:hidden">Titre de l’argument</label>' +
				'<div class="wk-addargument__search-row"><div class="oo-ui-textInputWidget wk-addargument__input"><input class="oo-ui-inputWidget-input" id="query" type="text"></div>' +
				'<span class="oo-ui-buttonInputWidget wk-addargument__button"><button class="oo-ui-buttonElement-button">Rechercher</button></span></div><p class="wk-addargument__help">Suggestions automatiques.</p>' +
				'<div class="wk-addargument__results"><div class="wk-addargument__status" data-state="exact"><p class="wk-addargument__status-title">Un argument porte déjà ce titre.</p></div>' +
				'<ul class="wk-addargument__list"><li class="wk-addargument__candidate"><a class="wk-addargument__candidate-title" href="#">' +
				'Un titre très long contenant ' + 'unmotexceptionnellementlong'.repeat( 8 ) + '</a>' +
				'<span class="oo-ui-buttonInputWidget oo-ui-flaggedElement-primary wk-addargument__button"><button class="oo-ui-buttonElement-button" type="button">Réutiliser</button></span></li></ul></div>' +
				'<div class="wk-addargument__actions"><a class="wk-addargument__cancel" href="#">Annuler</a><span class="oo-ui-buttonInputWidget wk-addargument__button"><button class="oo-ui-buttonElement-button" disabled>Continuer</button></span></div></form></div></div></main></body>' );
			await page.addStyleTag( { path: path.resolve( __dirname, '../../modules/features/addArgument.css' ) } );
			const metrics = await page.evaluate( () => {
				const rect = selector => document.querySelector( selector ).getBoundingClientRect();
				return {
					overflow: document.documentElement.scrollWidth > window.innerWidth,
					input: rect( '.wk-addargument__input input' ).toJSON(),
					note: rect( '.wk-addargument__title-note' ).toJSON(),
					context: rect( '.wk-addargument__context' ).toJSON(),
					recommendations: rect( '.wk-addargument__recommendations-heading' ).toJSON(),
					search: rect( '.wk-addargument__search-row button' ).toJSON(),
					candidate: rect( '.wk-addargument__candidate button' ).toJSON(),
					panel: rect( '.wk-addargument__form' ).toJSON(),
					heading: rect( '.vector-page-titlebar' ).toJSON()
				};
			} );
			assert.equal( metrics.overflow, false, 'No horizontal overflow at ' + width );
			const minHeight = width <= 600 ? 44 : 32;
			assert.ok( metrics.input.width > 0 && metrics.search.height >= minHeight && metrics.candidate.height >= minHeight );
			assert.ok( metrics.note.bottom <= metrics.context.top && metrics.context.bottom <= metrics.recommendations.top );
			assert.ok( metrics.panel.width <= 736 );
			assert.ok( Math.abs( metrics.heading.left - metrics.panel.left ) < 1, 'The native title aligns with the form' );
			assert.equal( await page.locator( '.vector-page-toolbar' ).isVisible(), false );
			assert.equal( await page.locator( '.vector-page-tools-landmark' ).isVisible(), false );
			assert.equal( await page.locator( '.vector-appearance-landmark' ).isVisible(), true );
			assert.equal( await page.locator( '.wk-addargument__guidance b' ).first().evaluate( el => getComputedStyle( el ).fontWeight ), '700' );
			for ( const selector of [ '.wk-addargument__input input', '.wk-addargument__button button', '.wk-addargument__context', '.wk-addargument__candidate' ] ) {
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
			// Exercise Minerva's native title/actions wrappers with the same layout.
			await page.evaluate( () => {
				document.body.classList.replace( 'skin-vector-2022', 'skin-minerva' );
				const header = document.querySelector( '.vector-page-titlebar' );
				header.className = 'pre-content heading-holder';
				header.innerHTML = '<div class="page-heading"><h1>Entrez le titre de votre argument</h1></div>' +
					'<nav class="page-actions-menu">Actions</nav><ul class="minerva__tab-container"><li>Onglets</li></ul>';
			} );
			assert.equal( await page.locator( '.page-actions-menu' ).isVisible(), false );
			assert.equal( await page.locator( '.minerva__tab-container' ).isVisible(), false );
			const minervaHeading = await page.locator( '.page-heading' ).boundingBox();
			assert.ok( Math.abs( minervaHeading.x - metrics.panel.left ) < 1 );
			await page.evaluate( () => document.body.classList.remove( 'wk-addargument-page' ) );
			assert.equal( await page.locator( '.page-actions-menu' ).isVisible(), true, 'Other pages retain their skin actions' );
			assert.equal( await page.locator( '.vector-page-toolbar' ).isVisible(), true, 'Other pages retain their toolbar' );
		} finally {
			await page.close();
		}
	}
} );
