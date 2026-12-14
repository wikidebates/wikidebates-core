"""Offline review and scoring of historical hybrid suggestions; never modify a wiki."""

import argparse
import collections
import json
import math
import os
import statistics
import time
from pathlib import Path

RELATIONS = ('equivalent', 'broader', 'narrower', 'related', 'contradiction', 'irrelevant')
THRESHOLDS = {'fr': 0.90, 'en': 0.88}
NLI_REVISION = '8adb042d524ecd5c26d3e3ba0e3fbcf7e2d0864c'
NLI_SNAPSHOT = Path.home() / '.cache/huggingface/hub/models--MoritzLaurer--mDeBERTa-v3-base-mnli-xnli/snapshots' / NLI_REVISION


def report_candidates(report):
	"""Validate both real UI partitions, including title/order across rounds."""
	modes = ('lexical', 'hybrid')
	layouts = {'additional_items' in row[mode] for row in report['rows'] for mode in modes}
	if len(layouts) != 1:
		raise ValueError('mixed historical and partitioned report rows')
	partitioned = layouts.pop()
	observed = {}
	for row in report['rows']:
		for mode in modes:
			result = row[mode]
			primary, extra = result['items'], result.get('additional_items', [])
			if not isinstance(primary, list) or not isinstance(extra, list):
				raise ValueError('invalid candidate lists')
			if len(primary) > 5 or len(extra) > 10 or len(primary) + len(extra) > 15:
				raise ValueError('candidate pool exceeds production bounds')
			if extra and (mode == 'lexical' or result['status'] != 'missing' or not primary):
				raise ValueError('unexpected secondary candidates')
			items = primary + extra
			if any(not isinstance(v, dict) or type(v.get('page_id')) is not int or v['page_id'] < 1
				or not isinstance(v.get('title'), str) or not v['title'].strip() for v in items):
				raise ValueError('invalid candidate identity or title')
			if len({v['page_id'] for v in items}) != len(items):
				raise ValueError('duplicate candidate across partitions')
			key = (row['input_index'], mode)
			signature = tuple(tuple((v['page_id'], v['title']) for v in part) for part in (primary, extra))
			if key in observed and observed[key] != signature:
				raise ValueError('unstable candidate title, order or partition')
			observed[key] = signature
	return 'visible_and_additional' if partitioned else 'visible_only_legacy'


def prepare(queries, reports):
	from evaluate_hybrid import evaluate

	if isinstance(queries, dict):
		queries = queries['queries']
	cases, seen, pools = [], set(), set()
	for report in reports:
		summary, _ = evaluate(queries, report)
		wiki = summary['wiki']
		if wiki in seen or not math.isclose(summary['threshold'], THRESHOLDS[wiki]):
			raise ValueError('duplicate wiki or unexpected production threshold')
		seen.add(wiki)
		pool = report_candidates(report)
		pools.add(pool)
		if len(pools) != 1:
			raise ValueError('do not mix legacy and partitioned candidate pools')
		if any(summary[k] for k in ('incomplete_case_indices', 'discordant_case_indices', 'unstable_case_indices')):
			raise ValueError('incomplete or unstable report; inspect before scoring')
		for row in report['rows']:
			case = queries[row['input_index']]
			if row['round'] != 1 or case.get('kind') not in ('paraphrase', 'no_known_duplicate'):
				continue
			if row['hybrid']['status'] != 'missing':
				raise ValueError('review case must have a missing title')
			known = [case['pageid']] if case['kind'] == 'paraphrase' else []
			lexical = {v['page_id'] for v in row['lexical']['items']}
			items = []
			primary = row['hybrid']['items']
			for item in primary + row['hybrid'].get('additional_items', []):
				items.append({'page_id': item['page_id'], 'title': item['title'],
					'lexical_top5': item['page_id'] in lexical, 'relation': None})
			cases.append({'wiki': wiki, 'case_id': row['case_id'], 'kind': case['kind'],
				'query': row['query'], 'known_targets': known, 'hybrid_ms': row['hybrid']['ms'],
				'candidate_pool': pool, 'visible_count': len(primary), 'candidates': items})
	if not cases or len({(c['wiki'], c['case_id']) for c in cases}) != len(cases):
		raise ValueError('empty corpus or duplicate case ID')
	return {'cases': cases}


def selected_indices(items):
	ordered = sorted(range(len(items)), key=lambda i: -items[i]['e5'])
	if len(ordered) < 2 or items[ordered[0]]['e5'] - items[ordered[1]]['e5'] > 0.02:
		return []
	return ordered[:3]


def nli_key(item, field='nli'):
	return (-item[field]['equivalence'], item[field]['contradiction'], -item['e5'])


def strategies(case):
	items = case['candidates']
	ordered = sorted(items, key=lambda x: -x['e5'])
	best = ordered[0]['e5'] if ordered else 0
	gap_ids = {v['page_id'] for v in ordered}
	for i in range(1, len(ordered)):
		if ordered[i - 1]['e5'] - ordered[i]['e5'] >= 0.02:
			gap_ids = {v['page_id'] for v in ordered[:i]}
			break
	minimum = THRESHOLDS[case['wiki']]
	full = sorted(items, key=nli_key)
	select = list(items)
	indices = selected_indices(items)
	for index, item in zip(sorted(indices), sorted((items[i] for i in indices), key=lambda x: nli_key(x, 'select_nli')), strict=True):
		select[index] = item
	return {
		'hybrid': items,
		'nli_all': full,
		'nli_selective': select,
		'e5_absolute': [v for v in items if v['e5'] >= minimum],
		'e5_delta_002': [v for v in items if best - v['e5'] <= 0.02],
		'e5_gap_002': [v for v in items if v['page_id'] in gap_ids],
		'nli_penalize_contradiction': sorted(items, key=lambda v: -(v['nli']['equivalence'] - v['nli']['contradiction'])),
		'nli_reduce_050': [v for v in full if v['nli']['equivalence'] >= 0.50],
		'nli_reduce_080': [v for v in full if v['nli']['equivalence'] >= 0.80],
		'nli_contradiction_080': [v for v in full if v['nli']['contradiction'] < 0.80],
		'e5_nli_reduce': [v for v in full if v['e5'] >= minimum and v['nli']['equivalence'] >= 0.80],
	}


def stats(values):
	if not values:
		return None
	return {'median_ms': statistics.median(values), 'p95_ms': sorted(values)[math.ceil(len(values) * 0.95) - 1]}


def visible_count(case):
	items = case['candidates']
	# Old saved reviews contained the visible list only. They are still
	# readable, but cannot provide evidence about previously hidden items.
	value = case.get('visible_count', len(items))
	if type(value) is not int or not 0 <= value <= min(5, len(items)) or (items and not value):
		raise ValueError('invalid initial visible count')
	pool = case.get('candidate_pool', 'visible_only_legacy')
	if pool not in ('visible_only_legacy', 'visible_and_additional') or (
		pool == 'visible_only_legacy' and value != len(items)
	):
		raise ValueError('invalid candidate pool provenance')
	if len(items) > 15 or len({v['page_id'] for v in items}) != len(items):
		raise ValueError('invalid review candidate pool')
	return value


def compare(corpus):
	cases = corpus['cases']
	if not cases:
		raise ValueError('empty corpus')
	for case in cases:
		visible_count(case)
	if len({c.get('candidate_pool', 'visible_only_legacy') for c in cases}) != 1:
		raise ValueError('mixed review candidate pools')
	results = {}
	for group in ('all', 'fr', 'en'):
		rows = [c for c in cases if group == 'all' or c['wiki'] == group]
		if not rows:
			continue
		counts = collections.defaultdict(collections.Counter)
		visible_counts = collections.defaultdict(collections.Counter)
		reciprocal = collections.Counter()
		visible_reciprocal = collections.Counter()
		for case in rows:
			items = case['candidates']
			if any(v['relation'] not in RELATIONS for v in items):
				raise ValueError('every historical suggestion must be explicitly annotated')
			known = set(case['known_targets'])
			annotated = {v['page_id'] for v in items if v['relation'] == 'equivalent'}
			if any(v['page_id'] in known and v['page_id'] not in annotated for v in items):
				raise ValueError('known target and qualitative annotation disagree; adjudicate first')
			gold = known | annotated
			capacity = visible_count(case)
			for name, ordered in strategies(case).items():
				# Full pool measures removals; the fixed original visible budget
				# measures promotion separately, without changing the UI contract.
				for displayed, target, rr in (
					(ordered, counts, reciprocal),
					(ordered[:capacity], visible_counts, visible_reciprocal),
				):
					c = target[name]
					ids = [v['page_id'] for v in displayed]
					hits = len(gold.intersection(ids))
					c.update(cases=1, suggestions=len(ids), relevant=hits, gold=len(gold),
						known_targets=len(known), known_hits=len(known.intersection(ids)),
						positive_cases=bool(gold), hit1=bool(ids and ids[0] in gold),
						hit5=bool(gold.intersection(ids[:5])), hit_any=bool(hits),
						non_duplicates=len(ids) - hits, contradictions=sum(v['relation'] == 'contradiction' for v in displayed),
						empty=not ids, negative_cases=not gold, negative_empty=not gold and not ids)
					for relation in RELATIONS:
						c['displayed_' + relation] += sum(v['relation'] == relation for v in displayed)
					rr[name] += next((1 / i for i, v in enumerate(ids, 1) if v in gold), 0)
		def ratio(a, b):
			return round(a / b, 4) if b else None
		def latency(name):
			if name.startswith('nli_') or name == 'e5_nli_reduce':
				field = 'select_ms' if name == 'nli_selective' else 'nli_ms'
				values = [r[field] for r in rows]
				return {'calls': sum(v > 0 for v in values), 'all_cases': stats(values),
					'active_cases': stats([v for v in values if v > 0])}
			return None
		def metrics(c, rr):
			return dict(c) | {
				'precision': ratio(c['relevant'], c['suggestions']),
				'judged_recall': ratio(c['relevant'], c['gold']),
				'known_target_recall': ratio(c['known_hits'], c['known_targets']),
				'mrr': ratio(rr, c['positive_cases']),
				'mean_suggestions': ratio(c['suggestions'], c['cases']),
			}
		results[group] = {name: metrics(c, reciprocal[name]) | {
			'initial_visible_budget': metrics(visible_counts[name], visible_reciprocal[name]),
			'nli_latency': latency(name),
		} for name, c in counts.items()}
	return results


def apply_annotations(corpus, annotations):
	# Review unscored titles separately to avoid model-score anchoring.
	left, right = corpus['cases'], annotations['cases']
	for a, b in zip(left, right, strict=True):
		if (any(a[k] != b[k] for k in ('wiki', 'case_id', 'query', 'known_targets', 'kind'))
			or a.get('candidate_pool') != b.get('candidate_pool')
			or a.get('visible_count') != b.get('visible_count')):
			raise ValueError('annotation case mismatch')
		for x, y in zip(a['candidates'], b['candidates'], strict=True):
			if any(x[k] != y[k] for k in ('page_id', 'title')) or y['relation'] not in RELATIONS:
				raise ValueError('candidate mismatch or missing label')
			x['relation'] = y['relation']
	return corpus


class NLI:
	def __init__(self, snapshot, max_length):
		import numpy as np
		import onnxruntime as ort
		from tokenizers import Tokenizer

		self.np = np
		snapshot = Path(snapshot)
		if snapshot.name != NLI_REVISION:
			raise ValueError('unexpected NLI revision directory')
		config = json.loads((snapshot / 'config.json').read_text(encoding='utf-8'))
		labels = {str(v).lower(): int(k) for k, v in config['id2label'].items()}
		if set(labels) != {'entailment', 'neutral', 'contradiction'} or set(labels.values()) != {0, 1, 2}:
			raise ValueError('unexpected NLI label mapping')
		self.labels = labels
		tokenizer = snapshot / 'onnx/tokenizer.json'
		if not tokenizer.is_file():
			tokenizer = snapshot / 'tokenizer.json'
		self.tokenizer = Tokenizer.from_file(str(tokenizer))
		pad = config['pad_token_id']
		self.tokenizer.enable_padding(pad_id=pad, pad_token=self.tokenizer.id_to_token(pad))
		self.tokenizer.enable_truncation(max_length=max_length)
		options = ort.SessionOptions()
		options.intra_op_num_threads = 2
		options.inter_op_num_threads = 1
		options.execution_mode = ort.ExecutionMode.ORT_SEQUENTIAL
		options.add_session_config_entry('session.intra_op.allow_spinning', '0')
		options.add_session_config_entry('session.inter_op.allow_spinning', '0')
		model = snapshot / 'onnx/model.onnx'
		if not model.is_file():
			model = snapshot / 'model.onnx'
		self.session = ort.InferenceSession(str(model), sess_options=options, providers=['CPUExecutionProvider'])

	def score(self, query, items):
		if not items:
			return [], 0.0
		np = self.np
		start = time.perf_counter()
		pairs = [(a, b) for v in items for a, b in ((query, v['title']), (v['title'], query))]
		encoded = self.tokenizer.encode_batch(pairs)
		data = {'input_ids': np.asarray([e.ids for e in encoded], dtype=np.int64),
			'attention_mask': np.asarray([e.attention_mask for e in encoded], dtype=np.int64),
			'token_type_ids': np.asarray([e.type_ids for e in encoded], dtype=np.int64)}
		logits = self.session.run(['logits'], {x.name: data[x.name] for x in self.session.get_inputs()})[0]
		if logits.shape != (len(pairs), 3) or not np.isfinite(logits).all():
			raise ValueError('invalid NLI logits')
		probs = np.exp(logits - logits.max(axis=1, keepdims=True))
		probs /= probs.sum(axis=1, keepdims=True)
		e, c = self.labels['entailment'], self.labels['contradiction']
		values = [{'equivalence': float(min(a[e], b[e])), 'contradiction': float(max(a[c], b[c])),
			'forward_entailment': float(a[e]), 'reverse_entailment': float(b[e]),
			'forward_contradiction': float(a[c]), 'reverse_contradiction': float(b[c])}
			for a, b in zip(probs[::2], probs[1::2], strict=True)]
		return values, (time.perf_counter() - start) * 1000


def score(corpus, e5_snapshot, nli_snapshot, max_length):
	for name in ('OPENBLAS_NUM_THREADS', 'OMP_NUM_THREADS', 'MKL_NUM_THREADS'):
		os.environ[name] = '1'
	os.environ['TOKENIZERS_PARALLELISM'] = 'false'
	import numpy as np
	from encoder import Encoder
	from service import DEFAULT_SNAPSHOT

	e5 = Encoder(e5_snapshot or DEFAULT_SNAPSHOT)
	nli = NLI(nli_snapshot, max_length)
	# Warm both models; these measurements are not production request latency.
	e5('Exemple de titre')
	nli.score('Exemple de titre', [{'title': 'Un exemple'}] * 5)
	for case in corpus['cases']:
		items = case['candidates']
		if items:
			query = e5(case['query'])
			vectors = e5.encode([v['title'] for v in items])
			for item, value in zip(items, vectors @ query, strict=True):
				item['e5'] = float(np.clip(value, -1, 1))
		values, case['nli_ms'] = nli.score(case['query'], items)
		for item, value in zip(items, values, strict=True):
			item['nli'] = value
		indices = selected_indices(items)
		values, case['select_ms'] = nli.score(case['query'], [items[i] for i in indices])
		for i, value in zip(indices, values, strict=True):
			items[i]['select_nli'] = value
	corpus['scoring'] = {'nli_revision': NLI_REVISION, 'max_length': max_length,
		'e5': 'recomputed from historical titles, not captured production scores', 'threads': 2}
	return corpus


def load(path):
	return json.loads(Path(path).read_text(encoding='utf-8'))


def write(path, data):
	os.umask(0o077)
	with Path(path).open('x', encoding='utf-8') as f:
		json.dump(data, f, ensure_ascii=False, indent='\t', allow_nan=False)
		f.write('\n')


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	sub = parser.add_subparsers(dest='command', required=True)
	p = sub.add_parser('prepare')
	p.add_argument('--queries', required=True)
	p.add_argument('--output', required=True)
	p.add_argument('reports', nargs='+')
	p = sub.add_parser('score')
	p.add_argument('corpus')
	p.add_argument('--output', required=True)
	p.add_argument('--e5-snapshot', type=Path)
	p.add_argument('--nli-snapshot', type=Path, default=NLI_SNAPSHOT)
	p.add_argument('--max-length', type=int, choices=(128, 256, 512), default=256)
	p = sub.add_parser('compare')
	p.add_argument('corpus')
	p.add_argument('--annotations')
	p.add_argument('--details', action='store_true')
	args = parser.parse_args()
	if args.command == 'prepare':
		data = prepare(load(args.queries), [load(p) for p in args.reports])
		write(args.output, data)
		print(json.dumps({'cases': len(data['cases']), 'suggestions': sum(len(c['candidates']) for c in data['cases'])}))
	elif args.command == 'score':
		write(args.output, score(load(args.corpus), args.e5_snapshot, args.nli_snapshot, args.max_length))
	else:
		data = load(args.corpus)
		if args.annotations:
			data = apply_annotations(data, load(args.annotations))
		result = {'metrics': compare(data)}
		if args.details:
			result['details'] = [{'wiki': c['wiki'], 'case_id': c['case_id'],
				'candidate_pool': c.get('candidate_pool', 'visible_only_legacy'),
				'visible_count': visible_count(c),
				'orders': {name: [v['page_id'] for v in items] for name, items in strategies(c).items()}} for c in data['cases']]
		print(json.dumps(result, indent='\t', allow_nan=False))


if __name__ == '__main__':
	main()
