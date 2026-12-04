"""Temporary live A/B: zero vs 80 ms inference admission.

The existing cron is never edited. Use the existing launch lock so only
one E5 instance can exist. Always attempt restoration; an independent
GNU timeout also limits the candidate's lifetime if the runner dies.
"""

import argparse
import fcntl
import json
import os
import select
import shutil
import signal
import socket
import stat
import struct
import subprocess
import sys
import time
from pathlib import Path

from benchmark import process_stats


ORIGINAL = '0243908e07bfbbc83596039f00ee1e685f1c8a05'
WIKIS = ('fr', 'en')
CANDIDATE_WAIT = 80
SIGNALS = (signal.SIGINT, signal.SIGTERM, signal.SIGHUP)


def call(path, action):
	with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as conn:
		conn.settimeout(1)
		conn.connect(str(path))
		pid, uid, _ = struct.unpack('3i', conn.getsockopt(socket.SOL_SOCKET, socket.SO_PEERCRED, 12))
		if uid != os.getuid():
			raise RuntimeError('unexpected service user')
		conn.sendall(json.dumps({'version': 1, 'action': action}).encode() + b'\n')
		with conn.makefile('rb') as stream:
			raw = stream.readline(65537)
		if len(raw) > 65536 or not raw.endswith(b'\n'):
			raise RuntimeError('incomplete service response')
		value = json.loads(raw)
		if not isinstance(value, dict) or value.get('ok') is not True or value.get('version') != 1:
			raise RuntimeError(f'{action} did not succeed')
		return pid, value


def check_command(pid, source, base, wait):
	args = [os.fsdecode(value) for value in Path(f'/proc/{pid}/cmdline').read_bytes().split(b'\0') if value]
	suffix = ['serve', '--debates']
	if wait:
		suffix += ['--inference-wait-ms', str(wait)]
	if (len(args) != 5 + len(suffix) or Path(args[0]).resolve() != Path(sys.executable).resolve()
			or args[1] != '-u' or Path(args[2]).resolve() != (source / 'service.py').resolve()
			or args[3] != '--base' or Path(args[4]).resolve() != base
			or args[5:] != suffix):
		raise RuntimeError('unexpected daemon command; refusing to signal or benchmark it')


def complete_pages(value):
	pages = value.get('pages')
	return isinstance(pages, dict) and set(pages) == set(WIKIS) and all(
		type(count) is int and count > 0 for count in pages.values())


def snapshot(base, source, wait):
	path = base / 'run/search.sock'
	pid, health = call(path, 'health')
	check_command(pid, source, base, wait)
	start = process_stats(pid)['start_ticks']
	pid2, debates = call(path, 'debate-health')
	pid3, metrics = call(path, 'metrics')
	if (pid != pid2 or pid != pid3 or process_stats(pid)['start_ticks'] != start):
		raise RuntimeError('service identity changed during snapshot')
	if not complete_pages(health) or debates.get('enabled') is not True or not complete_pages(debates):
		raise RuntimeError('both argument and debate indexes must be ready')
	if metrics['metrics'].get('shadow_enabled') is not True:
		raise RuntimeError('shadow cache must stay enabled')
	return {'pid': pid, 'start_ticks': start, 'wait_ms': wait,
		'health': health, 'debate_health': debates, 'metrics': metrics}


def instance(value):
	return value['pid'], value['start_ticks'], value['metrics']['metrics']['instance_id']


def save(work, name, value):
	with (work / f'{name}.json').open('x') as out:
		json.dump(value, out, ensure_ascii=False, indent='\t', allow_nan=False)
		out.write('\n')
	print(json.dumps({'stage': name, 'pid': value['pid'], 'wait_ms': value['wait_ms'],
		'arguments': value['health']['pages'], 'debates': value['debate_health']['pages']}),
		flush=True)


def ready(base, source, wait, *, child=None, seconds=60):
	end = time.monotonic() + seconds
	last = 'no response'
	while time.monotonic() < end:
		if child is not None and child.poll() is not None:
			raise RuntimeError(f'candidate exited with status {child.returncode}')
		try:
			return snapshot(base, source, wait)
		except (OSError, ValueError, KeyError, RuntimeError) as exc:
			last = str(exc)
		time.sleep(0.5)
	raise RuntimeError(f'daemon readiness not confirmed: {last}')


def check_cron(base, original):
	cron = subprocess.check_output(['crontab', '-l'], text=True)
	expected = (f'* * * * * WD_SEMANTIC_SHADOW_CACHE=1 WD_SEMANTIC_DEBATES=1 '
		f'/bin/sh {original}/start.sh >> {base}/service.log 2>&1')
	lines = [line for line in cron.splitlines() if not line.lstrip().startswith('#')
		and 'semantic-search/start.sh' in line]
	if lines != [expected]:
		raise RuntimeError('unexpected restart cron; no service switch performed')
	return cron


def stop_original(base, original, before):
	pid = before['pid']
	fd = os.pidfd_open(pid)
	try:
		current = snapshot(base, original, 0)
		if instance(current) != instance(before):
			raise RuntimeError('original service changed before stop')
		signal.pidfd_send_signal(fd, signal.SIGTERM)
		poll = select.poll()
		poll.register(fd, select.POLLIN)
		if not poll.poll(45000):
			raise RuntimeError('original service did not stop gracefully; no candidate started')
	finally:
		os.close(fd)


def take_lock(fd):
	# A cron tick may win this race. In that case leave the normal service
	# alone rather than stopping the newly launched process.
	end = time.monotonic() + 3
	while time.monotonic() < end:
		try:
			fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
			return
		except BlockingIOError:
			time.sleep(0.05)
	raise RuntimeError('launch lock not acquired; another launcher may have restarted')


def run_benchmark(source, base, work, php, name):
	subprocess.run([sys.executable, '-u', str(source / 'benchmark_contention.py'),
		'--base', str(base), '--php', php, '--output', str(work / f'{name}.jsonl')], check=True)


def start_original(base, original, env):
	with (base / 'service.log').open('ab') as log:
		subprocess.Popen(['/bin/sh', str(original / 'start.sh')], env=env,
			stdin=subprocess.DEVNULL, stdout=log, stderr=subprocess.STDOUT,
			start_new_session=True)


def stop_candidate(child):
	if child is None or child.poll() is not None:
		return
	# GNU timeout forwards TERM to its child and has its own kill-after
	# protection. The independent timer also survives a dead test runner.
	try:
		child.terminate()
	except ProcessLookupError:
		pass
	child.wait(timeout=45)


def interrupted(signum, frame):
	raise KeyboardInterrupt(f'interrupted by signal {signum}')


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--base', type=Path, default=Path.home() / 'wikidebates-semantic')
	parser.add_argument('--work', type=Path, required=True)
	parser.add_argument('--php', default='php')
	args = parser.parse_args()
	base = args.base.resolve(strict=True)
	work = args.work.resolve(strict=True)
	info = work.stat()
	if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
		raise RuntimeError('work directory must be private and owned by the service user')
	os.umask(0o077)
	source = Path(__file__).resolve().parent
	original = base / 'source-search-pilot-0243908/semantic-search'
	if source == original.resolve() or subprocess.check_output(
			['git', '-C', str(original), 'rev-parse', 'HEAD'], text=True).strip() != ORIGINAL:
		raise RuntimeError('unexpected original checkout')
	if subprocess.check_output(['git', '-C', str(original), 'status', '--porcelain',
			'--untracked-files=no', '--', '.'], text=True).strip():
		raise RuntimeError('original service source has tracked changes')
	timeout = shutil.which('timeout')
	if not timeout or not hasattr(os, 'pidfd_open') or not hasattr(signal, 'pidfd_send_signal'):
		raise RuntimeError('GNU timeout and Linux pidfd support are required')
	subprocess.run([timeout, '--foreground', '--signal=TERM', '--kill-after=30s',
		'2s', '/bin/true'], check=True)
	cron = check_cron(base, original)
	with (work / 'crontab-before').open('x') as out:
		out.write(cron)
	env = dict(os.environ, WD_SEMANTIC_SHADOW_CACHE='1', WD_SEMANTIC_DEBATES='1',
		WD_SEMANTIC_BASE=str(base), WD_SEMANTIC_PYTHON=sys.executable,
		PYTHONDONTWRITEBYTECODE='1')
	env.pop('WD_SEMANTIC_INFERENCE_WAIT_MS', None)

	before = snapshot(base, original, 0)
	save(work, 'baseline-before', before)
	run_benchmark(source, base, work, args.php, 'baseline')
	after = snapshot(base, original, 0)
	save(work, 'baseline-after', after)
	if instance(before) != instance(after):
		raise RuntimeError('baseline instance changed; no switch performed')
	if check_cron(base, original) != cron:
		raise RuntimeError('cron changed; no switch performed')

	fd = os.open(base / 'run/launch.lock', os.O_RDWR | os.O_NOFOLLOW)
	child = None
	switching = False
	for sig in SIGNALS:
		signal.signal(sig, interrupted)
	try:
		lock_info = os.fstat(fd)
		if not stat.S_ISREG(lock_info.st_mode) or lock_info.st_uid != os.getuid():
			raise RuntimeError('unexpected launch lock')
		try:
			fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
		except BlockingIOError:
			pass
		else:
			raise RuntimeError('original launcher does not hold expected lock')
		switching = True
		stop_original(base, original, after)
		take_lock(fd)
		# Do not call start.sh: it would try to take the already held lock.
		# Inherit this fd so the independent supervisor also holds the lock
		# if the runner is killed. Never LOCK_UN a shared open description.
		with (work / 'candidate-service.log').open('xb') as log:
			child = subprocess.Popen([timeout, '--foreground', '--signal=TERM',
				'--kill-after=30s', '240s', sys.executable, '-u',
				str(source / 'service.py'), '--base', str(base), 'serve',
				'--debates', '--inference-wait-ms', str(CANDIDATE_WAIT)],
				env=env, stdin=subprocess.DEVNULL, stdout=log, stderr=subprocess.STDOUT,
				pass_fds=(fd,), start_new_session=True)
		candidate_before = ready(base, source, CANDIDATE_WAIT, child=child)
		save(work, 'candidate-before', candidate_before)
		run_benchmark(source, base, work, args.php, 'candidate')
		candidate_after = snapshot(base, source, CANDIDATE_WAIT)
		save(work, 'candidate-after', candidate_after)
		if instance(candidate_before) != instance(candidate_after):
			raise RuntimeError('candidate instance changed during measurement')
	finally:
		# A second interrupt must not interrupt the restoration.
		for sig in SIGNALS:
			signal.signal(sig, signal.SIG_IGN)
		try:
			stop_candidate(child)
		finally:
			os.close(fd)
			if switching:
				print('=== RESTORING ORIGINAL SERVICE ===', flush=True)
				start_original(base, original, env)
				restored = ready(base, original, 0, seconds=90)
				save(work, 'restored', restored)
				if check_cron(base, original) != cron:
					raise RuntimeError('cron changed externally during the test')
	print('=== COMPARISON COMPLETE; ORIGINAL RESTORED ===', flush=True)


if __name__ == '__main__':
	main()
