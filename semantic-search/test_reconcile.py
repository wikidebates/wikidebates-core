import json
import sqlite3
import tempfile
import threading
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import numpy as np

from index import Index
from reconcile import Reconciler, build_index, decode_manifest, plan, publish
from storage import create_database, load_indexes, persist_changes, load_titles
from test_service import unit


def manifest(wiki, pages):
	return json.dumps({'version': 1, 'wiki': wiki, 'count': len(pages),
		'pages': [{'page_id': i, 'title': t} for i, t in pages],
		'allow_large_removal': False}).encode()


class ReconcileTest(unittest.TestCase):
	def setUp(self):
		self.temp = tempfile.TemporaryDirectory()
		self.addCleanup(self.temp.cleanup)
		self.base = Path(self.temp.name)
		self.db = self.base / 'index.sqlite3'
		self.directory = self.base / 'manifests'
		self.index = Index([1, 2, 3], ['A', 'B', 'C'], np.stack([unit(0), unit(1), unit(2)]))
		self.other = Index([2], ['Other wiki'], np.stack([unit(5)]))
		create_database(self.db, {'fr': self.index, 'en': self.other}, {})
		self.calls = []
		def encode(title):
			self.calls.append(title)
			return unit(3 if title == 'New B' else 4)
		self.server = SimpleNamespace(indexes=load_indexes(self.db), inference=threading.Lock(), encode=encode)
		self.stop = threading.Event()

	def test_incremental_roundtrip_and_restart(self):
		publish(self.directory, 'fr', manifest('fr', [(1, 'A'), (2, 'New B'), (4, 'D')]))
		with patch('reconcile.PAUSE_SECONDS', 0):
			r = Reconciler(self.db, self.directory)
			old = self.server.indexes['fr']
			r.process(self.server, self.stop, 'fr')
			self.assertEqual(self.calls, ['New B', 'D'])
			self.assertEqual(old.ids.tolist(), [1, 2, 3])
			new = self.server.indexes['fr']
			self.assertEqual(new.ids.tolist(), [1, 2, 4])
			np.testing.assert_array_equal(new.vectors[0], old.vectors[0])
			np.testing.assert_array_equal(new.vectors[1], unit(3))
			np.testing.assert_array_equal(new.vectors[2], unit(4))
			self.server.indexes = load_indexes(self.db)
			Reconciler(self.db, self.directory).process(self.server, self.stop, 'fr')
			self.assertEqual(self.calls, ['New B', 'D'])
			self.assertEqual(self.server.indexes['en'].titles, ('Other wiki',))

	def test_delete_then_restore(self):
		r = Reconciler(self.db, self.directory)
		publish(self.directory, 'fr', manifest('fr', [(1, 'A'), (2, 'B')]))
		r.process(self.server, self.stop, 'fr')
		self.assertEqual(self.calls, [])
		publish(self.directory, 'fr', manifest('fr', [(1, 'A'), (2, 'B'), (3, 'C')]))
		with patch('reconcile.PAUSE_SECONDS', 0):
			r.process(self.server, self.stop, 'fr')
		self.assertEqual(self.calls, ['C'])
		self.assertEqual(load_indexes(self.db)['fr'].titles, ('A', 'B', 'C'))

	def test_no_changes(self):
		publish(self.directory, 'fr', manifest('fr', [(3, 'C'), (1, 'A'), (2, 'B')]))
		with patch('reconcile.persist_changes') as write:
			Reconciler(self.db, self.directory).process(self.server, self.stop, 'fr')
			write.assert_not_called()
		self.assertEqual(self.calls, [])

	def test_reject_invalid_or_empty_snapshot(self):
		publish(self.directory, 'fr', manifest('fr', [(1, 'A')]))
		path = self.directory / 'fr.json'
		before = path.read_bytes()
		for raw in (b'{', manifest('en', [(1, 'A')]), manifest('fr', [(1, 'A'), (1, 'B')])):
			with self.assertRaises(ValueError):
				publish(self.directory, 'fr', raw)
			self.assertEqual(path.read_bytes(), before)
		with self.assertRaises(ValueError):
			plan(self.index, {})
		self.assertEqual(plan(self.index, {}, True), ([1, 2, 3], []))

	def test_rollback(self):
		# After the first delete, a stale second row causes the entire transaction
		# to roll back, rather than leaving the first page deleted.
		with sqlite3.connect(self.db) as db:
			db.execute("UPDATE embeddings SET title='Other B' WHERE wiki='fr' AND page_id=2")
		with self.assertRaises(ValueError):
			persist_changes(self.db, 'fr', self.index, [1, 2], {})
		self.assertEqual(load_indexes(self.db)['fr'].titles, ('A', 'Other B', 'C'))
		self.assertEqual(load_titles(self.db, 'fr'), {1: 'A', 2: 'Other B', 3: 'C'})

	def test_reject_stale_database(self):
		persist_changes(self.db, 'fr', self.index, [3], {})
		with self.assertRaises(ValueError):
			persist_changes(self.db, 'fr', self.index, [3], {})
		self.assertEqual(load_indexes(self.db)['fr'].titles, ('A', 'B'))

	def test_batched_progress(self):
		publish(self.directory, 'fr', manifest('fr', [(1, 'A'), (2, 'New B'), (4, 'D')]))
		with patch('reconcile.BATCH_SIZE', 1), patch('reconcile.PAUSE_SECONDS', 0):
			r = Reconciler(self.db, self.directory)
			r.process(self.server, self.stop, 'fr')
			self.assertEqual(load_indexes(self.db)['fr'].titles, ('A', 'New B'))
			r.process(self.server, self.stop, 'fr')
			self.assertEqual(load_indexes(self.db)['fr'].titles, ('A', 'New B', 'D'))
			self.assertEqual(self.calls, ['New B', 'D'])

	def test_return_to_previous_completed_manifest(self):
		r = Reconciler(self.db, self.directory)
		initial = manifest('fr', [(1, 'A'), (2, 'B'), (3, 'C')])
		publish(self.directory, 'fr', initial)
		r.process(self.server, self.stop, 'fr')
		publish(self.directory, 'fr', manifest('fr', [(1, 'A'), (2, 'New B'), (4, 'D')]))
		with patch('reconcile.BATCH_SIZE', 1), patch('reconcile.PAUSE_SECONDS', 0):
			r.process(self.server, self.stop, 'fr')
			publish(self.directory, 'fr', initial)
			r.process(self.server, self.stop, 'fr')
			r.process(self.server, self.stop, 'fr')
		self.assertEqual(load_titles(self.db, 'fr'), {1: 'A', 2: 'B', 3: 'C'})

	def test_superseded_manifest(self):
		publish(self.directory, 'fr', manifest('fr', [(1, 'A'), (2, 'New B')]))
		def supersede(title):
			publish(self.directory, 'fr', manifest('fr', [(1, 'A'), (2, 'B'), (3, 'C')]))
			return unit(4)
		self.server.encode = supersede
		with patch('reconcile.PAUSE_SECONDS', 0):
			Reconciler(self.db, self.directory).process(self.server, self.stop, 'fr')
		self.assertEqual(load_indexes(self.db)['fr'].titles, ('A', 'B', 'C'))


if __name__ == '__main__':
	unittest.main()
