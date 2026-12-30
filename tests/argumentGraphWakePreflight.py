#!/usr/bin/env python3
"""Measure the actual native preflights on two independent disposable wikis.

Measure actual read-only journal probes and preflights. The existing watcher
is exercised up to the guarded runner handoff; no writer or HTTP is started.
"""
import json
import os
from pathlib import Path
import runpy
import shutil
import signal
import statistics
import subprocess
import tempfile
import time

ROOT = Path(__file__).resolve().parents[1]
C = runpy.run_path(str(ROOT / "maintenance/runArgumentGraphDependencyObservation.py"))
LANGUAGES = ("en", "fr")
W = runpy.run_path(str(ROOT / "maintenance/watchArgumentGraphJournal.py"))


def collect(process, seconds):
	try:
		return process.communicate(timeout=seconds)
	except subprocess.TimeoutExpired:
		# Only private disposable test processes, never the deployed runner.
		os.killpg(process.pid, signal.SIGKILL)
		process.communicate()
		raise


def fixture(work, lang, php, processes):
	log = work / (lang + "-fixture.log")
	with log.open("wb") as stream:
		process = subprocess.Popen([php, str(ROOT / "tests/argumentGraphWakePreflight.php"), lang],
			stdin=subprocess.PIPE, stdout=stream, stderr=subprocess.STDOUT, start_new_session=True)
	processes[lang] = process, log
	deadline = time.monotonic() + 60
	while time.monotonic() < deadline:
		data = log.read_text(encoding="utf-8", errors="replace")
		for line in data.splitlines():
			if line.startswith("WD_GRAPH_PREFLIGHT_FIXTURE "):
				row = json.loads(line.split(" ", 1)[1])
				settings = Path(row["settings"])
				assert settings.is_file() and not settings.is_symlink()
				assert settings.parent.name.startswith("wikidebates-")
				probe_settings = Path(row["probe_settings"])
				assert probe_settings.is_file() and not probe_settings.is_symlink()
				assert probe_settings.parent == settings.parent
				assert row["reviewed_installation"]["checkpoint_state"] == "unsealed"
				assert process.poll() is None
				return row
		if process.poll() is not None:
			break
		time.sleep(0.05)
	raise RuntimeError("Disposable fixture failed: " + data[-2000:])


def benchmark(work, fixtures, php):
	assert fixtures["en"]["database_sha256"] != fixtures["fr"]["database_sha256"]
	baselines = {}
	samples = []
	for index in range(4):
		# Alternate the order to reduce cache warming and runner drift bias.
		for parallel in ((False, True) if index % 2 == 0 else (True, False)):
			mode = "parallel" if parallel else "sequential"

			def invoke(lang, action):
				assert action == "preflight"
				row = fixtures[lang]
				usage = work / ("%d-%s-%s.time" % (index, mode, lang))
				env = os.environ | {"WD_GRAPH_BASE_SETTINGS": row["settings"], "WD_GRAPH_SERVER": ""}
				command = ["/usr/bin/time", "-f", "%M %U %S", "-o", str(usage),
					php, str(ROOT / "maintenance/RunArgumentGraphCampaign.php"),
					"--conf", str(ROOT / "maintenance/ArgumentGraphSettings.php"),
					"--language", lang, "--campaign-id", row["token"],
					"--mode", "preflight", "--observe-review-installation"]
				process = subprocess.Popen(command, env=env, stdin=subprocess.DEVNULL,
					stdout=subprocess.PIPE, stderr=subprocess.PIPE, start_new_session=True)
				out, err = collect(process, 30)
				if process.returncode:
					raise RuntimeError("Native preflight failed: " + err.decode(errors="replace")[-2000:] +
						out.decode(errors="replace")[-2000:])
				events = []
				for line in out.decode().splitlines():
					try:
						event = json.loads(line)
					except ValueError:
						continue
					if isinstance(event, dict) and event.get("event") == "preflight":
						events.append(event)
				assert len(events) == 1
				event = events[0]
				assert event["ready"] is True and event["coverage_certified"] is False
				assert event["readers_enabled"] is False
				assert event["database_sha256"] == row["database_sha256"]
				assert event["reviewed_installation"] == row["reviewed_installation"]
				assert event["capture"]["matched_triggers"] == 21
				assert len(event["tables"]) == 3 and not event["foreign_tables"]
				proof = tuple(event[key] for key in ("runtime_sha256", "maintenance_compatibility_sha256",
					"reviewed_installation", "database_sha256"))
				assert all(isinstance(value, str) and len(value) == 64 for value in proof[:2])
				rss, user, system = map(float, usage.read_text().split())
				return proof, rss, (user + system) * 1000

			started = time.monotonic_ns()
			results = C["preflight_pair"](invoke, True, "fr" if parallel else None)
			wall = (time.monotonic_ns() - started) / 1000000
			for lang, (proof, _, _) in results.items():
				assert baselines.setdefault(lang, proof) == proof, "Native proof changed between modes"
			samples.append({"pair": index, "mode": mode, "wall_ms": round(wall, 3),
				"child_cpu_ms": round(sum(result[2] for result in results.values()), 3),
				"max_child_rss_kib": int(max(result[1] for result in results.values())),
				"sum_child_peak_rss_kib": int(sum(result[1] for result in results.values()))})
	medians = {}
	for mode in ("sequential", "parallel"):
		group = [row for row in samples if row["mode"] == mode]
		medians[mode] = {key: round(statistics.median(row[key] for row in group), 3)
			for key in ("wall_ms", "child_cpu_ms", "max_child_rss_kib", "sum_child_peak_rss_kib")}
	return {"samples": samples, "medians": medians, "php": "8.4", "distinct_databases": True,
		"native_proofs_equal": True, "limitations": "CI fixture; sum of child RSS peaks is not simultaneous RSS"}


def probe_handoff(work, fixtures, php):
	"""Actual watcher loop and native PHP probes; stop before writer invocation."""
	class Handoff(Exception):
		pass
	commands = {}
	for lang in LANGUAGES:
		env = os.environ | {"WD_GRAPH_BASE_SETTINGS": fixtures[lang]["probe_settings"], "WD_GRAPH_SERVER": ""}
		commands[lang] = ([php, str(ROOT / "maintenance/ProbeArgumentGraphJournal.php"),
			"--conf", str(ROOT / "maintenance/ArgumentGraphSettings.php"),
			"--samples", "1", "--interval-ms", "250"], env)
		# Verify each real CLI status separately, since read_pair may stop
		# the other read-only process as soon as it finds a dirty wiki.
		result = subprocess.run(commands[lang][0], env=env, capture_output=True, timeout=15)
		assert result.returncode == 0, result.stderr.decode(errors="replace")[-2000:]
		assert W["parse_hint"](result.stdout, lang) == ("dirty" if lang == "fr" else "idle")
	directories = (work / "fr-queue", work / "en-queue")
	for path in directories:
		path.mkdir(mode=0o700)
		(path / "locks").mkdir(mode=0o700)
	web = work / "web"
	stamps = lambda: tuple(W["mutation_stamp"](path, web)[1] for path in directories)
	marker = directories[0] / "locks" / "graph-mutation-hint"
	results = []
	for interval in (250, 1000):
		for sample in range(3):
			previous = stamps()
			priority = []
			trace = {}
			def tick(seconds):
				# Publish immediately after the idle snapshot, giving a
				# deliberately near-worst polling phase for this cadence.
				if "signal" not in trace:
					temp = marker.with_name(".fixture-marker")
					temp.touch(mode=0o600)
					os.replace(temp, marker)
					trace["signal"] = time.monotonic_ns()
				time.sleep(seconds)
			def probe(budget, interval_ms, single=False, language=None):
				assert single and language == "fr"
				trace["probe"] = time.monotonic_ns()
				with tempfile.TemporaryFile() as lock:
					return W["read_pair"]({language: commands[language]}, time.monotonic() + budget, lock.fileno(),
						on_dirty=priority.append)
			def wake():
				trace["handoff"] = time.monotonic_ns()
				raise Handoff()
			def no_cursor(_):
				raise AssertionError("Dirty marker must not advance the idle cursor")
			try:
				W["serve_queue_hints"](15, interval, directories, web, probe, wake,
					previous, no_cursor, lambda: "ready", sleep=tick, mutation_only=True, settle_seconds=4)
			except Handoff:
				pass
			assert priority == ["fr"], priority
			assert trace["signal"] <= trace["probe"] <= trace["handoff"]
			results.append({"interval_ms": interval, "sample": sample,
				"marker_to_probe_ms": round((trace["probe"] - trace["signal"]) / 1e6, 3),
				"probe_to_handoff_ms": round((trace["handoff"] - trace["probe"]) / 1e6, 3),
				"marker_to_handoff_ms": round((trace["handoff"] - trace["signal"]) / 1e6, 3)})
	return {"samples": results, "native_probe_priority": "fr", "writer_started": False,
		"limitations": "Synthetic marker, near-worst polling phase, no deployment lock or actual writer"}


def main():
	assert os.environ.get("GITHUB_ACTIONS") == os.environ.get("CI") == "true"
	assert os.environ.get("WD_TEST_DISPOSABLE_MARIADB") == "1"
	php = shutil.which("php")
	assert php and Path("/usr/bin/time").is_file()
	with tempfile.TemporaryDirectory() as directory:
		work = Path(directory)
		processes = {}
		report = None
		try:
			fixtures = {lang: fixture(work, lang, php, processes) for lang in LANGUAGES}
			report = benchmark(work, fixtures, php)
			report["probe_handoff"] = probe_handoff(work, fixtures, php)
		finally:
			for process, _ in processes.values():
				if process.stdin is not None:
					process.stdin.close()
					process.stdin = None
			for process, log in processes.values():
				collect(process, 30)
				if process.returncode or "WD_GRAPH_PREFLIGHT_FIXTURE_UNCHANGED" not in log.read_text():
					raise RuntimeError("Fixture final verification failed: " + log.read_text()[-2000:])
		print("WD_GRAPH_WAKE_PREFLIGHT_BENCHMARK " + json.dumps(report, separators=(",", ":"), allow_nan=False))


if __name__ == "__main__":
	main()
