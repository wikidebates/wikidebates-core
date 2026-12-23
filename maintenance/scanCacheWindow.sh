#!/bin/sh
# Scheduled historical cache audit in bounded, resumable 100-page batches.
# Never launch ordinary history while its own parallel backfill is unfinished.
# Explicit retirement rewinds the daily cursor; it is not completion.
# Existing direct-edit queue crons remain separate.
set -eu
umask 077

if [ "$#" -ne 1 ]; then
	echo "Usage: sh maintenance/scanCacheWindow.sh fr|en" >&2
	exit 2
fi
wiki=$1
case "$wiki" in
	fr|en) ;;
	*) echo "Unsupported wiki" >&2; exit 2 ;;
esac

php_binary=${WD_CACHE_WINDOW_PHP:-php}
window_seconds=${WD_CACHE_WINDOW_SECONDS:-2700}
max_load=${WD_CACHE_WINDOW_MAX_LOAD:-6}
minerva_delay_ms=${WD_CACHE_WINDOW_MINERVA_DELAY_MS:-1500}
page_delay_ms=${WD_CACHE_WINDOW_PAGE_DELAY_MS:-1000}
queue_limit=${WD_CACHE_WINDOW_QUEUE_LIMIT:-30}
deployment_lock=${WD_CACHE_WINDOW_DEPLOYMENT_LOCK:-0}
regime_observations=${WD_CACHE_WINDOW_REGIME_OBSERVATIONS:-0}
scheduled_reconstruction=${WD_CACHE_WINDOW_SCHEDULED_RECONSTRUCTION:-0}
case "$scheduled_reconstruction:$regime_observations:$deployment_lock" in
	0:*|1:1:1) ;;
	*) echo "Scheduled reconstruction requires explicit observation and deployment-lock opt-in" >&2; exit 2 ;;
esac
case "$regime_observations:$deployment_lock" in
	0:0|0:1|1:1) ;;
	*) echo "Regime observations require the shared deployment lock and an explicit 0 or 1" >&2; exit 2 ;;
esac
case "$deployment_lock" in
	0|1) ;;
	*) echo "Invalid deployment lock option" >&2; exit 2 ;;
esac

# Keep the production cron's conservative load/pacing bounds by default.
# Overrides must remain inside the MediaWiki command's accepted ranges.
for value in "$minerva_delay_ms" "$page_delay_ms" "$queue_limit"; do
	case "$value" in
		''|*[!0-9]*) echo "Invalid numeric cache pacing or queue limit" >&2; exit 2 ;;
	esac
done
if [ "$minerva_delay_ms" -lt 250 ] || [ "$minerva_delay_ms" -gt 60000 ] ||
	[ "$page_delay_ms" -gt 60000 ] || [ "$queue_limit" -gt 100 ]; then
	echo "Cache pacing or queue limit outside safe range" >&2
	exit 2
fi
case "$window_seconds" in
	''|*[!0-9]*) echo "Invalid window duration" >&2; exit 2 ;;
esac
if [ "$window_seconds" -lt 900 ] || [ "$window_seconds" -gt 14400 ]; then
	echo "Window must be 900..14400 seconds" >&2
	exit 2
fi
if ! command -v "$php_binary" >/dev/null 2>&1 ||
	! command -v flock >/dev/null 2>&1 || [ -z "${HOME:-}" ]; then
	echo "PHP, flock and private HOME are required" >&2
	exit 2
fi
lock_dir=${WD_CACHE_WINDOW_LOCK_DIR:-"$HOME/.cache/wikidebates-cache-windows"}
if [ -L "$lock_dir" ] || { [ -e "$lock_dir" ] && [ ! -d "$lock_dir" ]; }; then
	echo "Unsafe cache-window lock directory" >&2
	exit 2
fi
mkdir -p -m 700 "$lock_dir"
chmod 700 "$lock_dir"
lock_file="$lock_dir/$wiki.lock"
if [ -L "$lock_file" ]; then
	echo "Unsafe cache-window lock file" >&2
	exit 2
fi
exec 9>"$lock_file"
if ! flock -n 9; then
	echo "CACHE_WINDOW_SKIP wiki=$wiki reason=already-running"
	exit 0
fi

root=$(CDPATH= cd "$(dirname "$0")/../../.." && pwd -P)
cd "$root"

# The scheduled historical window must not hold the deployment lock
# for its entire lifetime. Opt in to one shared lock per maintenance
# subprocess; release it before the next batch or JSON inspection.
if [ "$deployment_lock" = 1 ]; then
	deployment_helper="$root/maintenance/withFarmDeploymentLock.py"
	if [ ! -f "$deployment_helper" ] || [ -L "$deployment_helper" ] ||
		[ ! -x /usr/bin/python3 ] ||
		[ -n "${WD_FARM_DEPLOY_LOCK_FD:-}" ] ||
		[ -n "${WD_FARM_DEPLOY_LOCK_MODE:-}" ]; then
		echo "Shared deployment lock unavailable or already inherited" >&2
		exit 2
	fi
fi
maintenance_php() {
	if [ "$deployment_lock" = 1 ]; then
		/usr/bin/python3 -B "$deployment_helper" --shared --wait 0 -- "$php_binary" "$@"
	else
		"$php_binary" "$@"
	fi
}
deployment_busy() {
	[ "$deployment_lock" = 1 ] && [ "$1" -eq 75 ] &&
		[ "$2" = "Farm deployment/maintenance lock busy; no command executed." ]
}

# Legacy initial fills and failures retain the cross-wiki blocking rule.
# Only a new explicit durable reconstruction may coexist with the other
# wiki's ordinary coordinator, and only with a common gate on both sides.
own_gate=none
peer_gate=none
own_reconstruction=0
peer_reconstruction=0
for required_wiki in fr en; do
	if status=$(maintenance_php maintenance/run.php Wikidebates:prepareParallelCaches \
		"--wiki=$required_wiki" --status 2>&1); then
		:
	else
		code=$?
		if deployment_busy "$code" "$status"; then
			echo "CACHE_WINDOW_SKIP wiki=$wiki reason=deployment-lock-busy"
			exit 0
		fi
		echo "CACHE_WINDOW_ERROR wiki=$wiki reason=status-command-failed exit_code=$code checked_wiki=$required_wiki" >&2
		exit 1
	fi
	if gate_summary=$(printf '%s\n' "$status" | "$php_binary" -r '
		$raw = trim(stream_get_contents(STDIN));
		$data = json_decode($raw, true);
		if (!is_array($data) ||
			($data["type"] ?? null) !== "wikidebates-parallel-backfill" ||
			($data["wiki"] ?? null) !== $argv[1] ||
			($data["mode"] ?? null) !== "status" ||
			!array_key_exists("checkpoint", $data)) {
			exit(2);
		}
		$checkpoint = $data["checkpoint"];
		$terminal = in_array($checkpoint["state"] ?? null, ["complete", "retired"], true) ||
			(($checkpoint["state"] ?? null) === "trial-ended" && ($checkpoint["trial"] ?? null) === true);
		$gate = $data["farm_gate_identity"] ?? null;
		$gate = is_string($gate) && preg_match("/\A[a-f0-9]{64}\z/D", $gate) ? $gate : "none";
		$reconstruction =
			in_array($checkpoint["state"] ?? null, ["running", "paused"], true) &&
			($checkpoint["trial"] ?? false) === false &&
			($checkpoint["start_after"] ?? null) === 0 &&
			is_int($checkpoint["reconstruction_cursor_before"] ?? null) &&
			$checkpoint["reconstruction_cursor_before"] >= 0 &&
			$gate !== "none";
		$peer = $argv[1] !== $argv[2] && $reconstruction;
		$own = $argv[1] === $argv[2] && $argv[3] === "1" && $reconstruction &&
			($checkpoint["scheduled_reconstruction"] ?? false) === true &&
			($checkpoint["manual_stop_requested"] ?? false) === false;
		if (!$terminal && !$peer && !$own) { exit(1); }
		echo ($terminal ? "terminal" : ($own ? "own-reconstruction" : "peer-reconstruction")) . " " . $gate;
	' "$required_wiki""wikidebates" "$wiki""wikidebates" "$scheduled_reconstruction"); then
		set -- $gate_summary
		if [ "$required_wiki" = "$wiki" ]; then
			own_gate=$2
			if [ "$1" = own-reconstruction ]; then own_reconstruction=1; fi
		else
			peer_gate=$2
			if [ "$1" = peer-reconstruction ]; then peer_reconstruction=1; fi
		fi
	else
		code=$?
		if [ "$code" -eq 1 ]; then
			echo "CACHE_WINDOW_SKIP wiki=$wiki reason=initial-backfill-incomplete"
			exit 0
		fi
		echo "CACHE_WINDOW_ERROR wiki=$wiki reason=invalid-checkpoint-report" >&2
		exit 1
	fi
done
if { [ "$peer_reconstruction" -eq 1 ] || [ "$own_reconstruction" -eq 1 ]; } &&
	{ [ "$own_gate" = none ] || [ "$own_gate" != "$peer_gate" ]; }; then
	echo "CACHE_WINDOW_SKIP wiki=$wiki reason=peer-farm-gate-mismatch"
	exit 0
fi

if [ "$own_reconstruction" -eq 1 ] && [ "$peer_reconstruction" -eq 1 ]; then
	echo "CACHE_WINDOW_SKIP wiki=$wiki reason=simultaneous-reconstruction"
	exit 0
fi
# Neither a status report nor an advisory decision is an admission permit.
# The actual supervisor independently rechecks both under the real locks.
can_schedule=0
if [ "$scheduled_reconstruction" = 1 ] && [ "$peer_reconstruction" -eq 0 ] &&
	[ "$own_gate" != none ] && [ "$own_gate" = "$peer_gate" ]; then
	can_schedule=1
fi
scheduled_attempted=0

started=$(date +%s)
deadline=$((started + window_seconds))
echo "CACHE_WINDOW_START wiki=$wiki window_seconds=$window_seconds"

while :; do
	now=$(date +%s)
	if [ $((deadline - now)) -lt 900 ]; then
		echo "CACHE_WINDOW_END wiki=$wiki reason=window-exhausted"
		exit 0
	fi
	# Do not sample an already admitted unfinished cycle. Its resume still
	# requires a fresh context and resource check inside the supervisor.
	schedule_action=none
	if [ "$own_reconstruction" -eq 1 ]; then
		schedule_action=resume
	elif [ "$regime_observations" = 1 ] && [ $((deadline - now)) -ge 1200 ]; then
		regime_code=0
		regime_output=$(maintenance_php maintenance/run.php Wikidebates:prepareParallelCaches \
			"--wiki=$wiki" --reviewed-graph --regime-refresh 2>&1) || regime_code=$?
		if deployment_busy "$regime_code" "$regime_output"; then
			echo "CACHE_WINDOW_END wiki=$wiki reason=deployment-lock-busy"
			exit 0
		fi
		if [ "$regime_code" -eq 0 ] && regime_summary=$(printf '%s\n' "$regime_output" | "$php_binary" -r '
			$data = json_decode(trim(stream_get_contents(STDIN)), true);
			if (!is_array($data) || ($data["type"] ?? null) !== "wikidebates-cache-regime-refresh-v1" ||
				($data["wiki"] ?? null) !== $argv[1] ||
				($data["preview_only"] ?? null) !== true || ($data["execution_authorized"] ?? null) !== false ||
				!in_array($data["regime"] ?? null, ["maintenance", "massive"], true) ||
				!is_int($data["retained"] ?? null) || $data["retained"] < 0 || $data["retained"] > 2 ||
				!in_array($data["collection"] ?? null, ["busy", "unavailable", "context-unavailable", "context-changed",
					"observation-unavailable", "not-due", "observed"], true) ||
				($data["regime"] === "massive" && $data["retained"] !== 2)) {
				exit(2);
			}
			$schedule = $data["schedule"] ?? null;
			$action = is_array($schedule) ? ($schedule["action"] ?? null) : null;
			// Only a freshly validated start hint can request the fixed
			// bounded supervisor. The PHP command rereads local evidence.
			$start = $action === "start" && $data["regime"] === "massive" &&
				$data["retained"] === 2 && in_array($data["collection"], ["observed", "not-due"], true);
			echo implode(" ", [$data["regime"], $data["collection"], $data["retained"],
				$start ? "start" : "none"]);
		' "$wiki""wikidebates"); then
			set -- $regime_summary
			schedule_action=$4
			echo "CACHE_WINDOW_REGIME wiki=$wiki recommendation=$1 collection=$2 retained=$3 preview_only=1"
		else
			echo "CACHE_WINDOW_REGIME wiki=$wiki recommendation=maintenance collection=unavailable preview_only=1"
		fi
		now=$(date +%s)
		if [ $((deadline - now)) -lt 900 ]; then
			echo "CACHE_WINDOW_END wiki=$wiki reason=window-exhausted"
			exit 0
		fi
	fi
	# One bounded scheduled attempt per window. Keep 300 seconds of
	# headroom for admission and normal worker collection; the session
	# budget is cooperative, not a hard kill deadline.
	if [ "$can_schedule" = 1 ] && [ "$scheduled_attempted" -eq 0 ] &&
		{ [ "$schedule_action" = start ] || [ "$schedule_action" = resume ]; } &&
		[ $((deadline - now)) -ge 1200 ]; then
		scheduled_attempted=1
		scheduled_code=0
		scheduled_output=$(maintenance_php maintenance/run.php Wikidebates:prepareParallelCaches \
			"--wiki=$wiki" --execute --reviewed-graph --full-sweep --scheduled-reconstruction \
			--regime=maintenance --workers=3 --active-workers=3 --max-seconds=900 \
			--max-load=4 --reserve-mb=2048 --max-health-ms=2500 --max-db-ms=500 \
			--minerva-devices=android,iphone "--minerva-delay-ms=$minerva_delay_ms" --json 2>&1) ||
			scheduled_code=$?
		if deployment_busy "$scheduled_code" "$scheduled_output"; then
			echo "CACHE_WINDOW_END wiki=$wiki reason=deployment-lock-busy"
			exit 0
		fi
		if [ "$scheduled_code" -ne 0 ]; then
			echo "CACHE_WINDOW_ERROR wiki=$wiki reason=scheduled-command-failed exit_code=$scheduled_code" >&2
			exit 1
		fi
		if scheduled_summary=$(printf '%s\n' "$scheduled_output" | "$php_binary" -r '
			$data = json_decode(trim(stream_get_contents(STDIN)), true);
			if (!is_array($data) || ($data["type"] ?? null) !== "wikidebates-parallel-backfill" ||
				($data["wiki"] ?? null) !== $argv[1] || ($data["mode"] ?? null) !== "execute" ||
				($data["scheduled_reconstruction"] ?? null) !== true) { exit(2); }
			if (($data["state"] ?? null) === "schedule-deferred") {
				$action = $data["schedule"]["action"] ?? null;
				if (!in_array($action, ["maintenance", "wait"], true)) { exit(2); }
				echo "deferred " . $action;
				exit(0);
			}
			if (!in_array($data["state"] ?? null, ["paused", "complete"], true) ||
				($data["regime"] ?? null) !== "maintenance" ||
				($data["trial"] ?? null) !== false || ($data["start_after"] ?? null) !== 0 ||
				($data["lane_count"] ?? null) !== 3 || ($data["active_ceiling"] ?? null) !== 3 ||
				($data["stop_requested"] ?? null) !== true || !array_key_exists("last_failure", $data) ||
				$data["last_failure"] !== null ||
				!is_int($data["reconstruction_cursor_before"] ?? null) || $data["reconstruction_cursor_before"] < 0) {
				exit(2);
			}
			$counts = [];
			foreach (["completed", "skipped", "deferred"] as $field) {
				$count = $data["metrics"][$field] ?? null;
				if (!is_int($count) || $count < 0) { exit(2); }
				$counts[] = $count;
			}
			echo implode(" ", [$data["state"], ...$counts]);
		' "$wiki""wikidebates"); then
			set -- $scheduled_summary
			case "$1" in
				deferred)
					echo "CACHE_WINDOW_RECONSTRUCTION wiki=$wiki state=deferred action=$2"
					if [ "$own_reconstruction" -eq 1 ] || [ "$2" != maintenance ]; then
						echo "CACHE_WINDOW_END wiki=$wiki reason=scheduled-deferred"
						exit 0
					fi
					# Only a non-admitted new cycle may fall back to ordinary history.
					;;
				paused|complete)
					echo "CACHE_WINDOW_RECONSTRUCTION wiki=$wiki state=$1 completed=$2 skipped=$3 deferred=$4"
					echo "CACHE_WINDOW_END wiki=$wiki reason=scheduled-$1"
					exit 0 ;;
			esac
		else
			echo "CACHE_WINDOW_ERROR wiki=$wiki reason=invalid-scheduled-report" >&2
			exit 1
		fi
		now=$(date +%s)
		if [ $((deadline - now)) -lt 900 ]; then
			echo "CACHE_WINDOW_END wiki=$wiki reason=window-exhausted"
			exit 0
		fi
	fi
	if [ "$own_reconstruction" -eq 1 ]; then
		# Never advance the ordinary cursor while our reconstruction owns it,
		# including when the window is too short or admission is unavailable.
		echo "CACHE_WINDOW_END wiki=$wiki reason=scheduled-resume-deferred"
		exit 0
	fi
	command_status=0
	if output=$(maintenance_php maintenance/run.php Wikidebates:prepareDailyCaches \
		"--wiki=$wiki" --execute --limit=100 "--queue-limit=$queue_limit" \
		--batch-size=50 --max-seconds=900 "--max-load=$max_load" \
		--minerva-devices=android,iphone "--minerva-delay-ms=$minerva_delay_ms" \
		"--delay-ms=$page_delay_ms" --json 2>&1); then
		:
	else
		command_status=$?
	fi
	if deployment_busy "$command_status" "$output"; then
		echo "CACHE_WINDOW_END wiki=$wiki reason=deployment-lock-busy"
		exit 0
	fi
	# Inspect the structured report even on failure. Never print captured
	# stdout/stderr, arbitrary status names, titles, IDs or response bodies.
	if report=$(printf '%s\n' "$output" | "$php_binary" -r '
		$data = json_decode(trim(stream_get_contents(STDIN)), true);
		if (!is_array($data) ||
			($data["type"] ?? null) !== "wikidebates-daily-cache-preparation" ||
			($data["wiki"] ?? null) !== $argv[1] ||
			($data["mode"] ?? null) !== "execute" ||
			!is_string($data["stop_reason"] ?? null)) {
			exit(2);
		}
		$fields = ["queue_processed", "scan_processed", "scan_deferred", "last_page_id"];
		foreach ($fields as $field) {
			if (!is_int($data[$field] ?? null) || $data[$field] < 0) {
				exit(2);
			}
		}
		$reason = $data["stop_reason"];
		if (in_array($reason, ["retry-required", "systemic-page-errors"], true)) {
			$phase = "unknown";
			$failure = "unknown";
			$pages = $data["pages"] ?? null;
			$last = is_array($pages) && array_is_list($pages) && $pages ? end($pages) : null;
			$phases = is_array($last) ? ($last["phases"] ?? null) : null;
			if (is_array($phases) && $phases) {
				$key = array_key_last($phases);
				$value = $phases[$key];
				if (in_array($key, ["vector", "minerva", "reading"], true)) {
					$phase = $key;
					// Only explicit internal codes and tightly bounded
					// process/HTTP status numbers, never arbitrary strings.
					if (is_string($value) && (preg_match("/\A(?:subprocess-exit-(?:-1|[0-9]{1,3})|HTTP_[1-5][0-9]{2})\z/D", $value) ||
						in_array($value, ["subprocess-time-limit", "subprocess-output-too-large",
							"subprocess-unavailable", "invalid-vector-report", "invalid-reading-report",
							"invalid-minerva-report", "invalid-minerva-json", "invalid-minerva-count",
							"invalid-reading-count", "reading-not-prepared", "minerva-not-prepared",
							"NO_HEADER", "UNKNOWN_HEADER", "WRITE_FAILED", "RETRY_PAGE_CHANGED",
							"RETRY_PUBLIC_IDENTITY_CHANGED", "RETRY_REVIEWED_DISABLED",
							"RETRY_REVIEWED_ORIGIN", "RETRY_REVIEWED_TRANSPORT", "RETRY_REVIEWED_RESPONSE",
							"RETRY_REVIEWED_COOKIE_CHRONOLOGY",
							"RETRY_REVIEWED_COOKIE_OTHER",
							"RETRY_REVIEWED_COOKIE_UNOBSERVED",
							"RETRY_REVIEWED_GRAPH_PROOF",
							"RETRY_REVIEWED_PARSER_PROOF", "RETRY_REVIEWED_PARSER_BLOCKED",
							"RETRY_REVIEWED_PARSER_EXPIRY", "RETRY_REVIEWED_PARSER_DEADLINE",
							"RETRY_REVIEWED_RETAINED_FILE", "RETRY_REVIEWED_SECURITY_FENCE", "RETRY_REVIEWED_PROFILE",
							"BYPASS-parser-revision", "BYPASS-parser-proof-missing", "BYPASS-mobile-profile",
							"BYPASS-parser-deadline-elapsed", "BYPASS-parser-proof-blocked", "BYPASS-retained-file",
							"RETRY_REVIEWED_NOT_STORED",
							"RETRY_REVIEWED_NO_HEADER",
							"RETRY_REVIEWED_BYPASS",
							"RETRY_MISSING_TOC", "RETRY_LEGACY_SHORTDESC", "RETRY_REVIEWED_LEGACY_OPTIONS",
							"REJECTED_SHORT_OUTPUT", "deferred-reviewed-html"], true))) {
						$failure = $value;
					}
				}
			}
			echo implode(" ", [$reason, $data["queue_processed"], $data["scan_processed"],
				$data["scan_deferred"], $data["last_page_id"], $phase, $failure]);
			exit(0);
		}
		if ($argv[2] !== "0" || !in_array($reason, ["limit", "time-budget", "cycle-complete",
			"system-load", "graph-deferred"], true)) {
			exit(2);
		}
		echo implode(" ", [$reason, $data["queue_processed"],
			$data["scan_processed"], $data["scan_deferred"], $data["last_page_id"]]);
	' "$wiki""wikidebates" "$command_status"); then
		:
	else
		if [ "$command_status" -ne 0 ]; then
			echo "CACHE_WINDOW_ERROR wiki=$wiki reason=cache-command-failed exit_code=$command_status diagnostic=unavailable" >&2
		else
			echo "CACHE_WINDOW_ERROR wiki=$wiki reason=invalid-batch-report" >&2
		fi
		exit 1
	fi
	set -- $report
	reason=$1
	queue_count=$2
	scan_count=$3
	deferred_count=$4
	after=$5
	case "$reason" in
		retry-required|systemic-page-errors)
			echo "CACHE_WINDOW_ERROR wiki=$wiki reason=$reason exit_code=$command_status phase=$6 failure=$7" >&2
			exit 1 ;;
	esac
	echo "CACHE_WINDOW_BATCH wiki=$wiki reason=$reason queue=$queue_count scanned=$scan_count deferred=$deferred_count cursor=$after"
	case "$reason" in
		cycle-complete)
			echo "CACHE_WINDOW_END wiki=$wiki reason=cycle-complete"
			exit 0 ;;
		system-load|graph-deferred)
			# A closed or changed graph certificate is a normal pause.
			# Do not spin, reset the cursor, or report a failed cron.
			echo "CACHE_WINDOW_END wiki=$wiki reason=$reason"
			exit 0 ;;
		limit|time-budget)
			if [ $((queue_count + scan_count + deferred_count)) -eq 0 ]; then
				echo "CACHE_WINDOW_END wiki=$wiki reason=no-progress"
				exit 0
			fi ;;
	esac
done
