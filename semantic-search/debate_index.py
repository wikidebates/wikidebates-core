"""Optional incremental debate snapshots, separate from the duplicate index."""

import argparse
import json
import logging
import os
import sqlite3
import stat
import tempfile
from contextlib import closing
from pathlib import Path
from typing import NamedTuple

import numpy as np

from index import DIMENSION, MODEL_REVISION, WIKIS, Index
from storage import private_directory
from reconcile import file_stamp

MODES = ('query-title', 'passage-title', 'passage-metadata')
SIGNATURE = 'debates-v1:' + MODEL_REVISION + ':128:query/passage'
MAX_PAGES = 5000
MAX_EXPORT = 16 * 1024 * 1024
MAX_DATABASE = 80 * 1024 * 1024
BATCH = 8
PAUSE = 0.10


class Entry(NamedTuple):
	revision: int
	title: str
	enriched: str
	vectors: tuple


def valid_text(value, bound):
	return isinstance(value, str) and bool(value.strip()) and '\x00' not in value and len(value.encode('utf-8')) <= bound


def decode(raw, wiki):
	if wiki not in WIKIS or len(raw) > MAX_EXPORT:
		raise ValueError('invalid debate export bounds')
	data = json.loads(raw)
	if not isinstance(data, dict) or type(data.get('version')) is not int or data['version'] != 1 or data.get('wiki') != wiki:
		raise ValueError('invalid debate export')
	pages, stats = data.get('pages'), data.get('stats')
	if not isinstance(pages, list) or not 1 <= len(pages) <= MAX_PAGES or not isinstance(stats, dict):
		raise ValueError('invalid debate inventory')
	keys = ('category_candidates', 'withheld', 'not_literal_debate', 'changed', 'debates', 'with_metadata')
	if any(type(stats.get(k)) is not int or stats[k] < 0 for k in keys) or stats['changed'] or stats['debates'] != len(pages) or stats['category_candidates'] != len(pages) + stats['withheld'] + stats['not_literal_debate'] or stats['category_candidates'] > MAX_PAGES:
		raise ValueError('incomplete debate inventory')
	result = {}
	with_metadata = 0
	for page in pages:
		pid, rev, title, metadata = (page[k] for k in ('page_id', 'revision_id', 'title', 'metadata'))
		if type(pid) is not int or not 0 < pid < 2**63 or pid in result or type(rev) is not int or not 0 < rev < 2**63 or not valid_text(title, 255) or not isinstance(metadata, list) or len(metadata) > 3 or any(not valid_text(s, 1600) or len(s) > 400 for s in metadata):
			raise ValueError('invalid debate page')
		with_metadata += bool(metadata)
		result[pid] = (rev, title, '\n'.join(dict.fromkeys([title, *metadata])))
	if with_metadata != stats['with_metadata']:
		raise ValueError('inconsistent metadata count')
	return result


def check_file(info, bound):
	if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077 or info.st_size > bound:
		raise ValueError('not a bounded private regular file')


def read_export(path, wiki):
	with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as stream:
		info = os.fstat(stream.fileno())
		check_file(info, MAX_EXPORT)
		raw = stream.read(MAX_EXPORT + 1)
		if file_stamp(os.fstat(stream.fileno())) != file_stamp(info):
			raise ValueError('export changed during read')
	return raw, decode(raw, wiki), file_stamp(info)


def replace_file(path, writer):
	private_directory(path.parent)
	if path.exists() or path.is_symlink():
		check_file(path.lstat(), MAX_DATABASE)
	fd, tmp = tempfile.mkstemp(prefix='.debates-', dir=path.parent)
	os.close(fd)
	try:
		writer(tmp)
		with open(tmp, 'rb') as stream:
			os.fsync(stream.fileno())
		os.replace(tmp, path)
		dir_fd = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
		try:
			os.fsync(dir_fd)
		finally:
			os.close(dir_fd)
	finally:
		Path(tmp).unlink(missing_ok=True)


class Snapshot:
	def __init__(self, entries):
		if not 1 <= len(entries) <= MAX_PAGES:
			raise ValueError('invalid snapshot size')
		self.entries = dict(entries)
		ids = sorted(entries)
		for pid, entry in entries.items():
			if type(entry.revision) is not int or not 0 < entry.revision < 2**63 or not valid_text(entry.title, 255) or not valid_text(entry.enriched, 5058) or len(entry.vectors) != len(MODES):
				raise ValueError('invalid snapshot entry')
		self.indexes = {mode: Index(ids, [entries[i].title for i in ids],
			np.stack([entries[i].vectors[j] for i in ids])) for j, mode in enumerate(MODES)}

	def search(self, vector, limit):
		return {mode: [dict(item, revision_id=self.entries[item['page_id']].revision)
			for item in index.search(vector, limit)] for mode, index in self.indexes.items()}


def save(path, wiki, snapshot):
	def writer(tmp):
		with closing(sqlite3.connect(tmp)) as db, db:
			db.execute('PRAGMA synchronous=FULL')
			db.execute('CREATE TABLE metadata (signature TEXT, wiki TEXT)')
			db.execute('INSERT INTO metadata VALUES (?, ?)', (SIGNATURE, wiki))
			db.execute('CREATE TABLE debates (id INTEGER PRIMARY KEY, rev INTEGER, title TEXT, enriched TEXT, q BLOB, p BLOB, m BLOB)')
			db.executemany('INSERT INTO debates VALUES (?, ?, ?, ?, ?, ?, ?)', (
				(pid, e.revision, e.title, e.enriched, *(v.astype('<f4', copy=False).tobytes() for v in e.vectors))
				for pid, e in snapshot.entries.items()))
	replace_file(path, writer)


def load(path, wiki):
	check_file(path.lstat(), MAX_DATABASE)
	with closing(sqlite3.connect(path.absolute().as_uri() + '?mode=ro', uri=True)) as db:
		if db.execute('SELECT signature, wiki FROM metadata LIMIT 2').fetchall() != [(SIGNATURE, wiki)]:
			raise ValueError('wrong debate snapshot signature or wiki')
		entries = {}
		for pid, rev, title, enriched, *blobs in db.execute('SELECT id, rev, title, enriched, q, p, m FROM debates ORDER BY id LIMIT ?', (MAX_PAGES + 1,)):
			if any(not isinstance(b, bytes) or len(b) != DIMENSION * 4 for b in blobs):
				raise ValueError('invalid stored debate vector')
			entries[pid] = Entry(rev, title, enriched, tuple(np.frombuffer(b, dtype='<f4').astype(np.float32, copy=False) for b in blobs))
	return Snapshot(entries)


def plan(old, target):
	removed = old.keys() - target.keys()
	if len(removed) > max(3, len(old) // 10):
		raise ValueError('large debate removal refused')
	return [pid for pid, row in sorted(target.items()) if pid not in old or old[pid][:3] != row]


def update_entry(server, stop, row, old):
	rev, title, enriched = row
	vectors = []
	for j, value in enumerate((title, title, enriched)):
		if old is not None and value == (old.title if j < 2 else old.enriched):
			vectors.append(old.vectors[j])
			continue
		while not stop.is_set():
			if server.inference.acquire(timeout=0.05):
				break
		else:
			return None
		try:
			if stop.is_set():
				return None
			vectors.append(server.encode(value) if j == 0 else server.encode.passage(value))
		finally:
			server.inference.release()
		if stop.wait(PAUSE):
			return None
	return Entry(rev, title, enriched, tuple(vectors))


class DebateReconciler:
	def __init__(self, directory):
		self.directory = Path(directory)
		self.loaded = set()
		self.stamps = {}
		self.pending = {}
		self.errors = {}

	def process(self, server, stop, wiki):
		private_directory(self.directory)
		path = self.directory / f'{wiki}.sqlite3'
		manifest = self.directory / f'{wiki}.json'
		if wiki not in self.loaded:
			try:
				snapshot = load(path, wiki)
			except FileNotFoundError:
				pass
			else:
				server.debate_indexes = dict(server.debate_indexes, **{wiki: snapshot})
			self.loaded.add(wiki)
		try:
			stamp = file_stamp(manifest.lstat())
		except FileNotFoundError:
			self.pending.pop(wiki, None)
			return
		if self.stamps.get(wiki) == stamp:
			return
		current = server.debate_indexes.get(wiki)
		old = current.entries if current is not None else {}
		pending = self.pending.get(wiki)
		if pending is None or pending[0] != stamp:
			_, target, stamp = read_export(manifest, wiki)
			changed = plan(old, target)
			entries = {pid: old[pid] for pid in target if pid in old and old[pid][:3] == target[pid]}
			pending = (stamp, target, changed, entries)
			self.pending[wiki] = pending
		stamp, target, changed, entries = pending
		for pid in changed[:BATCH]:
			entry = update_entry(server, stop, target[pid], old.get(pid))
			if entry is None:
				return
			entries[pid] = entry
		del changed[:BATCH]
		if changed or stop.is_set() or file_stamp(manifest.lstat()) != stamp:
			return
		if current is None or entries.keys() != old.keys() or any(entries[i] is not old[i] for i in entries):
			replacement = Snapshot(entries)
			save(path, wiki, replacement)
			server.debate_indexes = dict(server.debate_indexes, **{wiki: replacement})
		self.stamps[wiki] = stamp
		self.pending.pop(wiki, None)
		logging.info('debate snapshot ready wiki=%s pages=%d', wiki, len(entries))

	def step(self, server, stop):
		for wiki in WIKIS:
			if stop.is_set():
				return
			try:
				self.process(server, stop, wiki)
				self.errors.pop(wiki, None)
			except Exception as exc:
				kind = type(exc).__name__
				if self.errors.get(wiki) != kind:
					logging.error('debate reconciliation refused wiki=%s error=%s', wiki, kind)
					self.errors[wiki] = kind


def main():
	p = argparse.ArgumentParser(description=__doc__)
	p.add_argument('--base', type=Path, default=Path.home() / 'wikidebates-semantic')
	p.add_argument('--wiki', choices=WIKIS, required=True)
	p.add_argument('--file', type=Path, required=True)
	p.add_argument('--publish', action='store_true')
	a = p.parse_args()
	directory = a.base / 'state/debates'
	raw, target, _ = read_export(a.file, a.wiki)
	try:
		old = load(directory / f'{a.wiki}.sqlite3', a.wiki).entries
	except FileNotFoundError:
		old = {}
	changed = plan(old, target)
	if a.publish:
		replace_file(directory / f'{a.wiki}.json', lambda tmp: Path(tmp).write_bytes(raw))
	print(json.dumps({'wiki': a.wiki, 'current': len(old), 'target': len(target), 'changed': len(changed),
		'removed': len(old.keys() - target.keys()), 'published': a.publish}))


if __name__ == '__main__':
	main()
