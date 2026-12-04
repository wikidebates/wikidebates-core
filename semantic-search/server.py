"""Private Unix socket transport. The model and index loader are injected once."""

import fcntl
import json
import logging
import os
import signal
import socket
import socketserver
import stat
import threading
import time
from pathlib import Path

from index import WIKIS
from observability import Metrics

VERSION = 1
MAX_REQUEST = 4096
REQUEST_SECONDS = 0.35
MAX_CONNECTIONS = 4
INFERENCE_WAIT_CHOICES_MS = (0, 40, 80)
# PHP starts its 150 ms deadline before connecting. Handler time is only
# an upper bound on the time the client has left; retain a 50 ms reserve.
PHP_BUDGET_SECONDS = 0.150
INFERENCE_RESERVE_SECONDS = 0.050


class ProtocolError(Exception):
	pass


def response(error):
	return {'ok': False, 'error': error}


def send(sock, value, deadline):
	remaining = deadline - time.monotonic()
	if remaining <= 0:
		return False
	sock.settimeout(remaining)
	sock.sendall(json.dumps(value, ensure_ascii=False, allow_nan=False).encode('utf-8') + b'\n')
	return True


def receive(sock, deadline):
	data = bytearray()
	while len(data) < MAX_REQUEST:
		remaining = deadline - time.monotonic()
		if remaining <= 0:
			raise TimeoutError
		sock.settimeout(remaining)
		part = sock.recv(min(1024, MAX_REQUEST - len(data)))
		if not part:
			raise ProtocolError
		data.extend(part)
		if b'\n' in data:
			line, tail = data.split(b'\n', 1)
			if tail:
				raise ProtocolError
			try:
				return json.loads(line.decode('utf-8'))
			except (ValueError, RecursionError) as exc:
				raise ProtocolError from exc
	raise ProtocolError


class Handler(socketserver.BaseRequestHandler):
	def handle(self):
		deadline = time.monotonic() + REQUEST_SECONDS
		try:
			try:
				value = self.server.dispatch(receive(self.request, deadline), deadline)
			except ProtocolError:
				self.server.metrics.transport_event('invalid_request')
				value = response('invalid_request')
			except TimeoutError:
				self.server.metrics.transport_event('handler_timeout')
				value = response('timeout')
			except Exception as exc:
				self.server.metrics.transport_event('handler_error')
				# No title, request body, exception message or traceback in logs.
				logging.error('request failed: %s', type(exc).__name__)
				value = response('internal_error')
			if not send(self.request, value, deadline):
				self.server.metrics.transport_event('send_deadline')
		except OSError:
			self.server.metrics.transport_event('send_error')


class Server(socketserver.ThreadingMixIn, socketserver.UnixStreamServer):
	request_queue_size = 8
	timeout = 0.2

	def __init__(self, path, indexes, encode, *, shadow=False, debates_enabled=False,
			inference_wait_ms=0):
		if type(inference_wait_ms) is not int or inference_wait_ms not in INFERENCE_WAIT_CHOICES_MS:
			raise ValueError('unsupported inference wait')
		self.inference_wait_ms = inference_wait_ms
		if set(indexes) != set(WIKIS):
			raise ValueError('both wiki indexes required')
		self.indexes = dict(indexes)
		self.debates_enabled = debates_enabled
		self.debate_indexes = {}
		self.encode = encode
		self.slots = threading.BoundedSemaphore(MAX_CONNECTIONS)
		self.inference = threading.Lock()
		self.metrics = Metrics(shadow=shadow)
		super().__init__(str(path), Handler)

	def process_request(self, request, address):
		if not self.slots.acquire(blocking=False):
			self.metrics.transport_event('connection_busy')
			try:
				if not send(request, response('busy'), time.monotonic() + 0.02):
					self.metrics.transport_event('send_deadline')
			except OSError:
				self.metrics.transport_event('send_error')
			finally:
				self.shutdown_request(request)
			return
		try:
			super().process_request(request, address)
		except BaseException:
			self.slots.release()
			raise

	def process_request_thread(self, request, address):
		try:
			super().process_request_thread(request, address)
		finally:
			self.slots.release()

	def handle_error(self, request, address):
		logging.error('connection handler failed')

	def acquire_inference(self, deadline):
		# Preserve the original immediate admission path, including the default
		# fail-fast policy. Only a contended lock may cause a bounded wait.
		if self.inference.acquire(blocking=False):
			return True
		if not self.inference_wait_ms:
			return False
		budget_deadline = deadline - REQUEST_SECONDS + PHP_BUDGET_SECONDS
		remaining = budget_deadline - time.monotonic() - INFERENCE_RESERVE_SECONDS
		wait = min(self.inference_wait_ms / 1000, remaining)
		if wait <= 0 or not self.inference.acquire(timeout=wait):
			return False
		# Scheduling may consume the reserve even after the lock is granted.
		if time.monotonic() >= budget_deadline - INFERENCE_RESERVE_SECONDS:
			self.inference.release()
			return False
		return True

	def dispatch(self, request, deadline):
		if not isinstance(request, dict) or type(request.get('version')) is not int or request['version'] != VERSION:
			raise ProtocolError
		action = request.get('action')
		if action == 'health':
			if set(request) != {'version', 'action'}:
				raise ProtocolError
			return {'ok': True, 'version': VERSION, 'pages': {
				wiki: len(index.ids) for wiki, index in self.indexes.items()
			}, 'inference_busy': self.inference.locked()}
		if action == 'metrics':
			if set(request) != {'version', 'action'}:
				raise ProtocolError
			return {'ok': True, 'version': VERSION, 'metrics': self.metrics.snapshot()}
		if action == 'debate-health':
			if set(request) != {'version', 'action'}:
				raise ProtocolError
			indexes = self.debate_indexes
			return {'ok': True, 'version': VERSION, 'enabled': self.debates_enabled,
				'pages': {wiki: len(indexes[wiki].entries) if wiki in indexes else None for wiki in WIKIS},
				'inference_busy': self.inference.locked()}
		if action not in ('search', 'debate-search', 'native-search') or set(request) != {'version', 'action', 'wiki', 'title', 'limit'}:
			raise ProtocolError
		wiki, title, limit = request['wiki'], request['title'], request['limit']
		if not isinstance(wiki, str) or wiki not in self.indexes or not isinstance(title, str):
			raise ProtocolError
		try:
			valid_title = bool(title.strip()) and len(title.encode('utf-8')) <= 255 and '\x00' not in title
		except UnicodeError:
			raise ProtocolError from None
		if not valid_title or type(limit) is not int or not 1 <= limit <= (10 if action == 'debate-search' else 30):
			raise ProtocolError
		snapshot = None
		if action in ('debate-search', 'native-search'):
			snapshot = self.debate_indexes.get(wiki) if self.debates_enabled else None
			if action == 'debate-search' and snapshot is None:
				return response('unavailable')
		started = time.monotonic()
		probe = self.metrics.begin(wiki, title)
		status = 'internal_error'
		encode_seconds = scan_seconds = None
		try:
			if time.monotonic() >= deadline:
				status = 'timeout'
				return response(status)
			if not self.acquire_inference(deadline):
				status = 'busy'
				return response(status)
			try:
				if time.monotonic() >= deadline:
					status = 'timeout'
					return response(status)
				start_encode = time.monotonic()
				vector = self.encode(title)
				encode_seconds = time.monotonic() - start_encode
				if time.monotonic() >= deadline:
					status = 'timeout'
					return response(status)
				start_scan = time.monotonic()
				if action == 'native-search':
					result = {'ok': True, 'candidates': self.indexes[wiki].search(vector, limit),
						'results': snapshot.search(vector, min(limit, 10)) if snapshot is not None else None}
				elif snapshot is not None:
					result = {'ok': True, 'results': snapshot.search(vector, limit)}
				else:
					result = {'ok': True, 'candidates': self.indexes[wiki].search(vector, limit)}
				scan_seconds = time.monotonic() - start_scan
				status = 'ok'
				return result
			finally:
				self.inference.release()
		finally:
			self.metrics.finish(wiki, probe, status, time.monotonic() - started,
				encode_seconds, scan_seconds)


def run(runtime, load, reconcile=None, *, shadow=False, debates_enabled=False,
		inference_wait_ms=0):
	"""Run in foreground, with a lifetime lock; load() returns (indexes, encode)."""
	runtime = Path(runtime)
	runtime.mkdir(mode=0o700, parents=True, exist_ok=True)
	info = runtime.lstat()
	if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
		raise RuntimeError('runtime directory must be private and owned by the service user')
	path = runtime / 'search.sock'
	fd = os.open(runtime / 'service.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
	try:
		try:
			fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
		except BlockingIOError:
			return False
		try:
			info = path.lstat()
		except FileNotFoundError:
			pass
		else:
			if not stat.S_ISSOCK(info.st_mode) or info.st_uid != os.getuid():
				raise RuntimeError('refusing to remove unexpected socket path')
			path.unlink()
		indexes, encode = load()
		stopping = threading.Event()
		previous = {}
		for sig in (signal.SIGTERM, signal.SIGINT):
			previous[sig] = signal.signal(sig, lambda *_: stopping.set())
		old_umask = os.umask(0o077)
		try:
			with Server(path, indexes, encode, shadow=shadow, debates_enabled=debates_enabled,
					inference_wait_ms=inference_wait_ms) as server:
				path.chmod(0o600)
				worker = None
				if reconcile is not None:
					worker = threading.Thread(target=reconcile, args=(server, stopping), name='reconcile')
					worker.start()
				logging.info('semantic search ready; inference_wait_ms=%d', inference_wait_ms)
				try:
					while not stopping.is_set():
						server.handle_request()
				finally:
					stopping.set()
					if worker is not None:
						worker.join()
		finally:
			os.umask(old_umask)
			for sig, handler in previous.items():
				signal.signal(sig, handler)
			try:
				path.unlink()
			except FileNotFoundError:
				pass
		return True
	finally:
		os.close(fd)
