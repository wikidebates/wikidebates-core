const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );

test( 'the Minerva Wikipedia margin override leaves ordinary external links untouched', async ( t ) => {
	const browser = await chromium.launch( {
		executablePath: process.env.CHROMIUM_PATH || '/usr/bin/chromium',
		headless: true,
		args: [ '--no-sandbox' ]
	} );
	t.after( () => browser.close() );
	const page = await browser.newPage( {
		viewport: { width: 390, height: 700 },
		isMobile: true,
		hasTouch: true
	} );
	await page.setContent( `<!doctype html><meta name="viewport" content="width=device-width">
		<body class="skin-minerva">
			<p><span class="wk-icon-wikipedia"><a id="wiki" class="external" href="#wiki">Wikipédia</a></span>
				<a id="ordinary" class="external" href="#ordinary">Autre lien</a></p>
			<div id="pfForm"><span class="wk-icon-wikipedia"><a id="editor" class="external" href="#editor">Wikipédia</a></span>
				<a id="other-editor" class="external" href="#other-editor">Autre lien</a></div>
		</body>` );
	// The actual general rule from the pinned Minerva fork's common.less.
	const skinRule = 'a.external { margin-right: 0.25em; padding-right: 13px; }';
	await page.addStyleTag( { content: 'body { font-size: 16px; } ' + skinRule } );
	const read = () => page.evaluate( () => Object.fromEntries(
		[ 'wiki', 'ordinary', 'editor', 'other-editor' ].map( id => {
			const style = getComputedStyle( document.getElementById( id ) );
			return [ id, [ style.marginRight, style.paddingRight ] ];
		} )
	) );
	const original = await read();
	assert.equal( original.wiki[ 0 ], '4px' );
	const sheet = await page.addStyleTag( { path: path.resolve( __dirname, '../../modules/minerva/styles.css' ) } );
	const expected = { ...original, wiki: [ '0px', original.wiki[ 1 ] ], editor: [ '0px', original.editor[ 1 ] ] };
	assert.deepEqual( await read(), expected );
	// More specific than Minerva's generic rule even if it is loaded later.
	await page.addStyleTag( { content: skinRule } );
	assert.deepEqual( await read(), expected );
	// Without the Minerva-only extension stylesheet there is no override.
	await sheet.evaluate( node => node.remove() );
	assert.deepEqual( await read(), original );
} );
