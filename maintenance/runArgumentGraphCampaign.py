#!/usr/bin/env python3
"""Private bilingual graph staging launcher. No production deployment by default."""

import argparse
import datetime
import fcntl
import hashlib
import json
import os
from pathlib import Path
import re
import runpy
import secrets
import shutil
import stat
import subprocess
import sys
import tempfile
import zipfile


PRODUCTION_MW = Path("/home/users/webmaster/www/farm.wikidebates.org/w")
HANDOFF_FILE = "review-handoff.json"
DEPLOYMENT_HOLD_FILE = "deployment-review-hold.json"


def reviewed_deployment_lock(mw, root, mode, *, exclusive=False, production_root=PRODUCTION_MW, execute=os.execv):
	"""Hold the existing farm lock for the entire production reviewed pass."""
	if mode != "maintain-reviewed" or mw != production_root:
		return ()
	if root != (mw / "extensions/Wikidebates/maintenance").resolve(strict=True):
		raise RuntimeError("Reviewed maintenance must use the official deployed checkout")
	wrapper = mw / "maintenance/withFarmDeploymentLock.py"
	if not wrapper.is_file():
		raise RuntimeError("Farm deployment lock wrapper missing")
	value = os.environ.get("WD_FARM_DEPLOY_LOCK_FD")
	lock_mode = os.environ.get("WD_FARM_DEPLOY_LOCK_MODE")
	if value is None and lock_mode is None:
		# Reload this launcher only AFTER the wrapper has acquired the lock:
		# never run a mixture of the old Python and new PHP checkout.
		execute(sys.executable, [sys.executable, str(wrapper), *([] if exclusive else ["--shared"]), "--",
			sys.executable, str(root / "runArgumentGraphCampaign.py"), *sys.argv[1:]])
		raise RuntimeError("Farm lock wrapper did not exec")
	if value is None or lock_mode is None:
		raise RuntimeError("Incomplete inherited deployment lock")
	if exclusive and lock_mode != "exclusive":
		raise RuntimeError("Graph review handoff requires the exclusive deployment lock")
	helper = runpy.run_path(str(wrapper))
	validate = helper.get("validate_inherited_lock")
	if not callable(validate):
		raise RuntimeError("Farm deployment lock wrapper upgrade required")
	return (validate(helper["LOCK_DIR"], value, lock_mode),)


def private_dir(path):
	path = path.expanduser().absolute()
	path.mkdir(mode=0o700, parents=False, exist_ok=True)
	if path.is_symlink() or path.resolve() != path or path.stat().st_uid != os.getuid() or \
		stat.S_IMODE(path.stat().st_mode) != 0o700:
		raise RuntimeError("Expected a private canonical directory with mode 0700")
	return path


def save(path, data):
	fd, name = tempfile.mkstemp(prefix=".campaign-", dir=path.parent)
	try:
		with os.fdopen(fd, "w", encoding="utf-8") as file:
			json.dump(data, file, indent="\t")
			file.write("\n")
			file.flush()
			os.fsync(file.fileno())
		os.replace(name, path)
		directory_fd = os.open(path.parent, os.O_RDONLY | os.O_DIRECTORY)
		try:
			os.fsync(directory_fd)
		finally:
			os.close(directory_fd)
	finally:
		if os.path.exists(name):
			os.unlink(name)


def load(path):
	if path.is_symlink() or not path.is_file() or path.stat().st_uid != os.getuid() or \
		stat.S_IMODE(path.stat().st_mode) != 0o600:
		raise RuntimeError("Expected a private regular campaign state file")
	return json.loads(path.read_text(encoding="utf-8"))


def reviewed_inputs(args, root, mw, state_dir, plan, *, role="review"):
	# A reviewed pass must use the official deployed code, not an
	# arbitrary experimental checkout or a newly created campaign.
	if root != (mw / "extensions/Wikidebates/maintenance").resolve(strict=True):
		raise RuntimeError("Reviewed maintenance must use the deployed Wikidebates checkout")
	reviews = {}
	for language in ("en", "fr"):
		source = getattr(args, language + "_" + role)
		if role != "review" and source is None:
			continue
		path = source.expanduser().absolute()
		if path.parent.resolve(strict=True) != path.parent or path.parent.stat().st_uid != os.getuid() or \
			stat.S_IMODE(path.parent.stat().st_mode) != 0o700 or path.is_symlink() or not path.is_file() or \
			path.stat().st_uid != os.getuid() or path.stat().st_size > 16384:
			raise RuntimeError("Expected private canonical review descriptor")
		review = load(path)
		validate_review(review, language, state_dir, plan)
		reviews[language] = (path, review)
	return reviews


def validate_review(review, language, state_dir, plan):
	keys = {"language", "campaign_id", "schema_sha256", "database_sha256", "capture_sha256",
		"producer_runtime_sha256", "maintenance_runtime_sha256", "review_sha256"}
	schema_keys = {"wk_argument_graph_change", "wk_argument_graph_edge", "wk_argument_graph_page"}
	state = load(state_dir / (language + ".json"))
	reader_keys = {"web_deployment_sha256", "reader_review_sha256"}
	required = keys | ({"maintenance_compatibility_sha256"}
		if isinstance(review, dict) and "maintenance_compatibility_sha256" in review else set())
	if isinstance(review, dict) and set(review) == required | reader_keys:
		if any(not isinstance(review[key], str) or not re.fullmatch(r"[0-9a-f]{64}", review[key])
			for key in reader_keys):
			raise RuntimeError("Invalid reviewed reader approval for " + language)
	elif not isinstance(review, dict) or set(review) != required:
		raise RuntimeError("Invalid reviewed descriptor fields for " + language)
	if not isinstance(state, dict) or \
		review["language"] != language or review["campaign_id"] != plan["tokens"][language] or \
		review["database_sha256"] != plan["databases"][language] or \
		not re.fullmatch(r"[0-9a-f]{32}", str(review["campaign_id"])) or \
		any(not isinstance(review[key], str) or not re.fullmatch(r"[0-9a-f]{64}", review[key])
			for key in required - {"language", "campaign_id", "schema_sha256"}) or \
		not isinstance(review["schema_sha256"], dict) or set(review["schema_sha256"]) != schema_keys or \
		any(not isinstance(value, str) or not re.fullmatch(r"[0-9a-f]{64}", value)
			for value in review["schema_sha256"].values()):
		raise RuntimeError("Invalid reviewed maintenance descriptor for " + language)
	if state.get("migration") != "verified-refresh-v1" or state.get("scan_complete") is not True or \
		type(state.get("after")) is not int or type(state.get("through")) is not int or \
		not 0 <= state["after"] <= state["through"] or \
		any(state.get(key) != review[key] for key in
			("language", "campaign_id", "schema_sha256", "database_sha256", "capture_sha256")) or \
		state.get("runtime_sha256") != review["producer_runtime_sha256"]:
		raise RuntimeError("Review does not match completed migration for " + language)


def validate_handoff_pair(old, new, language):
	if old["review_sha256"] == new["review_sha256"] or \
		("web_deployment_sha256" in old) != ("web_deployment_sha256" in new) or \
		("web_deployment_sha256" in old and old["web_deployment_sha256"] != new["web_deployment_sha256"]
			and old["reader_review_sha256"] == new["reader_review_sha256"]):
		raise RuntimeError("Handoff requires distinct independent reviews for " + language)


def pending_handoff(state_dir):
	path = state_dir / HANDOFF_FILE
	if not path.exists() and not path.is_symlink():
		return None
	data = load(path)
	if not isinstance(data, dict) or set(data) not in ({"version", "wikis"}, {"version", "wikis", "selection"}) or \
		data.get("selection", "forward") not in ("forward", "reverse") or type(data["version"]) is not int or \
		data["version"] != 1 or not isinstance(data["wikis"], dict) or not data["wikis"] or \
		set(data["wikis"]) - {"fr", "en"} or any(
			not isinstance(entry, dict) or set(entry) != {"active_path", "old", "new"} or
			not isinstance(entry["active_path"], str) for entry in data["wikis"].values()):
		raise RuntimeError("Invalid pending graph handoff")
	return data


def prepare_handoff(state_dir, reviews, targets, plan, *, selection=None):
	"""Persist both reviewed endpoints before any config or checkout change."""
	data = pending_handoff(state_dir)
	if data is not None:
		# A retry can only repeat the exact approved intent, even if an active
		# review has already changed to the target.
		if set(data["wikis"]) != set(targets) or (selection is not None and data.get("selection") != selection):
			raise RuntimeError("Another graph handoff is pending")
		for language, (path, target) in targets.items():
			entry = data["wikis"][language]
			active_path, active = reviews[language]
			if path == active_path or entry["active_path"] != str(active_path) or entry["new"] != target or \
				active not in (entry["old"], entry["new"]):
				raise RuntimeError("Another graph handoff is pending")
			for review in (entry["old"], entry["new"]):
				validate_review(review, language, state_dir, plan)
			validate_handoff_pair(entry["old"], entry["new"], language)
		return
	wikis = {}
	for language, (path, target) in targets.items():
		active_path, active = reviews[language]
		if path == active_path:
			raise RuntimeError("Stage the target in a separate private file")
		validate_handoff_pair(active, target, language)
		wikis[language] = {"active_path": str(active_path), "old": active, "new": target}
	intent = {"version": 1, "wikis": wikis}
	if selection is not None:
		intent["selection"] = selection
	save(state_dir / HANDOFF_FILE, intent)


def recover_handoff(state_dir, reviews, plan, data):
	"""Choose only a recorded predecessor for the currently active review."""
	previous = {}
	directions = {}
	for language, entry in data["wikis"].items():
		path, active = reviews[language]
		if not isinstance(entry, dict) or set(entry) != {"active_path", "old", "new"} or \
			entry["active_path"] != str(path):
			raise RuntimeError("Pending handoff active review path differs for " + language)
		old, new = entry["old"], entry["new"]
		for review in (old, new):
			validate_review(review, language, state_dir, plan)
		validate_handoff_pair(old, new, language)
		if active == new:
			predecessor, direction = old, "forward"
		elif active == old:
			predecessor, direction = new, "reverse"
		else:
			raise RuntimeError("Active review is outside the pending handoff for " + language)
		# Recreate a lost snapshot from the durable journal, not from current
		# runtime observations. A changed snapshot must never be adopted.
		digest = hashlib.sha256(json.dumps(predecessor, sort_keys=True).encode("utf-8")).hexdigest()
		snapshot_dir = private_dir(state_dir / "review-handoff-snapshots")
		snapshot = snapshot_dir / (language + "-" + digest + ".json")
		if snapshot.exists() or snapshot.is_symlink():
			if load(snapshot) != predecessor:
				raise RuntimeError("Pending handoff snapshot differs")
		else:
			save(snapshot, predecessor)
		previous[language] = (snapshot, predecessor)
		directions[language] = direction
	return previous, directions


def shared_review_matches(path, review, observation):
	# Descriptor keys and values are validated ASCII digests, language and
	# schema names. This canonical JSON matches the PHP observation.
	digest = hashlib.sha256(json.dumps(review, sort_keys=True, separators=(",", ":")).encode("ascii")).hexdigest()
	return ("web_deployment_sha256" in review and
		observation.get("configured_review_source_sha256") == hashlib.sha256(os.fsencode(str(path))).hexdigest() and
		observation.get("configured_review_descriptor_sha256") == digest)


def stable_binding_present(state):
	return isinstance(state, dict) and "relation_binding" in state


def relation_binding_matches(state, observation):
	"""Compare only a previously persisted, independently checked binding."""
	saved = state.get("relation_binding") if isinstance(state, dict) else None
	capture = observation.get("capture")
	installed = observation.get("reviewed_installation")
	if (not isinstance(saved, dict) or set(saved) != {"format", "owner_sha256", "schema_sha256",
			"capture_sha256", "continuity_sha256", "epoch_floor"} or saved.get("format") != "relation-binding-v1" or
			not isinstance(capture, dict) or capture.get("status") != "metadata-match" or
			capture.get("matched_triggers") != 21 or capture.get("expected_triggers") != 21 or
			observation.get("foreign_tables") != [] or not isinstance(installed, dict) or
			installed.get("checkpoint_state") not in ("unsealed", "published") or
			type(saved.get("epoch_floor")) is not int or saved["epoch_floor"] < 0 or
			type(observation.get("relation_epoch")) is not int or observation["relation_epoch"] < saved["epoch_floor"]):
		return False
	for name, actual in (("owner_sha256", observation.get("relation_owner_sha256")),
			("capture_sha256", capture.get("relation_metadata_sha256")),
			("continuity_sha256", observation.get("relation_continuity_sha256"))):
		if not isinstance(actual, str) or not re.fullmatch(r"[0-9a-f]{64}", actual) or saved[name] != actual:
			return False
	schema = saved.get("schema_sha256")
	return (isinstance(schema, dict) and set(schema) == {"wk_argument_graph_change", "wk_argument_graph_edge",
		"wk_argument_graph_page"} and all(isinstance(v, str) and re.fullmatch(r"[0-9a-f]{64}", v)
		for v in schema.values()) and schema == observation.get("relation_schema_sha256"))


def reviewed_database_matches(review, observation, state=None):
	if stable_binding_present(state):
		return relation_binding_matches(state, observation)
	return observation.get("database_sha256") == review["database_sha256"]


def legacy_migration_matches(review, observation):
	"""Read-only candidate preflight: exact original proof, no new authority."""
	capture = observation.get("capture")
	installed = observation.get("reviewed_installation")
	return (observation.get("ready") is True and observation.get("foreign_tables") == [] and
		isinstance(installed, dict) and installed.get("checkpoint_state") == "published" and
		installed.get("schema_sha256") == review["schema_sha256"] and
		observation.get("legacy_server_database_sha256", observation.get("database_sha256")) == review["database_sha256"] and
		isinstance(capture, dict) and capture.get("status") == "metadata-match" and
		capture.get("matched_triggers") == capture.get("expected_triggers") == 21 and
		review["capture_sha256"] in (capture.get("legacy_server_metadata_sha256", capture.get("metadata_sha256")),
			capture.get("legacy_server_previous_touch_capture_sha256", capture.get("previous_touch_capture_sha256"))))


def reviewed_installation_matches(review, observation, state=None):
	if stable_binding_present(state):
		return relation_binding_matches(state, observation)
	installed = observation.get("reviewed_installation")
	if (not isinstance(installed, dict) or installed.get("schema_sha256") != review["schema_sha256"] or
		installed.get("checkpoint_state") not in ("unsealed", "published")):
		return False
	if installed.get("capture_sha256") == review["capture_sha256"]:
		return True
	# Same forward binding as GraphSqlCapture::matchesBinding: PHP independently
	# compares all 21 installed triggers and derives the one known predecessor
	# by substituting the original page-update body. Never adopt another digest.
	capture = observation.get("capture")
	return (isinstance(capture, dict) and capture.get("status") == "metadata-match" and
		capture.get("matched_triggers") == capture.get("expected_triggers") == 21 and
		capture.get("touch_aware") is True and
		isinstance(installed.get("capture_sha256"), str) and
		re.fullmatch(r"[0-9a-f]{64}", installed["capture_sha256"]) is not None and
		capture.get("metadata_sha256") == installed["capture_sha256"] and
		capture.get("previous_touch_capture_sha256") == review["capture_sha256"])


RETAINED_REVIEW_PROTOCOL = 1


def reviewed_relation_matches(path, review, observation, state=None):
	"""Relation-only is not an alternative to the reviewed installation."""
	return (observation.get("relation_only_maintenance") is True and observation.get("ready") is True and
		reviewed_database_matches(review, observation, state) and
		reviewed_installation_matches(review, observation, state) and shared_review_matches(path, review, observation))


def relation_maintenance_matches(preflight, event):
	return (event.get("relation_only_maintenance") is True and event.get("reviewed_maintenance") is True and
		event.get("previous_scan_complete") is True and
		event.get("metadata_sha256") == preflight["reviewed_installation"]["capture_sha256"])


def bootstrap_handoff(state_dir, reviews, targets, plan, observations, intent):
	"""Recover a one-time upgrade without requiring the obsolete runtime."""
	for language, (path, active) in reviews.items():
		target = targets.get(language, (path, active))[1]
		if not reviewed_installation_matches(target, observations[language], load(state_dir / (language + ".json"))) or not reviewed_runtime_matches(target, observations[language]):
			raise RuntimeError("Bootstrap target runtime or installation differs for " + language)
		if language in targets:
			if not shared_review_matches(path, active, observations[language]):
				raise RuntimeError("Bootstrap requires the active shared reader source for " + language)
			if intent is None and observations[language]["reviewed_installation"]["checkpoint_state"] != "unsealed":
				raise RuntimeError("Revoke the old reviewed checkpoint before the initial upgrade: " + language)
	# Save the selected direction in the same durable write as the intent.
	# Cron can recover even if this process stops before either file changes.
	prepare_handoff(state_dir, reviews, targets, plan, selection="forward")
	return pending_handoff(state_dir)


def select_handoff(state_dir, reviews, intent, observations, direction, explicit):
	"""Replace only recorded active files, after both target runtimes match."""
	key = "new" if direction == "forward" else "old"
	selected = dict(reviews)
	for language, entry in intent["wikis"].items():
		path, active = reviews[language]
		if str(path) != entry["active_path"] or active not in (entry["old"], entry["new"]):
			raise RuntimeError("Active review is outside the pending handoff for " + language)
		selected[language] = (path, entry[key])
	for language, (path, target) in selected.items():
		if not reviewed_installation_matches(target, observations[language], load(state_dir / (language + ".json"))) or not reviewed_runtime_matches(target, observations[language]):
			if explicit:
				raise RuntimeError("Selected review does not match deployed runtime for " + language)
			return None
		if language in intent["wikis"] and not shared_review_matches(path, reviews[language][1], observations[language]):
			if explicit:
				raise RuntimeError("Shared LocalSettings review source differs for " + language)
			return None
	# Commit selection before either file changes. A crash leaves the exact
	# authorized direction for cron to resume, never an inferred new review.
	if intent.get("selection") != direction:
		intent["selection"] = direction
		save(state_dir / HANDOFF_FILE, intent)
	for language in ("en", "fr"):
		path, active = reviews[language]
		target = selected[language][1]
		if load(path) != active:
			raise RuntimeError("Active review changed during handoff")
		if active != target:
			save(path, target)
	return selected


def deployment_hold_allows(state_dir, hold_id):
	"""A private operational hold is not a review and cannot grant authority.

	Read only under the campaign lock and, in production, the Farm lock.
	Only the coordinator presenting the recorded ID can run positive reviewed
	maintenance until it has checked HTTP and removed the hold. Revocation is
	deliberately independent of this gate. No time-based implicit release.
	"""
	path = state_dir / DEPLOYMENT_HOLD_FILE
	if not path.exists() and not path.is_symlink():
		if hold_id is not None:
			raise RuntimeError("No matching deployment review hold")
		return True
	info = path.lstat()
	if not stat.S_ISREG(info.st_mode) or info.st_nlink != 1 or info.st_size > 1024:
		raise RuntimeError("Invalid deployment review hold")
	hold = load(path)
	if not isinstance(hold, dict) or set(hold) != {"version", "id"} or \
		type(hold["version"]) is not int or hold["version"] != 1 or \
		not isinstance(hold["id"], str) or not re.fullmatch(r"[0-9a-f]{32}", hold["id"]):
		raise RuntimeError("Invalid deployment review hold")
	if hold_id is None:
		return False
	if hold_id != hold["id"]:
		raise RuntimeError("Deployment review hold ID differs")
	return True


def reviewed_runtime_matches(review, observation):
	# V1 descriptors keep exact runtime matching. V2 requires the observed
	# compatibility digest even when the exact original digest still matches.
	runtime = observation.get("runtime_sha256")
	if not isinstance(runtime, str) or not re.fullmatch(r"[0-9a-f]{64}", runtime):
		return False
	if "maintenance_compatibility_sha256" in review:
		return observation.get("maintenance_compatibility_sha256") == review["maintenance_compatibility_sha256"]
	return runtime == review["maintenance_runtime_sha256"]


def main():
	os.umask(0o077)
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument("--mediawiki", required=True, type=Path)
	parser.add_argument("--directory", required=True, type=Path)
	parser.add_argument("--php", default="php")
	parser.add_argument("--mode", choices=["status", "run", "migrate", "reconcile", "maintain", "maintain-reviewed", "assess", "transition", "rollback"], default="status")
	parser.add_argument("--confirm")
	parser.add_argument("--verified-repair", action="store_true")
	parser.add_argument("--assess-seconds", type=int)
	parser.add_argument("--sample-per-kind", type=int)
	parser.add_argument("--experimental-checkpoint-seconds", type=int)
	parser.add_argument("--reviewed-checkpoint-seconds", type=int)
	parser.add_argument("--deployment-hold-id", help="Resume positive reviewed maintenance under a matching private deployment hold")
	parser.add_argument("--retain-review", action="store_true", help="Require the unchanged reviewed relation contract under the exact deployment hold")
	parser.add_argument("--stage-review-handoff", action="store_true")
	parser.add_argument("--bootstrap-review-handoff", action="store_true")
	parser.add_argument("--complete-review-handoff", action="store_true")
	parser.add_argument("--select-review-handoff", choices=("forward", "reverse"))
	parser.add_argument("--repair-rounds", type=int)
	parser.add_argument("--renew-limit", type=int)
	parser.add_argument("--renew-before", type=int)
	parser.add_argument("--restart-scan", action="store_true")
	for language in ("fr", "en"):
		parser.add_argument("--" + language + "-config", type=Path)
		parser.add_argument("--" + language + "-review", type=Path)
		parser.add_argument("--" + language + "-previous-review", type=Path)
		parser.add_argument("--" + language + "-next-review", type=Path)
		parser.add_argument("--focus-" + language, help="1-30 argument IDs for a focused transition diagnostic")
		parser.add_argument("--refresh-" + language, help="Comma-separated known page IDs for targeted reconciliation")
		parser.add_argument("--resume-initialized-" + language, help="Reviewed cold:initialized runtime SHA-256 pair")
		selector = parser.add_mutually_exclusive_group()
		selector.add_argument("--" + language + "-wiki")
		selector.add_argument("--" + language + "-server")
	args = parser.parse_args()
	if args.deployment_hold_id is not None and (args.mode != "maintain-reviewed" or
			 not args.reviewed_checkpoint_seconds or not re.fullmatch(r"[0-9a-f]{32}", args.deployment_hold_id)):
		parser.error("Deployment hold ID requires positive reviewed maintenance")
	handoff = args.fr_previous_review is not None or args.en_previous_review is not None
	staging = args.stage_review_handoff
	bootstrapping = args.bootstrap_review_handoff
	completing = args.complete_review_handoff
	selecting = args.select_review_handoff is not None
	next_reviews = args.fr_next_review is not None or args.en_next_review is not None
	if args.retain_review and (args.deployment_hold_id is None or handoff or staging or bootstrapping or
		completing or selecting or next_reviews):
		parser.error("Retained review requires a positive deployment hold without any handoff")
	if (staging or bootstrapping) != next_reviews or sum((staging, bootstrapping, completing, selecting, handoff)) > 1:
		parser.error("Stage, bootstrap, select, complete and explicit predecessor operations are separate")
	if (handoff or staging or bootstrapping or completing or selecting) and (args.mode != "maintain-reviewed" or not args.reviewed_checkpoint_seconds):
		parser.error("Review handoff requires positive reviewed maintenance")
	if args.mode in ("run", "migrate", "reconcile", "maintain", "rollback") and args.confirm != {
		"run": "install-experiment", "migrate": "migrate-experiment",
		"reconcile": "reconcile-experiment", "maintain": "maintain-experiment", "rollback": "rollback-experiment"
	}[args.mode]:
		parser.error("Explicit confirmation required")
	if args.mode == "maintain-reviewed":
		if args.reviewed_checkpoint_seconds is None or not 0 <= args.reviewed_checkpoint_seconds <= 3600 or \
			not args.fr_review or not args.en_review or args.confirm != (
				"stage-reviewed-graph-handoff" if staging else "bootstrap-reviewed-graph-handoff" if bootstrapping else
				"complete-reviewed-graph-handoff" if completing else
				"select-reviewed-graph-handoff" if selecting else
				"revoke-reviewed-graph" if args.reviewed_checkpoint_seconds == 0 else "maintain-reviewed-graph") or \
			(args.reviewed_checkpoint_seconds == 0 and any(getattr(args, name) is not None
				for name in ("repair_rounds", "renew_limit", "renew_before"))):
			parser.error("Reviewed maintenance requires both private reviews, bounded seconds and explicit confirmation; zero revokes only")
	elif args.reviewed_checkpoint_seconds is not None or args.fr_review or args.en_review:
		parser.error("Reviewed options require maintain-reviewed mode")
	for language in ("fr", "en"):
		raw = getattr(args, "refresh_" + language)
		if raw is not None and (args.mode != "reconcile" or
			not re.fullmatch(r"[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9}){0,99}", raw) or
			max(map(int, raw.split(","))) > 4294967295):
			parser.error("Refresh IDs require reconcile mode and bounded positive page IDs")
		pair = getattr(args, "resume_initialized_" + language)
		if pair is not None and (args.mode != "migrate" or args.restart_scan or
			not re.fullmatch(r"[0-9a-f]{64}:[0-9a-f]{64}", pair) or pair[:64] == pair[65:]):
			parser.error("Initialized runtime resume requires migrate, distinct reviewed digests and no restart")
	for name, minimum, maximum in (("repair_rounds", 1, 100), ("renew_limit", 0, 100), ("renew_before", 0, 1209600)):
		value = getattr(args, name)
		if value is not None and (args.mode not in ("maintain", "maintain-reviewed") or not minimum <= value <= maximum):
			parser.error("--" + name.replace("_", "-") + " requires maintenance mode and a bounded value")
	if args.experimental_checkpoint_seconds is not None and (args.mode != "maintain" or
		not 0 <= args.experimental_checkpoint_seconds <= 3600 or
		(args.experimental_checkpoint_seconds == 0 and any(getattr(args, name) is not None
			for name in ("repair_rounds", "renew_limit", "renew_before")))):
		parser.error("--experimental-checkpoint-seconds requires maintain mode, 0–3600; zero revokes only")
	focus = [args.focus_en, args.focus_fr]
	if any(raw is not None for raw in focus):
		if args.mode != "transition" or args.sample_per_kind is not None or any(
			raw is None or not re.fullmatch(r"[1-9][0-9]{0,9}(?:,[1-9][0-9]{0,9}){0,29}", raw)
			or max(map(int, raw.split(","))) > 4294967295
			or len(set(raw.split(","))) != len(raw.split(",")) for raw in focus
		):
			parser.error("Provide distinct --focus-fr and --focus-en argument IDs in transition mode only")
	if args.sample_per_kind is not None and (args.mode != "transition" or not 1 <= args.sample_per_kind <= 30):
		parser.error("--sample-per-kind requires transition mode and 1-30")
	if args.assess_seconds is not None and (args.mode != "assess" or not 1 <= args.assess_seconds <= 3600):
		parser.error("--assess-seconds requires assess mode and 1–3600 seconds")
	if args.verified_repair and args.mode != "reconcile":
		parser.error("--verified-repair requires reconcile mode")
	if args.restart_scan and args.mode not in ("run", "migrate"):
		parser.error("--restart-scan requires --mode run or migrate")
	php = shutil.which(args.php)
	if not php:
		parser.error("PHP executable not found")
	mw = args.mediawiki.resolve(strict=True)
	root = Path(__file__).resolve().parent
	pending_path = args.directory.expanduser().absolute() / HANDOFF_FILE
	pending = pending_path.exists() or pending_path.is_symlink()
	deployment_fds = reviewed_deployment_lock(mw, root, args.mode,
		exclusive=handoff or staging or bootstrapping or completing or selecting or pending or args.deployment_hold_id is not None)
	# Production installation/release operations retain their pinned runtime.
	# Ordinary maintenance uses the installed MediaWiki's own PHP requirements.
	if not (args.mode == "maintain-reviewed" and args.reviewed_checkpoint_seconds > 0 and
			not (handoff or staging or bootstrapping or completing or selecting or pending or args.deployment_hold_id)):
		subprocess.run([php, "-r", "exit(PHP_MAJOR_VERSION===8 && PHP_MINOR_VERSION===4 ? 0 : 1);"],
			check=True, pass_fds=deployment_fds)
	if not (mw / "maintenance/Maintenance.php").is_file() or not (mw / "vendor/autoload.php").is_file():
		parser.error("MediaWiki installation or vendor directory missing")
	state_dir = private_dir(args.directory)
	lock_path = state_dir / "launcher.lock"
	# One cooperating launcher per private campaign directory.
	with lock_path.open("a", encoding="utf-8") as lock:
		fcntl.flock(lock, fcntl.LOCK_EX | fcntl.LOCK_NB)
		if args.mode == "maintain-reviewed" and args.reviewed_checkpoint_seconds > 0 and \
			not deployment_hold_allows(state_dir, args.deployment_hold_id):
			print("MAINTENANCE=DEPLOYMENT_HOLD", flush=True)
			return 75
		return launch(args, php, mw, root, state_dir, deployment_fds + (lock.fileno(),))


def launch(args, php, mw, root, state_dir, inherited_fds=()):
	languages = ("en", "fr")
	config = {}
	for language in languages:
		config[language] = {
			"base": str((getattr(args, language + "_config") or mw / "LocalSettings.php").resolve(strict=True)),
			"wiki": getattr(args, language + "_wiki"),
			"server": getattr(args, language + "_server"),
		}
	if config["en"] == config["fr"]:
		raise RuntimeError("Specify separate FR/EN configs or explicit wiki/server selectors")
	binding = {"mediawiki": str(mw), "config": config}
	plan_path = state_dir / "campaign.json"
	if plan_path.exists():
		plan = load(plan_path)
		if plan.get("binding") != binding and not (args.mode == "maintain-reviewed" and
			all(stable_binding_present(load(state_dir / (lang + ".json"))) for lang in languages)):
			raise RuntimeError("Campaign settings differ; use the original selectors")
	elif args.mode in ("migrate", "reconcile", "maintain", "maintain-reviewed", "assess", "transition", "rollback"):
		raise RuntimeError("Original campaign.json is required for migration, reconciliation or rollback")
	else:
		plan = {"binding": binding, "tokens": {language: secrets.token_hex(16) for language in languages},
			"databases": None}
		save(plan_path, plan)
	reviews = {}
	states = {}
	previous_reviews = {}
	targets = {}
	directions = {}
	intent = None
	if args.mode == "maintain-reviewed":
		if not isinstance(plan.get("databases"), dict) or set(plan["databases"]) != set(languages) or \
			not isinstance(plan.get("tokens"), dict) or set(plan["tokens"]) != set(languages):
			raise RuntimeError("Original bilingual installation plan required")
		reviews = reviewed_inputs(args, root, mw, state_dir, plan)
		states = {lang: load(state_dir / (lang + ".json")) for lang in languages}
		intent = pending_handoff(state_dir)
		if args.retain_review and intent is not None:
			raise RuntimeError("Retained review cannot run with a pending handoff")
		if intent is not None and mw == PRODUCTION_MW and os.environ.get("WD_FARM_DEPLOY_LOCK_MODE") != "exclusive":
			# An intent may have been staged while this launcher was waiting
			# for a shared lock. Retry on the next ordinary cron invocation.
			raise RuntimeError("Pending review handoff requires an exclusive deployment lock")
		if args.stage_review_handoff or args.bootstrap_review_handoff:
			targets = reviewed_inputs(args, root, mw, state_dir, plan, role="next_review")
		elif args.reviewed_checkpoint_seconds > 0:
			previous_reviews = reviewed_inputs(args, root, mw, state_dir, plan, role="previous_review")
			if intent is not None:
				if previous_reviews:
					raise RuntimeError("Do not mix explicit predecessors with a pending review handoff")
				previous_reviews, directions = recover_handoff(state_dir, reviews, plan, intent)
			elif args.select_review_handoff:
				raise RuntimeError("No pending review handoff to select")
			elif args.complete_review_handoff:
				# A crash after archiving and unlinking the intent must not
				# require reconstructing or restaging it. No pending state
				# means there is no handoff operation left to perform.
				print("HANDOFF=no-pending-intent", flush=True)
				return 0
			for language, (path, old) in previous_reviews.items():
				new_path, new = reviews[language]
				if path == new_path:
					raise RuntimeError("Predecessor and active review paths must differ")
				validate_handoff_pair(old, new, language)
			if args.complete_review_handoff and (len(set(directions.values())) != 1 or
				(intent.get("selection") is not None and set(directions.values()) != {intent["selection"]})):
				raise RuntimeError("Cannot complete a handoff before all active reviews match the selected direction")
	relation_only = (args.mode == "maintain-reviewed" and args.reviewed_checkpoint_seconds > 0 and
		intent is None and not previous_reviews and not (args.stage_review_handoff or args.bootstrap_review_handoff or
			args.select_review_handoff or args.complete_review_handoff or (args.deployment_hold_id and not args.retain_review)))
	stamp = datetime.datetime.now(datetime.timezone.utc).strftime("%Y%m%dT%H%M%SZ") + "-" + secrets.token_hex(3)
	reports_root = private_dir(state_dir / "maintenance-runs") if args.mode in ("maintain", "maintain-reviewed") else state_dir
	reports = private_dir(reports_root / stamp)
	summary = {"mode": args.mode, "coverage_certified": False, "readers_enabled": False, "wikis": {}}
	if args.deployment_hold_id is not None:
		summary["deployment_hold"] = True

	def invoke(language, mode, expected=None, phase=""):
		settings = config[language]
		env = os.environ.copy()
		env.update(MW_INSTALL_PATH=str(mw), WD_GRAPH_BASE_SETTINGS=settings["base"],
			WD_GRAPH_SERVER=settings["server"] or "")
		command = [php, str(root / "RunArgumentGraphCampaign.php"), "--conf", str(root / "ArgumentGraphSettings.php"),
			"--language", language, "--campaign-id", plan["tokens"][language], "--mode", mode]
		if settings["wiki"]:
			command.extend(["--wiki", settings["wiki"]])
		if settings["server"]:
			command.extend(["--server", settings["server"]])
		if expected:
			command.extend(["--expected-database", expected])
		if relation_only and mode in ("preflight", "maintain-reviewed"):
			command.append("--relation-only-maintenance")
		if ((mode == "preflight" and (relation_only or intent is not None or args.stage_review_handoff or args.bootstrap_review_handoff)) or
			(mode in ("preflight", "status") and stable_binding_present(states.get(language)))):
			command.append("--observe-review-installation")
		if mode == "run":
			command.extend(["--confirm", "install-experiment", "--state", str(state_dir / (language + ".json"))])
			if args.restart_scan:
				command.append("--restart-scan")
		elif mode == "migrate":
			command.extend(["--confirm", "migrate-experiment", "--state", str(state_dir / (language + ".json"))])
			if args.restart_scan:
				command.append("--restart-scan")
			pair = getattr(args, "resume_initialized_" + language)
			if pair is not None:
				command.extend(["--resume-initialized-runtime", pair])
		elif mode == "reconcile":
			command.extend(["--confirm", "reconcile-experiment", "--state", str(state_dir / (language + ".json"))])
			if args.verified_repair:
				command.append("--verified-repair")
			refresh = getattr(args, "refresh_" + language)
			if refresh is not None:
				command.extend(["--refresh-pages", refresh])
		elif mode == "maintain":
			command.extend(["--confirm", "maintain-experiment", "--state", str(state_dir / (language + ".json"))])
			for name in ("repair_rounds", "renew_limit", "renew_before", "experimental_checkpoint_seconds"):
				value = getattr(args, name)
				if value is not None:
					command.extend(["--" + name.replace("_", "-"), str(value)])
		elif mode == "maintain-reviewed":
			command.extend(["--confirm", "maintain-reviewed-graph" if (args.complete_review_handoff or args.select_review_handoff or args.bootstrap_review_handoff) else args.confirm,
				"--state", str(state_dir / (language + ".json")),
				"--reviewed-maintenance-file", str(reviews[language][0]),
				"--reviewed-checkpoint-seconds", str(args.reviewed_checkpoint_seconds)])
			if language in previous_reviews:
				command.extend(["--previous-reviewed-maintenance-file", str(previous_reviews[language][0])])
			for name in ("repair_rounds", "renew_limit", "renew_before"):
				value = getattr(args, name)
				if value is not None:
					command.extend(["--" + name.replace("_", "-"), str(value)])
		elif mode == "transition":
			command.extend(["--state", str(state_dir / (language + ".json"))])
			if args.sample_per_kind is not None:
				command.extend(["--sample-per-kind", str(args.sample_per_kind)])
			focus = getattr(args, "focus_" + language)
			if focus is not None:
				command.extend(["--transition-pages", focus])
		elif mode == "assess":
			command.extend(["--state", str(state_dir / (language + ".json"))])
			if args.assess_seconds is not None:
				command.extend(["--assess-seconds", str(args.assess_seconds)])
		elif mode == "rollback":
			command.extend(["--confirm", "rollback-experiment"])
		last = None
		relation_starts = []
		print("=== " + language + " / " + mode + " ===", flush=True)
		with (reports / (language + "-" + mode + phase + ".log")).open("x", encoding="utf-8") as raw, \
			(reports / (language + "-" + mode + phase + ".jsonl")).open("x", encoding="utf-8") as structured:
			# Preserve both locks across exec if the launcher is interrupted.
			process = subprocess.Popen(command, env=env, cwd=mw, stdout=subprocess.PIPE,
				stderr=subprocess.STDOUT, text=True, errors="replace", bufsize=1, pass_fds=inherited_fds)
			try:
				for line in process.stdout:
					raw.write(line)
					try:
						event = json.loads(line)
					except (ValueError, TypeError):
						continue
					if not isinstance(event, dict) or event.get("coverage_certified") is not False or \
						event.get("readers_enabled") is not False or "event" not in event:
						continue
					# Keep raw error output private; exclude arbitrary exception text from archive.
					event.pop("detail", None)
					structured.write(json.dumps(event, ensure_ascii=False) + "\n")
					structured.flush()
					last = event
					if args.retain_review and mode == "maintain-reviewed" and event["event"] == "reconciliation-start":
						relation_starts.append(event)
					print(json.dumps(event, ensure_ascii=False), flush=True)
				code = process.wait()
			except BaseException:
				process.terminate()
				process.wait()
				raise
		expected_event = {"status": "status", "preflight": "preflight", "run": "complete", "migrate": "migrated", "reconcile": "reconciled", "maintain": "maintained", "maintain-reviewed": "maintained", "assess": "assessed", "transition": "transition-probed", "rollback": "rolled-back"}[mode]
		if code or not last or last.get("event") != expected_event:
			raise RuntimeError(language + " " + mode + " stopped; see private log in " + str(reports))
		if args.retain_review and mode == "maintain-reviewed" and (len(relation_starts) != 1 or
			not relation_maintenance_matches(observations[language], relation_starts[0])):
			raise RuntimeError("Retained relation maintenance not attested: " + language)
		if mode == "run" and last.get("status") != "experimental-observations-match":
			raise RuntimeError(language + " did not complete experimental validation")
		return last

	try:
		preflight_mode = "status" if args.mode == "rollback" or (
			args.mode == "maintain-reviewed" and args.reviewed_checkpoint_seconds == 0) else "preflight"
		databases = {}
		observations = {}
		runtime_mismatches = set()
		isolated = (relation_only and args.deployment_hold_id is None and
			all(stable_binding_present(states.get(lang)) for lang in languages))
		for language in languages:
			try:
				result = invoke(language, preflight_mode)
				observations[language] = result
				databases[language] = result["database_sha256"]
				summary["wikis"][language] = {"preflight": True}
				if preflight_mode == "preflight" and result.get("ready") is not True:
					raise RuntimeError("Preflight not ready")
				if args.mode == "maintain-reviewed":
					review = reviews[language][1]
					if not reviewed_database_matches(review, result, states[language]):
						raise RuntimeError("Reviewed installation preflight differs for " + language)
					if (args.retain_review or isolated) and not reviewed_relation_matches(
							reviews[language][0], review, result, states[language]):
						raise RuntimeError("Retained relation preflight differs for " + language)
					if preflight_mode == "preflight" and not (relation_only and result.get("relation_only_maintenance") is True) and \
							not reviewed_runtime_matches(review, result):
						runtime_mismatches.add(language)
						summary["wikis"][language]["maintenance_status"] = "runtime-mismatch"
			except (RuntimeError, OSError, subprocess.SubprocessError, KeyError) as error:
				if not isolated:
					raise
				runtime_mismatches.add(language)
				summary["wikis"][language] = {"preflight": False, "maintenance_status": "preflight-blocked",
					"error_class": type(error).__name__}
		if len(databases) == 2 and databases["fr"] == databases["en"]:
			raise RuntimeError("FR and EN resolved to the same database")
		if plan["databases"] is not None and (args.mode != "maintain-reviewed" or
			not any(stable_binding_present(value) for value in states.values())) and plan["databases"] != databases:
			raise RuntimeError("Selected databases differ from original campaign")
		if args.mode in ("migrate", "reconcile", "maintain", "maintain-reviewed", "assess", "transition", "rollback") and plan["databases"] is None:
			raise RuntimeError("No previous installation preflight recorded")
		if plan["databases"] is None:
			plan["databases"] = databases
			save(plan_path, plan)
		if args.bootstrap_review_handoff:
			intent = bootstrap_handoff(state_dir, reviews, targets, plan, observations, intent)
		selection = args.select_review_handoff or (intent.get("selection") if intent else None)
		if (selection is not None and args.mode == "maintain-reviewed" and
			args.reviewed_checkpoint_seconds > 0 and not args.stage_review_handoff and not args.complete_review_handoff):
			selected = select_handoff(state_dir, reviews, intent, observations, selection,
				explicit=args.select_review_handoff is not None or args.bootstrap_review_handoff)
			if selected is not None:
				changed = selected != reviews
				reviews = selected
				previous_reviews, directions = recover_handoff(state_dir, reviews, plan, intent)
				if changed:
					# Verify newly loaded configuration in fresh PHP processes
					# before either SQL certificate can be published.
					for language in languages:
						result = invoke(language, "preflight", phase="-selected")
						path, review = reviews[language]
						if (result.get("ready") is not True or result.get("database_sha256") != databases[language] or
							not reviewed_runtime_matches(review, result) or not reviewed_installation_matches(review, result, states[language]) or
							(language in intent["wikis"] and not shared_review_matches(path, review, result))):
							raise RuntimeError("Selected review verification failed for " + language)
				for language in runtime_mismatches:
					summary["wikis"][language].pop("maintenance_status", None)
				runtime_mismatches.clear()
				summary["handoff_selection"] = selection
			else:
				summary["handoff_selection"] = "deferred"
		blocked = bool(runtime_mismatches)
		if args.stage_review_handoff:
			if blocked or any(not reviewed_installation_matches(review, observations[language], states[language])
				for language, (path, review) in reviews.items()):
				raise RuntimeError("Cannot stage a handoff from an incompatible active runtime or installation")
			prepare_handoff(state_dir, reviews, targets, plan)
			summary["status"] = "complete"
			summary["handoff"] = "staged"
			return 0
		if args.mode in ("run", "migrate", "reconcile", "maintain", "maintain-reviewed", "assess", "transition", "rollback"):
			for language in languages:
				if language in runtime_mismatches:
					continue
				try:
					result = invoke(language, args.mode, databases[language])
				except (RuntimeError, OSError, subprocess.SubprocessError) as error:
					if args.mode not in ("maintain", "maintain-reviewed", "assess", "transition"):
						raise
					summary["wikis"][language][{"maintain": "maintenance_status", "maintain-reviewed": "maintenance_status", "assess": "assessment_status",
						"transition": "transition_status"}[args.mode]] = "stopped"
					summary["wikis"][language]["error_class"] = type(error).__name__
					blocked = True
					continue
				summary["wikis"][language][args.mode] = True
				if args.mode in ("maintain", "maintain-reviewed"):
					status = result.get("status")
					if status not in ("idle", "processed", "pending", "blocked"):
						raise RuntimeError("Unexpected maintenance status")
					summary["wikis"][language]["maintenance_status"] = status
					if args.experimental_checkpoint_seconds is not None:
						seal = result.get("experimental_checkpoint")
						if not isinstance(seal, dict) or seal.get("status") not in ("checkpoint-written", "blocked", "absent", "revoked"):
							raise RuntimeError("Unexpected experimental checkpoint status")
						summary["wikis"][language]["experimental_checkpoint_status"] = seal["status"]
						blocked |= seal["status"] == "blocked"
					if args.mode == "maintain-reviewed":
						seal = result.get("reviewed_maintenance_checkpoint")
						allowed = ("absent", "revoked") if args.reviewed_checkpoint_seconds == 0 else ("checkpoint-written", "blocked")
						if not isinstance(seal, dict) or seal.get("status") not in allowed:
							raise RuntimeError("Unexpected reviewed maintenance checkpoint status")
						summary["wikis"][language]["reviewed_maintenance_checkpoint_status"] = seal["status"]
						blocked |= seal["status"] == "blocked" or status not in ("idle", "processed")
					blocked |= status == "blocked"
				if args.mode == "transition":
					status = result.get("status")
					if status not in ("sample-observed", "sample-discrepancies", "blocked") or \
						result.get("runtime_rebound") is not False or result.get("checkpoint_written") is not False:
						raise RuntimeError("Unexpected transition diagnostic")
					summary["wikis"][language]["transition_status"] = status
					blocked |= status != "sample-observed"
				if args.mode == "assess":
					status = result.get("status")
					if status not in ("observed-clean", "blocked") or result.get("checkpoint_written") is not False:
						raise RuntimeError("Unexpected checkpoint assessment")
					summary["wikis"][language]["assessment_status"] = status
					blocked |= status == "blocked"
				if args.mode == "migrate":
					status = result.get("status")
					if status not in ("experimental-migration-observed", "experimental-migration-blocked"):
						raise RuntimeError("Unexpected migration status")
					summary["wikis"][language]["migration_status"] = status
					if status == "experimental-migration-blocked":
						blocked = True
						break
				if args.mode == "reconcile":
					status = result.get("status")
					if status not in ("experimental-reconciliation-observed", "experimental-reconciliation-blocked"):
						raise RuntimeError("Unexpected reconciliation status")
					summary["wikis"][language]["reconciliation_status"] = status
					blocked |= status == "experimental-reconciliation-blocked"
		if args.complete_review_handoff and not blocked:
			# Archive the durable intent only after both reviewed passes
			# have succeeded. Snapshots remain available for explicit rollback.
			archive_dir = private_dir(state_dir / "completed-review-handoffs")
			receipt = {"intent": intent, "directions": directions}
			digest = hashlib.sha256(json.dumps(receipt, sort_keys=True).encode("utf-8")).hexdigest()
			receipt_path = archive_dir / (digest + ".json")
			if receipt_path.exists() or receipt_path.is_symlink():
				if load(receipt_path) != receipt:
					raise RuntimeError("Completed handoff receipt differs")
			else:
				save(receipt_path, receipt)
			(state_dir / HANDOFF_FILE).unlink()
			fd = os.open(state_dir, os.O_RDONLY | os.O_DIRECTORY)
			try:
				os.fsync(fd)
			finally:
				os.close(fd)
			summary["handoff"] = "completed"
		elif directions:
			summary["handoff_directions"] = directions
		summary["status"] = "blocked" if blocked else "complete"
		return 1 if blocked else 0
	except BaseException as error:
		summary["status"] = "stopped"
		summary["error_class"] = type(error).__name__
		raise
	finally:
		save(reports / "summary.json", summary)
		archive = reports_root / ("report-" + stamp + ".zip")
		with zipfile.ZipFile(archive, "x", compression=zipfile.ZIP_DEFLATED) as output:
			for file in sorted(reports.iterdir()):
				if file.suffix in (".json", ".jsonl"):
					output.write(file, file.name)
		print("REPORT=" + str(archive), flush=True)
		print("PRIVATE_LOGS=" + str(reports), flush=True)
		if args.mode in ("maintain", "maintain-reviewed"):
			# Retain a bounded history in this dedicated private directory only.
			# Never delete campaign state, or historical migration reports.
			runs = sorted(path for path in reports_root.iterdir() if
				re.fullmatch(r"[0-9]{8}T[0-9]{6}Z-[0-9a-f]{6}", path.name) and
				path.is_dir() and not path.is_symlink())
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
