#!/usr/bin/env python3
"""Compare identical real edits, refusing mismatched relations or missing runs."""
import json
import statistics
import sys
from pathlib import Path

root = Path(sys.argv[1])
samples = {}
for path in sorted(root.glob('cli-*.json')):
	data = json.loads(path.read_text())
	key = (data['pass'], data['lang'], data['variant'])
	if key in samples or data['backend'] != 'MariaDB/Redis' or data['smw'] != '7.4.1':
		raise ValueError(f'Invalid measurement: {path}')
	rows = {(r['items_initial'], r['role'], r['round']): r for r in data['rows']}
	if len(rows) != 24:
		raise ValueError(f'Incomplete sample: {path}')
	samples[key] = rows
if set(samples) != {(p, l, v) for p in (1, 2) for l in ('fr', 'en') for v in ('baseline', 'prepared')}:
	raise ValueError('Missing paired CLI results')

groups = {}
for p in (1, 2):
	for lang in ('fr', 'en'):
		base = samples[p, lang, 'baseline']
		candidate = samples[p, lang, 'prepared']
		if base.keys() != candidate.keys():
			raise ValueError('Inconsistent fixtures')
		for key, before in base.items():
			after = candidate[key]
			for field in ('semantic_before_jobs', 'semantic_after_jobs'):
				if before[field] != after[field]:
					raise ValueError(f'Semantic mismatch: pass={p} {lang} {key} {field}')
			if not before['measured']:
				continue
			group = groups.setdefault((lang, key[0], key[1]), {'baseline': [], 'prepared': []})
			for variant, row in (('baseline', before), ('prepared', after)):
				phases = row['phases']
				early = ('save', 'presend', 'first_view')
				all_work = (*early, 'postsend_jobs')
				group[variant].append({
					'first_ms': sum(phases[x]['ms'] for x in early),
					'work_ms': sum(phases[x]['ms'] for x in all_work),
					'parent_parses': sum(phases[x]['parses']['parent'] for x in all_work),
					'child_parses': sum(phases[x]['parses']['child'] for x in all_work),
					'semantic_writes': sum(sum(phases[x]['semantic_writes'].values()) for x in all_work),
					'sql_queries': sum(phases[x]['sql_queries'] for x in all_work),
					'jobs': sum(row['jobs'].values()) if row['jobs'] else 0,
				})

print('PASS: identical stored user/structural semantics before and after POSTSEND in all 96 paired fixtures')
print('Instrumented CLI medians; baseline -> prepared. Not a browser latency measurement.')
for group, values in sorted(groups.items()):
	result = {}
	for metric in values['baseline'][0]:
		result[metric] = [
			round(statistics.median(r[metric] for r in values[v]), 3)
			for v in ('baseline', 'prepared')
		]
	print('WD_CREATION_MEDIAN ' + json.dumps({'lang': group[0], 'items': group[1], 'role': group[2], **result}))

http = {}
for path in root.glob('http-*.json'):
	data = json.loads(path.read_text())
	key = (data['lang'], data['variant'])
	if key in http or len(data['rows']) != 4:
		raise ValueError(f'Invalid HTTP sample {path}')
	http[key] = data['rows']
if set(http) != {(l, v) for l in ('fr', 'en') for v in ('baseline', 'prepared')}:
	raise ValueError('Missing HTTP smoke samples')
for lang in ('fr', 'en'):
	for before, after in zip(http[lang, 'baseline'], http[lang, 'prepared'], strict=True):
		if before['role'] != after['role'] or before['skin'] != after['skin']:
			raise ValueError('HTTP fixtures differ')
		print('WD_CREATION_HTTP ' + json.dumps({'lang': lang, 'role': before['role'], 'skin': before['skin'],
			'baseline_ms': before['total_ms'], 'prepared_ms': after['total_ms']}))
print('PASS: real PageForms + SMW first-view HTTP smoke checks in both variants; single sample per role/skin')
