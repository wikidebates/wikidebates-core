"""Command-line entry point for the private semantic service."""

import os

# Set before importing NumPy or ONNX Runtime. One BLAS thread for the scan.
os.environ['OPENBLAS_NUM_THREADS'] = '1'
os.environ['OMP_NUM_THREADS'] = '1'
os.environ['MKL_NUM_THREADS'] = '1'
os.environ['TOKENIZERS_PARALLELISM'] = 'false'

import argparse
import json
import logging
import socket
import signal
import time
from pathlib import Path

from encoder import Encoder, verify_encoder
from index import MODEL_REVISION
from server import INFERENCE_WAIT_CHOICES_MS, run
from reconcile import Reconciler
from storage import load_indexes

MAX_RESPONSE = 65536
DEFAULT_SNAPSHOT = Path.home() / '.cache/huggingface/hub/models--intfloat--multilingual-e5-base/snapshots' / MODEL_REVISION


def request(path, payload, timeout=1.0):
	deadline = time.monotonic() + timeout
	with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as sock:
		sock.settimeout(timeout)
		sock.connect(str(path))
		sock.settimeout(max(0.001, deadline - time.monotonic()))
		sock.sendall(json.dumps(payload, ensure_ascii=False).encode('utf-8') + b'\n')
		data = bytearray()
		while len(data) < MAX_RESPONSE:
			remaining = deadline - time.monotonic()
			if remaining <= 0:
				raise TimeoutError('response deadline')
			sock.settimeout(remaining)
			part = sock.recv(min(4096, MAX_RESPONSE - len(data)))
			if not part:
				raise ConnectionError('no complete response')
			data.extend(part)
			if b'\n' in data:
				line, tail = data.split(b'\n', 1)
				if tail:
					raise ValueError('unexpected response data')
				value = json.loads(line.decode('utf-8'))
				if not isinstance(value, dict) or type(value.get('ok')) is not bool:
					raise ValueError('invalid response')
				return value
		raise ValueError('response too large')


def load(database, snapshot):
	start = time.monotonic()
	indexes = load_indexes(database)
	encoder = Encoder(snapshot)
	witnesses = verify_encoder(indexes, encoder)
	logging.info('model and indexes ready in %.3f s; witnesses=%s', time.monotonic() - start, json.dumps(witnesses))
	return indexes, encoder


def guarded(seconds, callback, *args):
	# Only the standalone Unix daemon uses this process-wide alarm. A single
	# inference is allowed at a time; the kernel terminates a stuck process
	# even when native code cannot return to Python. No writes during inference.
	signal.alarm(seconds)
	try:
		return callback(*args)
	finally:
		signal.alarm(0)


def load_daemon(database, snapshot):
	indexes, encoder = guarded(180, load, database, snapshot)
	def encode(title):
		return guarded(15, encoder, title)
	encode.passage = lambda title: guarded(15, encoder.encode, [title], 'passage: ')[0]
	return indexes, encode


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--base', type=Path, default=Path.home() / 'wikidebates-semantic')
	parser.add_argument('--snapshot', type=Path, default=DEFAULT_SNAPSHOT)
	sub = parser.add_subparsers(dest='command', required=True)
	serve = sub.add_parser('serve')
	serve.add_argument('--debates', action='store_true', help='Enable the separate experimental debate indexes')
	serve.add_argument('--inference-wait-ms', type=int, choices=INFERENCE_WAIT_CHOICES_MS, default=0,
		help='Experimental bounded wait for the single inference lock; zero preserves immediate busy')
	sub.add_parser('verify')
	sub.add_parser('health')
	sub.add_parser('metrics')
	sub.add_parser('debate-health')
	debate = sub.add_parser('debate-search')
	debate.add_argument('wiki', choices=['fr', 'en'])
	debate.add_argument('title')
	debate.add_argument('--limit', type=int, default=5)
	search = sub.add_parser('search')
	search.add_argument('wiki', choices=['fr', 'en'])
	search.add_argument('title')
	search.add_argument('--limit', type=int, default=5)
	args = parser.parse_args()
	logging.basicConfig(level=logging.INFO, format='%(asctime)s %(levelname)s %(message)s')
	os.umask(0o077)
	database = args.base / 'state/index.sqlite3'
	runtime = args.base / 'run'
	try:
		if args.command == 'serve':
			signal.signal(signal.SIGALRM, signal.SIG_DFL)
			reconciler = Reconciler(database, args.base / 'state/manifests')
			worker = reconciler.run
			if args.debates:
				from debate_index import DebateReconciler
				debates = DebateReconciler(args.base / 'state/debates')
				worker = lambda server, stop: reconciler.run(server, stop, debates.step)
			started = run(runtime, lambda: load_daemon(database, args.snapshot), worker,
					shadow=os.environ.get('WD_SEMANTIC_SHADOW_CACHE') == '1', debates_enabled=args.debates,
					inference_wait_ms=args.inference_wait_ms)
			if not started:
				logging.info('another instance holds the service lock')
			return 0
		if args.command == 'verify':
			load(database, args.snapshot)
			return 0
		payload = {'version': 1, 'action': args.command}
		if args.command in ('search', 'debate-search'):
			payload.update(wiki=args.wiki, title=args.title, limit=args.limit)
		result = request(runtime / 'search.sock', payload)
		print(json.dumps(result, ensure_ascii=False, allow_nan=False))
		return 0 if result['ok'] else 1
	except Exception as exc:
		# Do not include arbitrary exception text (it may contain a query).
		logging.error('%s failed: %s', args.command, type(exc).__name__)
		return 1


if __name__ == '__main__':
	raise SystemExit(main())
