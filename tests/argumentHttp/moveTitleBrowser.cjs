const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );

const root = process.env.WD_ARGUMENT_HTTP_ROOT;
const lang = process.env.WD_ARGUMENT_HTTP_LANGUAGE;
const origin = 'http://127.0.0.1:8080';
assert.ok( root && path.basename( root ).startsWith( 'wd-argument-http-' ) &&
	fs.readFileSync( path.join( root, '.disposable' ), 'utf8' ) === 'argument-http' );
assert.ok( [ 'fr', 'en' ].includes( lang ) );

async function main() {
	const browser = await chromium.launch( { headless: true, args: [ '--no-sandbox' ] } );
	try {
		for ( const skin of [ 'vector-2022', 'minerva' ] ) {
			const mobile = skin === 'minerva';
			const context = await browser.newContext( {
				viewport: mobile ? { width: 360, height: 800 } : { width: 1280, height: 900 },
				isMobile: mobile,
				hasTouch: mobile
			} );
			try {
				const api = async ( params, form ) => {
					const url = origin + '/api.php?' + new URLSearchParams( { format: 'json', formatversion: '2', ...params } );
					const response = form ? await context.request.post( url, { form } ) : await context.request.get( url );
					assert.equal( response.status(), 200 );
					const data = await response.json();
					assert.ok( !data.error, JSON.stringify( data.error ) );
					return data;
				};
				const loginToken = ( await api( { action: 'query', meta: 'tokens', type: 'login' } ) ).query.tokens.logintoken;
				const login = await api( {}, {
					action: 'login',
					lgname: 'ArgumentHttpBrowserEditor',
					lgpassword: 'Disposable-argument-http-2026!',
					lgtoken: loginToken
				} );
				assert.equal( login.login.result, 'Success' );
				const token = ( await api( { action: 'query', meta: 'tokens' } ) ).query.tokens.csrftoken;
				const old = 'WD browser move ' + skin + ' — un titre assez long pour vérifier le retour à la ligne';
				const next = old.replace( 'vérifier', 'contrôler' );
				const text = lang === 'fr' ? '{{Argument|résumé=Browser rename fixture}}' : '{{Argument|summary=Browser rename fixture}}';
				const created = await api( {}, { action: 'edit', title: old, text, token, createonly: '1' } );
				assert.equal( created.edit.result, 'Success' );

				// Include real editable parents so the post-move OOUI controls
				// load their actual ResourceLoader message parser.
				const count = mobile ? 1 : 2;
				for ( let i = 0; i < count; i++ ) {
					const parentText = lang === 'fr' ?
						'{{Débat|arguments-pour={{Argument pour|page=' + old + '|titre-affiché=' + old + '}}}}' :
						'{{Debate|pro-arguments={{Pro argument|page=' + old + '|displayed-title=' + old + '}}}}';
					const parent = await api( {}, {
						action: 'edit', title: 'WD browser rename parent ' + skin + ' ' + i,
						text: parentText, token, createonly: '1'
					} );
					assert.equal( parent.edit.result, 'Success' );
				}
				const page = await context.newPage();
				const errors = [];
				page.on( 'pageerror', error => errors.push( String( error ) ) );
				const url = origin + '/index.php?' + new URLSearchParams( {
					title: 'Special:MovePage', target: old, useskin: skin
				} );
				try {
					await page.goto( url );
					const editor = page.locator( '#movepage textarea[name="wpNewTitleMain"]' );
					await editor.waitFor( { state: 'visible', timeout: 30000 } );
					assert.equal( await editor.inputValue(), old );
					assert.equal( await page.locator( '#movepage [name="wpNewTitleMain"]' ).count(), 1 );
					if ( mobile ) {
						assert.ok( ( await editor.boundingBox() ).height > 36, 'Mobile title wraps' );
					}
					await editor.fill( next );
					// Corrupt the nameless validation input as a browser autofill
					// or other script might. It must not be sent in the POST.
					await page.evaluate( original => {
						const validator = document.querySelector( '#wpNewTitle input[aria-hidden], #wpNewTitle [aria-hidden="true"] input' );
						if ( validator ) {
							validator.value = original;
						}
					}, old );
					assert.deepEqual( await page.evaluate( () =>
						new FormData( document.getElementById( 'movepage' ) ).getAll( 'wpNewTitleMain' ) ), [ next ] );
					// Also exercise a change without an input event, immediately
					// before submitting through the native button or Enter key.
					const finalTitle = next + ' !';
					await editor.evaluate( ( el, value ) => { el.value = value; }, finalTitle );
					const [ posted ] = await Promise.all( [
						page.waitForRequest( request => request.method() === 'POST' &&
							request.url().startsWith( origin + '/index.php' ) ),
						page.waitForNavigation( { waitUntil: 'domcontentloaded' } ),
						mobile ? editor.press( 'Enter' ) : page.locator( '#movepage [name="wpMove"][type="submit"]' ).click()
					] );
					const values = new URLSearchParams( posted.postData() );
					assert.deepEqual( values.getAll( 'wpNewTitleMain' ), [ finalTitle ] );
					assert.ok( !values.get( 'wpNewTitle' ), 'No stale legacy title overrides the named editor' );
					const pages = ( await api( { action: 'query', titles: old + '|' + finalTitle, prop: 'info' } ) ).query.pages;
					const moved = pages.find( entry => entry.title === finalTitle );
					const redirect = pages.find( entry => entry.title === old );
					assert.equal( moved && moved.pageid, created.edit.pageid, 'Real move retains page identity' );
					assert.equal( redirect && redirect.redirect, true, 'Old title is a redirect' );

					await page.waitForFunction( () => mw.loader.getState( 'ext.wikidebates.argumentRename' ) === 'ready' );
					const boxes = page.locator( '#wk-rename-form input[name="parents[]"]' );
					const submit = page.locator( '#wk-rename-submit button' );
					const label = submit.locator( '.oo-ui-labelElement-label' );
					const singular = lang === 'fr' ? 'Mettre à jour le titre affiché' : 'Update displayed title';
					const plural = lang === 'fr' ? 'Mettre à jour les titres affichés' : 'Update displayed titles';
					const skip = page.locator( '#wk-rename-skip .oo-ui-labelElement-label' );
					const skipExpected = lang === 'fr' ?
						( count === 1 ? 'Le conserver tel quel' : 'Les conserver tels quels' ) :
						( count === 1 ? 'Keep it as is' : 'Keep them as they are' );
					assert.equal( await skip.textContent(), skipExpected );
					assert.equal( await boxes.count(), count );
					assert.equal( await label.textContent(), count === 1 ? singular : plural );
					for ( const box of await boxes.all() ) {
						await box.uncheck();
					}
					assert.ok( await submit.isDisabled() );
					assert.equal( await skip.textContent(), skipExpected );
					// The language's plural rule for zero need not match English.
					assert.ok( [ singular, plural ].includes( await label.textContent() ) );
					await boxes.first().check();
					assert.ok( await submit.isEnabled() );
					assert.equal( await label.textContent(), singular );
					assert.equal( await skip.textContent(), skipExpected );
					if ( count > 1 ) {
						await boxes.last().check();
						assert.equal( await label.textContent(), plural );
					}
					console.log( 'OK: native browser rename with exact visible POST (' + lang + ', ' + skin + ')' );
				} catch ( error ) {
					console.error( 'Browser diagnostics:', await page.title(), errors, ( await page.locator( 'body' ).innerText() ).slice( 0, 2000 ) );
					throw error;
				}
			} finally {
				await context.close();
			}
		}
	} finally {
		await browser.close();
	}
}

main().catch( error => {
	console.error( error );
	process.exitCode = 1;
});
