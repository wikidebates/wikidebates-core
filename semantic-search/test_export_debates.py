"""Temporary-fixture tests for scheduled debate export; never touch a live wiki."""

import contextlib
import io
import tempfile
import unittest
from pathlib import Path
from unittest.mock import patch

from debate_index import Entry, Snapshot, save
from export_debates import check, prepare, refresh
from test_debate_index import export, unit


class ExportDebatesTests(unittest.TestCase):
	def setUp(self):
		temp = tempfile.TemporaryDirectory()
		self.addCleanup(temp.cleanup)
		self.base = Path(temp.name)
		self.directory = self.base / 'state/debates'
		self.directory.mkdir(parents=True, mode=0o700)
		self.initial = {'fr': [(1, 10, 'A', ['Topic'])], 'en': [(1, 20, 'English', [])]}
		self.target = {'fr': [(1, 11, 'A', ['Topic'])], 'en': [(1, 21, 'English', ['New topic'])]}
		for wiki, rows in self.initial.items():
			self.write_snapshot(wiki, rows)
			self.write_manifest(wiki, rows)
		self.stdout = io.StringIO()

	def write_snapshot(self, wiki, rows):
		entries = {pid: Entry(rev, title, '\n'.join(dict.fromkeys([title, *metadata])),
			(unit(0), unit(1), unit(2))) for pid, rev, title, metadata in rows}
		save(self.directory / f'{wiki}.sqlite3', wiki, Snapshot(entries))

	def write_manifest(self, wiki, rows):
		path = self.directory / f'{wiki}.json'
		path.write_bytes(export(rows, wiki))
		path.chmod(0o600)
		return path

	def fake_export(self, command, **kwargs):
		wiki = next(arg.split('=', 1)[1] for arg in command if arg.startswith('--wiki='))
		path = Path(next(arg.split('=', 1)[1] for arg in command if arg.startswith('--output=')))
		path.write_bytes(export(self.target[wiki], wiki))
		path.chmod(0o600)

	def run_refresh(self, publish):
		with patch('export_debates.subprocess.run', side_effect=self.fake_export), contextlib.redirect_stdout(self.stdout):
			refresh(self.base, self.base, 'php', publish)

	def test_preview_and_idempotent_publish_while_pending(self):
		fr = self.directory / 'fr.json'
		en = self.directory / 'en.json'
		initial_bytes = fr.read_bytes(), en.read_bytes()
		self.run_refresh(False)
		self.assertEqual(initial_bytes, (fr.read_bytes(), en.read_bytes()))
		self.run_refresh(True)
		self.assertEqual(fr.read_bytes(), export(self.target['fr'], 'fr'))
		self.assertEqual(en.read_bytes(), export(self.target['en'], 'en'))
		_, report = prepare(self.directory, 'fr', fr)
		self.assertEqual(1, report['revision_only'])
		self.assertFalse(report['needs_publish'])
		self.assertFalse(report['snapshot_matches_target'])
		stamps = fr.stat().st_ino, en.stat().st_ino
		with patch('export_debates.replace_file') as replace:
			self.run_refresh(True)
			replace.assert_not_called()
		self.assertEqual(stamps, (fr.stat().st_ino, en.stat().st_ino))
		with contextlib.redirect_stdout(self.stdout):
			self.assertEqual(1, check(self.base))
			for wiki, rows in self.target.items():
				self.write_snapshot(wiki, rows)
			self.assertEqual(0, check(self.base))

	def test_invalid_second_export_does_not_publish_first(self):
		fr = self.directory / 'fr.json'
		before = fr.read_bytes()
		self.target['en'] = []
		with self.assertRaises(ValueError):
			self.run_refresh(True)
		self.assertEqual(before, fr.read_bytes())

	def test_mass_removal_and_missing_snapshot_are_refused(self):
		rows = [(i, i + 100, f'Title {i}', []) for i in range(1, 11)]
		self.write_snapshot('fr', rows)
		with self.assertRaises(ValueError):
			self.run_refresh(True)
		(self.directory / 'fr.sqlite3').unlink()
		with self.assertRaises(FileNotFoundError):
			self.run_refresh(True)


if __name__ == '__main__':
	unittest.main()
