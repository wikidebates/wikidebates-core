#!/bin/sh
set -eu
umask 077

BASE="${WD_SEMANTIC_BASE:-$HOME/wikidebates-semantic}"
PYTHON="${WD_SEMANTIC_PYTHON:-$HOME/wikidebates-embeddings-test/.venv/bin/python}"
SOURCE=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)

if [ ! -d "$BASE/run" ] || [ ! -f "$BASE/state/index.sqlite3" ]; then
	printf '%s\n' 'Semantic service: initialize the private state directory and index first.' >&2
	exit 1
fi

# Explicit opt-in; the existing duplicate service keeps its normal behavior.
case "${WD_SEMANTIC_DEBATES:-0}" in
	0) set -- ;;
	1) set -- --debates ;;
	*) printf '%s\n' 'WD_SEMANTIC_DEBATES must be 0 or 1.' >&2; exit 2 ;;
esac

# Experimental only; the default command line remains unchanged.
case "${WD_SEMANTIC_INFERENCE_WAIT_MS:-0}" in
	0) ;;
	40|80) set -- "$@" --inference-wait-ms "$WD_SEMANTIC_INFERENCE_WAIT_MS" ;;
	*) printf '%s\n' 'WD_SEMANTIC_INFERENCE_WAIT_MS must be 0, 40 or 80.' >&2; exit 2 ;;
esac

# Keep the outer lock while the daemon runs. Status 0 for an existing launcher.
exec flock -n -E 0 "$BASE/run/launch.lock" \
	"$PYTHON" -u "$SOURCE/service.py" --base "$BASE" serve "$@"
