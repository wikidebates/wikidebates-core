"""Deterministic wait-budget tests plus a real lock and Unix socket smoke test."""

import json
import socket
import tempfile
import threading
import time
import unittest
from pathlib import Path
from unittest.mock import patch

from server import REQUEST_SECONDS, Server


class FakeIndex:
	ids = [1]

	def search(self, vector, limit):
		return [{'page_id': 1, 'title': 'Fixture', 'score': 0.9}]


class FakeDebates:
	entries = {2: None}

	def search(self, vector, limit):
		row = {'page_id': 2, 'revision_id': 3, 'title': 'Debate fixture', 'score': 0.9}
		return {mode: [row] for mode in ('query-title', 'passage-title', 'passage-metadata')}


class ProbeLock:
	def __init__(self, *, timed_result=True):
		self.calls = []
		self.timed_result = timed_result
		self.released = False

	def acquire(self, blocking=True, timeout=-1):
		self.calls.append((blocking, timeout))
		return self.timed_result if timeout != -1 else False

	def release(self):
		self.released = True


def request(action='search'):
	return {'version': 1, 'action': action, 'wiki': 'fr', 'title': 'Fixture', 'limit': 5}


def make_server(path, wait_ms, encode=lambda title: title):
	server = Server(path, {'fr': FakeIndex(), 'en': FakeIndex()}, encode,
		debates_enabled=True, inference_wait_ms=wait_ms)
	server.debate_indexes = {'fr': FakeDebates(), 'en': FakeDebates()}
	return server


class InferenceWaitTests(unittest.TestCase):
	def test_default_does_not_wait(self):
		with tempfile.TemporaryDirectory() as tmp:
			with make_server(Path(tmp) / 'test.sock', 0) as server:
				with server.inference:
					self.assertEqual({'ok': False, 'error': 'busy'},
						server.dispatch(request(), time.monotonic() + REQUEST_SECONDS))
				self.assertTrue(server.dispatch(request(), time.monotonic() + REQUEST_SECONDS)['ok'])

	def test_wait_limit_and_remaining_budget(self):
		with tempfile.TemporaryDirectory() as tmp:
			with make_server(Path(tmp) / 'test.sock', 80) as server:
				for now, expected in ((10.0, 0.080), (10.075, 0.025)):
					lock = ProbeLock()
					with patch.object(server, 'inference', lock), patch('server.time.monotonic', return_value=now):
						self.assertTrue(server.acquire_inference(10.0 + REQUEST_SECONDS))
					self.assertEqual((False, -1), lock.calls[0])
					self.assertEqual(2, len(lock.calls))
					self.assertAlmostEqual(expected, lock.calls[1][1], places=7)
				lock = ProbeLock()
				with patch.object(server, 'inference', lock), patch('server.time.monotonic', return_value=10.12):
					self.assertFalse(server.acquire_inference(10.0 + REQUEST_SECONDS))
				self.assertEqual([(False, -1)], lock.calls)
				lock = ProbeLock(timed_result=False)
				with patch.object(server, 'inference', lock), patch('server.time.monotonic', return_value=10.0):
					self.assertFalse(server.acquire_inference(10.0 + REQUEST_SECONDS))
				self.assertFalse(lock.released)

	def test_release_if_reserve_lost_after_wait(self):
		with tempfile.TemporaryDirectory() as tmp:
			with make_server(Path(tmp) / 'test.sock', 80) as server:
				lock = ProbeLock()
				with patch.object(server, 'inference', lock), patch('server.time.monotonic', side_effect=[10.0, 10.11]):
					self.assertFalse(server.acquire_inference(10.0 + REQUEST_SECONDS))
				self.assertTrue(lock.released)

	def test_real_wait_expiry_and_recovery(self):
		with tempfile.TemporaryDirectory() as tmp:
			with make_server(Path(tmp) / 'test.sock', 40) as server:
				with server.inference:
					start = time.monotonic()
					self.assertEqual({'ok': False, 'error': 'busy'},
						server.dispatch(request(), start + REQUEST_SECONDS))
					self.assertGreaterEqual(time.monotonic() - start, 0.035)
				result = server.dispatch(request('native-search'), time.monotonic() + REQUEST_SECONDS)
				self.assertTrue(result['ok'])
				self.assertEqual(3, len(result['results']))
				self.assertEqual(1, len(result['candidates']))
				self.assertFalse(server.inference.locked())

	def test_real_socket_two_queries_share_one_encoder(self):
		entered = threading.Event()
		release = threading.Event()
		active = 0
		peak = 0
		calls = 0
		state_lock = threading.Lock()

		def encode(title):
			nonlocal active, peak, calls
			with state_lock:
				active += 1
				calls += 1
				peak = max(peak, active)
				first = calls == 1
			try:
				if first:
					entered.set()
					if not release.wait(1):
						raise RuntimeError('test did not release first call')
				return title
			finally:
				with state_lock:
					active -= 1

		with tempfile.TemporaryDirectory() as tmp:
			path = Path(tmp) / 'test.sock'
			with make_server(path, 80, encode) as server:
				waiting = threading.Event()
				original = server.acquire_inference

				def observed(deadline):
					if server.inference.locked():
						waiting.set()
					return original(deadline)

				server.acquire_inference = observed
				thread = threading.Thread(target=server.serve_forever, kwargs={'poll_interval': 0.01})
				thread.start()
				results = {}
				errors = []

				def call(name, payload):
					try:
						with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as conn:
							conn.settimeout(2)
							conn.connect(str(path))
							conn.sendall(json.dumps(payload).encode() + b'\n')
							with conn.makefile('rb') as stream:
								results[name] = json.loads(stream.readline())
					except Exception as exc:
						errors.append(exc)

				clients = []
				try:
					for name, payload in [('first', request()), ('second', request('native-search'))]:
						client = threading.Thread(target=call, args=(name, payload))
						clients.append(client)
						client.start()
						self.assertTrue((entered if name == 'first' else waiting).wait(1))
					release.set()
					for client in clients:
						client.join(2)
					self.assertFalse(errors)
					self.assertEqual({'first', 'second'}, set(results))
					self.assertTrue(all(result['ok'] for result in results.values()))
					self.assertEqual(2, calls)
					self.assertEqual(1, peak)
				finally:
					release.set()
					for client in clients:
						client.join(2)
					server.shutdown()
					thread.join(2)

	def test_reject_unsupported_configuration(self):
		with tempfile.TemporaryDirectory() as tmp:
			for value in (-1, 1, 81, True, 40.0):
				with self.assertRaises(ValueError):
					make_server(Path(tmp) / 'test.sock', value)


if __name__ == '__main__':
	unittest.main()
