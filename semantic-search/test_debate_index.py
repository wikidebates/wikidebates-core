import json
import tempfile
import threading
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import numpy as np

from debate_index import DebateReconciler, decode, load, plan, replace_file
from index import DIMENSION


def unit(axis):
	v = np.zeros(DIMENSION, dtype=np.float32)
	v[axis] = 1
	return v


def export(rows, wiki='fr', changed=0):
	return json.dumps({'version': 1, 'wiki': wiki,
		'stats': {'category_candidates': len(rows) + changed, 'withheld': 0, 'not_literal_debate': 0,
			'changed': changed, 'debates': len(rows), 'with_metadata': sum(bool(r[3]) for r in rows)},
		'pages': [{'page_id': i, 'revision_id': rev, 'title': title, 'metadata': meta}
			for i, rev, title, meta in rows]}).encode()


class DebateIndexTest(unittest.TestCase):
	def setUp(self):
		temp = tempfile.TemporaryDirectory()
		self.addCleanup(temp.cleanup)
		self.directory = Path(temp.name)
		self.path = self.directory / 'fr.sqlite3'
		self.calls = []
		def encode(text):
			self.calls.append(('query', text))
			return unit(0)
		def passage(text):
			self.calls.append(('passage', text))
			return unit(1)
		encode.passage = passage
		self.server = SimpleNamespace(encode=encode, inference=threading.Lock(), debate_indexes={}, indexes={'fr': object()})
		self.old_arguments = self.server.indexes
		self.stop = threading.Event()
		self.reconciler = DebateReconciler(self.directory)
		pause = patch('debate_index.PAUSE', 0)
		pause.start()
		self.addCleanup(pause.stop)

	def publish(self, rows, wiki='fr'):
		replace_file(self.directory / f'{wiki}.json', lambda path: Path(path).write_bytes(export(rows, wiki)))

	def process(self, wiki='fr'):
		self.reconciler.process(self.server, self.stop, wiki)

	def test_export_validation(self):
		rows = [(1, 2, 'Title', ['Topic'])]
		self.assertEqual(decode(export(rows), 'fr'), {1: (2, 'Title', 'Title\nTopic')})
		for raw in [export(rows, 'en'), export(rows, changed=1), export(rows * 2), export([]), export([(1, 0, 'Title', [])])]:
			with self.assertRaises(ValueError):
				decode(raw, 'fr')
		with self.assertRaises(ValueError):
			plan(dict.fromkeys(range(10)), {1: (2, 'A', 'A')})

	def test_incremental_roundtrip_and_restart(self):
		self.publish([(1, 10, 'A', ['Topic']), (2, 20, 'B', [])])
		self.process()
		self.assertEqual(len(self.calls), 6)
		old = self.server.debate_indexes['fr']
		self.calls.clear()
		self.publish([(1, 11, 'A', ['Changed']), (2, 21, 'B', [])])
		self.process()
		self.assertEqual(self.calls, [('passage', 'A\nChanged')])
		new = self.server.debate_indexes['fr']
		self.assertEqual(new.entries[2].revision, 21)
		np.testing.assert_array_equal(old.entries[1].vectors[0], new.entries[1].vectors[0])
		self.assertEqual(new.search(unit(0), 1)['query-title'][0]['revision_id'], 11)
		self.server.debate_indexes = {}
		self.reconciler = DebateReconciler(self.directory)
		self.process()
		self.assertEqual(self.calls, [('passage', 'A\nChanged')])
		self.assertEqual(load(self.path, 'fr').entries[1].revision, 11)
		self.assertIs(self.server.indexes, self.old_arguments)

	def test_atomic_complete_snapshot(self):
		self.publish([(1, 10, 'A', []), (2, 20, 'B', [])])
		with patch('debate_index.BATCH', 1):
			self.process()
			self.assertFalse(self.path.exists())
			self.assertNotIn('fr', self.server.debate_indexes)
			self.process()
		self.assertEqual(len(self.server.debate_indexes['fr'].entries), 2)
		self.publish([(1, 11, 'New A', []), (2, 21, 'New B', [])])
		with patch('debate_index.BATCH', 1):
			self.process()
			self.assertEqual(load(self.path, 'fr').entries[1].title, 'A')
			self.process()
		self.assertEqual(load(self.path, 'fr').entries[1].title, 'New A')

	def test_superseded_inventory(self):
		self.publish([(1, 10, 'A', []), (2, 20, 'B', [])])
		with patch('debate_index.BATCH', 1):
			self.process()
			self.publish([(3, 30, 'C', [])])
			self.process()
		self.assertEqual(list(load(self.path, 'fr').entries), [3])

	def test_wiki_isolation_and_corruption(self):
		self.publish([(1, 10, 'A', [])])
		self.publish([(1, 20, 'English', [])], 'en')
		self.process()
		self.process('en')
		self.assertEqual(self.server.debate_indexes['en'].entries[1].title, 'English')
		with self.assertRaises(ValueError):
			load(self.path, 'en')
		self.path.chmod(0o644)
		with self.assertRaises(ValueError):
			load(self.path, 'fr')
		self.server.debate_indexes = {}
		self.reconciler = DebateReconciler(self.directory)
		self.reconciler.step(self.server, self.stop)
		self.assertNotIn('fr', self.server.debate_indexes)
		self.assertIn('en', self.server.debate_indexes)
		self.assertIs(self.server.indexes, self.old_arguments)

	def test_removal_without_reencoding_and_unchanged(self):
		self.publish([(1, 10, 'A', []), (2, 20, 'B', [])])
		self.process()
		self.calls.clear()
		self.publish([(1, 10, 'A', [])])
		self.process()
		self.assertEqual(list(load(self.path, 'fr').entries), [1])
		self.assertEqual(self.calls, [])
		with patch('debate_index.save') as save:
			self.publish([(1, 10, 'A', [])])
			self.process()
			save.assert_not_called()


if __name__ == '__main__':
	unittest.main()
