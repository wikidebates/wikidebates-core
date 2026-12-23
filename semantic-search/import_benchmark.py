"""One-off, zero-inference import of the certified phase-2/phase-5 data."""

import argparse
import hashlib
import json
from pathlib import Path

import numpy as np

from index import DIMENSION, MODEL_REVISION, WIKIS, Index
from storage import create_database, load_indexes

CORPUS_SHA = '401f64108617c01fccd2a51a6d9217b5cfe75a0c890ee1c4eb8f7e97012f8b52'
VECTOR_SHA = 'e32749ce45b5c7315b546abeefc2ce5c31c76cded94ee96e9218668726cc0b8c'
VECTOR_FILE = f'vectors-base-fp32-{MODEL_REVISION}-30d8488d243a2628.npy'
COUNTS = {'fr': 24084, 'en': 6282}


def sha256(path):
	with Path(path).open('rb') as stream:
		return hashlib.file_digest(stream, 'sha256').hexdigest()


def split_corpus(corpus, vectors):
	if not isinstance(corpus, list) or vectors.shape != (len(corpus), DIMENSION) or vectors.dtype != np.float32:
		raise ValueError('corpus and matrix do not match')
	positions = {wiki: [] for wiki in WIKIS}
	for i, row in enumerate(corpus):
		if not isinstance(row, dict) or row.get('lang') not in WIKIS:
			raise ValueError('unknown corpus wiki')
		positions[row['lang']].append(i)
	return {wiki: Index([corpus[i]['pageid'] for i in pos],
		[corpus[i]['title'] for i in pos], vectors[pos]) for wiki, pos in positions.items()}


def verify_phase5(indexes, path):
	"""Check every vector by page ID against the earlier benchmark export."""
	for wiki, index in indexes.items():
		ids = json.loads((path / f'ids-{wiki}.json').read_text(encoding='utf-8'))
		if not isinstance(ids, list) or len(ids) != len(index.ids) or any(type(i) is not int for i in ids):
			raise ValueError(f'{wiki}: invalid phase-5 IDs')
		positions = {int(page_id): i for i, page_id in enumerate(index.ids)}
		if len(set(ids)) != len(ids) or set(ids) != set(positions):
			raise ValueError(f'{wiki}: phase-5 IDs differ')
		binary = path / f'vectors-{wiki}.bin'
		if binary.stat().st_size != len(ids) * DIMENSION * 4:
			raise ValueError(f'{wiki}: invalid phase-5 vector file length')
		vectors = np.memmap(binary, dtype='<f4', mode='r', shape=(len(ids), DIMENSION))
		for start in range(0, len(ids), 1024):
			end = min(start + 1024, len(ids))
			if not np.array_equal(vectors[start:end], index.vectors[[positions[i] for i in ids[start:end]]]):
				raise ValueError(f'{wiki}: phase-5 vectors differ at row {start} or later')


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--benchmark', type=Path, required=True)
	parser.add_argument('--phase5', type=Path, required=True)
	parser.add_argument('--database', type=Path, required=True)
	args = parser.parse_args()
	corpus_path = args.benchmark / 'corpus.json'
	vector_path = args.benchmark / VECTOR_FILE
	if sha256(corpus_path) != CORPUS_SHA or sha256(vector_path) != VECTOR_SHA:
		raise SystemExit('benchmark file fingerprint mismatch; no import')
	corpus = json.loads(corpus_path.read_text(encoding='utf-8'))
	vectors = np.load(vector_path, mmap_mode='r', allow_pickle=False)
	indexes = split_corpus(corpus, vectors)
	if {wiki: len(index.ids) for wiki, index in indexes.items()} != COUNTS:
		raise SystemExit('unexpected page counts; no import')
	verify_phase5(indexes, args.phase5)
	create_database(args.database, indexes, {'corpus_sha256': CORPUS_SHA, 'vectors_sha256': VECTOR_SHA})
	loaded = load_indexes(args.database)
	for wiki, original in indexes.items():
		order = np.argsort(original.ids)
		index = loaded[wiki]
		if not np.array_equal(index.ids, original.ids[order]) or not np.array_equal(index.vectors, original.vectors[order]) or index.titles != tuple(original.titles[i] for i in order):
			raise RuntimeError(f'{wiki}: database round-trip mismatch')
	print(json.dumps({'ok': True, 'imported': COUNTS, 'embeddings_calculated': 0}))


if __name__ == '__main__':
	main()
