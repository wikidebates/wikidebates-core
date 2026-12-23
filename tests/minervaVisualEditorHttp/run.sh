#!/bin/bash
# Real editor test on a fresh, disposable MediaWiki installation only.
set -euo pipefail
umask 077
source_root=$(cd "$(dirname "$0")/../.." && pwd)
lang="${WD_VE_LANG:-en}"
case "$lang" in
	en|fr) ;;
	*) echo "Unsupported disposable wiki language." >&2; exit 2 ;;
esac
mw=$(realpath "${MW_INSTALL_PATH:?Set MW_INSTALL_PATH}")
if [[ ${WD_VE_DISPOSABLE:-} != 1 || -e "$mw/LocalSettings.php" ||
	-L "$mw/LocalSettings.php" || -n ${MW_CONFIG_FILE:-} ||
	! -f "$mw/vendor/autoload.php" || ! -f "$mw/maintenance/run.php" ]]; then
	echo 'A fresh disposable MediaWiki checkout is required.' >&2
	exit 2
fi
if php -r '$s = @fsockopen("127.0.0.1", 8769, $e, $m, 0.1); exit($s ? 0 : 1);'; then
	echo 'Disposable HTTP port is occupied.' >&2
	exit 2
fi
for extension in MobileFrontend VisualEditor PageFormsWikidebates; do
	test -f "$mw/extensions/$extension/extension.json"
done
test ! -e "$mw/extensions/VEForAll"
test -f "$mw/skins/MinervaNeue/skin.json"
lab=$(mktemp -d "${TMPDIR:-/tmp}/wd-ve-http-XXXXXX")
server_pid=''
cleanup() {
	if [[ -n "$server_pid" ]]; then
		kill "$server_pid" 2>/dev/null || true
		wait "$server_pid" 2>/dev/null || true
	fi
	rm -rf -- "$lab"
}
trap cleanup EXIT
printf '%s' ve-http > "$lab/.disposable"
export WD_VE_LAB="$lab" WD_VE_MANIFEST="$source_root/extension.json"
cd "$mw"
php maintenance/run.php install --confpath "$lab" --dbtype sqlite --dbpath "$lab" \
	--dbname wd_ve_lab --server http://127.0.0.1:8769 --scriptpath '' --lang "$lang" \
	--pass 'Disposable-VE-lab-only-2026!' 'Disposable visual editor lab' Admin
export MW_CONFIG_FILE="$lab/LocalSettings.php"
cat >> "$MW_CONFIG_FILE" <<'PHP'
$wgArticlePath = '/index.php?title=$1';
$wgMainCacheType = CACHE_NONE;
$wgMessageCacheType = CACHE_NONE;
$wgParserCacheType = CACHE_NONE;
$wgJobRunRate = 0;
$wgUseFileCache = false;
$wgGroupPermissions['*']['edit'] = true;
$wgDefaultSkin = 'minerva';
$wgShowExceptionDetails = true;
wfLoadSkin( 'MinervaNeue' );
wfLoadExtension( 'MobileFrontend' );
wfLoadExtension( 'VisualEditor' );
wfLoadExtension( 'PageFormsWikidebates' );
wfLoadExtension( 'Wikidebates', getenv( 'WD_VE_MANIFEST' ) );
$wgVEForAllLazyPageForms = true;
$wgWikidebatesReadingFragments = false;
$wgWikidebatesReadingCacheDirectory = false;
$wgWikidebatesCachePreparationDirectory = false;
$wgPageFormsHeightForMinimizingInstances = -1;
$wgDebugLogGroups['exception'] = getenv( 'WD_VE_LAB' ) . '/exceptions.log';
PHP
php maintenance/run.php update --quick
# The private Minerva skin links to these real project home pages. Populate
# both in this disposable wiki so unrelated missing-page requests stay visible.
for page in 'Wikidebates:Main_Page' 'Wikidébats:Accueil'; do
	printf '%s\n' 'Disposable Minerva navigation target.' | php maintenance/run.php edit "$page"
done
printf '%s\n' '{{{Text|}}}' | php maintenance/run.php edit 'Template:WDVE'
printf '%s\n' '{{WDVE|Text=Initial rich text}}' | php maintenance/run.php edit 'WD VE target'
{
	printf '%s\n' '{{{for template|WDVE}}}'
	# A long real form, not a mocked viewport or a forced initialization.
	for i in {1..55}; do
		printf '\nFixture paragraph %s.\n\n' "$i"
	done
	printf '%s\n' '{{{field|Text|input type=textarea|editor=visualeditor|rows=4}}}' \
		'{{{end template}}}' '{{{standard input|save}}}' '{{{standard input|preview}}}'
} | php maintenance/run.php edit 'Form:WDVE'
php -S 127.0.0.1:8769 -t "$mw" > "$lab/http.log" 2>&1 &
server_pid=$!
ready=0
for attempt in {1..60}; do
	if ! kill -0 "$server_pid" 2>/dev/null; then break; fi
	if curl --silent --fail --max-time 2 'http://127.0.0.1:8769/api.php?action=query&meta=siteinfo&format=json' >/dev/null; then
		ready=1
		break
	fi
	sleep 0.25
done
if [[ $ready != 1 ]] || ! node "$source_root/tests/minervaVisualEditorHttp/browser.cjs"; then
	tail -n 100 "$lab/http.log" >&2
	if [[ -f "$lab/exceptions.log" ]]; then tail -n 100 "$lab/exceptions.log" >&2; fi
	exit 1
fi
