import json
import tempfile
import unittest
from pathlib import Path
from urllib.parse import parse_qs, urlsplit
from unittest.mock import patch

import benchmark_native as bench


class NativeBenchmarkTest(unittest.TestCase):
	def test_cases(self):
		for lang in ('fr', 'en'):
			cases = bench.cases_for(lang)
			self.assertEqual(len(cases), 32)
			self.assertEqual(len({case['id'] for case in cases}), len(cases))

	def test_endpoints(self):
		for mode in bench.MODES:
			url = urlsplit(bench.endpoint('https://wiki.example/w', mode, 'énergie & vent', 7))
			params = parse_qs(url.query, keep_blank_values=True)
			key = {'rest-title': 'q', 'rest-page': 'q', 'action-prefix': 'pssearch', 'action-text': 'srsearch'}[mode]
			self.assertEqual(params[key], ['énergie & vent'])
			if mode.startswith('rest-'):
				self.assertEqual(url.path, '/w/rest.php/v1/search/' + mode[5:])
				self.assertEqual(params['limit'], ['7'])
			else:
				self.assertEqual(url.path, '/w/api.php')
				self.assertEqual(params['formatversion'], ['2'])

	def test_ordered_items_and_empty(self):
		for mode in bench.MODES:
			def payload(items):
				if mode.startswith('rest-'):
					return {'pages': [{'id': i, 'title': t} for i, t in items]}
				return {'query': {'prefixsearch' if mode == 'action-prefix' else 'search': [
					{'pageid': i, 'title': t} for i, t in items]}}
			self.assertEqual(bench.parse_items(mode, payload([(9, 'Nine'), (2, 'Two')])), [
				{'page_id': 9, 'title': 'Nine'}, {'page_id': 2, 'title': 'Two'}])
			self.assertEqual(bench.parse_items(mode, payload([])), [])
			with self.assertRaises(ValueError):
				bench.parse_items(mode, payload([(0, 'Invalid')]))
			with self.assertRaises(ValueError):
				bench.parse_items(mode, {'error': {'code': 'bad'}})

	def test_failure_not_counted_as_empty_success(self):
		rows = [{'ok': True, 'ms': 1, 'items': []}, {'ok': False, 'ms': 100, 'items': []},
			{'ok': True, 'ms': 9, 'items': [1]}]
		self.assertEqual(bench.stats(rows), {'n': 3, 'ok': 2, 'errors': 1, 'empty': 1,
			'median_ms': 1, 'p95_ms': 9})

	def test_private_no_overwrite(self):
		with tempfile.TemporaryDirectory() as temp:
			path = Path(temp) / 'report.json'
			bench.write_report(path, {'complete': True})
			self.assertEqual(path.stat().st_mode & 0o777, 0o600)
			with self.assertRaises(FileExistsError):
				bench.write_report(path, {'complete': False})
			self.assertEqual(json.loads(path.read_text()), {'complete': True})

	def test_transport_error(self):
		with patch.object(bench, 'urlopen', side_effect=TimeoutError):
			row = bench.fetch('rest-title', 'https://wiki.example/w', 1)
		self.assertFalse(row['ok'])
		self.assertEqual(row['error'], 'TimeoutError')


if __name__ == '__main__':
	unittest.main()
