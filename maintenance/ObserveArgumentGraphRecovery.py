#!/usr/bin/env python3
"""Summarize bounded private maintenance receipts; no SQL or file writes."""
import argparse
from contextlib import contextmanager
import datetime
import json
import math
import os
from pathlib import Path
import re
import stat
import statistics

STAMP = re.compile(r"[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}\Z")
LANGUAGES = ("fr", "en")


def private_directory(path):
	info = path.lstat()
	if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) != 0o700:
		raise ValueError("Expected a private directory")


def read_file(path, limit=4 * 1024 * 1024, *, parent=None):
	fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK | os.O_CLOEXEC, dir_fd=parent)
	with os.fdopen(fd, "rb") as file:
		info = os.fstat(file.fileno())
		if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_nlink != 1 or \
			stat.S_IMODE(info.st_mode) != 0o600 or not 0 < info.st_size <= limit:
			raise ValueError("Expected a bounded private receipt")
		data = file.read(limit + 1)
		if len(data) != info.st_size or len(data) > limit or (
			file_identity(info) != file_identity(os.fstat(file.fileno())) or
			file_identity(info) != file_identity(os.stat(path, dir_fd=parent, follow_symlinks=False))):
			raise ValueError("Receipt changed during reading")
		return data


def file_identity(info):
	# atime may change during an observation.
	return (info.st_dev, info.st_ino, info.st_mode, info.st_uid, info.st_gid,
		info.st_nlink, info.st_size, info.st_mtime_ns, info.st_ctime_ns)


@contextmanager
def opened_private_directory(path, parent=None):
	fd = os.open(path, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW | os.O_CLOEXEC, dir_fd=parent)
	try:
		info = os.fstat(fd)
		if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) != 0o700:
			raise ValueError("Expected a private directory")
		yield fd
	finally:
		os.close(fd)


def metric(value):
	if type(value) not in (int, float) or not 0 <= value <= 86400000 or not math.isfinite(value):
		raise ValueError("Invalid metric")
	return value


def counts(value):
	if type(value) is not int or not 0 <= value <= 10000000:
		raise ValueError("Invalid count")
	return value


def observations(root):
	private_directory(root)
	folders = sorted((p for p in root.iterdir() if STAMP.fullmatch(p.name)), reverse=True)[:48]
	samples = {lang: [] for lang in LANGUAGES}
	excluded = 0
	for folder in folders:
		try:
			private_directory(folder)
			started = datetime.datetime.strptime(folder.name[:16], "%Y%m%dT%H%M%SZ").replace(tzinfo=datetime.timezone.utc)
			summary_path = folder / "summary.json"
			summary = json.loads(read_file(summary_path, 65536))
			if summary.get("mode") != "maintain-reviewed" or summary.get("status") != "complete" or \
				any(key.startswith("handoff") for key in summary) or set(summary.get("wikis", {})) != set(LANGUAGES):
				raise ValueError("Not a completed non-handoff pass")
			pair = {}
			for lang in LANGUAGES:
				if summary["wikis"][lang].get("reviewed_maintenance_checkpoint_status") != "checkpoint-written":
					raise ValueError("No current publication")
				rows = [json.loads(line) for line in read_file(folder / (lang + "-maintain-reviewed.jsonl")).splitlines()]
				events = [row for row in rows if row.get("event") == "maintained"]
				if len(events) != 1:
					raise ValueError("Expected one maintenance result")
				event = events[0]
				seal = event["reviewed_maintenance_checkpoint"]
				if event.get("revocation_only") is True or event.get("status") not in ("idle", "processed") or \
					event.get("pending_count_after_observed") != 0 or seal.get("status") != "checkpoint-written" or \
					seal.get("checkpoint_written") is not True:
					raise ValueError("Not a successful clean pass")
				before = counts(event["pending_count_before_observed"])
				repairs = [metric(row["repair_elapsed_ms"]) for row in rows if row.get("event") == "maintenance-repair"]
				pair[lang] = {
					"initial_pending": before, "maintenance_ms": metric(event["elapsed_ms"]),
					"assessment_ms": metric(seal["assessment_ms"]),
					"repair_ms": metric(sum(repairs)),
					"acknowledged": counts(event["acknowledged"]),
					"processed_sources": counts(event["processed_sources"]),
					"renewal_queued": counts(event["renewal_queued"]),
					"renewal_identical": counts(event.get("renewal_identical", 0)),
					"started": int(started.timestamp()),
				}
			for lang in LANGUAGES:
				samples[lang].append(pair[lang])
		except (OSError, ValueError, TypeError, KeyError, AttributeError):
			excluded += 1
	return samples, len(folders), excluded


def distribution(values):
	return None if not values else {
		"min": round(min(values), 3), "median": round(statistics.median(values), 3),
		"max": round(max(values), 3),
	}


def aggregate(samples):
	groups = {}
	for label, rows in (
		("initially_dirty", [row for row in samples if row["initial_pending"] > 0]),
		("initially_clean", [row for row in samples if row["initial_pending"] == 0]),
	):
		groups[label] = {"samples": len(rows)}
		for name in ("maintenance_ms", "assessment_ms", "repair_ms", "initial_pending",
			"acknowledged", "processed_sources", "renewal_queued", "renewal_identical"):
			groups[label][name] = distribution([row[name] for row in rows])
	return groups


# Diagnostic output is intentionally allowlisted. Never expose raw reason,
# title, error, token, review digest, file content, or path.
BLOCK_REASONS = (
	"maintenance-not-clean", "superseded-epoch", "pending", "global-pending",
	"empty-inventory", "coverage-or-expiry", "unsupported-database",
	"unsupported-isolation", "expired-during-assessment",
	"foreign-or-inconsistent-checkpoint", "superseded-after-publication",
)
# Exact fixed codes from NavigationImpact, ScopedEvidence, RepairScope,
# RepairBatch and Candidate. Unknown/forwarded dynamic codes stay 'other'.
SCOPE_REASONS = (
	"ambiguous-source", "changed-observation", "changed-projection", "dependency-changed", "edge-budget",
	"empty", "expired-or-impacted-subject", "expired-or-unsafe-parser-output", "expired-preparation",
	"fixture-only", "fresh-cli-reference-required", "fresh-preparation-required",
	"fresh-publication-required", "fresh-published-campaign-required",
	"fresh-subject-observation-required", "full-audit-required", "global-change", "graph-unavailable",
	"index-scope-mismatch", "index-unavailable", "invalid-change", "invalid-dependencies",
	"invalid-observation-context", "invalid-old-edge", "invalid-projection", "invalid-scope-payload",
	"invalid-source-title", "invalid-target-observation", "invalid-title", "invalid-transition",
	"journal-budget", "missing", "missing-source", "no-current-baseline", "no-current-parser-output",
	"no-dirty-scope", "node-budget", "nonlocal-change", "not-current-wikitext", "not-installed",
	"not-public", "old-edges-unavailable", "outside-main", "parser-limit", "projection-error",
	"projection-unavailable", "publication-table-unavailable", "redirect", "redirect-source",
	"reviewed-publication-required", "reviewed-publication-unavailable", "row-budget",
	"scope-evidence-baseline-terminal-mismatch", "scope-evidence-dependency-changed",
	"scope-evidence-edge-budget", "scope-evidence-excluded-source-changed", "scope-evidence-invalid-trace",
	"scope-evidence-literal-or-resolution-mismatch", "scope-evidence-literal-source",
	"scope-evidence-model-changed", "scope-evidence-models", "scope-evidence-name-budget",
	"scope-evidence-proposed-terminal-mismatch", "scope-evidence-redirect-source-content",
	"scope-evidence-redirect-source-not-public", "scope-evidence-redirect-source-title",
	"scope-evidence-source-budget", "scope-evidence-source-changed", "scope-evidence-source-trace",
	"scope-evidence-storage-mismatch", "scope-evidence-superseded", "scope-evidence-target-changed",
	"scope-evidence-target-trace", "scope-evidence-trace-input-mismatch",
	"scope-evidence-unsupported-resolution", "scope-evidence-unsupported-source",
	"sealed-index-unavailable", "sealed-scope-unavailable", "source-budget", "source-changed-or-redirect",
	"state-budget", "superseded-index-seal", "superseded-observation", "superseded-or-unavailable-subject",
	"superseded-preparation", "target-unavailable", "template-evidence-",
	"template-evidence-source-conflict", "transition-budget", "unavailable-source",
	"uncovered-dirty-identity", "unsupported-language", "unsupported-source", "unverified",
	"unverified-no-call",
)
COVERAGE_CHECKS = ("expired", "source-gap", "obsolete-state", "orphan-edge",
	"unresolved-edges", "terminal-coverage")
TERMINAL_STATUSES = ("observations-match", "discrepancies", "state-budget", "edge-budget")
DEPENDENCY_COUNTS = ("scope_prepared", "scope_published", "scope_refused",
	"scope_guard_refusals", "planner_indexed", "planner_fallback", "planner_guard_refusals")
METRICS = ("slot_ms", "maintenance_ms", "repair_ms", "assessment_ms",
	"expiry_ms", "structural_ms", "unresolved_ms", "terminal_ms", "boundary_ms",
	"scope_preparation_ms", "indexed_repair_ms", "fallback_repair_ms", "seal_audit_elapsed_ms")


def strict_json(data):
	def object_pairs(pairs):
		result = {}
		for key, value in pairs:
			if key in result:
				raise ValueError("Duplicate receipt field")
			result[key] = value
		return result
	def constant(_):
		raise ValueError("Nonfinite receipt field")
	result = json.loads(data, object_pairs_hook=object_pairs, parse_constant=constant)
	if type(result) is not dict:
		raise ValueError("Expected receipt object")
	return result


def optional_metric(row, key):
	try:
		return metric(row[key])
	except (ValueError, KeyError, TypeError):
		return None


def optional_count(row, key):
	try:
		return counts(row[key])
	except (ValueError, KeyError, TypeError):
		return None


def coverage_checks(seal):
	"""Only presence/count predicates, never source IDs or raw observations.

	Several checks may fail in one assessment. Missing/malformed evidence
	is unknown, not zero. Do not assign a cause to an unrelated refusal.
	"""
	if seal.get("status") != "blocked" or seal.get("reason") != "coverage-or-expiry":
		return {}, None
	result = {}
	expired = optional_count(seal.get("expiry"), "expired")
	unresolved = optional_count(seal, "unresolved_sample_count")
	result["expired"] = None if expired is None else expired > 0
	result["unresolved-edges"] = None if unresolved is None else unresolved > 0
	structural = seal.get("structural_gaps")
	for key in ("source_gap", "obsolete_state", "orphan_edge"):
		value = structural.get(key) if type(structural) is dict and key in structural else False
		result[key.replace("_", "-")] = (False if value is None else True
			if type(value) is int and value > 0 else None)
	terminal = seal.get("terminal_coverage")
	status = terminal.get("status") if type(terminal) is dict else None
	status = status if status in TERMINAL_STATUSES else "unknown"
	result["terminal-coverage"] = None if status == "unknown" else status != "observations-match"
	return result, status


def details_for_wiki(fd, summary, lang):
	"""Use the terminal native event even if the child subsequently exited.

	A refused checkpoint emits 'maintained' and then exits nonzero. The
	companion records that subprocess as stopped; dropping its JSONL would
	hide the native explanation. Neither state proves HTTP availability.
	"""
	try:
		raw = read_file(lang + "-maintain-reviewed.jsonl", parent=fd)
		rows = [strict_json(line) for line in raw.splitlines()]
	except FileNotFoundError:
		return {"state": "missing"}
	except (OSError, ValueError, RecursionError):
		return {"state": "unreadable"}
	events = [row for row in rows if row.get("event") == "maintained"]
	if not events:
		return {"state": "incomplete"}
	if len(events) != 1 or any(any(key.startswith("handoff") for key in row) for row in rows):
		return {"state": "unreadable"}
	event = events[0]
	seal = event.get("reviewed_maintenance_checkpoint")
	if type(seal) is not dict:
		return {"state": "unreadable"}
	if event.get("revocation_only") is True or seal.get("status") in ("absent", "revoked"):
		return {"state": "revocation"}
	if "handoff" in seal:
		return {"state": "other"}
	state = seal.get("status")
	if state == "checkpoint-written":
		if (event.get("status") not in ("idle", "processed") or
			event.get("pending_count_after_observed") != 0 or seal.get("checkpoint_written") is not True):
			return {"state": "unreadable"}
	elif state != "blocked":
		return {"state": "unreadable"}
	phase = summary.get("phase_elapsed_ms")
	assessment = seal.get("assessment_phases_ms")
	dependency = event.get("dependency_observation")
	metrics = {
		"slot_ms": optional_metric(phase, lang + "-maintain-reviewed"),
		"maintenance_ms": optional_metric(event, "elapsed_ms"),
		"assessment_ms": optional_metric(seal, "assessment_ms"),
		"boundary_ms": optional_metric(seal, "boundary_ms"),
	}
	repairs = [optional_metric(row, "repair_elapsed_ms") for row in rows if row.get("event") == "maintenance-repair"]
	if all(value is not None for value in repairs):
		metrics["repair_ms"] = optional_metric({"value": sum(repairs)}, "value")
	for name in ("expiry", "structural", "unresolved", "terminal"):
		metrics[name + "_ms"] = optional_metric(assessment, name)
	for name in ("scope_preparation_ms", "indexed_repair_ms", "fallback_repair_ms", "seal_audit_elapsed_ms"):
		metrics[name] = optional_metric(dependency, name)
	reason = seal.get("reason")
	coverage, terminal_status = coverage_checks(seal)
	scope_reason = dependency.get("scope_last_reason") if type(dependency) is dict else None
	return {"state": state, "initial_pending": optional_count(event, "pending_count_before_observed"),
		"final_pending": optional_count(event, "pending_count_after_observed"),
		"reason": (reason if reason in BLOCK_REASONS else "other") if state == "blocked" else None,
		"coverage_checks": coverage, "terminal_status": terminal_status,
		"scope_reason": scope_reason if scope_reason in SCOPE_REASONS else
			"other" if scope_reason is not None else None,
		"metrics": metrics,
		"counts": {name: optional_count(dependency, name) for name in DEPENDENCY_COUNTS}}


def histogram(values, choices):
	return {choice: values.count(choice) for choice in choices}


def measured(values):
	present = [value for value in values if value is not None]
	return {"samples": len(present), "distribution": distribution(present)}


def summarize_details(rows):
	states = ("checkpoint-written", "blocked", "revocation", "missing", "incomplete", "unreadable", "other")
	result = {"states": histogram([row["state"] for row in rows], states), "groups": {}}
	for state in ("checkpoint-written", "blocked"):
		for initial in ("dirty", "clean", "unknown"):
			group = [row for row in rows if row["state"] == state and
				("unknown" if row["initial_pending"] is None else "dirty" if row["initial_pending"] else "clean") == initial]
			result["groups"][state + "-" + initial] = {
				"samples": len(group),
				"pending_after": measured([row["final_pending"] for row in group]),
				"metrics": {name: measured([row["metrics"].get(name) for row in group]) for name in METRICS},
				"counts": {name: {"samples": sum(row["counts"][name] is not None for row in group),
					"total": sum(row["counts"][name] for row in group if row["counts"][name] is not None)}
					for name in DEPENDENCY_COUNTS},
			}
	result["blocked_reasons"] = histogram([row.get("reason") for row in rows], BLOCK_REASONS + ("other",))
	result["scope_last_reasons"] = histogram([row.get("scope_reason") for row in rows], SCOPE_REASONS + ("other",))
	coverage = [row for row in rows if row.get("reason") == "coverage-or-expiry"]
	result["coverage_or_expiry"] = {"samples": len(coverage),
		"checks": {name: {
			"failed": sum(row["coverage_checks"].get(name) is True for row in coverage),
			"clear": sum(row["coverage_checks"].get(name) is False for row in coverage),
			"unknown": sum(row["coverage_checks"].get(name) is None for row in coverage),
		} for name in COVERAGE_CHECKS},
		"terminal_status": histogram([row.get("terminal_status") for row in coverage],
			TERMINAL_STATUSES + ("unknown",))}
	return result


def diagnostic_observations(root):
	"""Bounded aggregate only; legacy receipt format has no exact Git pins."""
	rows = {lang: [] for lang in LANGUAGES}
	states, orders, modes = [], [], []
	wall = {"parallel": [], "sequential": []}
	with opened_private_directory(root) as directory:
		# Normal retention is 48 folders and 48 archives. Refuse an
		# unexpectedly large inventory instead of scanning without a cap.
		names = []
		with os.scandir(directory) as entries:
			for i, entry in enumerate(entries):
				if i >= 256:
					raise ValueError("Receipt directory exceeds inventory bound")
				if STAMP.fullmatch(entry.name):
					names.append(entry.name)
		for name in sorted(names, reverse=True)[:48]:
			try:
				with opened_private_directory(name, directory) as fd:
					summary = strict_json(read_file("summary.json", 65536, parent=fd))
					if summary.get("mode") != "maintain-reviewed" or any(key.startswith("handoff") for key in summary):
						states.append("other")
						continue
					state = summary.get("status")
					if state not in ("complete", "blocked", "stopped"):
						raise ValueError("Unexpected summary status")
					pair = {lang: details_for_wiki(fd, summary, lang) for lang in LANGUAGES}
					states.append(state)
					order = summary.get("maintenance_order")
					orders.append("fr-first" if order == ["fr", "en"] else
						"en-first" if order == ["en", "fr"] else "unknown")
					mode = summary.get("preflight_mode")
					mode = mode if mode in ("parallel", "sequential") else "unknown"
					modes.append(mode)
					if mode in wall:
						wall[mode].append(optional_metric(summary, "preflight_wall_ms"))
					for lang in LANGUAGES:
						rows[lang].append(pair[lang])
			except (OSError, ValueError, TypeError, RecursionError):
				states.append("unreadable")
	return {"type": "wd-graph-maintenance-diagnostics-v1", "examined": len(states),
		"summary_states": histogram(states, ("complete", "blocked", "stopped", "unreadable", "other")),
		"maintenance_order": histogram(orders, ("fr-first", "en-first", "unknown")),
		"preflight_mode": histogram(modes, ("parallel", "sequential", "unknown")),
		"preflight_wall_ms": {mode: measured(values) for mode, values in wall.items()},
		"wikis": {lang: summarize_details(rows[lang]) for lang in LANGUAGES},
		"limitations": "Historical private receipts; exact release pins and invocation origin not attested; "
			"not commit-to-first-view latency, live readiness or authorization"}


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument("--directory", type=Path, required=True, help="Existing private maintenance-runs directory")
	parser.add_argument("--details", action="store_true", help="Include blocked and incomplete passes, bounded scalar diagnostics")
	args = parser.parse_args()
	if args.details:
		print(json.dumps(diagnostic_observations(args.directory), separators=(",", ":"), allow_nan=False))
		return
	samples, examined, excluded = observations(args.directory)
	print(json.dumps({
		"type": "wd-graph-maintenance-timings", "examined": examined, "excluded": excluded,
		"wikis": {lang: aggregate(samples[lang]) for lang in LANGUAGES},
		"limitations": "Completed paired reports; invocation origin not attested; excludes queue waiting, bootstrap and unobserved failures",
	}, separators=(",", ":"), allow_nan=False))


if __name__ == "__main__":
	main()
