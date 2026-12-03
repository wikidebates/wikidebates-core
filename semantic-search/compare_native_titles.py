#!/usr/bin/env python3
"""Compare the existing argument-title socket with a saved native HTTP baseline.

Read-only, sequential and exploratory; this does not measure document relevance.
"""
import argparse
import json
import math
import socket
import time
from pathlib import Path

from benchmark_native import write_report


def query_socket(path, wiki, query, limit, timeout):
	start = time.monotonic()
	deadline = start + timeout
	result = {'status': 'unavailable', 'items': []}
	try:
		with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as conn:
			def remaining():
				left = deadline - time.monotonic()
				if left <= 0:
					raise TimeoutError()
				conn.settimeout(left)
			remaining()
			conn.connect(path)
			remaining()
			conn.sendall(json.dumps({'version': 1, 'action': 'search', 'wiki': wiki,
				'title': query, 'limit': limit}, ensure_ascii=False).encode() + b'\n')
			buf = bytearray()
			while b'\n' not in buf:
				remaining()
				part = conn.recv(4096)
				if not part or len(buf) + len(part) > 65536:
					raise ValueError('incomplete or oversized response')
				buf.extend(part)
			if not buf.endswith(b'\n') or buf.count(b'\n') != 1:
				raise ValueError('invalid framing')
			data = json.loads(buf)
			if data.get('ok') is True:
				items = data['candidates']
				if not isinstance(items, list) or len(items) > limit:
					raise ValueError('invalid list')
				seen = set()
				for item in items:
					pid, title, score = item['page_id'], item['title'], item['score']
					if type(pid) is not int or pid <= 0 or pid in seen or not isinstance(title, str) or not title or type(score) not in (int, float) or not math.isfinite(score) or not -1 <= score <= 1:
						raise ValueError('invalid candidate')
					seen.add(pid)
				result = {'status': 'ok', 'items': items}
			elif data.get('ok') is False:
				result['status'] = data.get('error') if data.get('error') in ('busy', 'timeout') else 'unavailable'
			else:
				raise ValueError('invalid response')
	except TimeoutError:
		result['status'] = 'timeout'
	except (OSError, ValueError, KeyError, TypeError, AttributeError):
		pass
	result['ms'] = round((time.monotonic() - start) * 1000, 3)
	return result


def compare(baseline, path, limit, delay, timeout):
	cases = {}
	for row in baseline['rows']:
		if row['round'] != 1:
			continue
		key = (row['wiki'], row['id'])
		if key not in cases:
			cases[key] = {'wiki': row['wiki'], 'id': row['id'], 'query': row['query'],
				'kind': row['kind'], 'native': {}}
		case = cases[key]
		if case['query'] != row['query'] or row['mode'] in case['native']:
			raise ValueError('inconsistent baseline')
		case['native'][row['mode']] = {'ok': row['ok'], 'items': row['items'], 'ms': row['ms']}
	if not cases or len(cases) > 100:
		raise ValueError('expected 1..100 cases')
	for case in cases.values():
		if case['wiki'] not in ('fr', 'en') or not isinstance(case['query'], str) or not 1 <= len(case['query'].encode()) <= 255 or '\0' in case['query']:
			raise ValueError('invalid query')
	rows = []
	for case in cases.values():
		result = query_socket(path, case['wiki'], case['query'], limit, timeout)
		rows.append({**case, 'semantic': result})
		if len(rows) >= 3 and all(r['semantic']['status'] != 'ok' for r in rows[-3:]):
			break
		time.sleep(delay)
	summary = {}
	for wiki in ('fr', 'en'):
		group = [r for r in rows if r['wiki'] == wiki]
		good = [r['semantic'] for r in group if r['semantic']['status'] == 'ok']
		times = sorted(r['ms'] for r in good)
		summary[wiki] = {'cases': len(group), 'ok': len(good),
			'median_ms': times[math.ceil(.5 * len(times)) - 1] if times else None,
			'p95_ms': times[math.ceil(.95 * len(times)) - 1] if times else None,
			'negative_controls': [{'query': r['query'], 'status': r['semantic']['status'],
				'top_score': r['semantic']['items'][0]['score'] if r['semantic']['items'] else None}
				for r in group if r['kind'] == 'negative']}
	return {'complete': len(rows) == len(cases), 'summary': summary, 'rows': rows}


def main():
	p = argparse.ArgumentParser(description=__doc__)
	p.add_argument('--baseline', type=Path, required=True)
	p.add_argument('--socket', required=True)
	p.add_argument('--output', type=Path, required=True)
	p.add_argument('--limit', type=int, choices=range(1, 31), default=30)
	p.add_argument('--delay', type=float, default=.5)
	p.add_argument('--timeout', type=float, default=.15)
	a = p.parse_args()
	if not a.socket.startswith('/') or not .5 <= a.delay <= 10 or not .05 <= a.timeout <= 1 or a.output.exists() or a.output.is_symlink():
		p.error('invalid options or existing output')
	baseline = json.loads(a.baseline.read_text(encoding='utf-8'))
	if baseline.get('complete') is not True:
		p.error('baseline must be complete')
	report = compare(baseline, a.socket, a.limit, a.delay, a.timeout)
	write_report(a.output, report)
	print(json.dumps(report['summary'], ensure_ascii=False))
	if not report['complete']:
		raise SystemExit('Partial report: stopped after three consecutive service failures.')


if __name__ == '__main__':
	main()
