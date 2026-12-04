import unittest

from rank_native_debates import complete_debates, one_edit, rank_debates, title_evidence


def item(pid, title, score=None):
	row = {'page_id': pid, 'title': title}
	if score is not None:
		row['score'] = score
	return row


class NativeDebateRankingTest(unittest.TestCase):
	def test_prefix_anywhere_and_accents(self):
		pages = [item(1, "Faut-il utiliser l'énergie nucléaire ?"), item(2, 'Autre sujet')]
		self.assertEqual(complete_debates('energie nucl', pages), pages[:1])

	def test_alias_prefix(self):
		page = {**item(1, 'Un revenu de base doit-il être instauré ?'), 'aliases': ['Revenu universel']}
		self.assertEqual(complete_debates('revenu uni', [page]), [page])

	def test_no_fuzzy_acronym_or_unfinished_word(self):
		self.assertEqual(complete_debates('ONU', [item(1, 'On peut débattre')]), [])
		self.assertFalse(one_edit('onu', 'on'))
		self.assertFalse(one_edit('12345', '12346'))

	def test_transposition_and_accent(self):
		self.assertTrue(one_edit('nucelar', 'nuclear'))
		self.assertEqual(title_evidence('nucleaire', 'Faut-il utiliser le nucléaire ?', 'fr'), 2)
		self.assertEqual(title_evidence('immigraton', 'Immigration et frontières', 'fr'), 1)

	def test_no_forced_results(self):
		lexical = {'relaxed-debate': [item(1, 'Un sujet quelconque ?')]}
		semantic = {'query-title': [item(1, 'Un sujet quelconque ?', .806)],
			'passage-title': [item(1, 'Un sujet quelconque ?', .807)],
			'passage-metadata': [item(1, 'Un sujet quelconque ?', .805)]}
		self.assertEqual(rank_debates('qzxvbn introuvable', 'fr', lexical, semantic), [])

	def test_title_only_consensus_not_sufficient(self):
		semantic = {'query-title': [item(1, 'Un sujet quelconque ?', .95)],
			'passage-title': [item(1, 'Un sujet quelconque ?', .95)]}
		self.assertEqual(rank_debates('les robots', 'fr', {}, semantic), [])

	def test_unanimous_semantic_preference(self):
		first = item(1, 'Éducation sexuelle')
		second = item(2, 'Éducation et société')
		semantic = {m: [item(2, second['title'], .90), item(1, first['title'], .86)]
			for m in ('query-title', 'passage-title', 'passage-metadata')}
		self.assertEqual(rank_debates('éducation', 'fr', {'native-debate': [first, second]}, semantic), [second, first])

	def test_native_content_match_retained(self):
		page = item(1, 'La violence est-elle nécessaire ?')
		self.assertEqual(rank_debates('Gandhi', 'fr', {'native-debate': [page]}, {}), [page])

	def test_exact_title_and_dedup(self):
		page = item(1, 'La démocratie existe-t-elle ?')
		self.assertEqual(rank_debates(page['title'], 'fr', {'native-debate': [page, page], 'relaxed-debate': [page]}, {}), [page])

	def test_invalid_semantic_scores_and_stale_title(self):
		with self.assertRaises(ValueError):
			rank_debates('x', 'en', {}, {'query-title': [item(1, 'X', float('nan'))]})
		with self.assertRaises(ValueError):
			rank_debates('x', 'en', {'native-debate': [item(1, 'X')]}, {'query-title': [item(1, 'Y', .9)]})


if __name__ == '__main__':
	unittest.main()
