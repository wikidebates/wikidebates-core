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

async function sample(browser, options, context, round) {
	const page = await context.newPage();
	let readRequests=0;
	page.on('request', request=>{
		const url=new URL(request.url());
		if(url.searchParams.get('action')==='wikidebatesreading' ||
			(url.searchParams.get('action')==='parse'&&url.searchParams.has('page')))readRequests++;
	});
	await page.addInitScript(()=>{
		window.__wdProbe={lcp:null};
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
		const skin=await page.evaluate(()=>Array.from(document.body.classList).find(name=>/^skin-(vector(?:-2022|-legacy)?|minerva)$/.test(name)));
		if(!skin||(options.skin==='minerva'?skin!=='skin-minerva':!skin.startsWith('skin-vector')))throw new Error('Unexpected skin: '+skin);
		// Record a fixed observation window, not an unbounded network-idle wait.
		await page.waitForTimeout(1000);
		const measurements=await page.evaluate(()=>{
			const nav=performance.getEntriesByType('navigation')[0];
			const resources=performance.getEntriesByType('resource');
			const sum=(entries,key)=>entries.reduce((n,entry)=>n+(entry[key]||0),0);
			const paint=performance.getEntriesByName('first-contentful-paint')[0];
			const scripts=resources.filter(entry=>entry.initiatorType==='script'||entry.name.includes('/load.php'));
			return {
				ttfbMs:nav.responseStart,domContentLoadedMs:nav.domContentLoadedEventEnd,
				loadMs:nav.loadEventEnd,firstContentfulPaintMs:paint?paint.startTime:null,
				largestContentfulPaintMs:window.__wdProbe.lcp,
				documentTransferBytes:nav.transferSize,documentDecodedBytes:nav.decodedBodySize,
				resourceCount:resources.length,resourceTransferBytes:sum(resources,'transferSize'),
				scriptAndLoaderTransferBytes:sum(scripts,'transferSize'),
				readerState:window.mw?.loader?.getState?.('ext.wikidebates.reading.ui.'+(document.body.classList.contains('skin-minerva')?'minerva':'vector'))??null,
				wikitextState:window.mw?.loader?.getState?.('ext.wikidebates.common.wikitextParse')??null,
				assessmentRuntimeState:window.mw?.loader?.getState?.('ext.wikidebates.assessment.runtime')??null
			};
		});
		const headers={};
		for(const name of ['cache-control','cf-cache-status','age','x-cache','x-minerva-file-cache','x-minerva-file-cache-age']){
			const value=await response.headerValue(name);
			if(value!==null)headers[name]=value;
		}
		let firstArgument=null;
		if(options.argument){
			const target=page.locator('.argument-title:visible').filter({has:page.locator('a[href]')}).first();
			if(await target.count()){
				const before=readRequests;
				const start=performance.now();
				await target.click({timeout:5000});
				await page.locator('#wk-reading-content').waitFor({state:'visible',timeout:15000});
				await page.waitForFunction(()=>{const el=document.getElementById('wk-reading-content');return el&&!el.hasAttribute('aria-busy')&&el.childNodes.length>0;},{},{timeout:15000});
				firstArgument={readyMs:performance.now()-start,requests:readRequests-before,
					error:await page.locator('#wk-reading-content .wk-reading-retry').count()>0};
			}
		}
		return {round,browserCache:round===1?'fresh context':'same context',skin,headers,measurements,firstArgument};
	} finally { await page.close(); }
}

async function run(options){
	const { chromium } = require('playwright-core');
	const browser=await chromium.launch({executablePath:process.env.CHROMIUM_PATH||'/usr/bin/chromium',headless:true,args:['--no-sandbox']});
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
			return {schema:1,measuredAt:new Date().toISOString(),url:options.url,skin:options.skin,samples,
				note:'Anonymous browser samples, not field Core Web Vitals. LCP observed before interaction; resource timing may omit cross-origin transfer sizes. A warm browser context does not imply a server cache hit. First argument time includes click dispatch and UI rendering. No purge or cache bypass.'};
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
module.exports={parseOptions,run};
