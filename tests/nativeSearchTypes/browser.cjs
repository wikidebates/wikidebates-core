'use strict';

const assert = require( 'node:assert/strict' );
const fs = require( 'node:fs' );
const path = require( 'node:path' );
const { chromium } = require( 'playwright-core' );
const root = process.env.WD_CIRRUS_LAB;
const skin = process.env.WD_CIRRUS_SKIN;
const language = process.env.WD_CIRRUS_LANGUAGE;
const origin = 'http://127.0.0.1:8767';
const backend = 'WikidebatesTypedCirrusSearch';
const stage = process.argv[ 2 ];
assert.equal( process.env.GITHUB_ACTIONS, 'true' );
assert.ok( root && path.basename( root ).startsWith( 'wd-cirrus-type.' ) );
assert.equal( fs.readFileSync( path.join( root, '.disposable' ), 'utf8' ), 'disposable-search' );
assert.ok( [ 'vector-2022', 'minerva' ].includes( skin ) );
assert.ok( [ 'fr', 'en' ].includes( language ) );
assert.ok( [ 'initial', 'changed' ].includes( stage ) );
const mobile = skin === 'minerva';
const labels = {
	debate: language === 'fr' ? 'Débat' : 'Debate',
	argument: 'Argument',
	other: 'Page',
	help: language === 'fr' ? 'Aide' : 'Help',
	category: language === 'fr' ? 'Catégorie' : 'Category',
	project: 'Wikidebates'
};
const names = {
	all: language === 'fr' ? 'Tous' : 'All',
	debate: language === 'fr' ? 'Débats' : 'Debates',
	argument: 'Arguments',
	other: language === 'fr' ? 'Autres' : 'Other'
};
const base = { title: 'Special:Search', fulltext: '1', search: 'Wdtypefixture', profile: 'all',
	useskin: skin, limit: '5' };
const typed = type => type === 'all' ? {} : { srbackend: backend, wdtype: type };
const expected = new Map();
for ( let i = 1; i <= 7; i++ ) {
	for ( const type of [ 'debate', 'argument', 'ordinary' ] ) {
		expected.set( 'Wdtypefixture ' + type + ' ' + i, type === 'ordinary' ? labels.other : labels[ type ] );
	}
}
expected.set( 'Wdtypefixture misleading?', labels.other );
expected.set( labels.help + ':Wdtypefixture help', labels.help );
expected.set( labels.category + ':Wdtypefixture category', labels.category );
expected.set( labels.project + ':Wdtypefixture project', labels.project );

async function navigate( page, params = {}, absoluteUrl = null ) {
	const response = await page.goto( absoluteUrl || origin + '/index.php?' +
		new URLSearchParams( { ...base, ...params } ), { waitUntil: 'domcontentloaded' } );
	assert.equal( response.status(), 200 );
	assert.equal( new URL( page.url() ).origin, origin );
	assert.equal( await page.locator( '.errorbox, .mw-search-error' ).count(), 0, 'No backend errors: ' + page.url() );
}

async function rows( page ) {
	return page.locator( '.mw-search-result' ).evaluateAll( items => items.map( li => {
		const link = li.querySelector( '.mw-search-result-heading > a' );
		if ( !link ) throw new Error( 'Missing main link: ' + li.outerHTML );
		const url = new URL( link.href );
		const title = url.searchParams.get( 'title' ) || decodeURIComponent( url.pathname.split( '/wiki/' )[ 1 ] || '' );
		const label = li.querySelector( '.wk-native-search-type-label' );
		const copy = link.cloneNode( true );
		copy.querySelectorAll( '.wk-native-search-type-label' ).forEach( x => x.remove() );
		return { title: title.replaceAll( '_', ' ' ), label: label?.textContent.trim() || null,
			display: copy.textContent.trim(), href: link.getAttribute( 'href' ) };
	} ) );
}

async function total( page ) {
	const v = await page.locator( '[data-mw-num-results-total]' ).first().getAttribute( 'data-mw-num-results-total' );
	assert.ok( /^\d+$/.test( v ), 'Native result counter required' );
	return Number( v );
}

async function collect( page, type, enabled, extra = {} ) {
	await navigate( page, { ...typed( type ), ...extra } );
	const count = await total( page );
	const result = [];
	for ( let n = 0; n < 20; n++ ) {
		const batch = await rows( page );
		assert.ok( batch.length > 0 && batch.length <= 5, 'Native limit respected' );
		result.push( ...batch );
		if ( enabled ) {
			const nav = page.locator( '#wk-native-search-types' );
			assert.equal( await nav.locator( 'a' ).count(), 4 );
			assert.equal( await nav.locator( '[aria-current=page]' ).textContent(), names[ type ] );
			for ( const row of batch ) {
				assert.equal( row.label, expected.get( row.title ), 'Classification of ' + row.title );
				if ( [ labels.help, labels.category, labels.project ].includes( row.label ) ) {
					assert.ok( !row.display.startsWith( row.label + ':' ), 'No redundant prefix' );
				}
			}
			if ( n > 0 || type === 'other' ) {
				assert.equal( await page.locator( '#wk-native-search-selection' ).count(), 0 );
			}
		} else {
			assert.equal( await page.locator( '#wk-native-search-types, .wk-native-search-type-label' ).count(), 0 );
		}
		const next = page.locator( 'a.mw-nextlink' ).first();
		if ( !await next.count() ) break;
		const url = new URL( await next.getAttribute( 'href' ), origin );
		if ( type !== 'all' ) {
			assert.equal( url.searchParams.get( 'wdtype' ), type );
			assert.equal( url.searchParams.get( 'srbackend' ), backend );
		}
		assert.ok( Number( url.searchParams.get( 'offset' ) ) > 0 );
		await navigate( page, {}, url.href );
		assert.equal( await total( page ), count );
	}
	assert.equal( result.length, count, 'Pagination reaches the exact total' );
	assert.equal( new Set( result.map( r => r.title ) ).size, result.length, 'No duplicate across pages' );
	return result;
}

const sorted = rows => rows.map( r => r.title ).sort();

// Diagnostic timings only: shared CI runners and a small corpus cannot
// establish production latency. Alternate paired requests to reduce drift.
async function benchmark() {
	const samples = { baseline: [], all: [], debate: [], argument: [], other: [] };
	const url = type => origin + '/index.php?' + new URLSearchParams( {
		...base, profile: 'all', ...typed( type )
	} );
	const flag = path.join( root, 'filters' );
	const wasEnabled = fs.existsSync( flag );
	try {
		for ( let i = 0; i < 12; i++ ) {
			for ( const mode of ( i % 2 ? [ 'other', 'argument', 'debate', 'all', 'baseline' ] :
				[ 'baseline', 'all', 'debate', 'argument', 'other' ] ) ) {
				if ( mode === 'baseline' ) {
					fs.rmSync( flag, { force: true } );
				} else if ( !fs.existsSync( flag ) ) {
					fs.writeFileSync( flag, '1' );
				}
				const start = performance.now();
				const response = await fetch( url( mode === 'baseline' ? 'all' : mode ) );
				assert.equal( response.status, 200 );
				const html = await response.text();
				assert.equal( html.includes( 'id="wk-native-search-types"' ), mode !== 'baseline' );
				if ( i >= 2 ) samples[ mode ].push( performance.now() - start );
			}
		}
	} finally {
		if ( wasEnabled ) {
			fs.writeFileSync( flag, '1' );
		} else {
			fs.rmSync( flag, { force: true } );
		}
	}
	const report = Object.fromEntries( Object.entries( samples ).map( ( [ mode, values ] ) => {
		values.sort( ( a, b ) => a - b );
		return [ mode, { n: values.length, median_ms: ( values[ 4 ] + values[ 5 ] ) / 2,
			p95_ms: values[ Math.ceil( values.length * 0.95 ) - 1 ] } ];
	} ) );
	console.log( 'TYPE_SEARCH_TIMINGS ' + JSON.stringify( { language, skin, report } ) );
}


async function indexEvidence() {
	const response = await fetch( 'http://127.0.0.1:9200/_search?size=200' );
	assert.equal( response.status, 200 );
	const data = await response.json();
	const fixtures = data.hits.hits.map( h => h._source ).filter( h => /^Wdtypefixture /.test( h.title ) );
	assert.equal( fixtures.length, expected.size );
	for ( const doc of fixtures ) {
		const type = doc.namespace !== 0 || /ordinary|misleading/.test( doc.title ) ? 'other' :
			doc.title.includes( 'debate' ) ? 'debate' : 'argument';
		assert.equal( doc.wikidebates_type, type, 'Actual indexed field for ' + doc.title );
	}
	const changed = data.hits.hits.map( h => h._source ).find( h => h.title === 'Wdtypechange fixture' );
	assert.equal( changed?.wikidebates_type, stage === 'changed' ? 'argument' : 'debate' );
}

(async () => {
	await indexEvidence();
	const browser = await chromium.launch( { headless: true, args: [ '--no-sandbox' ] } );
	const context = await browser.newContext( {
		viewport: mobile ? { width: 390, height: 844 } : { width: 1280, height: 900 },
		isMobile: mobile, hasTouch: mobile
	} );
	try {
		await context.route( '**/*', route => {
			const url = new URL( route.request().url() );
			return /^https?:$/.test( url.protocol ) && url.origin !== origin ? route.abort() : route.continue();
		} );
		const page = await context.newPage();
		page.on( 'pageerror', error => console.error( 'Browser error:', error.message ) );
		if ( stage === 'changed' ) {
			for ( const type of [ 'debate', 'argument' ] ) {
				await navigate( page, { search: 'intitle:Wdtypechange', ...typed( type ) } );
				const found = await rows( page );
				assert.equal( found.length, type === 'argument' ? 1 : 0 );
				if ( found.length ) assert.equal( found[ 0 ].label, labels.argument );
			}
			console.log( 'PASS current indexed type after editing and reindexing' );
			return;
		}
		const before = await collect( page, 'all', false );
		assert.equal( before.length, expected.size );
		fs.writeFileSync( path.join( root, 'filters' ), '1', { flag: 'wx', mode: 0o600 } );
		const all = await collect( page, 'all', true );
		assert.deepEqual( all.map( r => r.href ), before.map( r => r.href ), 'All keeps native ranked links and order' );
		const debate = await collect( page, 'debate', true );
		const argument = await collect( page, 'argument', true );
		const other = await collect( page, 'other', true );
		assert.equal( debate.length, 7 );
		assert.equal( argument.length, 7 );
		assert.equal( other.length, 11 );
		assert.deepEqual( sorted( [ ...debate, ...argument, ...other ] ), sorted( all ), 'Filters partition all native results' );
		assert.ok( debate.every( r => r.label === labels.debate ) );
		assert.ok( argument.every( r => r.label === labels.argument ) );
		assert.ok( other.every( r => r.label !== labels.debate && r.label !== labels.argument ) );

		// Native namespace restriction must survive the content type.
		await navigate( page, { profile: 'advanced', ns12: '1', ...typed( 'other' ) } );
		assert.deepEqual( sorted( await rows( page ) ), [ labels.help + ':Wdtypefixture help' ] );
		await navigate( page, { profile: 'advanced', ns12: '1', ...typed( 'debate' ) } );
		assert.equal( ( await rows( page ) ).length, 0 );
		const emptyNav = page.locator( '#wk-native-search-types' );
		assert.equal( await emptyNav.locator( 'a' ).count(), 4, 'Filters remain available on empty results' );
		await emptyNav.getByRole( 'link', { name: names.all, exact: true } ).click();
		assert.equal( new URL( page.url() ).searchParams.get( 'wdtype' ), null );
		assert.equal( new URL( page.url() ).searchParams.get( 'srbackend' ), null );
		assert.equal( new URL( page.url() ).searchParams.get( 'ns12' ), '1' );
		assert.deepEqual( sorted( await rows( page ) ), [ labels.help + ':Wdtypefixture help' ] );

		// Test an actual native query operator and a redirect alias.
		await navigate( page, { search: 'intitle:Wdtypefixture intitle:argument', ...typed( 'argument' ) } );
		assert.equal( await total( page ), 7 );
		assert.ok( ( await rows( page ) ).every( r => r.label === labels.argument ) );
		await navigate( page, { search: 'Wdaliastest', ...typed( 'debate' ) } );
		assert.ok( ( await rows( page ) ).some( r => r.title === 'Wdtypefixture debate 1' && r.label === labels.debate ),
			'Canonical destination type on a redirect match' );

		// Use a normal profile (hybrid eligibility is unchanged for advanced queries).
		for ( const type of [ 'all', 'debate', 'argument', 'other' ] ) {
			await navigate( page, { profile: 'default', limit: '20', ...typed( type ) } );
			const panel = page.locator( '#wk-native-search-selection' );
			if ( type === 'other' ) {
				assert.equal( await panel.count(), 0 );
			} else {
				assert.equal( await panel.count(), 1, 'Expected hybrid panel: ' + type );
				const groups = await panel.locator( 'h3' ).allTextContents();
				assert.deepEqual( groups, type === 'all' ? [ names.debate, names.argument ] : [ names[ type ] ] );
			}
		}

		await navigate( page, { profile: 'advanced', ns0: '1', ns12: '1', ...typed( 'debate' ) } );
		await page.waitForFunction( () => window.mw && mw.loader.getState( 'ext.advancedSearch.init' ) === 'ready' );
		assert.equal( await page.locator( '#wk-native-search-types [aria-current=page]' ).textContent(), names.debate );
		const formData = await page.evaluate( () => {
			const form = document.getElementById( 'powersearch' ) || document.getElementById( 'search' );
			return Object.fromEntries( new FormData( form ) );
		} );
		assert.equal( formData.wdtype, 'debate' );
		assert.equal( formData.srbackend, backend );
		// Check real browser submission, not just serialized form state.
		const form = page.locator( 'form#powersearch, form#search' ).first();
		await Promise.all( [
			page.waitForNavigation( { waitUntil: 'domcontentloaded' } ),
			form.locator( 'button[type=submit], input[type=submit]' ).first().click()
		] );
		assert.equal( new URL( page.url() ).searchParams.get( 'wdtype' ), 'debate' );
		assert.equal( new URL( page.url() ).searchParams.get( 'srbackend' ), backend );
		assert.equal( new URL( page.url() ).searchParams.get( 'ns12' ), '1' );
		assert.ok( ( await rows( page ) ).every( r => r.label === labels.debate ) );
		const nav = page.locator( '#wk-native-search-types' );
		await nav.getByRole( 'link', { name: names.other, exact: true } ).click();
		assert.equal( new URL( page.url() ).searchParams.get( 'wdtype' ), 'other' );
		assert.equal( new URL( page.url() ).searchParams.get( 'ns12' ), '1' );
		assert.equal( new URL( page.url() ).searchParams.get( 'offset' ), null );
		await page.locator( '#wk-native-search-types [aria-current=page]' ).waitFor();
		const screenshot = process.env.WD_CIRRUS_SCREENSHOT;
		if ( screenshot ) await page.screenshot( { path: screenshot, fullPage: true } );

		const noJs = await browser.newContext( { javaScriptEnabled: false } );
		try {
			const plain = await noJs.newPage();
			await navigate( plain, typed( 'argument' ) );
			assert.equal( await plain.locator( '#wk-native-search-types a' ).count(), 4 );
			assert.ok( ( await rows( plain ) ).every( r => r.label === labels.argument ) );
		} finally {
			await noJs.close();
		}
		await benchmark();
		console.log( 'PASS real CirrusSearch / ' + language + ' / ' + skin +
			': indexed fields, exact native counts, partition, pagination, labels, alias, namespaces, advanced form, hybrid and no-JS' );
	} finally {
		await context.close();
		await browser.close();
	}
})().catch( error => {
	console.error( error );
	process.exitCode = 1;
});
