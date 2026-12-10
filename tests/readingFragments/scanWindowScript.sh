#!/bin/sh
# Standalone safety tests; never contact MediaWiki or public HTTP.
set -eu
repo=$(CDPATH= cd "$(dirname "$0")/../.." && pwd -P)
temp=$(mktemp -d)
trap 'rm -rf "$temp"' EXIT HUP INT TERM
mkdir -p "$temp/home" "$temp/bin"
echo 0 > "$temp/count"

cat > "$temp/bin/cache-window-php" <<'STUB'
#!/bin/sh
set -eu
if [ -n "${WD_CACHE_WINDOW_TEST_REAL_LOCK:-}" ]; then
	if [ "$1" = "-r" ]; then
		# JSON parsing runs outside the deployment lock.
		test -z "${WD_FARM_DEPLOY_LOCK_FD:-}"
		test -z "${WD_FARM_DEPLOY_LOCK_MODE:-}"
		flock -n "$WD_CACHE_WINDOW_TEST_REAL_LOCK" true
	else
		# A real maintenance child inherits the open shared lock and
		# excludes a deployer, while another shared reader may enter.
		test "${WD_FARM_DEPLOY_LOCK_MODE:-}" = shared
		test -n "${WD_FARM_DEPLOY_LOCK_FD:-}"
		flock -sn "$WD_CACHE_WINDOW_TEST_REAL_LOCK" true
		if flock -n "$WD_CACHE_WINDOW_TEST_REAL_LOCK" true; then
			echo 'Deployment was not excluded by the maintenance child' >&2
			exit 2
		fi
	fi
fi
if [ "$1" = "-r" ]; then
	exec php "$@"
fi
case "$2" in
	Wikidebates:prepareParallelCaches)
		case " $* " in
			*" --regime-refresh "*)
				case " $* " in
					*" --reviewed-graph "*) ;;
					*) exit 2 ;;
				esac
				case "${WD_CACHE_WINDOW_TEST_REGIME:-valid}" in
					valid) printf '%s\n' '{"type":"wikidebates-cache-regime-refresh-v1","wiki":"frwikidebates","preview_only":true,"execution_authorized":false,"regime":"massive","collection":"observed","retained":2}' ;;
					start) printf '%s\n' '{"type":"wikidebates-cache-regime-refresh-v1","wiki":"frwikidebates","preview_only":true,"execution_authorized":false,"regime":"massive","collection":"observed","retained":2,"schedule":{"action":"start"}}' ;;
					unsafe-start) printf '%s\n' '{"type":"wikidebates-cache-regime-refresh-v1","wiki":"frwikidebates","preview_only":true,"execution_authorized":false,"regime":"maintenance","collection":"observed","retained":1,"schedule":{"action":"start"}}' ;;
					invalid) printf '%s\n' '{"type":"wikidebates-cache-regime-refresh-v1","wiki":"frwikidebates","preview_only":false,"execution_authorized":true,"regime":"massive","collection":"DO_NOT_LOG_FIXTURE","retained":2}' ;;
					failed) echo 'DO_NOT_LOG_FIXTURE' >&2; exit 1 ;;
					*) exit 2 ;;
				esac
				exit 0 ;;
			*" --scheduled-reconstruction "*)
				for expected in --wiki=fr --execute --reviewed-graph --full-sweep --regime=maintenance \
					--workers=3 --active-workers=3 --max-seconds=900 --max-load=4 --reserve-mb=2048 \
					--max-health-ms=2500 --max-db-ms=500 --minerva-devices=android,iphone \
					--minerva-delay-ms=1500 --json; do
					case " $* " in *" $expected "*) ;; *) exit 2 ;; esac
				done
				case " $* " in *" --new-cycle "*|*" --trial "*) exit 2 ;; esac
				case "${WD_CACHE_WINDOW_TEST_SCHEDULE:-complete}" in
					complete|paused)
						printf '{"type":"wikidebates-parallel-backfill","wiki":"frwikidebates","mode":"execute","scheduled_reconstruction":true,"state":"%s","regime":"maintenance","trial":false,"start_after":0,"lane_count":3,"active_ceiling":3,"stop_requested":true,"last_failure":null,"reconstruction_cursor_before":37,"metrics":{"completed":10,"skipped":2,"deferred":1},"secret":"DO_NOT_LOG_FIXTURE"}\n' "$WD_CACHE_WINDOW_TEST_SCHEDULE" ;;
					maintenance|wait)
						printf '{"type":"wikidebates-parallel-backfill","wiki":"frwikidebates","mode":"execute","scheduled_reconstruction":true,"state":"schedule-deferred","schedule":{"action":"%s","reason":"DO_NOT_LOG_FIXTURE"}}\n' "$WD_CACHE_WINDOW_TEST_SCHEDULE" ;;
					invalid) echo 'DO_NOT_LOG_FIXTURE'; exit 0 ;;
					failed) echo 'DO_NOT_LOG_FIXTURE' >&2; exit 1 ;;
					*) exit 2 ;;
				esac
				exit 0 ;;
			*" --status "*) ;;
			*) echo 'Unexpected parallel command' >&2; exit 2 ;;
		esac
		case " $* " in
			*" --wiki=fr "*) wiki=fr ;;
			*" --wiki=en "*) wiki=en ;;
			*) echo 'Unexpected wiki' >&2; exit 2 ;;
		esac
		# Exercise the new cross-wiki admission without changing the existing
		# legacy fixtures, which deliberately have no common gate identity.
		if [ -n "${WD_CACHE_WINDOW_TEST_RECONSTRUCTION:-}" ]; then
			gate=aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa
			case "$WD_CACHE_WINDOW_TEST_RECONSTRUCTION:$wiki" in
				mismatch:en) gate=bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb ;;
				disabled:fr) gate= ;;
			esac
			if { [ "$wiki" = en ] && [ "$WD_CACHE_WINDOW_TEST_RECONSTRUCTION" != terminal ] &&
				[ "$WD_CACHE_WINDOW_TEST_RECONSTRUCTION" != scheduled-own ] &&
				[ "$WD_CACHE_WINDOW_TEST_RECONSTRUCTION" != manual-stop ]; } ||
				{ [ "$wiki" = fr ] && { [ "$WD_CACHE_WINDOW_TEST_RECONSTRUCTION" = scheduled-own ] ||
					[ "$WD_CACHE_WINDOW_TEST_RECONSTRUCTION" = manual-stop ] ||
					[ "$WD_CACHE_WINDOW_TEST_RECONSTRUCTION" = both ]; }; } ||
				[ "$WD_CACHE_WINDOW_TEST_RECONSTRUCTION" = own ]; then
				rebuild_state=paused
				case "$WD_CACHE_WINDOW_TEST_RECONSTRUCTION" in
					running) rebuild_state=running ;;
					failed) rebuild_state=failed ;;
				esac
				scheduled=false
				manual_stop=false
				case "$WD_CACHE_WINDOW_TEST_RECONSTRUCTION:$wiki" in
					scheduled-own:fr|both:fr) scheduled=true ;;
					manual-stop:fr) scheduled=true; manual_stop=true ;;
				esac
				printf '{"type":"wikidebates-parallel-backfill","wiki":"%swikidebates","mode":"status","farm_gate_identity":"%s","checkpoint":{"state":"%s","start_after":0,"reconstruction_cursor_before":37,"scheduled_reconstruction":%s,"manual_stop_requested":%s}}\n' "$wiki" "$gate" "$rebuild_state" "$scheduled" "$manual_stop"
			else
				printf '{"type":"wikidebates-parallel-backfill","wiki":"%swikidebates","mode":"status","farm_gate_identity":"%s","checkpoint":{"state":"complete"}}\n' "$wiki" "$gate"
			fi
			exit 0
		fi
		state=complete
		if [ "$wiki" = en ] && [ "${WD_CACHE_WINDOW_TEST_EN:-}" = incomplete ]; then
			state=running
		elif [ "$wiki" = en ] && [ "${WD_CACHE_WINDOW_TEST_EN:-}" = retired ]; then
			state=retired
		elif [ "$wiki" = en ] && [ "${WD_CACHE_WINDOW_TEST_EN:-}" = trial-ended ]; then
			state=trial-ended
		fi
		if [ "$state" = trial-ended ]; then
			printf '{"type":"wikidebates-parallel-backfill","wiki":"%swikidebates","mode":"status","checkpoint":{"state":"trial-ended","trial":true}}\n' "$wiki"
		else
			printf '{"type":"wikidebates-parallel-backfill","wiki":"%swikidebates","mode":"status","checkpoint":{"state":"%s"}}\n' "$wiki" "$state"
		fi
		;;
	Wikidebates:prepareDailyCaches)
		for expected in "--wiki=fr" "--execute" "--limit=100" "--max-seconds=900" \
			"--max-load=6" "--queue-limit=30" "--minerva-delay-ms=1500" "--delay-ms=1000"; do
			case " $* " in
				*" $expected "*) ;;
				*) echo "Missing $expected" >&2; exit 2 ;;
			esac
		done
		count=$(cat "$WD_CACHE_WINDOW_TEST_COUNT")
		echo $((count + 1)) > "$WD_CACHE_WINDOW_TEST_COUNT"
		case "${WD_CACHE_WINDOW_TEST_MODE:-success}" in
			success)
				case "$count" in
					0) reason=limit ;;
					1) reason=time-budget ;;
					*) reason=cycle-complete ;;
				esac
				;;
			load) reason=system-load ;;
			graph) reason=graph-deferred ;;
			retry) reason=retry-required ;;
			failed-report)
				printf '%s\n' '{"type":"wikidebates-daily-cache-preparation","wiki":"frwikidebates","mode":"execute","stop_reason":"systemic-page-errors","queue_processed":1,"scan_processed":0,"scan_deferred":12,"last_page_id":100,"pages":[{"pageId":101,"phases":{"vector":"CREATED","minerva":"subprocess-exit-1"},"secret":"DO_NOT_LOG_FIXTURE"}]}'
				exit 1 ;;
			cookie-report)
				printf '%s\n' '{"type":"wikidebates-daily-cache-preparation","wiki":"frwikidebates","mode":"execute","stop_reason":"systemic-page-errors","queue_processed":1,"scan_processed":0,"scan_deferred":12,"last_page_id":100,"pages":[{"phases":{"vector":"RETRY_REVIEWED_COOKIE_CHRONOLOGY"},"secret":"DO_NOT_LOG_FIXTURE"}]}'
				exit 1 ;;
			unsafe-report)
				printf '%s\n' '{"type":"wikidebates-daily-cache-preparation","wiki":"frwikidebates","mode":"execute","stop_reason":"retry-required","queue_processed":0,"scan_processed":0,"scan_deferred":0,"last_page_id":100,"pages":[{"phases":{"reading":"DO_NOT_LOG_FIXTURE"}}]}'
				exit 1 ;;
			failed-raw) echo 'DO_NOT_LOG_FIXTURE' >&2; exit 9 ;;
			failed-success)
				printf '%s\n' '{"type":"wikidebates-daily-cache-preparation","wiki":"frwikidebates","mode":"execute","stop_reason":"limit","queue_processed":0,"scan_processed":1,"scan_deferred":0,"last_page_id":100}'
				exit 1 ;;
			invalid) echo 'not-json'; exit 0 ;;
			*) exit 2 ;;
		esac
		if [ "$reason" = system-load ] || [ "$reason" = graph-deferred ]; then
			handled=0
		else
			handled=10
		fi
		printf '{"type":"wikidebates-daily-cache-preparation","wiki":"frwikidebates","mode":"execute","stop_reason":"%s","queue_processed":0,"scan_processed":%s,"scan_deferred":0,"last_page_id":%s}\n' "$reason" "$handled" "$((count * 10 + handled))"
		;;
	*) echo 'Unexpected command' >&2; exit 2 ;;
esac
STUB
chmod 700 "$temp/bin/cache-window-php"

export HOME="$temp/home"
export WD_CACHE_WINDOW_LOCK_DIR="$temp/home/windows"
export WD_CACHE_WINDOW_PHP="$temp/bin/cache-window-php"
export WD_CACHE_WINDOW_TEST_COUNT="$temp/count"
export WD_CACHE_WINDOW_SECONDS=1800

export WD_CACHE_WINDOW_TEST_EN=incomplete
sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/incomplete.log"
grep -q 'reason=initial-backfill-incomplete' "$temp/incomplete.log"
test "$(cat "$temp/count")" -eq 0

export WD_CACHE_WINDOW_TEST_EN=retired
sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/success.log"
unset WD_CACHE_WINDOW_TEST_EN
grep -q 'reason=cycle-complete' "$temp/success.log"
test "$(cat "$temp/count")" -eq 3

export WD_CACHE_WINDOW_TEST_MODE=load
sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/load.log"
grep -q 'reason=system-load' "$temp/load.log"
test "$(cat "$temp/count")" -eq 4

export WD_CACHE_WINDOW_TEST_MODE=retry
if sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/retry.log" 2>&1; then
	echo 'Daily error incorrectly accepted' >&2
	exit 1
fi
grep -q 'reason=retry-required exit_code=0 phase=unknown failure=unknown' "$temp/retry.log"
test "$(cat "$temp/count")" -eq 5

export WD_CACHE_WINDOW_TEST_MODE=invalid
if sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/invalid.log" 2>&1; then
	echo 'Malformed maintenance report incorrectly accepted' >&2
	exit 1
fi
grep -q 'reason=invalid-batch-report' "$temp/invalid.log"

for mode in failed-report cookie-report unsafe-report failed-raw failed-success; do
	export WD_CACHE_WINDOW_TEST_MODE="$mode"
	before=$(cat "$temp/count")
	if sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/$mode.log" 2>&1; then
		echo 'Failed cache command incorrectly accepted' >&2
		exit 1
	fi
	test "$(cat "$temp/count")" -eq "$((before + 1))"
	if grep -q 'DO_NOT_LOG_FIXTURE\|CACHE_WINDOW_BATCH' "$temp/$mode.log"; then
		echo 'Unsafe or misleading failure output' >&2
		exit 1
	fi
done
grep -q 'reason=systemic-page-errors exit_code=1 phase=minerva failure=subprocess-exit-1' "$temp/failed-report.log"
grep -q 'reason=systemic-page-errors exit_code=1 phase=vector failure=RETRY_REVIEWED_COOKIE_CHRONOLOGY' "$temp/cookie-report.log"
grep -q 'reason=retry-required exit_code=1 phase=reading failure=unknown' "$temp/unsafe-report.log"
grep -q 'reason=cache-command-failed exit_code=9 diagnostic=unavailable' "$temp/failed-raw.log"
grep -q 'reason=cache-command-failed exit_code=1 diagnostic=unavailable' "$temp/failed-success.log"

export WD_CACHE_WINDOW_TEST_MODE=graph
before=$(cat "$temp/count")
sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/graph.log"
grep -q 'CACHE_WINDOW_BATCH wiki=fr reason=graph-deferred' "$temp/graph.log"
grep -q 'CACHE_WINDOW_END wiki=fr reason=graph-deferred' "$temp/graph.log"
test "$(cat "$temp/count")" -eq "$((before + 1))"
if grep -q 'CACHE_WINDOW_ERROR' "$temp/graph.log"; then
	exit 1
fi

if WD_CACHE_WINDOW_MINERVA_DELAY_MS=5 sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/pacing.log" 2>&1; then
	echo 'Unsafe Minerva pacing incorrectly accepted' >&2
	exit 1
fi
if WD_CACHE_WINDOW_PAGE_DELAY_MS=none sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/page-delay.log" 2>&1; then
	echo 'Malformed page pacing incorrectly accepted' >&2
	exit 1
fi
if WD_CACHE_WINDOW_QUEUE_LIMIT=101 sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/queue-limit.log" 2>&1; then
	echo 'Unsafe queue batch incorrectly accepted' >&2
	exit 1
fi

if sh "$repo/maintenance/scanCacheWindow.sh" unknown > "$temp/wiki.log" 2>&1; then
	echo 'Unknown wiki incorrectly accepted' >&2
	exit 1
fi
if WD_CACHE_WINDOW_SECONDS=1 sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/budget.log" 2>&1; then
	echo 'Invalid budget incorrectly accepted' >&2
	exit 1
fi
ln -s "$temp/does-not-exist" "$temp/home/windows/en.lock"
if sh "$repo/maintenance/scanCacheWindow.sh" en > "$temp/symlink.log" 2>&1; then
	echo 'Symlinked lock incorrectly accepted' >&2
	exit 1
fi

export WD_CACHE_WINDOW_TEST_EN=trial-ended
export WD_CACHE_WINDOW_TEST_MODE=success
echo 0 > "$temp/count"
sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/trial-ended.log"
grep -q 'reason=cycle-complete' "$temp/trial-ended.log"
test "$(cat "$temp/count")" -eq 3
unset WD_CACHE_WINDOW_TEST_EN

for mode in paused running; do
	echo 0 > "$temp/count"
	WD_CACHE_WINDOW_TEST_RECONSTRUCTION="$mode" sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/rebuild-$mode.log"
	test "$(cat "$temp/count")" -eq 3
	grep -q 'reason=cycle-complete' "$temp/rebuild-$mode.log"
done
for mode in mismatch disabled failed own; do
	echo 0 > "$temp/count"
	WD_CACHE_WINDOW_TEST_RECONSTRUCTION="$mode" sh "$repo/maintenance/scanCacheWindow.sh" fr > "$temp/rebuild-$mode.log"
	test "$(cat "$temp/count")" -eq 0
	grep -Eq 'reason=(peer-farm-gate-mismatch|initial-backfill-incomplete)' "$temp/rebuild-$mode.log"
done

echo '{"result":"PASS","check":"bounded scan, initial gate, collected trial gate, peer reconstruction gate, resource stop, malformed reports, fail-safe lock"}'

# Test the opt-in deployment wrapper in a disposable Farm layout. The
# simulated helper records only command classes, and never invokes SSH.
fixture="$temp/farm"
mkdir -p "$fixture/maintenance" "$fixture/extensions/Wikidebates/maintenance"
cp "$repo/maintenance/scanCacheWindow.sh" "$fixture/extensions/Wikidebates/maintenance/"
scan="$fixture/extensions/Wikidebates/maintenance/scanCacheWindow.sh"
cat > "$fixture/maintenance/withFarmDeploymentLock.py" <<'PY'
import os
import subprocess
import sys
from pathlib import Path

assert sys.argv[1:5] == ["--shared", "--wait", "0", "--"]
assert sys.argv[6] == "maintenance/run.php"
kind = {"Wikidebates:prepareParallelCaches": "status",
	"Wikidebates:prepareDailyCaches": "batch"}[sys.argv[7]]
if kind == "status" and "--regime-refresh" in sys.argv[8:]:
	kind = "regime"
if kind == "status" and "--scheduled-reconstruction" in sys.argv[8:]:
	kind = "scheduled"
assert {"status": "--status", "batch": "--execute", "regime": "--regime-refresh",
	"scheduled": "--scheduled-reconstruction"}[kind] in sys.argv[8:]
with open(os.environ["WD_CACHE_WINDOW_TEST_LOCK_LOG"], "a") as log:
	log.write(kind + "\n")
mode = os.environ["WD_CACHE_WINDOW_TEST_LOCK_MODE"]
if mode == "status-busy" or (mode == "next-batch-busy" and kind == "batch" and
	int(Path(os.environ["WD_CACHE_WINDOW_TEST_COUNT"]).read_text()) >= 1):
	print("Farm deployment/maintenance lock busy; no command executed.", file=sys.stderr)
	sys.exit(75)
if mode == "scheduled-busy" and kind == "scheduled":
	print("Farm deployment/maintenance lock busy; no command executed.", file=sys.stderr)
	sys.exit(75)
if mode == "other-75" and kind == "batch":
	print("DO_NOT_LOG_FIXTURE", file=sys.stderr)
	sys.exit(75)
sys.exit(subprocess.call(sys.argv[5:]))
PY
export WD_CACHE_WINDOW_DEPLOYMENT_LOCK=1
export WD_CACHE_WINDOW_TEST_MODE=success
export WD_CACHE_WINDOW_TEST_LOCK_LOG="$temp/deploy-lock-calls"
export WD_CACHE_WINDOW_TEST_LOCK_MODE=status-busy
echo 0 > "$temp/count"
sh "$scan" fr > "$temp/status-busy.log"
grep -q 'CACHE_WINDOW_SKIP wiki=fr reason=deployment-lock-busy' "$temp/status-busy.log"
test "$(cat "$temp/count")" -eq 0
test "$(cat "$WD_CACHE_WINDOW_TEST_LOCK_LOG")" = status

: > "$WD_CACHE_WINDOW_TEST_LOCK_LOG"
export WD_CACHE_WINDOW_TEST_LOCK_MODE=next-batch-busy
sh "$scan" fr > "$temp/next-batch-busy.log"
grep -q 'CACHE_WINDOW_BATCH wiki=fr reason=limit' "$temp/next-batch-busy.log"
grep -q 'CACHE_WINDOW_END wiki=fr reason=deployment-lock-busy' "$temp/next-batch-busy.log"
test "$(cat "$temp/count")" -eq 1
test "$(grep -c '^status$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG")" -eq 2
test "$(grep -c '^batch$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG")" -eq 2
if grep -q 'CACHE_WINDOW_ERROR' "$temp/next-batch-busy.log"; then
	exit 1
fi

export WD_CACHE_WINDOW_TEST_LOCK_MODE=other-75
if sh "$scan" fr > "$temp/other-75.log" 2>&1; then
	echo 'Unrelated exit 75 incorrectly accepted as lock contention' >&2
	exit 1
fi
grep -q 'reason=cache-command-failed exit_code=75 diagnostic=unavailable' "$temp/other-75.log"
if grep -q 'DO_NOT_LOG_FIXTURE\|reason=deployment-lock-busy' "$temp/other-75.log"; then
	exit 1
fi

# Opt-in advice must never become a parallel execution command, even
# when the recommendation says massive or an invalid report says authorized.
export WD_CACHE_WINDOW_TEST_LOCK_MODE=success
for mode in valid invalid failed; do
	echo 0 > "$temp/count"
	: > "$WD_CACHE_WINDOW_TEST_LOCK_LOG"
	WD_CACHE_WINDOW_REGIME_OBSERVATIONS=1 WD_CACHE_WINDOW_TEST_REGIME="$mode" \
		sh "$scan" fr > "$temp/regime-$mode.log" 2>&1
	test "$(cat "$temp/count")" -eq 3
	test "$(grep -c '^regime$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG")" -ge 1
	test "$(grep -c '^batch$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG")" -eq 3
	if grep -q DO_NOT_LOG_FIXTURE "$temp/regime-$mode.log"; then exit 1; fi
done
grep -q 'recommendation=massive collection=observed retained=2 preview_only=1' "$temp/regime-valid.log"
grep -q 'recommendation=maintenance collection=unavailable preview_only=1' "$temp/regime-invalid.log"
grep -q 'recommendation=maintenance collection=unavailable preview_only=1' "$temp/regime-failed.log"
if WD_CACHE_WINDOW_DEPLOYMENT_LOCK=0 WD_CACHE_WINDOW_REGIME_OBSERVATIONS=1 \
	sh "$scan" fr > "$temp/regime-no-lock.log" 2>&1; then
	echo 'Unprotected observations accepted' >&2
	exit 1
fi

# Explicit scheduling pilot. Even an apparently positive diagnostic is
# only a hint to invoke the fixed bounded admission command.
export WD_CACHE_WINDOW_SCHEDULED_RECONSTRUCTION=1
export WD_CACHE_WINDOW_REGIME_OBSERVATIONS=1
export WD_CACHE_WINDOW_TEST_RECONSTRUCTION=terminal
export WD_CACHE_WINDOW_TEST_REGIME=start
for mode in complete paused maintenance wait invalid failed; do
	echo 0 > "$temp/count"
	: > "$WD_CACHE_WINDOW_TEST_LOCK_LOG"
	code=0
	WD_CACHE_WINDOW_TEST_SCHEDULE="$mode" sh "$scan" fr > "$temp/scheduled-$mode.log" 2>&1 || code=$?
	test "$(grep -c '^scheduled$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG")" -eq 1
	if grep -q DO_NOT_LOG_FIXTURE "$temp/scheduled-$mode.log"; then exit 1; fi
	case "$mode" in
		maintenance) test "$code" -eq 0; test "$(cat "$temp/count")" -eq 3 ;;
		invalid|failed) test "$code" -ne 0; test "$(cat "$temp/count")" -eq 0 ;;
		*) test "$code" -eq 0; test "$(cat "$temp/count")" -eq 0 ;;
	esac
done
grep -q 'reason=scheduled-complete' "$temp/scheduled-complete.log"
grep -q 'reason=scheduled-paused' "$temp/scheduled-paused.log"
grep -q 'reason=scheduled-deferred' "$temp/scheduled-wait.log"
grep -q 'reason=invalid-scheduled-report' "$temp/scheduled-invalid.log"
grep -q 'reason=scheduled-command-failed' "$temp/scheduled-failed.log"
for mode in unsafe-start invalid failed valid; do
	echo 0 > "$temp/count"
	: > "$WD_CACHE_WINDOW_TEST_LOCK_LOG"
	WD_CACHE_WINDOW_TEST_REGIME="$mode" sh "$scan" fr > "$temp/scheduled-hint-$mode.log" 2>&1
	test "$(cat "$temp/count")" -eq 3
	if grep -q '^scheduled$\|DO_NOT_LOG_FIXTURE' "$WD_CACHE_WINDOW_TEST_LOCK_LOG" "$temp/scheduled-hint-$mode.log"; then exit 1; fi
done
# No scheduling without a matching gate, enough budget, or explicit opt-in.
for mode in disabled mismatch; do
	echo 0 > "$temp/count"
	: > "$WD_CACHE_WINDOW_TEST_LOCK_LOG"
	WD_CACHE_WINDOW_TEST_RECONSTRUCTION="$mode" sh "$scan" fr > "$temp/scheduled-gate-$mode.log"
	test "$(cat "$temp/count")" -eq 0
	if grep -q '^scheduled$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG"; then exit 1; fi
done
echo 0 > "$temp/count"
: > "$WD_CACHE_WINDOW_TEST_LOCK_LOG"
WD_CACHE_WINDOW_TEST_RECONSTRUCTION=terminal WD_CACHE_WINDOW_SECONDS=1100 \
	sh "$scan" fr > "$temp/scheduled-short.log"
if grep -q '^scheduled$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG"; then exit 1; fi
# A paused scheduled cycle is resumable without a fresh cold-wiki sample,
# but can never fall back to its ordinary historical scan.
export WD_CACHE_WINDOW_TEST_RECONSTRUCTION=scheduled-own
for mode in paused maintenance wait; do
	echo 0 > "$temp/count"
	: > "$WD_CACHE_WINDOW_TEST_LOCK_LOG"
	WD_CACHE_WINDOW_TEST_SCHEDULE="$mode" sh "$scan" fr > "$temp/resume-$mode.log"
	test "$(cat "$temp/count")" -eq 0
	test "$(grep -c '^scheduled$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG")" -eq 1
	if grep -Eq '^(regime|batch)$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG"; then exit 1; fi
done
: > "$WD_CACHE_WINDOW_TEST_LOCK_LOG"
WD_CACHE_WINDOW_SECONDS=1100 sh "$scan" fr > "$temp/resume-short.log"
grep -q 'reason=scheduled-resume-deferred' "$temp/resume-short.log"
if grep -Eq '^(scheduled|batch)$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG"; then exit 1; fi
for mode in manual-stop both; do
	: > "$WD_CACHE_WINDOW_TEST_LOCK_LOG"
	WD_CACHE_WINDOW_TEST_RECONSTRUCTION="$mode" sh "$scan" fr > "$temp/resume-$mode.log"
	if grep -Eq '^(scheduled|batch)$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG"; then exit 1; fi
done
: > "$WD_CACHE_WINDOW_TEST_LOCK_LOG"
WD_CACHE_WINDOW_TEST_LOCK_MODE=scheduled-busy sh "$scan" fr > "$temp/scheduled-busy.log"
grep -q 'reason=deployment-lock-busy' "$temp/scheduled-busy.log"
if grep -q '^batch$' "$WD_CACHE_WINDOW_TEST_LOCK_LOG"; then exit 1; fi
if WD_CACHE_WINDOW_REGIME_OBSERVATIONS=0 sh "$scan" fr > "$temp/schedule-no-observations.log" 2>&1; then exit 1; fi
if WD_CACHE_WINDOW_DEPLOYMENT_LOCK=0 sh "$scan" fr > "$temp/schedule-no-helper.log" 2>&1; then exit 1; fi
unset WD_CACHE_WINDOW_SCHEDULED_RECONSTRUCTION WD_CACHE_WINDOW_REGIME_OBSERVATIONS \
	WD_CACHE_WINDOW_TEST_RECONSTRUCTION WD_CACHE_WINDOW_TEST_REGIME
echo '{"result":"PASS","check":"opt-in bounded scheduled start/resume, safe fallback, failure and stop guards"}'

if WD_FARM_DEPLOY_LOCK_MODE=exclusive sh "$scan" fr > "$temp/inherited.log" 2>&1; then
	echo 'Nested deployment lock incorrectly accepted' >&2
	exit 1
fi
rm "$fixture/maintenance/withFarmDeploymentLock.py"
if sh "$scan" fr > "$temp/missing-helper.log" 2>&1; then
	echo 'Missing deployment helper incorrectly accepted' >&2
	exit 1
fi
if WD_CACHE_WINDOW_DEPLOYMENT_LOCK=unknown sh "$scan" fr > "$temp/invalid-lock-mode.log" 2>&1; then
	echo 'Invalid deployment lock mode accepted' >&2
	exit 1
fi
echo '{"result":"PASS","check":"per-maintenance deployment lock, clean contention pause, unrelated errors fail closed"}'


# Optional cross-repository integration with the exact existing Farm helper.
# Its real acquire_lock/run_locked functions run in an isolated temporary
# directory; the production account restriction and production path are
# neither changed nor invoked by the lab.
if [ -n "${WD_CACHE_WINDOW_TEST_REAL_HELPER:-}" ]; then
	test -f "$WD_CACHE_WINDOW_TEST_REAL_HELPER"
	real_dir="$temp/real-deployment-lock"
	mkdir -m 700 "$real_dir"
	export WD_CACHE_WINDOW_TEST_REAL_DIR="$real_dir"
	export WD_CACHE_WINDOW_TEST_REAL_LOCK="$real_dir/.farm-git-deploy.lock"
	cat > "$fixture/maintenance/withFarmDeploymentLock.py" <<'PY'
import os
from pathlib import Path
import runpy
import sys

assert sys.argv[1:5] == ["--shared", "--wait", "0", "--"]
source = runpy.run_path(os.environ["WD_CACHE_WINDOW_TEST_REAL_HELPER"])
directory = Path(os.environ["WD_CACHE_WINDOW_TEST_REAL_DIR"])
try:
	sys.exit(source["run_locked"](directory, sys.argv[5:], shared=True, wait_seconds=0))
except BlockingIOError:
	print("Farm deployment/maintenance lock busy; no command executed.", file=sys.stderr)
	sys.exit(75)
PY
	echo 0 > "$temp/count"
	sh "$scan" fr > "$temp/real-lock-success.log"
	grep -q 'CACHE_WINDOW_END wiki=fr reason=cycle-complete' "$temp/real-lock-success.log"
	test "$(cat "$temp/count")" -eq 3
	# Exercise the scheduling path through the same actual shared helper.
	# Every PHP child, including the scheduled supervisor, must inherit it.
	echo 0 > "$temp/count"
	WD_CACHE_WINDOW_SCHEDULED_RECONSTRUCTION=1 WD_CACHE_WINDOW_REGIME_OBSERVATIONS=1 \
		WD_CACHE_WINDOW_TEST_RECONSTRUCTION=scheduled-own WD_CACHE_WINDOW_TEST_SCHEDULE=paused \
		sh "$scan" fr > "$temp/real-lock-scheduled.log"
	grep -q 'reason=scheduled-paused' "$temp/real-lock-scheduled.log"
	test "$(cat "$temp/count")" -eq 0
	flock -n "$WD_CACHE_WINDOW_TEST_REAL_LOCK" true
	# Hold an independent real exclusive flock across the whole attempt.
	# No MediaWiki status command may run, and the cursor is untouched.
	flock -n "$WD_CACHE_WINDOW_TEST_REAL_LOCK" sh "$scan" fr > "$temp/real-lock-busy.log"
	grep -q 'CACHE_WINDOW_SKIP wiki=fr reason=deployment-lock-busy' "$temp/real-lock-busy.log"
	test "$(cat "$temp/count")" -eq 0
	flock -n "$WD_CACHE_WINDOW_TEST_REAL_LOCK" true
	test "$(stat -c '%a' "$WD_CACHE_WINDOW_TEST_REAL_LOCK")" = 600
	unset WD_CACHE_WINDOW_TEST_REAL_LOCK
	echo '{"result":"PASS","check":"actual Farm shared lock excludes deployment during maintenance and releases between batches"}'
fi
