"""Measure real PHP -> Unix socket -> Python -> PHP calls without touching MediaWiki."""

import argparse
import collections
import json
import math
import os
import socket
import struct
import subprocess
import tempfile
import threading
import time
from pathlib import Path


def peer_pid(path):
	with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as conn:
		conn.settimeout(1)
		conn.connect(str(path))
		pid, uid, _ = struct.unpack('3i', conn.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
		if uid != os.getuid():
			raise RuntimeError('unexpected service user')
		conn.sendall(b'{"version":1,"action":"health"}\n')
		with conn.makefile('rb') as stream:
			if not json.loads(stream.readline())['ok']:
				raise RuntimeError('service not ready')
		return pid


def process_stats(pid):
	base = Path('/proc') / str(pid)
	# comm can contain spaces; use the last closing parenthesis.
	fields = (base / 'stat').read_text().rsplit(')', 1)[1].split()
	ticks = int(fields[11]) + int(fields[12])
	status = (base / 'status').read_text().splitlines()
	rss = int(next(line.split()[1] for line in status if line.startswith('VmRSS:')))
	return {'ticks': ticks, 'rss_kib': rss, 'start_ticks': int(fields[19])}


def delta(before, after, seconds):
	if before['start_ticks'] != after['start_ticks']:
		raise RuntimeError('service restarted during measurement')
	return {'cpu_one_core_pct': round((after['ticks'] - before['ticks']) / os.sysconf('SC_CLK_TCK') / seconds * 100, 2),
		'rss_mib': round(after['rss_kib'] / 1024, 2)}


def summarize(values):
	values = sorted(values)
	if not values:
		return None
	def percentile(q):
		return round(values[max(0, math.ceil(len(values) * q) - 1)], 3)
	return {'median_ms': percentile(0.5), 'p95_ms': percentile(0.95),
		'p99_ms': percentile(0.99), 'max_ms': round(values[-1], 3)}


def workers(php, path, concurrency, count, interval, timeout):
	procs = []
	try:
		for i in range(concurrency):
			procs.append(subprocess.Popen(
				[php, str(Path(__file__).with_name('bench.php')), str(path),
					str(timeout), str(count), str(interval), str(i)],
				stdin=subprocess.PIPE, stdout=subprocess.PIPE, stderr=subprocess.PIPE, text=True))
		start = time.monotonic()
		for p in procs:
			p.stdin.write('go\n')
			p.stdin.flush()
		rows = []
		for p in procs:
			out, err = p.communicate(timeout=max(20, count * (interval + timeout) / 1000 + 10))
			if p.returncode:
				raise RuntimeError(f'PHP worker failed: {p.returncode}: {err[:500]}')
			rows.extend(json.loads(out))
		if len(rows) != concurrency * count:
			raise RuntimeError('incomplete worker results')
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


def report(rows, seconds):
	statuses = collections.Counter(r['status'] for r in rows)
	success = [r for r in rows if r['status'] == 'ok']
	return {'requests': len(rows), 'statuses': dict(statuses), 'success_pct': round(100 * len(success) / len(rows), 2),
		'elapsed_s': round(seconds, 3), 'success_per_s': round(len(success) / seconds, 2),
		'all': summarize([r['ms'] for r in rows]),
		'success': summarize([r['ms'] for r in success]),
		'failed': summarize([r['ms'] for r in rows if r['status'] != 'ok'])}


def failure_tests(php, timeout):
	with tempfile.TemporaryDirectory() as temp:
		path = Path(temp) / 'fake.sock'
		rows, seconds = workers(php, path, 1, 3, 0, timeout)
		if any(r['status'] != 'unavailable' for r in rows):
			raise RuntimeError('missing socket did not fail cleanly')
		missing = report(rows, seconds)
		with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as listener:
			listener.bind(str(path))
			listener.listen(1)
			def stall():
				conn, _ = listener.accept()
				with conn:
					time.sleep(timeout / 1000 + 0.3)
			thread = threading.Thread(target=stall, daemon=True)
			thread.start()
			rows, seconds = workers(php, path, 1, 1, 0, timeout)
			thread.join(2)
		if rows[0]['status'] != 'timeout':
			raise RuntimeError('stalled socket did not time out')
		return {'absent': missing, 'stall': report(rows, seconds)}


def main():
	p = argparse.ArgumentParser(description=__doc__)
	p.add_argument('--base', type=Path, default=Path.home() / 'wikidebates-semantic')
	p.add_argument('--php', default='php')
	p.add_argument('--timeout-ms', type=int, default=150)
	p.add_argument('--waves', type=int, default=40)
	args = p.parse_args()
	if not 1 <= args.waves <= 200 or not 1 <= args.timeout_ms <= 1000:
		p.error('invalid benchmark parameters')
	path = args.base / 'run/search.sock'
	pid = peer_pid(path)
	print(json.dumps({'pid': pid, 'php': subprocess.check_output([args.php, '-r', 'echo PHP_VERSION;'], text=True), 'timeout_ms': args.timeout_ms}), flush=True)
	before = process_stats(pid)
	start = time.monotonic()
	time.sleep(5)
	print(json.dumps({'scenario': 'idle', **delta(before, process_stats(pid), time.monotonic() - start)}), flush=True)
	workers(args.php, path, 1, 10, 0, args.timeout_ms)
	for concurrency, count, interval in ((1, args.waves * 3, 0), (2, args.waves, 100), (4, args.waves, 100), (8, args.waves, 100)):
		before = process_stats(pid)
		start = time.monotonic()
		rows, seconds = workers(args.php, path, concurrency, count, interval, args.timeout_ms)
		res = report(rows, seconds)
		print(json.dumps({'scenario': 'sequential' if concurrency == 1 else 'burst', 'workers': concurrency,
			'interval_ms': interval, **res, **delta(before, process_stats(pid), time.monotonic() - start)}), flush=True)
	print(json.dumps({'scenario': 'failure', **failure_tests(args.php, args.timeout_ms)}), flush=True)


if __name__ == '__main__':
	main()
