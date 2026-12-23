"""Pure driver contract tests; no MediaWiki, Git or server access."""
import copy
import io
import os
import subprocess
from unittest.mock import patch
from contextlib import contextmanager, redirect_stdout
import hashlib
import json
from pathlib import Path
import tempfile
import threading
import sys
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "maintenance"))
import runRedundantTitleCampaign as c
import runRedundantTitleMigration as migration


class Fake:
    def __init__(self):
        self.cursor = 27
        self.version = {"farm": "a" * 40, "core": "b" * 40}
        self.calls = []
        self.deferred = []
        self.active = False
        self.stale = None
        self.refuse = False

    @contextmanager
    def transaction(self):
        assert not self.active
        self.active = True
        try:
            yield
        finally:
            self.active = False

    def pins(self):
        assert self.active
        return dict(self.version)

    def status(self, wiki):
        assert self.active
        return self.cursor

    def preview(self, wiki, after, limit):
        assert self.active
        return {"contract": c.REVIEW, "wiki": wiki + "wikidebates",
                "actor": {"name": "Wikirobot", "id": 320},
                "start_after": after, "limit": limit, "scanned": 1,
                "next_after": after + 1, "end_reached": limit > 1,
                "eligible": 1, "candidate_removals": 1,
                "pages": [{"id": after + 1, "count": 1,
                           "revision": 99 if self.stale == after else 100}],
                "review_sha256": hashlib.sha256(str(after).encode()).hexdigest()}

    def apply(self, wiki, after, limit, sha, cache_page=None, defer_cache=False):
        assert self.active and after == self.cursor
        self.calls.append((wiki, after, sha, cache_page))
        self.deferred.append(defer_cache)
        if self.refuse:
            return {"status": "health-refused"}
        self.cursor = after + 1
        return {"status": "complete", "review_sha256": sha,
                "saved": 1, "removals": 1, "resume_after": self.cursor,
                "end_reached": limit > 1}


class FullScan(Fake):
    def __init__(self, count):
        super().__init__()
        self.end = self.cursor + count
        self.finished = False
        self.pending = None
        self.stop_after = None
        self.stop = threading.Event()
        self.change_pins = False

    def ledger(self, wiki):
        assert self.active
        return {"cursor": self.cursor, "pending": self.pending, "end_reached": self.finished}

    def preview(self, wiki, after, limit):
        review = super().preview(wiki, after, limit)
        if after == self.end:
            review.update(scanned=0, eligible=0, candidate_removals=0, pages=[],
                          next_after=after, end_reached=True)
        return review

    def apply(self, wiki, after, limit, sha, cache_page=None, defer_cache=False):
        expected = self.preview(wiki, after, limit)
        assert expected["review_sha256"] == sha
        if after == self.end:
            assert cache_page is None
            self.finished = True
            self.calls.append((wiki, after, sha, cache_page))
            self.deferred.append(defer_cache)
            return {"status": "complete", "review_sha256": sha, "saved": 0,
                    "removals": 0, "resume_after": after, "end_reached": True}
        result = super().apply(wiki, after, limit, sha, cache_page, defer_cache)
        if self.stop_after == len(self.calls):
            self.stop.set()
        if self.change_pins:
            self.version["core"] = "c" * 40
        return result


class TestCampaign(unittest.TestCase):
    def setUp(self):
        self.native = Fake()
        self.plan = c.prepare(self.native, "fr", 1, 3)

    def test_native_transaction_yields_at_durable_lot_boundary(self):
        with tempfile.TemporaryDirectory() as directory:
            home = Path(directory)
            journal = home / "files/wikidebates-updates"
            journal.mkdir(parents=True)
            pending = journal / "pending.json"
            adapter = object.__new__(c.Native)
            lock_path = home / "lock"
            descriptors = []
            def acquire(*args, **kwargs):
                fd = os.open(lock_path, os.O_RDWR | os.O_CREAT, 0o600)
                descriptors.append(fd)
                return fd
            adapter.lock = {"acquire_lock": acquire, "LOCK_DIR": home}
            with patch.object(c.Path, "home", return_value=home):
                with adapter.transaction():
                    pending.touch()
                    # A pending deployment never interrupts the admitted lot.
                    os.fstat(adapter.fd)
                with self.assertRaisesRegex(ValueError, "Deployment pending"):
                    with adapter.transaction():
                        self.fail("A new lot must not start")
                self.assertEqual(len(descriptors), 1)
                with self.assertRaises(OSError):
                    os.fstat(descriptors[0])
                pending.unlink()
                with adapter.transaction():
                    os.fstat(adapter.fd)

    def test_pending_race_after_lock_acquisition_releases_descriptor(self):
        with tempfile.TemporaryDirectory() as directory:
            home = Path(directory)
            journal = home / "files/wikidebates-updates"
            journal.mkdir(parents=True)
            adapter = object.__new__(c.Native)
            fd = os.open(home / "lock", os.O_RDWR | os.O_CREAT, 0o600)
            def acquire(*args, **kwargs):
                (journal / "pending.json").symlink_to(journal / "missing")
                return fd
            adapter.lock = {"acquire_lock": acquire, "LOCK_DIR": home}
            with patch.object(c.Path, "home", return_value=home):
                with self.assertRaisesRegex(ValueError, "Deployment pending"):
                    with adapter.transaction():
                        self.fail("No lot may begin after the race")
            with self.assertRaises(OSError):
                os.fstat(fd)

    def test_prepare_no_writes_and_apply_order(self):
        self.assertEqual(self.native.calls, [])
        self.assertEqual(c.execute(self.native, self.plan), 30)
        self.assertEqual([x[1] for x in self.native.calls], [27, 28, 29])

    def test_stale_second_stops_before_native_writer(self):
        self.native.stale = 28
        with self.assertRaisesRegex(ValueError, "Review changed"):
            c.execute(self.native, self.plan)
        self.assertEqual([x[1] for x in self.native.calls], [27])

    def test_native_refusal_no_retry(self):
        self.native.refuse = True
        with self.assertRaisesRegex(ValueError, "not complete"):
            c.execute(self.native, self.plan)
        self.assertEqual(len(self.native.calls), 1)
        self.assertEqual(self.native.cursor, 27)

    def test_cursor_or_release_changed(self):
        for key in ("cursor", "version"):
            native = Fake()
            if key == "cursor":
                native.cursor = 28
            else:
                native.version["core"] = "c" * 40
            with self.assertRaisesRegex(ValueError, "cursor changed"):
                c.execute(native, self.plan)
            self.assertEqual(native.calls, [])

    def test_reordered_or_wrong_wiki_refused(self):
        for mutation in ("reorder", "wiki"):
            plan = copy.deepcopy(self.plan)
            if mutation == "reorder":
                plan["reviews"].reverse()
            else:
                plan["wiki"] = "en"
            with self.assertRaises(ValueError):
                c.execute(self.native, plan)
        self.assertEqual(self.native.calls, [])

    def test_end_stops_plan(self):
        plan = c.prepare(Fake(), "en", 25, 10)
        self.assertEqual(len(plan["reviews"]), 1)
        self.assertTrue(plan["reviews"][0]["end_reached"])

    def test_native_cli_reports_for_every_operation(self):
        with tempfile.TemporaryDirectory() as directory:
            farm = Path(directory)
            (farm / "LocalSettings.php").touch()
            config = farm / "extensions/Wikidebates/maintenance/ArgumentGraphSettings.php"
            config.parent.mkdir(parents=True)
            config.touch()
            for name in ("MigrateRedundantDisplayedTitles", "PreviewRedundantDisplayedTitles"):
                args, env = c.native_cli(farm, "fr", name, ())
                self.assertIn("--conf=" + str(config), args)
                self.assertIn("--expected-wiki=frwikidebates", args)
                self.assertEqual(env["WD_GRAPH_BASE_SETTINGS"], str(farm / "LocalSettings.php"))
                self.assertEqual(env["WD_GRAPH_SERVER"], "")
            config.unlink()
            with self.assertRaises(ValueError):
                c.native_cli(farm, "fr", "MigrateRedundantDisplayedTitles", ())

    def test_auto_cache_targets_only_single_page_and_scan_bound(self):
        self.assertEqual(c.execute(self.native, self.plan, auto_cache=True), 30)
        self.assertEqual([x[3] for x in self.native.calls], [28, 29, 30])
        with self.assertRaisesRegex(ValueError, "single-page"):
            c.execute(Fake(), c.prepare(Fake(), "en", 25, 10), auto_cache=True)
        self.assertEqual(len(c.prepare(Fake(), "fr", 1, 250)["reviews"]), 250)
        with self.assertRaises(ValueError):
            c.prepare(Fake(), "fr", 2, 126)

    def test_real_child_pipeline_handoff_after_saved_only(self):
        with tempfile.TemporaryDirectory() as directory:
            farm = Path(directory)
            marker = farm / "queue-called"
            adapter = object.__new__(c.Native)
            adapter.farm = farm
            fd = os.open(farm / "lock", os.O_RDWR | os.O_CREAT, 0o600)
            try:
                adapter.fd = fd
                # First pass stops on a transient graph fence; the second
                # ordinary pass completes. No native save is repeated.
                worker_code = (
                    "from pathlib import Path\n"
                    "p=Path(" + repr(str(marker)) + ")\n"
                    "if not p.exists():\n"
                    " p.write_text('first')\n"
                    " print('CACHE_QUEUE_END wiki=fr reason=graph-deferred processed=1 acknowledged=0 discarded=0 deferred=0')\n"
                    "else:\n"
                    " p.write_text('second')\n"
                    " print('CACHE_QUEUE_END wiki=fr reason=queue-only processed=1 acknowledged=1 discarded=0 deferred=0')\n"
                )
                def start(wiki):
                    self.assertEqual(wiki, "fr")
                    return subprocess.Popen([sys.executable, "-c", worker_code], stdout=subprocess.PIPE, text=True)
                adapter.start_queue = start
                event = {"type": "result", "id": 58, "status": "saved", "new_revision": 298046}
                result = {"type": "batch-result", "status": "complete"}
                native_code = (
                    "import json,time,sys; from pathlib import Path\n"
                    "print(" + repr(json.dumps(event)) + ",flush=True)\n"
                    "p=Path(" + repr(str(marker)) + ")\n"
                    "for _ in range(100):\n"
                    " if p.exists() and p.read_text()=='second': break\n"
                    " time.sleep(.02)\n"
                    "if not p.exists() or p.read_text()!='second': sys.exit(1)\n"
                    "print(" + repr(json.dumps(result)) + ",flush=True)\n"
                )
                with patch.object(c, "QUEUE_RETRY_SECONDS", .02), patch.object(c, "native_cli", return_value=([sys.executable, "-c", native_code], {})), redirect_stdout(io.StringIO()):
                    self.assertEqual(adapter.call("fr", "MigrateRedundantDisplayedTitles", stream=True, cache_page=58), result)
                self.assertEqual(marker.read_text(), "second")
                marker.unlink()
                bad_code = "print(" + repr(json.dumps({"type": "batch-result", "status": "health-refused"})) + "); raise SystemExit(1)"
                with patch.object(c, "native_cli", return_value=([sys.executable, "-c", bad_code], {})), redirect_stdout(io.StringIO()), self.assertRaises(ValueError):
                    adapter.call("fr", "MigrateRedundantDisplayedTitles", stream=True, cache_page=58)
                self.assertFalse(marker.exists())
            finally:
                os.close(fd)

    def test_queue_retry_is_bounded_and_only_for_exact_deferred(self):
        from threading import Event
        from unittest.mock import Mock
        adapter = object.__new__(c.Native)
        native = Mock()
        native.poll.return_value = None
        worker = Mock(returncode=0)
        worker.communicate.return_value = (
            "CACHE_QUEUE_END wiki=fr reason=graph-deferred processed=1 acknowledged=0 discarded=0 deferred=0\n", None)
        adapter.start_queue = Mock(return_value=worker)
        with patch.object(c, "QUEUE_RETRY_SECONDS", 0), redirect_stdout(io.StringIO()):
            adapter.supervise_queue("fr", native, Event())
            self.assertEqual(adapter.start_queue.call_count, c.QUEUE_MAX_PASSES)
            for output, code in [("CACHE_QUEUE_ERROR wiki=fr reason=command-failed\n", 1),
                                 ("CACHE_QUEUE_END wiki=en reason=graph-deferred processed=1 acknowledged=0 discarded=0 deferred=0\n", 0),
                                 ("CACHE_QUEUE_END wiki=fr reason=queue-only processed=1 acknowledged=1 discarded=0 deferred=0\n", 0)]:
                adapter.start_queue.reset_mock()
                worker.returncode = code
                worker.communicate.return_value = (output, None)
                adapter.supervise_queue("fr", native, Event())
                self.assertEqual(adapter.start_queue.call_count, 1)
            adapter.start_queue.reset_mock()
            stop = Event()
            stop.set()
            adapter.supervise_queue("fr", native, stop)
            adapter.start_queue.assert_not_called()

    def test_wait_option_only_for_cache_handoff(self):
        adapter = object.__new__(c.Native)
        with patch.object(adapter, "call") as call:
            adapter.apply("fr", 27, 1, "a" * 64, cache_page=58)
            self.assertIn("--post-save-wait=900", call.call_args.args[2])
            adapter.apply("fr", 27, 1, "a" * 64)
            self.assertNotIn("--post-save-wait=900", call.call_args.args[2])
            adapter.apply("fr", 27, 1, "a" * 64, defer_cache=True)
            self.assertIn("--defer-cache", call.call_args.args[2])
            self.assertNotIn("--post-save-wait=900", call.call_args.args[2])
            self.assertIsNone(call.call_args.kwargs["cache_page"])
            with self.assertRaises(ValueError):
                adapter.apply("fr", 27, 1, "a" * 64, cache_page=58, defer_cache=True)

    def test_deferred_scan_never_starts_cache_worker_and_checks_ledger(self):
        native = FullScan(4)
        with redirect_stdout(io.StringIO()):
            c.run_all(native, "fr", native.stop, defer_cache=True)
        self.assertEqual(native.cursor, 31)
        self.assertTrue(native.finished)
        self.assertEqual(native.deferred, [True] * 5)
        self.assertTrue(all(call[3] is None for call in native.calls))
        native = FullScan(4)
        native.refuse = True
        with redirect_stdout(io.StringIO()), self.assertRaises(ValueError):
            c.run_all(native, "fr", native.stop, defer_cache=True)
        self.assertEqual(native.cursor, 27)
        self.assertEqual(len(native.calls), 1)

    def test_deferred_recovery_forwards_only_explicit_mode(self):
        with tempfile.TemporaryDirectory() as directory:
            farm = Path(directory)
            for name in ("LocalSettings.php", "maintenance/withFarmDeploymentLock.py",
                         "maintenance/run.php", "extensions/Wikidebates/maintenance/ArgumentGraphSettings.php"):
                path = farm / name
                path.parent.mkdir(parents=True, exist_ok=True)
                path.touch()
            args = migration.parse_args(["--wiki", "fr", "--recover", "--defer-cache"])
            command, _ = migration.build_invocation(farm, args)
            self.assertIn("--recover", command)
            self.assertIn("--defer-cache", command)
            args = migration.parse_args(["--wiki", "fr", "--recover"])
            command, _ = migration.build_invocation(farm, args)
            self.assertNotIn("--defer-cache", command)

    def test_exact_approval_private_file(self):
        with tempfile.TemporaryDirectory() as directory:
            p = Path(directory) / "manifest.json"
            raw = json.dumps(self.plan).encode()
            p.write_bytes(raw)
            p.chmod(0o600)
            sha = hashlib.sha256(raw).hexdigest()
            self.assertEqual(c.read_approved(p, sha), self.plan)
            with self.assertRaises(ValueError):
                c.read_approved(p, "0" * 64)
            p.chmod(0o644)
            with self.assertRaises(ValueError):
                c.read_approved(p, sha)
            p.chmod(0o600)
            symlink = Path(directory) / "symlink"
            symlink.symlink_to(p)
            with self.assertRaises(OSError):
                c.read_approved(symlink, sha)

    def test_autonomous_crosses_250_and_finishes_without_replay(self):
        for count in (0, 250, 251):
            native = FullScan(count)
            with redirect_stdout(io.StringIO()) as output:
                c.run_all(native, "fr", native.stop)
                c.run_all(native, "fr", native.stop)  # completed ledger: no edits
            events = [json.loads(line) for line in output.getvalue().splitlines()]
            campaigns = [e for e in events if e["type"] == "campaign-complete"]
            self.assertEqual(sum(e["scanned"] for e in campaigns), count)
            self.assertTrue(all(e["scanned"] <= 250 for e in campaigns))
            self.assertEqual(len(native.calls), count + 1)  # includes exact empty end proof
            self.assertEqual(native.cursor, 27 + count)
            self.assertTrue(native.finished)
            self.assertEqual(events[-1]["type"], "scan-complete")

    def test_autonomous_stop_between_lots_and_resume(self):
        native = FullScan(4)
        native.stop_after = 2
        with redirect_stdout(io.StringIO()) as output:
            c.run_all(native, "fr", native.stop)
        self.assertEqual(native.cursor, 29)
        self.assertIn('"type": "scan-stopped"', output.getvalue())
        native.stop.clear()
        with redirect_stdout(io.StringIO()):
            c.run_all(native, "fr", native.stop)
        self.assertEqual([x[1] for x in native.calls], [27, 28, 29, 30, 31])

    def test_autonomous_refusal_pending_or_pin_change_stop(self):
        for fault, expected_calls in (("refuse", 1), ("pending", 0), ("change_pins", 1)):
            native = FullScan(5)
            setattr(native, fault, True)
            with redirect_stdout(io.StringIO()), self.assertRaises(ValueError):
                c.run_all(native, "fr", native.stop)
            self.assertEqual(len(native.calls), expected_calls)

    def test_autonomous_cli_explicit_authorization(self):
        args = ["--run-all", "fr", "--pilot-verified", "--auto-cache"]
        with patch.object(c, "Native"), patch.object(c, "run_all") as run, patch.object(c.signal, "signal"), redirect_stdout(io.StringIO()):
            with patch.object(sys, "argv", ["cmd", *args]):
                self.assertEqual(c.main(), 1)
                run.assert_not_called()
            with patch.object(sys, "argv", ["cmd", *args, "--approve-policy", c.AUTO_POLICY]):
                self.assertEqual(c.main(), 0)
                run.assert_called_once()
            run.reset_mock()
            with patch.object(sys, "argv", ["cmd", "--run-all", "fr", "--pilot-verified",
                                           "--defer-cache", "--approve-policy", c.AUTO_POLICY]):
                self.assertEqual(c.main(), 0)
                self.assertTrue(run.call_args.kwargs["defer_cache"])


if __name__ == "__main__":
    unittest.main()
