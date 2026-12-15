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

	def test_details_preserve_blocked_terminal_event_and_successful_peer(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			folder = root / "20261209T120000Z-abcdef"
			folder.mkdir(mode=0o700)
			write(folder / "summary.json", {"mode": "maintain-reviewed", "status": "blocked",
				"maintenance_order": ["fr", "en"], "preflight_mode": "parallel", "preflight_wall_ms": 180,
				"phase_elapsed_ms": {"fr-maintain-reviewed": 940, "en-maintain-reviewed": 300},
				"wikis": {"fr": {"status": "stopped"}, "en": {
					"reviewed_maintenance_checkpoint_status": "checkpoint-written"}}})
			for lang in ("fr", "en"):
				blocked = lang == "fr"
				event = {"event": "maintained", "status": "blocked" if blocked else "idle",
					"pending_count_before_observed": 1 if blocked else 0, "pending_count_after_observed": 0,
					"elapsed_ms": 500 if blocked else 30, "private_title": "NEVER-EXPOSE",
					"reviewed_maintenance_checkpoint": {
						"status": "blocked" if blocked else "checkpoint-written",
						"reason": "coverage-or-expiry" if blocked else None, "checkpoint_written": not blocked,
						"assessment_ms": 200, "assessment_phases_ms": {"expiry": 1, "terminal": 90}},
					"dependency_observation": {"scope_refused": 1 if blocked else 0,
						"scope_last_reason": "NEVER-EXPOSE", "planner_fallback": 2 if blocked else 0}}
				write(folder / (lang + "-maintain-reviewed.jsonl"), event)
			before = {p: p.read_bytes() for p in root.glob("*/*")}
			report = M["diagnostic_observations"](root)
			self.assertEqual(report["summary_states"]["blocked"], 1)
			self.assertEqual(report["maintenance_order"]["fr-first"], 1)
			self.assertEqual(report["preflight_wall_ms"]["parallel"]["distribution"]["median"], 180)
			fr, en = report["wikis"]["fr"], report["wikis"]["en"]
			self.assertEqual(fr["states"]["blocked"], 1)
			self.assertEqual(en["states"]["checkpoint-written"], 1)
			self.assertEqual(fr["blocked_reasons"]["coverage-or-expiry"], 1)
			self.assertEqual(fr["scope_last_reasons"]["other"], 1)
			group = fr["groups"]["blocked-dirty"]
			self.assertEqual(group["metrics"]["slot_ms"]["distribution"]["median"], 940)
			self.assertEqual(group["metrics"]["terminal_ms"]["samples"], 1)
			self.assertEqual(group["metrics"]["boundary_ms"]["samples"], 0)
			self.assertEqual(group["counts"]["planner_fallback"], {"samples": 1, "total": 2})
			self.assertNotIn("NEVER-EXPOSE", json.dumps(report))
			self.assertEqual(before, {p: p.read_bytes() for p in root.glob("*/*")})
			self.assertEqual(M["observations"](root)[2], 1)

	def test_native_refusal_codes_and_coverage_subcauses(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			for i, scope_reason in enumerate(("scope-evidence-model-changed", "superseded-index-seal",
					"journal-budget", "sealed-index-unavailable", "NEVER-EXPOSE")):
				folder = root / ("20261209T12000" + str(i) + "Z-abcdef")
				folder.mkdir(mode=0o700)
				write(folder / "summary.json", {"mode": "maintain-reviewed", "status": "blocked"})
				seal = {"status": "blocked", "reason": "coverage-or-expiry", "checkpoint_written": False}
				if i == 0:
					seal.update({"expiry": {"expired": 2}, "structural_gaps": {
						"source_gap": 123456789, "obsolete_state": None, "orphan_edge": None},
						"unresolved_sample_count": 1, "terminal_coverage": {"status": "edge-budget",
							"private_id": 123456789}})
				elif i == 1:
					seal.update({"expiry": {"expired": 0}, "structural_gaps": {"source_gap": None},
						"unresolved_sample_count": 0, "terminal_coverage": {"status": "observations-match"}})
				elif i == 2:
					seal["reason"] = "superseded-epoch"
				write(folder / "fr-maintain-reviewed.jsonl", {"event": "maintained", "status": "blocked",
					"pending_count_before_observed": 1, "pending_count_after_observed": 0,
					"reviewed_maintenance_checkpoint": seal,
					"dependency_observation": {"scope_refused": 1, "scope_last_reason": scope_reason}})
			report = M["diagnostic_observations"](root)
			fr = report["wikis"]["fr"]
			for reason in ("scope-evidence-model-changed", "superseded-index-seal", "journal-budget",
					"sealed-index-unavailable", "other"):
				self.assertEqual(fr["scope_last_reasons"][reason], 1)
			self.assertEqual(fr["blocked_reasons"]["coverage-or-expiry"], 4)
			details = fr["coverage_or_expiry"]
			self.assertEqual(details["samples"], 4)
			for key in ("expired", "source-gap", "unresolved-edges", "terminal-coverage"):
				self.assertEqual(details["checks"][key], {"failed": 1, "clear": 1, "unknown": 2})
			self.assertEqual(details["checks"]["orphan-edge"], {"failed": 0, "clear": 1, "unknown": 3})
			self.assertEqual(details["terminal_status"]["edge-budget"], 1)
			self.assertEqual(details["terminal_status"]["unknown"], 2)
			self.assertNotIn("123456789", json.dumps(report))
			self.assertNotIn("NEVER-EXPOSE", json.dumps(report))

	def test_details_distinguish_incomplete_missing_and_unreadable(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			for i in range(3):
				folder = root / ("20261209T12000" + str(i) + "Z-abcdef")
				folder.mkdir(mode=0o700)
				if i != 2:
					write(folder / "summary.json", {"mode": "maintain-reviewed", "status": "stopped"})
			folder = root / "20261209T120000Z-abcdef"
			write(folder / "fr-maintain-reviewed.jsonl", {"event": "maintenance-repair"})
			peer = folder / "en-maintain-reviewed.jsonl"
			peer.symlink_to(folder / "summary.json")
			folder = root / "20261209T120001Z-abcdef"
			write(folder / "fr-maintain-reviewed.jsonl", {"event": "maintained", "revocation_only": True,
				"reviewed_maintenance_checkpoint": {"status": "revoked"}})
			report = M["diagnostic_observations"](root)
			self.assertEqual(report["examined"], 3)
			self.assertEqual(report["summary_states"]["unreadable"], 1)
			self.assertEqual(report["wikis"]["fr"]["states"]["incomplete"], 1)
			self.assertEqual(report["wikis"]["fr"]["states"]["revocation"], 1)
			self.assertEqual(report["wikis"]["en"]["states"]["missing"], 1)
			self.assertEqual(report["wikis"]["en"]["states"]["unreadable"], 1)
			self.assertEqual(report["preflight_mode"]["unknown"], 2)

	def test_details_refuse_duplicate_fields_and_oversized_inventory(self):
		with tempfile.TemporaryDirectory() as directory:
			root = Path(directory)
			folder = root / "20261209T120000Z-abcdef"
			folder.mkdir(mode=0o700)
			path = folder / "summary.json"
			path.write_text('{"mode":"maintain-reviewed","status":"complete","status":"stopped"}')
			path.chmod(0o600)
			self.assertEqual(M["diagnostic_observations"](root)["summary_states"]["unreadable"], 1)
			for i in range(256):
				(root / str(i)).touch()
			with self.assertRaisesRegex(ValueError, "inventory bound"):
				M["diagnostic_observations"](root)


if __name__ == "__main__":
	unittest.main()
