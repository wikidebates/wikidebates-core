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
const fr = lang === 'fr';
const pro = fr ? 'Argument pour' : 'Pro argument';
const con = fr ? 'Argument contre' : 'Con argument';
const label = fr ? 'titre-affiché' : 'displayed-title';
const debate = fr ? 'Débat' : 'Debate';
const keywords = fr ? 'mots-clés' : 'keywords';
const reference = fr ? 'Référence bibliographique' : 'Bibliographical reference';
const proSection = fr ? 'Arguments pour' : 'Pro arguments';
const conSection = fr ? 'Arguments contre' : 'Con arguments';
const keywordSection = fr ? 'Mots-clés' : 'Keywords';
const refSection = fr ? 'Références' : 'References';
const summarySection = fr ? 'Résumé' : 'Summary';
const summaryField = fr ? 'résumé' : 'summary';
const changedSummary = fr ? 'Modification du résumé de l’argument' : 'Modified the argument summary';
const marker = section => '/* ' + section + ' */ ';
const replacement = ( a, b ) => fr ? 'Remplacement de « ' + a + ' » par « ' + b + ' »' : 'Replaced “' + a + '” with “' + b + '”';
const modifiedArgument = fr ? 'Modification de l’argument « WD summary A »' : 'Modified argument “WD summary A”';
const move = fr ? 'Déplacement de « WD summary Move » de la section « Arguments pour » vers la section « Arguments contre »' :
	'Moved “WD summary Move” from the “Pro arguments” section to the “Con arguments” section';
const changedReference = fr ? 'Modification de la référence « Summary book »' : 'Modified reference “Summary book”';

// Exercise the real warning parser, ResourceLoader and native login on the
// existing disposable form fixture. No production requests or mock links.
async function checkFormAuthNavigation( browser, skin ) {
	const flag = path.join( root, 'generic-form-auth-navigation' );
	const name = skin === 'minerva' ? 'WD summary form alias' : debate;
	const target = 'WD net summary debate ' + skin;
	const url = origin + '/index.php?' + new URLSearchParams( {
		title: 'Special:FormEdit', form: name, target, useskin: skin
	} );
	const createContext = async javaScriptEnabled => {
		const context = await browser.newContext( { javaScriptEnabled,
			viewport: skin === 'minerva' ? { width: 390, height: 844 } : { width: 1280, height: 900 } } );
		await context.route( '**/*', route => new URL( route.request().url() ).origin === origin ? route.continue() : route.abort() );
		return context;
	};
	const load = async page => {
		assert.equal( ( await page.goto( url ) ).status(), 200 );
		assert.equal( await page.locator( '#pfForm' ).count(), 1 );
	};
	const warningLinks = page => page.locator( '.mw-anon-edit-warning a[href]' );
	const hrefs = async page => warningLinks( page ).evaluateAll( links => links.map( link => link.getAttribute( 'href' ) ) );
	assert.ok( !fs.existsSync( flag ) );
	const context = await createContext( true );
	try {
		const page = await context.newPage();
		await load( page );
		const native = await hrefs( page );
		assert.equal( native.length, 2, 'Native warning must contain two links' );
		assert.ok( native.every( href => new URL( href, origin ).searchParams.has( 'returnto' ) ) );
		fs.writeFileSync( flag, '1', { flag: 'wx', mode: 0o600 } );
		try {
			await load( page );
			await page.waitForFunction( () => window.mw?.loader?.getState( 'ext.wikidebates.authNavigation' ) === 'ready' );
			const targets = await page.evaluate( () => mw.config.get( 'wgWikidebatesAuthNavigationTargets' ) );
			assert.ok( targets?.login && targets?.signup );
			const links = await hrefs( page );
			assert.deepEqual( links, [ targets.login.href, targets.signup.href ] );
			assert.ok( links.every( href => !new URL( href, origin ).searchParams.has( 'returnto' ) ) );
			// A browser without JS still reaches the generic native login.
			const noJs = await createContext( false );
			try {
				const fallback = await noJs.newPage();
				await load( fallback );
				assert.deepEqual( await hrefs( fallback ), links );
				await warningLinks( fallback ).first().click();
				assert.ok( !new URL( fallback.url() ).searchParams.has( 'returnto' ) );
				await fallback.locator( 'input[name="wpName"]' ).waitFor( { state: 'visible' } );
			} finally {
				await noJs.close();
			}
			const loginUrl = new URL( targets.login.path + '?' + targets.login.query, origin );
			const params = new URLSearchParams( loginUrl.searchParams.get( 'returntoquery' ) );
			assert.equal( params.get( 'form' ), name );
			assert.equal( params.get( 'target' ), target );
			const [ navigation ] = await Promise.all( [
				page.waitForRequest( request => request.isNavigationRequest() && request.frame() === page.mainFrame() ),
				warningLinks( page ).first().click()
			] );
			assert.equal( navigation.url(), loginUrl.href );
			await page.locator( 'input[name="wpName"]' ).fill( 'ArgumentHttpBrowserEditor' );
			await page.locator( 'input[name="wpPassword"]' ).fill( 'Disposable-argument-http-2026!' );
			await page.locator( 'button[name="wploginattempt"], input[name="wploginattempt"], #wpLoginAttempt' ).first().click();
			await page.waitForURL( returned => returned.searchParams.get( 'form' ) === name &&
				returned.searchParams.get( 'target' ) === target );
			await page.locator( '#pfForm' ).waitFor( { state: 'visible' } );
			assert.equal( await warningLinks( page ).count(), 0, 'Authenticated form has no anonymous warning' );
			console.log( 'PASS real form warning navigation and login return', lang, skin );
		} finally {
			fs.unlinkSync( flag );
		}
	} finally {
		await context.close();
	}
}

async function main() {
	const browser = await chromium.launch( { headless: true, args: [ '--no-sandbox' ] } );
	try {
		for ( const skin of [ 'vector-2022', 'minerva' ] ) {
			if ( process.env.WD_FORM_AUTH_BROWSER === '1' ) {
				await checkFormAuthNavigation( browser, skin );
			}
			const context = await browser.newContext( {
				viewport: skin === 'minerva' ? { width: 390, height: 844 } : { width: 1280, height: 900 },
				isMobile: skin === 'minerva', hasTouch: skin === 'minerva'
			} );
			await context.route( '**/*', route => new URL( route.request().url() ).origin === origin ? route.continue() : route.abort() );
			const api = async ( params, form ) => {
				const url = origin + '/api.php?' + new URLSearchParams( { format: 'json', formatversion: '2', ...params } );
				const response = form ? await context.request.post( url, { form } ) : await context.request.get( url );
				assert.equal( response.status(), 200 );
				const data = await response.json();
				assert.ok( !data.error, JSON.stringify( data.error ) );
				return data;
			};
			const page = await context.newPage();
			const errors = [];
			page.on( 'pageerror', error => errors.push( String( error ) ) );
			try {
				const loginToken = ( await api( { action: 'query', meta: 'tokens', type: 'login' } ) ).query.tokens.logintoken;
				const login = await api( {}, { action: 'login', lgname: 'ArgumentHttpBrowserEditor',
					lgpassword: 'Disposable-argument-http-2026!', lgtoken: loginToken } );
				assert.equal( login.login.result, 'Success' );
				const form = page.locator( '#pfForm' );
				const comment = form.locator( '[name="wpSummary"]' );
				const rows = type => form.locator( '.multipleTemplateList[data-pf-template="' + type + '"] > .multipleTemplateInstance' );
				const waitSummary = async expected => {
					try {
						await page.waitForFunction( value => document.querySelector( '#pfForm [name=wpSummary]' ).value === value, expected, { timeout: 10000 } );
					} catch ( error ) {
						throw new Error( 'Expected ' + JSON.stringify( expected ) + ', got ' + JSON.stringify( await comment.inputValue() ), { cause: error } );
					}
				};
				const open = async ( name, target, resolved = name ) => {
					await page.goto( origin + '/index.php?' + new URLSearchParams( {
						title: 'Special:FormEdit', form: name, target, useskin: skin, uselang: lang
					} ) );
					await page.waitForFunction( () => window.mw && mw.loader.getState( 'ext.pageforms.main' ) === 'ready' &&
						mw.loader.getState( 'ext.wikidebates.features.editForm' ) === 'ready' &&
						mw.pageFormsSummary && mw.pageFormsSummary.isBound( jQuery( '#pfForm' ) ), null, { timeout: 30000 } );
					assert.equal( await page.evaluate( () => mw.config.get( 'wgPageFormsNetSummaryContext' ).form ), resolved );
				};
				const values = row => row.locator( 'select[name$="[page][]"]' );
				const setTokens = async ( field, selected ) => {
					// Use the real PHP-rendered control and widget change event;
					// no mock DOM, API substitution, or manual summary refresh.
					await field.evaluate( ( el, selected ) => {
						for ( const value of selected ) {
							if ( !Array.from( el.options ).some( option => option.value === value ) ) {
								el.add( new Option( value, value ) );
							}
						}
						jQuery( el ).val( selected ).trigger( 'change' );
					}, selected );
				};
				const showRow = async row => {
					const minimized = row.locator( '.fieldValuesDisplay' ).first();
					if ( await minimized.isVisible() ) {
						await minimized.click();
					}
				};
				const save = async ( target, expected ) => {
					await waitSummary( expected );
					await Promise.all( [
						page.waitForNavigation( { waitUntil: 'domcontentloaded', timeout: 30000 } ),
						form.locator( '[name=wpSave]' ).click()
					] );
					const revision = ( await api( { action: 'query', titles: target, prop: 'revisions',
						rvprop: 'comment|content', rvslots: 'main' } ) ).query.pages[0].revisions[0];
					assert.equal( revision.comment, expected, 'Exact comment persisted' );
					return revision.slots.main.content;
				};

				const target = 'WD net summary debate ' + skin;
				await open( skin === 'minerva' ? 'WD summary form alias' : debate, target, debate );
				assert.equal( await rows( pro ).count(), 4 );
				assert.equal( await rows( con ).count(), 1 );
				// A missing label uses the literal redirect name, while any stored
				// label (including a redundant direct label) remains explicit.
				await page.waitForFunction( ( { pro, label } ) => {
					const fields = Array.from( document.querySelectorAll( '.multipleTemplateList[data-pf-template="' + pro + '"] > .multipleTemplateInstance [name$="[' + label + ']"]' ) );
					return fields.length === 4 && fields[0].getAttribute( 'data-pf-summary-derived' ) === 'WD summary A' &&
						fields[0].value === 'WD summary A' && fields[1].value === 'WD summary B' &&
						!fields[1].hasAttribute( 'data-pf-summary-derived' ) &&
						fields[2].value === 'WD summary alias' && !fields[2].hasAttribute( 'data-pf-summary-derived' );
				}, { pro, label }, { timeout: 30000 } );
				await waitSummary( '' );
				const first = rows( pro ).first();
				await showRow( first );
				await setTokens( values( first ), [ 'WD summary Replacement' ] );
				await waitSummary( marker( proSection ) + replacement( 'WD summary A', 'WD summary Replacement' ) );
				await setTokens( values( first ), [ 'WD summary Intermediate' ] );
				await waitSummary( marker( proSection ) + replacement( 'WD summary A', 'WD summary Intermediate' ) );
				await setTokens( values( first ), [ 'WD summary A' ] );
				await waitSummary( '' );
				const displayed = first.locator( '[name$="[' + label + ']"]' );
				await displayed.fill( 'Contextual title' );
				await waitSummary( marker( proSection ) + modifiedArgument );
				await displayed.fill( '' );
				await displayed.blur();
				await waitSummary( '' );
				await setTokens( values( first ), [ 'WD summary Replacement' ] );
				await waitSummary( marker( proSection ) + replacement( 'WD summary A', 'WD summary Replacement' ) );
				await rows( pro ).last().locator( ':scope > .pf-instance-actions > .removeButton' ).click();
				await rows( con ).first().locator( ':scope > .pf-instance-actions > .addAboveButton' ).click();
				await setTokens( values( rows( con ).first() ), [ 'WD summary Move' ] );
				await waitSummary( marker( proSection ) + replacement( 'WD summary A', 'WD summary Replacement' ) + ' + ' + conSection + ': ' + move );
				const keyword = form.locator( 'select[name="' + debate + '[' + keywords + '][]"]' );
				await setTokens( keyword, [ 'WD keyword Alpha', 'WD keyword Gamma' ] );
				const expected = marker( keywordSection ) + replacement( 'WD keyword Beta', 'WD keyword Gamma' ) + ' + ' +
					proSection + ': ' + replacement( 'WD summary A', 'WD summary Replacement' ) + ' + ' + conSection + ': ' + move;
				await waitSummary( expected );
				await comment.fill( expected + ' + Manual note' );
				const source = await save( target, expected + ' + Manual note' );
				assert.match( source, /page\s*=\s*WD summary Replacement/ );
				assert.match( source, /page\s*=\s*WD summary Move/ );
				assert.match( source, new RegExp( label + '\\s*=\\s*WD summary alias' ), 'Explicit alias preserved' );
				assert.doesNotMatch( source, new RegExp( label + '\\s*=\\s*WD summary B(?:\\s*\\||\\s*\\})' ), 'Redundant direct title normalized by the real server' );

				const argumentTarget = 'WD net summary argument ' + skin;
				await open( summarySection, argumentTarget );
				await waitSummary( marker( summarySection ) );
				const argumentSummary = form.locator( 'textarea[name="Argument[' + summaryField + ']"]' );
				await argumentSummary.fill( '' );
				await waitSummary( marker( summarySection ) + changedSummary );
				await argumentSummary.fill( 'Original argument summary' );
				await waitSummary( marker( summarySection ) );
				await argumentSummary.fill( 'Updated argument summary' );
				const argumentSource = await save( argumentTarget, marker( summarySection ) + changedSummary );
				assert.ok( argumentSource.includes( 'Updated argument summary' ) );

				const refTarget = 'WD net summary reference ' + skin;
				await open( refSection, refTarget );
				await waitSummary( marker( refSection ) );
				const ref = rows( reference ).first();
				await showRow( ref );
				const date = ref.locator( '[name$="[date]"]' );
				await date.fill( '2002' );
				await waitSummary( marker( refSection ) + changedReference );
				await date.fill( '2001' );
				await waitSummary( marker( refSection ) );
				await date.fill( '2003' );
				const refSource = await save( refTarget, marker( refSection ) + changedReference );
				assert.match( refSource, /date\s*=\s*2003/ );
				assert.ok( refSource.includes( 'Keep this argument' ) );
				assert.deepEqual( errors, [] );
				console.log( JSON.stringify( { language: lang, skin, summary_publication: 'pass',
					resolved_form_alias: skin === 'minerva', automatic_titles: 'pass', custom_labels: 'pass',
					cross_role_move: 'pass', category_keywords: 'pass', argument_summary_change: 'pass', reference_change: 'pass', manual_comment: 'pass' } ) );
			} catch ( error ) {
				console.error( 'Net summary browser diagnostics:', lang, skin, errors, await page.title(),
					( await page.locator( 'body' ).innerText() ).slice( 0, 2500 ) );
				throw error;
			} finally {
				await context.close();
			}
		}
	} finally {
		await browser.close();
	}
}
main().catch( error => { console.error( error ); process.exitCode = 1; } );
