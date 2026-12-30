#!/usr/bin/env python3
"""Private reviewed observation and maintenance companion, including explicit exceptional recovery."""

import argparse
from concurrent.futures import ThreadPoolExecutor
import datetime
import fcntl
import json
import os
import re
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


def quarantine_recovery_accepted(result):
	"""A process exit alone is not a successful exceptional publication."""
	seal = result.get("quarantine_publication")
	repair = result.get("quarantine_repair")
	acknowledged = result.get("acknowledged")
	processed = result.get("processed_sources")
	return (isinstance(seal, dict) and isinstance(repair, dict) and
		result.get("reviewed_maintenance_checkpoint") == seal and
		result.get("status") == "processed" and result.get("reason") is None and
		result.get("checkpoint_written") is True and result.get("full_validation_performed") is True and
		result.get("journal_pending_observed") is False and result.get("global_pending_observed") is False and
		type(result.get("pending_count_after_observed")) is int and result["pending_count_after_observed"] == 0 and
		type(acknowledged) is int and 1 <= acknowledged <= 100 and
		type(processed) is int and 0 <= processed <= 10 and
		seal.get("status") == "quarantine-recovered" and seal.get("reason") is None and
		seal.get("checkpoint_written") is True and seal.get("coverage_certified") is False and
		type(seal.get("acknowledged")) is int and seal["acknowledged"] == acknowledged and
		repair.get("status") in ("quarantine-no-repair-needed", "quarantine-candidates-repaired") and
		type(repair.get("processed_sources")) is int and repair["processed_sources"] == processed and
		repair.get("publication_authorized") is False and repair.get("coverage_certified") is False)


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
		"seal-install", "seal-audit", "seal-recover", "seal-rollback", "scope-install", "scope-rollback"))
	parser.add_argument("--dependency-observation-language", choices=LANGUAGES,
		help="One explicitly selected wiki for parked index recovery; the peer is preflight-only")
	parser.add_argument("--dependency-observation-limit", type=int)
	parser.add_argument("--maintain-dependency-observation", action="store_true")
	parser.add_argument("--deployment-hold-id", help="Exact retained-relation Farm deployment hold")
	parser.add_argument("--recover-quarantine", action="store_true",
		help="One exceptional reviewed recovery attempt; never enable in the periodic worker")
	parser.add_argument("--quarantine-language", choices=LANGUAGES)
	parser.add_argument("--quarantine-inventory-limit", type=int)
	parser.add_argument("--quarantine-time-limit", type=int,
		help="Explicit total PHP subprocess deadline in seconds, including both preflights (1-900)")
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
	if (action == "seal-recover") != (args.dependency_observation_language is not None):
		parser.error("Explicit parked index recovery requires exactly one selected language")
	maintain = args.mode == "maintain-reviewed"
	recover = args.recover_quarantine
	exceptional_options = (args.quarantine_language, args.quarantine_inventory_limit, args.quarantine_time_limit)
	if recover:
		if (not maintain or not args.maintain_dependency_observation or
			any(value is None for value in exceptional_options) or
			not 1 <= args.quarantine_inventory_limit <= 100000 or
			not 1 <= args.quarantine_time_limit <= 900 or
			args.reviewed_checkpoint_seconds is None or not 1 <= args.reviewed_checkpoint_seconds <= 300 or
			any(getattr(args, name) is not None for name in ("repair_rounds", "renew_limit", "renew_before"))):
			parser.error("Exceptional recovery requires one wiki, explicit inventory/time budgets and no ordinary repair options")
	elif any(value is not None for value in exceptional_options):
		parser.error("Quarantine options require explicit recovery")
	suspend = args.confirm == "suspend-reviewed-graph"
	if args.deployment_hold_id is not None and (not maintain or recover or
			not re.fullmatch(r"[0-9a-f]{32}", args.deployment_hold_id)):
		parser.error("Retained deployment requires exact hold and ordinary reviewed maintenance")
	if suspend:
		if (args.deployment_hold_id is None or args.maintain_dependency_observation or
			args.reviewed_checkpoint_seconds != 0 or action is not None or args.dependency_observation_limit is not None or
			any(getattr(args, name) is not None for name in ("repair_rounds", "renew_limit", "renew_before"))):
			parser.error("Suspension requires exact deployment hold and zero seconds only")
	elif maintain:
		if (not args.maintain_dependency_observation or args.confirm != (
				"recover-reviewed-graph-quarantine" if recover else "maintain-reviewed-graph-observation") or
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
	fds = native["reviewed_deployment_lock"](mw, HERE, "maintain-reviewed",
		exclusive=args.deployment_hold_id is not None, execute=reload_companion)
	php = shutil.which(args.php)
	if not php or not (mw / "maintenance/Maintenance.php").is_file() or not (mw / "vendor/autoload.php").is_file():
		raise RuntimeError("Expected installed MediaWiki and PHP")
	if not maintain or recover:
		subprocess.run([php, "-r", "exit(PHP_MAJOR_VERSION===8 && PHP_MINOR_VERSION===4 ? 0 : 1);"],
			check=True, pass_fds=fds)
	state = native["private_dir"](args.directory)
	with (state / "launcher.lock").open("a", encoding="utf-8") as lock:
		fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
		if not native["deployment_hold_allows"](state, args.deployment_hold_id):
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
	states = {lang: native["load"](state / (lang + ".json")) for lang in LANGUAGES}
	stable = all(native["stable_binding_present"](states[lang]) for lang in LANGUAGES)
	if (config["en"] == config["fr"] or (not stable and plan.get("binding") != {"mediawiki": str(mw), "config": config}) or
		not isinstance(plan.get("tokens"), dict) or set(plan["tokens"]) != set(LANGUAGES) or
		not isinstance(plan.get("databases"), dict) or set(plan["databases"]) != set(LANGUAGES) or
		plan["databases"]["en"] == plan["databases"]["fr"]):
		raise RuntimeError("Original distinct bilingual campaign required")
	reviews = native["reviewed_inputs"](args, HERE, mw, state, plan)
	maintain = args.mode == "maintain-reviewed"
	recover = args.recover_quarantine
	retained = args.deployment_hold_id is not None
	suspend = args.confirm == "suspend-reviewed-graph"
	if retained and not stable:
		raise RuntimeError("Retained deployment requires both stable relation bindings")
	isolated = stable and maintain and not recover and not retained
	observations = {}
	deadline = time.monotonic() + args.quarantine_time_limit if recover else None
	if recover and any("reader_review_sha256" not in review for _, review in reviews.values()):
		raise RuntimeError("Exceptional recovery requires both original reviewed reader descriptors")
	reports_root = native["private_dir"](state / "maintenance-runs") if maintain else state
	stamp = datetime.datetime.now(datetime.timezone.utc).strftime("%Y%m%dT%H%M%SZ") + "-" + secrets.token_hex(3)
	reports = native["private_dir"](reports_root / stamp)
	summary = {"mode": args.mode, "coverage_certified": False, "readers_enabled": False, "wikis": {}}
	if recover:
		summary["quarantine_recovery"] = {"language": args.quarantine_language,
			"inventory_limit": args.quarantine_inventory_limit, "time_limit": args.quarantine_time_limit,
			"attempts": 0, "automatic_retry": False}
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
		if maintain and not recover and (mode == "preflight" or not suspend):
			command.append("--relation-only-maintenance")
		if mode == "preflight":
			command.append("--observe-review-installation")
		else:
			command.extend(["--expected-database", observations[lang]["database_sha256"], "--state", str(state / (lang + ".json")),
				"--reviewed-maintenance-file", str(reviews[lang][0]), "--confirm", args.confirm])
			if maintain:
				command.extend(["--reviewed-checkpoint-seconds", str(args.reviewed_checkpoint_seconds)])
				if not suspend:
					command.append("--maintain-dependency-observation")
				if recover:
					if lang != args.quarantine_language:
						raise RuntimeError("Exceptional writer is not the selected wiki")
					command.extend(["--recover-quarantine", "--quarantine-inventory-limit",
						str(args.quarantine_inventory_limit)])
				for name in ("repair_rounds", "renew_limit", "renew_before"):
					if getattr(args, name) is not None:
						command.extend(["--" + name.replace("_", "-"), str(getattr(args, name))])
			else:
				command.extend(["--dependency-observation-action", args.dependency_observation_action])
				if args.dependency_observation_limit is not None:
					command.extend(["--dependency-observation-limit", str(args.dependency_observation_limit)])
		last = None
		relation_starts = []
		started = time.monotonic_ns()
		if deadline is not None and time.monotonic() >= deadline:
			raise subprocess.TimeoutExpired(command, args.quarantine_time_limit)
		with (reports / (lang + "-" + mode + ".log")).open("x", encoding="utf-8") as raw, \
			(reports / (lang + "-" + mode + ".jsonl")).open("x", encoding="utf-8") as structured:
			process = subprocess.Popen(command, env=env, cwd=mw, stdout=subprocess.PIPE,
				stderr=subprocess.STDOUT, text=True, errors="replace", bufsize=1, pass_fds=fds)
			expired = threading.Event()
			timer = None
			if deadline is not None:
				# The same total deadline covers BOTH preflights and the only
				# writer, even if a PHP child produces no output at all.
				# A kill near COMMIT has an unknown outcome; never retry or
				# claim rollback merely because the child was interrupted.
				def expire():
					if process.poll() is None:
						expired.set()
						process.kill()
				timer = threading.Timer(max(0, deadline - time.monotonic()), expire)
				timer.start()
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
					if retained:
						if event["event"] == "reconciliation-start":
							relation_starts.append(event)
						print(json.dumps(event, ensure_ascii=False), flush=True)
				code = process.wait()
			except BaseException:
				if recover:
					process.kill()
				else:
					process.terminate()
				process.wait()
				raise
			finally:
				if timer is not None:
					timer.cancel()
					timer.join()
				process.stdout.close()
			if expired.is_set() or (deadline is not None and time.monotonic() >= deadline):
				raise subprocess.TimeoutExpired(command, args.quarantine_time_limit)
		expected = {"preflight": "preflight", "maintain-reviewed": "maintained",
			"dependency-observation": "dependency-observation"}[mode]
		if maintain:
			elapsed = round((time.monotonic_ns() - started) / 1000000, 3)
			with timings_lock:
				summary.setdefault("phase_elapsed_ms", {})[lang + "-" + mode] = elapsed
		if code or not last or last.get("event") != expected:
			raise RuntimeError(lang + " " + mode + " stopped; private report retained")
		if retained and not suspend and mode == "maintain-reviewed" and (len(relation_starts) != 1 or
			not native["relation_maintenance_matches"](observations[lang], relation_starts[0])):
			raise RuntimeError("Retained relation maintenance not attested: " + lang)
		return last

	try:
		# A wake hint can narrow only stable ordinary maintenance.
		# It cannot choose an exceptional target or trigger this operation.
		preferred = None if recover else os.environ.get("WD_GRAPH_WAKE_PRIORITY")
		started = time.monotonic_ns()
		def preflight(lang, mode):
			try:
				return invoke(lang, mode)
			except (RuntimeError, OSError, subprocess.SubprocessError) as error:
				if not isolated:
					raise
				return {"error_class": type(error).__name__}
		observations = preflight_pair(preflight, maintain, preferred)
		actual = [event.get("database_sha256") for event in observations.values()]
		if len(actual) == 2 and actual[0] is not None and actual[0] == actual[1]:
			raise RuntimeError("FR and EN resolved to the same database")
		blocked = False
		eligible = set()
		if maintain:
			summary["preflight_mode"] = "parallel" if preferred in LANGUAGES else "sequential"
			summary["preflight_wall_ms"] = round((time.monotonic_ns() - started) / 1000000, 3)
		for lang in LANGUAGES:
			path, review = reviews[lang]
			event = observations[lang]
			if (event.get("ready") is not True or not native["reviewed_database_matches"](review, event, states[lang]) or
				not native["reviewed_installation_matches"](review, event, states[lang]) or
				((isolated or retained) and event.get("relation_only_maintenance") is not True) or
				(retained and not native["reviewed_relation_matches"](path, review, event, states[lang])) or
				(not native["stable_binding_present"](states[lang]) and
					not (maintain and not recover and event.get("relation_only_maintenance") is True) and
					not native["reviewed_runtime_matches"](review, event)) or
				not native["shared_review_matches"](path, review, event)):
				if not isolated:
					raise RuntimeError("Reviewed observation preflight differs: " + lang)
				summary["wikis"][lang] = {"preflight": False, "status": "preflight-blocked"}
				blocked = True
				continue
			summary["wikis"][lang] = {"preflight": True}
			eligible.add(lang)
		# Both preflights finish before writers. Only a proven stable ordinary
		# campaign may maintain its healthy peer independently.
		selected = args.quarantine_language if recover else args.dependency_observation_language
		if isolated and preferred in LANGUAGES:
			selected = preferred
		order = (selected,) if selected else maintenance_order(maintain, preferred)
		if selected:
			peer = next(lang for lang in LANGUAGES if lang != selected)
			if peer in eligible:
				summary["wikis"][peer]["status"] = "preflight-only"
		if maintain:
			summary["maintenance_order"] = list(order)
		for lang in order:
			if lang not in eligible:
				continue
			try:
				if recover:
					if time.monotonic() >= deadline:
						raise subprocess.TimeoutExpired("quarantine-recovery", args.quarantine_time_limit)
					summary["quarantine_recovery"]["attempts"] += 1
				result = invoke(lang, args.mode)
			except (RuntimeError, OSError, subprocess.SubprocessError) as error:
				summary["wikis"][lang]["status"] = "stopped"
				summary["wikis"][lang]["error_class"] = type(error).__name__
				if recover:
					summary["wikis"][lang]["outcome_unverified"] = True
				blocked = True
				continue
			if recover:
				ok = quarantine_recovery_accepted(result)
				wiki = summary["wikis"][lang]
				wiki["quarantine_recovery_accepted"] = ok
				wiki["status"] = "quarantine-recovered" if ok else "unverified"
				wiki["outcome_unverified"] = not ok
				if ok:
					wiki["acknowledged"] = result["acknowledged"]
					wiki["processed_sources"] = result["processed_sources"]
				blocked |= not ok
				continue
			if suspend:
				seal = result.get("reviewed_maintenance_checkpoint", {})
				ok = (result.get("revocation_only") is True and result.get("checkpoint_written") is False and
					seal.get("status") in ("absent", "revoked"))
				summary["wikis"][lang]["reviewed_maintenance_checkpoint_status"] = seal.get("status")
				blocked |= not ok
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
					expected = {"seal-install": "installed", "seal-audit": "sealed", "seal-recover": "sealed", "seal-rollback": "removed"}[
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
