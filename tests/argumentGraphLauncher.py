#!/usr/bin/env python3
"""Exercise bilingual orchestration without any SQL or live wiki."""
import json
import os
import runpy
import shutil
from pathlib import Path
import subprocess
import sys
import tempfile
import time
import zipfile

LAUNCHER = Path(__file__).resolve().parents[1] / "maintenance/runArgumentGraphCampaign.py"

# Exercise the exact common guard, including the sole supported capture
# migration and negative evidence. The MariaDB companion test supplies
# the actual independently observed trigger proof.
def capture_binding_regression():
	f = runpy.run_path(str(LAUNCHER))["reviewed_installation_matches"]
	review = {"schema_sha256": {"schema": "a" * 64}, "capture_sha256": "b" * 64}
	installed = {"schema_sha256": review["schema_sha256"], "capture_sha256": "c" * 64,
		"checkpoint_state": "published"}
	capture = {"status": "metadata-match", "expected_triggers": 21, "matched_triggers": 21,
		"touch_aware": True, "metadata_sha256": "c" * 64, "previous_touch_capture_sha256": "b" * 64}
	row = {"reviewed_installation": installed, "capture": capture}
	assert f(review, row)
	assert f(review, {"reviewed_installation": installed | {"capture_sha256": "b" * 64}})
	assert not f(review, {"reviewed_installation": installed})
	for key, value in (("status", "metadata-different"), ("expected_triggers", 20),
		("matched_triggers", 20), ("touch_aware", False), ("metadata_sha256", "d" * 64),
		("previous_touch_capture_sha256", "d" * 64)):
		assert not f(review, row | {"capture": capture | {key: value}}), key
	assert not f(review, row | {"reviewed_installation": installed | {"checkpoint_state": "inconsistent"}})
	assert not f(review, row | {"reviewed_installation": installed | {"schema_sha256": {}}})
	print("WD_GRAPH_CAPTURE_BINDING=PASS")


capture_binding_regression()


def relation_binding_regression():
	f = runpy.run_path(str(LAUNCHER))
	schema = {name: "a" * 64 for name in ("wk_argument_graph_change",
		"wk_argument_graph_edge", "wk_argument_graph_page")}
	saved = {"format": "relation-binding-v1", "owner_sha256": "b" * 64,
		"schema_sha256": schema, "capture_sha256": "c" * 64,
		"continuity_sha256": "d" * 64, "epoch_floor": 12}
	state = {"relation_binding": saved}
	capture = {"status": "metadata-match", "expected_triggers": 21,
		"matched_triggers": 21, "relation_metadata_sha256": "c" * 64,
		"metadata_sha256": "e" * 64, "legacy_server_previous_touch_capture_sha256": "f" * 64}
	row = {"ready": True, "foreign_tables": [], "relation_owner_sha256": "b" * 64,
		"relation_schema_sha256": schema, "relation_continuity_sha256": "d" * 64,
		"relation_epoch": 13, "capture": capture, "database_sha256": "0" * 64,
		"legacy_server_database_sha256": "1" * 64,
		"reviewed_installation": {"checkpoint_state": "published", "schema_sha256": schema}}
	review = {"database_sha256": "1" * 64, "capture_sha256": "f" * 64, "schema_sha256": schema}
	assert f["legacy_migration_matches"](review, row)
	assert not f["legacy_migration_matches"](review, row | {"legacy_server_database_sha256": "2" * 64})
	assert f["reviewed_installation_matches"](review, row, state)
	assert f["reviewed_database_matches"](review, row | {"database_sha256": "2" * 64}, state)
	assert f["relation_binding_matches"](state, row | {"capture": capture | {"metadata_sha256": "3" * 64}})
	for key, value in (("foreign_tables", ["foreign"]), ("relation_schema_sha256", {}),
		("relation_owner_sha256", "9" * 64), ("relation_continuity_sha256", "9" * 64),
		("relation_epoch", 11), ("capture", capture | {"matched_triggers": 20}),
		("capture", capture | {"relation_metadata_sha256": "9" * 64})):
		assert not f["relation_binding_matches"](state, row | {key: value}), key
	assert not f["reviewed_installation_matches"](review, row, {"relation_binding": None})
	print("WD_GRAPH_RELATION_BINDING=PASS")


relation_binding_regression()

FAKE = """#!{python}
import hashlib, json, os, sys, time
from pathlib import Path
if sys.argv[1] == '-r':
	sys.exit(0)
def option(name):
	return sys.argv[sys.argv.index(name)+1]
language = option('--language')
mode = option('--mode')
with open(os.environ['FAKE_TRACE'], 'a') as log:
	log.write(language + ' ' + mode + '\\n')
rendezvous = os.environ.get('FAKE_PREFLIGHT_RENDEZVOUS')
if rendezvous:
	root = Path(rendezvous)
	if mode == 'preflight':
		(root / (language + '-started')).touch(exist_ok=False)
		deadline = time.monotonic() + 5
		while not all((root / (lang + '-started')).exists() for lang in ('fr', 'en')):
			if time.monotonic() >= deadline:
				raise RuntimeError('Read-only preflights did not overlap')
			time.sleep(0.01)
		# Deliberately keep the peer alive after an injected failure.
		if os.environ.get('FAKE_FAILURE') == language + ' ' + mode:
			(root / (language + '-finished')).touch(exist_ok=False)
			sys.exit(4)
		time.sleep(0.05)
	elif mode == 'maintain-reviewed':
		assert all((root / (lang + '-finished')).exists() for lang in ('fr', 'en'))
		(root / (language + '-writer')).touch(exist_ok=False)
if os.environ.get('FAKE_FAILURE') == language + ' ' + mode:
	sys.exit(4)
database = ('a' if language == 'en' else 'b') * 64
if os.environ.get('FAKE_SAME') == '1':
	database = 'a' * 64
if mode in ('run', 'migrate', 'reconcile', 'maintain', 'rollback'):
	assert option('--expected-database') == database
	assert option('--confirm') == {{'run':'install-experiment','migrate':'migrate-experiment','reconcile':'reconcile-experiment','maintain':'maintain-experiment','rollback':'rollback-experiment'}}[mode]
if mode == 'maintain-reviewed':
	assert option('--expected-database') == database
	seconds = os.environ.get('FAKE_REVIEWED_SECONDS', '120')
	assert option('--reviewed-checkpoint-seconds') == seconds
	recover = os.environ.get('FAKE_QUARANTINE_LANGUAGE')
	observe = os.environ.get('FAKE_OBSERVATION_MAINTENANCE') == '1' or bool(recover)
	assert ('--maintain-dependency-observation' in sys.argv) == observe
	assert ('--recover-quarantine' in sys.argv) == bool(recover)
	assert option('--confirm') == ('recover-reviewed-graph-quarantine' if recover else
		'revoke-reviewed-graph' if seconds == '0' else
		'maintain-reviewed-graph-observation' if observe else 'maintain-reviewed-graph')
	if recover:
		assert language == recover
		assert option('--quarantine-inventory-limit') == '100'
		if os.environ.get('FAKE_QUARANTINE_TIMEOUT') == '1':
			time.sleep(10)
	assert Path(option('--reviewed-maintenance-file')).name == language + '-review.json'
	previous = os.environ.get('FAKE_PREVIOUS_' + language.upper())
	assert ('--previous-reviewed-maintenance-file' in sys.argv) == (previous is not None)
	if previous:
		name = Path(option('--previous-reviewed-maintenance-file')).name
		assert name == previous or (previous == 'snapshot' and name.startswith(language + '-'))
	assert '--experimental-checkpoint-seconds' not in sys.argv
	if seconds == '0' or recover:
		assert '--repair-rounds' not in sys.argv and '--renew-limit' not in sys.argv and '--renew-before' not in sys.argv
	else:
		assert option('--repair-rounds') == '2'
		assert option('--renew-limit') == '20'
		assert option('--renew-before') == '600'
if mode == 'dependency-observation':
	assert option('--expected-database') == database
	action = os.environ.get('FAKE_OBSERVATION_ACTION', 'status')
	assert option('--dependency-observation-action') == action
	assert option('--confirm') == 'dependency-observation-' + action
	assert Path(option('--reviewed-maintenance-file')).name == language + '-review.json'
	assert '--reviewed-checkpoint-seconds' not in sys.argv
	if action == 'step':
		assert option('--dependency-observation-limit') == '25'
	else:
		assert '--dependency-observation-limit' not in sys.argv
if mode == 'transition':
	assert option('--expected-database') == database
	focus = os.environ.get('FAKE_FOCUS_' + language.upper())
	if focus:
		assert option('--transition-pages') == focus
		assert '--sample-per-kind' not in sys.argv
	else:
		assert option('--sample-per-kind') == '8'
		assert '--transition-pages' not in sys.argv
	assert '--confirm' not in sys.argv
if mode == 'assess':
	assert option('--expected-database') == database
	assert option('--assess-seconds') == '120'
	assert '--confirm' not in sys.argv
if mode == 'maintain':
	seal = os.environ.get('FAKE_SEAL')
	assert ('--experimental-checkpoint-seconds' in sys.argv) == (seal is not None)
	if seal is not None:
		assert option('--experimental-checkpoint-seconds') == seal
	if seal == '0':
		assert '--repair-rounds' not in sys.argv and '--renew-limit' not in sys.argv
	else:
		assert option('--repair-rounds') == '2'
		assert option('--renew-limit') == '20'
		assert option('--renew-before') == os.environ.get('FAKE_WINDOW', '600')
if mode == 'migrate':
	assert ('--restart-scan' in sys.argv) == (os.environ.get('FAKE_RESTART') == '1')
	pair = os.environ.get('FAKE_INITIALIZED') if language == 'en' else None
	assert ('--resume-initialized-runtime' in sys.argv) == (pair is not None)
	if pair is not None:
		assert option('--resume-initialized-runtime') == pair
if mode == 'reconcile':
	assert ('--verified-repair' in sys.argv) == (os.environ.get('FAKE_VERIFIED') == '1')
if os.environ.get('FAKE_REFRESH') and mode == 'reconcile':
	if language == 'fr':
		assert option('--refresh-pages') == os.environ['FAKE_REFRESH']
	else:
		assert '--refresh-pages' not in sys.argv
assert os.environ['WD_GRAPH_SERVER'] == language + '.example.test'
assert Path(os.environ['WD_GRAPH_BASE_SETTINGS']).name == 'LocalSettings.php'
event = dict(event={{'status':'status','preflight':'preflight','run':'complete','migrate':'migrated','reconcile':'reconciled','maintain':'maintained','maintain-reviewed':'maintained','assess':'assessed','transition':'transition-probed','dependency-observation':'dependency-observation','rollback':'rolled-back'}}[mode],
	coverage_certified=False,readers_enabled=False,database_sha256=database,
	ready=True,status=('experimental-reconciliation-blocked' if os.environ.get('FAKE_BLOCKED') == language else 'experimental-reconciliation-observed') if mode == 'reconcile' else ('experimental-migration-blocked' if os.environ.get('FAKE_BLOCKED') == language else 'experimental-migration-observed') if mode == 'migrate' else 'experimental-observations-match')
if mode == 'preflight':
	event['runtime_sha256'] = ('f' if os.environ.get('FAKE_DRIFT') == language else 'd') * 64
	event['maintenance_compatibility_sha256'] = ('f' if os.environ.get('FAKE_COMPAT_DRIFT') == language else '7') * 64
	if '--relation-only-maintenance' in sys.argv and os.environ.get('FAKE_RELATION_ONLY'):
		event['relation_only_maintenance'] = True
		# An ordinary semantic preflight need not compute runtime digests.
		event.pop('runtime_sha256')
		event.pop('maintenance_compatibility_sha256')
	if '--observe-review-installation' in sys.argv:
		event['reviewed_installation'] = dict(
			schema_sha256=dict.fromkeys(('wk_argument_graph_change','wk_argument_graph_edge','wk_argument_graph_page'),
				('f' if os.environ.get('FAKE_SCHEMA_DRIFT') == language else 'e') * 64),
			capture_sha256='b' * 64, checkpoint_state='published' if os.environ.get('FAKE_PUBLISHED') == language else 'unsealed')
	shared = os.environ.get('FAKE_SHARED_REVIEW_DIR')
	if shared and os.environ.get('FAKE_WRONG_SOURCE') != language:
		path = Path(shared) / (language + '-review.json')
		review = json.loads(path.read_text())
		event['configured_review_source_sha256'] = hashlib.sha256(os.fsencode(str(path))).hexdigest()
		event['configured_review_descriptor_sha256'] = hashlib.sha256(
			json.dumps(review,sort_keys=True,separators=(',',':')).encode('ascii')).hexdigest()
if mode == 'maintain-reviewed' and '--relation-only-maintenance' in sys.argv and os.environ.get('FAKE_RELATION_ONLY'):
	print(json.dumps(dict(event='reconciliation-start', coverage_certified=False, readers_enabled=False,
		relation_only_maintenance=os.environ.get('FAKE_MISSING_RELATION_START') != language,
		reviewed_maintenance=True, previous_scan_complete=True, metadata_sha256='b' * 64)))
if mode == 'maintain-reviewed':
	event['status'] = 'blocked' if os.environ.get('FAKE_BLOCKED') == language else 'idle'
	event['reviewed_maintenance_checkpoint'] = {{'status': 'revoked' if os.environ.get('FAKE_REVIEWED_SECONDS') == '0' else
		('blocked' if event['status'] == 'blocked' else 'checkpoint-written')}}
if mode == 'maintain-reviewed' and os.environ.get('FAKE_QUARANTINE_LANGUAGE'):
	seal = dict(status='quarantine-recovered',reason=None,checkpoint_written=True,acknowledged=3,coverage_certified=False)
	if os.environ.get('FAKE_QUARANTINE_INVALID') == '1':
		seal['acknowledged'] = 0
	event.update(status='processed',reason=None,checkpoint_written=True,full_validation_performed=True,
		journal_pending_observed=False,global_pending_observed=False,pending_count_after_observed=0,
		acknowledged=3,processed_sources=2,reviewed_maintenance_checkpoint=seal,quarantine_publication=seal,
		quarantine_repair=dict(status='quarantine-candidates-repaired',processed_sources=2,
			publication_authorized=False,coverage_certified=False))
if mode == 'maintain-reviewed' and os.environ.get('FAKE_OBSERVATION_MAINTENANCE') == '1':
	event['dependency_observation'] = dict(format='dependency-observation-v1', authoritative=False, readers_enabled=False,
		indexed_chunks=1, generation_matches_observed=True)
if mode == 'dependency-observation':
	event.update(format='dependency-observation-v1', action=option('--dependency-observation-action'),
		authoritative=False, readers_enabled=False, ready=True, conflicts=[], generation_matches_observed=True)
	if action == 'audit':
		outcome = os.environ.get('FAKE_AUDIT_RESULT', 'matching') if language == 'fr' else 'matching'
		event['detail'] = dict(status='matching', expected=7, actual=7, missing=0, extra=0, private_witness='must-not-leak')
		if outcome == 'different':
			event['detail'].update(status='different', missing=1, extra=1)
		elif outcome == 'unavailable':
			event['detail'] = dict(status='unavailable', reason='index-generation-unavailable')
		elif outcome == 'stale':
			event['generation_matches_observed'] = False
		elif outcome == 'missing-count':
			del event['detail']['expected']
		elif outcome == 'invalid-count':
			event['detail']['missing'] = False
		elif outcome == 'inconsistent':
			event['detail']['actual'] = 8
		elif outcome == 'unknown':
			event['detail']['status'] = 'unknown'
		elif outcome == 'missing-detail':
			del event['detail']
		elif outcome in ('capacity', 'over-capacity'):
			rows = 300000 if outcome == 'capacity' else 300001
			event['detail'].update(expected=rows, actual=rows)
	if action == 'compare':
		event['detail'] = dict(status='matching', cases=2, matching_cases=2, scan_us=80,
			index_us=10, scanned_states=20, scanned_edges=30, matched_rows=4, private_witness='must-not-leak')
		outcome = os.environ.get('FAKE_COMPARISON_RESULT', 'matching') if language == 'fr' else 'matching'
		if outcome == 'different':
			event['detail'].update(status='different', matching_cases=1)
		elif outcome == 'missing-count':
			del event['detail']['scan_us']
		elif outcome == 'stale':
			event['generation_matches_observed'] = False
		elif outcome == 'bad-budget':
			event['detail'].update(cases=9, matching_cases=9)
	if action == 'recheck':
		outcome = os.environ.get('FAKE_RECHECK_RESULT', 'auditing') if language == 'fr' else 'current'
		event['detail'] = dict(status=outcome, rows=7, checked=0)
		event['build'] = None
		if outcome != 'current':
			event['generation_matches_observed'] = False
			event['build'] = dict(phase='audit', epoch_matches_observed=True, rows=7, checked=0)
		if outcome == 'unavailable':
			event['detail'] = dict(status='unavailable', reason='recheck-incomplete-fill')
		elif outcome == 'stale':
			event['detail']['status'] = 'auditing'
			event['build']['epoch_matches_observed'] = False
		elif outcome == 'premature':
			event['detail']['status'] = 'auditing'
			event['build']['checked'] = 1
			event['detail']['checked'] = 1
		elif outcome in ('capacity', 'over-capacity'):
			rows = 300000 if outcome == 'capacity' else 300001
			event['detail'].update(status='auditing', rows=rows)
			event['build']['rows'] = rows
	if action.startswith('seal-'):
		outcome = os.environ.get('FAKE_DEPENDENCY_SEAL_RESULT', 'ok') if language == 'fr' else 'ok'
		status = {{'seal-install': 'installed', 'seal-audit': 'sealed', 'seal-rollback': 'removed'}}[action]
		event['detail'] = dict(status=status, rows=7)
		event['seal'] = dict(storage='absent' if status == 'removed' else 'owned',
			ready=status != 'removed', conflict=False, matched_triggers=0 if status == 'removed' else 15,
			planner_current=status == 'sealed')
		if outcome == 'unavailable':
			event['detail']['status'] = 'unavailable'
		elif outcome == 'missing':
			del event['seal']
		elif outcome == 'conflict':
			event['seal']['conflict'] = True
		elif outcome == 'not-current':
			event['seal']['planner_current'] = False
		elif outcome == 'missing-trigger':
			event['seal']['matched_triggers'] = 14
	if action.startswith('scope-'):
		outcome = os.environ.get('FAKE_SCOPED_PUBLICATION_RESULT', 'ok') if language == 'fr' else 'ok'
		status = 'installed' if action == 'scope-install' else 'removed'
		event['detail'] = dict(status=status)
		event['scope_storage'] = 'owned' if status == 'installed' else 'absent'
		event['seal'] = dict(ready=True)
		if outcome == 'unavailable':
			event['detail']['status'] = 'unavailable'
		elif outcome == 'missing':
			del event['scope_storage']
		elif outcome == 'conflict':
			event['scope_storage'] = 'conflict'
		elif outcome == 'no-seal':
			event['seal']['ready'] = False
if mode == 'maintain':
	event['status'] = 'blocked' if os.environ.get('FAKE_BLOCKED') == language else 'idle'
	if os.environ.get('FAKE_SEAL') is not None:
		event['experimental_checkpoint'] = {{'status': 'revoked' if os.environ['FAKE_SEAL'] == '0' else
			('blocked' if event['status'] == 'blocked' else 'checkpoint-written')}}
if mode == 'assess':
	event['status'] = 'blocked' if os.environ.get('FAKE_BLOCKED') == language else 'observed-clean'
	event['checkpoint_written'] = False
if mode == 'transition':
	event['status'] = 'blocked' if os.environ.get('FAKE_BLOCKED') == language else 'sample-observed'
	event['runtime_rebound'] = False
	event['checkpoint_written'] = False
print(json.dumps(event))
if rendezvous and mode == 'preflight':
	(root / (language + '-finished')).touch(exist_ok=False)
"""
with tempfile.TemporaryDirectory() as temporary:
	root = Path(temporary)
	mw = root / "mw"
	(mw / "maintenance").mkdir(parents=True)
	(mw / "vendor").mkdir()
	for f in ("maintenance/Maintenance.php", "vendor/autoload.php", "LocalSettings.php"):
		(mw / f).touch()
	fake = root / "php"
	fake.write_text(FAKE.format(python=sys.executable))
	fake.chmod(0o700)
	trace = root / "trace"
	env = os.environ | {"FAKE_TRACE": str(trace)}
	def invoke(directory, *args, extra=None, ok=True, launcher=LAUNCHER):
		command = [sys.executable, str(launcher), "--mediawiki", str(mw), "--directory", str(directory),
			"--php", str(fake), "--en-server", "en.example.test", "--fr-server", "fr.example.test", *args]
		result = subprocess.run(command, env=env | (extra or {}), capture_output=True, text=True)
		assert (result.returncode == 0) == ok, (result.stdout, result.stderr)
		return result
	def calls():
		text = trace.read_text().splitlines() if trace.exists() else []
		trace.write_text("")
		return text
	directory = root / "campaign"
	invoke(directory, "--mode", "run", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "run", "--confirm", "install-experiment",
		extra={"FAKE_FAILURE":"fr preflight"}, ok=False)
	assert calls() == ["en preflight", "fr preflight"]
	invoke(directory, "--mode", "run", "--confirm", "install-experiment",
		extra={"FAKE_SAME":"1"}, ok=False)
	assert calls() == ["en preflight", "fr preflight"]
	invoke(directory, "--mode", "run", "--confirm", "install-experiment",
		extra={"FAKE_FAILURE":"en run"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en run"]
	plan = json.loads((directory / "campaign.json").read_text())
	invoke(directory, "--mode", "run", "--confirm", "install-experiment")
	assert calls() == ["en preflight", "fr preflight", "en run", "fr run"]
	assert json.loads((directory / "campaign.json").read_text()) == plan
	invoke(directory, "--mode", "reconcile", "--confirm", "reconcile-experiment",
		extra={"FAKE_BLOCKED":"fr"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en reconcile", "fr reconcile"]
	invoke(directory, "--mode", "status", "--verified-repair", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "reconcile", "--confirm", "reconcile-experiment", "--verified-repair",
		extra={"FAKE_VERIFIED":"1"})
	assert calls() == ["en preflight", "fr preflight", "en reconcile", "fr reconcile"]
	assert json.loads((directory / "campaign.json").read_text()) == plan
	invoke(directory, "--mode", "status", "--refresh-fr", "1", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "reconcile", "--confirm", "reconcile-experiment", "--refresh-fr", "1,0", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "reconcile", "--confirm", "reconcile-experiment", "--refresh-fr", "28177,38462",
		extra={"FAKE_REFRESH":"28177,38462"})
	assert calls() == ["en preflight", "fr preflight", "en reconcile", "fr reconcile"]
	invoke(directory, "--mode", "migrate", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "migrate", "--confirm", "migrate-experiment",
		extra={"FAKE_BLOCKED":"en"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en migrate"]
	invoke(directory, "--mode", "reconcile", "--confirm", "reconcile-experiment", "--restart-scan", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "migrate", "--confirm", "migrate-experiment", "--restart-scan",
		extra={"FAKE_RESTART":"1"})
	assert calls() == ["en preflight", "fr preflight", "en migrate", "fr migrate"]
	invoke(directory, "--mode", "migrate", "--confirm", "migrate-experiment")
	assert calls() == ["en preflight", "fr preflight", "en migrate", "fr migrate"]
	assert json.loads((directory / "campaign.json").read_text()) == plan
	pair = "c" * 64 + ":" + "d" * 64
	invoke(directory, "--mode", "migrate", "--confirm", "migrate-experiment",
		"--resume-initialized-en", pair, "--restart-scan", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "reconcile", "--confirm", "reconcile-experiment",
		"--resume-initialized-en", pair, ok=False)
	assert calls() == []
	invoke(directory, "--mode", "migrate", "--confirm", "migrate-experiment",
		"--resume-initialized-en", "c" * 64 + ":" + "c" * 64, ok=False)
	assert calls() == []
	invoke(directory, "--mode", "migrate", "--confirm", "migrate-experiment",
		"--resume-initialized-en", pair, extra={"FAKE_INITIALIZED": pair})
	assert calls() == ["en preflight", "fr preflight", "en migrate", "fr migrate"]
	invoke(directory, "--mode", "maintain", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "maintain", "--confirm", "maintain-experiment", "--renew-limit", "101", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "reconcile", "--confirm", "reconcile-experiment", "--renew-limit", "20", ok=False)
	assert calls() == []
	maintain = ("--mode", "maintain", "--confirm", "maintain-experiment", "--repair-rounds", "2",
		"--renew-limit", "20", "--renew-before", "600")
	invoke(directory, *maintain)
	assert calls() == ["en preflight", "fr preflight", "en maintain", "fr maintain"]
	invoke(directory, *maintain, extra={"FAKE_BLOCKED":"en"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en maintain", "fr maintain"]
	invoke(directory, *maintain, extra={"FAKE_FAILURE":"en maintain"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en maintain", "fr maintain"]
	assert json.loads((directory / "campaign.json").read_text()) == plan
	assert len(list((directory / "maintenance-runs").glob("report-*.zip"))) == 3
	invoke(directory, "--mode", "maintain", "--confirm", "maintain-experiment",
		"--renew-before", "1209601", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "maintain", "--confirm", "maintain-experiment", "--repair-rounds", "2",
		"--renew-limit", "20", "--renew-before", "604800", extra={"FAKE_WINDOW":"604800"})
	assert calls() == ["en preflight", "fr preflight", "en maintain", "fr maintain"]
	invoke(directory, "--mode", "assess", "--experimental-checkpoint-seconds", "120", ok=False)
	assert calls() == []
	invoke(directory, *maintain, "--experimental-checkpoint-seconds", "0", ok=False)
	assert calls() == []
	invoke(directory, *maintain, "--experimental-checkpoint-seconds", "3601", ok=False)
	assert calls() == []
	invoke(directory, *maintain, "--experimental-checkpoint-seconds", "120", extra={"FAKE_SEAL":"120"})
	assert calls() == ["en preflight", "fr preflight", "en maintain", "fr maintain"]
	invoke(directory, *maintain, "--experimental-checkpoint-seconds", "120",
		extra={"FAKE_SEAL":"120", "FAKE_BLOCKED":"fr"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en maintain", "fr maintain"]
	invoke(directory, "--mode", "maintain", "--confirm", "maintain-experiment",
		"--experimental-checkpoint-seconds", "0", extra={"FAKE_SEAL":"0"})
	assert calls() == ["en preflight", "fr preflight", "en maintain", "fr maintain"]
	invoke(directory, "--mode", "assess", "--assess-seconds", "0", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "status", "--assess-seconds", "120", ok=False)
	assert calls() == []
	assess = ("--mode", "assess", "--assess-seconds", "120")
	invoke(directory, *assess)
	assert calls() == ["en preflight", "fr preflight", "en assess", "fr assess"]
	invoke(directory, *assess, extra={"FAKE_BLOCKED":"en"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en assess", "fr assess"]
	invoke(directory, *assess, extra={"FAKE_FAILURE":"en assess"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en assess", "fr assess"]
	assert json.loads((directory / "campaign.json").read_text()) == plan
	invoke(directory, "--mode", "status", "--sample-per-kind", "8", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "transition", "--sample-per-kind", "31", ok=False)
	assert calls() == []
	transition = ("--mode", "transition", "--sample-per-kind", "8")
	invoke(directory, *transition)
	assert calls() == ["en preflight", "fr preflight", "en transition", "fr transition"]
	invoke(directory, *transition, extra={"FAKE_BLOCKED":"fr"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en transition", "fr transition"]
	assert json.loads((directory / "campaign.json").read_text()) == plan
	invoke(directory, "--mode", "transition", "--focus-en", "9424", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "transition", "--focus-en", "9424", "--focus-fr", "11763,11763", ok=False)
	assert calls() == []
	invoke(directory, "--mode", "transition", "--focus-en", "9424", "--focus-fr", "11763,15660",
		extra={"FAKE_FOCUS_EN":"9424", "FAKE_FOCUS_FR":"11763,15660"})
	assert calls() == ["en preflight", "fr preflight", "en transition", "fr transition"]
	# Reviewed maintenance is only available from the deployed launcher.
	deployed = mw / "extensions/Wikidebates/maintenance"
	deployed.mkdir(parents=True)
	reviewed_launcher = deployed / LAUNCHER.name
	shutil.copyfile(LAUNCHER, reviewed_launcher)
	observation_launcher = deployed / "runArgumentGraphDependencyObservation.py"
	shutil.copyfile(LAUNCHER.with_name(observation_launcher.name), observation_launcher)
	# Exercise the exact production lock wiring with a private test root and
	# a fixture for the separately tested Farm helper.
	lock_helper = runpy.run_path(str(LAUNCHER))["reviewed_deployment_lock"]
	wrapper = mw / "maintenance/withFarmDeploymentLock.py"
	wrapper.write_text("from pathlib import Path\nimport os\nLOCK_DIR = Path(__file__).parent\n"
		"def validate_inherited_lock(directory, value, mode):\n"
		"\tassert mode == 'exclusive'\n\tfd = int(value)\n\tos.fstat(fd)\n\treturn fd\n")
	saved_env = {name: os.environ.pop(name, None) for name in
		("WD_FARM_DEPLOY_LOCK_FD", "WD_FARM_DEPLOY_LOCK_MODE")}
	commands = []
	try:
		assert lock_helper(mw, deployed, "status", production_root=mw) == ()
		assert lock_helper(mw, deployed, "maintain-reviewed") == ()
		try:
			lock_helper(mw, deployed, "maintain-reviewed", production_root=mw,
				execute=lambda executable, command: commands.append((executable, command)))
		except RuntimeError as error:
			assert "did not exec" in str(error)
		else:
			raise AssertionError("Expected exec boundary")
		assert len(commands) == 1 and commands[0][1][1:6] == [
			str(wrapper), "--shared", "--", sys.executable, str(reviewed_launcher)]
		fd = os.open(wrapper, os.O_RDONLY)
		try:
			os.environ["WD_FARM_DEPLOY_LOCK_FD"] = str(fd)
			try:
				lock_helper(mw, deployed, "maintain-reviewed", production_root=mw)
			except RuntimeError as error:
				assert "Incomplete inherited" in str(error)
			else:
				raise AssertionError("Incomplete lock must refuse")
			os.environ["WD_FARM_DEPLOY_LOCK_MODE"] = "exclusive"
			assert lock_helper(mw, deployed, "maintain-reviewed", production_root=mw) == (fd,)
			# The companion reuses the native reviewed lock, not a new lock protocol.
		finally:
			os.close(fd)
	finally:
		for name, value in saved_env.items():
			os.environ.pop(name, None)
			if value is not None:
				os.environ[name] = value
	schema = dict.fromkeys(("wk_argument_graph_change", "wk_argument_graph_edge", "wk_argument_graph_page"), "e" * 64)
	originals = {}
	for language in ("en", "fr"):
		state = dict(language=language, campaign_id=plan["tokens"][language],
			database_sha256=plan["databases"][language], capture_sha256="b" * 64,
			schema_sha256=schema, runtime_sha256="c" * 64, migration="verified-refresh-v1",
			scan_complete=True, after=100, through=100)
		review = {key: state[key] for key in
			("language", "campaign_id", "database_sha256", "capture_sha256", "schema_sha256")}
		review.update(producer_runtime_sha256="c" * 64, maintenance_runtime_sha256="d" * 64, review_sha256="a" * 64)
		for name, payload in ((language + ".json", state), (language + "-review.json", review)):
			path = directory / name
			path.write_text(json.dumps(payload))
			path.chmod(0o600)
			originals[path] = path.read_bytes()
	review_args = ("--fr-review", str(directory / "fr-review.json"), "--en-review", str(directory / "en-review.json"))
	reviewed = ("--mode", "maintain-reviewed", "--confirm", "maintain-reviewed-graph",
		"--reviewed-checkpoint-seconds", "120", "--repair-rounds", "2", "--renew-limit", "20",
		"--renew-before", "600", *review_args)
	invoke(directory, *reviewed, ok=False)
	assert calls() == []
	invoke(directory, *reviewed, launcher=reviewed_launcher)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	# The observation-only launcher uses the same deployed checkout,
	# original campaign, two private reviews and both preflights.
	# Real production actions require both shared reader descriptors.
	for lang in ("en", "fr"):
		path = directory / (lang + "-review.json")
		review = json.loads(path.read_text())
		review.update(web_deployment_sha256="8" * 64, reader_review_sha256="9" * 64)
		path.write_text(json.dumps(review))
	observation_extra = {"FAKE_SHARED_REVIEW_DIR": str(directory)}
	observation_before = set(directory.glob("report-*.zip"))
	observation = ("--mode", "dependency-observation", "--dependency-observation-action", "status",
		"--confirm", "dependency-observation-status", *review_args)
	invoke(directory, *observation, launcher=LAUNCHER.with_name(observation_launcher.name), ok=False)
	assert calls() == []
	invoke(directory, *observation, launcher=observation_launcher, extra=observation_extra)
	assert calls() == ["en preflight", "fr preflight", "en dependency-observation", "fr dependency-observation"]
	invoke(directory, *observation, launcher=observation_launcher, extra=observation_extra | {"FAKE_DRIFT":"fr"}, ok=False)
	assert calls() == ["en preflight", "fr preflight"]
	invoke(directory, *observation, launcher=observation_launcher, extra=observation_extra | {"FAKE_SCHEMA_DRIFT":"fr"}, ok=False)
	assert calls() == ["en preflight", "fr preflight"]
	invoke(directory, *observation, "--dependency-observation-limit", "25", launcher=observation_launcher, ok=False)
	assert calls() == []
	invoke(directory, "--mode", "dependency-observation", "--dependency-observation-action", "step",
		"--confirm", "dependency-observation-step", "--dependency-observation-limit", "25",
		*review_args, launcher=observation_launcher, extra=observation_extra | {"FAKE_OBSERVATION_ACTION":"step"})
	assert calls() == ["en preflight", "fr preflight", "en dependency-observation", "fr dependency-observation"]
	observation_archives = set(directory.glob("report-*.zip")) - observation_before
	assert len(observation_archives) == 4, observation_archives
	observation_summaries = []
	for archive in observation_archives:
		with zipfile.ZipFile(archive) as report:
			assert report.testzip() is None
			summary = json.loads(report.read("summary.json"))
			assert summary["mode"] == "dependency-observation"
			assert summary["coverage_certified"] is False and summary["readers_enabled"] is False
			observation_summaries.append(summary)
	assert sorted(summary["status"] for summary in observation_summaries) == [
		"complete", "complete", "stopped", "stopped"]
	for summary in observation_summaries:
		if summary["status"] == "complete":
			assert all(wiki["observation_ready"] and wiki["observation_current"] for wiki in summary["wikis"].values())
	audit_args = ("--mode", "dependency-observation", "--dependency-observation-action", "audit",
		"--confirm", "dependency-observation-audit", *review_args)
	for outcome in ("matching", "different", "unavailable", "stale", "missing-count",
		"invalid-count", "inconsistent", "unknown", "missing-detail", "capacity", "over-capacity"):
		previous_archives = set(directory.glob("report-*.zip"))
		ok = outcome in ("matching", "capacity")
		result = invoke(directory, *audit_args, launcher=observation_launcher,
			extra=observation_extra | {"FAKE_OBSERVATION_ACTION": "audit", "FAKE_AUDIT_RESULT": outcome}, ok=ok)
		assert result.returncode == (0 if ok else 1)
		assert calls() == ["en preflight", "fr preflight", "en dependency-observation", "fr dependency-observation"]
		new_archives = set(directory.glob("report-*.zip")) - previous_archives
		assert len(new_archives) == 1
		with zipfile.ZipFile(next(iter(new_archives))) as report:
			summary = json.loads(report.read("summary.json"))
			assert summary["status"] == ("complete" if ok else "blocked")
			assert summary["coverage_certified"] is False and summary["readers_enabled"] is False
			assert summary["wikis"]["en"]["audit_matches_observed"] is True
			assert summary["wikis"]["fr"]["audit_matches_observed"] == ok
			event = json.loads(report.read("fr-dependency-observation.jsonl").splitlines()[-1])
			assert "private_witness" not in event.get("detail", {})
			if outcome in ("matching", "different"):
				counts = dict(expected=7, actual=7, missing=int(outcome == "different"), extra=int(outcome == "different"))
				assert summary["wikis"]["fr"]["audit_counts"] == counts
				assert all(event["detail"][key] == value for key, value in counts.items())
		observation_archives.update(new_archives)
	compare_args = ("--mode", "dependency-observation", "--dependency-observation-action", "compare",
		"--confirm", "dependency-observation-compare", *review_args)
	for outcome in ("matching", "different", "missing-count", "stale", "bad-budget"):
		previous_archives = set(directory.glob("report-*.zip"))
		result = invoke(directory, *compare_args, launcher=observation_launcher,
			extra=observation_extra | {"FAKE_OBSERVATION_ACTION": "compare", "FAKE_COMPARISON_RESULT": outcome},
			ok=outcome == "matching")
		assert result.returncode == (0 if outcome == "matching" else 1)
		assert calls() == ["en preflight", "fr preflight", "en dependency-observation", "fr dependency-observation"]
		new_archives = set(directory.glob("report-*.zip")) - previous_archives
		assert len(new_archives) == 1
		with zipfile.ZipFile(next(iter(new_archives))) as report:
			summary = json.loads(report.read("summary.json"))
			assert summary["status"] == ("complete" if outcome == "matching" else "blocked")
			assert summary["wikis"]["en"]["comparison_matches_observed"] is True
			assert summary["wikis"]["fr"]["comparison_matches_observed"] == (outcome == "matching")
			event = json.loads(report.read("fr-dependency-observation.jsonl").splitlines()[-1])
			assert "private_witness" not in event["detail"]
			if outcome == "matching":
				assert event["detail"]["scan_us"] == 80 and event["detail"]["index_us"] == 10
		observation_archives.update(new_archives)
	recheck_args = ("--mode", "dependency-observation", "--dependency-observation-action", "recheck",
		"--confirm", "dependency-observation-recheck", *review_args)
	invoke(directory, *recheck_args, "--dependency-observation-limit", "25", launcher=observation_launcher, ok=False)
	assert calls() == []
	for outcome in ("auditing", "current", "active", "unavailable", "stale", "premature", "capacity", "over-capacity"):
		previous_archives = set(directory.glob("report-*.zip"))
		ok = outcome in ("auditing", "current", "active", "capacity")
		result = invoke(directory, *recheck_args, launcher=observation_launcher,
			extra=observation_extra | {"FAKE_OBSERVATION_ACTION": "recheck", "FAKE_RECHECK_RESULT": outcome}, ok=ok)
		assert result.returncode == (0 if ok else 1)
		assert calls() == ["en preflight", "fr preflight", "en dependency-observation", "fr dependency-observation"]
		new_archives = set(directory.glob("report-*.zip")) - previous_archives
		assert len(new_archives) == 1
		with zipfile.ZipFile(next(iter(new_archives))) as report:
			summary = json.loads(report.read("summary.json"))
			assert summary["status"] == ("complete" if ok else "blocked")
			assert summary["coverage_certified"] is False and summary["readers_enabled"] is False
			assert summary["wikis"]["en"]["recheck_accepted"] is True
			assert summary["wikis"]["fr"]["recheck_accepted"] == ok
		observation_archives.update(new_archives)
	for action in ("seal-install", "seal-audit", "seal-rollback"):
		seal_args = ("--mode", "dependency-observation", "--dependency-observation-action", action,
			"--confirm", "dependency-observation-" + action, *review_args)
		outcomes = ("ok", "unavailable", "missing", "conflict")
		if action == "seal-audit":
			outcomes += ("not-current", "missing-trigger")
		for outcome in outcomes:
			previous_archives = set(directory.glob("report-*.zip"))
			ok = outcome == "ok"
			result = invoke(directory, *seal_args, launcher=observation_launcher,
				extra=observation_extra | {"FAKE_OBSERVATION_ACTION": action, "FAKE_DEPENDENCY_SEAL_RESULT": outcome}, ok=ok)
			assert result.returncode == (0 if ok else 1)
			assert calls() == ["en preflight", "fr preflight", "en dependency-observation", "fr dependency-observation"]
			new_archives = set(directory.glob("report-*.zip")) - previous_archives
			assert len(new_archives) == 1
			with zipfile.ZipFile(next(iter(new_archives))) as report:
				summary = json.loads(report.read("summary.json"))
				assert summary["status"] == ("complete" if ok else "blocked")
				assert summary["coverage_certified"] is False and summary["readers_enabled"] is False
				assert summary["wikis"]["en"]["dependency_seal_accepted"] is True
				assert summary["wikis"]["fr"]["dependency_seal_accepted"] == ok
			observation_archives.update(new_archives)
	for action in ("scope-install", "scope-rollback"):
		scope_args = ("--mode", "dependency-observation", "--dependency-observation-action", action,
			"--confirm", "dependency-observation-" + action, *review_args)
		outcomes = ("ok", "unavailable", "missing", "conflict")
		if action == "scope-install":
			outcomes += ("no-seal",)
		for outcome in outcomes:
			previous_archives = set(directory.glob("report-*.zip"))
			ok = outcome == "ok"
			result = invoke(directory, *scope_args, launcher=observation_launcher,
				extra=observation_extra | {"FAKE_OBSERVATION_ACTION": action, "FAKE_SCOPED_PUBLICATION_RESULT": outcome}, ok=ok)
			assert result.returncode == (0 if ok else 1)
			assert calls() == ["en preflight", "fr preflight", "en dependency-observation", "fr dependency-observation"]
			new_archives = set(directory.glob("report-*.zip")) - previous_archives
			assert len(new_archives) == 1
			with zipfile.ZipFile(next(iter(new_archives))) as report:
				summary = json.loads(report.read("summary.json"))
				assert summary["status"] == ("complete" if ok else "blocked")
				assert summary["coverage_certified"] is False and summary["readers_enabled"] is False
				assert summary["wikis"]["en"]["scoped_publication_accepted"] is True
				assert summary["wikis"]["fr"]["scoped_publication_accepted"] == ok
			observation_archives.update(new_archives)
	observe_maintenance = tuple("maintain-reviewed-graph-observation" if value == "maintain-reviewed-graph" else value
		for value in reviewed) + ("--maintain-dependency-observation",)
	invoke(directory, *reviewed, "--maintain-dependency-observation", launcher=observation_launcher, ok=False)
	assert calls() == []
	invoke(directory, *observe_maintenance, launcher=observation_launcher, extra=observation_extra | {"FAKE_OBSERVATION_MAINTENANCE":"1", "WD_GRAPH_WAKE_PRIORITY":""})
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	invoke(directory, *observe_maintenance, launcher=observation_launcher, extra=observation_extra | {
		"FAKE_OBSERVATION_MAINTENANCE":"1", "WD_GRAPH_WAKE_PRIORITY":"", "FAKE_DRIFT":"en", "FAKE_RELATION_ONLY":"1"})
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	# Exercise the deployed companion entry point, not just its scheduling
	# helper. Two independent subprocesses must rendezvous before either
	# can finish; the writer refuses to start before both have finished.
	for case, priority, drift, failure in (
			("fr", "fr", "", ""), ("en", "en", "", ""),
			("drift", "fr", "en", ""), ("failure", "fr", "", "en preflight")):
		rendezvous = root / ("preflight-" + case)
		rendezvous.mkdir()
		archives = directory / "maintenance-runs"
		before = set(archives.glob("report-*.zip"))
		ok = not (drift or failure)
		invoke(directory, *observe_maintenance, launcher=observation_launcher,
			extra=observation_extra | {"FAKE_OBSERVATION_MAINTENANCE": "1",
				"WD_GRAPH_WAKE_PRIORITY": priority, "FAKE_PREFLIGHT_RENDEZVOUS": str(rendezvous),
				"FAKE_DRIFT": drift, "FAKE_FAILURE": failure}, ok=ok)
		observed = calls()
		assert sorted(observed[:2]) == ["en preflight", "fr preflight"], observed
		assert all((rendezvous / (lang + "-finished")).is_file() for lang in ("fr", "en"))
		new_archives = set(archives.glob("report-*.zip")) - before
		assert len(new_archives) == 1
		with zipfile.ZipFile(next(iter(new_archives))) as report:
			summary = json.loads(report.read("summary.json"))
		assert summary["status"] == ("complete" if ok else "stopped")
		assert summary["coverage_certified"] is False and summary["readers_enabled"] is False
		if ok:
			order = [priority, "en" if priority == "fr" else "fr"]
			assert observed[2:] == [lang + " maintain-reviewed" for lang in order]
			assert summary["maintenance_order"] == order
			assert summary["preflight_mode"] == "parallel"
			assert set(summary["phase_elapsed_ms"]) == {
				"en-preflight", "fr-preflight", "en-maintain-reviewed", "fr-maintain-reviewed"}
			assert summary["preflight_wall_ms"] >= 0
		else:
			assert len(observed) == 2, observed
			assert not list(rendezvous.glob("*-writer"))
	print("WD_GRAPH_WAKE_PREFLIGHT_SUBPROCESSES=PASS")
	# Explicit recovery still requires BOTH preflight/review identities,
	# but may start exactly one exceptional writer. Ignore wake priority.
	quarantine = ("--mode", "maintain-reviewed", "--confirm", "recover-reviewed-graph-quarantine",
		"--maintain-dependency-observation", "--recover-quarantine", "--quarantine-language", "fr",
		"--quarantine-inventory-limit", "100", "--quarantine-time-limit", "30",
		"--reviewed-checkpoint-seconds", "120", *review_args)
	quarantine_extra = observation_extra | {"FAKE_QUARANTINE_LANGUAGE": "fr", "WD_GRAPH_WAKE_PRIORITY": "en"}
	for invalid in (
			quarantine + ("--renew-limit", "0"),
			quarantine + ("--repair-rounds", "1"),
			quarantine + ("--quarantine-time-limit", "901"),
			quarantine + ("--quarantine-inventory-limit", "0"),
			tuple(arg for arg in quarantine if arg != "--recover-quarantine"),
			quarantine + ("--confirm", "maintain-reviewed-graph-observation")):
		invoke(directory, *invalid, launcher=observation_launcher, extra=quarantine_extra, ok=False)
		assert calls() == []
	for case, extra, ok, expected in (
			("valid", {}, True, ["en preflight", "fr preflight", "fr maintain-reviewed"]),
			("peer-drift", {"FAKE_DRIFT": "en"}, False, ["en preflight", "fr preflight"]),
			("wrong-receipt", {"FAKE_QUARANTINE_INVALID": "1"}, False,
				["en preflight", "fr preflight", "fr maintain-reviewed"]),
			("failed", {"FAKE_FAILURE": "fr maintain-reviewed"}, False,
				["en preflight", "fr preflight", "fr maintain-reviewed"])):
		before = set((directory / "maintenance-runs").glob("report-*.zip"))
		invoke(directory, *quarantine, launcher=observation_launcher, extra=quarantine_extra | extra, ok=ok)
		assert calls() == expected
		new = set((directory / "maintenance-runs").glob("report-*.zip")) - before
		assert len(new) == 1
		with zipfile.ZipFile(next(iter(new))) as archive:
			summary = json.loads(archive.read("summary.json"))
		assert summary["quarantine_recovery"]["attempts"] == (1 if len(expected) == 3 else 0)
		assert summary["quarantine_recovery"]["automatic_retry"] is False
		if len(expected) == 3:
			assert summary["wikis"]["en"]["status"] == "preflight-only"
			assert summary["maintenance_order"] == ["fr"]
			assert summary["wikis"]["fr"]["outcome_unverified"] is not ok
			assert summary["status"] == ("complete" if ok else "blocked")
		else:
			assert summary["status"] == "stopped"
	# A silent hung child must be terminated inside the shared total
	# deadline. No automatic replay, no peer writer or success receipt.
	before = set((directory / "maintenance-runs").glob("report-*.zip"))
	started = time.monotonic()
	invoke(directory, *quarantine, "--quarantine-time-limit", "2", launcher=observation_launcher,
		extra=quarantine_extra | {"FAKE_QUARANTINE_TIMEOUT": "1"}, ok=False)
	assert time.monotonic() - started < 8
	assert calls() == ["en preflight", "fr preflight", "fr maintain-reviewed"]
	new = set((directory / "maintenance-runs").glob("report-*.zip")) - before
	assert len(new) == 1
	with zipfile.ZipFile(next(iter(new))) as archive:
		summary = json.loads(archive.read("summary.json"))
	assert summary["status"] == "blocked" and summary["quarantine_recovery"]["attempts"] == 1
	assert summary["wikis"]["fr"]["error_class"] == "TimeoutExpired"
	assert summary["wikis"]["fr"]["outcome_unverified"] is True
	print("WD_GRAPH_QUARANTINE_LAUNCHER=PASS")
	for lang in ("en", "fr"):
		path = directory / (lang + "-review.json")
		path.write_bytes(originals[path])
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra={"FAKE_DRIFT":"fr"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed"]
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra={"FAKE_DRIFT":"en"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "fr maintain-reviewed"]
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra={"FAKE_DRIFT":"en", "FAKE_RELATION_ONLY":"1"})
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra={"FAKE_SAME":"1"}, ok=False)
	assert calls() == ["en preflight", "fr preflight"]
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra={"FAKE_BLOCKED":"en"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra={"FAKE_FAILURE":"en maintain-reviewed"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	bad_path = directory / "fr-review.json"
	bad = json.loads(bad_path.read_text())
	bad["producer_runtime_sha256"] = "0" * 64
	bad_path.write_text(json.dumps(bad))
	invoke(directory, *reviewed, launcher=reviewed_launcher, ok=False)
	assert calls() == []
	bad_path.write_bytes(originals[bad_path])
	invoke(directory, "--mode", "maintain-reviewed", "--confirm", "revoke-reviewed-graph",
		"--reviewed-checkpoint-seconds", "0", *review_args, launcher=reviewed_launcher,
		extra={"FAKE_REVIEWED_SECONDS":"0", "FAKE_DRIFT":"fr"})
	assert calls() == ["en status", "fr status", "en maintain-reviewed", "fr maintain-reviewed"]
	# A hold is private operational state, not permission to issue a new
	# review. Ordinary cron must never run PHP maintenance while held.
	hold_path = directory / "deployment-review-hold.json"
	hold_id = "1" * 32
	hold_args = ("--deployment-hold-id", hold_id)
	invoke(directory, *reviewed, *hold_args, launcher=reviewed_launcher, ok=False)
	assert calls() == []
	hold_path.write_text(json.dumps({"version": 1, "id": hold_id}))
	hold_path.chmod(0o600)
	hold_bytes = hold_path.read_bytes()
	invoke(directory, *observation, launcher=observation_launcher, ok=False)
	assert calls() == []
	result = invoke(directory, *reviewed, launcher=reviewed_launcher, ok=False)
	assert result.returncode == 75 and "MAINTENANCE=DEPLOYMENT_HOLD" in result.stdout
	assert calls() == []
	invoke(directory, *reviewed, "--deployment-hold-id", "2" * 32, launcher=reviewed_launcher, ok=False)
	assert calls() == []
	invoke(directory, *reviewed, *hold_args, launcher=reviewed_launcher)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	assert hold_path.read_bytes() == hold_bytes
	invoke(directory, *reviewed, *hold_args, launcher=reviewed_launcher, extra={"FAKE_DRIFT":"en", "FAKE_RELATION_ONLY":"1"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "fr maintain-reviewed"]

	# An explicit retained release requires the same hold, both real shared
	# descriptors and observed installation, not merely a relation marker.
	retained = (*hold_args, "--retain-review")
	for language in ("en", "fr"):
		path = directory / (language + "-review.json")
		payload = json.loads(path.read_text())
		path.write_text(json.dumps(payload | {"web_deployment_sha256": "8" * 64, "reader_review_sha256": "9" * 64}))
	retained_extra = {"FAKE_RELATION_ONLY": "1", "FAKE_SHARED_REVIEW_DIR": str(directory), "FAKE_DRIFT": "en"}
	invoke(directory, *reviewed, "--retain-review", launcher=reviewed_launcher, extra=retained_extra, ok=False)
	assert calls() == []
	invoke(directory, *reviewed, *retained, launcher=reviewed_launcher, extra=retained_extra)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	assert hold_path.read_bytes() == hold_bytes
	for bad in ({"FAKE_SCHEMA_DRIFT": "fr"}, {"FAKE_WRONG_SOURCE": "fr"}, {"FAKE_RELATION_ONLY": ""}):
		invoke(directory, *reviewed, *retained, launcher=reviewed_launcher, extra=retained_extra | bad, ok=False)
		assert all(call.endswith("preflight") for call in calls())
	invoke(directory, *reviewed, *retained, launcher=reviewed_launcher,
		extra=retained_extra | {"FAKE_MISSING_RELATION_START": "en"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	for language in ("en", "fr"):
		path = directory / (language + "-review.json")
		path.write_bytes(originals[path])
	# Revocation remains possible even for a malformed hold; positive
	# maintenance cannot bypass it by interpreting invalid state as absent.
	hold_path.write_text("{}")
	invoke(directory, *reviewed, *hold_args, launcher=reviewed_launcher, ok=False)
	assert calls() == []
	invoke(directory, "--mode", "maintain-reviewed", "--confirm", "revoke-reviewed-graph",
		"--reviewed-checkpoint-seconds", "0", *review_args, launcher=reviewed_launcher,
		extra={"FAKE_REVIEWED_SECONDS":"0"})
	assert calls() == ["en status", "fr status", "en maintain-reviewed", "fr maintain-reviewed"]
	hold_path.unlink()
	hold_path.symlink_to(directory / "missing-hold")
	invoke(directory, *reviewed, launcher=reviewed_launcher, ok=False)
	assert calls() == []
	hold_path.unlink()
	invoke(directory, *reviewed, launcher=reviewed_launcher)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	# A complete independent reader review may extend the descriptor;
	# a single extra digest or malformed digest must fail before PHP.
	for language in ("en", "fr"):
		path = directory / (language + "-review.json")
		payload = json.loads(originals[path])
		payload["web_deployment_sha256"] = "8" * 64
		path.write_text(json.dumps(payload))
	invoke(directory, *reviewed, launcher=reviewed_launcher, ok=False)
	assert calls() == []
	for language in ("en", "fr"):
		path = directory / (language + "-review.json")
		payload = json.loads(path.read_text())
		payload["reader_review_sha256"] = "9" * 64
		path.write_text(json.dumps(payload))
	invoke(directory, *reviewed, launcher=reviewed_launcher)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	# V2 is explicit and independent of the legacy full runtime digest.
	for language in ("en", "fr"):
		path = directory / (language + "-review.json")
		payload = json.loads(path.read_text())
		payload["maintenance_compatibility_sha256"] = "7" * 64
		path.write_text(json.dumps(payload))
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra={"FAKE_DRIFT":"fr"})
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra={"FAKE_COMPAT_DRIFT":"en"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "fr maintain-reviewed"]
	payload = json.loads(bad_path.read_text())
	payload["maintenance_compatibility_sha256"] = None
	bad_path.write_text(json.dumps(payload))
	invoke(directory, *reviewed, launcher=reviewed_launcher, ok=False)
	assert calls() == []
	# Keep the old reviewed descriptors separately; only the affected wiki
	# receives a predecessor. Interrupted/repeated runs use the same inputs.
	previous_path = directory / "fr-previous.json"
	previous = json.loads(bad_path.read_text())
	previous["maintenance_compatibility_sha256"] = "7" * 64
	previous["review_sha256"] = "2" * 64
	previous_path.write_text(json.dumps(previous))
	previous_path.chmod(0o600)
	current = previous | {"review_sha256": "3" * 64}
	bad_path.write_text(json.dumps(current))
	previous_args = ("--fr-previous-review", str(previous_path))
	invoke(directory, *reviewed, *previous_args, launcher=reviewed_launcher,
		extra={"FAKE_PREVIOUS_FR":"fr-previous.json"})
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	invoke(directory, *reviewed, *previous_args, launcher=reviewed_launcher,
		extra={"FAKE_PREVIOUS_FR":"fr-previous.json", "FAKE_FAILURE":"fr maintain-reviewed"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	invoke(directory, *reviewed, *previous_args, launcher=reviewed_launcher,
		extra={"FAKE_PREVIOUS_FR":"fr-previous.json"})
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	assert json.loads(previous_path.read_text()) == previous
	# Durable deployment intent: stage while current review is still active,
	# then simulate an interrupted deployment changing only the active file.
	stage_args = ("--mode", "maintain-reviewed", "--confirm", "stage-reviewed-graph-handoff",
		"--reviewed-checkpoint-seconds", "120", *review_args,
		"--stage-review-handoff", "--fr-next-review", str(previous_path))
	invoke(directory, *stage_args, launcher=reviewed_launcher)
	assert calls() == ["en preflight", "fr preflight"]
	intent_path = directory / "review-handoff.json"
	assert intent_path.is_file()
	saved_intent = intent_path.read_bytes()
	invoke(directory, *stage_args, launcher=reviewed_launcher)
	assert calls() == ["en preflight", "fr preflight"]
	assert intent_path.read_bytes() == saved_intent
	bad_path.write_text(json.dumps(previous))
	invoke(directory, *reviewed, launcher=reviewed_launcher,
		extra={"FAKE_PREVIOUS_FR":"snapshot", "FAKE_FAILURE":"fr maintain-reviewed"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	assert intent_path.read_bytes() == saved_intent
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra={"FAKE_PREVIOUS_FR":"snapshot"})
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	# Rollback resumes with the previous target as predecessor.
	bad_path.write_text(json.dumps(current))
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra={"FAKE_PREVIOUS_FR":"snapshot"})
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	bad_path.write_text(json.dumps(previous | {"review_sha256": "4" * 64}))
	invoke(directory, *reviewed, launcher=reviewed_launcher, ok=False)
	assert calls() == []
	# Explicit selection validates both wikis before replacing any active
	# file; a failed selection leaves the old journal and review untouched.
	bad_path.write_text(json.dumps(current))
	select_args = ("--mode", "maintain-reviewed", "--confirm", "select-reviewed-graph-handoff",
		"--reviewed-checkpoint-seconds", "120", "--repair-rounds", "2", "--renew-limit", "20",
		"--renew-before", "600", *review_args, "--select-review-handoff", "forward")
	shared = {"FAKE_SHARED_REVIEW_DIR":str(directory), "FAKE_PREVIOUS_FR":"snapshot"}
	invoke(directory, *select_args, launcher=reviewed_launcher,
		extra=shared | {"FAKE_WRONG_SOURCE":"fr"}, ok=False)
	assert calls() == ["en preflight", "fr preflight"]
	assert json.loads(bad_path.read_text()) == current and intent_path.read_bytes() == saved_intent
	invoke(directory, *select_args, launcher=reviewed_launcher,
		extra=shared | {"FAKE_COMPAT_DRIFT":"en"}, ok=False)
	assert calls() == ["en preflight", "fr preflight"]
	assert json.loads(bad_path.read_text()) == current and intent_path.read_bytes() == saved_intent
	invoke(directory, *select_args, launcher=reviewed_launcher,
		extra=shared | {"FAKE_FAILURE":"fr maintain-reviewed"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en preflight", "fr preflight",
		"en maintain-reviewed", "fr maintain-reviewed"]
	assert json.loads(bad_path.read_text()) == previous
	selected_intent = json.loads(intent_path.read_text())
	assert selected_intent["selection"] == "forward"
	# A selected forward intent is normally crash-recoverable by cron.
	# During an explicit deployment hold, recovery instead waits for the
	# coordinator. No descriptor replacement or PHP invocation by cron.
	hold_path.write_bytes(hold_bytes)
	hold_path.chmod(0o600)
	bad_path.write_text(json.dumps(current))
	result = invoke(directory, *reviewed, launcher=reviewed_launcher, extra=shared, ok=False)
	assert result.returncode == 75 and calls() == []
	assert json.loads(bad_path.read_text()) == current
	assert json.loads(intent_path.read_text()) == selected_intent
	hold_path.unlink()
	# Simulate a process interrupted after selection was saved but before
	# replacing the active descriptor: ordinary cron resumes the selection.
	bad_path.write_text(json.dumps(current))
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra=shared)
	assert calls() == ["en preflight", "fr preflight", "en preflight", "fr preflight",
		"en maintain-reviewed", "fr maintain-reviewed"]
	assert json.loads(bad_path.read_text()) == previous
	saved_intent = intent_path.read_bytes()
	complete_args = ("--mode", "maintain-reviewed", "--confirm", "complete-reviewed-graph-handoff",
		"--reviewed-checkpoint-seconds", "120", "--repair-rounds", "2", "--renew-limit", "20",
		"--renew-before", "600", *review_args, "--complete-review-handoff")
	invoke(directory, *complete_args, launcher=reviewed_launcher,
		extra={"FAKE_PREVIOUS_FR":"snapshot", "FAKE_FAILURE":"fr maintain-reviewed"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	assert intent_path.read_bytes() == saved_intent
	invoke(directory, *complete_args, launcher=reviewed_launcher, extra={"FAKE_PREVIOUS_FR":"snapshot"})
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	assert not intent_path.exists()
	receipts = list((directory / "completed-review-handoffs").glob("*.json"))
	assert len(receipts) == 1
	assert json.loads(receipts[0].read_text())["directions"] == {"fr": "forward"}
	result = invoke(directory, *complete_args, launcher=reviewed_launcher)
	assert "HANDOFF=no-pending-intent" in result.stdout and calls() == []
	# One-time bootstrap: the old runtime cannot renew after installing the
	# new implementation. Only a pre-revoked seal, the exact approved target,
	# and the shared configuration may start a new durable selection.
	obsolete = current | {"maintenance_compatibility_sha256": "8" * 64}
	bad_path.write_text(json.dumps(obsolete))
	bootstrap_args = ("--mode", "maintain-reviewed", "--confirm", "bootstrap-reviewed-graph-handoff",
		"--reviewed-checkpoint-seconds", "120", "--repair-rounds", "2", "--renew-limit", "20",
		"--renew-before", "600", *review_args, "--bootstrap-review-handoff", "--fr-next-review", str(previous_path))
	for wrong in ({"FAKE_PUBLISHED":"fr"}, {"FAKE_SCHEMA_DRIFT":"en"}, {"FAKE_WRONG_SOURCE":"fr"},
		{"FAKE_COMPAT_DRIFT":"fr"}):
		invoke(directory, *bootstrap_args, launcher=reviewed_launcher, extra=shared | wrong, ok=False)
		assert calls() == ["en preflight", "fr preflight"]
		assert not intent_path.exists() and json.loads(bad_path.read_text()) == obsolete
	invoke(directory, *bootstrap_args, launcher=reviewed_launcher,
		extra=shared | {"FAKE_FAILURE":"fr maintain-reviewed"}, ok=False)
	assert calls() == ["en preflight", "fr preflight", "en preflight", "fr preflight",
		"en maintain-reviewed", "fr maintain-reviewed"]
	assert json.loads(bad_path.read_text()) == previous
	assert json.loads(intent_path.read_text())["selection"] == "forward"
	bad_path.write_text(json.dumps(obsolete))
	invoke(directory, *reviewed, launcher=reviewed_launcher, extra=shared)
	assert calls() == ["en preflight", "fr preflight", "en preflight", "fr preflight",
		"en maintain-reviewed", "fr maintain-reviewed"]
	assert json.loads(bad_path.read_text()) == previous
	invoke(directory, *complete_args, launcher=reviewed_launcher, extra=shared)
	assert calls() == ["en preflight", "fr preflight", "en maintain-reviewed", "fr maintain-reviewed"]
	assert not intent_path.exists()
	invoke(directory, *reviewed, "--fr-previous-review", str(bad_path), launcher=reviewed_launcher, ok=False)
	assert calls() == []
	invoke(directory, "--mode", "status", *previous_args, launcher=reviewed_launcher, ok=False)
	assert calls() == []
	for path, data in originals.items():
		if path.name.endswith("-review.json"):
			path.write_bytes(data)
	assert all(path.read_bytes() == data for path, data in originals.items())
	assert json.loads((directory / "campaign.json").read_text()) == plan
	invoke(directory, "--mode", "rollback", "--confirm", "rollback-experiment")
	assert calls() == ["en status", "fr status", "en rollback", "fr rollback"]
	# Retain the original archive coverage assertion separately from
	# the separately verified observation action and audit receipts.
	assert len(set(directory.glob("report-*.zip")) - observation_archives) == 18
	assert observation_archives <= set(directory.glob("report-*.zip"))
	for archive in directory.glob("report-*.zip"):
		with zipfile.ZipFile(archive) as report:
			assert report.testzip() is None
			assert "summary.json" in report.namelist()
			assert not any(name.endswith(".log") or name == "campaign.json" for name in report.namelist())
print("OK: bilingual preflight, explicit confirmation, stop, resume, rollback and private report archives")
