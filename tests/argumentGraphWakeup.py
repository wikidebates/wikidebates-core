#!/usr/bin/env python3
"""Exercise the bounded, non-authoritative graph journal observer."""
import contextlib
import io
import json
import os
from pathlib import Path
import runpy
import subprocess
import sys
import tempfile
import threading
import time
import unittest
from unittest import mock

M = runpy.run_path(str(Path(__file__).resolve().parents[1] / "maintenance/watchArgumentGraphJournal.py"))
C = runpy.run_path(str(Path(__file__).resolve().parents[1] / "maintenance/runArgumentGraphDependencyObservation.py"))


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
	def test_reviewed_runner_diagnostic(self):
		state = Path("/private")
		validate = mock.Mock(return_value=("runner",))
		read = mock.Mock(return_value=b"private crontab")
		self.assertEqual(M["reviewed_runner"](validate, state, read), ("runner",))
		read.assert_called_once_with(["crontab", "-l"], stderr=subprocess.PIPE)
		validate.assert_called_once_with(b"private crontab", state)
		for error, reason in (
			(PermissionError("private path"), "cron-read-denied"),
			(subprocess.CalledProcessError(1, ["crontab"], stderr=b"private: Permission denied"), "cron-read-denied"),
			(subprocess.CalledProcessError(1, ["crontab"], stderr=b"private: failure"), "cron-read-failed"),
			(FileNotFoundError("private path"), "cron-read-failed"),
		):
			validate.reset_mock()
			with self.assertRaises(M["RunnerUnavailable"]) as failure:
				M["reviewed_runner"](validate, state, mock.Mock(side_effect=error))
			self.assertEqual(str(failure.exception), reason)
			validate.assert_not_called()
		with self.assertRaisesRegex(M["RunnerUnavailable"], "^cron-runner-rejected$"):
			M["reviewed_runner"](mock.Mock(side_effect=ValueError("private runner")), state, read)
		with self.assertRaises(BlockingIOError):
			M["reviewed_runner"](validate, state, mock.Mock(side_effect=BlockingIOError()))

	def test_unavailable_runner_report_is_redacted_and_fail_closed(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			maintenance = root / "extensions/Wikidebates/maintenance"
			maintenance.mkdir(parents=True)
			state = root / "state"
			active = root / "reviews"
			state.mkdir()
			active.mkdir()
			validate = mock.Mock()
			acquire = mock.Mock()
			helpers = [
				{"WAKEUP_EXCLUSION_VERSION": 1, "acquire_wakeup_exclusion": acquire, "cron_runner": validate},
				{"private_dir": lambda path: path},
				{},
			]
			output = io.StringIO()
			argv = ["observer", "--directory", str(state), "--review-directory", str(active),
				"--hint-fr", str(root / "fr"), "--hint-en", str(root / "en"), "--service", "--wake"]
			with mock.patch.dict(M["main"].__globals__, {"PRODUCTION": root,
					"__file__": str(maintenance / "watchArgumentGraphJournal.py")}), \
					mock.patch.object(sys, "argv", argv), \
					mock.patch.object(runpy, "run_path", side_effect=helpers), \
					mock.patch.object(subprocess, "check_output",
						side_effect=subprocess.CalledProcessError(1, ["crontab"], stderr=b"secret: Permission denied")), \
					mock.patch("shutil.which", return_value="/usr/bin/php"), \
					contextlib.redirect_stdout(output):
				self.assertEqual(M["main"](), 1)
			row = json.loads(output.getvalue())
			self.assertEqual((row["status"], row["reason"], row["batches"], row["wakes"]),
				("unavailable", "cron-read-denied", 0, 0))
			self.assertNotIn("secret", output.getvalue())
			validate.assert_not_called()
			acquire.assert_not_called()
			self.assertFalse((state / "journal-observer-edit-cursor.json").exists())
			self.assertFalse(M["busy"](state / "journal-observer.lock"))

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

	def test_queue_hints_do_not_boot_php_while_idle(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			directories = (root / "fr", root / "en")
			for path in directories:
				path.mkdir(mode=0o700)
			clock = Clock()
			calls = []

			def probe(*args, **kwargs):
				calls.append((args, kwargs))
				return "dirty"

			result = M["observe_queue_hints"](10, 1000, directories, root / "web",
				probe, clock=clock.clock, sleep=clock.sleep)
			self.assertEqual(result, ("no-dirty-hint", 0))
			self.assertEqual(calls, [])

			clock = Clock()

			def edit(seconds):
				clock.sleep(seconds)
				if clock.now == 1:
					(directories[0] / ".queue-new").write_text("private", encoding="utf-8")
					(directories[0] / ".queue-new").replace(directories[0] / "1.json")

			result = M["observe_queue_hints"](10, 1000, directories, root / "web",
				probe, clock=clock.clock, sleep=edit)
			self.assertEqual(result, ("dirty", 1))
			self.assertEqual(len(calls), 1)
			self.assertEqual(calls[0][1], {"single": True})

	def test_queue_directory_replacement_or_public_permissions_refused(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			directories = (root / "fr", root / "en")
			for path in directories:
				path.mkdir(mode=0o700)
			clock = Clock()

			def replace(seconds):
				clock.sleep(seconds)
				directories[0].rename(root / "old-fr")
				directories[0].mkdir(mode=0o700)

			def probe(*args, **kwargs):
				self.fail("Replacement must not initiate SQL probing")

			result = M["observe_queue_hints"](10, 1000, directories, root / "web",
				probe, clock=clock.clock, sleep=replace)
			self.assertEqual(result, ("hint-directory-replaced", 0))
			directories[0].chmod(0o755)
			with self.assertRaises(ValueError):
				M["directory_stamp"](directories[0], root / "web")
			with self.assertRaises(ValueError):
				M["directory_stamp"](directories[1], root)
			(root / "alias").symlink_to(directories[1], target_is_directory=True)
			with self.assertRaises(ValueError):
				M["directory_stamp"](root / "alias", root / "web")

	def test_queue_hint_wakes_only_on_confirmed_dirty_journal(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			directories = (root / "fr", root / "en")
			for path in directories:
				path.mkdir(mode=0o700)

			for status in ("idle", "dirty", "quarantined", "unavailable", "deployment-busy"):
				clock = Clock()
				wakes = []

				def edit(seconds):
					clock.sleep(seconds)
					if clock.now == 1:
						(directories[0] / (status + ".json")).touch()

				def probe(*args, **kwargs):
					self.assertEqual(kwargs, {"single": True})
					return status

				def wake():
					wakes.append(True)
					return "runner-returned-zero"

				result = M["observe_queue_hints"](10, 1000, directories, root / "web",
					probe, wake=wake, clock=clock.clock, sleep=edit)
				self.assertEqual(len(wakes), 1 if status == "dirty" else 0)
				self.assertEqual(result[0], {"idle": "no-dirty-hint",
					"dirty": "runner-returned-zero"}.get(status, status))

	def test_service_watermark_survives_windows_and_lock_contention(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			directories = (root / "fr", root / "en")
			for path in directories:
				path.mkdir(mode=0o700)
			stamp = lambda: tuple(M["directory_stamp"](path, root / "web") for path in directories)
			previous = stamp()
			clock = Clock()
			saved = []
			calls = []
			(directories[0] / "1.json").touch()

			def probe(*args, **kwargs):
				calls.append("probe")
				return "dirty"

			def wake():
				calls.append("wake")
				return "runner-returned-zero"

			# A passive cron proof prevents all optional SQL work. The
			# watermark must still describe the earlier clean observation.
			result = M["serve_queue_hints"](5, 250, directories, root / "web", probe, wake,
				previous, saved.append, lambda: "wake-paused", clock.clock, clock.sleep)
			self.assertEqual(result[0], "hint-deferred")
			self.assertEqual(calls, [])
			self.assertEqual(saved, [])

			# The next window sees the original change even if there is no
			# new file event. A shell success requires a second SQL probe.
			clock = Clock()
			statuses = iter(("dirty", "idle"))

			def confirmed(*args, **kwargs):
				calls.append("probe")
				return next(statuses)

			result = M["serve_queue_hints"](5, 250, directories, root / "web", confirmed, wake,
				previous, saved.append, lambda: "ready", clock.clock, clock.sleep)
			self.assertEqual(result, ("service-clean", 2, 1))
			self.assertEqual(calls, ["probe", "wake", "probe"])
			self.assertEqual(saved, [stamp()])

			# With the confirmed watermark, the idle window uses no SQL.
			clock = Clock()
			calls.clear()
			result = M["serve_queue_hints"](5, 250, directories, root / "web", probe, wake,
				saved[0], saved.append, lambda: "ready", clock.clock, clock.sleep)
			self.assertEqual(result, ("no-dirty-hint", 0, 0))
			self.assertEqual(calls, [])

	def test_service_change_during_probe_and_persistent_dirty_budget(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			directories = (root / "fr", root / "en")
			for path in directories:
				path.mkdir(mode=0o700)
			stamp = lambda: tuple(M["directory_stamp"](path, root / "web") for path in directories)
			before = stamp()
			clock = Clock()
			saved = []
			calls = []

			def probe(*args, **kwargs):
				calls.append("probe")
				if len(calls) == 1:
					(directories[1] / "during-probe.json").touch()
				return "idle"

			result = M["serve_queue_hints"](5, 250, directories, root / "web", probe,
				lambda: self.fail("Idle probe cannot wake"), None, saved.append,
				lambda: "ready", clock.clock, clock.sleep)
			self.assertEqual(result, ("no-dirty-hint", 3, 0))
			self.assertEqual(saved, [before, stamp()])

			# A successful runner without actual clean SQL is not proof.
			clock = Clock()
			saved.clear()
			result = M["serve_queue_hints"](5, 250, directories, root / "web",
				lambda *args, **kwargs: "dirty", lambda: "runner-returned-zero",
				None, saved.append, lambda: "ready", clock.clock, clock.sleep)
			self.assertEqual(result, ("hint-deferred", 6, 6))
			self.assertEqual(saved, [])

	def test_bursts_keep_waking_with_an_unhealthy_peer(self):
		for spacing in (3, 10):
			for edited, failure in (("fr", "unavailable"), ("en", "quarantined")):
				clock = Clock()
				wakes, saved = [], []
				events = [1 + n * spacing for n in range(6)]
				zero = (0,) * 4
				def stamp(lang, web):
					n = sum(t <= clock.now for t in events) if lang == edited else 1
					return (1, lang), (0, 0, n, 0)
				def probe(*args, language, **kwargs):
					if language != edited:
						return failure
					return "dirty" if len(wakes) < stamp(edited, None)[1][2] else "idle"
				def wake():
					wakes.append(clock.now)
					clock.sleep(1.5)
					return "runner-returned-zero"
				with mock.patch.dict(M["serve_queue_hints"].__globals__, {
					"mutation_stamp": stamp, "directory_stamp": lambda lang, web: (1, lang),
				}):
					status, probes, starts = M["serve_queue_hints"](60, 250, ("fr", "en"), None,
						probe, wake, (zero, zero), saved.append, lambda: "ready",
						clock.clock, clock.sleep, mutation_only=True, settle_seconds=4)
				self.assertEqual(status, "hint-deferred")
				self.assertEqual(starts, 6)
				self.assertTrue(all(0 <= wake - t <= 1 for wake, t in zip(wakes, events)), wakes)
				self.assertLessEqual(probes, 32)
				index = ("fr", "en").index(edited)
				self.assertEqual(saved[-1][index], (0, 0, 6, 0))
				self.assertTrue(all(row[1 - index] == zero for row in saved))

	def test_editorial_hints_ignore_cache_preparation_churn(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			directories = (root / "fr", root / "en")
			for path in directories:
				path.mkdir(mode=0o700)
				(path / "locks").mkdir(mode=0o700)
			web = root / "web"
			stamps = lambda: tuple(M["mutation_stamp"](path, web)[1] for path in directories)
			previous = stamps()
			self.assertEqual(previous, ((0, 0, 0, 0), (0, 0, 0, 0)))
			clock = Clock()
			saved = []
			calls = []
			churn = 0

			def edit(seconds):
				nonlocal churn
				clock.sleep(seconds)
				# Over twelve separate cache acknowledgements / cursor writes
				# would consume the ordinary directory-metadata probe budget.
				churn += 1
				(directories[1] / "daily-cursor.json").write_text(str(churn))
				(directories[1] / f"{churn}.json").touch()
				(directories[1] / f"{churn}.json").unlink()
				if clock.now == 6:
					hint = directories[0] / "locks" / "graph-mutation-hint"
					hint.touch(mode=0o600)

			statuses = iter(("dirty", "idle"))

			def probe(*args, **kwargs):
				calls.append(clock.now)
				self.assertGreaterEqual(clock.now, 6, "Cache churn may not start SQL probes")
				return next(statuses)

			result = M["serve_queue_hints"](12, 250, directories, web, probe,
				lambda: "runner-returned-zero", previous, saved.append, lambda: "ready",
				clock.clock, edit, mutation_only=True)
			self.assertEqual(result, ("service-clean", 2, 1))
			self.assertEqual(len(calls), 2)
			self.assertGreater(churn, 12)
			self.assertEqual(saved, [stamps()])

			# The marker is metadata only; reject public, nonempty or
			# symlinked hints rather than reading or trusting their bytes.
			hint = directories[0] / "locks" / "graph-mutation-hint"
			hint.chmod(0o644)
			with self.assertRaises(ValueError):
				M["mutation_stamp"](directories[0], web)
			hint.chmod(0o600)
			hint.write_text("invalid")
			with self.assertRaises(ValueError):
				M["mutation_stamp"](directories[0], web)
			hint.unlink()
			hint.symlink_to(root / "absent")
			with self.assertRaises(ValueError):
				M["mutation_stamp"](directories[0], web)

	def test_editorial_settling_repairs_unannounced_late_sql(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			directories = (root / "fr", root / "en")
			for path in directories:
				path.mkdir(mode=0o700)
				(path / "locks").mkdir(mode=0o700)
			web = root / "web"
			stamps = lambda: tuple(M["mutation_stamp"](path, web)[1] for path in directories)
			before = stamps()
			clock = Clock()
			saved = []
			calls = []
			wakes = []
			dirty = False
			late = False

			def edit(seconds):
				nonlocal dirty, late
				clock.sleep(seconds)
				if 1 <= clock.now < 1.25:
					(directories[0] / "locks/graph-mutation-hint").touch(mode=0o600)
					dirty = True
				if clock.now >= 1.5 and not late:
					# SQL capture sees a dependent mutation after the
					# first runner and idle probe, with no new marker.
					dirty = True
					late = True

			def probe(*args, **kwargs):
				calls.append((clock.now, dirty))
				return "dirty" if dirty else "idle"

			def wake():
				nonlocal dirty
				wakes.append(clock.now)
				dirty = False
				return "runner-returned-zero"

			result = M["serve_queue_hints"](15, 250, directories, web, probe, wake,
				before, saved.append, lambda: "ready", clock.clock, edit,
				mutation_only=True, settle_seconds=4)
			self.assertEqual(result[0], "service-clean")
			self.assertEqual(len(wakes), 2)
			self.assertLess(wakes[1] - 1.5, 1.5)
			self.assertLessEqual(len(calls), 8)
			self.assertEqual(saved, [stamps()])
			self.assertFalse(dirty)
			# The next truly idle window must not bootstrap SQL again.
			clock = Clock()
			calls.clear()
			result = M["serve_queue_hints"](10, 250, directories, web, probe,
				lambda: self.fail("Idle window cannot wake"), saved[0], saved.append,
				lambda: "ready", clock.clock, clock.sleep, mutation_only=True, settle_seconds=4)
			self.assertEqual(result, ("no-dirty-hint", 0, 0))

	def test_interrupted_settling_keeps_durable_hint(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			directories = (root / "fr", root / "en")
			for path in directories:
				path.mkdir(mode=0o700)
				(path / "locks").mkdir(mode=0o700)
			web = root / "web"
			stamps = lambda: tuple(M["mutation_stamp"](path, web)[1] for path in directories)
			before = stamps()
			(directories[0] / "locks/graph-mutation-hint").touch(mode=0o600)
			saved = []
			clock = Clock()
			result = M["serve_queue_hints"](5, 250, directories, web,
				lambda *a, **k: "idle", lambda: self.fail("No dirty work yet"),
				before, saved.append, lambda: "ready", clock.clock, clock.sleep,
				mutation_only=True, settle_seconds=4)
			self.assertEqual(result[0], "hint-deferred")
			self.assertEqual(saved, [], "Interrupted settling cannot consume the editorial hint")
			clock = Clock()
			wakes = []
			dirty = True

			def wake():
				nonlocal dirty
				dirty = False
				wakes.append(True)
				return "runner-returned-zero"

			result = M["serve_queue_hints"](15, 250, directories, web,
				lambda *a, **k: "dirty" if dirty else "idle", wake,
				before, saved.append, lambda: "ready", clock.clock, clock.sleep,
				mutation_only=True, settle_seconds=4)
			self.assertEqual(result[0], "service-clean")
			self.assertEqual(wakes, [True])
			self.assertEqual(saved, [stamps()])

	def test_private_service_cursor_and_liveness(self):
		import os
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			directories = (root / "fr", root / "en")
			for path in directories:
				path.mkdir(mode=0o700)
				(path / "locks").mkdir(mode=0o700)
			cursor = root / "cursor.json"
			self.assertIsNone(M["read_queue_cursor"](cursor))
			stamps = tuple(M["directory_stamp"](path, root / "web") for path in directories)
			cursor.write_text(json.dumps({"schema": 1, "stamps": stamps}), encoding="utf-8")
			cursor.chmod(0o600)
			self.assertEqual(M["read_queue_cursor"](cursor), stamps)
			fds = M["active_queue_locks"](directories, root / "web")
			try:
				for path in directories:
					self.assertTrue(M["busy"](path / "locks/graph-wakeup-active.lock"))
				# Liveness is in locks/, so it cannot produce a record hint.
				self.assertEqual(tuple(M["directory_stamp"](path, root / "web")
					for path in directories), stamps)
			finally:
				for fd in fds:
					os.close(fd)
			for path in directories:
				self.assertFalse(M["busy"](path / "locks/graph-wakeup-active.lock"))
			cursor.chmod(0o644)
			with self.assertRaises(ValueError):
				M["read_queue_cursor"](cursor)
			cursor.unlink()
			cursor.symlink_to(root / "absent")
			with self.assertRaises(OSError):
				M["read_queue_cursor"](cursor)

	def test_guarded_wakeup_defers_to_passive_proof(self):
		import os
		with tempfile.TemporaryDirectory() as directory:
			state = Path(directory)
			path = state / "journal-wakeup-exclusion.lock"
			acquire = lambda root: M["private_lock"](root / path.name)
			calls = []

			def invoke(fd):
				self.assertTrue(M["busy"](path))
				calls.append(True)
				return "runner-returned-zero"

			fd = acquire(state)
			try:
				self.assertEqual(M["guarded_wakeup"](state, acquire, lambda: True, invoke), "wake-paused")
			finally:
				os.close(fd)
			self.assertEqual(M["guarded_wakeup"](state, acquire, lambda: False, invoke), "wake-deferred")
			self.assertEqual(M["guarded_wakeup"](state, acquire, lambda: True, invoke), "runner-returned-zero")
			self.assertEqual(calls, [True])
			self.assertFalse(M["busy"](path))

	def test_waiting_shell_retains_guard_after_observer_closes_its_fd(self):
		import os
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			path = root / "journal-wakeup-exclusion.lock"
			runner = root / "runner.sh"
			runner.write_text('while [ ! -f release ]; do sleep 0.02; done\nexit 0\n', encoding="utf-8")
			fd = M["private_lock"](path)
			try:
				process = M["start_guarded_runner"](runner, root, fd)
			finally:
				os.close(fd)
			try:
				self.assertTrue(M["busy"](path))
			finally:
				(root / "release").touch()
				self.assertEqual(process.wait(timeout=5), 0)
			self.assertFalse(M["busy"](path))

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

	def test_priority_never_omits_a_wiki_or_changes_explicit_observation(self):
		for preferred, expected in (("fr", ("fr", "en")), ("en", ("en", "fr")),
			(None, ("en", "fr")), ("FR", ("en", "fr")), ("other", ("en", "fr"))):
			self.assertEqual(C["maintenance_order"](True, preferred), expected)
			self.assertEqual(C["maintenance_order"](False, preferred), ("en", "fr"))

	def test_preflights_overlap_only_for_reviewed_wake_and_join_before_return(self):
		for preferred in ("fr", "en"):
			with self.subTest(preferred=preferred):
				barrier = threading.Barrier(2, timeout=5)
				finished = []
				def invoke(lang, mode):
					self.assertEqual(mode, "preflight")
					barrier.wait()
					finished.append(lang)
					return lang + "-checked"
				result = C["preflight_pair"](invoke, True, preferred)
				self.assertCountEqual(finished, ["fr", "en"])
				self.assertEqual(result, {"fr": "fr-checked", "en": "en-checked"})

	def test_preflights_keep_original_order_for_cron_and_explicit_observations(self):
		for maintain, preferred in ((True, None), (True, "FR"), (False, "fr"), (False, "en")):
			calls = []
			def invoke(lang, mode):
				calls.append((lang, mode))
				return lang
			result = C["preflight_pair"](invoke, maintain, preferred)
			self.assertEqual(calls, [("en", "preflight"), ("fr", "preflight")])
			self.assertEqual(result, {"en": "en", "fr": "fr"})

	def test_parallel_preflight_failure_waits_for_peer_and_does_not_return_results(self):
		for failed in ("fr", "en"):
			with self.subTest(failed=failed):
				barrier = threading.Barrier(2, timeout=5)
				finished = []
				def invoke(lang, mode):
					self.assertEqual(mode, "preflight")
					try:
						barrier.wait()
						if lang == failed:
							raise RuntimeError("Preflight refused")
						return lang
					finally:
						finished.append(lang)
				with self.assertRaisesRegex(RuntimeError, "^Preflight refused$"):
					C["preflight_pair"](invoke, True, "fr")
				self.assertCountEqual(finished, ["fr", "en"])

	def test_guarded_shell_passes_only_current_valid_priority(self):
		from unittest.mock import patch
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			runner = root / "runner.sh"
			runner.write_text('printf "%s" "${WD_GRAPH_WAKE_PRIORITY-unset}" > result\n', encoding="utf-8")
			fd = M["private_lock"](root / "guard.lock")
			try:
				with patch.dict(os.environ, {"WD_GRAPH_WAKE_PRIORITY": "en"}):
					for preferred, expected in (("fr", "fr"), ("en", "en"), (None, "unset"), ("bad", "unset")):
						process = M["start_guarded_runner"](runner, root, fd, preferred=preferred)
						self.assertEqual(process.wait(timeout=5), 0)
						self.assertEqual((root / "result").read_text(), expected)
			finally:
				os.close(fd)

	def test_pair_priority_is_observed_not_inferred(self):
		with tempfile.TemporaryFile() as lock:
			for states, result, priority in (
				({"fr": "dirty", "en": "idle"}, "dirty", ["fr"]),
				({"fr": "idle", "en": "dirty"}, "dirty", ["en"]),
				({"fr": "dirty", "en": "unavailable"}, "dirty", ["fr"]),
				({"fr": "quarantined", "en": "dirty"}, "dirty", ["en"]),
				({"fr": "idle", "en": "idle"}, "idle", []),
				({"fr": "idle", "en": "quarantined"}, "quarantined", []),
				({"fr": "idle", "en": "unavailable"}, "unavailable", [])):
				commands = {lang: ([sys.executable, "-c", "print(" +
					repr(hint(language=lang, status=status).decode()) + ")"], os.environ.copy())
					for lang, status in states.items()}
				seen = []
				self.assertEqual(M["read_pair"](commands, time.monotonic() + 5, lock.fileno(),
					on_dirty=seen.append), result)
				self.assertEqual(seen, priority)

	def test_pair_ends_promptly_on_dirty(self):
		import os
		with tempfile.TemporaryFile() as lock:
			fd = lock.fileno()
			commands = {
				"fr": ([sys.executable, "-c", "import os; os.fstat(" + str(fd) + "); print(" +
					repr(hint(status="dirty").decode()) + ")"], os.environ.copy()),
				"en": ([sys.executable, "-c", "import time; time.sleep(30)"], os.environ.copy()),
			}
			seen = []
			self.assertEqual(M["read_pair"](commands, time.monotonic() + 5, fd, on_dirty=seen.append), "dirty")
			self.assertEqual(seen, ["fr"])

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
