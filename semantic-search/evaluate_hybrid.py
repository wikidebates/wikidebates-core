"""Evaluate the known target of each annotated reformulation; never count repeated rounds as new cases."""

import argparse
import collections
import json
from pathlib import Path

MODES = ('lexical', 'hybrid')


def rank(items, page_id):
	return next((i for i, item in enumerate(items, 1) if item['page_id'] == page_id), None)


def evaluate(cases, report):
	summary = report['summary']
	wiki, rounds = summary['wiki'], summary['rounds']
	if wiki not in ('fr', 'en') or type(rounds) is not int or rounds < 1:
		raise ValueError('invalid report metadata')
	groups = collections.defaultdict(dict)
	for row in report['rows']:
		i, turn = row['input_index'], row['round']
		if type(i) is not int or not 0 <= i < len(cases) or type(turn) is not int or not 1 <= turn <= rounds:
			raise ValueError('invalid case index or round')
		case = cases[i]
		if case.get('lang', case.get('wiki')) != wiki or row['case_id'] != case.get('id', i) or row['query'] != case.get('query', case.get('title')):
			raise ValueError('report and annotation do not match')
		if turn in groups[i]:
			raise ValueError('duplicate case/round')
		for mode in MODES:
			result = row[mode]
			ids = [item['page_id'] for item in result['items']]
			if type(result['complete']) is not bool or not all(type(v) is int and v > 0 for v in ids) or len(ids) != len(set(ids)) or len(ids) > 5:
				raise ValueError('invalid result')
		groups[i][turn] = row
	if len(groups) != summary['cases'] or any(len(group) != rounds for group in groups.values()):
		raise ValueError('incomplete report')
	kinds = collections.Counter()
	statuses = collections.Counter()
	unstable, incomplete, discordant, details = [], [], [], []
	for i, group in sorted(groups.items()):
		case = cases[i]
		kind = case.get('kind', 'unlabelled')
		kinds[kind] += 1
		first = group[1]
		statuses[first['lexical']['status']] += 1
		if any(not row[mode]['complete'] for row in group.values() for mode in MODES):
			incomplete.append(i)
		if any(row['lexical']['status'] != row['hybrid']['status'] for row in group.values()):
			discordant.append(i)
		if any(
			(row[mode]['status'], [v['page_id'] for v in row[mode]['items']]) !=
			(first[mode]['status'], [v['page_id'] for v in first[mode]['items']])
			for row in group.values() for mode in MODES
		):
			unstable.append(i)
		# Only explicitly annotated paraphrases with missing titles measure the
		# similarity stage. Exact and other kinds never inflate its hit rate.
		if kind != 'paraphrase' or any(first[mode]['status'] != 'missing' for mode in MODES):
			continue
		target = case.get('pageid')
		if type(target) is not int or target < 1:
			raise ValueError('paraphrase lacks an explicit target pageid')
		entry = {'case_id': first['case_id'], 'target': target, 'query': first['query'],
			'title': case['title'], 'complete_all_rounds': i not in incomplete}
		for mode in MODES:
			items = first[mode]['items']
			entry[mode] = {'rank': rank(items, target), 'suggestions': len(items),
				'candidate_ids': [v['page_id'] for v in items],
				'candidate_titles': [v.get('title') for v in items]}
		details.append(entry)
	metrics = {}
	for mode in MODES:
		values = [row[mode] for row in details]
		n = len(values)
		metrics[mode] = {
			'target_hits_at_1': sum(v['rank'] == 1 for v in values),
			'target_hits_at_3': sum(v['rank'] is not None and v['rank'] <= 3 for v in values),
			'target_hits_at_5': sum(v['rank'] is not None and v['rank'] <= 5 for v in values),
			'mrr_at_5': round(sum(1 / v['rank'] for v in values if v['rank']) / n, 4) if n else None,
			'mean_suggestions': round(sum(v['suggestions'] for v in values) / n, 3) if n else None,
			'empty': sum(v['suggestions'] == 0 for v in values),
		}
	return {
		'wiki': wiki, 'threshold': summary['threshold'], 'unique_cases': len(groups),
		'rounds': rounds, 'kinds': dict(kinds), 'first_round_statuses': dict(statuses),
		'missing_paraphrases': len(details), 'incomplete_case_indices': incomplete,
		'discordant_case_indices': discordant, 'unstable_case_indices': unstable,
		'metrics': metrics,
	}, details


def review_lines(summary, details):
	"""Show every candidate for manual review; non-target does not mean incorrect."""
	yield f"=== {summary['wiki']} / seuil {summary['threshold']} ==="
	for row in details:
		yield f"\n{row['case_id']} : {row['query']}"
		yield f"  Cible : {row['title']}"
		hybrid = row['hybrid']
		if not hybrid['candidate_ids']:
			yield '  Aucune suggestion'
		for i, (page_id, title) in enumerate(zip(hybrid['candidate_ids'], hybrid['candidate_titles'], strict=True), 1):
			marker = ' [CIBLE]' if page_id == row['target'] else ''
			yield f"  {i}. [{page_id}] {title if title is not None else '(titre indisponible)'}{marker}"


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--queries', type=Path, required=True)
	view = parser.add_mutually_exclusive_group()
	view.add_argument('--details', action='store_true', help='Print each evaluated paraphrase and its ranks.')
	view.add_argument('--review', action='store_true', help='Print suggestions and target titles for manual review.')
	parser.add_argument('reports', type=Path, nargs='+')
	args = parser.parse_args()
	cases = json.loads(args.queries.read_text(encoding='utf-8'))
	if isinstance(cases, dict):
		cases = cases['queries']
	for path in args.reports:
		summary, details = evaluate(cases, json.loads(path.read_text(encoding='utf-8')))
		if args.review:
			print('\n'.join(review_lines(summary, details)))
			continue
		print(json.dumps(summary, ensure_ascii=False))
		if args.details:
			for row in details:
				print(json.dumps(row, ensure_ascii=False))


if __name__ == '__main__':
	main()
