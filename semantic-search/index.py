"""Immutable, per-wiki exhaustive cosine search over normalized E5 vectors."""

import numpy as np

DIMENSION = 768
WIKIS = ('fr', 'en')
MODEL_REVISION = 'd128750597153bb5987e10b1c3493a34e5a4502a'


class Index:
	def __init__(self, ids, titles, vectors):
		ids = list(ids)
		self.titles = tuple(titles)
		if any(type(i) is not int or not 0 < i < 2**63 for i in ids):
			raise ValueError('invalid page IDs')
		if len(set(ids)) != len(ids) or len(self.titles) != len(ids):
			raise ValueError('inconsistent page metadata')
		if any(not isinstance(t, str) or not t.strip() or len(t.encode('utf-8')) > 255 for t in self.titles):
			raise ValueError('invalid page title')
		if vectors.dtype != np.float32 or vectors.shape != (len(ids), DIMENSION):
			raise ValueError('invalid vector shape or dtype')
		if not np.isfinite(vectors).all() or not np.allclose(
			np.linalg.norm(vectors, axis=1), 1.0, rtol=0, atol=0.002
		):
			raise ValueError('invalid vector norms')
		self.ids = np.array(ids, dtype=np.int64)
		self.vectors = np.array(vectors, dtype=np.float32, order='C', copy=True)
		self.ids.flags.writeable = False
		self.vectors.flags.writeable = False

	def search(self, query, limit):
		query = np.asarray(query)
		if query.shape != (DIMENSION,) or query.dtype != np.float32 or not np.isfinite(query).all():
			raise ValueError('invalid query vector')
		if not np.isclose(np.linalg.norm(query), 1.0, rtol=0, atol=0.002):
			raise ValueError('invalid query norm')
		if type(limit) is not int or not 1 <= limit <= 30:
			raise ValueError('invalid limit')
		scores = self.vectors @ query
		# Full sort: deterministic even at the top-k boundary; no ANN or cutoff.
		order = np.lexsort((self.ids, -scores))[:limit]
		return [
			{'page_id': int(self.ids[i]), 'title': self.titles[i],
				'score': float(np.clip(scores[i], -1, 1))}
			for i in order
		]
