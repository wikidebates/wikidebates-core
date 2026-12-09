#!/usr/bin/env python3
"""Exercise the bounded, non-authoritative graph journal observer."""
import json
from pathlib import Path
import runpy
import sys
import tempfile
import time
import unittest

M = runpy.run_path(str(Path(__file__).resolve().parents[1] / "maintenance/watchArgumentGraphJournal.py"))


def hint(language="fr", status="idle", samples=1):
	return json.dumps({"type": "wd-graph-journal-probe", "language": language,
		"status": status, "samples": samples}).encode()


class Clock:
	def __init__(self):
		self.now = 0

	def clock(self):
		return self.now

	def sleep(self, seconds):
		self.now += seconds


class WakeupTest(unittest.TestCase):
	def test_hints(self):
		for status in ("idle", "dirty", "quarantined", "unavailable"):
			self.assertEqual(M["parse_hint"](hint(status=status), "fr"), status)
		for raw in (hint(language="en", status="dirty"), hint(status="anything"),
			hint(status="dirty", samples=True), hint(status="dirty", samples=31),
			b"not json", b" " * 4097, b"[]"):
			self.assertEqual(M["parse_hint"](raw, "fr"), "unavailable")

	def run_window(self, statuses, seconds=20, enabled=True):
		clock = Clock()
		wakes = []
		budgets = []
		statuses = iter(statuses)

		def probe(budget, interval):
			budgets.append(budget)
			self.assertLessEqual(budget, 12)
			self.assertEqual(interval, 1000)
			status = next(statuses, "idle")
			clock.sleep(1 if status != "idle" else budget)
			return status

		def wake():
			wakes.append(True)
			return "runner-returned-zero"

		result = M["observe_window"](seconds, 1000, probe, wake if enabled else None,
			clock=clock.clock, sleep=clock.sleep)
		return result, len(wakes), budgets

	def test_only_dirty_can_wake(self):
		self.assertEqual(self.run_window(["idle"])[1], 0)
		self.assertEqual(self.run_window(["dirty"])[0], ("runner-returned-zero", 1))
		self.assertEqual(self.run_window(["dirty", "dirty"])[1], 1)
		self.assertEqual(self.run_window(["dirty"], enabled=False)[0], ("dirty", 1))
		for status in ("deployment-hold", "deployment-busy", "unavailable", "quarantined"):
			self.assertEqual(self.run_window([status])[:2], ((status, 1), 0))
		self.assertEqual(self.run_window(["maintenance-busy", "dirty"])[1], 1)
		result, wakes, _ = self.run_window(["maintenance-busy"] * 20)
		self.assertEqual(result[0], "maintenance-busy")
		self.assertEqual(wakes, 0)
		self.assertEqual(self.run_window(["idle", "dirty"], seconds=15)[1], 0)

	def test_lock_is_not_authority(self):
		with tempfile.TemporaryDirectory() as directory:
			path = Path(directory) / "observer.lock"
			fd = M["private_lock"](path)
			try:
				self.assertTrue(M["busy"](path))
				with self.assertRaises(BlockingIOError):
					M["private_lock"](path)
			finally:
				import os
				os.close(fd)
			self.assertFalse(M["busy"](path))
			path.chmod(0o644)
			with self.assertRaises(ValueError):
				M["busy"](path)

	def test_pair_ends_promptly_on_dirty(self):
		import os
		with tempfile.TemporaryFile() as lock:
			fd = lock.fileno()
			commands = {
				"fr": ([sys.executable, "-c", "import os; os.fstat(" + str(fd) + "); print(" +
					repr(hint(status="dirty").decode()) + ")"], os.environ.copy()),
				"en": ([sys.executable, "-c", "import time; time.sleep(30)"], os.environ.copy()),
			}
			self.assertEqual(M["read_pair"](commands, time.monotonic() + 5, fd), "dirty")

	def test_pair_requires_both_idle(self):
		import os
		with tempfile.TemporaryFile() as lock:
			commands = {lang: ([sys.executable, "-c", "print(" + repr(hint(language=lang).decode()) + ")"],
				os.environ.copy()) for lang in ("fr", "en")}
			self.assertEqual(M["read_pair"](commands, time.monotonic() + 5, lock.fileno()), "idle")
			commands["en"] = ([sys.executable, "-c", "raise SystemExit(1)"], os.environ.copy())
			self.assertEqual(M["read_pair"](commands, time.monotonic() + 5, lock.fileno()), "unavailable")
			commands["en"] = ([sys.executable, "-c", "print(" + repr(hint(language="en", status="quarantined").decode()) + ")"], os.environ.copy())
			self.assertEqual(M["read_pair"](commands, time.monotonic() + 5, lock.fileno()), "quarantined")


if __name__ == "__main__":
	unittest.main()
