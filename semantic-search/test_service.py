import json
import socket
import tempfile
import threading
import unittest
from pathlib import Path

import numpy as np

from index import DIMENSION, Index
from server import Server
from debate_index import Entry, Snapshot, MODES


def unit(axis):
	vector = np.zeros(DIMENSION, dtype=np.float32)
	vector[axis] = 1
	return vector


class IndexTest(unittest.TestCase):
	def test_order_and_ties(self):
		index = Index([9, 2, 4], ['Neuf', 'Deux', 'Quatre'], np.stack([unit(0), unit(0), unit(1)]))
		self.assertEqual([x['page_id'] for x in index.search(unit(0), 2)], [2, 9])
		self.assertEqual(index.search(unit(1), 1)[0]['title'], 'Quatre')

	def test_reject_bad_vectors(self):
		with self.assertRaises(ValueError):
			Index([1], ['A'], np.zeros((1, DIMENSION), dtype=np.float32))
		with self.assertRaises(ValueError):
			Index([1, 1], ['A', 'B'], np.stack([unit(0), unit(1)]))
		with self.assertRaises(ValueError):
			Index([1], ['A'], np.stack([unit(0)]).astype(np.float64))

	def test_empty_index(self):
		self.assertEqual(Index([], [], np.empty((0, DIMENSION), dtype=np.float32)).search(unit(0), 1), [])


class SocketTest(unittest.TestCase):
	def setUp(self):
		self.temp = tempfile.TemporaryDirectory()
		self.addCleanup(self.temp.cleanup)
		self.path = Path(self.temp.name) / 'search.sock'
		self.entered = threading.Event()
		self.release = threading.Event()
		indexes = {
			'fr': Index([1], ['FR'], np.stack([unit(0)])),
			'en': Index([2], ['EN'], np.stack([unit(0)])),
		}
		def encode(title):
			if title == 'slow':
				self.entered.set()
				self.release.wait(1)
			return unit(0)
		self.server = Server(self.path, indexes, encode)
		self.thread = threading.Thread(target=self.server.serve_forever, kwargs={'poll_interval': 0.01})
		self.thread.start()
		self.addCleanup(self.thread.join)
		self.addCleanup(self.server.server_close)
		self.addCleanup(self.server.shutdown)
		self.addCleanup(self.release.set)

	def request(self, data):
		with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as sock:
			sock.settimeout(2)
			sock.connect(str(self.path))
			sock.sendall(data)
			with sock.makefile('rb') as stream:
				line = stream.readline()
				return json.loads(line) if line else None

	def search(self, title='test', wiki='fr', limit=5):
		return self.request(json.dumps({'version': 1, 'action': 'search', 'wiki': wiki,
			'title': title, 'limit': limit}).encode() + b'\n')

	def test_wiki_isolation(self):
		self.assertEqual(self.search()['candidates'][0]['page_id'], 1)
		self.assertEqual(self.search(wiki='en')['candidates'][0]['page_id'], 2)

	def test_health(self):
		value = self.request(b'{"version":1,"action":"health"}\n')
		self.assertEqual(value['pages'], {'fr': 1, 'en': 1})

	def test_invalid(self):
		for payload in (b'bad\n', b'[]\n', b'{"version":true,"action":"health"}\n', b'x' * 4096):
			self.assertEqual(self.request(payload)['error'], 'invalid_request')
		self.assertEqual(self.search(wiki='de')['error'], 'invalid_request')
		self.assertEqual(self.search(title='a' * 256)['error'], 'invalid_request')
		self.assertEqual(self.search(limit=True)['error'], 'invalid_request')
		self.assertEqual(self.search(title='\ud800')['error'], 'invalid_request')

	def test_busy_and_health(self):
		result = []
		worker = threading.Thread(target=lambda: result.append(self.search('slow')))
		worker.start()
		try:
			self.assertTrue(self.entered.wait(1))
			self.assertEqual(self.search()['error'], 'busy')
			self.assertTrue(self.request(b'{"version":1,"action":"health"}\n')['inference_busy'])
		finally:
			self.release.set()
			worker.join()
		self.assertEqual(result[0]['candidates'][0]['page_id'], 1)

	def test_debates_opt_in_and_shared_inference(self):
		payload = {'version': 1, 'action': 'debate-search', 'wiki': 'fr', 'title': 'test', 'limit': 5}
		query = lambda: self.request(json.dumps(payload).encode() + b'\n')
		health = lambda: self.request(b'{"version":1,"action":"debate-health"}\n')
		self.assertFalse(health()['enabled'])
		self.assertEqual(query()['error'], 'unavailable')
		self.server.debates_enabled = True
		self.assertEqual(health()['pages'], {'fr': None, 'en': None})
		self.assertEqual(query()['error'], 'unavailable')
		self.server.debate_indexes = {'fr': Snapshot({4: Entry(9, 'Debate', 'Debate', (unit(0), unit(1), unit(0)))})}
		self.assertEqual(health()['pages'], {'fr': 1, 'en': None})
		result = query()
		self.assertEqual(tuple(result['results']), MODES)
		for items in result['results'].values():
			self.assertEqual(items[0]['page_id'], 4)
			self.assertEqual(items[0]['revision_id'], 9)
		self.assertEqual(self.search()['candidates'][0]['page_id'], 1)
		self.assertEqual(self.request(b'{"version":1,"action":"health"}\n')['pages'], {'fr': 1, 'en': 1})
		with self.server.inference:
			self.assertEqual(query()['error'], 'busy')
		payload['wiki'] = 'en'
		self.assertEqual(query()['error'], 'unavailable')
		payload['limit'] = 11
		self.assertEqual(query()['error'], 'invalid_request')

	def test_native_search_encodes_once_and_preserves_partial_availability(self):
		calls = []
		self.server.encode = lambda title: calls.append(title) or unit(0)
		payload = {'version': 1, 'action': 'native-search', 'wiki': 'fr', 'title': 'Topic', 'limit': 20}
		query = lambda: self.request(json.dumps(payload).encode() + b'\n')
		result = query()
		self.assertEqual(result['candidates'][0]['page_id'], 1)
		self.assertIsNone(result['results'])
		self.assertEqual(calls, ['Topic'])
		self.server.debates_enabled = True
		self.server.debate_indexes = {'fr': Snapshot({4: Entry(9, 'Debate', 'Debate', (unit(0), unit(1), unit(0)))})}
		result = query()
		self.assertEqual(calls, ['Topic', 'Topic'])
		self.assertEqual(result['candidates'][0]['page_id'], 1)
		for items in result['results'].values():
			self.assertEqual(items[0]['page_id'], 4)
		with self.server.inference:
			self.assertEqual(query()['error'], 'busy')
		self.assertEqual(len(calls), 2)
		payload['wiki'] = 'en'
		result = query()
		self.assertEqual(result['candidates'][0]['page_id'], 2)
		self.assertIsNone(result['results'])
		payload['limit'] = 31
		self.assertEqual(query()['error'], 'invalid_request')
		self.assertEqual(len(calls), 3)
		self.assertEqual(set(self.search()), {'ok', 'candidates'})

	def test_hybrid_metrics_and_duplicate_protocol(self):
		calls = []
		self.server.encode = lambda title: calls.append(title) or unit(0)
		self.server.debates_enabled = True
		self.server.debate_indexes = {'fr': Snapshot({4: Entry(9, 'Debate', 'Debate', (unit(0), unit(1), unit(0)))})}
		def request(action, **extra):
			return self.request(json.dumps({'version': 1, 'action': action, **extra}).encode() + b'\n')
		query = {'wiki': 'fr', 'title': 'Topic', 'limit': 5}
		self.assertEqual(set(request('search', **query)), {'ok', 'candidates'})
		self.assertEqual(set(request('debate-search', **query)), {'ok', 'results'})
		self.assertEqual(set(request('native-search', **query)), {'ok', 'candidates', 'results'})
		with self.server.inference:
			self.assertEqual(request('native-search', **query)['error'], 'busy')
		self.assertEqual(request('debate-search', **dict(query, wiki='en'))['error'], 'unavailable')
		self.assertTrue(request('debate-health')['enabled'])
		self.assertTrue(request('health')['ok'])
		metrics = request('metrics')['metrics']
		self.assertEqual(calls, ['Topic'] * 3)
		self.assertEqual(metrics['wikis']['fr']['statuses']['ok'], 3)
		self.assertEqual(metrics['wikis']['fr']['statuses']['busy'], 1)
		self.assertEqual(metrics['wikis']['fr']['encode']['n'], 3)
		self.assertEqual(metrics['wikis']['fr']['scan']['n'], 3)
		self.assertEqual(sum(metrics['wikis']['en']['statuses'].values()), 0)
		self.assertNotIn('Topic', json.dumps(metrics))

	def test_expired_inference(self):
		self.assertIsNone(self.search('slow'))
		self.release.set()


if __name__ == '__main__':
	unittest.main()
