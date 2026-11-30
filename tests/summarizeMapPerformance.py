#!/usr/bin/env python3
"""Pair identical cases from two opposite-order runs; never compare independent CI runners."""
from collections import defaultdict
from pathlib import Path
from statistics import median
import json
import sys

variants = ('old', 'native-with-smw', 'native-no-smw')
root = Path(sys.argv[1])
rows = {}
for path in root.glob('*.json'):
	doc = json.loads(path.read_text())
	if 'variant' not in doc:
		continue
	assert doc['database'] == 'mysql' and doc['smw'] == '7.4.1'
	assert doc['php'].startswith('8.4.')
	for row in doc['rows']:
		key = (doc['pass'], row['lang'], row['kind'], row['items'])
		assert (key, doc['variant']) not in rows
		rows[key, doc['variant']] = row
assert len(rows) == 72, len(rows)
keys = sorted({key for key, variant in rows})
groups = defaultdict(list)

def add(key, metric, vals):
	_, _, kind, size = key
	for label in ('all', kind):
		groups[label, size, metric].append(vals)

for key in keys:
	cases = [rows[key, variant] for variant in variants]
	assert len({row['final']['relations_sha256'] for row in cases}) == 1, key
	assert [row['final']['retired_fields'] for row in cases] == [3, 3, 0]
	add(key, 'retired_bytes', [row['final']['retired_bytes'] for row in cases])
	add(key, 'render_ms', [median(row['render_ms']) for row in cases])
	for edit in ('label', 'relation'):
		for metric in ('save_ms', 'deferred_ms', 'job_drain_ms', 'total_ms', 'pending_after_save'):
			assert all(len(row['saves'][edit]) == 4 for row in cases)
			add(key, edit + '_' + metric, [median(s[metric] for s in row['saves'][edit]) for row in cases])
	for mode in ('full', 'contextual'):
		for state, samples in (('empty_redis', 3), ('warm_redis', 5)):
			assert all(len(row['maps'][mode][state]) == samples for row in cases)
			assert len({s['dom_sha256'] for row in cases for s in row['maps'][mode][state]}) == 1, (key, mode, state)
			assert len({s['html_sha256'] for row in cases[:2] for s in row['maps'][mode][state]}) == 1, (key, mode, state)
			add(key, 'api_' + mode + '_' + state + '_ms',
				[median(s['ms'] for s in row['maps'][mode][state]) for row in cases])
out = []
for (kind, size, metric), values in sorted(groups.items()):
	meds = [median(v[i] for v in values) for i in range(3)]
	row = {'kind': kind, 'items': size, 'metric': metric, 'paired_cases': len(values)}
	row.update({variant: round(meds[i], 4) for i, variant in enumerate(variants)})
	if metric.endswith('_ms'):
		row['retirement_delta_ms'] = round(median(v[2]-v[1] for v in values), 4)
		row['overall_delta_ms'] = round(median(v[2]-v[0] for v in values), 4)
		row['retirement_pct'] = round(median((v[2]/v[1]-1)*100 for v in values), 2)
		row['overall_pct'] = round(median((v[2]/v[0]-1)*100 for v in values), 2)
	out.append(row)
	if kind == 'all' or metric in ('label_total_ms', 'relation_total_ms', 'api_contextual_warm_redis_ms'):
		print('WD_MAP_PERF_SUMMARY ' + json.dumps(row, separators=(',', ':')))
(root / 'summary.json').write_text(json.dumps(out, indent='\t') + '\n')
print('WD_MAP_PERF_COMPLETE 24 paired cases, 72 variant cases, 576 measured saves')
