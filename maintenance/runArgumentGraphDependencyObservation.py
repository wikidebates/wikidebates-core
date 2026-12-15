#!/usr/bin/env python3
"""Explicit private observation-only companion; keep the native handoff launcher unchanged."""

import argparse
from concurrent.futures import ThreadPoolExecutor
import datetime
import fcntl
import json
import os
from pathlib import Path
import runpy
import secrets
import shutil
import subprocess
import sys
import threading
import time
import zipfile


HERE = Path(__file__).resolve().parent
LANGUAGES = ("en", "fr")
FORMAT = "dependency-observation-v1"
ROW_LIMIT = 300000
AUDIT_COUNTS = ("expected", "actual", "missing", "extra")
COMPARISON_COUNTS = ("cases", "matching_cases", "scan_us", "index_us",
	"scanned_states", "scanned_edges", "matched_rows")


def audit_matches(observation):
	# A matching row count alone is not an exact audit. Preserve the
	# distinction between an observed generation and reader authority.
	detail = observation.get("detail")
	return (observation.get("ready") is True and
		observation.get("generation_matches_observed") is True and
		isinstance(detail, dict) and detail.get("status") == "matching" and
		all(type(detail.get(key)) is int and detail[key] >= 0 for key in AUDIT_COUNTS) and
		detail["expected"] == detail["actual"] <= ROW_LIMIT and detail["missing"] == detail["extra"] == 0)


def comparison_matches(observation):
	detail = observation.get("detail")
	return (observation.get("ready") is True and
		observation.get("generation_matches_observed") is True and
		isinstance(detail, dict) and detail.get("status") == "matching" and
		all(type(detail.get(key)) is int and detail[key] >= 0 for key in COMPARISON_COUNTS) and
		1 <= detail["cases"] <= 8 and detail["matching_cases"] == detail["cases"])


def recheck_accepted(observation):
	# A successful start is not a completed audit or a reader proof.
	detail = observation.get("detail")
	build = observation.get("build")
	if observation.get("ready") is not True or not isinstance(detail, dict):
		return False
	status = detail.get("status")
	rows = detail.get("rows")
	if type(rows) is not int or not 0 <= rows <= ROW_LIMIT:
		return False
	if status == "current":
		return observation.get("generation_matches_observed") is True and build is None
	return (status in ("auditing", "active") and
		observation.get("generation_matches_observed") is False and isinstance(build, dict) and
		build.get("epoch_matches_observed") is True and
		build.get("phase") in ("build", "audit") and build.get("rows") == rows and
		type(detail.get("checked")) is int and 0 <= detail["checked"] <= rows and
		build.get("checked") == detail["checked"] and
		(status != "auditing" or (build["phase"] == "audit" and detail["checked"] == 0)))


def maintenance_order(maintain, preferred):
	"""Reorder, never omit a wiki. No hint grants repair or reader authority."""
	if maintain and preferred in LANGUAGES:
		return (preferred,) + tuple(lang for lang in LANGUAGES if lang != preferred)
	return LANGUAGES


def preflight_pair(invoke, maintain, preferred):
	"""Overlap only the two independent read-only preflights on a wake.

	The existing deployment/launcher locks cover both children. Join both
	before returning or propagating failure; never let a writer overlap
	with either check. No extra invocation on ordinary cron or explicit
	observation operations. No retry, new authority or omitted language.
	"""
	if not maintain or preferred not in LANGUAGES:
		return {lang: invoke(lang, "preflight") for lang in LANGUAGES}
	with ThreadPoolExecutor(max_workers=2) as pool:
		tasks = {lang: pool.submit(invoke, lang, "preflight") for lang in LANGUAGES}
		return {lang: tasks[lang].result() for lang in LANGUAGES}


def main():
	os.umask(0o077)
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument("--mediawiki", required=True, type=Path)
	parser.add_argument("--directory", required=True, type=Path)
	parser.add_argument("--php", default="php")
	parser.add_argument("--mode", choices=("dependency-observation", "maintain-reviewed"), required=True)
	parser.add_argument("--confirm", required=True)
	parser.add_argument("--dependency-observation-action", choices=("status", "install", "start", "step", "discard", "audit", "compare", "recheck", "rollback",
		"seal-install", "seal-audit", "seal-rollback", "scope-install", "scope-rollback"))
	parser.add_argument("--dependency-observation-limit", type=int)
	parser.add_argument("--maintain-dependency-observation", action="store_true")
	parser.add_argument("--reviewed-checkpoint-seconds", type=int)
	parser.add_argument("--repair-rounds", type=int)
	parser.add_argument("--renew-limit", type=int)
	parser.add_argument("--renew-before", type=int)
	for language in LANGUAGES:
		parser.add_argument("--" + language + "-config", type=Path)
		parser.add_argument("--" + language + "-review", required=True, type=Path)
		selector = parser.add_mutually_exclusive_group()
		selector.add_argument("--" + language + "-wiki")
		selector.add_argument("--" + language + "-server")
	args = parser.parse_args()
	action = args.dependency_observation_action
	maintain = args.mode == "maintain-reviewed"
	if maintain:
		if (not args.maintain_dependency_observation or args.confirm != "maintain-reviewed-graph-observation" or
			args.reviewed_checkpoint_seconds is None or not 1 <= args.reviewed_checkpoint_seconds <= 3600 or
			action is not None or args.dependency_observation_limit is not None):
			parser.error("Expected explicit positive observation maintenance")
		for name, low, high in (("repair_rounds", 1, 100), ("renew_limit", 0, 100), ("renew_before", 0, 1209600)):
			value = getattr(args, name)
			if value is not None and not low <= value <= high:
				parser.error("Maintenance budget outside supported bounds")
	else:
		if (not action or args.confirm != "dependency-observation-" + action or
			args.maintain_dependency_observation or args.reviewed_checkpoint_seconds is not None or
			any(getattr(args, name) is not None for name in ("repair_rounds", "renew_limit", "renew_before")) or
			(args.dependency_observation_limit is not None and
				(action != "step" or not 1 <= args.dependency_observation_limit <= 100))):
			parser.error("Expected exact observation action confirmation and bounded step budget")
	mw = args.mediawiki.resolve(strict=True)
	if HERE != (mw / "extensions/Wikidebates/maintenance").resolve(strict=True):
		raise RuntimeError("Observation requires the official deployed checkout")
	native_path = HERE / "runArgumentGraphCampaign.py"
	native = runpy.run_path(str(native_path))
	# Reuse the native lock verifier, but on a fresh acquisition reload
	# this companion, not the native handoff entry point.
	def reload_companion(executable, command):
		position = command.index(str(native_path))
		command[position] = str(Path(__file__).resolve())
		os.execv(executable, command)
	fds = native["reviewed_deployment_lock"](mw, HERE, "maintain-reviewed", execute=reload_companion)
	php = shutil.which(args.php)
	if not php or not (mw / "maintenance/Maintenance.php").is_file() or not (mw / "vendor/autoload.php").is_file():
		raise RuntimeError("Expected installed MediaWiki and PHP")
	subprocess.run([php, "-r", "exit(PHP_MAJOR_VERSION===8 && PHP_MINOR_VERSION===4 ? 0 : 1);"],
		check=True, pass_fds=fds)
	state = native["private_dir"](args.directory)
	with (state / "launcher.lock").open("a", encoding="utf-8") as lock:
		fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
		if not native["deployment_hold_allows"](state, None):
			print("MAINTENANCE=DEPLOYMENT_HOLD", flush=True)
			return 75
		if native["pending_handoff"](state) is not None:
			raise RuntimeError("Observation cannot run during a pending review handoff")
		return launch(args, native, mw, php, state, fds + (lock.fileno(),))


def launch(args, native, mw, php, state, fds):
	config = {lang: {
		"base": str((getattr(args, lang + "_config") or mw / "LocalSettings.php").resolve(strict=True)),
		"wiki": getattr(args, lang + "_wiki"), "server": getattr(args, lang + "_server"),
	} for lang in LANGUAGES}
	plan = native["load"](state / "campaign.json")
	if (config["en"] == config["fr"] or plan.get("binding") != {"mediawiki": str(mw), "config": config} or
		not isinstance(plan.get("tokens"), dict) or set(plan["tokens"]) != set(LANGUAGES) or
		not isinstance(plan.get("databases"), dict) or set(plan["databases"]) != set(LANGUAGES) or
		plan["databases"]["en"] == plan["databases"]["fr"]):
		raise RuntimeError("Original distinct bilingual campaign required")
	reviews = native["reviewed_inputs"](args, HERE, mw, state, plan)
	maintain = args.mode == "maintain-reviewed"
	reports_root = native["private_dir"](state / "maintenance-runs") if maintain else state
	stamp = datetime.datetime.now(datetime.timezone.utc).strftime("%Y%m%dT%H%M%SZ") + "-" + secrets.token_hex(3)
	reports = native["private_dir"](reports_root / stamp)
	summary = {"mode": args.mode, "coverage_certified": False, "readers_enabled": False, "wikis": {}}
	# Each preflight has distinct report files. Serialize the only shared
	# summary update while the two read-only children are running.
	timings_lock = threading.Lock()

	def invoke(lang, mode):
		settings = config[lang]
		env = os.environ | {"MW_INSTALL_PATH": str(mw), "WD_GRAPH_BASE_SETTINGS": settings["base"],
			"WD_GRAPH_SERVER": settings["server"] or ""}
		command = [php, str(HERE / "RunArgumentGraphCampaign.php"), "--conf", str(HERE / "ArgumentGraphSettings.php"),
			"--language", lang, "--campaign-id", plan["tokens"][lang], "--mode", mode]
		for option in ("wiki", "server"):
			if settings[option]:
				command.extend(["--" + option, settings[option]])
		if mode == "preflight":
			command.append("--observe-review-installation")
		else:
			command.extend(["--expected-database", plan["databases"][lang], "--state", str(state / (lang + ".json")),
				"--reviewed-maintenance-file", str(reviews[lang][0]), "--confirm", args.confirm])
			if maintain:
				command.extend(["--maintain-dependency-observation", "--reviewed-checkpoint-seconds",
					str(args.reviewed_checkpoint_seconds)])
				for name in ("repair_rounds", "renew_limit", "renew_before"):
					if getattr(args, name) is not None:
						command.extend(["--" + name.replace("_", "-"), str(getattr(args, name))])
			else:
				command.extend(["--dependency-observation-action", args.dependency_observation_action])
				if args.dependency_observation_limit is not None:
					command.extend(["--dependency-observation-limit", str(args.dependency_observation_limit)])
		last = None
		started = time.monotonic_ns()
		with (reports / (lang + "-" + mode + ".log")).open("x", encoding="utf-8") as raw, \
			(reports / (lang + "-" + mode + ".jsonl")).open("x", encoding="utf-8") as structured:
			process = subprocess.Popen(command, env=env, cwd=mw, stdout=subprocess.PIPE,
				stderr=subprocess.STDOUT, text=True, errors="replace", bufsize=1, pass_fds=fds)
			try:
				for line in process.stdout:
					raw.write(line)
					try:
						event = json.loads(line)
					except (ValueError, TypeError):
						continue
					if (not isinstance(event, dict) or event.get("coverage_certified") is not False or
						event.get("readers_enabled") is not False or "event" not in event):
						continue
					# Keep arbitrary diagnostic details out of the report.
					detail = event.pop("detail", None)
					if event["event"] == "dependency-observation" and isinstance(detail, dict):
						event["detail"] = {key: detail[key] for key in ("status", "reason", "sources", "rows", "checked")
							if key in detail and type(detail[key]) in (str, int)}
						counts = {"audit": AUDIT_COUNTS, "compare": COMPARISON_COUNTS}.get(
							args.dependency_observation_action, ())
						event["detail"].update({key: detail[key] for key in counts
							if type(detail.get(key)) is int and detail[key] >= 0})
					structured.write(json.dumps(event, ensure_ascii=False) + "\n")
					last = event
				code = process.wait()
			except BaseException:
				process.terminate()
				process.wait()
				raise
		expected = {"preflight": "preflight", "maintain-reviewed": "maintained",
			"dependency-observation": "dependency-observation"}[mode]
		if maintain:
			elapsed = round((time.monotonic_ns() - started) / 1000000, 3)
			with timings_lock:
				summary.setdefault("phase_elapsed_ms", {})[lang + "-" + mode] = elapsed
		if code or not last or last.get("event") != expected:
			raise RuntimeError(lang + " " + mode + " stopped; private report retained")
		return last

	try:
		preferred = os.environ.get("WD_GRAPH_WAKE_PRIORITY")
		started = time.monotonic_ns()
		observations = preflight_pair(invoke, maintain, preferred)
		if maintain:
			summary["preflight_mode"] = "parallel" if preferred in LANGUAGES else "sequential"
			summary["preflight_wall_ms"] = round((time.monotonic_ns() - started) / 1000000, 3)
		for lang in LANGUAGES:
			path, review = reviews[lang]
			event = observations[lang]
			if (event.get("ready") is not True or event.get("database_sha256") != plan["databases"][lang] or
				not native["reviewed_installation_matches"](review, event) or
				not native["reviewed_runtime_matches"](review, event) or
				not native["shared_review_matches"](path, review, event)):
				raise RuntimeError("Reviewed observation preflight differs: " + lang)
			summary["wikis"][lang] = {"preflight": True}
		blocked = False
		# Both reviewed preflights above must still pass before either
		# maintenance subprocess starts. A stale/absent hint is harmless.
		order = maintenance_order(maintain, preferred)
		if maintain:
			summary["maintenance_order"] = list(order)
		for lang in order:
			try:
				result = invoke(lang, args.mode)
			except (RuntimeError, OSError, subprocess.SubprocessError) as error:
				summary["wikis"][lang]["status"] = "stopped"
				summary["wikis"][lang]["error_class"] = type(error).__name__
				blocked = True
				continue
			observation = result.get("dependency_observation") if maintain else result
			if (not isinstance(observation, dict) or observation.get("format") != FORMAT or
				observation.get("authoritative") is not False or observation.get("readers_enabled") is not False):
				raise RuntimeError("Unexpected observation report")
			wiki = summary["wikis"][lang]
			if maintain:
				seal = result.get("reviewed_maintenance_checkpoint")
				status = result.get("status")
				if not isinstance(seal, dict) or seal.get("status") not in ("checkpoint-written", "blocked"):
					raise RuntimeError("Unexpected ordinary checkpoint result")
				wiki["maintenance_status"] = status
				wiki["reviewed_maintenance_checkpoint_status"] = seal["status"]
				wiki["observation"] = observation
				blocked |= status not in ("idle", "processed") or seal["status"] != "checkpoint-written"
			else:
				if observation.get("action") != args.dependency_observation_action:
					raise RuntimeError("Observation action mismatch")
				wiki["observation_ready"] = observation.get("ready") is True
				wiki["observation_current"] = observation.get("generation_matches_observed") is True
				detail = observation.get("detail")
				if isinstance(detail, dict):
					wiki["observation_status"] = detail.get("status")
					blocked |= detail.get("status") in ("unavailable", "mismatch")
				if args.dependency_observation_action == "audit":
					wiki["audit_matches_observed"] = audit_matches(observation)
					if isinstance(detail, dict):
						wiki["audit_counts"] = {key: detail[key] for key in AUDIT_COUNTS if key in detail}
					blocked |= not wiki["audit_matches_observed"]
				if args.dependency_observation_action == "compare":
					wiki["comparison_matches_observed"] = comparison_matches(observation)
					if isinstance(detail, dict):
						wiki["comparison_counts"] = {key: detail[key] for key in COMPARISON_COUNTS if key in detail}
					blocked |= not wiki["comparison_matches_observed"]
				if args.dependency_observation_action == "recheck":
					wiki["recheck_accepted"] = recheck_accepted(observation)
					blocked |= not wiki["recheck_accepted"]
				if args.dependency_observation_action.startswith("seal-"):
					seal = observation.get("seal")
					expected = {"seal-install": "installed", "seal-audit": "sealed", "seal-rollback": "removed"}[
						args.dependency_observation_action]
					ok = (isinstance(detail, dict) and detail.get("status") == expected and
						isinstance(seal, dict) and seal.get("conflict") is False and
						(seal.get("storage") == "absent" if expected == "removed" else
							seal.get("ready") is True and seal.get("matched_triggers") == 15) and
						(expected != "sealed" or (seal.get("planner_current") is True and
							type(detail.get("rows")) is int and 0 <= detail["rows"] <= ROW_LIMIT)))
					wiki["dependency_seal_accepted"] = ok
					blocked |= not ok
				if args.dependency_observation_action.startswith("scope-"):
					expected = {"scope-install": ("installed", "owned"),
						"scope-rollback": ("removed", "absent")}[args.dependency_observation_action]
					ok = (isinstance(detail, dict) and detail.get("status") == expected[0] and
						observation.get("scope_storage") == expected[1] and
						(expected[0] != "installed" or (isinstance(observation.get("seal"), dict) and
							observation["seal"].get("ready") is True)))
					wiki["scoped_publication_accepted"] = ok
					blocked |= not ok
				blocked |= bool(observation.get("conflicts"))
		summary["status"] = "blocked" if blocked else "complete"
		return int(blocked)
	except BaseException as error:
		summary["status"] = "stopped"
		summary["error_class"] = type(error).__name__
		raise
	finally:
		native["save"](reports / "summary.json", summary)
		archive = reports_root / ("report-" + stamp + ".zip")
		with zipfile.ZipFile(archive, "x", compression=zipfile.ZIP_DEFLATED) as output:
			for file in sorted(reports.iterdir()):
				if file.suffix in (".json", ".jsonl"):
					output.write(file, file.name)
		print("REPORT=" + str(archive), flush=True)
		if maintain:
			# Same retention boundary as the native launcher.
			import re
			runs = sorted(path for path in reports_root.iterdir() if
				re.fullmatch(r"[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}", path.name) and path.is_dir() and not path.is_symlink())
			for old in runs[:-48]:
				old_archive = reports_root / ("report-" + old.name + ".zip")
				if old_archive.is_file() and not old_archive.is_symlink():
					shutil.rmtree(old)
					old_archive.unlink()


if __name__ == "__main__":
	try:
		sys.exit(main())
	except (RuntimeError, ValueError, OSError, subprocess.SubprocessError) as error:
		print(str(error), file=sys.stderr)
		sys.exit(1)
