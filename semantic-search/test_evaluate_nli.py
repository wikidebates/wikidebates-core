import copy
import json
import tempfile
import unittest
from pathlib import Path

from evaluate_nli import apply_annotations, compare, prepare, selected_indices, strategies, write


def corpus():
	def candidate(page, e5, eq, relation):
		return {'page_id': page, 'e5': e5, 'relation': relation,
			'nli': {'equivalence': eq, 'contradiction': 0.9 if relation == 'contradiction' else 0.1},
			'select_nli': {'equivalence': eq, 'contradiction': 0.1}}
	return {'cases': [
		{'wiki': 'fr', 'known_targets': [3], 'nli_ms': 100, 'select_ms': 50, 'candidates': [
			candidate(1, .95, .95, 'equivalent'), candidate(2, .94, .1, 'contradiction'),
			candidate(3, .92, .9, 'equivalent'), candidate(4, .85, .01, 'irrelevant')]},
		{'wiki': 'en', 'known_targets': [], 'nli_ms': 50, 'select_ms': 0, 'candidates': [
			candidate(1, .89, .04, 'related')]},
		{'wiki': 'en', 'known_targets': [99], 'nli_ms': 0, 'select_ms': 0, 'candidates': []},
	]}


class ReviewTest(unittest.TestCase):
	def test_multi_gold_and_missed_target(self):
		r = compare(corpus())['all']
		self.assertEqual(r['hybrid']['relevant'], 2)
		self.assertEqual(r['hybrid']['gold'], 3)
		self.assertEqual(r['hybrid']['known_target_recall'], .5)
		self.assertEqual(r['hybrid']['precision'], .4)
		self.assertEqual(r['hybrid']['contradictions'], 1)
		self.assertEqual(r['nli_reduce_080']['precision'], 1)
		self.assertEqual(r['nli_reduce_080']['judged_recall'], r['hybrid']['judged_recall'])
		self.assertEqual(r['nli_reduce_080']['negative_empty'], 1)

	def test_reorder_only(self):
		c = corpus()['cases'][0]
		r = strategies(c)
		self.assertEqual(selected_indices(c['candidates']), [0, 1, 2])
		self.assertEqual([x['page_id'] for x in r['nli_selective']], [1, 3, 2, 4])
		self.assertEqual([x['page_id'] for x in r['nli_all']], [1, 3, 2, 4])
		self.assertEqual([x['page_id'] for x in r['hybrid']], [1, 2, 3, 4])
		self.assertEqual([x['page_id'] for x in r['e5_delta_002']], [1, 2])

	def test_no_labels_guessed(self):
		data = corpus()
		data['cases'][0]['candidates'][0]['relation'] = None
		with self.assertRaises(ValueError):
			compare(data)
		data = corpus()
		data['cases'][0]['candidates'][2]['relation'] = 'related'
		with self.assertRaises(ValueError):
			compare(data)

	def test_apply_annotations_matches_ids_and_titles(self):
		case = {'wiki': 'fr', 'case_id': 'a', 'query': 'A', 'known_targets': [1],
			'kind': 'paraphrase', 'candidates': [{'page_id': 1, 'title': 'B', 'relation': None}]}
		data, labels = {'cases': [case]}, {'cases': [copy.deepcopy(case)]}
		labels['cases'][0]['candidates'][0]['relation'] = 'equivalent'
		self.assertEqual(apply_annotations(data, labels)['cases'][0]['candidates'][0]['relation'], 'equivalent')
		labels['cases'][0]['candidates'][0]['title'] = 'C'
		with self.assertRaises(ValueError):
			apply_annotations(data, labels)

	def test_no_overwrite(self):
		with tempfile.TemporaryDirectory() as directory:
			path = Path(directory) / 'data.json'
			write(path, {'data': 1})
			with self.assertRaises(FileExistsError):
				write(path, {})
			self.assertEqual(json.loads(path.read_text()), {'data': 1})

	def test_prepare_historical_and_negative(self):
		queries = [{'id': 'p', 'lang': 'fr', 'kind': 'paraphrase', 'pageid': 42, 'query': 'A', 'title': 'B'},
			{'id': 'n', 'lang': 'fr', 'kind': 'no_known_duplicate', 'query': 'C'}]
		rows = []
		for turn in (1, 2):
			for i, case in enumerate(queries):
				rows.append({'input_index': i, 'case_id': case['id'], 'query': case['query'], 'round': turn,
					'lexical': {'status': 'missing', 'complete': True, 'ms': 1, 'items': []},
					'hybrid': {'status': 'missing', 'complete': True, 'ms': 2, 'items': [{'page_id': 42, 'title': 'B'}] if i == 0 else []}})
		report = {'summary': {'wiki': 'fr', 'rounds': 2, 'cases': 2, 'threshold': .90}, 'rows': rows}
		data = prepare(queries, [report])['cases']
		self.assertEqual(len(data), 2)
		self.assertIsNone(data[0]['candidates'][0]['relation'])
		self.assertEqual(data[0]['known_targets'], [42])
		self.assertEqual(data[1]['known_targets'], [])
		changed = copy.deepcopy(report)
		changed['rows'][2]['hybrid']['complete'] = False
		with self.assertRaises(ValueError):
			prepare(queries, [changed])

	def partitioned_report(self):
		queries = [{'id': 'p', 'lang': 'fr', 'kind': 'paraphrase', 'pageid': 42,
			'query': 'A', 'title': 'B'}]
		primary = [{'page_id': i, 'title': f'Title {i}'} for i in (1, 2)]
		extra = [{'page_id': i, 'title': f'Title {i}'} for i in (3, 4, 5, 42)]
		rows = [{'input_index': 0, 'case_id': 'p', 'query': 'A', 'round': turn,
			'lexical': {'status': 'missing', 'complete': True, 'ms': 1,
				'items': primary[:1], 'additional_items': []},
			'hybrid': {'status': 'missing', 'complete': True, 'ms': 2,
				'items': primary, 'additional_items': extra}} for turn in (1, 2)]
		return queries, {'summary': {'wiki': 'fr', 'rounds': 2, 'cases': 1, 'threshold': .90},
			'rows': copy.deepcopy(rows)}

	def test_partitioned_review_preserves_secondary_targets(self):
		queries, report = self.partitioned_report()
		data = prepare(queries, [report])
		case = data['cases'][0]
		self.assertEqual(case['candidate_pool'], 'visible_and_additional')
		self.assertEqual(case['visible_count'], 2)
		self.assertEqual([x['page_id'] for x in case['candidates']], [1, 2, 3, 4, 5, 42])
		for item in case['candidates']:
			target = item['page_id'] == 42
			item.update(relation='equivalent' if target else 'related', e5=.94,
				nli={'equivalence': .99 if target else .1, 'contradiction': .01},
				select_nli={'equivalence': .99 if target else .1, 'contradiction': .01})
		case.update(nli_ms=100, select_ms=50)
		metrics = compare(data)['fr']
		h = metrics['hybrid']
		self.assertEqual((h['hit1'], h['hit5'], h['hit_any']), (0, 0, 1))
		self.assertEqual(h['known_target_recall'], 1)
		self.assertEqual(h['initial_visible_budget']['known_target_recall'], 0)
		self.assertEqual(h['initial_visible_budget']['suggestions'], 2)
		self.assertEqual(metrics['nli_all']['initial_visible_budget']['hit1'], 1)
		self.assertEqual(metrics['nli_all']['initial_visible_budget']['suggestions'], 2)

	def test_partitioned_report_refuses_corruption(self):
		queries, report = self.partitioned_report()
		mutations = [
			lambda r: r['rows'][1]['hybrid']['additional_items'].reverse(),
			lambda r: r['rows'][1]['hybrid']['additional_items'][0].update(title='Changed'),
			lambda r: r['rows'][1]['hybrid']['additional_items'].append({'page_id': 1, 'title': 'Title 1'}),
			lambda r: r['rows'][1]['hybrid'].pop('additional_items'),
			lambda r: r['rows'][1]['lexical']['additional_items'].append({'page_id': 99, 'title': 'Extra'}),
		]
		for mutate in mutations:
			changed = copy.deepcopy(report)
			# Ensure the mutation affects only the second round.
			changed['rows'][1] = copy.deepcopy(changed['rows'][1])
			mutate(changed)
			with self.assertRaises(ValueError):
				prepare(queries, [changed])

	def test_partitioned_annotation_budget_is_bound(self):
		queries, report = self.partitioned_report()
		data = prepare(queries, [report])
		labels = copy.deepcopy(data)
		for item in labels['cases'][0]['candidates']:
			item['relation'] = 'equivalent' if item['page_id'] == 42 else 'related'
		apply_annotations(data, labels)
		labels['cases'][0]['visible_count'] = 3
		with self.assertRaises(ValueError):
			apply_annotations(data, labels)


if __name__ == '__main__':
	unittest.main()
