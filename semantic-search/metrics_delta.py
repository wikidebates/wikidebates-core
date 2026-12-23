"""Summarize private aggregate metrics over one daemon epoch.

Use two snapshots to exclude warm-up and synthetic benchmarks. Histogram
percentiles are upper bounds of buckets, not exact latency observations.
"""

import argparse
import json
import math
from pathlib import Path


def difference(before, after):
	if type(before) is not int or type(after) is not int or not 0 <= before <= after:
		raise ValueError('invalid or decreasing counter')
	return after - before


def delta_histogram(before, after, bounds):
	a, b = before['counts'], after['counts']
	if len(a) != len(bounds) + 1 or len(a) != len(b):
		raise ValueError('incompatible histogram')
	counts = [difference(x, y) for x, y in zip(a, b, strict=True)]
	n = sum(counts)
	if n != difference(before['n'], after['n']):
		raise ValueError('inconsistent histogram count')
	total = after['sum_ms'] - before['sum_ms']
	if not math.isfinite(total) or total < -0.001:
		raise ValueError('invalid histogram total')
	def percentile(p):
		if not n:
			return None
		target = math.ceil(n * p)
		seen = 0
		for i, count in enumerate(counts):
			seen += count
			if seen >= target:
				return bounds[i] if i < len(bounds) else f'>{bounds[-1]}'
		raise ValueError('invalid histogram')
	return {'n': n, 'mean_ms': round(max(0, total) / n, 3) if n else None,
		'p50_bucket_ms': percentile(0.5), 'p95_bucket_ms': percentile(0.95),
		'p99_bucket_ms': percentile(0.99)}


def summarize(before, after):
	if before['instance_id'] != after['instance_id']:
		raise ValueError('daemon restarted: use two snapshots of the same instance')
	bounds = before['bucket_upper_ms']
	if bounds != after['bucket_upper_ms'] or not bounds:
		raise ValueError('incompatible bucket boundaries')
	if before['shadow_enabled'] != after['shadow_enabled'] or any(
		before[key] != after[key] for key in ('shadow_ttl_s', 'shadow_capacity_per_wiki')
	):
		raise ValueError('incompatible shadow settings')
	seconds = after['uptime_s'] - before['uptime_s']
	if not math.isfinite(seconds) or seconds <= 0:
		raise ValueError('snapshots must be ordered in time')
	result = {
		'seconds': round(seconds, 3),
		'shadow_enabled': after['shadow_enabled'],
		'shadow_ttl_s': after['shadow_ttl_s'],
		'shadow_capacity_per_wiki': after['shadow_capacity_per_wiki'],
		'transport': {key: difference(value, after['transport'][key])
			for key, value in before['transport'].items()},
		'wikis': {},
	}
	for wiki in ('fr', 'en'):
		a, b = before['wikis'][wiki], after['wikis'][wiki]
		statuses = {key: difference(value, b['statuses'][key])
			for key, value in a['statuses'].items()}
		n = sum(statuses.values())
		shadow = {key: difference(a['shadow'][key], b['shadow'][key])
			for key in ('hits', 'misses', 'busy_hits', 'evictions', 'expired')}
		lookups = shadow['hits'] + shadow['misses']
		if lookups != (n if after['shadow_enabled'] else 0):
			raise ValueError('inconsistent shadow counters')
		result['wikis'][wiki] = {
			'searches': n, 'statuses': statuses,
			'searches_per_hour': round(n / seconds * 3600, 3),
			'success_pct': round(statuses['ok'] * 100 / n, 2) if n else None,
			'dispatch': {status: delta_histogram(a['dispatch'][status], b['dispatch'][status], bounds)
				for status in statuses},
			'encode': delta_histogram(a['encode'], b['encode'], bounds),
			'scan': delta_histogram(a['scan'], b['scan'], bounds),
			'shadow': shadow | {'lookups': lookups,
				'hit_pct': round(shadow['hits'] * 100 / lookups, 2) if lookups else None,
				'entries_at_end': b['shadow']['entries']},
		}
		if any(result['wikis'][wiki]['dispatch'][status]['n'] != count
			for status, count in statuses.items()):
			raise ValueError('inconsistent dispatch counters')
	return result


def read(path):
	value = json.loads(Path(path).read_text(encoding='utf-8'))
	if value.get('ok') is not True or value.get('version') != 1:
		raise ValueError('expected a successful version 1 metrics response')
	return value['metrics']


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('before')
	parser.add_argument('after')
	args = parser.parse_args()
	try:
		print(json.dumps(summarize(read(args.before), read(args.after)), indent='\t', allow_nan=False))
	except (ValueError, KeyError, TypeError, OSError) as exc:
		parser.exit(1, f'Cannot compare metrics: {type(exc).__name__}: {exc}\n')


if __name__ == '__main__':
	main()
