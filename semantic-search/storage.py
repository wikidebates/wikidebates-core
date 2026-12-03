"""Private SQLite persistence; no database reads on the search hot path."""

import os
import sqlite3
import stat
import tempfile
from contextlib import closing
from pathlib import Path

import numpy as np

from index import DIMENSION, MODEL_REVISION, WIKIS, Index

SCHEMA = 1


def private_directory(path):
	path = Path(path).absolute()
	path.mkdir(mode=0o700, parents=True, exist_ok=True)
	info = path.lstat()
	if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
		raise ValueError('state directory must be private and owned by the service user')
	return path


def create_database(path, indexes, provenance):
	"""Publish a complete new database or leave the destination untouched."""
	path = Path(path).absolute()
	private_directory(path.parent)
	if set(indexes) != set(WIKIS):
		raise ValueError('both wiki indexes required')
	if path.exists() or path.is_symlink():
		raise FileExistsError(path)
	fd, tmp = tempfile.mkstemp(prefix='.index-', suffix='.sqlite3', dir=path.parent)
	os.close(fd)
	try:
		with closing(sqlite3.connect(tmp)) as db, db:
			db.execute('PRAGMA journal_mode=DELETE')
			db.execute('PRAGMA synchronous=FULL')
			db.execute('CREATE TABLE metadata (key TEXT PRIMARY KEY, value TEXT NOT NULL) WITHOUT ROWID')
			db.execute('''CREATE TABLE embeddings (
				wiki TEXT NOT NULL CHECK(wiki IN ('fr', 'en')),
				page_id INTEGER NOT NULL CHECK(page_id > 0),
				title TEXT NOT NULL,
				vector BLOB NOT NULL CHECK(length(vector) = 3072),
				PRIMARY KEY(wiki, page_id)
			) WITHOUT ROWID''')
			metadata = dict(provenance, schema=str(SCHEMA), model_revision=MODEL_REVISION)
			db.executemany('INSERT INTO metadata VALUES (?, ?)', metadata.items())
			for wiki, index in indexes.items():
				db.executemany('INSERT INTO embeddings VALUES (?, ?, ?, ?)', (
					(wiki, int(page_id), title, vector.astype('<f4', copy=False).tobytes())
					for page_id, title, vector in zip(index.ids, index.titles, index.vectors, strict=True)
				))
		# Hard link is atomic and refuses to replace an existing database, even
		# if another importer has won the race since our initial existence check.
		os.link(tmp, path)
		dir_fd = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
		try:
			os.fsync(dir_fd)
		finally:
			os.close(dir_fd)
	finally:
		Path(tmp).unlink(missing_ok=True)


def load_indexes(path):
	path = Path(path).absolute()
	info = path.lstat()
	if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
		raise ValueError('database must be a private regular file owned by the service user')
	indexes = {}
	with closing(sqlite3.connect(path.as_uri() + '?mode=ro', uri=True)) as db:
		db.execute('BEGIN')
		metadata = dict(db.execute('SELECT key, value FROM metadata'))
		if metadata.get('schema') != str(SCHEMA) or metadata.get('model_revision') != MODEL_REVISION:
			raise ValueError('incompatible index metadata')
		for wiki in WIKIS:
			rows = db.execute('SELECT page_id, title, vector FROM embeddings WHERE wiki=? ORDER BY page_id', (wiki,)).fetchall()
			ids, titles = [r[0] for r in rows], [r[1] for r in rows]
			vectors = np.empty((len(rows), DIMENSION), dtype=np.float32)
			for i, (_, _, blob) in enumerate(rows):
				vectors[i] = np.frombuffer(blob, dtype='<f4')
			indexes[wiki] = Index(ids, titles, vectors)
	return indexes
