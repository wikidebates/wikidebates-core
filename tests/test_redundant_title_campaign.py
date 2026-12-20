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
import sys
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "maintenance"))
import runRedundantTitleCampaign as c


class Fake:
    def __init__(self):
        self.cursor = 27
        self.version = {"farm": "a" * 40, "core": "b" * 40}
        self.calls = []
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

    def apply(self, wiki, after, limit, sha, cache_page=None):
        assert self.active and after == self.cursor
        self.calls.append((wiki, after, sha, cache_page))
        if self.refuse:
            return {"status": "health-refused"}
        self.cursor = after + 1
        return {"status": "complete", "review_sha256": sha,
                "saved": 1, "removals": 1, "resume_after": self.cursor,
                "end_reached": limit > 1}


class TestCampaign(unittest.TestCase):
    def setUp(self):
        self.native = Fake()
        self.plan = c.prepare(self.native, "fr", 1, 3)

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
                worker_code = "from pathlib import Path; Path(" + repr(str(marker)) + ").touch()"
                def start(wiki):
                    self.assertEqual(wiki, "fr")
                    return subprocess.Popen([sys.executable, "-c", worker_code])
                adapter.start_queue = start
                event = {"type": "result", "id": 58, "status": "saved", "new_revision": 298046}
                result = {"type": "batch-result", "status": "complete"}
                native_code = (
                    "import json,time,sys; from pathlib import Path\n"
                    "print(" + repr(json.dumps(event)) + ",flush=True)\n"
                    "p=Path(" + repr(str(marker)) + ")\n"
                    "for _ in range(100):\n"
                    " if p.exists(): break\n"
                    " time.sleep(.02)\n"
                    "if not p.exists(): sys.exit(1)\n"
                    "print(" + repr(json.dumps(result)) + ",flush=True)\n"
                )
                with patch.object(c, "native_cli", return_value=([sys.executable, "-c", native_code], {})), redirect_stdout(io.StringIO()):
                    self.assertEqual(adapter.call("fr", "MigrateRedundantDisplayedTitles", stream=True, cache_page=58), result)
                self.assertTrue(marker.exists())
                marker.unlink()
                bad_code = "print(" + repr(json.dumps({"type": "batch-result", "status": "health-refused"})) + "); raise SystemExit(1)"
                with patch.object(c, "native_cli", return_value=([sys.executable, "-c", bad_code], {})), redirect_stdout(io.StringIO()), self.assertRaises(ValueError):
                    adapter.call("fr", "MigrateRedundantDisplayedTitles", stream=True, cache_page=58)
                self.assertFalse(marker.exists())
            finally:
                os.close(fd)

    def test_wait_option_only_for_cache_handoff(self):
        adapter = object.__new__(c.Native)
        with patch.object(adapter, "call") as call:
            adapter.apply("fr", 27, 1, "a" * 64, cache_page=58)
            self.assertIn("--post-save-wait=900", call.call_args.args[2])
            adapter.apply("fr", 27, 1, "a" * 64)
            self.assertNotIn("--post-save-wait=900", call.call_args.args[2])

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


if __name__ == "__main__":
    unittest.main()
