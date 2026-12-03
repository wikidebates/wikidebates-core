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
	const quote = lang === 'fr' ? 'Citation' : 'Quote';
	const reference = lang === 'fr' ? 'Référence bibliographique' : 'Bibliographical reference';
	const work = lang === 'fr' ? 'ouvrage' : 'work';
	const authors = lang === 'fr' ? 'auteurs' : 'authors';
	const publisher = lang === 'fr' ? 'édition' : 'publisher';
	const passage = lang === 'fr' ? 'citation' : 'quote';
	try {
		for ( const skin of [ 'vector-2022', 'minerva' ] ) {
			const mobile = skin === 'minerva';
			const context = await browser.newContext( {
				viewport: mobile ? { width: 390, height: 844 } : { width: 1280, height: 900 },
				isMobile: mobile, hasTouch: mobile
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
					action: 'login', lgname: 'ArgumentHttpBrowserEditor',
					lgpassword: 'Disposable-argument-http-2026!', lgtoken: loginToken
				} );
				assert.equal( login.login.result, 'Success' );
				const results = ( await api( { action: 'wikidebatesbibliography', q: 'Bibliography Fixture work', field: 'work' } ) ).wikidebatesbibliography.results;
				assert.deepEqual( results.map( item => item.date ).sort(), [ '2001', '2002' ] );
				const page = await context.newPage();
				const errors = [];
				page.on( 'pageerror', error => errors.push( String( error ) ) );
				try {
					await page.goto( origin + '/index.php?' + new URLSearchParams( {
						title: 'Special:FormEdit/WD bibliography tokens/WD HTTP bibliography editor ' + skin,
						useskin: skin
					} ) );
					await page.waitForFunction( () => window.mw && mw.loader.getState( 'ext.wikidebates.bibliography' ) === 'ready' &&
						mw.loader.getState( 'ext.pageforms.main' ) === 'ready' );
					const fields = ( kind, key ) => page.locator(
						'#pfForm .multipleTemplateInstance select.pfTokens[name^="' + kind +
						'["][name$="][' + key + '][]"]:not(.multipleTemplateStarter *)'
					);
					const currentValues = field => field.evaluate( el => Array.from( el.selectedOptions, option => option.value ) );
					const searchIn = async field => {
						// Page Forms automatically minimizes long lists of existing instances.
						const instance = field.locator( 'xpath=ancestor::div[contains(concat(" ",normalize-space(@class)," ")," multipleTemplateInstance ")][1]' );
						const summary = instance.locator( '.fieldValuesDisplay' );
						if ( await summary.isVisible() ) {
							await summary.click();
						}
						const wrapper = field.locator( '..' );
						await wrapper.scrollIntoViewIfNeeded();
						const search = wrapper.locator( '.select2-search__field' );
						await search.waitFor( { state: 'visible', timeout: 30000 } );
						return search;
					};
					const valueIn = async ( field, key ) => {
						const name = await field.getAttribute( 'name' );
						const prefix = name.replace( /\[[^\]]+\]\[\]$/, '' );
						return page.locator( '#pfForm [name="' + prefix + '[' + key + ']"]' ).inputValue();
					};
					const selectEdition = async ( field, term, year ) => {
						const search = await searchIn( field );
						await search.fill( term );
						const choice = page.locator( '.wk-bibliography-select2-result' ).filter( { hasText: year } );
						await choice.waitFor( { state: 'visible' } );
						assert.equal( await page.locator( '.wk-bibliography-select2-result' ).count(), 2 );
						mobile ? await choice.tap() : await choice.click();
					};
					const first = fields( quote, work ).nth( 0 );
					const sibling = fields( quote, work ).nth( 1 );
					await selectEdition( first, 'Bibliography Fixture work', '2002' );
					assert.deepEqual( await currentValues( first ), [ 'Bibliography Fixture work' ] );
					assert.deepEqual( await currentValues( fields( quote, authors ).first() ), [ 'Ada Test', 'Bob Test' ] );
					assert.deepEqual( await currentValues( fields( quote, 'article' ).first() ), [ 'Bibliography Fixture article' ] );
					assert.equal( await valueIn( first, publisher ), 'Fixture Press' );
					assert.equal( await valueIn( first, 'date' ), '2002' );
					assert.equal( await valueIn( first, 'page' ), '42' );
					assert.equal( await valueIn( first, passage ), 'Keep passage' );
					assert.deepEqual( await currentValues( sibling ), [ 'Existing work' ] );
					assert.deepEqual( await currentValues( fields( quote, authors ).nth( 1 ) ), [ 'Existing author' ] );
					assert.equal( await valueIn( sibling, passage ), 'Keep sibling' );
					const article = fields( reference, 'article' ).first();
					await selectEdition( article, 'Bibliography Fixture article', '2001' );
					assert.deepEqual( await currentValues( article ), [ 'Bibliography Fixture article' ] );
					assert.deepEqual( await currentValues( fields( reference, work ).first() ), [ 'Bibliography Fixture work' ] );
					assert.equal( await valueIn( article, 'date' ), '2001' );
					assert.equal( await valueIn( article, 'page' ), '17' );
					// Actual Page Forms cloning, rather than a synthetic test row.
					await page.locator( '.multipleTemplateAdder' ).first().click();
					const added = fields( quote, work ).nth( 2 );
					const search = await searchIn( added );
					await search.fill( 'L’œuvre inédite' );
					await search.press( 'Enter' );
					assert.deepEqual( await currentValues( added ), [ "L'oeuvre inédite" ] );
					const posted = await page.evaluate( () => Array.from( new FormData( document.getElementById( 'pfForm' ) ) ) );
					assert.ok( posted.some( ( [ name, value ] ) => name.endsWith( '][' + ( lang === 'fr' ? 'ouvrage' : 'work' ) + '][]' ) &&
						value === 'Bibliography Fixture work' ) );
					assert.ok( !posted.some( ( [ , value ] ) => value.startsWith( 'wk-bibliography-' ) ) );
					assert.deepEqual( errors, [] );
					console.log( 'OK: real Page Forms bibliography tokens, editions, isolated repeated instances and manual entry (' + lang + ', ' + skin + ')' );
				} catch ( error ) {
					console.error( 'Bibliography browser diagnostics:', await page.title(), errors, ( await page.locator( 'body' ).innerText() ).slice( 0, 3000 ) );
					console.error( 'Page Forms field diagnostics:', await page.evaluate( () => Array.from( document.querySelectorAll( '#pfForm select.pfTokens, #pfForm select.pfComboBox' ), el => ( {
						name: el.name, classes: el.className, values: Array.from( el.selectedOptions, option => option.value ),
						minimized: !!el.closest( '.minimized' ), initialized: !!window.jQuery( el ).data( 'select2' )
					} ) ) ) );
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
} );
