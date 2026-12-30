#!/usr/bin/env python3
"""Real single-wiki recovery through the existing bilingual companion.

Two live disposable MW 1.43 databases, native CLI processes, actual saved
pages and an editorial mutation under quarantine. No fake PHP or production
settings. The older restricted-identity crash test remains separate.
"""
import json
import os
from pathlib import Path
import re
import shutil
import subprocess
import tempfile
import time
import zipfile

ROOT = Path(__file__).resolve().parents[1]
LANGUAGES = ("en", "fr")


def wait_line(process, log, prefix, timeout=180):
	deadline = time.monotonic() + timeout
	while time.monotonic() < deadline:
		data = log.read_text(encoding="utf-8", errors="replace")
		for line in data.splitlines():
			if line.startswith(prefix):
				return line
		if process.poll() is not None:
			break
		time.sleep(0.05)
	raise RuntimeError(prefix + " not observed: " + data[-5000:])


def write_private(path, data):
	path.write_bytes(data)
	path.chmod(0o600)


def main(ordinary=False):
	assert os.environ.get("GITHUB_ACTIONS") == os.environ.get("CI") == "true"
	assert os.environ.get("WD_TEST_DISPOSABLE_MARIADB") == "1"
	assert re.fullmatch(r"/tmp/wikidebates-lab-[A-Za-z0-9]{8}/mariadb\.sock",
		os.environ["WD_TEST_MARIADB_SOCKET"])
	mw = Path(os.environ["MW_INSTALL_PATH"]).resolve(strict=True)
	assert mw == ROOT / ".graph-lab/mediawiki"
	php = shutil.which("php")
	assert php
	extension = mw / "extensions/Wikidebates"
	created = False
	if not extension.exists() and not extension.is_symlink():
		extension.symlink_to(ROOT, target_is_directory=True)
		created = True
	assert extension.resolve(strict=True) == ROOT
	processes = {}
	try:
		with tempfile.TemporaryDirectory() as directory:
			work = Path(directory)
			state = work / "campaign"
			state.mkdir(mode=0o700)
			fixtures = {}
			originals = {}
			try:
				for lang in LANGUAGES:
					log = work / (lang + ".log")
					with log.open("wb") as stream:
						process = subprocess.Popen([php, str(ROOT / "tests/argumentGraphQuarantineCli.php"),
							lang, "--ordinary-launcher-fixture" if ordinary else "--launcher-fixture"], stdin=subprocess.PIPE, stdout=stream, stderr=subprocess.STDOUT,
							text=True)
					processes[lang] = process, log
				for lang, (process, log) in processes.items():
					row = json.loads(wait_line(process, log, "WD_GRAPH_QUARANTINE_LAUNCHER_FIXTURE ").split(" ", 1)[1])
					assert row["language"] == lang and process.poll() is None
					for key in ("settings", "state", "review"):
						path = Path(row[key])
						assert path.resolve(strict=True) == path and path.parent.name == "recovery-cli"
						assert re.fullmatch(r"wikidebates-[a-f0-9]{16}", path.parent.parent.name)
					fixtures[lang] = row
					path = state / (lang + ".json")
					originals[path] = Path(row["state"]).read_bytes()
					write_private(path, originals[path])
					originals[Path(row["review"])] = Path(row["review"]).read_bytes()
				assert fixtures["en"]["database_sha256"] != fixtures["fr"]["database_sha256"]
				plan = {"binding": {"mediawiki": str(mw), "config": {lang: {
					"base": row["settings"], "wiki": None, "server": None} for lang, row in fixtures.items()}},
					"tokens": {lang: row["token"] for lang, row in fixtures.items()},
					"databases": {lang: row["database_sha256"] for lang, row in fixtures.items()}}
				write_private(state / "campaign.json", json.dumps(plan).encode())
				originals[state / "campaign.json"] = (state / "campaign.json").read_bytes()
				command = ["python3", str(extension / "maintenance/runArgumentGraphDependencyObservation.py"),
					"--mediawiki", str(mw), "--directory", str(state), "--php", php,
					"--mode", "maintain-reviewed", "--maintain-dependency-observation", "--recover-quarantine",
					"--confirm", "recover-reviewed-graph-quarantine", "--quarantine-inventory-limit", "1000",
					"--quarantine-time-limit", "90", "--reviewed-checkpoint-seconds", "300"]
				for lang, row in fixtures.items():
					command += ["--" + lang + "-config", row["settings"], "--" + lang + "-review", row["review"]]

				if ordinary:
					# Same command/fixture as the scheduled bilingual companion,
					# excluding exceptional quarantine flags.
					command = command[:command.index("--recover-quarantine")] + [
						"--confirm", "maintain-reviewed-graph-observation", "--reviewed-checkpoint-seconds", "300"]
					for lang, row in fixtures.items():
						command += ["--" + lang + "-config", row["settings"], "--" + lang + "-review", row["review"]]
					for _ in range(2):
						before = set((state / "maintenance-runs").glob("report-*.zip"))
						result = subprocess.run(command, capture_output=True, text=True, timeout=180)
						assert result.returncode == 0, (result.stdout, result.stderr)
						new = set((state / "maintenance-runs").glob("report-*.zip")) - before
						assert len(new) == 1
						with zipfile.ZipFile(new.pop()) as archive:
							summary = json.loads(archive.read("summary.json"))
							assert summary["status"] == "complete", summary
							for lang in LANGUAGES:
								assert summary["wikis"][lang]["reviewed_maintenance_checkpoint_status"] == "checkpoint-written", summary
								rows = [json.loads(line) for line in archive.read(lang + "-preflight.jsonl").splitlines()]
								assert any(row.get("ready") is True and
									row["capture"]["previous_touch_capture_sha256"] ==
									json.loads(originals[Path(fixtures[lang]["review"])])["capture_sha256"]
									for row in rows), rows
						for path, content in originals.items():
							assert path.read_bytes() == content, path

					for selected in LANGUAGES:
						before = set((state / "maintenance-runs").glob("report-*.zip"))
						result = subprocess.run(command, env=os.environ | {"WD_GRAPH_WAKE_PRIORITY": selected},
							capture_output=True, text=True, timeout=180)
						assert result.returncode == 0, (result.stdout, result.stderr)
						new = set((state / "maintenance-runs").glob("report-*.zip")) - before
						assert len(new) == 1
						with zipfile.ZipFile(new.pop()) as archive:
							summary = json.loads(archive.read("summary.json"))
							peer = next(lang for lang in LANGUAGES if lang != selected)
							assert summary["maintenance_order"] == [selected], summary
							assert summary["wikis"][selected]["reviewed_maintenance_checkpoint_status"] == "checkpoint-written"
							assert summary["wikis"][peer]["status"] == "preflight-only"
							assert peer + "-maintain-reviewed.jsonl" not in archive.namelist()

					# A manual parked-index recovery is explicit and mono-wiki even
					# though both original reviewed installations are preflighted.
					explicit = command[:command.index("--mode")] + [
						"--mode", "dependency-observation", "--confirm", "dependency-observation-seal-recover",
						"--dependency-observation-action", "seal-recover"]
					for lang, row in fixtures.items():
						explicit += ["--" + lang + "-config", row["settings"], "--" + lang + "-review", row["review"]]
					before = set(state.glob("report-*.zip"))
					result = subprocess.run(explicit, capture_output=True, text=True, timeout=180)
					assert result.returncode == 2 and set(state.glob("report-*.zip")) == before
					result = subprocess.run(explicit + ["--dependency-observation-language", "fr"],
						capture_output=True, text=True, timeout=180)
					assert result.returncode == 0, (result.stdout, result.stderr)
					new = set(state.glob("report-*.zip")) - before
					assert len(new) == 1
					with zipfile.ZipFile(new.pop()) as archive:
						summary = json.loads(archive.read("summary.json"))
						assert summary["status"] == "complete", summary
						assert summary["wikis"]["fr"]["dependency_seal_accepted"], summary
						assert summary["wikis"]["en"]["status"] == "preflight-only", summary
						assert "en-preflight.jsonl" in archive.namelist()
						assert "en-dependency-observation.jsonl" not in archive.namelist()
					for path, content in originals.items():
						assert path.read_bytes() == content, path
					print("WD_GRAPH_EXPLICIT_INDEX_SINGLE_WIKI=PASS", flush=True)

					# An independently invalid continuity proof blocks only its own
					# wiki. This is a private disposable fixture, not a production
					# rebind. The healthy peer must still publish its real checkpoint.
					for blocked_lang in LANGUAGES:
						path = state / (blocked_lang + ".json")
						payload = json.loads(originals[path])
						assert payload["relation_binding"]["format"] == "relation-binding-v1"
						payload["relation_binding"]["continuity_sha256"] = "0" * 64
						write_private(path, json.dumps(payload).encode())
						try:
							before = set((state / "maintenance-runs").glob("report-*.zip"))
							result = subprocess.run(command, capture_output=True, text=True, timeout=180)
							assert result.returncode == 1, (result.stdout, result.stderr)
							new = set((state / "maintenance-runs").glob("report-*.zip")) - before
							assert len(new) == 1
							with zipfile.ZipFile(new.pop()) as archive:
								summary = json.loads(archive.read("summary.json"))
								peer = next(lang for lang in LANGUAGES if lang != blocked_lang)
								assert summary["status"] == "blocked" and summary["wikis"][blocked_lang]["preflight"] is False
								assert summary["wikis"][peer]["reviewed_maintenance_checkpoint_status"] == "checkpoint-written"
								assert blocked_lang + "-maintain-reviewed.jsonl" not in archive.namelist()
						finally:
							write_private(path, originals[path])
					print("WD_GRAPH_RELATION_BILINGUAL_ISOLATION=PASS", flush=True)

					# Same real installed FR/EN fixtures, existing reader descriptors,
					# migrated capture, and matching private deployment hold.
					hold = state / "deployment-review-hold.json"
					hold_id = "1" * 32
					write_private(hold, json.dumps({"version": 1, "id": hold_id}).encode())
					native = ["python3", str(extension / "maintenance/runArgumentGraphCampaign.py"),
						"--mediawiki", str(mw), "--directory", str(state), "--php", php,
						"--mode", "maintain-reviewed", "--confirm", "maintain-reviewed-graph",
						"--reviewed-checkpoint-seconds", "300"]
					for lang, row in fixtures.items():
						native += ["--" + lang + "-config", row["settings"], "--" + lang + "-review", row["review"]]
					before = set((state / "maintenance-runs").glob("report-*.zip"))
					result = subprocess.run(native, capture_output=True, text=True, timeout=180)
					assert result.returncode == 75 and "MAINTENANCE=DEPLOYMENT_HOLD" in result.stdout, result.stdout
					assert set((state / "maintenance-runs").glob("report-*.zip")) == before
					# Suspension is allowed only under the exact hold; the ordinary indexed
					# renewal must subsequently preserve the fixture graph generation.
					suspend = [arg for arg in command if arg != "--maintain-dependency-observation"]
					suspend[suspend.index("--confirm") + 1] = "suspend-reviewed-graph"
					suspend[suspend.index("--reviewed-checkpoint-seconds") + 1] = "0"
					for invalid in (suspend, suspend + ["--deployment-hold-id", "2" * 32]):
						result = subprocess.run(invalid, capture_output=True, text=True, timeout=180)
						assert result.returncode != 0, (result.stdout, result.stderr)
					for lang, (process, log) in processes.items():
						process.stdin.write("prepare-retained\n")
						process.stdin.flush()
						wait_line(process, log, "WD_GRAPH_RETAINED_FINITE=PASS " + lang)
					result = subprocess.run(suspend + ["--deployment-hold-id", hold_id],
						capture_output=True, text=True, timeout=180)
					assert result.returncode == 0, (result.stdout, result.stderr)
					events = [json.loads(line) for line in result.stdout.splitlines() if line.startswith("{")]
					rows = [row for row in events if row.get("event") == "maintained"]
					assert len(rows) == 2, rows
					for row in rows:
						assert row["reviewed_maintenance_checkpoint"]["status"] == "revoked", row
					for lang, (process, log) in processes.items():
						process.stdin.write("suspended\n")
						process.stdin.flush()
						wait_line(process, log, "WD_GRAPH_RETAINED_SUSPENDED=PASS " + lang)
					result = subprocess.run(command + ["--deployment-hold-id", hold_id],
						capture_output=True, text=True, timeout=180)
					assert result.returncode == 0, (result.stdout, result.stderr)
					before = set((state / "maintenance-runs").glob("report-*.zip"))
					result = subprocess.run(native + ["--deployment-hold-id", hold_id, "--retain-review"],
						capture_output=True, text=True, timeout=180)
					assert result.returncode == 0, (result.stdout, result.stderr)
					new = set((state / "maintenance-runs").glob("report-*.zip")) - before
					assert len(new) == 1
					with zipfile.ZipFile(new.pop()) as archive:
						summary = json.loads(archive.read("summary.json"))
						assert summary["status"] == "complete" and summary["deployment_hold"] is True, summary
						for lang in LANGUAGES:
							assert summary["wikis"][lang]["reviewed_maintenance_checkpoint_status"] == "checkpoint-written"
							rows = [json.loads(line) for line in archive.read(lang + "-preflight.jsonl").splitlines()]
							assert len(rows) == 1 and rows[0]["relation_only_maintenance"] is True
							assert "runtime_sha256" not in rows[0]
					for path, content in originals.items():
						assert path.read_bytes() == content, path
					assert json.loads(hold.read_text()) == {"version": 1, "id": hold_id}
					hold.unlink()
					print("WD_GRAPH_RETAINED_BILINGUAL_LAUNCHER=PASS mysql")
					for lang, (process, log) in processes.items():
						process.stdin.write("finish\n")
						process.stdin.flush()
						process.stdin.close()
						assert process.wait(timeout=30) == 0, log.read_text()[-5000:]
						assert "WD_GRAPH_ORDINARY_LAUNCHER_NATIVE=PASS " + lang in log.read_text()
					print("WD_GRAPH_ORDINARY_BILINGUAL_LAUNCHER=PASS mysql")
					return

				def action(lang, value):
					process, log = processes[lang]
					# Each (language, command) is sent at most once except
					# unchanged. Count acknowledgements rather than reuse an old one.
					prefix = "WD_GRAPH_QUARANTINE_FIXTURE_ACK " + lang + " " + value
					previous = log.read_text().splitlines().count(prefix)
					process.stdin.write(value + "\n")
					process.stdin.flush()
					deadline = time.monotonic() + 30
					while time.monotonic() < deadline and process.poll() is None:
						if log.read_text().splitlines().count(prefix) == previous + 1:
							return
						time.sleep(0.05)
					raise RuntimeError("Fixture acknowledgement missing: " + log.read_text()[-5000:])

				def invoke(lang, success):
					before = set((state / "maintenance-runs").glob("report-*.zip"))
					started = time.monotonic_ns()
					result = subprocess.run(command + ["--quarantine-language", lang],
						env=os.environ | {"WD_GRAPH_WAKE_PRIORITY": "en" if lang == "fr" else "fr"},
						capture_output=True, text=True, timeout=100)
					wall = round((time.monotonic_ns() - started) / 1e6, 3)
					assert (result.returncode == 0) == success, (result.stdout, result.stderr)
					new = set((state / "maintenance-runs").glob("report-*.zip")) - before
					assert len(new) == 1
					with zipfile.ZipFile(new.pop()) as archive:
						summary = json.loads(archive.read("summary.json"))
						peer = "en" if lang == "fr" else "fr"
						assert summary["maintenance_order"] == [lang], summary
						assert summary["wikis"][peer]["status"] == "preflight-only", summary
						assert summary["quarantine_recovery"]["attempts"] == 1
						assert summary["quarantine_recovery"]["automatic_retry"] is False
						assert not any(name.startswith(peer + "-maintain-reviewed") for name in archive.namelist())
						rows = [json.loads(line) for line in archive.read(lang + "-maintain-reviewed.jsonl").splitlines()]
						maintained = [row for row in rows if row["event"] == "maintained"]
						assert len(maintained) == 1, rows[-5:]
						receipt = maintained[0]
						if success:
							assert summary["status"] == "complete", summary
							assert receipt["processed_sources"] >= 1, receipt
							assert receipt["acknowledged"] == fixtures[lang]["tokens"], receipt
							assert receipt["quarantine_publication"]["status"] == "quarantine-recovered", receipt
							assert summary["wikis"][lang]["outcome_unverified"] is False
							print("WD_GRAPH_QUARANTINE_FULL_PATH " + json.dumps({
								"language": lang, "states": fixtures[lang]["states"], "index_rows": fixtures[lang]["index_rows"],
								"wall_ms": wall, "phase_elapsed_ms": summary["phase_elapsed_ms"],
								"maintenance_ms": receipt["elapsed_ms"],
								"state_boundary_ms": receipt["quarantine_publication"]["state_boundary_ms"],
								"acknowledged": receipt["acknowledged"], "processed_sources": receipt["processed_sources"],
								"real_saved_pages": True, "synthetic_editorial_fixture": True, "http": False,
								"production_deployment_lock": False}, separators=(",", ":"), allow_nan=False))
						else:
							assert summary["status"] == "blocked" and receipt["reason"] == "quarantine-absent", (summary, receipt)
						for path, content in originals.items():
							assert path.read_bytes() == content, path

				invoke("fr", True)
				action("en", "unchanged")
				action("fr", "recovered")
				invoke("en", True)
				action("fr", "unchanged")
				action("en", "recovered")
				invoke("fr", False)
				action("fr", "unchanged")
				action("en", "unchanged")
				for lang, (process, log) in processes.items():
					process.stdin.write("finish\n")
					process.stdin.flush()
					process.stdin.close()
					assert process.wait(timeout=30) == 0, log.read_text()[-5000:]
					assert "WD_GRAPH_QUARANTINE_LAUNCHER_NATIVE=PASS " + lang in log.read_text()
				print("WD_GRAPH_QUARANTINE_BILINGUAL_LAUNCHER=PASS mysql")
			finally:
				for process, log in processes.values():
					if process.poll() is None:
						try:
							process.stdin.close()
							process.wait(timeout=15)
						except (OSError, subprocess.TimeoutExpired):
							process.kill()
							process.wait()
					if process.returncode:
						print(log.read_text(encoding="utf-8", errors="replace")[-5000:])
	finally:
		if created:
			assert extension.is_symlink() and extension.resolve() == ROOT
			extension.unlink()


if __name__ == "__main__":
	main(ordinary=True)
	main()
