'use strict';

// Offline read-only analysis of a single reviewed parallel trial.
// Do not use as proof of cache coverage or authority to activate a cron.
function summarizeCanary(beforeText, logText, afterText, cursorBeforeText, cursorAfterText) {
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
	if (!current || !['paused', 'complete', 'trial-ended'].includes(end.state) ||
		current.state !== end.state || end.last_failure !== null || current.last_failure !== null ||
		!Number.isFinite(end.duration_seconds) || end.duration_seconds <= 0 ||
		current.contiguous_after !== end.contiguous_after ||
		current.high_watermark !== end.high_watermark ||
		!Array.isArray(current.lanes) || current.lanes.length < 2 || current.lanes.length > 16 ||
		(current.pause_reason ?? null) !== (end.pause_reason ?? null)) {
		fail('No confirmed successful reviewed trial');
	}
	// Recognize an explicit collected trial, not a successful historical sweep.
	const trialEnded = (c) => {
		if (!c || c.state !== 'trial-ended' || c.trial !== true ||
			c.stop_requested !== true || c.desired_workers !== 0 ||
			c.last_failure !== null || !Number.isSafeInteger(c.trial_ended_at) ||
			!Number.isSafeInteger(c.created_at) || c.created_at < 1 ||
			c.trial_ended_at < c.created_at || !Number.isSafeInteger(c.start_after) ||
			c.start_after < 0 || !Number.isSafeInteger(c.high_watermark) ||
			!Array.isArray(c.lanes) || c.lanes.length < 2 || c.lanes.length > 16 ||
			(Object.hasOwn(c, 'trial_cursor_before') && (!Number.isSafeInteger(c.trial_cursor_before) ||
				c.trial_cursor_before < 0 || c.start_after !== 0))) {
			fail('Malformed collected trial');
		}
		let previous = c.start_after;
		for (const lane of c.lanes) {
			if (!lane || lane.start !== previous || !Number.isSafeInteger(lane.end) ||
				lane.end <= lane.start || !Number.isSafeInteger(lane.after) ||
				lane.after < lane.start || lane.after > lane.end ||
				typeof lane.done !== 'boolean' || (lane.done && lane.after !== lane.end)) {
				fail('Malformed collected trial lanes');
			}
			previous = lane.end;
		}
		const first = c.lanes.find(lane => !lane.done);
		const frontier = first ? first.after : previous;
		const reason = first ? (c.pause_reason ?? 'stop-requested') : 'range-exhausted';
		if (previous !== c.high_watermark || frontier !== c.contiguous_after ||
			!['range-exhausted', 'graph-deferred', 'stop-requested'].includes(reason) ||
			c.trial_end_reason !== reason ||
			(c.pause_reason != null && !['graph-deferred', 'stop-requested'].includes(c.pause_reason))) {
			fail('Inconsistent collected trial frontier or reason');
		}
	};
	const scopeOf = c => {
		if (!Object.hasOwn(c, 'historical_scope')) { return 'all'; }
		if (c.historical_scope !== 'main-v1' ||
			(!Object.hasOwn(c, 'trial_cursor_before') && !Object.hasOwn(c, 'reconstruction_cursor_before'))) {
			fail('Malformed historical scan scope');
		}
		return 'main-v1';
	};
	const historicalScope = scopeOf(current);
	if ((end.historical_scope ?? 'all') !== historicalScope) {
		fail('Historical scope differs from checkpoint');
	}
	if (old !== null) { scopeOf(old); }
	const explicitRegime = end.regime != null || end.active_ceiling != null || end.lane_count != null;
	const ceiling = explicitRegime ? end.active_ceiling : current.lanes.length;
	if (explicitRegime ? (!['maintenance', 'massive'].includes(end.regime) ||
		end.lane_count !== current.lanes.length || !Number.isInteger(ceiling) || ceiling < 2 ||
		ceiling > current.lanes.length || (end.regime === 'maintenance' && ceiling > 3) ||
		(end.regime === 'massive' && current.state !== 'trial-ended')) : ![2, 3].includes(ceiling)) {
		fail('Invalid reviewed regime or active ceiling');
	}
	if (current.state === 'trial-ended') {
		trialEnded(current);
		if (end.trial !== true || end.stop_requested !== true ||
			end.trial_end_reason !== current.trial_end_reason || old === null ||
			(end.trial_cursor_before ?? null) !== (current.trial_cursor_before ?? null) ||
			(end.start_after != null && end.start_after !== current.start_after) ||
			(Object.hasOwn(current, 'trial_cursor_before') && end.start_after !== 0)) {
			fail('Unconfirmed explicit trial termination');
		}
	} else if (current.trial != null || end.trial === true ||
		current.trial_end_reason != null || end.trial_end_reason != null ||
		current.trial_cursor_before != null || end.trial_cursor_before != null) {
		fail('Trial cannot be reported as a historical sweep');
	}
	if (old?.state === 'trial-ended') {
		trialEnded(old);
		if (!Number.isSafeInteger(current.created_at) ||
			current.created_at < old.trial_ended_at ||
			(current.state === 'trial-ended' && current.trial_ended_at <= old.trial_ended_at)) {
			fail('Replayed or overlapping collected trial');
		}
	}
	if (old !== null && !['complete', 'retired', 'paused', 'trial-ended'].includes(old.state)) {
		fail('Initial checkpoint is not a clean stopped state');
	}
	const resumed = old?.state === 'paused';
	if (resumed && ((old.trial ?? false) !== (current.trial ?? false) ||
		old.created_at !== current.created_at ||
		old.cache_signature !== current.cache_signature || scopeOf(old) !== historicalScope ||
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
	// Only the collected supervisor can reconcile private per-page events.
	// Older runs and interrupted measurements must never look like zero work.
	let pageMeasurements = {status:'not-observed'};
	if (end.page_measurements != null) {
		const m = end.page_measurements;
		if (current.state !== 'trial-ended' || !m || typeof m !== 'object' ||
			m.scope !== 'supervisor-session') { fail('Invalid distinct-page measurement scope'); }
		if (m.status === 'unavailable') {
			const reasons = ['oversized-worker-output','incomplete-page-event','measurement-budget-exceeded',
				'invalid-page-event','invalid-queue-event','unknown-worker','invalid-lane-event',
				'uncollected-worker-output','journal-event-mismatch','journal-lane-mismatch'];
			if (!reasons.includes(m.reason) || Object.keys(m).length !== 3) {
				fail('Malformed unavailable page measurement');
			}
			pageMeasurements = {status:m.status,scope:m.scope,reason:m.reason};
		} else if (m.status === 'reconciled') {
			const keys = ['completed','skipped','deferred','queue_acknowledged'];
			if (!m.operations || Object.keys(m.operations).length !== keys.length ||
				keys.some(k => count(m.operations[k]) !== counters[k])) {
				fail('Page observations do not reconcile with checkpoint delta');
			}
			const events = count(m.events), processed = count(m.unique_processed_pages),
				prepared = count(m.unique_prepared_pages), historical = count(m.unique_historical_pages),
				direct = count(m.unique_direct_queue_pages), both = count(m.unique_both_sources);
			const historicalOperations = counters.completed + counters.skipped + counters.deferred;
			const directOperations = events - historicalOperations;
			if (events > 200000 || historical !== historicalOperations ||
				directOperations < 0 || directOperations > counters.queue_acknowledged ||
				counters.queue_acknowledged - directOperations > counters.completed ||
				direct > directOperations || (directOperations > 0) !== (direct > 0) ||
				both > Math.min(historical,direct) || processed !== historical + direct - both ||
				prepared < Math.max(counters.completed,direct) ||
				prepared > Math.min(processed,counters.completed + direct) ||
				prepared < counters.completed + direct - both) {
				fail('Inconsistent distinct-page measurement');
			}
			pageMeasurements = {status:m.status,scope:m.scope,events,operations:Object.fromEntries(keys.map(k=>[k,m.operations[k]])),
				unique_processed_pages:processed,unique_prepared_pages:prepared,
				unique_historical_pages:historical,unique_direct_queue_pages:direct,unique_both_sources:both};
		} else { fail('Unknown page measurement status'); }
	}
	const samples = rows.filter(row => row.mode === 'resources');
	// A histogram alone cannot distinguish samples from different trials.
	// Use a non-secret fingerprint of the private journal session and a
	// strictly ordered sample sequence. Legacy logs remain identifiable.
	const sessionField = 'trial_session_fingerprint';
	const indexField = 'trial_sample_index';
	const fingerprintValid = value => typeof value === 'string' && /^[a-f0-9]{64}$/.test(value);
	const sessionObserved = Object.hasOwn(current, sessionField) || rows.some(row =>
		Object.hasOwn(row, sessionField) || Object.hasOwn(row, indexField));
	let trialSession = {status: 'not-observed'};
	if (sessionObserved) {
		const fingerprint = current[sessionField];
		if (current.state !== 'trial-ended' || !fingerprintValid(fingerprint) ||
			end[sessionField] !== fingerprint || Object.hasOwn(end, indexField) ||
			old?.[sessionField] === fingerprint || !samples.length ||
			samples.some((row, i) => row[sessionField] !== fingerprint || row[indexField] !== i + 1)) {
			fail('Trial session or resource sample sequence mismatch');
		}
		trialSession = {status: 'matched', samples: samples.length};
	}
	if (!samples.length || samples.some(row => !Number.isInteger(row.permits) ||
		row.permits < 0 || row.permits > ceiling || (explicitRegime &&
			(row.regime !== end.regime || row.lane_count !== end.lane_count || row.active_ceiling !== ceiling)))) {
		fail('Invalid or missing governor samples');
	}
	// The collected summary must reconcile with the actual resource
	// records, not just the requested ceiling. Old logs remain readable
	// but lack evidence of continuous CPU envelope checking.
	let trialResources = {status: 'not-observed'};
	const resourceSummary = end.trial_resource_measurements;
	const sampledCpu = samples.some(row => Object.hasOwn(row, 'cpu_capacity') ||
		Object.hasOwn(row, 'cpu_envelope_healthy'));
	if (current.state === 'trial-ended' && (sampledCpu || resourceSummary != null)) {
		if (!resourceSummary || Object.keys(resourceSummary).length !== 6 ||
			resourceSummary.counts_are_not_time_weighted !== true ||
			count(resourceSummary.samples) !== samples.length ||
			!Array.isArray(resourceSummary.permit_sample_counts) ||
			resourceSummary.permit_sample_counts.length !== ceiling + 1 ||
			typeof resourceSummary.cpu_envelope_lost !== 'boolean') {
			fail('Missing or malformed collected trial resource summary');
		}
		const histogram = Array(ceiling + 1).fill(0);
		let cpuMinimum = null, cpuLost = false;
		for (const row of samples) {
			if (!Object.hasOwn(row, 'cpu_capacity') ||
				!(row.cpu_capacity === null || (Number.isSafeInteger(row.cpu_capacity) && row.cpu_capacity > 0)) ||
				typeof row.cpu_envelope_healthy !== 'boolean' ||
				(!row.cpu_envelope_healthy && row.permits !== 0) ||
				(end.regime === 'massive' && row.cpu_envelope_healthy &&
					(row.cpu_capacity === null || row.cpu_capacity < ceiling + 3)) ||
				(end.regime !== 'massive' && (row.cpu_capacity !== null || !row.cpu_envelope_healthy))) {
				fail('Invalid CPU envelope observation');
			}
			histogram[row.permits]++;
			if (row.cpu_capacity !== null) {
				cpuMinimum = cpuMinimum === null ? row.cpu_capacity : Math.min(cpuMinimum, row.cpu_capacity);
			}
			cpuLost ||= !row.cpu_envelope_healthy;
		}
		const peak = histogram.findLastIndex(n => n > 0);
		if (histogram.some((n, i) => count(resourceSummary.permit_sample_counts[i]) !== n) ||
			resourceSummary.peak_sampled_permits !== peak ||
			resourceSummary.minimum_observed_cpu_capacity !== cpuMinimum ||
			resourceSummary.cpu_envelope_lost !== cpuLost) {
			fail('Resource samples do not reconcile with collected summary');
		}
		trialResources = {status: 'reconciled', samples: samples.length,
			permit_sample_counts: histogram, peak_sampled_permits: peak,
			ceiling_samples: histogram[ceiling], minimum_observed_cpu_capacity: cpuMinimum,
			cpu_envelope_lost: cpuLost, counts_are_not_time_weighted: true};
	} else if (resourceSummary != null) {
		fail('Trial resource summary outside a collected trial');
	}
	const stats = (key, read = row => row[key]) => {
		const values = samples.map(read).filter(n => Number.isFinite(n) && n >= 0)
			.sort((a, b) => a - b);
		const percentile = (p) => values.length ? values[Math.ceil(values.length * p) - 1] : null;
		return { observed: values.length, missing: samples.length - values.length,
			min: values[0] ?? null, p50: percentile(0.5), p95: percentile(0.95),
			max: values.at(-1) ?? null };
	};
	// Daily preview may simulate advancing last_page_id; only start_after
	// is the independently observed persisted cursor. Capture both previews
	// outside the supervisor, within the same protected measurement window.
	let cursorObservation = { status: 'not-observed' };
	if (cursorBeforeText !== undefined || cursorAfterText !== undefined) {
		if (typeof cursorBeforeText !== 'string' || typeof cursorAfterText !== 'string' ||
			current.state !== 'trial-ended') { fail('Expected two daily cursor previews for a collected trial'); }
		const observedCursor = input => {
			let record;
			try { record = JSON.parse(input); } catch { fail('Invalid daily cursor preview'); }
			if (!record || record.type !== 'wikidebates-daily-cache-preparation' ||
				record.wiki !== wiki || record.mode !== 'preview' || record.limit !== 1 ||
				record.queue_processed !== 0 || record.queue_acknowledged !== 0 ||
				record.queue_discarded_deleted !== 0 || !Number.isSafeInteger(record.start_after) ||
				record.start_after < 0) { fail('Invalid daily cursor preview'); }
			return record.start_after;
		};
		const beforeCursor = observedCursor(cursorBeforeText);
		const afterCursor = observedCursor(cursorAfterText);
		const expectedCursor = current.trial_cursor_before ?? current.start_after;
		if (beforeCursor !== expectedCursor || afterCursor !== beforeCursor) {
			fail('Ordinary cursor differs from trial start or changed during measurement');
		}
		cursorObservation = { status: 'unchanged-at-observation', before: beforeCursor, after: afterCursor,
			trial_start: current.start_after, expected_ordinary_cursor: expectedCursor };
	}
	const rate = n => Number((n * 60 / end.duration_seconds).toFixed(3));
	return {
		wiki, resumed, state: end.state, trial: current.trial === true,
		trial_end_reason: current.trial_end_reason ?? null, pause_reason: current.pause_reason ?? null,
		duration_seconds: end.duration_seconds, configured_workers: current.lanes.length,
		regime: end.regime ?? 'legacy-reviewed', active_ceiling: ceiling,
		full_sweep_trial: Object.hasOwn(current, 'trial_cursor_before'), historical_scope: historicalScope,
		counters, by_phase: byPhase, ordinary_cursor: cursorObservation,
		page_measurements: pageMeasurements,
		trial_resource_measurements: trialResources,
		trial_session: trialSession,
		unique_prepared_per_min: pageMeasurements.status === 'reconciled' ? rate(pageMeasurements.unique_prepared_pages) : null,
		historical_completed_per_min: rate(counters.completed),
		historical_processed_per_min: rate(counters.completed + counters.skipped + counters.deferred),
		cache_creations_per_min: rate(counters.cache_created),
		samples: samples.length, zero_permit_samples: samples.filter(row => row.permits === 0).length,
		historical_permit_capacity: stats('permits', row => Math.max(0, row.permits - 1)),
		non_200_samples: samples.filter(row => row.health_http !== 200).length,
		resources: Object.fromEntries(['permits', 'load_1m', 'available_mb', 'health_ms',
			'database_ms', 'fpm_active', 'fpm_idle', 'fpm_listen_queue'].map(key => [key, stats(key)])),
		note: 'Operation counters are distinct from reconciled per-session page counts; neither proves cache coverage. Do not sum unique pages across resumed sessions. Samples are not time-weighted; health URL is not representative visitor latency. Reviewed supervisor reserves one permit for the edit queue; historical permit capacity is not utilization. Optional independent daily previews attest only observed cursor equality; exclude concurrent historical scans and verify cron resumption separately. No automatic activation decision.'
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
	let passed = 0;
	const check=(value,label)=>{if(!value)throw Error('Self-test: '+label);passed++;};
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
	// New trial logs must be independently identifiable as collected trials.
	const trial = {...checkpoint(30,'trial-ended'), trial:true, stop_requested:true,
		desired_workers:0, trial_ended_at:601, trial_end_reason:'stop-requested',
		lanes:[{start:0,end:50,after:30,done:false},{start:50,end:100,after:60,done:false}]};
	const final = {...end,state:trial.state,trial:true,stop_requested:true,
		pause_reason:null,trial_end_reason:trial.trial_end_reason};
	const trialLog = [json(sample),json({...sample,permits:0}),json(final)].join('\n');
	const prior = checkpoint(500,'complete');
	const trialResult = summarize(status(prior),trialLog,status(trial));
	check(trialResult.trial && trialResult.trial_end_reason==='stop-requested' &&
		trialResult.counters.completed===30 && trialResult.historical_permit_capacity.max===1,
		'collected trial with one historical permit');
	const nextTrial = {...trial,created_at:602,trial_ended_at:1202};
	check(summarize(status(trial),trialLog,status(nextTrial)).counters.completed===30,'new trial after collected trial');
	rejects(status(trial),trialLog,status(trial),'replayed terminal checkpoint');
	rejects(status(trial),trialLog,status({...nextTrial,created_at:600}),'overlapping trial');
	rejects(status(prior),trialLog,status({...trial,created_at:602}),'end before creation');
	rejects(status(null),trialLog,status(trial),'trial cannot start without predecessor');
	rejects(status(old),trialLog,status(trial),'ordinary paused sweep cannot become trial');
	rejects(status(prior),trialLog,status({...trial,trial:false}),'missing trial marker');
	rejects(status(prior),trialLog,status({...trial,desired_workers:1}),'trial with outstanding permits');
	rejects(status(prior),trialLog,status({...trial,stop_requested:false}),'trial without stop');
	rejects(status(prior),trialLog.replace('"trial_end_reason":"stop-requested"','"trial_end_reason":"range-exhausted"'),status(trial),'mismatched final reason');
	rejects(status(prior),trialLog,status({...trial,lanes:[trial.lanes[0],{...trial.lanes[1],start:51}]}),'noncontiguous lanes');
	rejects(status(prior),trialLog,status({...trial,trial_end_reason:'range-exhausted'}),'unfinished trial falsely exhausted');
	rejects(status(prior),log,status({...after,trial:true}),'trial misclassified as paused sweep');
	const exhausted = {...trial,contiguous_after:100,trial_end_reason:'range-exhausted',
		lanes:trial.lanes.map(lane=>({...lane,after:lane.end,done:true}))};
	const exhaustedLog = [json(sample),json({...final,contiguous_after:100,trial_end_reason:'range-exhausted'})].join('\n');
	check(summarize(status(prior),exhaustedLog,status(exhausted)).trial_end_reason==='range-exhausted','fully exhausted trial remains trial');
	const graph = {...trial,pause_reason:'graph-deferred',trial_end_reason:'graph-deferred'};
	const graphLog = [json(sample),json({...final,pause_reason:'graph-deferred',trial_end_reason:'graph-deferred'})].join('\n');
	check(summarize(status(prior),graphLog,status(graph)).trial_end_reason==='graph-deferred','graph-interrupted collected trial');
	const cursor = (start, overrides = {}) => json({type:'wikidebates-daily-cache-preparation',
		wiki,mode:'preview',limit:1,start_after:start,last_page_id:start+7,
		queue_processed:0,queue_acknowledged:0,queue_discarded_deleted:0,...overrides});
	const withCursor = (a,b) => summarize(status(prior),trialLog,status(trial),a,b);
	check(trialResult.ordinary_cursor.status==='not-observed','no cursor attestation without previews');
	check(withCursor(cursor(0),cursor(0,{last_page_id:19})).ordinary_cursor.status===
		'unchanged-at-observation','preview frontier is not persisted cursor');
	const rejectsCursor = (a,b,label) => {
		let rejected=false;try{withCursor(a,b)}catch{rejected=true}check(rejected,label);
	};
	rejectsCursor(cursor(0),cursor(1),'changed ordinary cursor');
	rejectsCursor(cursor(1),cursor(1),'cursor differs from trial start');
	rejectsCursor(cursor(0),undefined,'missing second cursor');
	rejectsCursor(cursor(0),cursor(0,{mode:'execute'}),'execution is not passive preview');
	rejectsCursor(cursor(0),cursor(0,{wiki:'enwikidebates'}),'mixed cursor wiki');
	rejectsCursor(cursor(0,{queue_processed:1}),cursor(0),'queue activity in preview');
	rejectsCursor(cursor(0),'{bad json}','invalid cursor input');
	const wide = {...trial, trial_cursor_before:103,
		lanes:Array.from({length:10},(_,i)=>({start:i*10,end:(i+1)*10,after:i*10,done:false})),
		contiguous_after:0};
	const wideFields = {regime:'massive',lane_count:10,active_ceiling:9};
	const wideEnd = {...final,...wideFields,contiguous_after:0,start_after:0,trial_cursor_before:103};
	const wideSample = {...sample,...wideFields,permits:9};
	const wideLog = [json(wideSample),json(wideEnd)].join('\n');
	const wideResult = summarize(status(prior),wideLog,status(wide),cursor(103),cursor(103));
	check(wideResult.full_sweep_trial && wideResult.active_ceiling===9 &&
		wideResult.configured_workers===10 && wideResult.historical_permit_capacity.max===8 &&
		wideResult.ordinary_cursor.expected_ordinary_cursor===103,'full trial and independent active ceiling');
	rejects(status(prior),[json({...wideSample,permits:10}),json(wideEnd)].join('\n'),status(wide),
		'permit above active ceiling');
	rejects(status(prior),[json({...wideSample,regime:'maintenance'}),json(wideEnd)].join('\n'),status(wide),
		'resource regime mismatch');
	rejects(status(prior),[json(wideSample),json({...wideEnd,trial_cursor_before:104})].join('\n'),status(wide),
		'final ordinary cursor mismatch');
	rejects(status(prior),[json(wideSample),json({...wideEnd,start_after:1})].join('\n'),status(wide),
		'full trial origin must be zero');
	rejects(status(prior),wideLog,status({...wide,trial_cursor_before:-1}),'invalid full trial cursor');
	let wrongCursor=false;
	try{summarize(status(prior),wideLog,status(wide),cursor(0),cursor(0))}catch{wrongCursor=true}
	check(wrongCursor,'full trial scan origin is not ordinary cursor');
	const scopedWide = {...wide,historical_scope:'main-v1'};
	const scopedEnd = {...wideEnd,historical_scope:'main-v1'};
	const scopedLog = [json(wideSample),json(scopedEnd)].join('\n');
	check(summarize(status(prior),scopedLog,status(scopedWide)).historical_scope==='main-v1',
		'Report the exact scoped historical population');
	rejects(status(prior),wideLog,status(scopedWide),'Missing main scope in supervisor final');
	rejects(status(prior),scopedLog,status(wide),'Scope cannot be invented by supervisor final');
	rejects(status(prior),scopedLog,status({...scopedWide,historical_scope:'unknown'}),'Unknown scope');
	const measurement = {status:'reconciled',scope:'supervisor-session',events:70,
		operations:{completed:30,skipped:30,deferred:0,queue_acknowledged:30},
		unique_processed_pages:64,unique_prepared_pages:34,unique_historical_pages:60,
		unique_direct_queue_pages:7,unique_both_sources:3};
	const measuredLog = m => [json(wideSample),json({...wideEnd,page_measurements:m})].join('\n');
	const measured = summarize(status(prior),measuredLog(measurement),status(wide));
	check(measured.page_measurements.unique_prepared_pages===34 && measured.unique_prepared_per_min===3.4,
		'Unique prepared rate deduplicates historical and queue events');
	check(wideResult.page_measurements.status==='not-observed' && wideResult.unique_prepared_per_min===null,
		'Legacy trial has no distinct page evidence');
	const unavailable = {status:'unavailable',scope:'supervisor-session',reason:'journal-event-mismatch'};
	const incomplete = summarize(status(prior),measuredLog(unavailable),status(wide));
	check(incomplete.page_measurements.status==='unavailable' && incomplete.unique_prepared_per_min===null,
		'Missing events never become measured zero');
	for (const [patch,label] of [
		[{scope:'whole-cycle'},'wrong observation scope'],
		[{events:59},'events below historical operations'],
		[{events:200001},'unbounded events'],
		[{operations:{...measurement.operations,completed:31}},'unreconciled operation count'],
		[{unique_historical_pages:59},'historical duplicates'],
		[{unique_both_sources:8},'impossible intersection'],
		[{unique_processed_pages:65},'incorrect union'],
		[{unique_prepared_pages:33},'prepared below possible union'],
		[{unique_prepared_pages:38},'prepared above possible union'],
		[{unique_direct_queue_pages:11},'direct unique exceeds direct operations'],
		[{status:'unknown'},'unknown evidence status']
	]) { rejects(status(prior),measuredLog({...measurement,...patch}),status(wide),label); }
	rejects(status(prior),measuredLog({...unavailable,unique_prepared_pages:0}),status(wide),
		'unavailable evidence must not carry counts');
	const cpuFields = {cpu_capacity:12,cpu_envelope_healthy:true};
	const liveSample = {...wideSample,...cpuFields};
	const healthySummary = {samples:2,permit_sample_counts:[0,0,1,0,0,0,0,0,0,1],
		peak_sampled_permits:9,minimum_observed_cpu_capacity:12,cpu_envelope_lost:false,
		counts_are_not_time_weighted:true};
	const resourceLog = (records, summary) =>
		[...records.map(json),json({...wideEnd,trial_resource_measurements:summary})].join('\n');
	const liveRecords = [{...liveSample,permits:2},liveSample];
	const verified = summarize(status(prior),resourceLog(liveRecords,healthySummary),status(wide));
	check(verified.trial_resource_measurements.status==='reconciled' &&
		verified.trial_resource_measurements.peak_sampled_permits===9 &&
		verified.trial_resource_measurements.ceiling_samples===1,'Resource sample histogram reconciles with final');
	check(wideResult.trial_resource_measurements.status==='not-observed',
		'Older logs cannot claim runtime CPU observations');
	rejects(status(prior),resourceLog(liveRecords,undefined),status(wide),'Missing new resource summary');
	rejects(status(prior),resourceLog([liveSample],healthySummary),status(wide),'Truncated resource log');
	for (const patch of [{peak_sampled_permits:8},{samples:3},{minimum_observed_cpu_capacity:11},
		{cpu_envelope_lost:true},{counts_are_not_time_weighted:false},
		{permit_sample_counts:[0,0,0,0,0,0,0,0,1,1]}]) {
		rejects(status(prior),resourceLog(liveRecords,{...healthySummary,...patch}),status(wide),
			'Incorrect final resource summary');
	}
	rejects(status(prior),resourceLog([{...liveSample,cpu_capacity:11},liveSample],healthySummary),
		status(wide),'CPU capacity cannot support healthy nine-permit grant');
	rejects(status(prior),resourceLog([{...liveSample,cpu_capacity:null},liveSample],healthySummary),
		status(wide),'Unavailable CPU cannot attest a healthy massive envelope');
	const lost = {...liveSample,permits:0,cpu_capacity:11,cpu_envelope_healthy:false};
	const lostSummary = {...healthySummary,permit_sample_counts:[1,0,0,0,0,0,0,0,0,1],
		minimum_observed_cpu_capacity:11,cpu_envelope_lost:true};
	const stopped = summarize(status(prior),resourceLog([liveSample,lost],lostSummary),status(wide));
	check(stopped.trial_resource_measurements.cpu_envelope_lost===true &&
		stopped.trial_resource_measurements.minimum_observed_cpu_capacity===11,
		'Collected trial with capacity loss is explicitly identifiable');
	rejects(status(prior),resourceLog([liveSample,{...lost,permits:1}],lostSummary),status(wide),
		'Invalid nonzero permit with lost envelope');
	const unknown = {...lost,cpu_capacity:null};
	check(summarize(status(prior),resourceLog([liveSample,unknown],
		{...lostSummary,minimum_observed_cpu_capacity:12}),status(wide))
		.trial_resource_measurements.cpu_envelope_lost,'Missing CPU sample is not interpreted as zero capacity');
	// The same counters and permit histogram can recur in different sessions.
	const fp = 'a'.repeat(64), otherFp = 'b'.repeat(64);
	const bound = {...wide,trial_session_fingerprint:fp};
	const boundRecords = liveRecords.map((record,i)=>({...record,trial_session_fingerprint:fp,trial_sample_index:i+1}));
	const boundEnd = {...wideEnd,trial_session_fingerprint:fp,trial_resource_measurements:healthySummary};
	const boundLog = (records=boundRecords, finalRecord=boundEnd) => [...records.map(json),json(finalRecord)].join('\n');
	const boundResult = summarize(status(prior),boundLog(),status(bound));
	check(boundResult.trial_session.status==='matched' && boundResult.trial_session.samples===2 &&
		!JSON.stringify(boundResult).includes(fp),'Session and ordered resource samples match; fingerprint not exported');
	check(verified.trial_session.status==='not-observed','Legacy samples have no session attestation');
	rejects(status(prior),boundLog(),status({...bound,trial_session_fingerprint:otherFp}),'Log from different checkpoint');
	rejects(status(prior),boundLog([{...boundRecords[0],trial_session_fingerprint:otherFp},boundRecords[1]]),status(bound),'Mixed-session resources');
	rejects(status(prior),boundLog(boundRecords.slice().reverse()),status(bound),'Reordered resource samples');
	rejects(status(prior),boundLog([boundRecords[0],{...boundRecords[1],trial_sample_index:1}]),status(bound),'Duplicate sample index');
	rejects(status(prior),boundLog(boundRecords,{...boundEnd,trial_session_fingerprint:otherFp}),status(bound),'Wrong final session');
	rejects(status(prior),resourceLog(liveRecords,healthySummary),status(bound),'Modern checkpoint cannot attest old log');
	rejects(status(prior),boundLog(),status(wide),'Missing checkpoint fingerprint');
	rejects(status({...prior,trial_session_fingerprint:fp}),boundLog(),status(bound),'Reused session fingerprint');
	return {passed};
}

if (require.main === module) {
	const fs = require('node:fs');
	try {
		const args = process.argv.slice(2);
		if (args.length === 1 && args[0] === '--self-test') {
			console.log(JSON.stringify(selfTest(summarizeCanary)));
		} else {
			if (![3, 5].includes(args.length)) { throw new Error('Usage: node summarizeReviewedCacheCanary.cjs BEFORE.json RUN.log AFTER.json [CURSOR_BEFORE.json CURSOR_AFTER.json]'); }
			console.log(JSON.stringify(summarizeCanary(...args.map(path => fs.readFileSync(path, 'utf8'))), null, '\t'));
		}
	} catch (error) {
		console.error('Canary report rejected: ' + (error.code ? 'input file unavailable' : error.message));
		process.exitCode = 1;
	}
}
module.exports = { summarizeCanary, selfTest };
