"""Incremental, private manifest reconciliation using the running E5 encoder."""

import argparse
import hashlib
import json
import logging
import os
import stat
import tempfile
from pathlib import Path

import numpy as np

from index import DIMENSION, WIKIS, Index
from storage import private_directory, persist_changes, load_titles

MAX_MANIFEST = 32 * 1024 * 1024
MAX_PAGES = 100000
BATCH_SIZE = 64
POLL_SECONDS = 5
PAUSE_SECONDS = 0.10


def decode_manifest(raw, wiki):
	if wiki not in WIKIS or len(raw) > MAX_MANIFEST:
		raise ValueError('invalid manifest bounds')
	value = json.loads(raw.decode('utf-8'))
	if not isinstance(value, dict) or set(value) != {'version', 'wiki', 'count', 'pages', 'allow_large_removal'}:
		raise ValueError('invalid manifest structure')
	pages = value['pages']
	if type(value['version']) is not int or value['version'] != 1 or value['wiki'] != wiki or \
		type(value['count']) is not int or not isinstance(pages, list) or value['count'] != len(pages) or \
		len(pages) > MAX_PAGES or type(value['allow_large_removal']) is not bool:
		raise ValueError('invalid manifest metadata')
	titles = {}
	for page in pages:
		if not isinstance(page, dict) or set(page) != {'page_id', 'title'}:
			raise ValueError('invalid manifest page')
		page_id, title = page['page_id'], page['title']
		if type(page_id) is not int or not 0 < page_id < 2**63 or page_id in titles or \
			not isinstance(title, str) or not title.strip() or '\x00' in title or len(title.encode('utf-8')) > 255:
			raise ValueError('invalid or duplicate manifest page')
		titles[page_id] = title
	return titles, value['allow_large_removal']


def publish(directory, wiki, raw, allow_large_removal=False):
	"""Validate the complete export before atomically replacing its predecessor."""
	titles, supplied = decode_manifest(raw, wiki)
	if supplied:
		raise ValueError('use explicit publisher option to authorize large removals')
	directory = private_directory(directory)
	value = json.dumps({
		'version': 1, 'wiki': wiki, 'count': len(titles),
		'pages': [{'page_id': i, 'title': t} for i, t in sorted(titles.items())],
		'allow_large_removal': allow_large_removal,
	}, ensure_ascii=False, separators=(',', ':')).encode('utf-8')
	if len(value) > MAX_MANIFEST:
		raise ValueError('published manifest too large')
	fd, tmp = tempfile.mkstemp(prefix=f'.{wiki}-', dir=directory)
	try:
		with os.fdopen(fd, 'wb') as stream:
			stream.write(value)
			stream.flush()
			os.fsync(stream.fileno())
		os.replace(tmp, directory / f'{wiki}.json')
		dir_fd = os.open(directory, os.O_RDONLY | os.O_DIRECTORY)
		try:
			os.fsync(dir_fd)
		finally:
			os.close(dir_fd)
	finally:
		Path(tmp).unlink(missing_ok=True)
	return len(titles)


def read_manifest(path, wiki):
	with os.fdopen(os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK), 'rb') as stream:
		info = os.fstat(stream.fileno())
		if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
			raise ValueError('manifest is not private')
		raw = stream.read(MAX_MANIFEST + 1)
	titles, allow = decode_manifest(raw, wiki)
	return hashlib.sha256(raw).digest(), titles, allow, file_stamp(info)


def file_stamp(info):
	return (info.st_ino, info.st_size, info.st_mtime_ns, info.st_ctime_ns)


def plan_titles(old, titles, allow_large_removal=False):
	removed = sorted(old.keys() - titles.keys())
	# Protect against wrong-wiki, empty or accidentally truncated exports.
	if removed and not allow_large_removal and (
		not titles or len(removed) > max(100, len(old) // 10)
	):
		raise ValueError('large removal requires explicit authorization')
	changed = sorted(i for i, title in titles.items() if old.get(i) != title)
	return removed, changed


def plan(index, titles, allow_large_removal=False):
	old = {int(i): t for i, t in zip(index.ids, index.titles, strict=True)}
	return plan_titles(old, titles, allow_large_removal)


def build_index(index, removed, updates):
	"""Create an immutable replacement; unchanged vectors remain bit-identical."""
	positions = {int(i): pos for pos, i in enumerate(index.ids)}
	ids = sorted((positions.keys() - set(removed)) | updates.keys())
	vectors = np.empty((len(ids), DIMENSION), dtype=np.float32)
	titles = []
	for row, page_id in enumerate(ids):
		if page_id in updates:
			title, vector = updates[page_id]
			if not isinstance(vector, np.ndarray) or vector.shape != (DIMENSION,) or vector.dtype != np.float32:
				raise ValueError('invalid updated vector')
			titles.append(title)
			vectors[row] = vector
		else:
			pos = positions[page_id]
			titles.append(index.titles[pos])
			vectors[row] = index.vectors[pos]
	return Index(ids, titles, vectors)


class Reconciler:
	def __init__(self, database, directory):
		self.database = Path(database)
		self.directory = Path(directory)
		self.complete = {}
		self.stamps = {}
		self.reported_errors = {}

	def process(self, server, stop, wiki):
		path = self.directory / f'{wiki}.json'
		try:
			if self.stamps.get(wiki) == file_stamp(path.lstat()):
				return
			digest, titles, allow, stamp = read_manifest(path, wiki)
		except FileNotFoundError:
			return
		if self.complete.get(wiki) == digest:
			self.stamps[wiki] = stamp
			return
		index = server.indexes[wiki]
		removed, changed = plan(index, titles, allow)
		if not removed and not changed:
			self.complete[wiki] = digest
			self.stamps[wiki] = stamp
			return
		updates = {}
		for page_id in changed[:BATCH_SIZE]:
			# One shared model and one inference at a time. Yield to requests
			# between titles, and never hold the inference lock during disk I/O.
			while not stop.is_set():
				if server.inference.acquire(timeout=0.05):
					break
			else:
				return
			try:
				if stop.is_set():
					return
				updates[page_id] = (titles[page_id], server.encode(titles[page_id]))
			finally:
				server.inference.release()
			if stop.wait(PAUSE_SECONDS):
				return
		if stop.is_set():
			return
		# Do not apply a superseded export after a long inference batch.
		current_digest, _, _, _ = read_manifest(path, wiki)
		if current_digest != digest:
			return
		replacement = build_index(index, removed, updates)
		persist_changes(self.database, wiki, index, removed, updates)
		# Single writer; existing readers retain their immutable old snapshot.
		server.indexes = dict(server.indexes, **{wiki: replacement})
		# An older completed digest no longer describes the live index after a partial batch.
		self.complete.pop(wiki, None)
		self.stamps.pop(wiki, None)
		if len(changed) <= BATCH_SIZE:
			self.complete[wiki] = digest
			self.stamps[wiki] = stamp
		logging.info('reconciled wiki=%s removed=%d encoded=%d pending=%d pages=%d',
			wiki, len(removed), len(updates), max(0, len(changed) - len(updates)), len(replacement.ids))

	def run(self, server, stop, after_cycle=None):
		while not stop.is_set():
			for wiki in WIKIS:
				if stop.is_set():
					return
				try:
					self.process(server, stop, wiki)
					self.reported_errors.pop(wiki, None)
				except Exception as exc:
					# Avoid repeating the same error every poll or logging titles.
					kind = type(exc).__name__
					if self.reported_errors.get(wiki) != kind:
						logging.error('reconciliation refused wiki=%s error=%s', wiki, kind)
						self.reported_errors[wiki] = kind
			if after_cycle is not None and not stop.is_set():
				after_cycle(server, stop)
			stop.wait(POLL_SECONDS)


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--base', type=Path, default=Path.home() / 'wikidebates-semantic')
	parser.add_argument('--wiki', choices=WIKIS, required=True)
	parser.add_argument('--file', type=Path, required=True)
	parser.add_argument('--allow-large-removal', action='store_true')
	parser.add_argument('--preview', action='store_true')
	args = parser.parse_args()
	with args.file.open('rb') as stream:
		raw = stream.read(MAX_MANIFEST + 1)
	titles, supplied = decode_manifest(raw, args.wiki)
	if supplied:
		parser.error('use the explicit --allow-large-removal option')
	old = load_titles(args.base / 'state/index.sqlite3', args.wiki)
	removed, changed = plan_titles(old, titles, True)
	try:
		plan_titles(old, titles, args.allow_large_removal)
		blocked = False
	except ValueError:
		blocked = True
	if args.preview:
		print(json.dumps({'wiki': args.wiki, 'current': len(old), 'target': len(titles),
			'added': sum(i not in old for i in changed), 'renamed': sum(i in old for i in changed),
			'removed': len(removed), 'unchanged': len(titles) - len(changed),
			'large_removal_blocked': blocked}))
		return
	if blocked:
		raise SystemExit('large removal refused; inspect --preview before approval')
	count = publish(args.base / 'state/manifests', args.wiki, raw, args.allow_large_removal)
	print(json.dumps({'ok': True, 'wiki': args.wiki, 'published': count}))


if __name__ == '__main__':
	main()
