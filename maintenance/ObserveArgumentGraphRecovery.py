#!/usr/bin/env python3
"""Summarize bounded private maintenance receipts; no SQL or file writes."""
import argparse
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


def read_file(path, limit=4 * 1024 * 1024):
	fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
	with os.fdopen(fd, "rb") as file:
		info = os.fstat(file.fileno())
		if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_nlink != 1 or \
			stat.S_IMODE(info.st_mode) != 0o600 or not 0 < info.st_size <= limit:
			raise ValueError("Expected a bounded private receipt")
		data = file.read(limit + 1)
		if len(data) > limit:
			raise ValueError("Receipt grew beyond bound")
		return data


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


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument("--directory", type=Path, required=True, help="Existing private maintenance-runs directory")
	args = parser.parse_args()
	samples, examined, excluded = observations(args.directory)
	print(json.dumps({
		"type": "wd-graph-maintenance-timings", "examined": examined, "excluded": excluded,
		"wikis": {lang: aggregate(samples[lang]) for lang in LANGUAGES},
		"limitations": "Completed paired reports; invocation origin not attested; excludes queue waiting, bootstrap and unobserved failures",
	}, separators=(",", ":"), allow_nan=False))


if __name__ == "__main__":
	main()
