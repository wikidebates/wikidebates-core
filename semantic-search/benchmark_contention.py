"""Bounded mixed-load test of the existing PHP client against the active Unix socket.

No MediaWiki bootstrap, daemon restart, index writes or automatic retries.
"""

import argparse
import collections
import json
import os
import subprocess
import time
from pathlib import Path

from benchmark import peer_pid, process_stats, delta, report


def workers(php, path, concurrency, count, interval, mode, stagger):
	procs = []
	try:
		for i in range(concurrency):
			procs.append(subprocess.Popen(
				[php, str(Path(__file__).with_name('bench-native.php')), str(path),
					'150', str(count), str(interval), str(i), mode, str(stagger)],
				stdin=subprocess.PIPE, stdout=subprocess.PIPE,
				stderr=subprocess.PIPE, text=True))
		start = time.monotonic()
		for p in procs:
			p.stdin.write('go\n')
			p.stdin.flush()
		rows = []
		for p in procs:
			out, err = p.communicate(timeout=20)
			if p.returncode:
				raise RuntimeError(f'PHP worker failed: {p.returncode}: {err[:500]}')
			rows.extend(json.loads(out))
		return rows, time.monotonic() - start
	finally:
		for p in procs:
			if p.poll() is None:
				p.kill()
				p.communicate()
			else:
				for stream in (p.stdin, p.stdout, p.stderr):
					if stream is not None and not stream.closed:
						stream.close()


def memory(pid):
	status = Path(f'/proc/{pid}/status').read_text().splitlines()
	fields = {}
	for line in status:
		if line.startswith(('VmRSS:', 'VmHWM:', 'Threads:')):
			parts = line.split()
			fields[parts[0].rstrip(':')] = int(parts[1])
	return fields


def grouped(rows, seconds, field):
	groups = collections.defaultdict(list)
	for row in rows:
		groups[row[field]].append(row)
	return {key: report(value, seconds) for key, value in sorted(groups.items())}


def main():
	p = argparse.ArgumentParser(description=__doc__)
	p.add_argument('--base', type=Path, default=Path.home() / 'wikidebates-semantic')
	p.add_argument('--php', default='php')
	p.add_argument('--output', type=Path, required=True)
	args = p.parse_args()
	path = args.base / 'run/search.sock'
	os.umask(0o077)
	pid = peer_pid(path)
	initial = process_stats(pid)

	def verify():
		if peer_pid(path) != pid or process_stats(pid)['start_ticks'] != initial['start_ticks']:
			raise RuntimeError('service identity changed')

	# Exclusive report creation; preserve completed stages even on failure.
	with args.output.open('x') as out:
		def emit(value, quiet=False):
			line = json.dumps(value, ensure_ascii=False, allow_nan=False)
			summary = {key: val for key, val in value.items() if key != 'rows'}
			print(json.dumps(summary, ensure_ascii=False), flush=True)
			out.write(line + '\n')
			out.flush()

		emit({'scenario': 'start', 'pid': pid, 'timeout_ms': 150,
			'php': subprocess.check_output([args.php, '-r', 'echo PHP_VERSION;'], text=True),
			'memory': memory(pid)})
		before = process_stats(pid)
		start = time.monotonic()
		time.sleep(3)
		verify()
		emit({'scenario': 'idle', **delta(before, process_stats(pid), time.monotonic() - start),
			'memory': memory(pid)})
		rows, seconds = workers(args.php, path, 1, 4, 100, 'mixed', 0)
		emit({'scenario': 'preflight', 'statuses': dict(collections.Counter(r['status'] for r in rows)),
			'rows': rows})
		if len(rows) != 4 or any(row['status'] != 'ok' for row in rows):
			raise RuntimeError('preflight failed; no load test performed')

		profiles = (
			('arguments_serial', 1, 24, 250, 'search', 0),
			('combined_serial', 1, 24, 250, 'native-search', 0),
			('mixed_staggered_2', 2, 12, 250, 'mixed', 40),
			('mixed_simultaneous_2', 2, 12, 250, 'mixed', 0),
			('mixed_simultaneous_4', 4, 6, 250, 'mixed', 0),
		)
		for name, concurrency, count, interval, mode, stagger in profiles:
			verify()
			before = process_stats(pid)
			start = time.monotonic()
			rows, seconds = workers(args.php, path, concurrency, count, interval, mode, stagger)
			after = process_stats(pid)
			verify()
			if not rows:
				raise RuntimeError('no worker results')
			emit({'scenario': name, 'workers': concurrency, 'interval_ms': interval,
				'stagger_ms': stagger, 'expected_requests': concurrency * count,
				**report(rows, seconds), **delta(before, after, time.monotonic() - start),
				'memory': memory(pid), 'by_action': grouped(rows, seconds, 'action'),
				'by_wiki': grouped(rows, seconds, 'wiki'), 'rows': rows})
			if len(rows) != concurrency * count or any(
				row['status'] not in ('ok', 'busy') for row in rows):
				raise RuntimeError('unexpected transport/index status; further load cancelled')
			time.sleep(0.5)

		verify()
		emit({'scenario': 'complete', 'pid': pid, 'memory': memory(pid)})


if __name__ == '__main__':
	main()
