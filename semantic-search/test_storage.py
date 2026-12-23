import json
import sqlite3
import tempfile
import unittest
from pathlib import Path

import numpy as np

from import_benchmark import split_corpus, verify_phase5
from storage import create_database, load_indexes
from test_service import unit


class StorageTest(unittest.TestCase):
	def setUp(self):
		self.temp = tempfile.TemporaryDirectory()
		self.addCleanup(self.temp.cleanup)
		self.path = Path(self.temp.name)
		self.db = self.path / 'index.sqlite3'
		self.corpus = [
			{'lang': 'en', 'pageid': 7, 'title': 'First'},
			{'lang': 'fr', 'pageid': 9, 'title': 'Neuf'},
			{'lang': 'fr', 'pageid': 7, 'title': 'Sept'},
		]
		self.vectors = np.stack([unit(0), unit(1), unit(2)])
		self.indexes = split_corpus(self.corpus, self.vectors)

	def test_round_trip(self):
		create_database(self.db, self.indexes, {'source': 'test'})
		loaded = load_indexes(self.db)
		self.assertEqual(loaded['fr'].ids.tolist(), [7, 9])
		self.assertEqual(loaded['fr'].titles, ('Sept', 'Neuf'))
		self.assertEqual(loaded['fr'].search(unit(2), 1)[0]['page_id'], 7)
		self.assertEqual(loaded['en'].search(unit(0), 1)[0]['title'], 'First')
		self.assertEqual(self.db.stat().st_mode & 0o777, 0o600)

	def test_no_overwrite(self):
		create_database(self.db, self.indexes, {})
		before = self.db.read_bytes()
		with self.assertRaises(FileExistsError):
			create_database(self.db, self.indexes, {})
		self.assertEqual(self.db.read_bytes(), before)

	def test_reject_incompatible_metadata(self):
		create_database(self.db, self.indexes, {})
		with sqlite3.connect(self.db) as db:
			db.execute("UPDATE metadata SET value='wrong' WHERE key='model_revision'")
		with self.assertRaises(ValueError):
			load_indexes(self.db)

	def test_reject_public_database(self):
		create_database(self.db, self.indexes, {})
		self.db.chmod(0o644)
		with self.assertRaises(ValueError):
			load_indexes(self.db)

	def test_phase5_checks_mapping_not_row_order(self):
		for wiki, index in self.indexes.items():
			order = np.argsort(index.ids)
			(self.path / f'ids-{wiki}.json').write_text(json.dumps(index.ids[order].tolist()))
			index.vectors[order].astype('<f4').tofile(self.path / f'vectors-{wiki}.bin')
		verify_phase5(self.indexes, self.path)
		with (self.path / 'vectors-fr.bin').open('r+b') as stream:
			stream.write(unit(0).tobytes())
		with self.assertRaises(ValueError):
			verify_phase5(self.indexes, self.path)

	def test_reject_duplicate_and_misaligned_corpus(self):
		with self.assertRaises(ValueError):
			split_corpus(self.corpus + [self.corpus[2]], np.vstack([self.vectors, unit(3)]))
		with self.assertRaises(ValueError):
			split_corpus(self.corpus, self.vectors[:2])


if __name__ == '__main__':
	unittest.main()
