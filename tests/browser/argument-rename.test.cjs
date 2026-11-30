const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );

test( 'Rename comparison preserves the native panel and fits both themes at narrow widths', async ( t ) => {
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
				'<div class="movepage-wrapper wk-rename-panel" style="box-sizing:border-box;max-width:50em;padding:1em;border:1px solid">' +
				'<dl class="wk-rename-comparison">' +
				'<div class="wk-rename-comparison-row wk-rename-comparison-old"><dt>Ancien titre</dt><dd>' +
				'Les chrétiens ont été principalement <del>été </del>persécutés ' + 'unmotlong'.repeat( 25 ) + '</dd></div>' +
				'<div class="wk-rename-comparison-row wk-rename-comparison-new"><dt>Nouveau titre</dt><dd>' +
				'Les chrétiens ont été principalement persécutés <ins>sans répétition</ins></dd></div></dl>' +
				'<p class="wk-rename-parent-label">Pages à mettre à jour</p><p class="wk-rename-preserve">Les liens sont conservés.</p></div>' );
			await page.addStyleTag( { path: path.resolve( __dirname, '../../modules/features/argumentRename.css' ) } );
			const metrics = await page.evaluate( () => {
				const row = document.querySelector( '.wk-rename-comparison-row' );
				const dt = row.querySelector( 'dt' ).getBoundingClientRect();
				const dd = row.querySelector( 'dd' ).getBoundingClientRect();
				return { overflow: document.documentElement.scrollWidth > window.innerWidth, dt: dt.toJSON(), dd: dd.toJSON() };
			} );
			assert.equal( metrics.overflow, false );
			if ( width <= 540 ) {
				assert.ok( metrics.dd.top >= metrics.dt.bottom, 'Labels stack on narrow viewports' );
			} else {
				assert.ok( metrics.dd.left >= metrics.dt.right, 'Labels align in two columns on wide viewports' );
			}
			for ( const theme of [
				{ surface: '#f8f9fa', removed: '#fee7e6', added: '#dff2e3', expected: 'rgb(248, 249, 250)' },
				{ surface: '#27292d', removed: '#612419', added: '#204c35', expected: 'rgb(39, 41, 45)' }
			] ) {
				await page.addStyleTag( { content: ':root { --background-color-neutral-subtle: ' + theme.surface +
					'; --background-color-error-subtle: ' + theme.removed + '; --background-color-success-subtle: ' + theme.added + '; }' } );
				assert.equal( await page.locator( '.wk-rename-comparison' ).evaluate( el => getComputedStyle( el ).backgroundColor ), theme.expected );
				assert.equal( await page.locator( 'del' ).evaluate( el => getComputedStyle( el ).textDecorationLine ), 'line-through' );
				assert.equal( await page.locator( 'ins' ).evaluate( el => getComputedStyle( el ).textDecorationLine ), 'underline' );
			}
		} finally {
			await page.close();
		}
	}
} );
