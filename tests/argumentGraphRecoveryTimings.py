#!/usr/bin/env python3
"""Synthetic private-receipt coverage for the read-only timing observer."""
import json
from pathlib import Path
import runpy
import tempfile
import unittest

M = runpy.run_path(str(Path(__file__).resolve().parents[1] / "maintenance/ObserveArgumentGraphRecovery.py"))


def write(path, value):
	path.write_text(json.dumps(value), encoding="utf-8")
	path.chmod(0o600)


class RecoveryTimingsTest(unittest.TestCase):
	def test_completed_receipts_and_rejections(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			for i in range(3):
				folder = root / ("20261209T12000" + str(i) + "Z-abcdef")
				folder.mkdir(mode=0o700)
				summary = {"mode": "maintain-reviewed", "status": "complete",
					"wikis": {lang: {"reviewed_maintenance_checkpoint_status": "checkpoint-written"}
						for lang in ("fr", "en")}}
				if i == 2:
					summary["handoff"] = "completed"
				write(folder / "summary.json", summary)
				for lang in ("fr", "en"):
					event = {"event": "maintained", "status": "processed" if i else "idle",
						"pending_count_before_observed": i, "pending_count_after_observed": 0,
						"elapsed_ms": 30 + i, "acknowledged": i, "processed_sources": i,
						"renewal_queued": 0, "renewal_identical": 0,
						"reviewed_maintenance_checkpoint": {"status": "checkpoint-written",
							"checkpoint_written": True, "assessment_ms": 8}}
					path = folder / (lang + "-maintain-reviewed.jsonl")
					path.write_text(json.dumps({"event": "maintenance-repair", "repair_elapsed_ms": 10}) + "\n" +
						json.dumps(event) + "\n", encoding="utf-8")
					path.chmod(0o600)
			before = {p: p.read_bytes() for p in root.glob("*/*")}
			samples, examined, excluded = M["observations"](root)
			self.assertEqual((examined, excluded), (3, 1))
			for lang in ("fr", "en"):
				groups = M["aggregate"](samples[lang])
				self.assertEqual(groups["initially_dirty"]["samples"], 1)
				self.assertEqual(groups["initially_dirty"]["maintenance_ms"]["median"], 31)
				self.assertEqual(groups["initially_clean"]["samples"], 1)
			self.assertEqual(before, {p: p.read_bytes() for p in root.glob("*/*")})
			path = root / "20261209T120001Z-abcdef/fr-maintain-reviewed.jsonl"
			path.chmod(0o644)
			self.assertEqual(M["observations"](root)[2], 2)


if __name__ == "__main__":
	unittest.main()
