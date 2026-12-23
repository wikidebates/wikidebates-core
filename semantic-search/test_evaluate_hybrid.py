import copy
import unittest

from evaluate_hybrid import evaluate, review_lines


def fixture():
	cases = [
		{'id': 'p', 'lang': 'fr', 'kind': 'paraphrase', 'pageid': 42, 'query': 'Reformulation', 'title': 'Original'},
		{'id': 'e', 'lang': 'fr', 'kind': 'exact', 'pageid': 43, 'query': 'Exact', 'title': 'Exact'},
		{'id': 'u', 'lang': 'fr', 'kind': 'other', 'query': 'Other', 'title': 'Other'},
	]
	rows = []
	for turn in (1, 2):
		for i, case in enumerate(cases):
			status = 'exact' if i == 1 else 'missing'
			ids = [43] if i == 1 else []
			rows.append({
				'input_index': i, 'case_id': case['id'], 'query': case['query'], 'round': turn,
				'lexical': {'status': status, 'complete': True, 'items': [{'page_id': v} for v in ids]},
				'hybrid': {'status': status, 'complete': True, 'items': [{'page_id': v} for v in ([7, 42] if i == 0 else ids)]},
			})
	return cases, {'summary': {'wiki': 'fr', 'rounds': 2, 'cases': 3, 'threshold': 0.9}, 'rows': rows}


class EvaluateTest(unittest.TestCase):
	def test_unique_paraphrase_and_rank(self):
		cases, report = fixture()
		summary, details = evaluate(cases, report)
		self.assertEqual(summary['unique_cases'], 3)
		self.assertEqual(summary['missing_paraphrases'], 1)
		self.assertEqual(summary['metrics']['lexical']['target_hits_at_5'], 0)
		self.assertEqual(summary['metrics']['hybrid']['target_hits_at_1'], 0)
		self.assertEqual(summary['metrics']['hybrid']['target_hits_at_3'], 1)
		self.assertEqual(summary['metrics']['hybrid']['mrr_at_5'], 0.5)
		self.assertEqual(details[0]['hybrid']['rank'], 2)

	def test_round_disagreement_and_incomplete(self):
		cases, report = fixture()
		report['rows'][3]['hybrid']['items'].reverse()
		report['rows'][3]['hybrid']['complete'] = False
		summary, details = evaluate(cases, report)
		self.assertEqual(summary['unstable_case_indices'], [0])
		self.assertEqual(summary['incomplete_case_indices'], [0])
		self.assertFalse(details[0]['complete_all_rounds'])
		self.assertEqual(details[0]['hybrid']['rank'], 2)

	def test_invalid_report(self):
		cases, report = fixture()
		mutations = [
			lambda r: r['rows'].pop(),
			lambda r: r['rows'].append(copy.deepcopy(r['rows'][0])),
			lambda r: r['rows'][0].update(query='Wrong'),
			lambda r: r['rows'][0]['hybrid']['items'].append({'page_id': 42}),
		]
		for mutate in mutations:
			changed = copy.deepcopy(report)
			mutate(changed)
			with self.assertRaises(ValueError):
				evaluate(cases, changed)

	def test_review_distinguishes_target_from_unjudged_candidates(self):
		cases, report = fixture()
		for row in report['rows']:
			for item in row['hybrid']['items']:
				item['title'] = 'Original' if item['page_id'] == 42 else 'Another argument'
		summary, details = evaluate(cases, report)
		review = '\n'.join(review_lines(summary, details))
		self.assertIn('Cible : Original', review)
		self.assertIn('[7] Another argument', review)
		self.assertIn('[42] Original [CIBLE]', review)
		self.assertEqual(review.count('[CIBLE]'), 1)

	def test_no_guessing_labels(self):
		cases, report = fixture()
		del cases[0]['pageid']
		with self.assertRaises(ValueError):
			evaluate(cases, report)


if __name__ == '__main__':
	unittest.main()
