"""Synthetic tests: private metrics, shadow reuse and unchanged search behavior."""

import json
import socket
import tempfile
import threading
import time
import unittest
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
from unittest.mock import patch

from observability import BOUNDS_MS, Histogram, Metrics
from metrics_delta import summarize
from server import Server


class Clock:
	def __init__(self):
		self.now = 0.0

	def __call__(self):
		return self.now


class MetricsTest(unittest.TestCase):
	def test_histogram_boundaries(self):
		hist = Histogram()
		for value in (0, 0.001, 0.0011, 0.1, 2):
			hist.add(value)
		value = hist.snapshot()
		self.assertEqual(5, value['n'])
		self.assertEqual(2, value['counts'][0])
		self.assertEqual(1, value['counts'][1])
		self.assertEqual(1, value['counts'][BOUNDS_MS.index(100)])
		self.assertEqual(1, value['counts'][-1])
		self.assertEqual(2000, value['max_ms'])
		self.assertAlmostEqual(2102.1, value['sum_ms'])

	def test_disabled(self):
		m = Metrics()
		probe = m.begin('fr', 'private title')
		self.assertEqual((None, False), probe)
		m.finish('fr', probe, 'ok', 0.025, 0.020, 0.003)
		s = m.snapshot()
		self.assertFalse(s['shadow_enabled'])
		self.assertEqual(1, s['wikis']['fr']['statuses']['ok'])
		self.assertEqual(1, s['wikis']['fr']['encode']['n'])
		self.assertEqual(1, s['wikis']['fr']['scan']['n'])
		self.assertEqual(0, s['wikis']['fr']['shadow']['entries'])
		self.assertEqual(0, s['wikis']['fr']['shadow']['misses'])

	def test_shadow_fixed_expiry_and_failed_miss(self):
		clock = Clock()
		m = Metrics(shadow=True, clock=clock)
		title = 'private title'
		probe = m.begin('fr', title)
		m.finish('fr', probe, 'busy', 0.001)
		self.assertFalse(m.begin('fr', title)[1])
		m.finish('fr', m.begin('fr', title), 'ok', 0.025)
		self.assertFalse(m.begin('en', title)[1])
		clock.now = 299
		probe = m.begin('fr', title)
		self.assertTrue(probe[1])
		m.finish('fr', probe, 'busy', 0.001)
		m.finish('fr', m.begin('fr', title), 'ok', 0.025)
		clock.now = 300
		self.assertFalse(m.begin('fr', title)[1])
		s = m.snapshot()
		stats = s['wikis']['fr']['shadow']
		self.assertEqual(2, stats['hits'])
		self.assertEqual(2, stats['misses'])
		self.assertEqual(1, stats['busy_hits'])
		self.assertEqual(1, stats['expired'])
		self.assertEqual(0, stats['entries'])
		self.assertNotIn(title, json.dumps(s))
		self.assertNotIn('keys', s['wikis']['fr'])
		self.assertNotEqual(s['instance_id'], Metrics().snapshot()['instance_id'])

	def test_capacity_fifo(self):
		m = Metrics(shadow=True)
		with patch('observability.SHADOW_CAPACITY', 2):
			for title in ('A', 'B', 'C'):
				m.finish('fr', m.begin('fr', title), 'ok', 0.025)
			self.assertFalse(m.begin('fr', 'A')[1])
			self.assertTrue(m.begin('fr', 'B')[1])
			s = m.snapshot()['wikis']['fr']['shadow']
			self.assertEqual(2, s['entries'])
			self.assertEqual(1, s['evictions'])

	def test_thread_safe_counters(self):
		m = Metrics(shadow=True)
		def run(i):
			wiki = 'fr' if i % 2 else 'en'
			m.finish(wiki, m.begin(wiki, 'same'), 'ok', 0.025)
			m.transport_event('send_error')
		with ThreadPoolExecutor(max_workers=8) as pool:
			list(pool.map(run, range(400)))
		s = m.snapshot()
		self.assertEqual(400, s['transport']['send_error'])
		for wiki in ('fr', 'en'):
			data = s['wikis'][wiki]
			self.assertEqual(200, data['statuses']['ok'])
			self.assertEqual(200, data['dispatch']['ok']['n'])
			self.assertEqual(200, data['shadow']['hits'] + data['shadow']['misses'])
			self.assertEqual(1, data['shadow']['entries'])

	def test_delta_and_restart_detection(self):
		clock = Clock()
		m = Metrics(shadow=True, clock=clock)
		m.finish('fr', m.begin('fr', 'A'), 'ok', 0.021, 0.020, 0.001)
		before = m.snapshot()
		clock.now = 10
		m.finish('fr', m.begin('fr', 'A'), 'ok', 0.022, 0.020, 0.002)
		m.finish('fr', m.begin('fr', 'A'), 'busy', 0.001)
		m.transport_event('connection_busy')
		after = m.snapshot()
		s = summarize(before, after)
		self.assertEqual(2, s['wikis']['fr']['searches'])
		self.assertEqual(50, s['wikis']['fr']['success_pct'])
		self.assertEqual(100, s['wikis']['fr']['shadow']['hit_pct'])
		self.assertEqual(1, s['wikis']['fr']['shadow']['busy_hits'])
		self.assertEqual(30, s['wikis']['fr']['dispatch']['ok']['p95_bucket_ms'])
		self.assertEqual(20, s['wikis']['fr']['encode']['mean_ms'])
		self.assertEqual(1, s['transport']['connection_busy'])
		self.assertIsNone(s['wikis']['en']['success_pct'])
		with self.assertRaises(ValueError):
			summarize(before, Metrics(shadow=True, clock=clock).snapshot())
		with self.assertRaises(ValueError):
			summarize(after, before)


class FakeIndex:
	ids = [1]

	def search(self, vector, limit):
		return [{'page_id': 1, 'title': 'public result', 'score': 0.99}]


class ServerMetricsTest(unittest.TestCase):
	def test_socket_and_unchanged_inference(self):
		with tempfile.TemporaryDirectory() as directory:
			path = Path(directory) / 'test.sock'
			calls = []
			def encode(title):
				calls.append(title)
				return None
			with Server(path, {'fr': FakeIndex(), 'en': FakeIndex()}, encode,
				shadow=True) as server:
				thread = threading.Thread(target=server.serve_forever, kwargs={'poll_interval': 0.01})
				thread.start()
				def request(action, **extra):
					with socket.socket(socket.AF_UNIX) as sock:
						sock.settimeout(2)
						sock.connect(str(path))
						sock.sendall(json.dumps({'version': 1, 'action': action, **extra}).encode() + b'\n')
						with sock.makefile('rb') as stream:
							return json.loads(stream.readline())
				try:
					query = {'wiki': 'fr', 'title': 'private title', 'limit': 3}
					first = request('search', **query)
					second = request('search', **query)
					self.assertEqual(first, second)
					self.assertEqual(2, len(calls))
					with server.inference:
						self.assertEqual({'ok': False, 'error': 'busy'}, request('search', **query))
						health = request('health')
						self.assertEqual({'ok': True, 'version': 1,
							'pages': {'fr': 1, 'en': 1}, 'inference_busy': True}, health)
						metrics = request('metrics')['metrics']
					self.assertEqual({'ok': False, 'error': 'invalid_request'}, request('metrics', title='invalid'))
					self.assertEqual(1, request('metrics')['metrics']['transport']['invalid_request'])
					data = metrics['wikis']['fr']
					self.assertEqual(2, data['statuses']['ok'])
					self.assertEqual(1, data['statuses']['busy'])
					self.assertEqual(2, data['encode']['n'])
					self.assertEqual(2, data['scan']['n'])
					self.assertEqual(2, data['shadow']['hits'])
					self.assertEqual(1, data['shadow']['busy_hits'])
					self.assertNotIn(query['title'], json.dumps(metrics))
					self.assertEqual(2, len(calls))
				finally:
					server.shutdown()
					thread.join(2)

	def test_timeout_and_exception_accounting(self):
		with tempfile.TemporaryDirectory() as directory:
			def fail(title):
				raise RuntimeError('private title')
			with Server(Path(directory) / 'test.sock',
				{'fr': FakeIndex(), 'en': FakeIndex()}, fail) as server:
				query = {'version': 1, 'action': 'search', 'wiki': 'en', 'title': 'title', 'limit': 3}
				self.assertEqual({'ok': False, 'error': 'timeout'}, server.dispatch(query, time.monotonic() - 1))
				with self.assertRaises(RuntimeError):
					server.dispatch(query, time.monotonic() + 1)
				data = server.metrics.snapshot()['wikis']['en']
				self.assertEqual(1, data['statuses']['timeout'])
				self.assertEqual(1, data['statuses']['internal_error'])
				self.assertEqual(0, data['encode']['n'])
				self.assertFalse(server.inference.locked())


if __name__ == '__main__':
	unittest.main()
