"""Integration checks with a real PHP process and an isolated fake Unix server."""

import json
import os
import shutil
import socket
import subprocess
import tempfile
import threading
import time
import unittest
from pathlib import Path

PHP = shutil.which(os.environ.get('WD_TEST_PHP', 'php'))
CLIENT = Path(__file__).resolve().parent.parent / 'src/SemanticSearchClient.php'
SCRIPT = r'''
require $argv[1];
$c = new \MediaWiki\Extension\Wikidebates\SemanticSearchClient($argv[2], (int)$argv[3]);
$t = hrtime(true);
$result = $c->search($argv[4], $argv[5], (int)$argv[6]);
echo json_encode(['result' => $result, 'ms' => (hrtime(true)-$t)/1e6], JSON_THROW_ON_ERROR);
'''


@unittest.skipUnless(PHP, 'PHP CLI unavailable')
class PHPClientTest(unittest.TestCase):
	def setUp(self):
		self.temp = tempfile.TemporaryDirectory()
		self.addCleanup(self.temp.cleanup)
		self.path = Path(self.temp.name) / 'fake.sock'

	def call(self, timeout=150, wiki='fr', title='Exemple', limit=10):
		proc = subprocess.run([PHP, '-r', SCRIPT, str(CLIENT), str(self.path), str(timeout), wiki, title, str(limit)],
			capture_output=True, text=True, timeout=5, check=True)
		self.assertEqual(proc.stderr, '')
		return json.loads(proc.stdout)

	def with_server(self, action, **kwargs):
		received, errors = [], []
		with socket.socket(socket.AF_UNIX, socket.SOCK_STREAM) as listener:
			listener.bind(str(self.path))
			listener.listen(1)
			listener.settimeout(3)
			def serve():
				try:
					conn, _ = listener.accept()
					with conn:
						conn.settimeout(1)
						with conn.makefile('rb') as stream:
							received.append(json.loads(stream.readline()))
						action(conn)
				except Exception as exc:
					errors.append(exc)
			thread = threading.Thread(target=serve)
			thread.start()
			try:
				result = self.call(**kwargs)
			finally:
				thread.join(4)
			self.assertFalse(thread.is_alive())
			self.assertEqual(errors, [])
		self.path.unlink()
		self.assertEqual(received, [{'version': 1, 'action': 'search',
			'wiki': kwargs.get('wiki', 'fr'), 'title': kwargs.get('title', 'Exemple'), 'limit': kwargs.get('limit', 10)}])
		return result

	def reply(self, value, **kwargs):
		return self.with_server(lambda conn: conn.sendall(json.dumps(value).encode() + b'\n'), **kwargs)

	def test_valid(self):
		item = {'page_id': 123, 'title': 'L’éducation', 'score': 0.94}
		result = self.reply({'ok': True, 'candidates': [item]})
		self.assertEqual(result['result'], {'status': 'ok', 'candidates': [item]})

	def test_empty_and_busy(self):
		self.assertEqual(self.reply({'ok': True, 'candidates': []})['result']['status'], 'ok')
		self.assertEqual(self.reply({'ok': False, 'error': 'busy'})['result']['status'], 'busy')

	def test_absent(self):
		self.assertEqual(self.call()['result']['status'], 'unavailable')

	def test_invalid_arguments(self):
		for kwargs in ({'wiki': 'xx'}, {'title': 'x' * 256}, {'limit': 31}, {'timeout': 0}):
			self.assertEqual(self.call(**kwargs)['result']['status'], 'invalid')

	def test_invalid_responses(self):
		item = {'page_id': 1, 'title': 'A', 'score': 0.9}
		for items in ([item, item], [dict(item, page_id='1')], [dict(item, score=1.5)], [dict(item, title='')]):
			self.assertEqual(self.reply({'ok': True, 'candidates': items})['result']['status'], 'invalid')
		self.assertEqual(self.with_server(lambda conn: conn.sendall(b'not-json\n'))['result']['status'], 'invalid')

	def test_fragmented_reply(self):
		def send(conn):
			conn.sendall(b'{"ok":true,')
			time.sleep(0.01)
			conn.sendall(b'"candidates":[]}\n')
		self.assertEqual(self.with_server(send)['result']['status'], 'ok')

	def test_absolute_deadline(self):
		def drip(conn):
			for _ in range(10):
				try:
					conn.sendall(b' ')
					time.sleep(0.03)
				except OSError:
					break
		result = self.with_server(drip, timeout=100)
		self.assertEqual(result['result']['status'], 'timeout')
		self.assertGreaterEqual(result['ms'], 85)
		self.assertLess(result['ms'], 250)


if __name__ == '__main__':
	unittest.main()
