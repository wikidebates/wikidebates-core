#!/bin/sh
set -eu
umask 077

BASE="${WD_SEMANTIC_BASE:-$HOME/wikidebates-semantic}"
PYTHON="${WD_SEMANTIC_PYTHON:-$HOME/wikidebates-embeddings-test/.venv/bin/python}"
MW="${MW_INSTALL_PATH:-$HOME/www/farm.wikidebates.org/w}"
PHP="${WD_SEMANTIC_PHP:-php}"
SOURCE=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
MODE="${1:-}"

case "$MODE" in
	--preview|--publish) ;;
	*) printf '%s\n' 'Usage: export.sh --preview|--publish [fr|en]' >&2; exit 2 ;;
esac
case "${2:-both}" in
	fr|en) WIKIS="$2" ;;
	both) WIKIS="fr en" ;;
	*) exit 2 ;;
esac

if [ ! -f "$BASE/state/index.sqlite3" ]; then
	printf '%s\n' 'Initialize the index first.' >&2
	exit 1
fi
mkdir -p "$BASE/state/exports"
chmod 700 "$BASE/state/exports"
exec 9>"$BASE/state/export.lock"
if ! flock -n 9; then
	printf '%s\n' 'Another export is running; skipped.'
	exit 0
fi
WORK=$(mktemp -d "$BASE/state/export.XXXXXX")
trap 'rm -rf "$WORK"' EXIT
cd "$MW"
for wiki in $WIKIS; do
	MW_INSTALL_PATH="$MW" "$PHP" maintenance/run.php \
		"$SOURCE/../maintenance/ExportSemanticArguments.php" \
		--wiki="$wiki" \
		--output="$WORK/$wiki.json" \
		--cache="$BASE/state/exports/$wiki-cache.json"
	mv "$WORK/$wiki.json" "$BASE/state/exports/$wiki.json"
	if [ "$MODE" = "--preview" ]; then
		OPENBLAS_NUM_THREADS=1 "$PYTHON" "$SOURCE/reconcile.py" \
			--base "$BASE" --wiki "$wiki" --file "$BASE/state/exports/$wiki.json" --preview
	else
		OPENBLAS_NUM_THREADS=1 "$PYTHON" "$SOURCE/reconcile.py" \
			--base "$BASE" --wiki "$wiki" --file "$BASE/state/exports/$wiki.json"
	fi
done
