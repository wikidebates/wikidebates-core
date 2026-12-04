"""Offline E5 Base FP32 inference, matching phase 2 exactly."""

from pathlib import Path

import numpy as np

from index import DIMENSION, MODEL_REVISION


class Encoder:
	def __init__(self, snapshot):
		import onnxruntime as ort
		from tokenizers import Tokenizer

		snapshot = Path(snapshot)
		if snapshot.name != MODEL_REVISION:
			raise ValueError('unexpected model revision directory')
		model = snapshot / 'onnx/model.onnx'
		tokenizer = snapshot / 'onnx/tokenizer.json'
		if not model.is_file() or not tokenizer.is_file():
			raise FileNotFoundError('local model or tokenizer missing')
		self.tokenizer = Tokenizer.from_file(str(tokenizer))
		pad_token = self.tokenizer.id_to_token(1)
		if pad_token is None:
			raise ValueError('missing E5 padding token')
		self.tokenizer.enable_truncation(max_length=128)
		self.tokenizer.enable_padding(pad_id=1, pad_token=pad_token)
		options = ort.SessionOptions()
		options.intra_op_num_threads = 2
		options.inter_op_num_threads = 1
		options.execution_mode = ort.ExecutionMode.ORT_SEQUENTIAL
		options.add_session_config_entry('session.intra_op.allow_spinning', '0')
		options.add_session_config_entry('session.inter_op.allow_spinning', '0')
		self.session = ort.InferenceSession(str(model), sess_options=options, providers=['CPUExecutionProvider'])
		self.input_names = [x.name for x in self.session.get_inputs()]
		self.output_names = [x.name for x in self.session.get_outputs()]

	def encode(self, titles, prefix='query: '):
		if prefix not in ('query: ', 'passage: '):
			raise ValueError('invalid embedding prefix')
		if not titles or len(titles) > 32:
			raise ValueError('invalid embedding batch size')
		enc = self.tokenizer.encode_batch([prefix + t for t in titles])
		data = {
			'input_ids': np.asarray([e.ids for e in enc], dtype=np.int64),
			'attention_mask': np.asarray([e.attention_mask for e in enc], dtype=np.int64),
			'token_type_ids': np.asarray([e.type_ids for e in enc], dtype=np.int64),
		}
		inputs = {name: data[name] for name in self.input_names}
		wanted = ['last_hidden_state'] if 'last_hidden_state' in self.output_names else None
		out = self.session.run(wanted, inputs)[0]
		if out.ndim != 3 or out.shape[:2] != data['attention_mask'].shape or out.shape[2] != DIMENSION:
			raise ValueError('unexpected E5 output shape')
		mask = data['attention_mask'][..., None].astype(np.float32)
		vectors = (out.astype(np.float32) * mask).sum(axis=1) / mask.sum(axis=1)
		vectors = vectors / np.maximum(np.linalg.norm(vectors, axis=1, keepdims=True), 1e-12)
		if not np.isfinite(vectors).all() or not np.allclose(np.linalg.norm(vectors, axis=1), 1.0, rtol=0, atol=0.002):
			raise ValueError('invalid E5 output vector')
		return np.ascontiguousarray(vectors, dtype=np.float32)

	def __call__(self, title):
		return self.encode([title])[0]


def verify_encoder(indexes, encode, samples_per_wiki=5):
	"""Check existing vectors without changing them; allow FP32 batch-rounding noise."""
	if not 1 <= samples_per_wiki <= 32:
		raise ValueError('invalid sample count')
	results = {}
	for wiki, index in indexes.items():
		if not len(index.ids):
			results[wiki] = {'samples': 0, 'min_cosine': None, 'max_abs_difference': None}
			continue
		positions = np.linspace(0, len(index.ids) - 1, min(samples_per_wiki, len(index.ids)), dtype=int)
		scores, differences = [], []
		for i in positions:
			actual = encode(index.titles[i])
			expected = index.vectors[i]
			if actual.shape != (DIMENSION,) or actual.dtype != np.float32 or not np.isfinite(actual).all():
				raise ValueError('invalid witness vector')
			norm = float(np.linalg.norm(actual))
			if not np.isclose(norm, 1.0, rtol=0, atol=0.002):
				raise ValueError('invalid witness norm')
			score = float(np.dot(actual, expected) / (norm * np.linalg.norm(expected)))
			difference = float(np.max(np.abs(actual - expected)))
			if not np.isfinite(score) or score < 0.9999 or difference > 0.002:
				raise ValueError(f'{wiki}: encoder does not match stored witness (page ID {index.ids[i]})')
			scores.append(min(1.0, score))
			differences.append(difference)
		results[wiki] = {'samples': len(scores), 'min_cosine': min(scores), 'max_abs_difference': max(differences)}
	return results
