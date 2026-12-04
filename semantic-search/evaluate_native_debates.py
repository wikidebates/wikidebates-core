#!/usr/bin/env python3
"""Replay the saved debate reports against a small illustrative target set."""
import argparse
import json
from pathlib import Path

from rank_native_debates import SEMANTIC, complete_debates, rank_debates

# Manual title-based anchors, NOT an exhaustive relevance annotation. The
# cases are selected after inspecting the reports; do not treat as held-out.
TARGETS = {
	'fr-keyword-1': [3355, 21186],
	'fr-keyword-3': [1710],
	'fr-keyword-4': [16458],
	'fr-keyword-5': [9190],
	'fr-question-5': [3707],
	'fr-orthography-1': [3355, 21186],
	'fr-orthography-3': [3822, 25360, 29808, 17258, 34216],
	'fr-orthography-4': [1710],
	'fr-orthography-5': [340],
	'fr-name-5': [3569],
	'en-keyword-3': [7714],
	'en-keyword-4': [3050],
	'en-question-5': [6822],
	'en-orthography-3': [7714],
	'en-orthography-5': [6822],
}
PREFIX_TARGETS = {
	'fr-prefix-1': [3355, 21186],
	'fr-prefix-2': [3822, 25360, 29808, 17258],
	'fr-prefix-5': [36342],
	'en-prefix-3': [4815],
	'en-prefix-5': [3563],
}


def evaluate(debates, lexical):
	wiki = debates['wiki']
	if debates.get('complete') is not True or lexical.get('complete') is not True or lexical['wiki'] != wiki:
		raise ValueError('incomplete or mismatched reports')
	by_case = {}
	for row in lexical['rows']:
		by_case.setdefault(row['id'], {})[row['mode']] = row
	catalog = {}
	metrics = {m: {'n': 0, 'hit1': 0, 'hit3': 0, 'hit5': 0, 'negative_nonempty': 0}
		for m in ('native-debate', 'relaxed-debate', *SEMANTIC, 'hybrid')}
	cases = []
	for row in debates['rows']:
		for mode, items in row['lexical'].items():
			if by_case[row['id']][mode]['items'] != items or by_case[row['id']][mode]['query'] != row['query']:
				raise ValueError('reports disagree')
		lists = {**row['lexical'], **row['semantic']}
		for items in lists.values():
			for item in items:
				catalog[item['page_id']] = {'page_id': item['page_id'], 'title': item['title']}
		lists['hybrid'] = rank_debates(row['query'], wiki, row['lexical'], row['semantic'])
		targets = TARGETS.get(row['id'])
		for mode, items in lists.items():
			m = metrics[mode]
			if row['kind'] == 'negative':
				m['negative_nonempty'] += bool(items)
			if targets:
				m['n'] += 1
				for k in (1, 3, 5):
					m[f'hit{k}'] += any(i['page_id'] in targets for i in items[:k])
		cases.append({'id': row['id'], 'query': row['query'], 'hybrid': lists['hybrid']})
	prefix = []
	for row in debates['rows']:
		if row['kind'] != 'prefix':
			continue
		items = complete_debates(row['query'], catalog.values())
		targets = PREFIX_TARGETS.get(row['id'])
		prefix.append({'id': row['id'], 'query': row['query'], 'items': items,
			'target_found': any(i['page_id'] in targets for i in items) if targets else None})
	return {'wiki': wiki, 'catalog_observed': len(catalog), 'catalog_exported': debates['debates'],
		'metrics': metrics, 'prefix': prefix, 'cases': cases}


def main():
	p = argparse.ArgumentParser(description=__doc__)
	p.add_argument('--debates', type=Path, required=True)
	p.add_argument('--lexical', type=Path, required=True)
	a = p.parse_args()
	result = evaluate(json.loads(a.debates.read_text(encoding='utf-8')), json.loads(a.lexical.read_text(encoding='utf-8')))
	print(json.dumps(result, ensure_ascii=False, indent='\t'))


if __name__ == '__main__':
	main()
