"""Safety checks for the live comparison controller; no production socket."""

import fcntl
import os
import shutil
import signal
import subprocess
import sys
import tempfile
import time
import unittest
from pathlib import Path
from unittest.mock import patch

from benchmark_wait_live import check_command, complete_pages, instance, stop_candidate, take_lock


class LiveWaitTests(unittest.TestCase):
	def test_complete_indexes(self):
		self.assertTrue(complete_pages({'pages': {'fr': 206, 'en': 29}}))
		for pages in ({'fr': None, 'en': 29}, {'fr': 206}, {'fr': 0, 'en': 29},
				{'fr': True, 'en': 29}, {'fr': 206, 'en': 29, 'de': 1}):
			self.assertFalse(complete_pages({'pages': pages}))

	def test_command_identity_includes_source_and_wait(self):
		base = Path('/tmp/wd-test')
		source = base / 'candidate/semantic-search'
		args = [sys.executable, '-u', str(source / 'service.py'), '--base', str(base),
			'serve', '--debates', '--inference-wait-ms', '80']
		with patch.object(Path, 'read_bytes', return_value=b'\0'.join(map(os.fsencode, args)) + b'\0'):
			check_command(123, source, base, 80)
			with self.assertRaises(RuntimeError):
				check_command(123, source, base, 0)
			with self.assertRaises(RuntimeError):
				check_command(123, base / 'original/semantic-search', base, 80)

	def test_instance_checks_start_time_and_metric_identity(self):
		value = {'pid': 123, 'start_ticks': 321, 'metrics': {'metrics': {'instance_id': 'a'}}}
		self.assertEqual((123, 321, 'a'), instance(value))

	@unittest.skipUnless(shutil.which('timeout'), 'GNU timeout required')
	def test_supervisor_inherits_lock_and_releases_it_on_stop(self):
		with tempfile.TemporaryDirectory() as tmp:
			path = Path(tmp) / 'lock'
			fd = os.open(path, os.O_CREAT | os.O_RDWR, 0o600)
			other = os.open(path, os.O_RDWR)
			child = None
			try:
				take_lock(fd)
				marker = Path(tmp) / 'ready'
				child = subprocess.Popen(['timeout', '--foreground', '--signal=TERM',
					'--kill-after=2s', '10s', sys.executable, '-c',
					'import pathlib, sys, time; pathlib.Path(sys.argv[1]).touch(); time.sleep(20)',
					str(marker)], pass_fds=(fd,), start_new_session=True)
				deadline = time.monotonic() + 3
				while not marker.exists() and child.poll() is None and time.monotonic() < deadline:
					time.sleep(0.01)
				self.assertTrue(marker.exists(), 'dummy child did not start')
				os.close(fd)
				fd = None
				with self.assertRaises(BlockingIOError):
					fcntl.flock(other, fcntl.LOCK_EX | fcntl.LOCK_NB)
				stop_candidate(child)
				take_lock(other)
			finally:
				if child is not None and child.poll() is None:
					child.kill()
					child.wait()
				if fd is not None:
					os.close(fd)
				os.close(other)


if __name__ == '__main__':
	unittest.main()
