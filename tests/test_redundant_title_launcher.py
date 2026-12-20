"""Pure launcher checks: no wiki or host access."""
import contextlib
import io
from pathlib import Path
import tempfile
import sys
import unittest

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / "maintenance"))
import runRedundantTitleMigration as m


class TestLauncher(unittest.TestCase):
    def setUp(self):
        self.temp = tempfile.TemporaryDirectory()
        self.addCleanup(self.temp.cleanup)
        self.farm = Path(self.temp.name)
        for name in ("LocalSettings.php", "maintenance/run.php",
                     "maintenance/withFarmDeploymentLock.py",
                     "extensions/Wikidebates/maintenance/ArgumentGraphSettings.php"):
            path = self.farm / name
            path.parent.mkdir(parents=True, exist_ok=True)
            path.touch()

    def test_exact_pilot_and_config(self):
        sha = "a" * 64
        args = m.parse_args(["--wiki=fr", "--after=27", "--limit=1", "--apply=" + sha])
        command, env = m.build_invocation(self.farm, args)
        self.assertIn("--conf=" + str(self.farm / "extensions/Wikidebates/maintenance/ArgumentGraphSettings.php"), command)
        self.assertIn("--expected-wiki=frwikidebates", command)
        self.assertIn("--apply=" + sha, command)
        self.assertIn("--after=27", command)
        self.assertIn("--shared", command)
        self.assertEqual(env["WD_GRAPH_BASE_SETTINGS"], str(self.farm / "LocalSettings.php"))
        self.assertEqual(env["WD_GRAPH_SERVER"], "")
        self.assertEqual(env["MW_INSTALL_PATH"], str(self.farm))

    def test_modes_all_use_same_config(self):
        for mode in ([], ["--diagnose"], ["--recover"], ["--restart-scan"]):
            command, env = m.build_invocation(self.farm, m.parse_args(["--wiki=en", *mode]))
            self.assertIn("--expected-wiki=enwikidebates", command)
            self.assertTrue(any(x.startswith("--conf=") for x in command))
            self.assertNotIn("--apply", command)
            self.assertTrue(all(x in command for x in mode))

    def test_refuse_override_or_invalid_scope(self):
        for args in (["--wiki=de"], ["--wiki=fr", "--conf=untrusted"],
                     ["--wiki=fr", "--diagnose", "--apply=" + "a" * 64],
                     ["--wiki=fr", "--limit=26"], ["--wiki=fr", "--apply=no"],
                     ["--wiki=fr", "--after=-1"]):
            with contextlib.redirect_stderr(io.StringIO()), self.assertRaises(SystemExit):
                m.parse_args(args)

    def test_missing_wrapper_refused(self):
        (self.farm / "extensions/Wikidebates/maintenance/ArgumentGraphSettings.php").unlink()
        with self.assertRaises(ValueError):
            m.build_invocation(self.farm, m.parse_args(["--wiki=fr", "--diagnose"]))


if __name__ == "__main__":
    unittest.main()
