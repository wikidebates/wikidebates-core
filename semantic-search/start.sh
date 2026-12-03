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

# Keep the outer lock while the daemon runs. Status 0 for an existing launcher.
exec flock -n -E 0 "$BASE/run/launch.lock" \
	"$PYTHON" -u "$SOURCE/service.py" --base "$BASE" serve
