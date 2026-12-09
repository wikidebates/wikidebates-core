'use strict';

// Offline read-only analysis of a single reviewed parallel trial.
// Do not use as proof of cache coverage or authority to activate a cron.
function summarizeCanary(beforeText, logText, afterText) {
	const type = 'wikidebates-parallel-backfill';
	const fail = (message) => { throw new Error(message); };
	const parse = (input) => {
		const rows = [];
		for (const line of input.split(/\r?\n/)) {
			// Child diagnostics are prefixed by the supervisor. Never echo them.
			if (!line.trimStart().startsWith('{')) { continue; }
			let row;
			try { row = JSON.parse(line); } catch { fail('Malformed JSON record'); }
			if (row && row.type === type) { rows.push(row); }
		}
		return rows;
	};
	const status = (input) => {
		const records = parse(input);
		if (records.length !== 1 || records[0].mode !== 'status' ||
			!Object.hasOwn(records[0], 'checkpoint')) { fail('Expected one status record'); }
		return records[0];
	};
	const before = status(beforeText);
	const after = status(afterText);
	const rows = parse(logText);
	const wiki = before.wiki;
	if (!['frwikidebates', 'enwikidebates'].includes(wiki) ||
		after.wiki !== wiki || rows.some(row => row.wiki !== wiki)) { fail('Mixed or unsupported wiki'); }
	const finals = rows.filter(row => row.mode === 'execute');
	if (finals.length !== 1 || rows.at(-1) !== finals[0]) { fail('Expected one final supervisor report'); }
	const end = finals[0], old = before.checkpoint, current = after.checkpoint;
	if (!current || !['paused', 'complete'].includes(end.state) ||
		current.state !== end.state || end.last_failure !== null || current.last_failure !== null ||
		!Number.isFinite(end.duration_seconds) || end.duration_seconds <= 0 ||
		current.contiguous_after !== end.contiguous_after ||
		current.high_watermark !== end.high_watermark ||
		!Array.isArray(current.lanes) || ![2, 3].includes(current.lanes.length) ||
		(current.pause_reason ?? null) !== (end.pause_reason ?? null)) {
		fail('No confirmed successful reviewed trial');
	}
	if (old !== null && !['complete', 'retired', 'paused'].includes(old.state)) {
		fail('Initial checkpoint is not a clean stopped state');
	}
	const resumed = old?.state === 'paused';
	if (resumed && (old.created_at !== current.created_at ||
		old.cache_signature !== current.cache_signature ||
		old.start_after !== current.start_after ||
		old.high_watermark !== current.high_watermark ||
		old.lanes?.length !== current.lanes.length ||
		old.contiguous_after > current.contiguous_after)) {
		fail('Resumed checkpoint identity or frontier changed');
	}
	const count = (value) => {
		if (!Number.isSafeInteger(value) || value < 0) { fail('Invalid counter'); }
		return value;
	};
	const delta = (key, phase = null) => {
		const read = (m) => count(phase ? m?.by_phase?.[phase]?.[key] :
			(key === 'deferred' ? (m?.[key] ?? 0) : m?.[key]));
		const finish = read(end.metrics);
		if (finish !== read(current.metrics)) { fail('Final counters differ from status'); }
		const value = finish - (resumed ? read(old.metrics) : 0);
		if (value < 0) { fail('Counter regressed'); }
		return value;
	};
	const counters = Object.fromEntries(['completed', 'skipped', 'deferred', 'queue_acknowledged',
		'cache_created', 'cache_reused'].map(key => [key, delta(key)]));
	const byPhase = Object.fromEntries(['vector', 'minerva', 'reading'].map(phase =>
		[phase, Object.fromEntries(['created', 'reused', 'skipped'].map(key => [key, delta(key, phase)]))]));
	for (const key of ['created', 'reused']) {
		if (Object.values(byPhase).reduce((sum, p) => sum + p[key], 0) !== counters['cache_' + key]) {
			fail('Phase counters inconsistent with total');
		}
	}
	const samples = rows.filter(row => row.mode === 'resources');
	if (!samples.length || samples.some(row => !Number.isInteger(row.permits) ||
		row.permits < 0 || row.permits > current.lanes.length)) { fail('Invalid or missing governor samples'); }
	const stats = (key) => {
		const values = samples.map(row => row[key]).filter(n => Number.isFinite(n) && n >= 0)
			.sort((a, b) => a - b);
		const percentile = (p) => values.length ? values[Math.ceil(values.length * p) - 1] : null;
		return { observed: values.length, missing: samples.length - values.length,
			min: values[0] ?? null, p50: percentile(0.5), p95: percentile(0.95),
			max: values.at(-1) ?? null };
	};
	const rate = n => Number((n * 60 / end.duration_seconds).toFixed(3));
	return {
		wiki, resumed, state: end.state, pause_reason: current.pause_reason ?? null,
		duration_seconds: end.duration_seconds, configured_workers: current.lanes.length,
		counters, by_phase: byPhase, historical_completed_per_min: rate(counters.completed),
		historical_processed_per_min: rate(counters.completed + counters.skipped + counters.deferred),
		cache_creations_per_min: rate(counters.cache_created),
		samples: samples.length, zero_permit_samples: samples.filter(row => row.permits === 0).length,
		non_200_samples: samples.filter(row => row.health_http !== 200).length,
		resources: Object.fromEntries(['permits', 'load_1m', 'available_mb', 'health_ms',
			'database_ms', 'fpm_active', 'fpm_idle', 'fpm_listen_queue'].map(key => [key, stats(key)])),
		note: 'Aggregate operations, not unique pages or coverage. Samples are not time-weighted; health URL is not representative visitor latency. No automatic activation decision.'
	};
}

function selfTest(summarize) {
	const type = 'wikidebates-parallel-backfill', wiki = 'frwikidebates';
	const row = (mode, rest) => ({type, wiki, mode, ...rest});
	const json = obj => JSON.stringify(obj);
	const metrics = n => ({completed:n,skipped:n,deferred:0,queue_acknowledged:n,
		cache_created:n*3,cache_reused:n*3,by_phase:Object.fromEntries(['vector','minerva','reading']
			.map(p=>[p,{created:n,reused:n,skipped:0}]))});
	const checkpoint = (n,state) => ({state,created_at:1,cache_signature:'fixture',start_after:0,
		high_watermark:100,contiguous_after:n,lanes:[{},{}],metrics:metrics(n),last_failure:null,
		pause_reason:state==='paused'?'stop-requested':null});
	const old=checkpoint(20,'paused'), after=checkpoint(30,'paused');
	const end=row('execute',{state:after.state,pause_reason:after.pause_reason,
		metrics:after.metrics,last_failure:null,duration_seconds:600,contiguous_after:30,high_watermark:100});
	const sample=row('resources',{permits:2,load_1m:1.2,available_mb:8000,health_http:200,health_ms:120,database_ms:3});
	const status=c=>json(row('status',{checkpoint:c}));
	const log=[json(sample),'[frwikidebates/lane-0] private fixture ignored',json({...sample,permits:0,health_ms:null}),json(end)].join('\n');
	const check=(value,label)=>{if(!value)throw Error('Self-test: '+label)};
	const result=summarize(status(old),log,status(after));
	check(result.counters.completed===10&&result.cache_creations_per_min===3,'resume delta');
	check(result.resources.health_ms.observed===1&&result.resources.health_ms.missing===1,'missing samples');
	check(result.zero_permit_samples===1&&result.resources.fpm_active.p95===null,'zero permits / absent FPM');
	check(!JSON.stringify(result).includes('private fixture'),'no diagnostic disclosure');
	check(summarize(status(checkpoint(500,'complete')),log,status(after)).counters.completed===30,'new cycle baseline');
	const rejects=(a,b,c,label)=>{let rejected=false;try{summarize(a,b,c)}catch{rejected=true}check(rejected,label)};
	rejects(status(old),log,status({...after,metrics:metrics(31)}),'counter mismatch');
	rejects(status(old),log,status({...after,cache_signature:'other'}),'changed signature');
	rejects(status(old),log,status({...after,lanes:[{},{},{}]}),'changed lanes');
	rejects(status(old),log.replace('frwikidebates','enwikidebates'),status(after),'mixed wiki');
	rejects(status(old),json(sample),status(after),'missing final');
	rejects(status(old),json(end),status(after),'missing samples');
	rejects(status(checkpoint(40,'paused')),log,status(after),'counter regression');
	rejects(status(old),log+'\n{bad json}',status(after),'corrupt input');
	return {passed:13};
}

if (require.main === module) {
	const fs = require('node:fs');
	try {
		const args = process.argv.slice(2);
		if (args.length === 1 && args[0] === '--self-test') {
			console.log(JSON.stringify(selfTest(summarizeCanary)));
		} else {
			if (args.length !== 3) { throw new Error('Usage: node summarizeReviewedCacheCanary.cjs BEFORE.json RUN.log AFTER.json'); }
			console.log(JSON.stringify(summarizeCanary(...args.map(path => fs.readFileSync(path, 'utf8'))), null, '\t'));
		}
	} catch (error) {
		console.error('Canary report rejected: ' + (error.code ? 'input file unavailable' : error.message));
		process.exitCode = 1;
	}
}
module.exports = { summarizeCanary, selfTest };
