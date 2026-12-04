#!/bin/bash
# Real CirrusSearch integration. Only a disposable GitHub-hosted CI lab.
set -euo pipefail
umask 077

lang=$1
skin=$2
case "$lang" in fr|en) ;; *) exit 2 ;; esac
case "$skin" in vector-2022|minerva) ;; *) exit 2 ;; esac
source_root=$(cd "$(dirname "$0")/../.." && pwd)
mw=$(realpath "${MW_INSTALL_PATH:?}")
if [[ ${GITHUB_ACTIONS:-} != true || ${WD_CIRRUS_DISPOSABLE:-} != 1 ||
	-e "$mw/LocalSettings.php" || -L "$mw/LocalSettings.php" ||
	-n ${MW_CONFIG_FILE:-} || ! -f "$mw/vendor/autoload.php" ]]; then
	echo 'Only an isolated GitHub Actions installation is supported.' >&2
	exit 2
fi
if php -r '$s = @fsockopen("127.0.0.1", 8767, $e, $m, 0.1); exit($s ? 0 : 1);'; then
	echo 'HTTP port already occupied.' >&2
	exit 2
fi
test "$(docker inspect --format '{{.Config.Labels.wd_lab}}' wd-cirrus-type-lab)" = disposable-search
test "$(docker port wd-cirrus-type-lab 9200/tcp)" = '127.0.0.1:9200'
lab=$(mktemp -d "${RUNNER_TEMP:?}/wd-cirrus-type.XXXXXX")
server_pid=''
cleanup() {
	if [[ -n "$server_pid" ]]; then
		kill "$server_pid" 2>/dev/null || true
		wait "$server_pid" 2>/dev/null || true
	fi
	rm -rf -- "$lab"
}
diagnostics() {
	local code=$?
	if [[ $code != 0 ]]; then
		tail -n 120 "$lab/http.log" 2>/dev/null || true
		tail -n 120 "$lab/exceptions.log" 2>/dev/null || true
		tail -n 60 "$lab/cirrus.log" 2>/dev/null || true
	fi
	cleanup
}
trap diagnostics EXIT
export WD_CIRRUS_LAB="$lab" WD_CIRRUS_SKIN="$skin" WD_CIRRUS_LANGUAGE="$lang"
export WD_CIRRUS_MANIFEST="$source_root/extension.json"
printf '%s' disposable-search > "$lab/.disposable"
cd "$mw"
php maintenance/run.php install --confpath "$lab" --dbtype sqlite --dbpath "$lab" \
	--dbname wd_cirrus_type_lab --server http://127.0.0.1:8767 --scriptpath '' --lang "$lang" \
	--pass 'Disposable-search-lab-only-2026!' 'Disposable Cirrus type lab' Admin
export MW_CONFIG_FILE="$lab/LocalSettings.php"
cat >> "$MW_CONFIG_FILE" <<'PHP'
$wgArticlePath = '/index.php?title=$1';
$wgMainCacheType = CACHE_NONE;
$wgMessageCacheType = CACHE_NONE;
$wgParserCacheType = CACHE_NONE;
$wgJobRunRate = 0;
$wgUseFileCache = false;
$wgSitename = 'Wikidebates';
$wgMetaNamespace = 'Wikidebates';
$wgDefaultSkin = getenv( 'WD_CIRRUS_SKIN' );
if ( $wgDefaultSkin === 'minerva' ) {
	wfLoadExtension( 'MobileFrontend' );
	wfLoadSkin( 'MinervaNeue' );
} else {
	wfLoadSkin( 'Vector' );
}
wfLoadExtension( 'Elastica' );
wfLoadExtension( 'CirrusSearch' );
wfLoadExtension( 'AdvancedSearch' );
wfLoadExtension( 'Wikidebates', getenv( 'WD_CIRRUS_MANIFEST' ) );
$wgCirrusSearchServers = [ '127.0.0.1' ];
$wgCirrusSearchIndexBaseName = 'wd_cirrus_type_lab';
$wgCirrusSearchReplicas = '0-0';
// A force-index operation still queues ElasticaWrite by default. Keep the
// test cluster isolated as in upstream, and explicitly drain jobs below.
$wgSearchType = 'CirrusSearch';
$wgSearchTypeAlternatives[] = 'WikidebatesTypedCirrusSearch';
$wgDisableSearchUpdate = !is_file( getenv( 'WD_CIRRUS_LAB' ) . '/updates' );
$wgWikidebatesNativeSearchTypeIndexEnabled = is_file( getenv( 'WD_CIRRUS_LAB' ) . '/type-index' );
$wgWikidebatesNativeSearchTypeFiltersEnabled = is_file( getenv( 'WD_CIRRUS_LAB' ) . '/filters' );
$wgWikidebatesNativeSearchResultsEnabled = true;
$wgWikidebatesNativeSearchArgumentRankingV2Enabled = true;
$wgWikidebatesNativeSearchSemanticDebatesEnabled = false;
$wgWikidebatesNativeSearchSemanticArgumentsEnabled = false;
$wgWikidebatesReadingFragments = false;
$wgWikidebatesReadingCacheDirectory = false;
$wgWikidebatesCachePreparationDirectory = false;
$wgNamespacesToBeSearchedDefault = [ NS_MAIN => true, NS_HELP => true ];
// Isolated permission fixture. Never deploy this hook.
$wgGroupPermissions['sysop']['deleterevision'] = true;
$wgHooks['getUserPermissionsErrors'][] = static function ( $title, $user, $action, &$result ) {
	if ( $action === 'read' && $user->isAnon() &&
		$title->getNamespace() === NS_MAIN &&
		$title->getDBkey() === 'Wdtypesecret_fixture' ) {
		$result = [ 'badaccess-group0' ];
		return false;
	}
	return true;
};
$wgShowExceptionDetails = true;
$wgDebugLogGroups['exception'] = getenv( 'WD_CIRRUS_LAB' ) . '/exceptions.log';
$wgDebugLogGroups['error'] = getenv( 'WD_CIRRUS_LAB' ) . '/exceptions.log';
$wgDebugLogGroups['CirrusSearch'] = getenv( 'WD_CIRRUS_LAB' ) . '/cirrus.log';
PHP
php maintenance/run.php update --quick
php maintenance/run.php "$mw/extensions/CirrusSearch/maintenance/UpdateSearchIndexConfig.php"
if [[ "$lang" == fr ]]; then
	debate=$(printf 'D\303\251bat')
	category=$(printf 'D\303\251bats')
else
	debate=Debate
	category=Debates
fi
save() {
	printf '%s\n' "$2" | php maintenance/run.php edit --createonly "$1"
}
save "Template:$debate" "<includeonly>[[Category:$category]]</includeonly>"
save 'Template:Argument' '<includeonly>[[Category:Arguments]]</includeonly>'
for number in 1 2 3 4 5 6 7; do
	save "Wdtypefixture debate $number" "{{$debate}} Common indexed text."
	save "Wdtypefixture argument $number" '{{Argument}} Common indexed text.'
	save "Wdtypefixture ordinary $number" 'Common indexed text.'
done
save 'Wdtypefixture misleading?' "Ordinary [[Category:$category]]"
save 'Help:Wdtypefixture help' 'Common indexed text.'
save 'Category:Wdtypefixture category' 'Common indexed text.'
save 'Wikidebates:Wdtypefixture project' 'Common indexed text.'
save 'Wdaliastest' '#REDIRECT [[Wdtypefixture debate 1]]'
save 'Wdtypechange fixture' "{{$debate}}"
touch "$lab/updates"
php maintenance/run.php runJobs --maxjobs 1000
# The two-pass bootstrap may queue writes. Finish the first pass before the second.
php maintenance/run.php "$mw/extensions/CirrusSearch/maintenance/ForceSearchIndex.php" --skipLinks --indexOnSkip
php maintenance/run.php runJobs --maxjobs 1000
php maintenance/run.php "$mw/extensions/CirrusSearch/maintenance/ForceSearchIndex.php" --skipParse
php maintenance/run.php runJobs --maxjobs 1000
curl --fail --silent --show-error -X POST http://127.0.0.1:9200/_refresh >/dev/null

# Migrate the already populated, untyped indexes. Do not allow replacement
# or deletion options, even in this disposable lab.
audit="$source_root/maintenance/AuditNativeSearchTypes.php"
php maintenance/run.php "$audit" > "$lab/coverage-before.json"
python3 - "$lab/coverage-before.json" <<'PY'
import json, sys
with open(sys.argv[1]) as f:
	report = json.load(f)
assert report['ready'] is False, report
assert 'error_class' not in report, report
assert sum(row['counts']['missing'] for row in report['indexes'].values()) >= 25, report
PY
curl --fail --silent --show-error 'http://127.0.0.1:9200/_cat/indices/wd_cirrus_type_lab*?format=json&h=index,uuid&s=index' > "$lab/indexes-before.json"
touch "$lab/type-index"
php maintenance/run.php "$mw/extensions/CirrusSearch/maintenance/UpdateSearchIndexConfig.php"
# Full document update preserves redirects and incoming links.
php maintenance/run.php "$mw/extensions/CirrusSearch/maintenance/ForceSearchIndex.php"
php maintenance/run.php runJobs --maxjobs 1000
curl --fail --silent --show-error -X POST http://127.0.0.1:9200/_refresh >/dev/null
curl --fail --silent --show-error 'http://127.0.0.1:9200/_cat/indices/wd_cirrus_type_lab*?format=json&h=index,uuid&s=index' > "$lab/indexes-after.json"
cmp "$lab/indexes-before.json" "$lab/indexes-after.json"
php maintenance/run.php "$audit" --require-ready | tee "$lab/coverage-after.json"

php -d opcache.enable_cli=0 -S 127.0.0.1:8767 -t "$mw" > "$lab/http.log" 2>&1 &
server_pid=$!
ready=0
for attempt in {1..60}; do
	if ! kill -0 "$server_pid" 2>/dev/null; then break; fi
	if curl --silent --fail --max-time 2 'http://127.0.0.1:8767/index.php?title=Wdtypefixture_debate_1' >/dev/null; then
		ready=1
		break
	fi
	sleep 0.25
done
test "$ready" = 1
node "$source_root/tests/nativeSearchTypes/browser.cjs" initial

printf '%s\n' '{{Argument}} Changed indexed text.' | php maintenance/run.php edit 'Wdtypechange fixture'
php maintenance/run.php runJobs --maxjobs 1000
# Full document update preserves redirects and incoming links.
php maintenance/run.php "$mw/extensions/CirrusSearch/maintenance/ForceSearchIndex.php"
php maintenance/run.php runJobs --maxjobs 1000
curl --fail --silent --show-error -X POST http://127.0.0.1:9200/_refresh >/dev/null
node "$source_root/tests/nativeSearchTypes/browser.cjs" changed

# Separate lifecycle fixtures so the original partition and timing corpus is unchanged.
save 'Wdtypesecret fixture' "{{$debate}} Confidential fixture body."
save 'Wdtypedelete fixture' '{{Argument}} Disposable deletion fixture.'
save 'Wdtypemove fixture' "{{$debate}} Disposable move fixture."
save 'Wdtypemetadata fixture' '{{Argument}} Disposable visibility fixture.'
php maintenance/run.php runJobs --maxjobs 1000
php maintenance/run.php "$mw/extensions/CirrusSearch/maintenance/ForceSearchIndex.php"
php maintenance/run.php runJobs --maxjobs 1000
curl --fail --silent --show-error -X POST http://127.0.0.1:9200/_refresh >/dev/null
node "$source_root/tests/nativeSearchTypes/lifecycle.cjs" mutate
# Real API operations must trigger the ordinary indexing/deletion jobs.
# No force-index operation here: exercise the normal update path.
php maintenance/run.php runJobs --maxjobs 1000
curl --fail --silent --show-error -X POST http://127.0.0.1:9200/_refresh >/dev/null
node "$source_root/tests/nativeSearchTypes/lifecycle.cjs" verify
php maintenance/run.php "$audit" | tee "$lab/coverage-visibility.json"
python3 - "$lab/coverage-visibility.json" <<'PY'
import json, sys
with open(sys.argv[1]) as f:
	report = json.load(f)
assert report['ready'] is False, report
assert 'error_class' not in report, report
assert sum(row['counts']['unknown'] for row in report['indexes'].values()) >= 1, report
PY
