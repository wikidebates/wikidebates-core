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
	const link = lang === 'fr' ? 'lien' : 'link';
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
				assert.ok( results.every( item => !item.article ) );
				const names = ( await api( {
					action: 'wikidebatesbibliography', q: 'Bibliography Fixture journal', field: 'work'
				} ) ).wikidebatesbibliography.results;
				assert.deepEqual( names, [ { work: 'Bibliography Fixture journal' } ] );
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
					assert.deepEqual( await currentValues( fields( quote, 'article' ).first() ), [] );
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
					const publication = fields( reference, work ).first();
					assert.deepEqual( await currentValues( publication ), [ 'Bibliography Fixture journal' ] );
					assert.equal( await valueIn( article, 'date' ), '2001' );
					assert.equal( await valueIn( article, 'page' ), '17' );

					// Clear only the selected journal token and choose the
					// name-only suggestion in an already populated reference.
					// Other article fields must survive without confirmation.
					const selectPublication = async field => {
						const search = await searchIn( field );
						await search.fill( 'Bibliography Fixture journal' );
						const choice = page.locator( '.wk-bibliography-select2-result' );
						await choice.waitFor( { state: 'visible' } );
						assert.equal( await choice.count(), 1 );
						assert.equal( await choice.textContent(), 'Bibliography Fixture journal' );
						assert.equal( await choice.locator( '.wk-bibliography-option-details' ).count(), 0 );
						assert.equal( await page.locator( '.select2-results__option[aria-selected]' ).count(), 1,
							'The same typed value must not be duplicated as a manual choice' );
						mobile ? await choice.tap() : await choice.click();
					};
					const removeToken = async field => {
						const remove = field.locator( '..' ).locator( '.select2-selection__choice__remove' );
						await remove.scrollIntoViewIfNeeded();
						// Trace the actual gesture and native widget, rather than
						// simulate a change on the hidden select or mask a failure.
						const before = await field.evaluate( el => {
							const $ = window.jQuery;
							const widget = $( el ).data( 'select2' );
							const pf = $( el ).data( 'pfTokensInstance' );
							const target = el.parentElement.querySelector( '.select2-selection__choice__remove' );
							const trace = [];
							const values = () => Array.from( el.selectedOptions, option => option.value );
							const describe = node => node && ( node.tagName + '.' + node.className );
							const details = () => {
								const r = target.getBoundingClientRect();
								return {
									connected: target.isConnected, rect: [ r.x, r.y, r.width, r.height ],
									hit: describe( document.elementFromPoint( r.x + r.width / 2, r.y + r.height / 2 ) ),
									values: values(), filter: pf && pf.sortable && pf.sortable.option( 'filter' ),
									preventOnFilter: pf && pf.sortable && pf.sortable.option( 'preventOnFilter' ),
									open: widget.isOpen(), focus: describe( document.activeElement ),
									viewport: [ window.innerWidth, window.innerHeight ]
								};
							};
							const types = [ 'pointerdown', 'touchstart', 'mousedown', 'pointerup', 'touchend',
								'mouseup', 'click', 'pointercancel', 'touchcancel', 'focusin', 'input', 'change' ];
							const record = phase => event => {
								if ( trace.length < 80 ) {
									trace.push( { type: event.type, phase, target: describe( event.target ),
										defaultPrevented: event.defaultPrevented, connected: target.isConnected,
										filter: pf && pf.sortable && pf.sortable.option( 'filter' ),
										values: values(), trusted: event.isTrusted } );
								}
							};
							const capture = record( 'capture' );
							const bubble = record( 'widget' );
							types.forEach( type => {
								document.addEventListener( type, capture, true );
								widget.$container[ 0 ].addEventListener( type, bubble );
							} );
							$( el ).on( 'select2:unselecting.wdTrace select2:unselect.wdTrace select2:opening.wdTrace select2:close.wdTrace change.wdTrace',
								event => trace.push( { type: event.type, prevented: event.isDefaultPrevented(), values: values() } ) );
							window.wdTokenTrace = () => {
								types.forEach( type => {
									document.removeEventListener( type, capture, true );
									widget.$container[ 0 ].removeEventListener( type, bubble );
								} );
								$( el ).off( '.wdTrace' );
								return { after: details(), trace };
							};
							return details();
						} );
						try {
							mobile ? await remove.tap() : await remove.click();
							await remove.waitFor( { state: 'detached', timeout: 5000 } );
							assert.deepEqual( await currentValues( field ), [],
								'The native removal must clear the submitted token before searching again' );
						} catch ( error ) {
							console.error( 'Token removal trace:', JSON.stringify( {
								before, ...( await page.evaluate( () => window.wdTokenTrace() ) )
							} ) );
							throw error;
						}
						await page.evaluate( () => window.wdTokenTrace() );
					};
					await removeToken( publication );
					await selectPublication( publication );
					assert.deepEqual( await currentValues( publication ), [ 'Bibliography Fixture journal' ] );
					assert.deepEqual( await currentValues( article ), [ 'Bibliography Fixture article' ] );
					assert.deepEqual( await currentValues( fields( reference, authors ).first() ), [ 'Ada Test', 'Bob Test' ] );
					assert.equal( await valueIn( article, publisher ), 'Fixture Press' );
					assert.equal( await valueIn( article, 'date' ), '2001' );
					assert.equal( await valueIn( article, link ), 'https://example.test/edition-2001' );
					assert.equal( await valueIn( article, 'page' ), '17' );

					// Actual Page Forms cloning, rather than a synthetic test row.
					await page.locator( '.multipleTemplateAdder' ).first().click();
					const added = fields( quote, work ).nth( 2 );
					await selectPublication( added );
					assert.deepEqual( await currentValues( added ), [ 'Bibliography Fixture journal' ] );
					assert.deepEqual( await currentValues( fields( quote, 'article' ).nth( 2 ) ), [] );
					assert.deepEqual( await currentValues( fields( quote, authors ).nth( 2 ) ), [] );
					assert.equal( await valueIn( added, publisher ), '' );
					assert.equal( await valueIn( added, 'date' ), '' );
					assert.equal( await valueIn( added, link ), '' );
					await removeToken( added );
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
