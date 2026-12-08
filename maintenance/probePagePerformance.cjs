'use strict';

// Deliberate, bounded anonymous browser measurement of a public page.
// No logins, edits, purges, cache-busting parameters or visitor telemetry.
// Run only on an explicitly selected URL, outside the normal CI suite.
const fs = require('node:fs');

function parseOptions(args) {
	const input = Object.create(null);
	for (const item of args) {
		const match = /^--(url|skin|out|rounds|argument)=(.+)$/.exec(item);
		if (!match || Object.hasOwn(input, match[1])) throw new Error('Use unique --url, --skin, --out, --rounds, --argument options.');
		input[match[1]] = match[2];
	}
	const url = new URL(input.url);
	const loopback = ['localhost', '127.0.0.1', '[::1]'].includes(url.hostname);
	if ((url.protocol !== 'https:' && !(url.protocol === 'http:' && loopback)) ||
		url.username || url.password || url.hash || url.search) throw new Error('A public canonical page URL without query or credentials is required.');
	const skin = input.skin || 'vector';
	if (!['vector', 'minerva'].includes(skin)) throw new Error('--skin must be vector or minerva.');
	const rounds = Number(input.rounds || 2);
	if (!Number.isInteger(rounds) || rounds < 1 || rounds > 3) throw new Error('--rounds must be 1..3.');
	const argument = input.argument || 'yes';
	if (!['yes', 'no'].includes(argument)) throw new Error('--argument must be yes or no.');
	return {url:url.href,skin,rounds,argument:argument==='yes',out:input.out||null};
}

// Core Web Vitals lab approximations: do not report these as field data.
function summarizeExperience( probe ) {
	const shifts = probe.shifts.slice().sort( ( a, b ) => a.startTime - b.startTime );
	let cls = 0, current = 0, first = null, previous = null;
	for ( const shift of shifts ) {
		if ( shift.hadRecentInput ) continue;
		if ( first === null || shift.startTime - previous >= 1000 || shift.startTime - first >= 5000 ) {
			first = shift.startTime;
			current = 0;
		}
		current += shift.value;
		previous = shift.startTime;
		cls = Math.max( cls, current );
	}
	const interactions = new Map();
	for ( const event of probe.events ) {
		if ( event.interactionId > 0 ) {
			interactions.set( event.interactionId, Math.max( interactions.get( event.interactionId ) || 0, event.duration ) );
		}
	}
	const durations = Array.from( interactions.values() ).sort( ( a, b ) => b - a );
	const count = Math.max( durations.length, probe.interactionCount || 0 );
	const index = Math.floor( count / 50 );
	return {
		cls: probe.clsSupported && !probe.truncated ? cls : null,
		interactionCount: probe.eventSupported && !probe.truncated ? count : null,
		observedInteractionCount: durations.length,
		inpEstimateMs: probe.eventSupported && !probe.truncated && index < durations.length ? durations[index] : null
	};
}

function requestKind( url, method, postData, origin ) {
	const parsed = new URL( url );
	if ( ![ 'http:', 'https:' ].includes( parsed.protocol ) ) return 'other';
	if ( parsed.origin !== origin ) return 'external';
	if ( /\/api\.php$/.test( parsed.pathname ) ) {
		const body = method === 'POST' && postData ? new URLSearchParams( postData ) : null;
		const action = parsed.searchParams.get( 'action' ) || body?.get( 'action' );
		if ( action === 'parse' ) return 'parse';
		if ( action === 'wikidebatesreading' ) return 'reading';
		return 'api';
	}
	if ( /\/rest\.php(?:\/|$)/.test( parsed.pathname ) ) return 'rest';
	return 'page-resource';
}

function assetKind( url, type ) {
	const parsed = new URL( url );
	if ( /\/load\.php$/.test( parsed.pathname ) ) {
		const only = parsed.searchParams.get( 'only' );
		if ( only === 'styles' ) return 'css';
		if ( only === 'scripts' ) return 'javascript';
	}
	if ( type === 'stylesheet' || type === 'css' || /\.css$/i.test( parsed.pathname ) ) return 'css';
	if ( type === 'script' || /\.(?:m?js)$/i.test( parsed.pathname ) ) return 'javascript';
	return 'other';
}

function summarizeAssets( resources, types, origin ) {
	const totals = { javascriptTransferBytes: 0, cssTransferBytes: 0, unknownAssetTransferCount: 0 };
	for ( const resource of resources ) {
		const kind = assetKind( resource.name, types.get( resource.name ) || resource.initiatorType );
		if ( kind === 'other' ) continue;
		// A zero on cross-origin Resource Timing is ambiguous (cache or TAO).
		if ( resource.transferSize === 0 && new URL( resource.name ).origin !== origin ) {
			totals.unknownAssetTransferCount++;
		}
		totals[kind + 'TransferBytes'] += resource.transferSize || 0;
	}
	return totals;
}

function requestSnapshot( counts ) {
	return {
		httpRequests: counts['page-resource'] + counts.external + counts.api + counts.parse + counts.reading + counts.rest,
		apiRequests: counts.api + counts.parse + counts.reading + counts.rest,
		parseRequests: counts.parse,
		readingRequests: counts.reading,
		externalRequests: counts.external
	};
}

async function sample(browser, options, context, round) {
	const page = await context.newPage();
	let readRequests=0;
	const origin = new URL( options.url ).origin;
	const counts = { 'page-resource': 0, external: 0, api: 0, parse: 0, reading: 0, rest: 0, other: 0 };
	const types = new Map();
	page.on('request', request=>{
		counts[requestKind( request.url(), request.method(), request.postData(), origin )]++;
		types.set( request.url(), request.resourceType() );
		const url = new URL( request.url() );
		if ( url.origin === origin && /\/api\.php$/.test( url.pathname ) ) {
			const body = request.method() === 'POST' && request.postData() ? new URLSearchParams( request.postData() ) : null;
			const action = url.searchParams.get( 'action' ) || body?.get( 'action' );
			if ( action === 'wikidebatesreading' || ( action === 'parse' && ( url.searchParams.has( 'page' ) || body?.has( 'page' ) ) ) ) readRequests++;
		}
	});
	await page.addInitScript(()=>{
		const probe = window.__wdProbe = { lcp: null, shifts: [], events: [], clsSupported: false, eventSupported: false, truncated: false, resourceBufferFull: false };
		performance.setResourceTimingBufferSize( 3000 );
		performance.addEventListener( 'resourcetimingbufferfull', () => { probe.resourceBufferFull = true; } );
		const collect = ( type, key, project, options = {} ) => {
			try {
				new PerformanceObserver( list => {
					for ( const entry of list.getEntries() ) {
						if ( probe[key].length >= 3000 ) { probe.truncated = true; break; }
						probe[key].push( project( entry ) );
					}
				} ).observe( { type, buffered: true, ...options } );
				return PerformanceObserver.supportedEntryTypes.includes( type );
			} catch ( _ ) { return false; }
		};
		probe.clsSupported = collect( 'layout-shift', 'shifts', entry => ( { startTime: entry.startTime, value: entry.value, hadRecentInput: entry.hadRecentInput } ) );
		probe.eventSupported = collect( 'event', 'events', entry => ( { interactionId: entry.interactionId, duration: entry.duration } ), { durationThreshold: 16 } );
		try{
			const observer=new PerformanceObserver(list=>{
				for(const entry of list.getEntries())window.__wdProbe.lcp=entry.startTime;
			});
			observer.observe({type:'largest-contentful-paint',buffered:true});
		}catch(_){}
	});
	try {
		const response=await page.goto(options.url,{waitUntil:'load',timeout:30000});
		if(!response||!response.ok()||new URL(page.url()).origin!==new URL(options.url).origin)throw new Error('Unverified navigation.');
		if((await response.headerValue('cf-mitigated'))==='challenge')throw new Error('Challenge page; stop without retries.');
		const skin=await page.evaluate(()=>{
			const classes = document.body.classList;
			return ['skin-minerva','skin-vector-2022','skin-vector-legacy','skin-vector'].find(name=>classes.contains(name));
		});
		if(!skin||(options.skin==='minerva'?skin!=='skin-minerva':!skin.startsWith('skin-vector')))throw new Error('Unexpected skin: '+skin);
		// Record a fixed observation window, not an unbounded network-idle wait.
		await page.waitForTimeout(1000);
		const snapshot = await page.evaluate(()=>{
			const nav=performance.getEntriesByType('navigation')[0];
			const resources=performance.getEntriesByType('resource');
			const sum=(entries,key)=>entries.reduce((n,entry)=>n+(entry[key]||0),0);
			const paint=performance.getEntriesByName('first-contentful-paint')[0];
			const scripts=resources.filter(entry=>entry.initiatorType==='script'||entry.name.includes('/load.php'));
			return { resources: resources.map( entry => ( { name: entry.name, initiatorType: entry.initiatorType, transferSize: entry.transferSize } ) ),
				probe: { ...window.__wdProbe, interactionCount: performance.interactionCount ?? null },
				measurements: {
				ttfbMs:nav.responseStart,domContentLoadedMs:nav.domContentLoadedEventEnd,
				loadMs:nav.loadEventEnd,firstContentfulPaintMs:paint?paint.startTime:null,
				largestContentfulPaintMs:window.__wdProbe.lcp,
				documentTransferBytes:nav.transferSize,documentDecodedBytes:nav.decodedBodySize,
				resourceCount:resources.length,resourceTransferBytes:sum(resources,'transferSize'),
				scriptAndLoaderTransferBytes:sum(scripts,'transferSize'),
				readerState:window.mw?.loader?.getState?.('ext.wikidebates.reading.ui.'+(document.body.classList.contains('skin-minerva')?'minerva':'vector'))??null,
				wikitextState:window.mw?.loader?.getState?.('ext.wikidebates.common.wikitextParse')??null,
				assessmentRuntimeState:window.mw?.loader?.getState?.('ext.wikidebates.assessment.runtime')??null
			} };
		});
		const measurements = { ...snapshot.measurements, ...summarizeAssets( snapshot.resources, types, origin ),
			...requestSnapshot( counts ), cls: summarizeExperience( snapshot.probe ).cls,
			resourceTimingTruncated: snapshot.probe.resourceBufferFull };
		const headers={};
		for(const name of ['cache-control','cf-cache-status','age','x-cache','x-minerva-file-cache','x-minerva-file-cache-age']){
			const value=await response.headerValue(name);
			if(value!==null)headers[name]=value;
		}
		let firstArgument=null;
		let interactionExperience = null;
		if(options.argument){
			// Click the visible link itself, not the potentially full-width title container.
			const target=page.locator('.argument-title:visible a[href]:visible').first();
			if(await target.count()){
				const before=readRequests;
				const beforeRequests = requestSnapshot( counts );
				const start=performance.now();
				await target.click({timeout:5000});
				await page.locator('#wk-reading-content').waitFor({state:'visible',timeout:15000});
				await page.waitForFunction(()=>{const el=document.getElementById('wk-reading-content');return el&&!el.hasAttribute('aria-busy')&&el.childNodes.length>0;},{},{timeout:15000});
				firstArgument={readyMs:performance.now()-start,requests:readRequests-before,
					error:await page.locator('#wk-reading-content .wk-reading-retry').count()>0};
				const afterRequests = requestSnapshot( counts );
				for ( const key of Object.keys( afterRequests ) ) firstArgument[key] = afterRequests[key] - beforeRequests[key];
				// Allow the next paint and Event Timing observer delivery.
				await page.waitForTimeout( 500 );
				interactionExperience = summarizeExperience( await page.evaluate( () => ( {
					...window.__wdProbe, interactionCount: performance.interactionCount ?? null
				} ) ) );
			}
		}
		return {round,browserCache:round===1?'fresh context':'same context',skin,headers,measurements,firstArgument,interactionExperience};
	} finally { await page.close(); }
}

async function run(options){
	// The repository's locked browser dependency lives under tests/.
	const { chromium } = require('../tests/node_modules/playwright-core');
	const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH||chromium.executablePath(),headless:true,args:['--no-sandbox']});
	try{
		const mobile=options.skin==='minerva';
		const context=await browser.newContext({
			viewport:mobile?{width:390,height:844}:{width:1280,height:800},
			isMobile:mobile,hasTouch:mobile,
			userAgent:mobile?'Mozilla/5.0 (Linux; Android 12; Mobile) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36':undefined
		});
		try{
			const samples=[];
			for(let round=1;round<=options.rounds;round++){
				samples.push(await sample(browser,options,context,round));
				if(round<options.rounds)await new Promise(resolve=>setTimeout(resolve,1500));
			}
			return {schema:2,measuredAt:new Date().toISOString(),url:options.url,skin:options.skin,browserVersion:browser.version(),viewport:mobile?{width:390,height:844}:{width:1280,height:800},samples,
				note:'Anonymous bounded lab samples, not field Core Web Vitals. LCP and initial CLS observed before interaction; INP estimate covers observed interactions only (null when unavailable). Request-event counts include cached logical loads, redirects and external HTTP(S) resources; they are not a wire-level count; API counts cover same-origin api.php/rest.php. Asset transfer sizes are observed Resource Timing bytes including headers, zero may mean cache or unavailable cross-origin timing. Browser-cache temperature is not server-cache temperature. No purge or cache bypass.'};
		}finally{await context.close();}
	}finally{await browser.close();}
}

if(require.main===module){
	(async()=>{
		const options=parseOptions(process.argv.slice(2));
		const result=await run(options);
		const output=JSON.stringify(result,null,2)+'\n';
		if(options.out)fs.writeFileSync(options.out,output,{mode:0o600});
		process.stdout.write(output);
	})().catch(error=>{console.error(error.message);process.exitCode=1;});
}
module.exports={parseOptions,run,summarizeExperience,requestKind,assetKind,summarizeAssets,requestSnapshot};
