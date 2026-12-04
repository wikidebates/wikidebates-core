import sys
import tempfile
import unittest
from pathlib import Path
from types import SimpleNamespace
from unittest.mock import patch

import numpy as np

from encoder import Encoder, verify_encoder
from index import DIMENSION, MODEL_REVISION, Index
from test_service import unit


class FakeTokenizer:
	def id_to_token(self, value):
		assert value == 1
		return '<pad>'

	def enable_truncation(self, **kwargs):
		assert kwargs == {'max_length': 128}

	def enable_padding(self, **kwargs):
		assert kwargs == {'pad_id': 1, 'pad_token': '<pad>'}

	def encode_batch(self, texts):
		assert texts in (['query: Exemple', 'query: Example'], ['passage: Exemple', 'passage: Example'])
		return [
			SimpleNamespace(ids=[0, 2, 1], attention_mask=[1, 1, 0], type_ids=[0, 0, 0]),
			SimpleNamespace(ids=[0, 3, 2], attention_mask=[1, 1, 1], type_ids=[0, 0, 0]),
		]


class FakeOptions:
	def __init__(self):
		self.config = {}

	def add_session_config_entry(self, key, value):
		self.config[key] = value


class FakeSession:
	def __init__(self, path, sess_options, providers):
		assert Path(path).name == 'model.onnx'
		assert providers == ['CPUExecutionProvider']
		assert sess_options.intra_op_num_threads == 2
		assert sess_options.inter_op_num_threads == 1
		assert sess_options.execution_mode == 'sequential'
		assert sess_options.config == {'session.intra_op.allow_spinning': '0', 'session.inter_op.allow_spinning': '0'}

	def get_inputs(self):
		return [SimpleNamespace(name=x) for x in ('input_ids', 'attention_mask')]

	def get_outputs(self):
		return [SimpleNamespace(name='last_hidden_state')]

	def run(self, wanted, inputs):
		assert wanted == ['last_hidden_state']
		assert set(inputs) == {'input_ids', 'attention_mask'}
		assert all(x.dtype == np.int64 for x in inputs.values())
		out = np.stack([
			np.stack([unit(0), unit(1), unit(2) * 100]),
			np.stack([unit(2), unit(2), unit(2)]),
		])
		return [out]


class EncoderTest(unittest.TestCase):
	def test_preprocessing_and_pooling(self):
		with tempfile.TemporaryDirectory() as temp:
			snapshot = Path(temp) / MODEL_REVISION
			(snapshot / 'onnx').mkdir(parents=True)
			for name in ('model.onnx', 'tokenizer.json'):
				(snapshot / 'onnx' / name).touch()
			ort = SimpleNamespace(SessionOptions=FakeOptions, ExecutionMode=SimpleNamespace(ORT_SEQUENTIAL='sequential'), InferenceSession=FakeSession)
			tokenizers = SimpleNamespace(Tokenizer=SimpleNamespace(from_file=lambda _: FakeTokenizer()))
			with patch.dict(sys.modules, {'onnxruntime': ort, 'tokenizers': tokenizers}):
				encoder = Encoder(snapshot)
				vectors = encoder.encode(['Exemple', 'Example'])
				passages = encoder.encode(['Exemple', 'Example'], 'passage: ')
				with self.assertRaises(ValueError):
					encoder.encode(['Exemple'], 'invalid: ')
				np.testing.assert_array_equal(vectors, passages)
			self.assertEqual(vectors.shape, (2, DIMENSION))
			self.assertEqual(vectors.dtype, np.float32)
			np.testing.assert_allclose(vectors[0], (unit(0) + unit(1)) / np.sqrt(2), atol=1e-7)
			np.testing.assert_array_equal(vectors[1], unit(2))

	def test_witnesses(self):
		indexes = {'fr': Index([1], ['FR'], np.stack([unit(0)])),
			'en': Index([2], ['EN'], np.stack([unit(1)]))}
		result = verify_encoder(indexes, lambda t: unit(0 if t == 'FR' else 1))
		self.assertEqual(result['en']['min_cosine'], 1)
		with self.assertRaises(ValueError):
			verify_encoder(indexes, lambda t: unit(0))
		with self.assertRaises(ValueError):
			verify_encoder(indexes, lambda t: np.zeros(DIMENSION, dtype=np.float32))


if __name__ == '__main__':
	unittest.main()
