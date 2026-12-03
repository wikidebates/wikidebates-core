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
				'<header class="mw-body-header vector-page-titlebar"><h1 class="firstHeading mw-first-heading" id="firstHeading">Entrez le titre de votre argument</h1><div id="contentSub"></div></header>' +
				'<div class="vector-page-toolbar">Outils</div><div class="vector-column-end">' +
				'<nav class="vector-page-tools-landmark">Outils épinglés</nav><nav class="vector-appearance-landmark">Apparence</nav></div>' +
				'<div id="bodyContent"><div class="wk-addargument">' +
				'<div class="wk-addargument__parent-banner bandeau-en-tete searchaux wk-icon-before wk-icon-argument is-pro">Cet argument sera un argument « pour » dans le débat : ' +
				'<a href="#">Un revenu de base doit-il être instauré ?</a>.</div>' +
				'<form class="wk-addargument__form" data-state="exact"><div class="wk-addargument__guidance">' +
				'<h2 class="wk-addargument__recommendations-heading">Recommandations</h2><ol>' +
				'<li>Ce titre doit rendre <b>la lecture la plus fluide possible</b>.</li>' +
				'<li>Il doit présenter l’argument dans <b>sa version la plus forte et convaincante</b>.</li>' +
				'<li>Préférez les <b>formulations courtes et compréhensibles de tous</b>.</li></ol></div>' +
				'<label class="wk-addargument__sr-only" for="query">Titre de l’argument</label>' +
				'<div class="wk-addargument__search-row"><div class="oo-ui-textInputWidget wk-addargument__input"><input class="oo-ui-inputWidget-input" id="query" type="text"></div>' +
				'<span class="oo-ui-buttonInputWidget wk-addargument__button oo-ui-flaggedElement-primary oo-ui-flaggedElement-progressive"><button id="wk-addargument-create" class="oo-ui-buttonElement-button" disabled>Continuer</button></span></div>' +
				'<div id="wk-addargument-announcement" class="wk-addargument__sr-only" role="status" aria-atomic="true">Un argument porte déjà ce titre.</div>' +
				'<div class="wk-addargument__results"><div class="wk-addargument__status" data-state="exact"><p class="wk-addargument__status-title">Un argument porte déjà ce titre.</p></div>' +
				'<ul class="wk-addargument__list"><li class="wk-addargument__candidate"><a class="wk-addargument__candidate-title" href="#">' +
				'Un titre très long contenant ' + 'unmotexceptionnellementlong'.repeat( 8 ) + '</a>' +
				'<span class="oo-ui-buttonInputWidget oo-ui-flaggedElement-primary wk-addargument__button"><button class="oo-ui-buttonElement-button" type="button">Réutiliser</button></span></li></ul>' +
				'<details class="wk-addargument__additional"><summary class="wk-addargument__additional-summary">Autres arguments similaires (1)</summary>' +
				'<ul class="wk-addargument__list"><li class="wk-addargument__candidate"><a class="wk-addargument__candidate-title" href="#">' +
				'Un autre titre très long contenant ' + 'unmotexceptionnellementlong'.repeat( 8 ) + '</a>' +
				'<span class="oo-ui-buttonInputWidget wk-addargument__button"><button type="button">Réutiliser</button></span></li></ul></details></div>' +
				'<div class="wk-addargument__actions"><a class="wk-addargument__cancel" href="#">Retour</a></div></form></div></div></main></body>' );
			// Reproduce the production symptom: the outer header and body share
			// skin padding, and the header has its own full-width background.
			// Do not inject a visually-hidden rule: the extension must supply it.
			await page.addStyleTag( { content: [
				'body { margin: 0; }',
				'.mw-body-header, #bodyContent, .heading-holder { box-sizing: border-box; padding-inline: 2rem; }',
				'.mw-body-header { position: relative; display: flex; padding-block: 1rem; background: #f8f9fa; }',
				'.vector-page-titlebar::after { content: ""; position: absolute; bottom: 0; left: 0; right: 0; height: 1px; background: #a2a9b1; }',
				'.vector-page-titlebar .firstHeading { flex-grow: 1; padding: 0; border: 0; margin: 0; }',
				'.heading-holder .page-heading { margin-block-end: 12px; }',
				'button { background-color: #f8f9fa; color: #202122; }',
				'button:disabled { background-color: #c8ccd1; }',
				'@media ( max-width: 600px ) { .mw-body-header, #bodyContent, .heading-holder { padding-inline: 1rem; } }'
			].join( '\n' ) } );
			await page.addStyleTag( { path: path.resolve( __dirname, '../../modules/features/addArgument.css' ) } );
			const disclosure = page.locator( 'details.wk-addargument__additional' );
			const summary = disclosure.locator( 'summary' );
			const secondary = disclosure.locator( '.wk-addargument__candidate' );
			const firstCandidate = page.locator( '.wk-addargument__results > .wk-addargument__list > li' );
			const checkDisclosure = async ( dark = false ) => {
				const [ header, first ] = await Promise.all( [ summary.boundingBox(), firstCandidate.boundingBox() ] );
				assert.ok( header.y - ( first.y + first.height ) >= 11.5, 'Disclosure has a distinct 12px gap above it' );
				assert.ok( Math.abs( header.x - first.x ) < 1 && Math.abs( header.width - first.width ) < 1,
					'Disclosure aligns with the full result width' );
				assert.ok( header.height >= ( width <= 600 ? 44 : 40 ), 'Disclosure is a comfortable click/touch target' );
				const style = await summary.evaluate( el => {
					const css = getComputedStyle( el );
					return [ css.color, css.backgroundColor, css.borderTopWidth, css.fontWeight,
						getComputedStyle( el, '::before' ).transform ];
				} );
				assert.deepEqual( style.slice( 0, 4 ), dark ?
					[ 'rgb(136, 163, 232)', 'rgb(39, 41, 45)', '1px', '600' ] :
					[ 'rgb(51, 102, 204)', 'rgb(248, 249, 250)', '1px', '600' ],
					'Disclosure uses skin tokens for a distinct, readable control' );
				return style[4];
			};
			const form = page.locator( '.wk-addargument__form' );
			const results = page.locator( '.wk-addargument__results' );
			const actions = page.locator( '.wk-addargument__actions' );
			const checkActionSpacing = async () => {
				const previous = await results.isVisible() ? results : page.locator( '.wk-addargument__search-row' );
				const [ end, navigation ] = await Promise.all( [ previous.boundingBox(), actions.boundingBox() ] );
				assert.ok( Math.abs( navigation.y - ( end.y + end.height ) - 16 ) < 1,
					'Only a 16px gap separates the navigation actions from the search/results' );
				const back = await actions.locator( 'a' ).boundingBox();
				assert.ok( Math.abs( back.x - navigation.x ) < 1, 'Back is aligned at the left of the editor' );
				assert.equal( await actions.locator( 'button' ).count(), 0, 'Back is the only bottom navigation action' );
				assert.deepEqual( await actions.evaluate( el => {
					const css = getComputedStyle( el );
					return [ css.borderTopWidth, css.paddingTop ];
				} ), [ '0px', '0px' ], 'No separator or extra padding above navigation' );
			};
			const checkIdleSpacing = async () => {
				const html = await results.evaluate( el => {
					const saved = el.innerHTML;
					el.replaceChildren();
					return saved;
				} );
				const state = await form.getAttribute( 'data-state' );
				await form.evaluate( el => { el.dataset.state = 'idle'; } );
				assert.equal( await results.isVisible(), false, 'Empty results do not reserve space' );
				await checkActionSpacing();
				await results.evaluate( ( el, saved ) => { el.innerHTML = saved; }, html );
				await form.evaluate( ( el, value ) => { el.dataset.state = value; }, state );
			};
			const checkSecondary = async () => {
				const primaryTitle = firstCandidate.locator( '.wk-addargument__candidate-title' );
				const secondaryTitle = secondary.locator( '.wk-addargument__candidate-title' );
				const styles = await Promise.all( [ primaryTitle, secondaryTitle ].map( title =>
					title.evaluate( el => {
						const css = getComputedStyle( el );
						const row = getComputedStyle( el.closest( 'li' ) );
						return [ css.fontWeight, css.color, css.fontSize, row.paddingBlockStart, css.opacity, row.opacity ];
					} )
				) );
				assert.equal( styles[ 0 ][ 0 ], '600', 'Primary titles remain prominent' );
				assert.equal( styles[ 1 ][ 0 ], '400', 'Secondary titles use regular weight' );
				assert.deepEqual( styles[ 1 ].slice( 1, 3 ), styles[ 0 ].slice( 1, 3 ), 'Same link contrast and text size' );
				assert.ok( parseFloat( styles[ 1 ][ 3 ] ) < parseFloat( styles[ 0 ][ 3 ] ), 'Secondary rows are more compact' );
				assert.equal( styles[ 1 ][ 3 ], width <= 600 ? '8px' : '6px', 'Only desktop secondary rows are compacted' );
				assert.deepEqual( styles[ 1 ].slice( 4 ), [ '1', '1' ], 'No opacity reduction' );
				assert.ok( ( await secondary.locator( 'button' ).boundingBox() ).height >= ( width <= 600 ? 44 : 32 ),
					'Secondary reuse remains a full-size target' );
			};
			await checkActionSpacing();
			await checkIdleSpacing();
			const checkRowHighlight = async ( dark = false ) => {
				await page.mouse.move( 0, 0 );
				await firstCandidate.locator( 'a' ).focus();
				const highlight = dark ? 'rgb(39, 41, 45)' : 'rgb(248, 249, 250)';
				assert.equal( await firstCandidate.evaluate( el => getComputedStyle( el ).backgroundColor ), highlight,
					'Keyboard focus softly highlights the active row' );
				await firstCandidate.locator( 'a' ).evaluate( el => el.blur() );
				await firstCandidate.hover();
				assert.equal( await firstCandidate.evaluate( el => getComputedStyle( el ).backgroundColor ), highlight,
					'Pointer hover uses the same skin-aware neutral background' );
				await page.mouse.move( 0, 0 );
				assert.equal( await firstCandidate.evaluate( el => getComputedStyle( el ).backgroundColor ), 'rgba(0, 0, 0, 0)',
					'Unfocused and unhovered rows keep their original transparent background' );
				assert.equal( await firstCandidate.evaluate( el => getComputedStyle( el ).paddingBlockStart ),
					width <= 600 ? '10px' : '8px', 'Only desktop rows are compacted' );
			};
			const checkActionSize = async () => {
				const input = await page.locator( '.wk-addargument__input input' ).boundingBox();
				const next = await page.locator( '#wk-addargument-create' ).boundingBox();
				const bar = await page.locator( '.wk-addargument__search-row' ).boundingBox();
				const panel = await form.boundingBox();
				const banner = await page.locator( '.wk-addargument__parent-banner' ).boundingBox();
				const near = ( actual, expected, message ) => assert.ok( Math.abs( actual - expected ) < 1, message );
				assert.equal( await page.locator( '.wk-addargument__search-row button' ).count(), 1, 'Continue is the single action beside the title' );
				near( bar.x, panel.x, 'Bar starts at the editor edge' );
				near( bar.width, panel.width, 'Bar occupies the full editor width' );
				near( banner.x, bar.x, 'Parent banner aligns with the bar' );
				near( banner.width, bar.width, 'Parent banner and bar have the same width' );
				if ( await results.isVisible() ) {
					for ( const locator of [ firstCandidate, summary, secondary ] ) {
						if ( await locator.isVisible() ) {
							const row = await locator.boundingBox();
							near( row.x, bar.x, 'Result starts at the bar edge' );
							near( row.width, bar.width, 'Result spans the combined input and Continue width' );
						}
					}
				}
				near( input.x, bar.x, 'Input starts at the editor edge' );
				if ( width <= 600 ) {
					assert.ok( next.height >= 44 && input.height >= 44, 'Mobile controls retain their touch targets' );
					near( input.width, bar.width, 'Mobile input is full width' );
					near( next.width, bar.width, 'Mobile Continue is full width' );
					near( next.x, bar.x, 'Mobile Continue aligns with input' );
					near( next.y, input.y + input.height, 'Mobile Continue touches the field below' );
				} else {
					near( next.height, 36, 'Compact 36px desktop Continue' );
					near( input.height, next.height, 'Field and button have the same height' );
					near( next.y, input.y, 'Field and button share a row' );
					near( next.x, input.x + input.width, 'Continue touches the field on the right' );
					near( next.x + next.width, bar.x + bar.width, 'Continue ends at the editor edge' );
					assert.ok( next.width < 128, 'Continue retains a compact width' );
					assert.equal( await page.locator( '.wk-addargument__search-row > .wk-addargument__button' ).evaluate(
						el => getComputedStyle( el ).flexBasis ), 'auto', 'Continue uses its intrinsic width' );
				}
			};
			const checkStableContinue = async () => {
				const button = page.locator( '#wk-addargument-create' );
				const before = await button.boundingBox();
				const html = await results.evaluate( el => {
					const saved = el.innerHTML;
					el.replaceChildren();
					return saved;
				} );
				await checkActionSize();
				assert.deepEqual( await button.boundingBox(), before, 'Hiding results does not move Continue' );
				await results.evaluate( ( el, saved ) => { el.innerHTML = saved; }, html );
				assert.deepEqual( await button.boundingBox(), before, 'Restoring results does not move Continue' );
			};
			await checkRowHighlight();
			await checkActionSize();
			await checkStableContinue();
			const closedChevron = await checkDisclosure();
			assert.equal( await secondary.isVisible(), false, 'Secondary titles start collapsed' );
			assert.equal( await summary.isVisible(), true );
			await summary.focus();
			await page.keyboard.press( 'Enter' );
			assert.equal( await secondary.isVisible(), true, 'Native summary opens by keyboard' );
			await checkSecondary();
			await checkActionSize();
			await checkActionSpacing();
			assert.notEqual( await summary.evaluate( el => getComputedStyle( el, '::before' ).transform ),
				closedChevron, 'Chevron indicates the expanded state' );
			assert.equal( await page.evaluate( () => document.documentElement.scrollWidth > window.innerWidth ), false );
			await page.keyboard.press( 'Enter' );
			assert.equal( await secondary.isVisible(), false, 'Native summary closes by keyboard' );
			await checkActionSpacing();
			const metrics = await page.evaluate( () => {
				const rect = selector => document.querySelector( selector ).getBoundingClientRect();
				return {
					overflow: document.documentElement.scrollWidth > window.innerWidth,
					input: rect( '.wk-addargument__input input' ).toJSON(),
					banner: rect( '.wk-addargument__parent-banner' ).toJSON(),
					recommendations: rect( '.wk-addargument__recommendations-heading' ).toJSON(),
					candidate: rect( '.wk-addargument__candidate button' ).toJSON(),
					panel: rect( '.wk-addargument__form' ).toJSON(),
					heading: rect( '#firstHeading' ).toJSON(),
					header: rect( '.vector-page-titlebar' ).toJSON(),
					body: rect( '#bodyContent' ).toJSON()
				};
			} );
			assert.equal( metrics.overflow, false, 'No horizontal overflow at ' + width );
			const minHeight = width <= 600 ? 44 : 32;
			assert.ok( metrics.input.width > 0 && metrics.input.height >= minHeight && metrics.candidate.height >= minHeight );
			assert.ok( metrics.heading.bottom <= metrics.banner.top && metrics.banner.bottom <= metrics.recommendations.top );
			assert.ok( metrics.panel.width <= 736 );
			assert.ok( Math.abs( metrics.heading.left - metrics.panel.left ) < 1, 'The actual H1 aligns with the form despite skin padding' );
			assert.ok( Math.abs( metrics.heading.width - metrics.panel.width ) < 1, 'The title and editor share the same width' );
			assert.ok( Math.abs( metrics.header.width - metrics.body.width ) < 1, 'The native header background stays full width' );
			assert.equal( await page.locator( '.vector-page-titlebar' ).evaluate( el => getComputedStyle( el, '::after' ).content ), 'none' );
			assert.equal( await page.locator( '#firstHeading' ).evaluate( el => getComputedStyle( el ).paddingInlineStart ), '0px' );
			assert.equal( await page.getByRole( 'textbox', { name: 'Titre de l’argument', exact: true } ).count(), 1 );
			for ( const selector of [ 'label[for="query"]', '#wk-addargument-announcement' ] ) {
				const hidden = await page.locator( selector ).evaluate( el => {
					const css = getComputedStyle( el );
					const rect = el.getBoundingClientRect();
					return [ css.position, css.clipPath, rect.width, rect.height, css.display, css.visibility ];
				} );
				assert.deepEqual( hidden.slice( 0, 4 ), [ 'absolute', 'inset(50%)', 1, 1 ] );
				assert.notEqual( hidden[ 4 ], 'none', 'Assistive text is not display:none' );
				assert.equal( hidden[ 5 ], 'visible' );
			}
			assert.equal( await page.locator( '.vector-page-toolbar' ).isVisible(), false );
			assert.equal( await page.locator( '.vector-page-tools-landmark' ).isVisible(), false );
			assert.equal( await page.locator( '.vector-appearance-landmark' ).isVisible(), true );
			assert.equal( await page.locator( '.wk-addargument__guidance b' ).first().evaluate( el => getComputedStyle( el ).fontWeight ), '700' );
			for ( const selector of [ '.wk-addargument__input input', '.wk-addargument__button button', '.wk-addargument__parent-banner', '.wk-addargument__candidate' ] ) {
				assert.equal( await page.locator( selector ).first().evaluate( el => getComputedStyle( el ).borderRadius ), '0px' );
			}
			await page.addStyleTag( { content: ':root { --background-color-base: #202122; --background-color-neutral-subtle: #27292d; --color-base: #eaecf0; --color-subtle: #c8ccd1; --border-color-subtle: #54595d; --color-progressive: #88a3e8; }' } );
			assert.equal( await page.locator( '.wk-addargument__form' ).evaluate( el => getComputedStyle( el ).backgroundColor ), 'rgb(32, 33, 34)' );
			await checkDisclosure( true );
			await checkRowHighlight( true );
			const primary = page.locator( '#wk-addargument-create' );
			assert.equal( await primary.evaluate( el => getComputedStyle( el ).backgroundColor ), 'rgb(200, 204, 209)', 'Disabled creation stays neutral' );
			await page.addStyleTag( { content: ':root { --background-color-progressive: #36c; --border-color-progressive: #36c; --color-inverted-fixed: #fff; }' } );
			await primary.evaluate( el => { el.disabled = false; } );
			assert.equal( await primary.evaluate( el => getComputedStyle( el ).backgroundColor ), 'rgb(51, 102, 204)', 'Enabled Vector Continue is blue' );
			assert.equal( await primary.evaluate( el => getComputedStyle( el ).color ), 'rgb(255, 255, 255)' );
			await checkActionSize();
			await form.evaluate( el => { el.dataset.state = 'similar'; } );
			assert.equal( await primary.evaluate( el => getComputedStyle( el ).backgroundColor ), 'rgb(51, 102, 204)', 'Continue stays primary with similar results' );
			assert.equal( await primary.textContent(), 'Continuer' );
			assert.equal( await firstCandidate.locator( 'button' ).evaluate( el => getComputedStyle( el ).backgroundColor ), 'rgb(248, 249, 250)', 'Reuse remains a secondary control' );
			// Exercise Minerva's native title/actions wrappers with the same layout.
			await page.evaluate( () => {
				document.body.classList.replace( 'skin-vector-2022', 'skin-minerva' );
				const header = document.querySelector( '.vector-page-titlebar' );
				header.className = 'pre-content heading-holder';
				header.innerHTML = '<div class="page-heading"><h1 id="firstHeading" class="firstHeading mw-first-heading">Entrez le titre de votre argument</h1></div>' +
					'<nav class="page-actions-menu">Actions</nav><ul class="minerva__tab-container"><li>Onglets</li></ul>';
			} );
			assert.equal( await page.locator( '.page-actions-menu' ).isVisible(), false );
			assert.equal( await page.locator( '.minerva__tab-container' ).isVisible(), false );
			assert.equal( await primary.evaluate( el => getComputedStyle( el ).backgroundColor ), 'rgb(51, 102, 204)', 'Continue stays primary on Minerva with similar results' );
			await primary.evaluate( el => { el.disabled = true; } );
			assert.equal( await primary.evaluate( el => getComputedStyle( el ).backgroundColor ), 'rgb(200, 204, 209)', 'Disabled Continue remains neutral on Minerva' );
			await primary.evaluate( el => { el.disabled = false; } );
			await checkDisclosure( true );
			await checkActionSize();
			await checkStableContinue();
			await checkRowHighlight( true );
			await summary.click();
			assert.equal( await secondary.isVisible(), true, 'Secondary titles expand on Minerva' );
			await checkActionSize();
			await checkSecondary();
			await checkActionSpacing();
			assert.equal( await page.evaluate( () => document.documentElement.scrollWidth > window.innerWidth ), false );
			await summary.click();
			assert.equal( await secondary.isVisible(), false );
			await checkActionSpacing();
			await checkIdleSpacing();
			const minervaHeading = await page.locator( '#firstHeading' ).boundingBox();
			assert.ok( Math.abs( minervaHeading.x - metrics.panel.left ) < 1 );
			assert.ok( Math.abs( minervaHeading.width - metrics.panel.width ) < 1 );
			await page.evaluate( () => document.body.classList.remove( 'wk-addargument-page' ) );
			assert.equal( await page.locator( '.page-actions-menu' ).isVisible(), true, 'Other pages retain their skin actions' );
			assert.equal( await page.locator( '.vector-page-toolbar' ).isVisible(), true, 'Other pages retain their toolbar' );
		} finally {
			await page.close();
		}
	}
} );
