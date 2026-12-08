const assert = require( 'node:assert/strict' );
const test = require( 'node:test' );
const path = require( 'node:path' );
const http = require( 'node:http' );
const { chromium } = require( 'playwright-core' );
const { resourceModuleFiles, parseModuleFiles } = require( '../resourceModuleFiles.cjs' );

const root = path.resolve( __dirname, '../..' );
const longTitle = 'Un argument avec un titre particulièrement long qui doit rester lisible sur plusieurs lignes pendant la lecture et défiler naturellement avec son contenu sur mobile';

async function fixture( t, skin = 'minerva', prepared = false, localOrigin = false ) {
	const browser = await chromium.launch( {
		executablePath: process.env.CHROMIUM_PATH || '/usr/bin/chromium',
		headless: true, args: [ '--no-sandbox' ]
	} );
	const page = await browser.newPage( { viewport: { width: 390, height: 700 }, isMobile: true, hasTouch: true } );
	const errors = [];
	page.on( 'pageerror', ( error ) => errors.push( error.message ) );
	t.after( async () => { await browser.close(); assert.deepEqual( errors, [] ); } );
	if ( localOrigin ) {
		const server = http.createServer( ( request, response ) => {
			response.writeHead( 200, { 'Content-Type': 'text/html' } );
			response.end( '<!doctype html><body></body>' );
		} );
		await new Promise( ( resolve ) => server.listen( 0, '127.0.0.1', resolve ) );
		t.after( () => new Promise( ( resolve ) => { server.closeAllConnections(); server.close( resolve ); } ) );
		await page.goto( 'http://127.0.0.1:' + server.address().port + '/wiki/Debate' );
	}
	await page.setContent( '<!doctype html><html><head><meta name="viewport" content="width=device-width,initial-scale=1"></head><body class="skin-' + skin + ' action-view"><div id="bodyContent"></div></body></html>' );
	await page.addStyleTag( { content: 'html,body { margin:0; font:16px Arial,sans-serif; } :root { --wd-arg-icon-size:20px; --background-color-base:#fff; --background-color-neutral-subtle:#fff; }' } );
	for ( const file of [ 'base.css', skin === 'minerva' ? 'minerva.css' : 'vector-2022.css' ] ) {
		await page.addStyleTag( { path: path.join( root, 'modules/reading', file ) } );
	}
	await page.addScriptTag( { path: require.resolve( 'jquery' ) } );
	await page.evaluate( ( { skin, prepared } ) => {
		const hooks = new Map();
		window.mw = {
			config: { get: ( key ) => ( { skin, wgUserLanguage: 'fr', wgNamespaceNumber: 0, wgWikidebatesReadingFragments: prepared } )[ key ] },
			util: { getUrl: ( title ) => '/wiki/' + encodeURIComponent( title ) },
			hook: ( key ) => {
				if ( !hooks.has( key ) ) {
					const callbacks = [];
					hooks.set( key, { add: ( fn ) => callbacks.push( fn ), fire: ( ...args ) => callbacks.forEach( ( fn ) => fn( ...args ) ) } );
				}
				return hooks.get( key );
			},
			Api: function () {
				this.get = ( params ) => {
					window.lastReadingAction = params.action;
					const reply = jQuery.Deferred();
					if ( window.deferRead ) window.pendingRead = reply;
					else reply.resolve( prepared ? { wikidebatesreading: { html: Wikidebates.wkReadingExtractFragment( window.argumentHTML ) } } :
						{ parse: { text: window.argumentHTML } } );
					return reply.promise();
				};
			}
		};
	}, { skin, prepared } );
	for ( const file of [ 'modules/common/core.js', ...parseModuleFiles(),
		...resourceModuleFiles( 'ext.wikidebates.reading.core' ),
		...resourceModuleFiles( 'ext.wikidebates.reading.ui.' + ( skin === 'minerva' ? 'minerva' : 'vector' ) ) ] ) {
		await page.addScriptTag( { path: path.join( root, file ) } );
	}
	let id = 0;
	async function beginOpen( title = longTitle, height = 1800 ) {
		await page.evaluate( ( { title, height, id } ) => {
			window.argumentHTML = '<h2 id="Summary">Résumé</h2><div id="body-probe" style="height:' + height + 'px"><span id="body-line">Contenu de l’argument</span></div><h2 id="Parent_debates">Débats parents</h2>';
			Wikidebates.wkOpenReadingModeFromPageTitle( 'Argument ' + id, [ { page: 'Argument ' + id, title, type: 'pour' } ], { history: false } );
		}, { title, height, id: ++id } );
	}
	async function open( title = longTitle, height = 1800 ) {
		await beginOpen( title, height );
		await page.waitForSelector( skin === 'minerva' ? '.wk-reading-full-title' : '.wk-reading-h1' );
		await settle();
	}
	async function settle() {
		await page.evaluate( () => new Promise( ( resolve ) => requestAnimationFrame( () => requestAnimationFrame( resolve ) ) ) );
	}
	async function metrics() {
		return page.evaluate( () => {
			const header = document.querySelector( '.wk-reading-h1' );
			const title = document.querySelector( '.wk-reading-full-title' );
			const compact = header.querySelector( '.wk-reading-h1__title' );
			const content = document.getElementById( 'wk-reading-content' );
			return {
				headerHeight: header.getBoundingClientRect().height,
				titleHeight: title.getBoundingClientRect().height,
				contentTop: content.getBoundingClientRect().top, contentHeight: content.clientHeight,
				exit: title.getBoundingClientRect().bottom - content.getBoundingClientRect().top + content.scrollTop,
				scroll: content.scrollTop, range: content.scrollHeight - content.clientHeight,
				bodyTop: document.getElementById( 'body-line' ).getBoundingClientRect().top,
				opacity: parseFloat( getComputedStyle( compact ).opacity )
			};
		} );
	}
	async function scroll( offset ) {
		await page.evaluate( ( offset ) => { document.getElementById( 'wk-reading-content' ).scrollTop = offset; }, offset );
		await settle();
		return metrics();
	}
	return { page, beginOpen, open, settle, metrics, scroll };
}

test( 'prepared server fragments preserve mobile content, title and scrolling', async ( t ) => {
	const { page, open, scroll, metrics } = await fixture( t, 'minerva', true );
	await open();
	assert.equal( await page.evaluate( () => window.lastReadingAction ), 'wikidebatesreading' );
	assert.equal( await page.textContent( '#body-line' ), 'Contenu de l’argument' );
	assert.equal( await page.textContent( '.wk-reading-full-title' ), longTitle );
	const before = await metrics();
	await scroll( 300 );
	const after = await metrics();
	assert.ok( after.scroll > before.scroll );
	assert.equal( after.headerHeight, before.headerHeight );
	assert.equal( await page.locator( '#wk-reading-content #Parent_debates' ).count(), 0 );
} );

function assertStableFlow( before, after ) {
	assert.equal( after.headerHeight, before.headerHeight, 'the toolbar never changes height' );
	assert.equal( after.titleHeight, before.titleHeight, 'the complete title never changes height while scrolling' );
	assert.equal( after.contentTop, before.contentTop, 'the reading viewport never moves' );
	assert.equal( after.range, before.range, 'fading never changes the scroll range' );
	assert.ok( Math.abs( after.bodyTop - before.bodyTop + after.scroll - before.scroll ) < 0.25,
		'the reading text moves only by the distance actually scrolled' );
}

test( 'the toolbar overlays the content from opening without reserving an empty strip', async ( t ) => {
	const { page, beginOpen, settle, metrics } = await fixture( t );
	await page.evaluate( () => { window.deferRead = true; } );
	await beginOpen();
	await page.waitForSelector( '.wk-reading-h1' );
	const loading = await page.evaluate( () => ( {
		height: document.querySelector( '.wk-reading-h1' ).getBoundingClientRect().height,
		top: document.getElementById( 'wk-reading-content' ).getBoundingClientRect().top,
		close: !!document.getElementById( 'wk-reading-close' )
	} ) );
	assert.ok( loading.height > 0 && loading.close );
	assert.equal( loading.top, 0, 'the viewport starts at the top, underneath the overlay' );
	await page.evaluate( () => pendingRead.resolve( { parse: { text: argumentHTML } } ) );
	await page.waitForSelector( '.wk-reading-full-title' );
	await settle();
	assert.equal( ( await metrics() ).headerHeight, loading.height );
	assert.equal( ( await metrics() ).contentTop, loading.top );
} );

test( 'the toolbar background and border fade with the compact title; content remains touchable underneath', async ( t ) => {
	const { page, open, metrics, scroll } = await fixture( t );
	await open();
	const initial = await metrics();
	for ( const offset of [ 0, initial.exit + 16, initial.exit + 32, 0 ] ) {
		const state = await scroll( offset );
		assertStableFlow( initial, state );
		const chrome = await page.evaluate( () => {
			const bar = document.querySelector( '.wk-reading-h1' );
			const content = document.getElementById( 'wk-reading-content' );
			const style = getComputedStyle( bar, '::before' );
			return {
				opacity: parseFloat( style.opacity ),
				border: getComputedStyle( bar ).borderBottomWidth,
				contentReceivesTouch: content.contains( document.elementFromPoint( 195, 28 ) )
			};
		} );
		assert.equal( chrome.opacity, state.opacity );
		assert.equal( chrome.border, '0px', 'no permanent separator above the full heading' );
		assert.equal( chrome.contentReceivesTouch, true, 'the decorative overlay does not intercept scrolling' );
	}
} );

test( 'buttons stay centered and the larger reading title aligns with the compact title', async ( t ) => {
	const { page, open, settle } = await fixture( t );
	await open( 'Titre court' );
	// Reproduce the reported 24.3px heading with an 18px parent, even when
	// a wiki-wide heading rule is loaded after the extension stylesheet.
	await page.addStyleTag( { content: '#wk-reading-mode h1 { font-size: 135% !important; }' } );
	for ( const width of [ 320, 390 ] ) {
		await page.setViewportSize( { width, height: 700 } );
		for ( const fontSize of [ 18, 16, 20, 24 ] ) {
			await page.evaluate( ( size ) => { document.body.style.fontSize = size + 'px'; }, fontSize );
			await settle();
			const boxes = await page.evaluate( () => {
				const rect = ( selector ) => document.querySelector( selector ).getBoundingClientRect().toJSON();
				const text = ( selector ) => {
					const element = document.querySelector( selector );
					const style = getComputedStyle( element );
					const range = document.createRange();
					range.setStart( element.firstChild, 0 );
					range.setEnd( element.firstChild, 1 );
					return {
						font: [ style.fontFamily, style.fontWeight, style.letterSpacing ],
						fontSize: parseFloat( style.fontSize ),
						lineHeight: parseFloat( style.lineHeight ),
						lineCenter: element.getBoundingClientRect().top + parseFloat( style.paddingTop ) + parseFloat( style.lineHeight ) / 2,
						firstLetter: range.getBoundingClientRect().toJSON()
					};
				};
				return {
					bar: rect( '.wk-reading-h1' ), close: rect( '#wk-reading-close' ),
					menu: rect( '.wk-h1-more > .wk-icon-more' ),
					title: rect( '.wk-reading-full-title' ),
					fullText: text( '.wk-reading-full-title' ), compactText: text( '.wk-reading-h1__title' ),
					closeIcon: rect( '#wk-reading-close svg' ), menuIcon: rect( '.wk-icon-more svg' )
				};
			} );
			const center = boxes.bar.top + boxes.bar.height / 2;
			for ( const button of [ boxes.close, boxes.menu ] ) {
				assert.equal( button.width, 44 );
				assert.equal( button.height, 44 );
				assert.equal( button.top + button.height / 2, center );
			}
			for ( const icon of [ boxes.closeIcon, boxes.menuIcon ] ) {
				assert.ok( Math.abs( icon.top + icon.height / 2 - center ) < 0.25 );
			}
			assert.equal( boxes.close.left, 4 );
			assert.equal( boxes.menu.right, width - 4 );
			assert.ok( boxes.title.left >= boxes.close.right && boxes.title.right <= boxes.menu.left );
			assert.equal( boxes.title.top, boxes.bar.top, 'the full heading starts alongside the buttons' );
			assert.deepEqual( boxes.fullText.font, boxes.compactText.font, 'both titles retain the same font family, weight and spacing' );
			assert.equal( boxes.compactText.fontSize, fontSize, 'the compact title keeps the normal text size' );
			assert.ok( Math.abs( boxes.fullText.fontSize - fontSize * 1.15 ) < 0.001, 'the reading title is moderately larger, including 20.7px for 18px text' );
			assert.ok( Math.abs( boxes.fullText.lineHeight - boxes.fullText.fontSize * 1.25 ) < 0.001 );
			assert.equal( boxes.fullText.firstLetter.left, boxes.compactText.firstLetter.left, 'both titles start at the same horizontal position' );
			assert.ok( Math.abs( boxes.fullText.lineCenter - boxes.compactText.lineCenter ) < 0.02, 'the first line stays centered with the toolbar despite its larger font' );
		}
	}
} );

test( 'the full heading scrolls naturally; only the short title fades after it disappears', async ( t ) => {
	const { page, open, metrics, scroll } = await fixture( t );
	await open( longTitle, 5000 );
	const initial = await metrics();
	assert.equal( initial.opacity, 0 );
	assert.ok( initial.titleHeight > 50 );
	assert.equal( await page.evaluate( () => document.getElementById( 'wk-reading-content' ).firstElementChild.matches( 'h1.wk-reading-full-title' ) ), true );
	const offsets = [ 0, 1, 2, 8, 40, initial.exit - 1, initial.exit, initial.exit + 1,
		initial.exit + 8, initial.exit + 16, initial.exit + 24, initial.exit + 32, initial.exit + 80 ];
	let previous = initial;
	for ( const offset of offsets.concat( offsets.slice().reverse() ) ) {
		const state = await scroll( offset );
		assertStableFlow( previous, state );
		assert.ok( Math.abs( state.opacity - Math.max( 0, Math.min( 1, ( state.scroll - initial.exit ) / 32 ) ) ) < 0.001 );
		previous = state;
	}
	await scroll( initial.exit + 16 );
	const writes = await page.evaluate( async () => {
		let count = 0;
		const observer = new MutationObserver( ( records ) => { count += records.length; } );
		observer.observe( document.querySelector( '.wk-reading-h1' ), { attributes: true } );
		for ( let i = 0; i < 8; i++ ) await new Promise( requestAnimationFrame );
		observer.disconnect();
		return count;
	} );
	assert.equal( writes, 0, 'no animation or layout writes continue after scrolling stops' );
} );

test( 'slow movement and repeated direction reversals add no displacement to the reading text', async ( t ) => {
	const { open, metrics, scroll } = await fixture( t );
	await open();
	const initial = await metrics();
	for ( const start of [ 0, initial.exit - 4, initial.exit + 12, initial.exit + 28 ] ) {
		let previous = await scroll( start );
		for ( const step of [ 1, 2, 3, 4, 3, 2, 1, 0, 1, 0 ] ) {
			const state = await scroll( start + step );
			assertStableFlow( previous, state );
			previous = state;
		}
	}
} );

test( 'short pages remain stable at the bottom, including a partially faded compact title', async ( t ) => {
	const { page, open, metrics, scroll, settle } = await fixture( t );
	for ( const fadeAtBottom of [ false, true ] ) {
		await open();
		const start = await metrics();
		await page.evaluate( ( range ) => {
			const content = document.getElementById( 'wk-reading-content' );
			const probe = document.getElementById( 'body-probe' );
			const gap = probe.getBoundingClientRect().top - content.getBoundingClientRect().top;
			probe.style.height = ( content.clientHeight - gap - parseFloat( getComputedStyle( content ).paddingBottom ) + range ) + 'px';
		}, fadeAtBottom ? start.exit + 16 : 60 );
		await settle();
		const initial = await metrics();
		let previous = initial;
		for ( const offset of [ 1, 8, 16, 24, 32, 10000 ] ) {
			const state = await scroll( offset );
			assertStableFlow( previous, state );
			previous = state;
		}
		if ( fadeAtBottom ) assert.ok( previous.opacity > 0 && previous.opacity < 1 );
		else assert.equal( previous.opacity, 0 );
		for ( let i = 0; i < 8; i++ ) {
			await settle();
			assert.deepEqual( await metrics(), previous );
		}
		assert.equal( ( await scroll( 0 ) ).opacity, 0 );
	}
} );

test( 'short and non-scrolling arguments leave the toolbar in place and the full title readable', async ( t ) => {
	const { open, metrics, scroll } = await fixture( t );
	await open( longTitle, 10 );
	const initial = await metrics();
	assert.equal( initial.range, 0 );
	assert.deepEqual( await scroll( 80 ), initial );
	await open( 'Titre court' );
	const single = await metrics();
	assertStableFlow( single, await scroll( 80 ) );
	assert.equal( ( await scroll( single.exit + 32 ) ).opacity, 1 );
} );

test( 'very long titles wrap without clipping and can be read completely by native scrolling', async ( t ) => {
	const { page, open, metrics, scroll } = await fixture( t );
	const title = longTitle.repeat( 8 ) + ' MotSansEspaces'.repeat( 20 ).replaceAll( ' ', '' );
	await open( title, 1800 );
	const initial = await metrics();
	assert.ok( initial.titleHeight > initial.contentHeight );
	assert.equal( await page.textContent( 'h1.wk-reading-full-title' ), title );
	assert.equal( await page.evaluate( () => {
		const h = document.querySelector( '.wk-reading-full-title' );
		return h.scrollWidth <= h.clientWidth && h.scrollHeight <= h.clientHeight;
	} ), true );
	// Native scrolling may round a fractional heading height to a whole pixel.
	const state = await scroll( Math.floor( initial.exit ) );
	assertStableFlow( initial, state );
	assert.equal( state.opacity, 0 );
	assert.equal( ( await scroll( Math.ceil( initial.exit ) + 32 ) ).opacity, 1 );
	assert.equal( await page.getAttribute( '.wk-reading-h1__title', 'aria-hidden' ), 'true' );
} );

test( 'resize, argument replacement and reopening preserve the fixed toolbar and release observers', async ( t ) => {
	const { page, open, metrics, scroll, settle } = await fixture( t );
	await open();
	const initial = await metrics();
	await scroll( initial.exit + 32 );
	await page.evaluate( () => { window.originalToolbar = document.querySelector( '.wk-reading-h1' ); } );
	for ( const viewport of [ { width: 600, height: 390 }, { width: 320, height: 700 } ] ) {
		await page.setViewportSize( viewport );
		await settle();
		assert.equal( ( await metrics() ).headerHeight, initial.headerHeight );
		assert.equal( ( await scroll( 0 ) ).opacity, 0 );
	}
	await open( 'Un autre titre court' );
	assert.equal( await page.evaluate( () => window.originalToolbar === document.querySelector( '.wk-reading-h1' ) ), true );
	assert.equal( await page.textContent( '.wk-reading-full-title' ), 'Un autre titre court' );
	assert.equal( ( await metrics() ).opacity, 0 );
	assert.equal( ( await metrics() ).scroll, 0 );
	assert.equal( await page.evaluate( () => {
		const content = document.getElementById( 'wk-reading-content' );
		Wikidebates.wkCloseReadingMode();
		return content._wkTitleFade === undefined;
	} ), true );
	await open();
	assert.equal( ( await metrics() ).opacity, 0 );
} );

test( 'toolbar actions, copy, contents sheet and close still work after the title fades', async ( t ) => {
	const { page, open, metrics, scroll } = await fixture( t );
	await page.evaluate( () => {
		Object.defineProperty( navigator, 'clipboard', { configurable: true,
			value: { writeText: ( text ) => { window.copied = text; return Promise.resolve(); } } } );
	} );
	await open();
	// This toolbar-only fixture supplies artificial links after navigation. Real
	// navigation now derives them from the current chain occurrence.
	await page.evaluate( () => {
		Wikidebates.WK_READING.state.h1Links = {
			editHref: 'https://example.test/edit-title', detailHref: 'https://example.test/argument'
		};
		Wikidebates.minervaReading.header.updateActions( { panel: document.getElementById( 'wk-reading-panel' ) } );
	} );
	await scroll( ( await metrics() ).exit + 32 );
	const before = await metrics();
	await page.click( '.wk-h1-more > .wk-icon-more' );
	assert.equal( await page.getAttribute( '.wk-h1-more > .wk-icon-more', 'aria-expanded' ), 'true' );
	assert.equal( await page.getAttribute( '.wk-h1-menu__detail', 'href' ), 'https://example.test/argument' );
	assert.equal( await page.getAttribute( '.wk-h1-menu__edit', 'href' ), 'https://example.test/edit-title' );
	await page.click( '.wk-h1-menu__copy' );
	assert.equal( await page.evaluate( () => window.copied ), 'https://example.test/argument' );
	assert.equal( await page.getAttribute( '.wk-h1-more > .wk-icon-more', 'aria-expanded' ), 'false' );
	assertStableFlow( before, await metrics() );
	await page.click( '#wk-reading-navbtn' );
	assert.equal( await page.evaluate( () => document.getElementById( 'wk-reading-mode' ).classList.contains( 'is-sheet-open' ) ), true );
	await page.click( '#wk-reading-overlay', { position: { x: 10, y: 10 } } );
	assert.equal( await page.evaluate( () => document.getElementById( 'wk-reading-mode' ).classList.contains( 'is-sheet-open' ) ), false );
	assertStableFlow( before, await metrics() );
	await page.click( '#wk-reading-close' );
	assert.equal( await page.locator( '#wk-reading-mode' ).count(), 0 );
} );

test( 'Vector keeps its existing header outside the argument content', async ( t ) => {
	const { page, open } = await fixture( t, 'vector-2022' );
	await open();
	assert.equal( await page.textContent( '.wk-reading-h1__title' ), longTitle );
	assert.equal( await page.locator( '.wk-reading-full-title' ).count(), 0 );
	assert.equal( await page.evaluate( () => document.getElementById( 'wk-reading-content' ).contains( document.querySelector( '.wk-reading-h1' ) ) ), false );
} );

async function gestureFixture( t ) {
	const env = await fixture( t );
	await env.page.evaluate( () => {
		Wikidebates.WK_READING.state.siblingsByDepth[ 1 ] = [
			{ page: 'Previous', title: 'Previous' },
			{ page: 'Argument 1', title: 'Current' },
			{ page: 'Next', title: 'Next' }
		];
	} );
	await env.open();
	async function touch( type, x = 195, y = 300, scrollTop ) {
		return env.page.evaluate( ( { type, x, y, scrollTop } ) => {
			const content = document.getElementById( 'wk-reading-content' );
			if ( scrollTop !== undefined ) content.scrollTop = scrollTop;
			const touches = /touchend|touchcancel/.test( type ) ? [] : [
				new Touch( { identifier: 1, target: content, clientX: x, clientY: y } )
			];
			const event = new TouchEvent( type, { bubbles: true, cancelable: true, touches } );
			content.dispatchEvent( event );
			const transform = new DOMMatrix( content.style.transform );
			const peek = document.querySelector( '.wk-reading-peek' );
			return {
				prevented: event.defaultPrevented,
				offsetX: transform.m41, offsetY: transform.m42,
				peek: !!peek && getComputedStyle( peek ).display !== 'none',
				page: Wikidebates.WK_READING.state._wkCurrentPage,
				sheet: document.getElementById( 'wk-reading-mode' ).classList.contains( 'is-sheet-open' )
			};
		}, { type, x, y, scrollTop } );
	}
	return { ...env, touch };
}

test( 'vertical scrolling cannot turn into sibling navigation before release', async ( t ) => {
	const { touch, scroll, metrics } = await gestureFixture( t );
	const { range } = await metrics();
	for ( const [ offset, dy ] of [ [ 200, -30 ], [ 200, 30 ], [ 0, -30 ], [ range, 30 ] ] ) {
		for ( const x of [ 75, 315 ] ) {
			await scroll( offset );
			await touch( 'touchstart' );
			const vertical = await touch( 'touchmove', 195, 300 + dy );
			assert.equal( vertical.prevented, false, 'ordinary scrolling stays with the browser' );
			const lateral = await touch( 'touchmove', x, 300 + dy );
			assert.equal( lateral.offsetX, 0, 'no horizontal preview after vertical scrolling' );
			assert.equal( lateral.offsetY, 0 );
			assert.equal( ( await touch( 'touchend' ) ).page, 'Argument 1' );
		}
	}
} );

test( 'tiny native scroll during title fading locks out sideways previews before and after scroll events', async ( t ) => {
	const { touch, scroll, settle, metrics } = await gestureFixture( t );
	for ( const waitForScroll of [ false, true ] ) {
		for ( const dy of [ -6, 6 ] ) {
			for ( const x of [ 75, 315 ] ) {
				const offset = Math.ceil( ( await metrics() ).exit + 16 );
				await scroll( offset );
				const before = await metrics();
				await touch( 'touchstart' );
				await touch( 'touchmove', 195, 300 + dy, offset - dy );
				if ( waitForScroll ) {
					await settle();
					assert.notEqual( ( await metrics() ).opacity, before.opacity, 'the compact title is fading during this gesture' );
					assertStableFlow( before, await metrics() );
				}
				const lateral = await touch( 'touchmove', x, 300 + dy );
				assert.equal( lateral.offsetX, 0, 'native scrolling must take priority even below the 12px gesture threshold' );
				assert.equal( lateral.peek, false, 'no sibling preview during title fading' );
				assert.equal( ( await touch( 'touchend' ) ).page, 'Argument 1' );
			}
		}
	}
} );

test( 'a delayed native scroll cancels an already prepared sideways preview until release', async ( t ) => {
	const { touch, scroll, settle } = await gestureFixture( t );
	await scroll( 120 );
	await touch( 'touchstart' );
	assert.equal( ( await touch( 'touchmove', 175, 300 ) ).peek, true );
	await scroll( 126 );
	const state = await touch( 'touchmove', 75, 306 );
	assert.equal( state.offsetX, 0 );
	assert.equal( state.peek, false );
	assert.equal( ( await touch( 'touchend' ) ).page, 'Argument 1' );
	await settle();
	await touch( 'touchstart' );
	assert.equal( ( await touch( 'touchmove', 75, 300 ) ).peek, true );
	assert.equal( ( await touch( 'touchend' ) ).page, 'Next' );
} );

test( 'a fresh sibling preview includes the complete incoming heading and matches the committed layout', async ( t ) => {
	const { page, touch, scroll, settle, metrics } = await gestureFixture( t );
	await scroll( 0 );
	await touch( 'touchstart' );
	assert.equal( ( await touch( 'touchmove', 75, 300 ) ).peek, true );
	const preview = await page.evaluate( () => {
		const layer = document.querySelector( '.wk-reading-peek' );
		return {
			title: layer.querySelector( '.wk-reading-full-title' ).textContent,
			line: layer.querySelector( '#body-line' ).getBoundingClientRect().top,
			decorative: layer.getAttribute( 'aria-hidden' )
		};
	} );
	assert.equal( preview.title, 'Next' );
	assert.equal( preview.decorative, 'true' );
	assert.equal( ( await touch( 'touchend' ) ).page, 'Next' );
	await settle();
	assert.equal( await page.textContent( '#wk-reading-content .wk-reading-full-title' ), 'Next' );
	assert.ok( Math.abs( ( await metrics() ).bodyTop - preview.line ) < 0.25,
		'committing a preview does not introduce a different heading layout' );
} );

test( 'browser-driven touch scrolling and reversal fade the title without displacing text or previewing siblings', async ( t ) => {
	const { page, scroll, settle, metrics } = await gestureFixture( t );
	await scroll( ( await metrics() ).exit - 12 );
	const before = await metrics();
	await page.evaluate( () => {
		window.touchSamples = [];
		window.touchPreviews = 0;
		window.trustedTouchMoves = 0;
		window.touchSampling = true;
		document.getElementById( 'wk-reading-content' ).addEventListener( 'touchmove', ( event ) => {
			if ( event.isTrusted ) window.trustedTouchMoves++;
			const peek = document.querySelector( '.wk-reading-peek' );
			if ( peek && getComputedStyle( peek ).display !== 'none' ) window.touchPreviews++;
		} );
		function sample() {
			const content = document.getElementById( 'wk-reading-content' );
			const peek = document.querySelector( '.wk-reading-peek' );
			if ( peek && getComputedStyle( peek ).display !== 'none' ) window.touchPreviews++;
			window.touchSamples.push( {
				scroll: content.scrollTop,
				bodyTop: document.getElementById( 'body-line' ).getBoundingClientRect().top,
				headerHeight: document.querySelector( '.wk-reading-h1' ).getBoundingClientRect().height,
				opacity: parseFloat( getComputedStyle( document.querySelector( '.wk-reading-h1__title' ) ).opacity )
			} );
			if ( window.touchSampling ) requestAnimationFrame( sample );
		}
		sample();
	} );
	const session = await page.context().newCDPSession( page );
	await session.send( 'Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [ { x: 195, y: 500 } ] } );
	// Native touch input: Chromium, not the test, changes scrollTop. Cross the
	// fade boundary slowly, reverse, then move sharply sideways without release.
	for ( const [ x, y ] of [ [ 195, 480 ], [ 195, 470 ], [ 195, 460 ], [ 195, 450 ],
		[ 195, 440 ], [ 195, 430 ], [ 195, 440 ], [ 195, 450 ], [ 195, 460 ], [ 75, 460 ] ] ) {
		await session.send( 'Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [ { x, y } ] } );
		await settle();
	}
	const after = await metrics();
	assert.ok( after.scroll > before.scroll, 'Chromium scrolls natively with the finger held down' );
	assertStableFlow( before, after );
	await session.send( 'Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] } );
	const result = await page.evaluate( () => {
		window.touchSampling = false;
		return { samples: window.touchSamples, previews: window.touchPreviews, trustedMoves: window.trustedTouchMoves,
			page: Wikidebates.WK_READING.state._wkCurrentPage };
	} );
	assert.equal( result.previews, 0 );
	assert.equal( result.page, 'Argument 1' );
	assert.ok( result.trustedMoves > 0, 'Chromium dispatches trusted touch input, not synthetic DOM events' );
	assert.ok( result.samples.some( ( sample ) => sample.opacity > 0 && sample.opacity < 1 ), 'the actual touch crosses the fade' );
	assert.ok( result.samples.some( ( sample, i, all ) => i && sample.scroll < all[ i - 1 ].scroll ), 'native scroll reverses while the finger remains down' );
	for ( const sample of result.samples ) {
		assert.equal( sample.headerHeight, before.headerHeight );
		assert.ok( Math.abs( sample.bodyTop - before.bodyTop + sample.scroll - before.scroll ) < 0.25,
			'every rendered frame moves the text only by the native scroll distance' );
	}
	const maxExtraMovement = Math.max( ...result.samples.map( ( sample ) => Math.abs( sample.bodyTop - before.bodyTop + sample.scroll - before.scroll ) ) );
	t.diagnostic( 'Trusted touch moves: ' + result.trustedMoves + '; maximum extra line movement: ' + maxExtraMovement.toFixed( 4 ) + ' CSS px' );
} );

test( 'native scrolling back to the top never unlocks sibling previews before finger release', async ( t ) => {
	const { page, scroll, settle, metrics } = await gestureFixture( t );
	const session = await page.context().newCDPSession( page );
	for ( const initialOffset of [ 0, 40 ] ) {
		for ( const x of [ 15, 375 ] ) {
			await scroll( initialOffset );
			const before = await metrics();
			await page.evaluate( () => {
				window.edgeSamples = [];
				window.edgeSampling = true;
				function sample() {
					const content = document.getElementById( 'wk-reading-content' );
					const peek = document.querySelector( '.wk-reading-peek' );
					window.edgeSamples.push( {
						scroll: content.scrollTop,
						bodyTop: document.getElementById( 'body-line' ).getBoundingClientRect().top,
						headerHeight: document.querySelector( '.wk-reading-h1' ).getBoundingClientRect().height,
						preview: !!peek && getComputedStyle( peek ).display !== 'none',
						offsetX: new DOMMatrix( content.style.transform ).m41,
						offsetY: new DOMMatrix( content.style.transform ).m42
					} );
					if ( window.edgeSampling ) requestAnimationFrame( sample );
				}
				sample();
			} );
			await session.send( 'Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [ { x: 195, y: 400 } ] } );
			// Scroll away from the top, reverse to the top and keep holding there.
			// The final lateral displacement exceeds the horizontal threshold even
			// relative to the original touch point, so only the scroll lock blocks it.
			for ( const y of [ 380, 360, 380, 400, 420, 440, 460 ] ) {
				await session.send( 'Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [ { x: 195, y } ] } );
				await settle();
			}
			assert.equal( ( await metrics() ).scroll, 0, 'Chromium has returned to the top without releasing the finger' );
			await session.send( 'Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [ { x, y: 460 } ] } );
			await settle();
			await session.send( 'Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] } );
			const result = await page.evaluate( () => {
				window.edgeSampling = false;
				return { samples: window.edgeSamples, page: Wikidebates.WK_READING.state._wkCurrentPage };
			} );
			assert.ok( result.samples.some( ( sample ) => sample.scroll > initialOffset ), 'native scrolling actually began' );
			assert.equal( result.page, 'Argument 1' );
			for ( const sample of result.samples ) {
				assert.equal( sample.preview, false, 'no lateral preview, even after returning to the top' );
				assert.equal( sample.offsetX, 0 );
				assert.equal( sample.offsetY, 0, 'returning to the top must not trigger a parent pull' );
				assert.equal( sample.headerHeight, before.headerHeight );
				assert.ok( Math.abs( sample.bodyTop - before.bodyTop + sample.scroll - before.scroll ) < 0.25 );
			}
			await settle();
		}
	}
} );

test( 'scrolling to an edge and reversing keeps the same gesture in scroll mode', async ( t ) => {
	const { touch, scroll, metrics } = await gestureFixture( t );
	const { range } = await metrics();
	for ( const [ edge, dy ] of [ [ 0, 30 ], [ range, -30 ] ] ) {
		await scroll( 200 );
		await touch( 'touchstart' );
		await touch( 'touchmove', 195, 300 - dy );
		const state = await touch( 'touchmove', 195, 300 + dy, edge );
		assert.equal( state.offsetX, 0 );
		assert.equal( state.offsetY, 0 );
		assert.equal( state.sheet, false );
		await touch( 'touchmove', 75, 300 + dy );
		assert.equal( ( await touch( 'touchend' ) ).page, 'Argument 1' );
	}
} );

test( 'release and cancellation allow a fresh horizontal gesture in either direction', async ( t ) => {
	for ( const end of [ 'touchend', 'touchcancel' ] ) {
		const { touch, scroll, settle } = await gestureFixture( t );
		await scroll( 200 );
		await touch( 'touchstart' );
		await touch( 'touchmove', 195, 270 );
		await touch( end );
		await touch( 'touchstart' );
		await touch( 'touchmove', 75, 300 );
		assert.equal( ( await touch( 'touchend' ) ).page, 'Next' );
		await settle();
		await touch( 'touchstart' );
		await touch( 'touchmove', 315, 300 );
		assert.equal( ( await touch( 'touchend' ) ).page, 'Argument 1' );
	}
} );

test( 'small or diagonal initial motion does not prematurely choose the vertical axis', async ( t ) => {
	const { touch, scroll } = await gestureFixture( t );
	await scroll( 200 );
	await touch( 'touchstart' );
	await touch( 'touchmove', 196, 303 );
	await touch( 'touchmove', 175, 280 );
	await touch( 'touchmove', 75, 280 );
	assert.equal( ( await touch( 'touchend' ) ).page, 'Next' );
} );

test( 'vertical edge gestures still reveal the parent and open the contents sheet', async ( t ) => {
	const { page, touch, scroll } = await gestureFixture( t );
	await scroll( 0 );
	await touch( 'touchstart' );
	// Reproduce Safari's out-of-range scrollTop while bouncing at an edge.
	await page.evaluate( () => {
		Object.defineProperty( document.getElementById( 'wk-reading-content' ), 'scrollTop', {
			configurable: true, get: () => -3
		} );
	} );
	await touch( 'touchmove', 195, 306 );
	assert.equal( ( await touch( 'touchmove', 195, 340 ) ).offsetY, 40 );
	await touch( 'touchcancel' );
	await page.evaluate( () => { delete document.getElementById( 'wk-reading-content' ).scrollTop; } );
	await scroll( 10000 );
	await touch( 'touchstart' );
	await page.evaluate( () => {
		const content = document.getElementById( 'wk-reading-content' );
		const bottom = content.scrollHeight - content.clientHeight;
		Object.defineProperty( content, 'scrollTop', { configurable: true, get: () => bottom + 3 } );
	} );
	await touch( 'touchmove', 195, 294 );
	assert.equal( ( await touch( 'touchmove', 195, 220 ) ).sheet, true );
	assert.equal( ( await touch( 'touchend' ) ).sheet, true );
	assert.equal( await page.locator( '#wk-reading-left' ).evaluate( el => el.inert ), false );
	assert.equal( await page.locator( '#wk-reading-left' ).getAttribute( 'aria-hidden' ), null );
} );

test( 'a fresh pull from the top still opens the parent argument', async ( t ) => {
	const { page, open, touch, scroll, settle } = await gestureFixture( t );
	await open();
	await page.evaluate( () => Wikidebates.wkOpenReadingModeFromPageTitle( 'Child', [
		{ page: 'Parent', title: 'Titre parent', type: 'pour' },
		{ page: 'Child', title: 'Titre enfant', type: 'pour' }
	], { history: false } ) );
	await settle();
	await scroll( 0 );
	await touch( 'touchstart' );
	await touch( 'touchmove', 195, 390 );
	assert.equal( ( await touch( 'touchend' ) ).page, 'Parent' );
	await settle();
	assert.equal( await page.textContent( '#wk-reading-content .wk-reading-full-title' ), 'Titre parent' );
} );

for ( const skin of [ 'minerva', 'vector' ] ) {
	test( 'reading failure and retry remain usable in the real ' + skin + ' panel', async ( t ) => {
		const { page, open, beginOpen } = await fixture( t, skin, true );
		await open( 'Original argument', 900 );
		await page.evaluate( () => {
			window.deferRead = true;
			Wikidebates.wkMsgD = ( key, fallback ) => ( {
				'wk-reading-load-error': 'The argument could not be loaded.',
				'wk-reading-retry': 'Retry',
				'wk-view-detailed-page': 'Open full page'
			} )[ key ] || fallback || key;
		} );
		await beginOpen( 'Requested argument', 900 );
		await page.evaluate( () => { window.pendingRead.reject( 'http' ); } );
		await page.waitForSelector( '.wk-reading-error' );
		const retry = page.locator( '.wk-reading-retry' );
		assert.equal( await retry.isVisible(), true );
		assert.equal( await page.locator( '#body-line' ).count(), 0, 'old argument is not displayed beneath the new heading' );
		assert.equal( await page.textContent( skin === 'minerva' ? '.wk-reading-full-title' : '.wk-reading-h1__title' ), 'Requested argument' );
		await retry.click();
		await page.evaluate( () => window.pendingRead.resolve( { wikidebatesreading: {
			html: '<h2 id="Summary">Summary</h2><p id="recovered-reading">Recovered argument</p>'
		} } ) );
		await page.waitForSelector( '#recovered-reading' );
		assert.equal( await page.locator( '.wk-reading-error' ).count(), 0 );
		assert.equal( await page.getAttribute( '#wk-reading-content', 'aria-busy' ), null );
	} );
}

test( 'a real mobile opening promotes its queued neighbor without waiting for another prefetch', async ( t ) => {
	const f = await fixture( t );
	await f.open();
	await f.page.evaluate( () => {
		window.schedulerCalls = [];
		Wikidebates.wkGetApi().get = ( params ) => {
			const reply = jQuery.Deferred();
			window.schedulerCalls.push( { page: params.page, reply } );
			return reply.promise();
		};
		const navigation = Wikidebates.minervaReading.createNavigation( {
			root: document.getElementById( 'wk-reading-mode' ),
			siblings: document.createElement( 'div' )
		} );
		navigation.prefetchPage( 'Slow neighbor' );
		navigation.prefetchPage( 'Argument 2' );
		navigation.prefetchPage( 'Obsolete neighbor' );
	} );
	assert.deepEqual( await f.page.evaluate( () => schedulerCalls.map( ( call ) => call.page ) ), [ 'Slow neighbor' ] );
	await f.beginOpen( 'Promoted argument' );
	assert.deepEqual( await f.page.evaluate( () => schedulerCalls.map( ( call ) => call.page ) ), [ 'Slow neighbor', 'Argument 2' ] );
	await f.page.evaluate( () => schedulerCalls[ 1 ].reply.resolve( { parse: { text: argumentHTML } } ) );
	await f.page.waitForFunction( () => document.querySelector( '.wk-reading-full-title' ).textContent.includes( 'Promoted argument' ) );
	assert.equal( await f.page.locator( '#body-line' ).textContent(), 'Contenu de l\u2019argument' );
	await f.page.evaluate( () => schedulerCalls[ 0 ].reply.resolve( { parse: { text: '<p>Unused neighbor</p>' } } ) );
	await f.settle();
	assert.deepEqual( await f.page.evaluate( () => schedulerCalls.map( ( call ) => call.page ) ), [ 'Slow neighbor', 'Argument 2' ], 'obsolete queued work was never sent' );
} );

test( 'a trusted Minerva swipe loads its neighbor even while optional prefetch is deferred', async ( t ) => {
	const { page, beginOpen, settle } = await fixture( t, 'minerva', true );
	await page.evaluate( () => {
		// Hold only the optional quiet-interval timer. The real Deferred,
		// fragment renderer, preview and touch event processing remain active.
		const set = window.setTimeout.bind( window );
		const clear = window.clearTimeout.bind( window );
		window.quietTimers = new Map();
		let id = 0;
		window.setTimeout = ( callback, delay, ...args ) => {
			if ( delay !== 750 ) return set( callback, delay, ...args );
			window.quietTimers.set( --id, () => callback( ...args ) );
			return id;
		};
		window.clearTimeout = timer => timer < 0 ? window.quietTimers.delete( timer ) : clear( timer );
		window.readCalls = [];
		Wikidebates.wkGetApi().get = params => {
			const reply = jQuery.Deferred();
			window.readCalls.push( { page: params.page, reply } );
			return reply.promise();
		};
		Wikidebates.WK_READING.state.siblingsByDepth[ 1 ] = [
			{ page: 'Previous', title: 'Previous' },
			{ page: 'Argument 1', title: 'Current' },
			{ page: 'Next', title: 'Next' }
		];
	} );
	await beginOpen( 'Current', 900 );
	const requestedPages = () => page.evaluate( () => window.readCalls.map( call => call.page ) );
	assert.deepEqual( await requestedPages(), [ 'Argument 1' ] );
	assert.equal( await page.evaluate( () => window.quietTimers.size ), 0, 'no prefetch timer during the foreground load' );
	await page.evaluate( () => window.readCalls[ 0 ].reply.resolve( { wikidebatesreading: {
		html: '<h2 id="Summary">Summary</h2><p id="current-body">Current fragment</p>'
	} } ) );
	await page.waitForFunction( () => document.querySelector( '#current-body' ) && window.quietTimers.size === 1 );
	assert.deepEqual( await requestedPages(), [ 'Argument 1' ], 'automatic neighbors are not sent at first display' );
	await page.evaluate( () => {
		window.trustedHorizontalMoves = 0;
		document.getElementById( 'wk-reading-content' ).addEventListener( 'touchmove', event => {
			if ( event.isTrusted ) window.trustedHorizontalMoves++;
		} );
	} );
	await settle();
	const session = await page.context().newCDPSession( page );
	try {
		await session.send( 'Input.dispatchTouchEvent', { type: 'touchStart', touchPoints: [ { x: 195, y: 300 } ] } );
		for ( const x of [ 165, 115, 75 ] ) {
			await session.send( 'Input.dispatchTouchEvent', { type: 'touchMove', touchPoints: [ { x, y: 300 } ] } );
		}
		await page.waitForFunction( () => window.readCalls.some( call => call.page === 'Next' ) );
		assert.ok( await page.evaluate( () => window.trustedHorizontalMoves > 0 ) );
		assert.deepEqual( await requestedPages(), [ 'Argument 1', 'Next' ], 'the explicit swipe requests its own neighbor immediately' );
		await session.send( 'Input.dispatchTouchEvent', { type: 'touchEnd', touchPoints: [] } );
		await page.waitForFunction( () => Wikidebates.WK_READING.state._wkCurrentPage === 'Next' );
		assert.deepEqual( await requestedPages(), [ 'Argument 1', 'Next' ], 'commit joins the in-flight swipe request' );
		await page.evaluate( () => window.readCalls[ 1 ].reply.resolve( { wikidebatesreading: {
			html: '<h2 id="Summary">Summary</h2><p id="next-body">Next fragment</p>'
		} } ) );
		await page.waitForSelector( '#wk-reading-content #next-body' );
		assert.equal( await page.locator( '#wk-reading-content .wk-reading-full-title' ).textContent(), 'Next' );
		assert.deepEqual( await requestedPages(), [ 'Argument 1', 'Next' ] );
	} finally {
		await session.detach();
	}
} );

test( 'mobile swipe previews preserve the displayed title of a quoted backslash page name', async ( t ) => {
	const { page, touch, scroll, open, settle } = await gestureFixture( t );
	const target = 'C:\\temp "Quoted"';
	await page.evaluate( ( target ) => {
		Wikidebates.wkCloseReadingMode();
		Wikidebates.WK_READING.state.siblingsByDepth[ 1 ] = [
			{ page: 'Argument 2', title: 'Current label' },
			{ page: target, title: 'Neighbor displayed label' }
		];
	}, target );
	await open( 'Current label' );
	await page.waitForFunction( ( target ) => Wikidebates.wkPageParseCache.state(
		Wikidebates.wkPageParseCache.key( Wikidebates.wkReadingBuildParseRequestParams( target ) )
	) === 'response', target, { timeout: 5000 } );
	await scroll( 0 );
	await touch( 'touchstart' );
	assert.equal( ( await touch( 'touchmove', 75, 300 ) ).peek, true );
	assert.equal( await page.textContent( '.wk-reading-peek .wk-reading-full-title' ), 'Neighbor displayed label' );
	assert.equal( ( await touch( 'touchend' ) ).page, target );
	await settle();
	assert.equal( await page.textContent( '#wk-reading-content .wk-reading-full-title' ), 'Neighbor displayed label' );
} );

test( 'real Chromium and jQuery keep wikitext results separate when interface language changes', async ( t ) => {
	const { page } = await fixture( t );
	const result = await page.evaluate( async () => {
		let language = 'fr', calls = 0;
		const get = mw.config.get;
		mw.config.get = ( key ) => key === 'wgUserLanguage' ? language : get( key );
		Wikidebates.wkGetApi().post = ( params ) => {
			calls++;
			return jQuery.Deferred().resolve( { parse: { text: params.uselang } } ).promise();
		};
		const french = await Wikidebates.wkParseWikitext( 'Same text', 'hover' );
		language = 'en';
		const english = await Wikidebates.wkParseWikitext( 'Same text', 'hover' );
		language = 'fr';
		const cached = await Wikidebates.wkParseWikitext( 'Same text', 'hover' );
		return { french, english, cached, calls };
	} );
	assert.deepEqual( result, { french: 'fr', english: 'en', cached: 'fr', calls: 2 } );
} );

for ( const skin of [ 'minerva', 'vector' ] ) {
	test( skin + ': native keyboard controls open menus, copy manually and restore focus with Escape', async ( t ) => {
		const { page, open } = await fixture( t, skin );
		await page.evaluate( () => {
			const opener = document.createElement( 'button' );
			opener.id = 'keyboard-opener'; opener.textContent = 'Open argument';
			document.body.appendChild( opener ); opener.focus();
			window.copyNotices = [];
			mw.notify = ( message ) => copyNotices.push( message );
			Object.defineProperty( navigator, 'clipboard', { configurable: true, value: {
				writeText: () => Promise.reject( new Error( 'Denied by browser' ) )
			} } );
			document.execCommand = () => false;
		} );
		await open();
		await page.evaluate( () => { Wikidebates.WK_READING.state.h1Links.detailHref = 'https://wiki.test/wiki/Current'; } );
		assert.equal( await page.evaluate( () => document.activeElement.id ), 'wk-reading-content' );
		const more = page.locator( '.wk-h1-more > .wk-icon-more' );
		await more.focus();
		await page.keyboard.press( 'Enter' );
		assert.equal( await more.getAttribute( 'aria-expanded' ), 'true' );
		await page.keyboard.press( 'Tab' );
		assert.equal( await page.evaluate( () => document.activeElement.classList.contains( 'wk-h1-menu__detail' ) ), true );
		await page.locator( '.wk-h1-menu__copy' ).focus();
		await page.keyboard.press( 'Space' );
		await page.waitForSelector( '.wk-copy-manual input' );
		assert.deepEqual( await page.evaluate( () => copyNotices ), [] );
		assert.equal( await page.evaluate( () => document.activeElement.matches( '.wk-copy-manual input' ) ), true );
		const selection = await page.locator( '.wk-copy-manual input' ).evaluate( ( el ) => [ el.selectionStart, el.selectionEnd, el.value.length ] );
		assert.deepEqual( selection, [ 0, selection[ 2 ], selection[ 2 ] ] );
		await page.keyboard.press( 'Escape' );
		assert.equal( await more.getAttribute( 'aria-expanded' ), 'false' );
		assert.equal( await more.evaluate( ( el ) => document.activeElement === el ), true );
		assert.equal( await page.locator( '#wk-reading-mode' ).count(), 1 );
		await page.keyboard.press( 'Space' );
		assert.equal( await more.getAttribute( 'aria-expanded' ), 'true', 'Space activates the native disclosure button' );
		await page.keyboard.press( 'Escape' );
		await page.keyboard.press( 'Escape' );
		assert.equal( await page.locator( '#wk-reading-mode' ).count(), 0 );
		assert.equal( await page.evaluate( () => document.activeElement.id ), 'keyboard-opener' );
	} );

	test( skin + ': clipboard success notification waits for the asynchronous browser result', async ( t ) => {
		const { page, open } = await fixture( t, skin );
		await page.evaluate( () => {
			window.copyNotices = [];
			mw.notify = ( message ) => copyNotices.push( message );
			Object.defineProperty( navigator, 'clipboard', { configurable: true, value: {
				writeText: () => new Promise( ( resolve ) => { window.finishCopy = resolve; } )
			} } );
		} );
		await open();
		await page.evaluate( () => { Wikidebates.WK_READING.state.h1Links.detailHref = 'https://wiki.test/wiki/Current'; } );
		await page.locator( '.wk-icon-more' ).click();
		await page.locator( '.wk-h1-menu__copy' ).click();
		assert.deepEqual( await page.evaluate( () => copyNotices ), [] );
		assert.equal( await page.locator( '.wk-h1-menu__copy' ).getAttribute( 'aria-disabled' ), 'true' );
		await page.evaluate( () => finishCopy() );
		await page.waitForFunction( () => copyNotices.length === 1 );
		assert.deepEqual( await page.evaluate( () => copyNotices ), [ 'wk-link-copied' ] );
	} );
}

test( 'Minerva keyboard contents exclude the collapsed sheet, navigate parents and close one layer per Escape', async ( t ) => {
	const { page, open } = await fixture( t );
	await open();
	await page.evaluate( () => {
		Wikidebates.wkOpenReadingModeFromPageTitle( 'Child keyboard', [
			{ page: '', title: 'Debate', type: '' },
			{ page: 'Parent keyboard', title: 'Parent keyboard', type: 'pour' },
			{ page: 'Child keyboard', title: 'Child keyboard', type: 'pour' }
		], { history: false } );
	} );
	await page.waitForFunction( () => !document.getElementById( 'wk-reading-content' ).hasAttribute( 'aria-busy' ) );
	assert.equal( await page.locator( '#wk-reading-left' ).evaluate( ( el ) => el.inert ), true );
	await page.locator( '#wk-reading-navbtn' ).focus();
	await page.keyboard.press( 'Enter' );
	assert.equal( await page.locator( '#wk-reading-left' ).evaluate( ( el ) => el.inert ), false );
	assert.equal( await page.evaluate( () => document.activeElement.matches( '#wk-reading-stack button.is-root' ) ), true );
	await page.keyboard.press( 'Tab' );
	assert.equal( await page.evaluate( () => document.activeElement.dataset.page ), 'Parent keyboard' );
	await page.keyboard.press( 'Space' );
	await page.waitForFunction( () => Wikidebates.WK_READING.state._wkCurrentPage === 'Parent keyboard' );
	assert.equal( await page.locator( '#wk-reading-left' ).evaluate( ( el ) => el.inert ), true );
	assert.equal( await page.evaluate( () => document.activeElement.id ), 'wk-reading-content' );
	await page.locator( '#wk-reading-navbtn' ).focus();
	await page.keyboard.press( 'Space' );
	await page.keyboard.press( 'Escape' );
	assert.equal( await page.locator( '#wk-reading-mode' ).count(), 1 );
	assert.equal( await page.evaluate( () => document.activeElement.id ), 'wk-reading-navbtn' );
	assert.equal( await page.locator( '#wk-reading-left' ).getAttribute( 'aria-hidden' ), 'true' );
} );

for ( const skin of [ 'vector', 'minerva' ] ) {
	test( skin + ': parent actions, copied URL and browser history follow the displayed page, including percent titles', async ( t ) => {
		const { page } = await fixture( t, skin, true, true );
		await page.evaluate( () => {
			window.copiedLinks = [];
			Object.defineProperty( navigator, 'clipboard', { configurable: true, value: {
				writeText: ( value ) => { copiedLinks.push( value ); return Promise.resolve(); }
			} } );
			window.argumentHTML = '<h2 id="Summary">Summary</h2><p>Test argument</p><h2 id="Parent_debates">Parents</h2>';
			const source = document.createElement( 'div' );
			source.innerHTML = '<h1 id="firstHeading">Debate</h1>' +
				'<h2><span class="bouton-modifier"><a href="/edit/debate-pro">Edit parent list</a></span></h2>' +
				'<ul class="argument-list pour"><li class="argument level-1">' +
				'<div class="argument-title"><a href="/w/index.php?title=Parent_A">Parent label</a></div>' +
				'<div class="argument-wrapper"><h2><span class="bouton-modifier"><a href="/edit/parent-objections">Edit child list</a></span></h2>' +
				'<ul class="argument-list contre"><li class="argument"><div id="test-child" class="argument-title">' +
				'<a href="/w/index.php?title=Hausse%20de%2010%20%25">Child label</a>' +
				'</div></li></ul></div></li></ul>';
			document.getElementById( 'bodyContent' ).appendChild( source );
			Wikidebates.wkOpenReadingModeFromTitleEl( document.getElementById( 'test-child' ) );
		} );
		const current = async ( title ) => page.waitForFunction( ( title ) =>
			Wikidebates.WK_READING.state._wkCurrentPage === title &&
			!document.getElementById( 'wk-reading-content' ).hasAttribute( 'aria-busy' ), title );
		const editSelector = skin === 'minerva' ? '.wk-h1-menu__edit' : '.wk-h1-btn.bouton-modifier a';
		await current( 'Hausse de 10 %' );
		assert.equal( await page.locator( editSelector ).getAttribute( 'href' ), '/edit/parent-objections' );
		if ( skin === 'minerva' ) await page.locator( '#wk-reading-navbtn' ).click();
		await page.evaluate( () => { window.deferRead = true; } );
		await page.locator( '#wk-reading-stack button[data-page="Parent A"]' ).click();
		assert.equal( await page.locator( '.wk-h1-menu__detail' ).getAttribute( 'href' ), '/w/index.php?title=Parent_A' );
		assert.equal( await page.locator( editSelector ).getAttribute( 'href' ), '/edit/debate-pro' );
		await page.evaluate( () => {
			window.deferRead = false;
			pendingRead.resolve( { wikidebatesreading: { html: '<p>Parent content</p>' } } );
		} );
		await current( 'Parent A' );
		await page.locator( '.wk-icon-more' ).click();
		await page.locator( '.wk-h1-menu__copy' ).click();
		await page.waitForFunction( () => copiedLinks.length === 1 );
		assert.deepEqual( await page.evaluate( () => copiedLinks ), [ new URL( '/w/index.php?title=Parent_A', page.url() ).href ] );
		await page.goBack();
		await current( 'Hausse de 10 %' );
		assert.equal( await page.locator( '.wk-h1-menu__detail' ).getAttribute( 'href' ), '/w/index.php?title=Hausse%20de%2010%20%25' );
		assert.equal( await page.locator( editSelector ).getAttribute( 'href' ), '/edit/parent-objections' );
		await page.goForward();
		await current( 'Parent A' );
		assert.equal( await page.locator( '.wk-h1-menu__detail' ).getAttribute( 'href' ), '/w/index.php?title=Parent_A' );
		assert.equal( await page.locator( editSelector ).getAttribute( 'href' ), '/edit/debate-pro' );
	} );
}

test( 'dynamically inserted collapsible roots keep hidden links out of the real keyboard tab order', async ( t ) => {
	const { page } = await fixture( t, 'vector' );
	await page.addScriptTag( { path: path.join( root, 'modules/features/frCollapsible.js' ) } );
	await page.evaluate( () => {
		const section = document.createElement( 'section' );
		section.className = 'fr-collapsible fr-collapsed';
		section.id = 'dynamic-section';
		section.innerHTML = '<div class="fr-collapsible-toggle" id="dynamic-toggle">Toggle</div>' +
			'<div class="fr-collapsible-content" id="dynamic-content"><a id="hidden-link" href="#nested">Hidden link</a></div>';
		document.body.appendChild( section );
		const after = document.createElement( 'a' );
		after.id = 'after-toggle';
		after.href = '#after';
		after.textContent = 'After section';
		document.body.appendChild( after );
		mw.hook( 'wikipage.content' ).fire( jQuery( section ) );
	} );
	await page.locator( '#dynamic-content[inert]' ).waitFor( { state: 'attached' } );
	assert.equal( await page.locator( '#dynamic-content' ).getAttribute( 'inert' ), '' );
	await page.focus( '#dynamic-toggle' );
	await page.keyboard.press( 'Tab' );
	assert.equal( await page.evaluate( () => document.activeElement.id ), 'after-toggle' );
	await page.focus( '#dynamic-toggle' );
	await page.keyboard.press( 'Enter' );
	assert.equal( await page.locator( '#dynamic-content' ).getAttribute( 'inert' ), null );
	await page.keyboard.press( 'Tab' );
	assert.equal( await page.evaluate( () => document.activeElement.id ), 'hidden-link' );
	await page.evaluate( () => document.getElementById( 'dynamic-toggle' ).click() );
	assert.equal( await page.evaluate( () => document.activeElement.id ), 'dynamic-toggle' );
	assert.equal( await page.locator( '#dynamic-content' ).getAttribute( 'inert' ), '' );
} );

test( 'an early title click in Chromium is remembered until the lazy UI resolves', async ( t ) => {
	const { page } = await fixture( t, 'vector' );
	await page.evaluate( () => {
		Wikidebates.hrefToPageTitle = () => 'Argument'; // Isolate module readiness from about:blank URL parsing.
		Wikidebates.wkOpenReadingModeFromTitleEl = null;
		window.openedLazyTitles = [];
		window.lazyUi = jQuery.Deferred();
		window.lazyUiCalls = [];
		mw.loader = { using: ( module ) => {
			window.lazyUiCalls.push( module );
			return window.lazyUi.promise();
		} };
		const node = document.createElement( 'div' );
		node.id = 'lazy-click';
		node.className = 'argument-title';
		node.innerHTML = '<a href="https://wiki.test/wiki/Argument">Argument</a>';
		document.getElementById( 'bodyContent' ).appendChild( node );
	} );
	await page.addScriptTag( { path: path.join( root, 'modules/features/view.ns0.js' ) } );
	await page.click( '#lazy-click' );
	await page.waitForFunction( () => lazyUiCalls.length === 1 );
	assert.equal( await page.locator( '#lazy-click' ).getAttribute( 'aria-busy' ), 'true' );
	await page.evaluate( () => {
		Wikidebates.wkOpenReadingModeFromTitleEl = ( el ) => openedLazyTitles.push( el.id );
		lazyUi.resolve();
	} );
	await page.waitForFunction( () => openedLazyTitles.length === 1 );
	assert.deepEqual( await page.evaluate( () => openedLazyTitles ), [ 'lazy-click' ] );
	assert.equal( await page.locator( '#lazy-click' ).getAttribute( 'aria-busy' ), null );
} );

for ( const skin of [ 'vector', 'minerva' ] ) {
	test( 'a failed native extra-content request stays retryable in Chromium (' + skin + ')', async ( t ) => {
		const { page } = await fixture( t, skin );
		await page.evaluate( () => {
			const originalGet = mw.config.get;
			mw.config.get = ( key ) => key === 'wgWikidebatesWikiNames'
				? {} : originalGet( key );
			mw.message = () => ( { exists: () => true } );
			mw.msg = ( key ) => ( { 'wk-expand-loading': 'Chargement...',
				'wk-expand-load-error': 'Chargement impossible. Cliquez pour reessayer.' } )[ key ] || key;
			window.expandCalls = [];
			mw.Api = function () {
				this.post = ( params ) => {
					const deferred = jQuery.Deferred();
					window.expandCalls.push( { params, deferred } );
					return deferred.promise();
				};
			};
			document.getElementById( 'bodyContent' ).innerHTML =
				'<section><div id="browser-more" class="more-content-button" data-recent-debates="modified" data-recent-debates-ids="17,42,3">Show more</div>' +
				'<div class="more-content-wrapper"></div></section>';
		} );
		await page.addScriptTag( { path: path.join( root, 'modules/common/i18n.js' ) } );
		await page.addScriptTag( { path: path.join( root, 'modules/features/moreContent.js' ) } );
		await page.click( '#browser-more' );
		await page.waitForFunction( () => window.expandCalls.length === 1 );
		const expected = {
			action: 'wikidebatesrecentdebates', mode: 'modified', ids: '17,42,3', uselang: 'fr', formatversion: 2
		};
		assert.deepEqual( await page.evaluate( () => window.expandCalls[ 0 ].params ), expected );
		assert.equal( await page.getAttribute( '#browser-more', 'aria-busy' ), 'true' );
		await page.evaluate( () => { expandCalls[ 0 ].deferred.reject( 'http' ); } );
		await page.waitForSelector( '.wk-expand-status[role="alert"]' );
		assert.equal( await page.isVisible( '#browser-more' ), true );
		await page.click( '#browser-more' );
		await page.waitForFunction( () => window.expandCalls.length === 2 );
		assert.deepEqual( await page.evaluate( () => window.expandCalls[ 1 ].params ), expected );
		await page.evaluate( () => { expandCalls[ 1 ].deferred.resolve( { wikidebatesrecentdebates: {
			html: '<div class="mw-parser-output"><div class="wk-recent-debates-extra"><p id="recovered-more">Recovered</p></div></div>'
		} } ); } );
		await page.waitForSelector( '#recovered-more' );
		assert.equal( await page.isVisible( '#browser-more' ), false );
		assert.equal( await page.locator( '.wk-expand-status' ).count(), 0 );
	} );
}

for ( const skin of [ 'vector', 'minerva' ] ) {
	test( 'recent contributions stay silent initially, show slow feedback and retry only their own block (' + skin + ')', async ( t ) => {
		const { page } = await fixture( t, skin );
		await page.evaluate( () => {
			const originalGet = mw.config.get;
			mw.config.get = ( key ) => key === 'wgWikidebatesWikiNames' ? {} : originalGet( key );
			mw.message = () => ( { exists: () => true } );
			mw.msg = ( key ) => key;
			window.expandCalls = [];
			mw.Api = function () {
				this.post = ( params ) => {
					const deferred = jQuery.Deferred();
					window.expandCalls.push( { params, deferred } );
					return deferred.promise();
				};
			};
			document.getElementById( 'bodyContent' ).innerHTML = [ 'A', 'B' ].map( ( id ) =>
				'<section id="recent-' + id + '"><h2 class="latest-changes-button">Recent</h2>' +
				'<div class="latest-changes-button mw-ui-button" tabindex="0" data-page="Debate ' + id + '">Show</div>' +
				'<div class="latest-changes-wrapper"></div></section>' ).join( '' );
		} );
		await page.addScriptTag( { path: path.join( root, 'modules/common/i18n.js' ) } );
		await page.addScriptTag( { path: path.join( root, 'modules/features/view.ns0.idle.js' ) } );
		await page.click( '#recent-B h2' );
		assert.equal( await page.evaluate( () => window.expandCalls.length ), 0 );
		const initial = await page.evaluate( () => {
			const button = document.querySelector( '#recent-B .mw-ui-button' );
			button.focus();
			button.click();
			return { busy: button.getAttribute( 'aria-busy' ), status: !!document.querySelector( '#recent-B .wk-expand-status' ),
				display: getComputedStyle( button ).display };
		} );
		assert.deepEqual( initial, { busy: 'true', status: false, display: 'none' } );
		await page.waitForFunction( () => window.expandCalls.length === 1 );
		assert.equal( await page.evaluate( () => window.expandCalls[ 0 ].params.text ),
			'{{#recentdebatechanges: page=Debate B|limit=100}}' );
		await page.waitForSelector( '#recent-B .wk-expand-status[role="status"]' );
		assert.equal( await page.locator( '#recent-B .wk-expand-status' ).evaluate( node => node.tagName ), 'DIV' );
		assert.equal( await page.isVisible( '#recent-B .mw-ui-button' ), false );
		assert.equal( await page.locator( '#recent-A .wk-expand-status' ).count(), 0 );
		await page.evaluate( () => { window.expandCalls[ 0 ].deferred.reject( 'http' ); } );
		await page.waitForSelector( '#recent-B .wk-expand-status[role="alert"]' );
		assert.equal( await page.isVisible( '#recent-A .mw-ui-button' ), true );
		assert.equal( await page.isVisible( '#recent-B .mw-ui-button' ), true );
		assert.equal( await page.evaluate( () => document.activeElement.matches( '#recent-B .mw-ui-button' ) ), true );
		assert.deepEqual( await page.evaluate( () => {
			const button = document.querySelector( '#recent-B .mw-ui-button' );
			button.click();
			return { status: !!document.querySelector( '#recent-B .wk-expand-status' ), display: getComputedStyle( button ).display };
		} ), { status: false, display: 'none' } );
		await page.waitForFunction( () => window.expandCalls.length === 2 );
		await page.evaluate( () => { window.expandCalls[ 1 ].deferred.resolve( { parse: { text: '<ul id="recovered-latest"><li>New</li></ul>' } } ); } );
		await page.waitForSelector( '#recent-B #recovered-latest' );
		assert.equal( await page.isVisible( '#recent-B .mw-ui-button' ), false );
		assert.equal( await page.locator( '#recent-B .wk-expand-status' ).count(), 0 );
		assert.equal( await page.evaluate( () => document.activeElement.matches( '#recent-B .latest-changes-wrapper' ) ), true );
		assert.equal( await page.isVisible( '#recent-A .mw-ui-button' ), true );
	} );
}

test( 'Vector hover uses the user language in its element-local cache and rejects late stale replies', async ( t ) => {
	const { page } = await fixture( t, 'vector' );
	await page.evaluate( () => {
		const get = mw.config.get;
		window.tooltipLanguage = 'fr';
		mw.config.get = ( key ) => key === 'wgUserLanguage' ? window.tooltipLanguage : get( key );
		window.tooltipRequests = [];
		mw.Api = function () {
			this.get = ( params ) => {
				const deferred = jQuery.Deferred();
				window.tooltipRequests.push( { params, deferred } );
				return deferred.promise();
			};
		};
		document.getElementById( 'bodyContent' ).innerHTML =
			'<div id="browser-hover" class="hover-map" data-argument="Debate" ' +
			'style="display:block;width:210px;height:40px;">' +
			'<a href="/wiki/Argument" title="Argument">Hover me</a></div>';
	} );
	await page.addScriptTag( { path: path.join( root, 'modules/common/i18n.js' ) } );
	await page.addScriptTag( { path: path.join( root, 'modules/features/hover.js' ) } );
	await page.hover( '#browser-hover' );
	await page.waitForFunction( () => tooltipRequests.length === 1 );
	assert.equal( await page.evaluate( () => tooltipRequests[ 0 ].params.action ), 'wikidebatesargumentmap' );
	assert.equal( await page.evaluate( () => tooltipRequests[ 0 ].params.uselang ), 'fr' );
	await page.evaluate( () => { tooltipRequests[ 0 ].deferred.resolve( { wikidebatesargumentmap: { html: '<strong>French result</strong>' } } ); } );
	await page.waitForFunction( () => document.querySelector( '#browser-hover .hover-wrapper' )?.textContent === 'French result' );
	await page.mouse.move( 350, 680 );
	await page.evaluate( () => { window.tooltipLanguage = 'en'; } );
	await page.hover( '#browser-hover' );
	await page.waitForFunction( () => tooltipRequests.length === 2 );
	assert.equal( await page.evaluate( () => tooltipRequests[ 1 ].params.uselang ), 'en' );
	assert.equal( await page.locator( '#browser-hover .hover-wrapper' ).textContent(), '' );
	await page.evaluate( () => { tooltipRequests[ 1 ].deferred.resolve( { wikidebatesargumentmap: { html: '<strong>English result</strong>' } } ); } );
	await page.waitForFunction( () => document.querySelector( '#browser-hover .hover-wrapper' )?.textContent === 'English result' );
	await page.mouse.move( 350, 680 );
	await page.hover( '#browser-hover' );
	assert.equal( await page.evaluate( () => tooltipRequests.length ), 2, 'repeat hover uses the local English cache' );
	await page.mouse.move( 350, 680 );
	await page.evaluate( () => { window.tooltipLanguage = 'fr'; } );
	await page.hover( '#browser-hover' );
	await page.waitForFunction( () => document.querySelector( '#browser-hover .hover-wrapper' )?.textContent === 'French result' );
	assert.equal( await page.evaluate( () => tooltipRequests.length ), 2, 'the shared parse cache already holds the French response' );
} );

// Exercise the actual reader navigation and the same heading renderer in hosted
// activities. The synthetic site stylesheet deliberately defaults titles to pro;
// only the reader's explicit side should win, regardless of theme or CSS order.
for ( const skin of [ 'vector', 'minerva' ] ) {
	test( skin + ': contextual reading heading icons match the argument side in both modes and themes', async ( t ) => {
		const { page, settle } = await fixture( t, skin, false, true );
		await page.addStyleTag( { content: `
			:root {
				--wd-arg-icon-pro: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22/%3E#pro-light");
				--wd-arg-icon-con: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22/%3E#con-light");
			}
			@media (prefers-color-scheme: dark) {
				:root {
					--wd-arg-icon-pro: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22/%3E#pro-dark");
					--wd-arg-icon-con: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22/%3E#con-dark");
				}
			}
			.wk-icon-argument::before { content: ""; background-image: var(--wd-arg-icon-pro); }
			#wk-reading-panel .wk-icon-argument::before { background-image: var(--wd-arg-icon-pro) !important; }
			#wk-reading-panel.is-con .argument-list.pour .wk-icon-argument::before,
			#wk-reading-panel.is-pro .argument-list.contre .wk-icon-argument::before {
				background-image: var(--wd-arg-icon-con) !important;
			}
		` } );
		const titles = page.locator( '.wk-reading-h1__title, .wk-reading-full-title' );
		async function assertIcons( side, theme, hasFragment ) {
			const icons = await titles.evaluateAll( nodes => nodes.map( node => ( {
				side: node.classList.contains( 'is-con' ) ? 'con' : node.classList.contains( 'is-pro' ) ? 'pro' : null,
				image: getComputedStyle( node, '::before' ).backgroundImage
			} ) ) );
			assert.equal( icons.length, skin === 'minerva' ? 2 : 1 );
			for ( const icon of icons ) {
				assert.equal( icon.side, side );
				assert.ok( icon.image.includes( '#' + side + '-' + theme ), icon.image );
			}
			if ( hasFragment ) {
				for ( const [ id, expected ] of [ [ 'justification', side ], [ 'objection', side === 'pro' ? 'con' : 'pro' ] ] ) {
					const image = await page.locator( '#wk-reading-content #' + id ).evaluate( node => getComputedStyle( node, '::before' ).backgroundImage );
					assert.ok( image.includes( '#' + expected + '-' + theme ), image );
				}
			}
		}
		async function current( title ) {
			await page.waitForFunction( title => Wikidebates.WK_READING.state._wkCurrentPage === title &&
				!document.getElementById( 'wk-reading-content' ).hasAttribute( 'aria-busy' ) &&
				document.querySelector( '.wk-reading-h1__title' )?.textContent === title, title );
			await settle();
		}
		await page.emulateMedia( { colorScheme: 'light' } );
		await page.evaluate( () => {
			window.argumentHTML = '<h2 id="Summary">Summary</h2>' +
				'<ul class="argument-list pour"><li class="argument"><div id="justification" class="argument-title wk-icon-argument"><a href="/w/index.php?title=Support">Support</a></div></li></ul>' +
				'<ul class="argument-list contre"><li class="argument"><div id="objection" class="argument-title wk-icon-argument"><a href="/w/index.php?title=Objection">Objection</a></div></li></ul>' +
				'<h2 id="Parent_debates">Parents</h2>';
			document.getElementById( 'bodyContent' ).innerHTML = '<h1 id="firstHeading">Debate</h1>' +
				'<ul class="argument-list contre"><li class="argument level-1"><div id="root-con" class="argument-title"><a href="/w/index.php?title=Against">Against</a></div></li></ul>';
			Wikidebates.wkOpenReadingModeFromTitleEl( document.getElementById( 'root-con' ) );
		} );
		await current( 'Against' );
		// No assessment stylesheet has been loaded: ordinary reading must work independently.
		await assertIcons( 'con', 'light', true );
		await page.emulateMedia( { colorScheme: 'dark' } );
		await assertIcons( 'con', 'dark', true );
		await page.evaluate( () => Wikidebates.wkOpenReadingModeFromTitleEl( document.querySelector( '#wk-reading-content #justification' ) ) );
		await current( 'Support' );
		await assertIcons( 'con', 'dark', true );
		await page.evaluate( () => Wikidebates.wkOpenReadingModeFromTitleEl( document.querySelector( '#wk-reading-content #objection' ) ) );
		await current( 'Objection' );
		await assertIcons( 'pro', 'dark', true );
		await page.emulateMedia( { colorScheme: 'light' } );
		await assertIcons( 'pro', 'light', true );
		await page.goBack();
		await current( 'Support' );
		await assertIcons( 'con', 'light', true );
		await page.evaluate( () => Wikidebates.wkCloseReadingMode() );
		await page.waitForFunction( () => !document.getElementById( 'wk-reading-mode' ) &&
			!Wikidebates.WK_READING.state._wkHistorySkipNextPop );
		await page.addStyleTag( { path: path.join( root, 'modules/assessment/hosted.css' ) } );
		assert.equal( await page.evaluate( () => Wikidebates.wkOpenReadingActivity( { title: 'Assessment', mount() {} } ) ), true );
		for ( const theme of [ 'light', 'dark' ] ) {
			await page.emulateMedia( { colorScheme: theme } );
			for ( const side of [ 'con', 'pro', 'con' ] ) {
				assert.equal( await page.evaluate( side => Wikidebates.wkReadingSetActivityHeading( 'Argument ' + side, side ), side ), true );
				await assertIcons( side, theme, false );
			}
		}
		assert.equal( await page.evaluate( () => Wikidebates.wkReadingSetActivityHeading( 'Summary' ) ), true );
		assert.equal( await titles.evaluateAll( nodes => nodes.every( node =>
			!node.classList.contains( 'wk-icon-argument' ) && !node.classList.contains( 'is-pro' ) && !node.classList.contains( 'is-con' ) ) ), true );
	} );
}

// Regression: hosted assessment uses the exact ordinary mobile heading and viewport.
test( 'hosted activity shares the full mobile title, fade, side and exit gestures', async ( t ) => {
	const { page, open, metrics, scroll, settle } = await fixture( t, 'minerva', false, true );
	await open( longTitle );
	const ordinary = await metrics();
	await page.evaluate( () => Wikidebates.wkCloseReadingMode() );
	await page.evaluate( title => {
		Wikidebates.wkOpenReadingActivity( { title: 'Assessment', mount( content ) {
			const probe = document.createElement( 'div' );
			probe.style.height = '1800px';
			probe.innerHTML = '<span id="body-line">Argument</span>';
			content.appendChild( probe );
			Wikidebates.wkReadingSetActivityHeading( title, 'con', true );
		} } );
	}, longTitle );
	await settle();
	const activity = await metrics();
	assert.equal( activity.titleHeight, ordinary.titleHeight );
	assert.equal( activity.headerHeight, ordinary.headerHeight );
	assert.equal( activity.contentTop, ordinary.contentTop );
	assert.equal( await page.textContent( 'h1.wk-reading-full-title' ), longTitle );
	assert.equal( await page.locator( '.wk-reading-full-title.is-con,.wk-reading-h1__title.is-con' ).count(), 2 );
	assert.equal( await page.getAttribute( '.wk-reading-h1__title', 'aria-hidden' ), 'true' );
	assert.equal( ( await scroll( activity.exit + 32 ) ).opacity, 1 );
	assert.equal( ( await scroll( 0 ) ).opacity, 0 );
	await page.evaluate( () => history.back() );
	await page.waitForSelector( '#wk-reading-mode', { state: 'detached' } );
	for ( const direction of [ 1, -1 ] ) {
		await page.evaluate( direction => {
			Wikidebates.wkOpenReadingActivity( { title: 'Assessment', mount( content ) {
				const probe = document.createElement( 'div' );
				probe.style.height = '1800px'; content.appendChild( probe );
			} } );
			const content = document.getElementById( 'wk-reading-content' );
			if ( direction < 0 ) content.scrollTop = content.scrollHeight;
			const send = ( type, y ) => {
				const event = new Event( type, { bubbles: true, cancelable: true } );
				Object.defineProperty( event, 'touches', { value: type === 'touchend' ? [] : [ { clientX: 120, clientY: y } ] } );
				content.dispatchEvent( event );
			};
			send( 'touchstart', 250 ); send( 'touchmove', 250 + direction * 80 ); send( 'touchend', 250 + direction * 80 );
		}, direction );
		await page.waitForSelector( '#wk-reading-mode', { state: 'detached' } );
		await page.waitForFunction( () => !Wikidebates.WK_READING.state._wkHistorySkipNextPop );
	}
} );

// A questionnaire must not restyle the native argument nested in its panel.
test( 'hosted assessment CSS leaves native argument content styled by the reader', async ( t ) => {
	const { page, open, settle } = await fixture( t );
	await page.addStyleTag( { path: path.join( root, 'modules/assessment/assessment.css' ) } );
	await page.addStyleTag( { path: path.join( root, 'modules/assessment/hosted.css' ) } );
	await open( 'Argument' );
	const html = '<div id="native-probe"><h3 class="wk-icon-argument">Title</h3><details><summary>Details</summary>Text</details><label>Label</label><meter min="0" max="10" value="5"></meter><fieldset><legend>Legend</legend><button class="cdx-button">Button</button></fieldset></div>';
	const styles = () => page.evaluate( () => {
		const props = [ 'display', 'position', 'fontWeight', 'fontSize', 'marginBlockStart', 'paddingInlineStart', 'overflowWrap', 'whiteSpace', 'maxWidth', 'clipPath' ];
		return Array.from( document.querySelectorAll( '#native-probe, #native-probe *' ), node => {
			const css = getComputedStyle( node );
			return props.map( prop => css[ prop ] );
		} );
	} );
	await page.evaluate( html => { document.getElementById( 'wk-reading-content' ).insertAdjacentHTML( 'beforeend', html ); }, html );
	const ordinary = await styles();
	await page.evaluate( html => {
		Wikidebates.wkCloseReadingMode();
		Wikidebates.wkOpenReadingActivity( { title: 'Assessment', mount( content ) {
			const panel = document.createElement( 'section' );
			panel.className = 'wde-activity wde-assessment wk-assessment-hosted';
			panel.innerHTML = '<div><div class="wk-assessment-fragment">' + html + '</div></div>';
			content.appendChild( panel );
		} } );
	}, html );
	await settle();
	assert.deepEqual( await styles(), ordinary );
} );

// Synthetic browser checks; no opinion data, network content or site-specific CSS.
for ( const skin of [ 'minerva', 'vector-2022' ] ) {
	test( skin + ': original advice and evaluation spacing, assessment controls, narrow pie label and neutral progress', async ( t ) => {
		const { page, settle } = await fixture( t, skin );
		const fs = require( 'node:fs' );
		const files = Object.fromEntries( [ 'assessment.js', 'assessment-model.js', 'argument-titles.js', 'assessment-controls.js', 'assessment-navigation.js', 'assessment-summary.js', 'assessment-chart.js' ].map( name =>
			[ name, fs.readFileSync( path.join( root, 'modules/assessment', name ), 'utf8' ) ] ) );
		const catalog = JSON.parse( fs.readFileSync( path.join( root, 'i18n/en.json' ), 'utf8' ) );
		await page.addStyleTag( { path: path.join( root, 'modules/assessment/assessment.css' ) } );
		await page.addStyleTag( { path: path.join( root, 'modules/assessment/hosted.css' ) } );
		// Isolate layout from external site styles while checking native theme tokens.
		// Simulate the legacy banner separator and a pro ancestor winning a site icon rule.
		await page.addStyleTag( { content: ':root { --color-base:#202122; --color-subtle:#54595d; --background-color-neutral:#eaecf0; } @media (prefers-color-scheme:dark) { :root { --color-base:#eaecf0; --color-subtle:#a2a9b1; --background-color-neutral:#404244; --background-color-base:#202122; } body { background:#202122; color:#eaecf0; } } .cdx-button { box-sizing:border-box; border:1px solid; padding:.5em; font:inherit; }' } );
		await page.addStyleTag( { content: ':root { --wd-arg-icon-pro: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22/%3E#pro"); --wd-arg-icon-con: url("data:image/svg+xml,%3Csvg%20xmlns=%22http://www.w3.org/2000/svg%22/%3E#con"); } .bandeau-en-tete { border-bottom: 3px solid red; } .wk-icon-argument::before { content: ""; position: absolute; background-image: var(--wd-arg-icon-pro); }' } );
		await page.evaluate( ( { files, catalog } ) => {
			const cache = {};
			function load( name ) {
				if ( cache[ name ] ) return cache[ name ].exports;
				const module = cache[ name ] = { exports: {} };
				const req = key => load( key === 'ext.wikidebates.assessment.model' ? 'assessment-model.js' : key.replace( /^\.\//, '' ) );
				new Function( 'require', 'module', 'exports', files[ name ] )( req, module, module.exports );
				return module.exports;
			}
			const m = {};
			for ( const [ key, value ] of Object.entries( catalog ) ) {
				if ( key.startsWith( 'wk-assessment-' ) ) m[ key.slice( 'wk-assessment-'.length ) ] = value;
				if ( key.startsWith( 'wk-assessment-hosted-' ) ) m[ key.slice( 'wk-assessment-hosted-'.length ) ] = value;
			}
			Object.assign( m, { banner: ( s, n, total ) => s + ' ' + n + '/' + total, adviceIntro: m.adviceintro,
				noWeight: m.noweight, oneSide: m.oneside, notApplicable: m.notapplicable, hostedDetails: m.details,
				sideHeading: side => side, pointCount: n => n + ' points',
				history: ( key, ...params ) => catalog[ 'wk-assessment-hosted-history-' + key ].replace( /\$(\d+)/g, ( _, n ) => params[ Number( n ) - 1 ] ?? '' ) } );
			const data = { schemaVersion: 1, id: 'fixture', type: 'assessment', title: 'Fixture', prompt: 'Prompt',
				arguments: [ { id: 'a', side: 'pro', label: 'A deliberately long argument title that should wrap naturally across several lines', summary: 'Content', justifications: [], objections: [] },
					{ id: 'b', side: 'con', label: 'Second argument', summary: 'Content', justifications: [], objections: [] } ] };
			Wikidebates.wkOpenReadingActivity( { title: 'Fixture', mount( target ) {
				const host = document.createElement( 'div' ); target.append( host );
				load( 'assessment.js' ).mount( host, data, m, null, null, null, { hosted: true,
					setHeading: ( title, side, focus ) => Wikidebates.wkReadingSetActivityHeading( title, side, focus ) } );
			} } );
		}, { files, catalog } );
		await page.setViewportSize( { width: 320, height: 700 } );
		await settle();
		const progress = page.locator( '.wk-assessment-progress' );
		assert.equal( await progress.evaluate( e => e.getBoundingClientRect().height ), 3 );
		assert.equal( await page.locator( '.wk-assessment-banner.bandeau-en-tete' ).count(), 0 );
		assert.equal( await progress.evaluate( e => e.previousElementSibling.classList.contains( 'wk-assessment-banner' ) ), true );
		const evaluation = page.locator( '.wk-assessment-evaluation' );
		const advice = evaluation.locator( ':scope > .wk-assessment-advice.boite-info' );
		assert.equal( await advice.isVisible(), true );
		assert.equal( await evaluation.locator( '.wk-assessment-advice-disclosure' ).count(), 0 );
		const spacing = await evaluation.evaluate( e => {
			const css = getComputedStyle( e ), title = getComputedStyle( e.querySelector( '.wk-assessment-evaluate' ) );
			return { margin: css.marginBlockStart, padding: css.paddingBlockStart, border: css.borderBlockStartWidth,
				titleMargin: parseFloat( title.marginBlockStart ) / parseFloat( title.fontSize ) };
		} );
		assert.deepEqual( { ...spacing, titleMargin: undefined }, { margin: '0px', padding: '0px', border: '0px', titleMargin: undefined } );
		assert.ok( Math.abs( spacing.titleMargin - 1.5 ) < 0.001, 'The original title margin is 1.5em' );
		const foundation = page.getByRole( 'button', { name: catalog['wk-assessment-founded'], exact: true } );
		const before = await foundation.boundingBox();
		assert.ok( before );
		assert.ok( before.height >= 44, 'Evaluation buttons retain a 44px touch target' );
		await foundation.press( 'Enter' );
		const after = await foundation.boundingBox();
		assert.equal( after.width, before.width );
		assert.equal( after.height, before.height );
		await page.getByRole( 'button', { name: catalog['wk-assessment-very'], exact: true } ).press( 'Enter' );
		assert.equal( await progress.evaluate( e => e.value ), 1 );
		const conTitle = page.locator( skin === 'minerva' ? '.wk-reading-full-title' : '.wk-reading-h1__title' );
		assert.match( await conTitle.evaluate( e => getComputedStyle( e, '::before' ).backgroundImage ), /#con/ );
		await page.getByRole( 'button', { name: catalog['wk-assessment-debatable'], exact: true } ).press( 'Enter' );
		await page.getByRole( 'button', { name: catalog['wk-assessment-little'], exact: true } ).press( 'Enter' );
		await page.waitForSelector( '.wk-assessment-share-label--outside' );
		const conHeading = page.locator( '.wk-assessment-summary > h3.is-con' );
		assert.match( await conHeading.evaluate( e => getComputedStyle( e, '::before' ).backgroundImage ), /#con/ );
		assert.equal( await conHeading.evaluate( e => getComputedStyle( e, '::before' ).position ), 'static' );
		assert.equal( await page.locator( '.wk-assessment-review-link' ).first().evaluate( e => getComputedStyle( e ).paddingInlineStart ), '0px' );
		assert.equal( await page.getByRole( 'button', { name: catalog['wk-assessment-next'], exact: true } ).count(), 0 );
		const layout = await page.locator( '.wk-assessment-detail-row' ).first().evaluate( row => {
			const copy = row.querySelector( '.wk-assessment-detail-text' ), title = copy.firstChild;
			// Use a narrow representative text column independently of skin geometry.
			copy.style.inlineSize = '220px';
			const boxes = Array.from( title.getClientRects() );
			const colon = document.createRange();
			colon.setStart( title.nextSibling, 1 );
			colon.setEnd( title.nextSibling, 2 );
			const mark = colon.getBoundingClientRect();
			return {
				lineCount: boxes.length,
				colonText: colon.toString(),
				colonOnTitleLine: Math.abs( mark.top - boxes[ boxes.length - 1 ].top ) < 3,
				titleDisplay: getComputedStyle( title ).display,
				textAlign: getComputedStyle( copy ).textAlign,
				scoreMargin: getComputedStyle( row.querySelector( '.wk-assessment-detail-points' ) ).marginBlockStart
			};
		} );
		assert.ok( layout.lineCount > 1, 'Long title participates in the surrounding inline text flow' );
		assert.equal( layout.colonText, ':' );
		assert.equal( layout.colonOnTitleLine, true, 'Colon never starts a line on its own' );
		assert.equal( layout.titleDisplay, 'inline' );
		assert.equal( layout.textAlign, 'start' );
		assert.equal( layout.scoreMargin, '0px' );
		for ( const width of [ 320, 390 ] ) {
			await page.setViewportSize( { width, height: 700 } );
			for ( const colorScheme of [ 'light', 'dark' ] ) {
				await page.emulateMedia( { colorScheme } );
				await settle();
				const measures = await page.evaluate( () => {
					const pie = document.querySelector( '.wk-assessment-share' );
					const label = pie.querySelector( '.wk-assessment-share-label--outside' );
					const r = label.getBoundingClientRect(), p = pie.getBoundingClientRect();
					const style = getComputedStyle( label );
					const inside = pie.querySelector( '.wk-assessment-share-label.is-pro' );
					return { text: label.textContent, outside: r.bottom < p.top + 6, color: style.color,
						insideColor: getComputedStyle( inside ).color,
						contained: r.left >= 0 && r.right <= innerWidth, visible: r.width > 0 && r.height > 0 };
				} );
				assert.equal( measures.text, '8 %' );
				assert.ok( measures.outside && measures.contained && measures.visible );
				assert.equal( measures.color, colorScheme === 'dark' ? 'rgb(234, 236, 240)' : 'rgb(32, 33, 34)' );
				assert.equal( measures.insideColor, 'rgb(32, 33, 34)' );
			}
		}
	} );
}


test( 'Vector pinned reading sidebar keeps its final argument reachable in both reading modes', async ( t ) => {
	const { page, settle } = await fixture( t, 'vector-2022' );
	await page.setViewportSize( { width: 1280, height: 460 } );
	// Reproduce the pinned Vector fork's sticky wrapper, independent max-height,
	// clipped column and bottom fade, including content above the TOC.
	await page.addStyleTag( { content:
		'body { display:grid; grid-template-columns: 220px minmax(0,1fr); } ' +
		'.vector-column-start { margin-top:45px; contain:paint; } ' +
		'#fixture-main-menu { height:70px; } #bodyContent { min-height:1600px; position:relative; } ' +
		'.vector-sticky-pinned-container { position:sticky; top:16px; max-height:calc(100vh - 32px); overflow:hidden auto; box-sizing:border-box; } ' +
		'.vector-sticky-pinned-container::after { content:""; display:block; position:sticky; bottom:0; height:16px; background:white; pointer-events:none; }'
	} );
	await page.evaluate( () => {
		document.getElementById( 'bodyContent' ).insertAdjacentHTML( 'beforebegin',
			'<aside class="vector-column-start"><div id="fixture-main-menu"></div><div class="vector-sticky-pinned-container">' +
			'<nav id="mw-panel-toc">Native TOC</nav></div></aside>' );
		window.argumentHTML = '<h2 id="Summary">Summary</h2><p>Argument content</p><h2 id="Parent_debates">Parents</h2>';
	} );
	for ( const activity of [ false, true ] ) {
		await page.setViewportSize( { width: 1280, height: 460 } );
		await page.evaluate( activity => {
			document.getElementById( 'fixture-main-menu' ).style.height = '70px';
			const items = Array.from( { length: 35 }, ( _, i ) => ( {
				id: String( i ), page: 'Argument ' + i,
				title: 'Argument ' + i + ': a long title on several lines that must remain completely readable',
				completed: true, completedLabel: 'Evaluated'
			} ) );
			if ( activity ) {
				Wikidebates.wkOpenReadingActivity( { title: 'Assessment', debateTitle: 'Debate', siblings: true, mount( content ) {
					Wikidebates.wkReadingSetActivityHeading( items[0].title, 'pro', false );
					Wikidebates.wkReadingSetActivitySiblings( 'pro', 'Arguments', items, '0', () => {} );
					content.textContent = 'Argument content';
				} } );
			} else {
				Wikidebates.WK_READING.state.siblingsByDepth = { 1: items };
				Wikidebates.wkOpenReadingModeFromPageTitle( items[0].page, [
					{ page: '', title: 'Debate' }, { page: items[0].page, title: items[0].title, type: 'pour' }
				], { history: false } );
			}
		}, activity );
		await page.waitForSelector( '.wk-reading-siblings__item:last-child' );
		const checkEnd = async () => {
			await settle();
			await page.waitForFunction( () => {
				const left = document.getElementById( 'wk-reading-left' );
				return left && left.style.getPropertyValue( '--wk-reading-left-available-height' ) &&
					left.getBoundingClientRect().bottom <= innerHeight;
			} );
			const metrics = await page.evaluate( () => {
				const left = document.getElementById( 'wk-reading-left' ), pinned = left.parentElement;
				left.scrollTop = left.scrollHeight;
				const last = left.querySelector( '.wk-reading-siblings__item:last-child' );
				const r = last.getBoundingClientRect(), l = left.getBoundingClientRect();
				const hit = document.elementFromPoint( r.left + r.width / 2, r.bottom - 2 );
				return {
					count: left.querySelectorAll( '.wk-reading-siblings__item' ).length,
					scrollable: left.scrollHeight > left.clientHeight,
					atEnd: left.scrollTop + left.clientHeight >= left.scrollHeight - 1,
					inside: r.top >= l.top && r.bottom <= Math.min( l.bottom, innerHeight ) + 1,
					lastHit: !!hit && last.contains( hit ),
					outerOverflow: getComputedStyle( pinned ).overflowY,
					fade: getComputedStyle( pinned, '::after' ).display,
					top: l.top
				};
			} );
			assert.equal( metrics.count, 35 );
			assert.ok( metrics.top >= 100, 'The fixture reserves real space above the reading sidebar' );
			assert.ok( metrics.scrollable && metrics.atEnd && metrics.inside && metrics.lastHit, JSON.stringify( metrics ) );
			assert.equal( metrics.outerOverflow, 'visible' );
			assert.equal( metrics.fade, 'none' );
		};
		await checkEnd();
		await page.setViewportSize( { width: 1280, height: 360 } );
		await checkEnd();
		// Moving the menu without resizing the viewport must update the bound.
		await page.locator( '#fixture-main-menu' ).evaluate( el => { el.style.height = '105px'; } );
		await checkEnd();
		await page.evaluate( () => Wikidebates.wkCloseReadingMode( { fromPop: true } ) );
		assert.equal( await page.locator( '#wk-reading-left' ).count(), 0 );
		const native = page.locator( '.vector-column-start .vector-sticky-pinned-container' );
		assert.equal( await native.evaluate( el => getComputedStyle( el ).overflowY ), 'auto' );
		assert.equal( await native.evaluate( el => getComputedStyle( el, '::after' ).display ), 'block' );
	}
} );

test( 'Vector native fallback sidebar is bounded and keeps long argument titles inside the reading panel', async ( t ) => {
	const { page, settle } = await fixture( t, 'vector-2022' );
	await page.setViewportSize( { width: 390, height: 700 } );
	await page.evaluate( () => {
		Wikidebates.wkOpenReadingActivity( { title: 'Assessment', siblings: true, mount( content ) {
			const items = Array.from( { length: 25 }, (_, i) => ( { id: String( i ), title: 'Long argument ' + i + ' with an intentionally long title ' + 'x'.repeat( 45 ) } ) );
			Wikidebates.wkReadingSetActivitySiblings( 'pro', 'Arguments « pour »', items, '0', () => {} );
			content.innerHTML = '<div style="height:1200px">Argument content</div>';
		} } );
	} );
	await settle();
	const metrics = await page.evaluate( () => {
		const left = document.getElementById( 'wk-reading-left' );
		const content = document.getElementById( 'wk-reading-content' );
		const item = left.querySelector( 'button.wk-reading-siblings__link' );
		return { height: left.getBoundingClientRect().height, scrollHeight: left.scrollHeight,
			width: left.clientWidth, scrollWidth: left.scrollWidth, contentHeight: content.clientHeight,
			itemHeight: item.getBoundingClientRect().height, limit: innerHeight * .3 };
	} );
	assert.ok( metrics.height <= metrics.limit + 1 );
	assert.ok( metrics.scrollHeight > metrics.height );
	assert.ok( metrics.scrollWidth <= metrics.width + 1 );
	assert.ok( metrics.contentHeight > 200 );
	assert.ok( metrics.itemHeight > 24 );
} );

test( 'Minerva assessment shares the ordinary breadcrumb and contents sheet, with accessible touch and keyboard navigation', async ( t ) => {
	const { page, settle } = await fixture( t, 'minerva', false, true );
	await page.evaluate( () => {
		document.getElementById( 'bodyContent' ).insertAdjacentHTML( 'beforebegin', '<h1 id="firstHeading">Visible debate title</h1>' );
		window.argumentHTML = '<h2 id="Summary">Summary</h2><p>Text</p><h2 id="Parent_debates">Parents</h2>';
		Wikidebates.wkOpenReadingModeFromPageTitle( 'A', [ { page: '', title: 'Visible debate title' }, { page: 'A', title: 'First argument', type: 'pour' } ], { history: false } );
	} );
	await page.waitForFunction( () => !document.getElementById( 'wk-reading-content' ).hasAttribute( 'aria-busy' ) );
	await page.locator( '#wk-reading-navbtn' ).click();
	await settle();
	const geometry = () => page.evaluate( () => {
		const sheet = document.getElementById( 'wk-reading-left' ), stack = document.getElementById( 'wk-reading-stack' );
		const button = document.getElementById( 'wk-reading-navbtn' );
		const properties = [ 'backgroundColor', 'fontSize', 'paddingInlineStart', 'paddingBlockStart', 'borderTopLeftRadius', 'maxHeight', 'position' ];
		return [ sheet, stack, button, ...stack.querySelectorAll( '.wk-reading__title' ) ].map( node => {
			const style = getComputedStyle( node );
			return properties.map( property => style[ property ] );
		} );
	} );
	const ordinary = await geometry();
	await page.evaluate( () => Wikidebates.wkCloseReadingMode() );
	await page.evaluate( () => {
		const WK = Wikidebates;
		WK.wkOpenReadingActivity( { title: 'Assessment', debateTitle: 'Fallback debate', siblings: true, mount( content ) {
			const probe = document.createElement( 'div' ); probe.style.height = '1800px'; probe.textContent = 'Content'; content.append( probe );
			const items = [ { id: 'a', title: 'First argument' }, { id: 'b', title: 'Second argument' } ];
			function select( id ) {
				WK.wkReadingSetActivityHeading( items.find( a => a.id === id ).title, 'pro', true );
				WK.wkReadingSetActivitySiblings( 'pro', 'Arguments « pour »', items, id, select );
			}
			select( 'a' );
		} } );
	} );
	const sheet = page.locator( '#wk-reading-left' ), nav = page.locator( '#wk-reading-navbtn' );
	await nav.focus(); await page.keyboard.press( 'Enter' ); await settle();
	assert.equal( await sheet.evaluate( e => e.inert ), false );
	assert.equal( await sheet.getAttribute( 'aria-hidden' ), null );
	assert.equal( await nav.getAttribute( 'aria-expanded' ), 'true' );
	assert.equal( await page.locator( '#wk-reading-stack .is-root' ).innerText(), 'Visible debate title' );
	assert.equal( await page.locator( '#wk-reading-stack .is-current' ).innerText(), 'First argument' );
	assert.deepEqual( await geometry(), ordinary, 'The same native sheet and breadcrumb styles are used' );
	assert.equal( await page.evaluate( () => document.activeElement.matches( '#wk-reading-stack button.is-root' ) ), true );
	await page.keyboard.press( 'Tab' );
	assert.equal( await page.evaluate( () => document.activeElement.textContent ), 'Second argument' );
	await page.keyboard.press( 'Enter' );
	assert.equal( await sheet.evaluate( e => e.inert ), true );
	assert.equal( await nav.getAttribute( 'aria-expanded' ), 'false' );
	assert.equal( await page.locator( '.wk-reading-full-title' ).innerText(), 'Second argument' );
	assert.equal( await page.locator( '#wk-reading-stack .is-current' ).textContent(), 'Second argument' );
	assert.equal( await page.evaluate( () => document.activeElement.matches( '.wk-reading-full-title' ) ), true );
	const historyState = await page.evaluate( () => JSON.stringify( history.state ) );
	async function pull( end ) {
		await page.evaluate( end => {
			const content = document.getElementById( 'wk-reading-content' );
			content.scrollTop = content.scrollHeight;
			const send = ( type, y ) => {
				const event = new Event( type, { bubbles: true, cancelable: true } );
				Object.defineProperty( event, 'touches', { value: type === 'touchend' || type === 'touchcancel' ? [] : [ { clientX: 120, clientY: y } ] } );
				content.dispatchEvent( event );
			};
			send( 'touchstart', 250 ); send( 'touchmove', 150 ); send( end, 150 );
		}, end );
		await settle();
	}
	await pull( 'touchcancel' );
	assert.equal( await sheet.evaluate( e => e.inert ), true );
	assert.equal( await nav.getAttribute( 'aria-expanded' ), 'false' );
	assert.equal( await page.locator( '#wk-reading-overlay' ).evaluate( e => e.style.pointerEvents ), '' );
	await pull( 'touchend' );
	assert.equal( await sheet.evaluate( e => e.inert ), false );
	assert.equal( await nav.getAttribute( 'aria-expanded' ), 'true' );
	assert.equal( await sheet.getAttribute( 'aria-hidden' ), null );
	await page.keyboard.press( 'Escape' );
	assert.equal( await nav.getAttribute( 'aria-expanded' ), 'false' );
	assert.equal( await page.locator( '#wk-reading-mode' ).count(), 1 );
	assert.equal( await page.evaluate( () => JSON.stringify( history.state ) ), historyState );
	await page.evaluate( () => {
		Wikidebates.wkReadingSetActivityHeading( 'Bilan', null, true );
		Wikidebates.wkReadingSetActivitySiblings( null, '', [], null, null );
	} );
	assert.equal( await nav.isVisible(), false );
	assert.equal( await sheet.isVisible(), false );
	assert.equal( await sheet.evaluate( e => e.inert ), true );
	assert.equal( await page.locator( '#wk-reading-stack > *' ).count(), 0 );
	await page.keyboard.press( 'Escape' );
	await page.waitForSelector( '#wk-reading-mode', { state: 'detached' } );
} );


// The approval covers only completion marks, the review return anchor and
// narrow-sector labels. Exercise their geometry in both native reading skins.
for ( const skin of [ 'minerva', 'vector-2022' ] ) {
	test( skin + ': assessment returns to the revised result even after ranking changes and keeps extreme pie labels readable', async ( t ) => {
		const { page, settle } = await fixture( t, skin );
		const fs = require( 'node:fs' );
		const files = Object.fromEntries( [ 'assessment.js', 'assessment-model.js', 'argument-titles.js', 'assessment-controls.js', 'assessment-navigation.js', 'assessment-summary.js', 'assessment-chart.js' ].map( name =>
			[ name, fs.readFileSync( path.join( root, 'modules/assessment', name ), 'utf8' ) ] ) );
		const catalog = JSON.parse( fs.readFileSync( path.join( root, 'i18n/en.json' ), 'utf8' ) );
		await page.addStyleTag( { path: path.join( root, 'modules/assessment/assessment.css' ) } );
		await page.addStyleTag( { path: path.join( root, 'modules/assessment/hosted.css' ) } );
		await page.addStyleTag( { content: ':root { --color-base:#202122; --color-subtle:#54595d; --background-color-neutral:#eaecf0; } @media (prefers-color-scheme:dark) { :root { --color-base:#eaecf0; --color-subtle:#a2a9b1; --background-color-base:#202122; } body { background:#202122; color:#eaecf0; } } .cdx-button { box-sizing:border-box; border:1px solid; padding:.5em; font:inherit; }' } );
		await page.evaluate( ( { files, catalog } ) => {
			const cache = {};
			function load( name ) {
				if ( cache[ name ] ) return cache[ name ].exports;
				const module = cache[ name ] = { exports: {} };
				const req = key => load( key === 'ext.wikidebates.assessment.model' ? 'assessment-model.js' : key.replace( /^\.\//, '' ) );
				new Function( 'require', 'module', 'exports', files[ name ] )( req, module, module.exports );
				return module.exports;
			}
			const m = {};
			for ( const [ key, value ] of Object.entries( catalog ) ) {
				if ( key.startsWith( 'wk-assessment-' ) ) m[ key.slice( 'wk-assessment-'.length ) ] = value;
				if ( key.startsWith( 'wk-assessment-hosted-' ) ) m[ key.slice( 'wk-assessment-hosted-'.length ) ] = value;
			}
			Object.assign( m, { banner: ( s, n, total ) => s + ' ' + n + '/' + total, adviceIntro: m.adviceintro,
				noWeight: m.noweight, oneSide: m.oneside, notApplicable: m.notapplicable, hostedDetails: m.details,
				sideHeading: side => side, pointCount: n => n + ' points' } );
			const host = document.createElement( 'div' );
			let controller;
			function open() {
				if ( !Wikidebates.wkOpenReadingActivity( { title: 'Fixture', siblings: true, mount( target ) {
					target.append( host );
					if ( controller ) controller.resume();
				}, onClose( top ) { if ( controller ) controller.suspend( top ); } } ) ) {
					throw new Error( 'Cannot reopen fixture' );
				}
			}
			open();
			const click = ( key, choice = true ) => {
				const b = Array.from( host.querySelectorAll( choice ? '.wk-assessment-choice' : 'button' ) ).find( n => n.textContent === m[ key ] && !n.disabled );
				if ( !b ) throw new Error( 'Missing choice ' + key );
				b.click();
			};
			const weights = total => {
				const list = [];
				for ( const n of [ 12, 8, 6, 4, 2, 1 ] ) while ( total >= n ) { list.push( n ); total -= n; }
				return list.length ? list : [ 0 ];
			};
			const choices = { 0: [ 'unknown' ], 1: [ 'debatable', 'little' ], 2: [ 'founded', 'little' ],
				4: [ 'founded', 'some' ], 6: [ 'debatable', 'very' ], 8: [ 'founded', 'important' ], 12: [ 'founded', 'very' ] };
			function mount( pro, con ) {
				const args = [ [ 'pro', pro ], [ 'con', con ] ].flatMap( ( [ side, list ] ) => list.map( ( score, i ) => ( {
					id: side + '-' + i, side, label: 'Fixture ' + side + ' ' + i + ': a reasonably long argument title that wraps naturally',
					summary: 'Content', justifications: [], objections: [], score
				} ) ) );
				const data = { schemaVersion: 1, id: 'fixture', type: 'assessment', title: 'Fixture', prompt: 'Prompt',
					arguments: args.map( ( { score, ...arg } ) => arg ) };
				controller = load( 'assessment.js' ).mount( host, data, m, null, null, null, { hosted: true,
					setHeading: ( title, side, focus ) => Wikidebates.wkReadingSetActivityHeading( title, side, focus ),
					setSiblings: ( ...args ) => Wikidebates.wkReadingSetActivitySiblings( ...args ) } );
				for ( const arg of args ) for ( const key of choices[ arg.score ] ) click( key );
			}
			const scroller = () => document.getElementById( 'wk-reading-content' );
			const target = () => host.querySelector( '[data-wk-assessment-argument="pro-8"] .wk-assessment-review-link' );
			const location = () => ( {
				offset: target().getBoundingClientRect().top - scroller().getBoundingClientRect().top - scroller().clientTop,
				top: scroller().scrollTop,
				rank: Array.from( target().closest( 'ol' ).children ).indexOf( target().closest( 'li' ) ),
				focused: document.activeElement === target()
			} );
			let savedTarget,savedPie;
			window.assessmentFixture = {
				mount, click, location, open,
				rememberNodes() { savedTarget = target(); savedPie = host.querySelector( '.wk-assessment-share' ); },
				sameNodes() { return savedTarget === target() && savedPie === host.querySelector( '.wk-assessment-share' ); },
				close() { Wikidebates.wkCloseReadingMode(); },
				openReview() { target().click(); },
				mountAsync() {
					const data = { schemaVersion: 1, id: 'fixture', type: 'assessment', title: 'Fixture', prompt: 'Prompt',
						arguments: [ { id: 'async', side: 'pro', label: 'Long argument', page: 'Long argument' } ] };
					controller = load( 'assessment.js' ).mount( host, data, m, {
						display( target, page, parents, ready ) {
							window.finishAssessmentFragment = () => {
								target.innerHTML = '<div style="height:2000px">Long argument body</div>';
								ready();
							};
						}
					}, null, null, { hosted: true,
						setHeading: ( title, side, focus ) => Wikidebates.wkReadingSetActivityHeading( title, side, focus ),
						setSiblings: ( ...args ) => Wikidebates.wkReadingSetActivitySiblings( ...args ) } );
				},
				scroll( top ) { if ( top !== undefined ) scroller().scrollTop = top; return scroller().scrollTop; },
				positionReview() { scroller().scrollTop += location().offset - 140; return location(); },
				pie( pro, con ) { mount( weights( pro ), weights( con ) ); }
			};
			mount( [ 12, 12, 12, 0, 0, 0, 0, 0, 0, 0, 0, 0 ], Array( 8 ).fill( 0 ) );
		}, { files, catalog } );
		await settle();
		const before = await page.evaluate( () => assessmentFixture.positionReview() );
		assert.ok( before.top > 0 );
		assert.equal( before.rank, 8 );
		await page.evaluate( () => { assessmentFixture.rememberNodes(); assessmentFixture.close(); } );
		await page.waitForFunction( () => !Wikidebates.WK_READING.state._wkHistorySkipNextPop );
		await page.evaluate( () => assessmentFixture.open() );
		await settle();
		const reopenedSummary = await page.evaluate( () => assessmentFixture.location() );
		assert.ok( Math.abs( reopenedSummary.top - before.top ) <= 2, 'Closing and reopening the summary preserves its real scroll offset' );
		assert.equal( await page.evaluate( () => assessmentFixture.sameNodes() ), true, 'Closing and reopening retains both title and pie nodes' );
		await page.evaluate( () => { assessmentFixture.openReview(); assessmentFixture.click( 'results', false ); } );
		await settle();
		const unchanged = await page.evaluate( () => assessmentFixture.location() );
		assert.ok( Math.abs( unchanged.top - before.top ) <= 2, 'An unchanged review preserves scroll position' );
		assert.ok( unchanged.focused );
		assert.equal( await page.evaluate( () => assessmentFixture.sameNodes() ), true, 'Unchanged review reuses the rendered summary' );
		await page.evaluate( () => {
			assessmentFixture.openReview();
			assessmentFixture.click( 'founded' );
			assessmentFixture.click( 'very' );
		} );
		await settle();
		const revised = await page.evaluate( () => assessmentFixture.location() );
		assert.equal( revised.rank, 3, 'Changed score moves this argument in the sorted results' );
		assert.equal( await page.evaluate( () => assessmentFixture.sameNodes() ), false, 'A revised answer replaces the old summary nodes' );
		assert.ok( Math.abs( revised.offset - before.offset ) <= 2, 'The same argument stays at the same viewport offset' );
		assert.ok( revised.top < before.top && revised.focused );
		await page.evaluate( () => {
			assessmentFixture.mountAsync();
			finishAssessmentFragment();
			assessmentFixture.scroll( 812 );
		} );
		await settle();
		const argumentTop = await page.evaluate( () => assessmentFixture.scroll() );
		assert.equal( argumentTop, 812 );
		await page.evaluate( () => assessmentFixture.close() );
		await page.waitForFunction( () => !Wikidebates.WK_READING.state._wkHistorySkipNextPop );
		await page.evaluate( () => assessmentFixture.open() );
		assert.equal( await page.evaluate( () => assessmentFixture.scroll() ), 0, 'An unfinished fragment has not restored the offset yet' );
		// Closing the loading placeholder again must not discard the offset.
		await page.evaluate( () => assessmentFixture.close() );
		await page.waitForFunction( () => !Wikidebates.WK_READING.state._wkHistorySkipNextPop );
		await page.evaluate( () => { assessmentFixture.open(); finishAssessmentFragment(); } );
		await settle();
		assert.equal( await page.evaluate( () => assessmentFixture.scroll() ), argumentTop, 'Restore real scroll after delayed native content' );
		await page.evaluate( () => assessmentFixture.click( 'unknown' ) );
		await settle();
		assert.equal( await page.evaluate( () => assessmentFixture.scroll() ), 0, 'Normal progression still starts the summary at the top' );
		for ( const width of [ 280, 320, 390, 768 ] ) {
			await page.setViewportSize( { width, height: 700 } );
			for ( const colorScheme of [ 'light', 'dark' ] ) {
				await page.emulateMedia( { colorScheme } );
				for ( const [ pro, con ] of [ [ 1, 240 ], [ 240, 1 ], [ 1, 12 ], [ 12, 1 ], [ 2, 10 ], [ 10, 2 ], [ 1, 4 ], [ 4, 1 ], [ 1, 1 ], [ 1, 0 ], [ 0, 1 ], [ 0, 0 ] ] ) {
					await page.evaluate( ( [ pro, con ] ) => assessmentFixture.pie( pro, con ), [ pro, con ] );
					const geometry = await page.evaluate( () => {
						const pie = document.querySelector( '.wk-assessment-share' );
						if ( !pie ) return null;
						const p = pie.getBoundingClientRect();
						const leader = getComputedStyle( pie, '::before' );
						return {
							labels: Array.from( pie.querySelectorAll( '.wk-assessment-share-label' ), label => {
								const r = label.getBoundingClientRect(), style = getComputedStyle( label );
								const corners = [ [ r.left, r.top ], [ r.right, r.top ], [ r.left, r.bottom ], [ r.right, r.bottom ] ];
								return {
									side: label.classList.contains( 'is-pro' ) ? 'pro' : 'con', text: label.textContent,
									outside: label.classList.contains( 'wk-assessment-share-label--outside' ),
									above: r.bottom < p.top, visible: r.width > 0 && r.height > 0 && r.left >= 0 && r.right <= innerWidth,
									insideCircle: corners.every( ( [ x, y ] ) => Math.hypot( x - p.left - p.width / 2, y - p.top - p.height / 2 ) <= p.width / 2 + 1 ),
									center: Math.abs( ( r.left + r.right ) / 2 - p.left - p.width / 2 ) <= 1 &&
										Math.abs( ( r.top + r.bottom ) / 2 - p.top - p.height / 2 ) <= 1,
									color: style.color
								};
							} ),
							leader: { left: parseFloat( leader.left ), top: parseFloat( leader.top ), height: parseFloat( leader.height ),
								width: p.width, heightOfPie: p.height }
						};
					} );
					if ( pro + con === 0 ) { assert.equal( geometry, null ); continue; }
					assert.equal( geometry.labels.length, Number( pro > 0 ) + Number( con > 0 ) );
					for ( const label of geometry.labels ) {
						const pct = 100 * ( label.side === 'pro' ? pro : con ) / ( pro + con );
						assert.equal( label.text, Math.round( pct ) + ' %' );
						assert.ok( label.visible, JSON.stringify( { width, colorScheme, pro, con, label } ) );
						assert.equal( label.outside, pct <= 18 );
						if ( label.outside ) {
							assert.ok( label.above, 'Exterior labels must not overlap the circle' );
							assert.equal( label.color, colorScheme === 'dark' ? 'rgb(234, 236, 240)' : 'rgb(32, 33, 34)' );
							const l = geometry.leader;
							assert.ok( Math.abs( Math.hypot( l.left - l.width / 2, l.top + l.height - l.heightOfPie / 2 ) - l.width / 2 ) < 2, 'Leader ends on the sector arc' );
						} else {
							assert.ok( label.insideCircle );
							if ( pct === 100 ) assert.ok( label.center );
						}
					}
				}
			}
		}
	} );
}


test( 'native static help and citation popovers work without a tooltip script', async (t) => {
	const { page } = await fixture(t, 'vector');
	await page.addStyleTag({path:path.join(root,'modules/features/staticTooltips.css')});
	await page.evaluate(()=>{
		document.body.classList.add('skin-vector-2022');
		const container=document.createElement('div');
		container.id='native-static-help-fixture';
		container.innerHTML='<button id="native-help-button" class="wk-native-help-trigger" popovertarget="native-help">Help</button>'+
			'<span id="native-help" data-wk-popover="help" popover="auto"><a href="#help-link">Help link</a></span>'+
			'<sup class="reference wk-native-cite-ready"><a class="wk-native-cite-fallback" href="#cite_note-fixture">[1]</a>'+
			'<button id="native-cite-button" class="wk-native-cite-trigger" popovertarget="native-cite">[1]</button></sup>'+
			'<ol><li id="cite_note-fixture"><span id="native-cite" data-wk-popover="reference" popover="auto"><a href="#source">Source</a></span></li></ol>';
		document.body.appendChild(container);
	});
	const help=page.locator('#native-help'),cite=page.locator('#native-cite');
	assert.equal(await help.isVisible(),false);
	assert.equal(await cite.isVisible(),true,'Bibliography remains visible with closed popover');
	await page.locator('#native-help-button').focus();
	await page.keyboard.press('Enter');
	assert.equal(await help.evaluate(n=>n.matches(':popover-open')),true);
	await page.keyboard.press('Escape');
	assert.equal(await help.isVisible(),false);
	await page.locator('#native-cite-button').click();
	assert.equal(await cite.evaluate(n=>n.matches(':popover-open')),true);
	await page.keyboard.press('Escape');
	assert.equal(await cite.evaluate(n=>n.matches(':popover-open')),false);
	assert.equal(await cite.isVisible(),true);
	assert.equal(await page.locator('#native-cite a').count(),1);
});
