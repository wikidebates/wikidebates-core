const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );

const dir = path.resolve( __dirname, '../../modules/assessment' );

test( 'Assessment uses ordinary list metrics and removes only its launcher gap', async ( t ) => {
	const browser = await chromium.launch( {
		executablePath: process.env.CHROMIUM_PATH || '/usr/bin/chromium',
		headless: true, args: [ '--no-sandbox' ]
	} );
	t.after( () => browser.close() );
	for ( const skin of [ 'vector-2022', 'minerva' ] ) {
		const page = await browser.newPage( {
			viewport: { width: skin === 'minerva' ? 390 : 1280, height: 900 }
		} );
		try {
			const heading = '<h2 class="wk-icon-selfeval">Situez-vous</h2>';
			const box = '<div class="boite-info navigation-not-searchable noprint">' +
				'<div class="wk-assessment-start-placeholder">Commencer</div></div>';
			const introduction = skin === 'minerva' ?
				'<div class="mw-heading">' + heading + '</div><section class="mf-section-2">' + box + '</section>' :
				'<div class="mw-heading">' + heading + '</div>' + box;
			await page.setContent( '<!doctype html><meta name="viewport" content="width=device-width">' +
				'<main class="mw-parser-output skin-' + skin + '">' + introduction +
				'<div class="mw-heading" id="ordinary-heading"><h2>Autre section</h2></div>' +
				'<div class="boite-info" id="ordinary-box">Autre encadré</div>' +
				'<div id="Argument_map" class="wk-arg-map--top"></div></main>' +
				'<div id="wk-reading-mode"><div class="mw-parser-output wk-assessment-hosted">' +
				'<p class="wk-assessment-banner wk-icon-selfeval">Progression</p><progress class="wk-assessment-progress"></progress>' +
				'<div class="wk-assessment-evaluation"><h2 class="wk-assessment-evaluate">Évaluez cet argument</h2>' +
				'<div class="wk-assessment-advice boite-info"><p>Conseils</p></div></div>' +
				'<div class="wk-assessment-summary"><h3 class="wk-icon-argument">Arguments</h3>' +
				'<ol id="results" class="wk-assessment-detail-list"><li class="wk-assessment-detail-row">' +
				'<div class="wk-assessment-detail-text">Un argument détaillé</div><div class="wk-assessment-detail-points">' +
				'<span class="wk-assessment-point-marks"><span class="wk-assessment-point-mark wk-icon-argument is-pro"></span></span> <span>1 point</span></div>' +
				'</li></ol><ol id="native"><li><div>Un argument détaillé</div><div>1 point</div></li></ol></div></div></div>' );
			// A site-style fixture, not a copy of the production Common.css or skin.
			await page.addStyleTag( { content: 'body { font: 16px Arial; } .mw-heading { margin-block-end: 8px; } ' +
				'.mw-heading > h2, .mw-parser-output h2 { margin-block-end: 4px; } .boite-info, .mf-section-2 { margin-block-start: 12px; } ' +
				'.mw-parser-output ol { margin: .4em 0 .4em 1.6em; padding: 0; } .mw-parser-output li { margin-block: .2em; } ' +
				'.wk-icon-selfeval::before, .wk-icon-argument::before { content: ""; }' } );
			for ( const file of [ 'launch.css', 'hosted.css' ] ) {
				await page.addStyleTag( { path: path.join( dir, file ) } );
			}
			const attached = await page.evaluate( ( { launcher, shell } ) => {
				const mod = { exports: {} };
				new Function( 'module', shell )( mod );
				const definition = mod.exports;
				const launch = { exports: {} };
				new Function( 'require', 'module', launcher )( () => definition, launch );
				return !!launch.exports.attach( document, {}, { start: 'Commencer' }, {} );
			}, { launcher: fs.readFileSync( path.join( dir, 'launch.js' ), 'utf8' ),
				shell: fs.readFileSync( path.join( dir, 'debate-shell.js' ), 'utf8' ) } );
			assert.equal( attached, true );
			const metrics = await page.evaluate( () => {
				const css = ( selector, pseudo ) => getComputedStyle( document.querySelector( selector ), pseudo );
				const listStyle = selector => {
					const s = css( selector );
					return [ s.marginBlockStart, s.marginBlockEnd, s.marginInlineStart, s.paddingInlineStart, s.listStyleType ];
				};
				const rowStyle = selector => {
					const s = css( selector );
					return [ s.marginBlockStart, s.marginBlockEnd, s.paddingBlockStart, s.paddingBlockEnd,
						s.borderBottomWidth, s.fontWeight, s.textAlign ];
				};
				const heading = document.querySelector( '.wk-debate-assessment-heading' );
				const box = document.querySelector( '.wk-debate-assessment-launch' );
				const evaluation = document.querySelector( '.wk-assessment-evaluate' ).getBoundingClientRect();
				const advice = document.querySelector( '.wk-assessment-advice' ).getBoundingClientRect();
				const icon = document.querySelector( '.wk-assessment-point-mark' ).getBoundingClientRect();
				const score = document.querySelector( '.wk-assessment-detail-points > span:last-child' ).getBoundingClientRect();
				return {
					gap: box.getBoundingClientRect().top - heading.getBoundingClientRect().bottom,
					headingMargin: css( '.wk-debate-assessment-heading' ).marginBlockEnd,
					otherHeading: css( '#ordinary-heading' ).marginBlockEnd,
					otherBox: css( '#ordinary-box' ).marginBlockStart,
					progress: [ css( '.wk-assessment-progress' ).marginBlockStart, css( '.wk-assessment-progress' ).marginBlockEnd ],
					banner: css( '.wk-assessment-banner', '::before' ).width,
					headingIcon: css( '.wk-assessment-summary h3', '::before' ).width,
					point: [ icon.width, icon.height ],
					pointPseudo: css( '.wk-assessment-point-mark', '::before' ).width,
					pointAlignment: Math.abs( ( icon.top + icon.bottom - score.top - score.bottom ) / 2 ),
					adviceGap: advice.top - evaluation.bottom,
					results: listStyle( '#results' ), native: listStyle( '#native' ),
					resultRow: rowStyle( '#results > li' ), nativeRow: rowStyle( '#native > li' ),
					scoreWeight: css( '.wk-assessment-detail-points' ).fontWeight
				};
			} );
			assert.equal( metrics.gap, 0, skin + ': no gap between the heading and launch box' );
			assert.equal( metrics.headingMargin, '0px' );
			assert.equal( metrics.otherHeading, '8px' );
			assert.equal( metrics.otherBox, '12px' );
			assert.deepEqual( metrics.progress, [ '16px', '16px' ] );
			assert.equal( metrics.banner, '20px' );
			assert.equal( metrics.headingIcon, '19px' );
			assert.deepEqual( metrics.point, [ 14, 14 ] );
			assert.equal( metrics.pointPseudo, '14px' );
			assert.ok( metrics.pointAlignment < .5 );
			assert.equal( metrics.adviceGap, 0, skin + ': advice directly touches the evaluation heading' );
			assert.deepEqual( metrics.results, metrics.native );
			assert.deepEqual( metrics.resultRow, metrics.nativeRow );
			assert.equal( metrics.scoreWeight, '400' );
		} finally {
			await page.close();
		}
	}
} );
