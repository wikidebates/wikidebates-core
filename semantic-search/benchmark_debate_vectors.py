#!/usr/bin/env python3
"""Offline, private debate retrieval experiment; no daemon or database writes."""
import argparse
import json
import math
import os
import time
from pathlib import Path

import numpy as np

from benchmark_native import write_report
from encoder import Encoder
from index import Index, MODEL_REVISION

MODES = ('query-title', 'passage-title', 'passage-metadata')
DEFAULT_SNAPSHOT = Path.home() / '.cache/huggingface/hub/models--intfloat--multilingual-e5-base/snapshots' / MODEL_REVISION


def corpus(manifest):
	pages = manifest['pages']
	if manifest.get('version') != 1 or manifest.get('wiki') not in ('fr', 'en') or not isinstance(pages, list) or not 1 <= len(pages) <= 5000:
		raise ValueError('invalid debate manifest')
	ids, titles, enriched = [], [], []
	for page in pages:
		pid, title, metadata = page['page_id'], page['title'], page['metadata']
		if type(pid) is not int or pid <= 0 or not isinstance(title, str) or not title.strip() or len(title.encode()) > 255 or not isinstance(metadata, list) or len(metadata) > 3 or any(not isinstance(s, str) or len(s) > 400 for s in metadata):
			raise ValueError('invalid debate row')
		ids.append(pid)
		titles.append(title)
		enriched.append('\n'.join(dict.fromkeys([title, *metadata])))
	if len(set(ids)) != len(ids):
		raise ValueError('duplicate page ID')
	return ids, titles, enriched


def cases_for(report, wiki):
	if report.get('wiki') != wiki or report.get('complete') is not True:
		raise ValueError('expected complete lexical benchmark for this wiki')
	cases = {}
	for row in report['rows']:
		if row['mode'] not in ('native-debate', 'relaxed-debate'):
			continue
		case = cases.setdefault(row['id'], {'id': row['id'], 'query': row['query'], 'kind': row['kind'], 'lexical': {}})
		if case['query'] != row['query'] or row['mode'] in case['lexical'] or row['status'] != 'ok':
			raise ValueError('inconsistent lexical benchmark')
		case['lexical'][row['mode']] = row['items']
	if len(cases) != 32 or any(len(c['lexical']) != 2 for c in cases.values()):
		raise ValueError('expected 32 paired cases')
	return list(cases.values())


def available_memory_kib():
	for line in Path('/proc/meminfo').read_text().splitlines():
		if line.startswith('MemAvailable:'):
			return int(line.split()[1])
	raise RuntimeError('MemAvailable unavailable')


def encode_batch(encoder, texts, prefix):
	# The deployed Encoder remains unchanged. Reuse its inference/pooling by
	# adapting only the prefix in this standalone experiment's tokenizer.
	if prefix == 'query: ':
		return encoder.encode(texts)
	if prefix != 'passage: ':
		raise ValueError('invalid prefix')
	original = encoder.tokenizer

	class PassageTokenizer:
		def encode_batch(self, inputs):
			if not all(text.startswith('query: ') for text in inputs):
				raise ValueError('unexpected input prefix')
			return original.encode_batch(['passage: ' + text[len('query: '):] for text in inputs])

	encoder.tokenizer = PassageTokenizer()
	try:
		return encoder.encode(texts)
	finally:
		encoder.tokenizer = original


def build_index(encoder, ids, titles, texts, prefix, batch, delay):
	vectors = []
	for offset in range(0, len(texts), batch):
		if available_memory_kib() < 1024 * 1024:
			raise RuntimeError('low available memory; stopped before next batch')
		vectors.append(encode_batch(encoder, texts[offset:offset + batch], prefix))
		time.sleep(delay)
	return Index(ids, titles, np.concatenate(vectors))


def summarize(rows, builds):
	return {mode: {'build_seconds': builds[mode], 'negative_top_scores': [
		{'query': row['query'], 'score': row['semantic'][mode][0]['score']}
		for row in rows if row['kind'] == 'negative' and row['semantic'][mode]],
		'median_search_ms': float(np.median([row['search_ms'][mode] for row in rows])),
		'p95_search_ms': sorted(row['search_ms'][mode] for row in rows)[math.ceil(.95 * len(rows)) - 1]}
		for mode in MODES}


def main():
	p = argparse.ArgumentParser(description=__doc__)
	p.add_argument('--manifest', type=Path, required=True)
	p.add_argument('--lexical', type=Path, required=True)
	p.add_argument('--output', type=Path, required=True)
	p.add_argument('--snapshot', type=Path, default=DEFAULT_SNAPSHOT)
	p.add_argument('--batch', type=int, choices=range(1, 9), default=8)
	p.add_argument('--delay', type=float, default=.15)
	a = p.parse_args()
	if a.output.exists() or a.output.is_symlink() or not .1 <= a.delay <= 10:
		p.error('invalid output or delay')
	os.umask(0o077)
	manifest = json.loads(a.manifest.read_text())
	ids, titles, enriched = corpus(manifest)
	rows = cases_for(json.loads(a.lexical.read_text()), manifest['wiki'])
	# A second model process must not threaten the live duplicate service.
	if available_memory_kib() < 3 * 1024 * 1024:
		raise SystemExit('Less than 3 GiB MemAvailable; not starting the offline model.')
	encoder = Encoder(a.snapshot)
	for row in rows:
		row['semantic'] = {}
		row['search_ms'] = {}
	queries = [encoder(row['query']) for row in rows]
	builds = {}
	for mode, texts, prefix in zip(MODES, (titles, titles, enriched), ('query: ', 'passage: ', 'passage: ')):
		start = time.monotonic()
		idx = build_index(encoder, ids, titles, texts, prefix, a.batch, a.delay)
		builds[mode] = round(time.monotonic() - start, 3)
		for row, query in zip(rows, queries):
			start = time.monotonic()
			row['semantic'][mode] = idx.search(query, 10)
			row['search_ms'][mode] = round((time.monotonic() - start) * 1000, 3)
		del idx
		print(f'{manifest["wiki"]}: {mode} indexed {len(ids)} debates in {builds[mode]} s', flush=True)
	summary = summarize(rows, builds)
	write_report(a.output, {'complete': True, 'wiki': manifest['wiki'], 'debates': len(ids),
		'model_revision': MODEL_REVISION, 'max_tokens': 128, 'summary': summary, 'rows': rows})
	print(json.dumps(summary, ensure_ascii=False))


if __name__ == '__main__':
	main()
