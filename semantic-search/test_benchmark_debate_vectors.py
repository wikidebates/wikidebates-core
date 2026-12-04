import unittest

from benchmark_debate_vectors import corpus, encode_batch


class DebateExperimentTest(unittest.TestCase):
	def test_corpus(self):
		manifest = {'version': 1, 'wiki': 'fr', 'pages': [
			{'page_id': 1, 'title': 'Le débat', 'metadata': ['Le débat', 'Thème']}]}
		self.assertEqual(corpus(manifest), ([1], ['Le débat'], ['Le débat\nThème']))
		manifest['pages'].append(manifest['pages'][0])
		with self.assertRaises(ValueError):
			corpus(manifest)

	def test_prefix_only_in_experiment(self):
		class Tokenizer:
			def encode_batch(self, inputs):
				return inputs

		class FakeEncoder:
			tokenizer = Tokenizer()

			def encode(self, texts):
				return self.tokenizer.encode_batch(['query: ' + text for text in texts])

		encoder = FakeEncoder()
		original = encoder.tokenizer
		self.assertEqual(encode_batch(encoder, ['Texte'], 'passage: '), ['passage: Texte'])
		self.assertIs(encoder.tokenizer, original)
		self.assertEqual(encode_batch(encoder, ['Texte'], 'query: '), ['query: Texte'])
		with self.assertRaises(ValueError):
			encode_batch(encoder, ['Texte'], 'other: ')


if __name__ == '__main__':
	unittest.main()
