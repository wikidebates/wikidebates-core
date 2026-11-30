const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );

test( 'Compact native rename selection wraps long labels and actions on mobile', async ( t ) => {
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
				'<p>Vous pouvez renommer du même coup le titre affiché dans les pages ci-dessous.</p>' +
				'<div class="wk-rename-parent"><label class="oo-ui-labelElement-label"><input type="checkbox" checked>' +
				'Un argument ' + 'unmotlong'.repeat( 25 ) + '</label></div>' +
				'<div class="wk-rename-parent"><label class="oo-ui-labelElement-label"><input type="checkbox" checked>' +
				'Renommer le nom de l’argument lui-même</label></div>' +
				'<div class="wk-rename-actions"><button>Mettre à jour 2 pages</button><a href="#">Ignorer</a></div></div>' );
			await page.addStyleTag( { path: path.resolve( __dirname, '../../modules/features/argumentRename.css' ) } );
			assert.equal( await page.evaluate( () => document.documentElement.scrollWidth > window.innerWidth ), false );
			assert.equal( await page.locator( '.wk-rename-actions' ).evaluate( el => getComputedStyle( el ).flexWrap ), 'wrap' );
		} finally {
			await page.close();
		}
	}
} );
