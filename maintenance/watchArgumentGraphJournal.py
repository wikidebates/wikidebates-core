#!/usr/bin/env python3
"""Optional bounded journal observer; reuse the private reviewed minute runner.

Default: observe only. No installation or cron modifications. A wakeup is a
hint, not authority to repair or read; the existing runner owns all guards.
"""
import argparse
import fcntl
import json
import os
from pathlib import Path
import resource
import runpy
import shutil
import stat
import subprocess
import tempfile
import time

LANGUAGES = ("fr", "en")
PRODUCTION = Path("/home/users/webmaster/www/farm.wikidebates.org/w")
MAX_OUTPUT = 4096


class RunnerUnavailable(RuntimeError):
	"""A fixed diagnostic code, never the private crontab or error text."""


def reviewed_runner(validate, state, read=None):
	if read is None:
		read = subprocess.check_output
	try:
		raw = read(["crontab", "-l"], stderr=subprocess.PIPE)
	except BlockingIOError:
		raise
	except PermissionError:
		raise RunnerUnavailable("cron-read-denied") from None
	except subprocess.CalledProcessError as error:
		detail = (error.stderr or b"").lower()
		denied = b"permission denied" in detail or b"operation not permitted" in detail
		raise RunnerUnavailable("cron-read-denied" if denied else "cron-read-failed") from None
	except (OSError, subprocess.SubprocessError):
		raise RunnerUnavailable("cron-read-failed") from None
	try:
		return validate(raw, state)
	except BlockingIOError:
		raise
	except (OSError, ValueError, RuntimeError, KeyError, TypeError, subprocess.SubprocessError):
		raise RunnerUnavailable("cron-runner-rejected") from None


def parse_hint(raw, language):
	if len(raw) > MAX_OUTPUT:
		return "unavailable"
	try:
		row = json.loads(raw)
		if row["type"] != "wd-graph-journal-probe" or row["language"] != language or \
			row["status"] not in ("idle", "dirty", "quarantined", "unavailable"):
			return "unavailable"
		if type(row["samples"]) is not int or not 1 <= row["samples"] <= 30:
			return "unavailable"
		return row["status"]
	except (ValueError, KeyError, TypeError):
		return "unavailable"


def read_pair(commands, deadline, lock_fd, spawn=subprocess.Popen, clock=time.monotonic, sleep=time.sleep,
		on_dirty=None):
	"""Stop the other READ-ONLY probe promptly on a dirty or failed result."""
	children = {}
	files = {}
	try:
		for lang in LANGUAGES:
			command, env = commands[lang]
			files[lang] = tempfile.TemporaryFile()
			children[lang] = spawn(command, env=env, stdin=subprocess.DEVNULL,
				stdout=files[lang], stderr=subprocess.DEVNULL, pass_fds=(lock_fd,))
		results = {}
		while clock() < deadline:
			for lang, process in children.items():
				if lang in results:
					continue
				code = process.poll()
				if code is None:
					continue
				files[lang].seek(0)
				status = parse_hint(files[lang].read(MAX_OUTPUT + 1), lang) if code == 0 else "unavailable"
				results[lang] = status
				if status in ("unavailable", "quarantined"):
					return status
			if "dirty" in results.values():
				# An already observed dirty wiki is only a scheduling hint.
				# If both finished dirty, retain the companion's usual order.
				if on_dirty is not None:
					on_dirty(next(lang for lang in ("en", "fr") if results.get(lang) == "dirty"))
				return "dirty"
			if len(results) == len(LANGUAGES):
				return "idle"
			sleep(min(0.1, max(0, deadline - clock())))
		return "unavailable"
	finally:
		# Never terminate the maintenance runner: these children are exclusively
		# the read-only CLI probes. No locks or writes from the worker are ours.
		for process in children.values():
			if process.poll() is None:
				process.terminate()
		for process in children.values():
			try:
				process.wait(timeout=2)
			except subprocess.TimeoutExpired:
				process.kill()
				process.wait()
		for file in files.values():
			file.close()


def busy(path):
	"""Observe the existing launcher lock without creating or replacing it."""
	fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
	try:
		info = os.fstat(fd)
		if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or \
			info.st_nlink != 1 or stat.S_IMODE(info.st_mode) != 0o600:
			raise ValueError("Invalid launcher lock")
		try:
			fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
			return False
		except BlockingIOError:
			return True
	finally:
		os.close(fd)


def present(path):
	# A broken symlink is also a reason to abstain.
	return path.exists() or path.is_symlink()


def private_lock(path):
	fd = os.open(path, os.O_RDWR | os.O_CREAT | os.O_NOFOLLOW | os.O_NONBLOCK, 0o600)
	try:
		info = os.fstat(fd)
		if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or \
			info.st_nlink != 1 or stat.S_IMODE(info.st_mode) != 0o600:
			raise ValueError("Invalid observer lock")
		fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
		return fd
	except BaseException:
		os.close(fd)
		raise


def directory_stamp(path, webroot):
	"""A private existing queue directory's identity, never its record contents."""
	path = path.expanduser().absolute()
	if path.resolve(strict=True) != path or path.is_relative_to(webroot):
		raise ValueError("Expected a canonical queue outside the web root")
	info = path.lstat()
	if not stat.S_ISDIR(info.st_mode) or info.st_uid != os.getuid() or stat.S_IMODE(info.st_mode) != 0o700:
		raise ValueError("Expected a private queue directory")
	return (info.st_dev, info.st_ino, info.st_mtime_ns, info.st_ctime_ns)


def active_queue_locks(directories, webroot):
	"""Non-authoritative liveness for a bounded web move-response wait."""
	fds = []
	try:
		for path in directories:
			directory_stamp(path, webroot)
			directory_stamp(path / "locks", webroot)
			fds.append(private_lock(path / "locks" / "graph-wakeup-active.lock"))
		return fds
	except BaseException:
		for fd in fds:
			os.close(fd)
		raise


def mutation_stamp(path, webroot):
	"""Only the private, empty post-commit signal; never cache record churn."""
	locks = directory_stamp(path / "locks", webroot)
	try:
		info = (path / "locks" / "graph-mutation-hint").lstat()
	except FileNotFoundError:
		return locks[:2], (0, 0, 0, 0)
	if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or \
		info.st_nlink != 1 or stat.S_IMODE(info.st_mode) != 0o600 or info.st_size != 0:
		raise ValueError("Invalid graph mutation hint")
	return locks[:2], (info.st_dev, info.st_ino, info.st_mtime_ns, info.st_ctime_ns)


def observe_queue_hints(seconds, interval_ms, directories, webroot, probe,
		wake=None, clock=time.monotonic, sleep=time.sleep):
	"""Only directory metadata while idle; SQL confirms a changed hint.

	The existing queue publishes records by atomic rename. Background queue
	maintenance can also change the directory, and events can be missed
	across windows. No hint provides graph authority; cron is unchanged.
	Only a confirmed dirty journal may wake the existing reviewed runner.
	"""
	deadline = clock() + seconds
	def snapshot():
		return tuple(directory_stamp(path, webroot) for path in directories)
	previous = snapshot()
	checks = 0
	while deadline - clock() >= 3:
		sleep(min(interval_ms / 1000, max(0, deadline - clock() - 3)))
		current = snapshot()
		if any(a[:2] != b[:2] for a, b in zip(previous, current)):
			return "hint-directory-replaced", checks
		if current == previous:
			if deadline - clock() <= 3:
				break
			continue
		previous = current
		checks += 1
		status = probe(min(6, deadline - clock()), interval_ms, single=True)
		if status == "dirty" and wake is not None and deadline - clock() >= 3:
			return wake(), checks
		if status != "idle":
			return status, checks
	return "no-dirty-hint", checks


def read_queue_cursor(path):
	"""A private bounded metadata watermark; never proof of a clean graph."""
	if not present(path):
		return None
	fd = os.open(path, os.O_RDONLY | os.O_NOFOLLOW | os.O_NONBLOCK)
	with os.fdopen(fd, "rb") as file:
		info = os.fstat(file.fileno())
		if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or \
			info.st_nlink != 1 or stat.S_IMODE(info.st_mode) != 0o600 or not 0 < info.st_size <= 4096:
			raise ValueError("Invalid queue observation cursor")
		raw = file.read(4097)
		if len(raw) > 4096:
			raise ValueError("Queue observation cursor too large")
		data = json.loads(raw)
		stamps = data["stamps"]
		if data.get("schema") != 1 or not isinstance(stamps, list) or len(stamps) != 2 or any(
			not isinstance(row, list) or len(row) != 4 or
			any(type(value) is not int or value < 0 for value in row) for row in stamps):
			raise ValueError("Invalid queue observation cursor")
		return tuple(tuple(row) for row in stamps)


def serve_queue_hints(seconds, interval_ms, directories, webroot, probe, wake,
		previous, save_cursor, eligible, clock=time.monotonic, sleep=time.sleep, mutation_only=False,
		settle_seconds=0):
	"""Bounded recurring observer; retain unconfirmed changes across windows.

	A successful shell exit is not evidence that the journal is clean.
	Advance the watermark only for the metadata observed BEFORE an actual
	idle SQL probe. Later changes, incomplete repairs and lock contention
	remain due, including across successive minute invocations.
	"""
	deadline = clock() + seconds
	def snapshot():
		dirs = tuple(directory_stamp(path, webroot) for path in directories)
		identity = tuple(row[:2] for row in dirs)
		if mutation_only:
			hints = tuple(mutation_stamp(path, webroot) for path in directories)
			return identity + tuple(row[0] for row in hints), tuple(row[1] for row in hints)
		return identity, dirs
	identity, _ = snapshot()
	probes = wakes = 0
	last = "no-dirty-hint"
	# Keep the durable watermark behind a real changed marker until the
	# follow-up SQL checks also succeed. If a tail is interrupted or busy,
	# the next minute window sees the original unconfirmed editorial hint.
	settling = None
	settle_started = settle_next = 0
	settle_checks = 0
	while clock() < deadline:
		current_identity, current = snapshot()
		if current_identity != identity:
			return "hint-directory-replaced", probes, wakes
		if current == previous:
			sleep(min(interval_ms / 1000, max(0, deadline - clock())))
			continue
		if settling is not None and current != settling:
			# New editorial work gets priority over a settling check.
			settling = None
		if settling is not None and (clock() < settle_next or probes >= 8):
			sleep(min(interval_ms / 1000, max(0, deadline - clock())))
			continue
		if probes >= 12 or wakes >= 4:
			return "service-budget", probes, wakes
		if deadline - clock() < 3:
			return "hint-deferred", probes, wakes
		gate = eligible()
		if gate != "ready":
			last = gate
			sleep(min(0.5, max(0, deadline - clock())))
			continue
		probes += 1
		status = probe(min(6, deadline - clock()), interval_ms, single=True)
		if status == "idle":
			last = "service-clean" if wakes else "no-dirty-hint"
			if settle_seconds > 0 and previous is not None:
				if settling is None:
					settling = current
					settle_started = clock()
					settle_next = clock() + min(1.0, settle_seconds)
					settle_checks = 0
					continue
				settle_checks += 1
				if settle_checks < 2:
					settle_next = max(clock() + 0.25, settle_started + settle_seconds)
					continue
			save_cursor(current)
			previous = current
			settling = None
			continue
		if status == "dirty":
			# A tail found real late SQL work even without a new marker.
			# Restart settling after its next clean probe; no watermark
			# advancement on a successful (possibly skipped) shell exit.
			settling = None
			if deadline - clock() < 3:
				return "hint-deferred", probes, wakes
			status = wake()
			if status.startswith("runner-returned-"):
				wakes += 1
			if status == "runner-returned-zero":
				last = status
				sleep(min(interval_ms / 1000, max(0, deadline - clock())))
				continue
		if status in ("wake-paused", "wake-deferred", "maintenance-busy", "deployment-busy", "deployment-hold"):
			last = status
			sleep(min(0.5, max(0, deadline - clock())))
			continue
		return status, probes, wakes
	if settling is not None:
		return "hint-deferred", probes, wakes
	return last, probes, wakes


def observe_window(seconds, interval_ms, probe, wake=None, clock=time.monotonic, sleep=time.sleep):
	"""One bounded window and at most one extra pass, even on failure.

	A new genuine mutation after that pass is left to the original cron.
	The writer is never timed out, interrupted or retried by this observer.
	"""
	deadline = clock() + seconds
	batches = 0
	observed = False
	while deadline - clock() >= 3:
		# Short shared-lock windows leave exclusive deploys a chance to enter.
		budget = min(12, deadline - clock())
		batches += 1
		status = probe(budget, interval_ms)
		if status == "dirty":
			# Do not start a writer at the end of the observation window.
			if wake is not None and deadline - clock() >= 3:
				return wake(), batches
			return "dirty", batches
		if status == "maintenance-busy":
			sleep(min(1, max(0, deadline - clock())))
			continue
		if status != "idle":
			return status, batches
		observed = True
		sleep(min(0.25, max(0, deadline - clock())))
	return ("idle" if observed else "maintenance-busy"), batches


def start_guarded_runner(path, cwd, guard_fd, spawn=subprocess.Popen, preferred=None):
	# A waiting shell retains the same open lock description even if the
	# observer is interrupted. Do not exec the runner from this shell and
	# do not use subprocess.run(), which can kill its child on interruption.
	env = os.environ.copy()
	# Do not inherit a stale hint from a previous or manually started window.
	env.pop("WD_GRAPH_WAKE_PRIORITY", None)
	if preferred in LANGUAGES:
		env["WD_GRAPH_WAKE_PRIORITY"] = preferred
	return spawn(["/bin/sh", "-c", '/bin/sh "$1"; rc=$?; exit "$rc"',
		"graph-wakeup", str(path)], cwd=cwd, env=env, stdin=subprocess.DEVNULL,
		stdout=subprocess.DEVNULL, stderr=subprocess.DEVNULL, pass_fds=(guard_fd,))


def guarded_wakeup(state, acquire, eligible, invoke):
	try:
		fd = acquire(state)
	except BlockingIOError:
		return "wake-paused"
	try:
		if not eligible():
			return "wake-deferred"
		return invoke(fd)
	finally:
		os.close(fd)


def main():
	os.umask(0o077)
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument("--directory", type=Path, default=Path.home() / "wd-graph-experiment-7e7eba0/state")
	parser.add_argument("--review-directory", type=Path, default=Path.home() / "files/wikidebates-graph-reviews")
	parser.add_argument("--seconds", type=int, default=45)
	parser.add_argument("--interval-ms", type=int, default=1000)
	parser.add_argument("--hint-fr", type=Path, help="Existing private FR cache preparation queue")
	parser.add_argument("--hint-en", type=Path, help="Existing private EN cache preparation queue")
	parser.add_argument("--wake", action="store_true", help="Explicitly allow the existing minute runner to be woken")
	parser.add_argument("--service", action="store_true", help="Recurring bounded queue-hint window with a private watermark")
	args = parser.parse_args()
	if not 5 <= args.seconds <= (60 if args.service else 50) or not 250 <= args.interval_ms <= 2000:
		parser.error("Expected a bounded observation window and 250–2000 ms")
	if args.service and not args.wake:
		parser.error("Service requires explicit wake authorization")
	if (args.hint_fr is None) != (args.hint_en is None) or (args.wake and args.hint_fr is None):
		parser.error("Both queue hints are required for wake mode")
	mw = PRODUCTION.resolve(strict=True)
	root = (mw / "extensions/Wikidebates/maintenance").resolve(strict=True)
	probe_root = Path(__file__).resolve().parent
	if probe_root != root and args.wake:
		parser.error("Wake mode requires the actual installed observer")
	# Resolve the same private campaign and lock helpers as the ordinary
	# launcher. They remain the sole authority for the subsequent repair.
	I = runpy.run_path(str(mw / "maintenance/inspectGraphRelease.py"))
	if args.wake and (I.get("WAKEUP_EXCLUSION_VERSION") != 1 or
		not callable(I.get("acquire_wakeup_exclusion"))):
		parser.error("Install the compatible passive cron exclusion guard first")
	L = runpy.run_path(str(root / "runArgumentGraphCampaign.py"))
	F = runpy.run_path(str(mw / "maintenance/withFarmDeploymentLock.py"))
	state = args.directory.expanduser().absolute()
	active = args.review_directory.expanduser().absolute()
	if not state.is_dir() or not active.is_dir():
		parser.error("Original private campaign and review directories required")
	state = L["private_dir"](state)
	active = L["private_dir"](active)
	php = shutil.which("php")
	if not php:
		parser.error("PHP not found")

	def blocked():
		return any(present(state / name) for name in (
			L["HANDOFF_FILE"], L["DEPLOYMENT_HOLD_FILE"], I["T"]["PROGRESS"]
		))

	def settings():
		plan = L["load"](state / "campaign.json")
		binding = plan["binding"]
		if binding["mediawiki"] != str(mw) or set(binding["config"]) != set(LANGUAGES):
			raise ValueError("Campaign binding differs")
		for lang in LANGUAGES:
			review = L["load"](active / (lang + "-review.json"))
			L["validate_review"](review, lang, state, plan)
		return binding["config"]

	def runner():
		return reviewed_runner(I["cron_runner"], state)

	preferred = None

	def note_dirty(language):
		nonlocal preferred
		preferred = language

	def probe(budget, interval_ms, single=False):
		nonlocal preferred
		preferred = None
		start = time.monotonic()
		try:
			fd = F["acquire_lock"](F["LOCK_DIR"], shared=True, wait_seconds=0)
		except BlockingIOError:
			return "deployment-busy"
		try:
			if blocked():
				return "deployment-hold"
			if busy(state / "launcher.lock"):
				return "maintenance-busy"
			config = settings()
			samples = 1 if single else max(1, min(30, int((budget - 2) * 1000 / interval_ms) + 1))
			commands = {}
			for lang in LANGUAGES:
				item = config[lang]
				env = os.environ.copy()
				env.update(MW_INSTALL_PATH=str(mw), WD_GRAPH_BASE_SETTINGS=item["base"],
					WD_GRAPH_SERVER=item["server"] or "")
				command = [php, str(probe_root / "ProbeArgumentGraphJournal.php"),
					"--conf", str(root / "ArgumentGraphSettings.php"),
					"--samples", str(samples), "--interval-ms", str(interval_ms)]
				if item["wiki"]:
					command.extend(["--wiki", item["wiki"]])
				if item["server"]:
					command.extend(["--server", item["server"]])
				commands[lang] = command, env
			return read_pair(commands, start + budget, fd, on_dirty=note_dirty)
		finally:
			os.close(fd)

	def service_eligible():
		if blocked():
			return "deployment-hold"
		if busy(state / "launcher.lock"):
			return "maintenance-busy"
		exclusion = state / "journal-wakeup-exclusion.lock"
		if present(exclusion) and busy(exclusion):
			return "wake-paused"
		return "ready"

	def wake():
		# Only the actual extra pass holds the exclusion guard; idle
		# observation never prevents a passive cron proof. The original
		# minute runner still owns deployment and launcher locking.
		def eligible():
			return not blocked() and not busy(state / "launcher.lock") and runner() == original

		def invoke(guard_fd):
			process = start_guarded_runner(original[0], mw, guard_fd, preferred=preferred)
			return "runner-returned-zero" if process.wait() == 0 else "runner-returned-nonzero"

		return guarded_wakeup(state, I["acquire_wakeup_exclusion"], eligible, invoke)

	# The observer lock is separate from all write and deployment authority.
	# Its sole purpose is to exclude duplicate optional observers.
	fd = None
	active_fds = []
	wakes = 0
	reason = None
	phase = "observer-lock"
	start = time.monotonic()
	before = resource.getrusage(resource.RUSAGE_CHILDREN)
	try:
		if args.wake:
			lock_deadline = time.monotonic() + (3 if args.service else 0)
			while True:
				try:
					fd = private_lock(state / "journal-observer.lock")
					break
				except BlockingIOError:
					if time.monotonic() >= lock_deadline:
						raise
					time.sleep(0.1)
		phase = "runner-discovery"
		original = runner() if args.wake else None
		phase = "queue-identity"
		if args.hint_fr is not None:
			if args.hint_fr.resolve(strict=True) == args.hint_en.resolve(strict=True):
				raise ValueError("Expected distinct queue directories")
			directories = (args.hint_fr, args.hint_en)
			if args.wake:
				phase = "queue-lock"
				active_fds = active_queue_locks(directories, mw)
			phase = "observation"
			if args.service:
				# Separate cursor: the old directory-metadata observation
				# must never be treated as a confirmed editorial watermark.
				cursor = state / "journal-observer-edit-cursor.json"
				phase = "cursor-read"
				previous = read_queue_cursor(cursor)
				phase = "observation"
				status, batches, wakes = serve_queue_hints(args.seconds, args.interval_ms,
					directories, mw, probe, wake, previous,
					lambda stamps: L["save"](cursor, {"schema": 1, "stamps": stamps}), service_eligible,
					mutation_only=True, settle_seconds=4)
			else:
				status, batches = observe_queue_hints(args.seconds, args.interval_ms,
					directories, mw, probe, wake if args.wake else None)
				wakes = int(status.startswith("runner-returned-"))
		else:
			phase = "observation"
			status, batches = observe_window(args.seconds, args.interval_ms, probe)
	except RunnerUnavailable as error:
		status, batches = "unavailable", 0
		reason = str(error)
	except BlockingIOError:
		status, batches = "observer-busy", 0
	except (OSError, ValueError, RuntimeError, KeyError, TypeError, subprocess.SubprocessError):
		status, batches = "unavailable", 0
		reason = phase + "-failed"
	finally:
		for active_fd in active_fds:
			os.close(active_fd)
		if fd is not None:
			os.close(fd)
	after = resource.getrusage(resource.RUSAGE_CHILDREN)
	print(json.dumps({
		"type": "wd-graph-wakeup-observation", "wake_enabled": args.wake,
		"observation": "queue-hints" if args.hint_fr is not None else "sql-polling",
		"status": status, "batches": batches, "wakes": wakes, "service": args.service,
		**({"reason": reason or "observation-unavailable"} if status == "unavailable" else {}),
		"elapsed_ms": round((time.monotonic() - start) * 1000, 3),
		"child_cpu_ms": round((after.ru_utime + after.ru_stime - before.ru_utime - before.ru_stime) * 1000, 3),
		"child_max_rss_kib": after.ru_maxrss,
	}, separators=(",", ":"), allow_nan=False))
	# A successful original shell exit is not proof of graph availability.
	# The ordinary private reports and reader fence remain the evidence.
	return 1 if status in ("unavailable", "runner-returned-nonzero") else 0


if __name__ == "__main__":
	raise SystemExit(main())
