#!/bin/bash
# Real HTTP and browser checks, only on a fresh disposable MediaWiki checkout.
set -euo pipefail
umask 077

lang=${1:-}
skin=${2:-}
case "$lang" in fr|en) ;; *) exit 2 ;; esac
case "$skin" in vector-2022|minerva) ;; *) exit 2 ;; esac
source_root=$(cd "$(dirname "$0")/../.." && pwd)
mw=$(realpath "${MW_INSTALL_PATH:?Set MW_INSTALL_PATH}")
if [[ ${WD_NATIVE_SEARCH_DISPOSABLE:-} != 1 || -e "$mw/LocalSettings.php" ||
	-L "$mw/LocalSettings.php" || ! -f "$mw/vendor/autoload.php" ||
	! -f "$mw/maintenance/run.php" || -n ${MW_CONFIG_FILE:-} ]]; then
	echo 'A disposable MediaWiki checkout without existing settings is required.' >&2
	exit 2
fi
if php -r '$s = @fsockopen("127.0.0.1", 8767, $e, $m, 0.1); exit($s ? 0 : 1);'; then
	echo 'Disposable HTTP port is occupied.' >&2
	exit 2
fi
lab=$(mktemp -d "${TMPDIR:-/tmp}/wd-native-search-http.XXXXXX")
server_pid=''
cleanup() {
	if [[ -n "$server_pid" ]]; then
		kill "$server_pid" 2>/dev/null || true
		wait "$server_pid" 2>/dev/null || true
	fi
	rm -rf -- "$lab"
}
trap cleanup EXIT
printf '%s' native-search-http > "$lab/.disposable"
export WD_NATIVE_SEARCH_LAB="$lab" WD_NATIVE_SEARCH_SKIN="$skin" WD_NATIVE_SEARCH_LANGUAGE="$lang"
export WD_NATIVE_SEARCH_MANIFEST="$source_root/extension.json"
cd "$mw"
php maintenance/run.php install --confpath "$lab" --dbtype sqlite --dbpath "$lab" \
	--dbname wd_native_search_lab --server http://127.0.0.1:8767 --scriptpath '' --lang "$lang" \
	--pass 'Disposable-search-lab-only-2026!' 'Disposable native search lab' Admin
export MW_CONFIG_FILE="$lab/LocalSettings.php"
cat >> "$MW_CONFIG_FILE" <<'PHP'
$wgArticlePath = '/index.php?title=$1';
$wgMainCacheType = CACHE_NONE;
$wgMessageCacheType = CACHE_NONE;
$wgParserCacheType = CACHE_NONE;
$wgJobRunRate = 0;
$wgUseFileCache = false;
$wgInterwikiMagic = true;
$wgDefaultSkin = getenv( 'WD_NATIVE_SEARCH_SKIN' );
if ( $wgDefaultSkin === 'minerva' ) {
	// Disposable reproduction of the portal namespace where the anonymous
	// toolbar is visible in the Wikidebates Minerva fork. Its stylesheet
	// deliberately hides this toolbar in the main namespace.
	$wgExtraNamespaces[3000] = $wgLanguageCode === 'fr' ? 'Portail' : 'Portal';
	$wgExtraNamespaces[3001] = $wgLanguageCode === 'fr' ? 'Discussion_portail' : 'Portal_talk';
	wfLoadExtension( 'MobileFrontend' );
	wfLoadSkin( 'MinervaNeue' );
	if ( getenv( 'WD_NATIVE_MINERVA_MENU_TEST' ) === '1' ) {
		$wgMFAdvancedMobileContributions = true;
		$wgMinervaAdvancedMainMenu = [ 'base' => false, 'amc' => true ];
	}
	if ( getenv( 'WD_NATIVE_HEADER_MENUS' ) === '1' ) {
		$wgMinervaShowCategories = [ 'base' => true, 'loggedin' => true, 'amc' => true ];
	}
} else {
	wfLoadSkin( 'Vector' );
}
if ( getenv( 'WD_NATIVE_EDIT_CONTROLS' ) === '1' ) {
	wfLoadExtension( 'PageFormsWikidebates' );
}
wfLoadExtension( 'Wikidebates', getenv( 'WD_NATIVE_SEARCH_MANIFEST' ) );
$wgWikidebatesGenericAuthNavigation = is_file( getenv( 'WD_NATIVE_SEARCH_LAB' ) . '/generic-auth-navigation' );
$wgWikidebatesReadingFragments = false;
$wgWikidebatesReadingCacheDirectory = false;
$wgWikidebatesCachePreparationDirectory = false;
$wgWikidebatesNativeSearchEnabled = is_file( getenv( 'WD_NATIVE_SEARCH_LAB' ) . '/enabled' );
$wgWikidebatesNativeSearchResultsEnabled = $wgWikidebatesNativeSearchEnabled;
$wgWikidebatesNativeSearchArgumentRankingV2Enabled = $wgWikidebatesNativeSearchEnabled;
// Reproduce MediaWiki 1.43's implicit advanced profile when the default
// namespace set is enumerated in a non-numeric order. Only in this lab.
if ( is_file( getenv( 'WD_NATIVE_SEARCH_LAB' ) . '/implicit-profile' ) ) {
	$wgNamespacesToBeSearchedDefault = [
		NS_MAIN => true, NS_PROJECT => true, NS_USER => true, NS_HELP => true,
	];
	$wgHooks['SearchableNamespaces'][] = static function ( array &$namespaces ) {
		$ordered = [];
		foreach ( [ NS_MAIN, NS_PROJECT, NS_USER, NS_HELP ] as $id ) {
			if ( isset( $namespaces[$id] ) ) {
				$ordered[$id] = $namespaces[$id];
			}
		}
		$namespaces = $ordered + $namespaces;
	};
	$wgHooks['SpecialSearchResultsAppend'][] = static function ( $special, $out, $term ) {
		$eligible = \MediaWiki\Extension\Wikidebates\Search\NativeSearchResults::eligibleRequest( $special, $term );
		$out->addHTML( \MediaWiki\Html\Html::element( 'div', [
			'id' => 'wd-search-profile-fixture',
			'data-profile' => $special->getProfile(),
			'data-eligible' => $eligible ? '1' : '0',
		] ) );
	};
}
$wgShowExceptionDetails = true;
$wgDebugLogGroups['exception'] = getenv( 'WD_NATIVE_SEARCH_LAB' ) . '/exceptions.log';
$wgDebugLogGroups['error'] = getenv( 'WD_NATIVE_SEARCH_LAB' ) . '/exceptions.log';
PHP
php maintenance/run.php update --quick
if [[ "$lang" == fr ]]; then
	debate='D\303\251bat'
	category='D\303\251bats'
	debate=$(printf '%b' "$debate")
	category=$(printf '%b' "$category")
else
	debate=Debate
	category=Debates
fi
save() {
	printf '%s\n' "$2" | php maintenance/run.php edit --createonly "$1"
}
save "Template:$debate" "<includeonly>[[Category:$category]]</includeonly>"
save 'Template:Argument' '<includeonly>[[Category:Arguments]]</includeonly>'
save 'Zebralab topic debate' "{{$debate}}"
save 'Zebralab topic argument' '{{Argument}}'
save 'Zebralab topic ordinary' 'An ordinary page, not an argument or debate.'
save 'Zebralab alias' '#REDIRECT [[Zebralab topic debate]]'
save 'Zebralab fallback page' 'Native search fallback fixture.'
save 'Zebralab home' 'Disposable browser fixture.'
if [[ "$skin" == minerva ]]; then
	if [[ "$lang" == fr ]]; then portal=Portail; else portal=Portal; fi
	save "$portal:Zebralab watch" 'Disposable portal watchstar fixture.'
fi
if [[ "$lang" == fr ]]; then
	keyword=$(printf '%b' 'mots-cl\303\251s')
else
	keyword=keywords
fi
save 'WD metadata cloud alpha' "{{Argument|$keyword=wd-cloud,alpha,shared}}"
save 'WD metadata cloud beta' "{{Argument|$keyword=wd-cloud,beta,shared}}"
save 'WD metadata portal' '{{#wksearch:native-cloud|type=arguments|keywords=wd-cloud}}'
save 'WD native help' '<span class="wk-help-tooltip wk-help-icon" id="wd-help-note"><span class="wk-help-content">Note [[Zebralab home|help link]]</span></span>

<div class="wk-help-tooltip" id="wd-help-banner"><i>Instructions</i><div class="wk-help-content">More information</div></div>'
if [[ ${WD_NATIVE_EDIT_CONTROLS:-} == 1 ]]; then
	test -f "$mw/extensions/PageFormsWikidebates/extension.json"
	if [[ ${WD_NATIVE_HEADER_MENUS:-} == 1 ]]; then
		save 'User:Admin' 'Disposable user page'
		# Only in the isolated SQLite wiki. Install the two actual
		# interwiki records so Vector builds its real language portlet.
		printf '%s\n' '$db = \MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase(); foreach (["fr","en"] as $prefix) { $db->newInsertQueryBuilder()->insertInto("interwiki")->row(["iw_prefix"=>$prefix,"iw_url"=>"https://example.test/\$1","iw_api"=>"","iw_wikiid"=>"","iw_local"=>0,"iw_trans"=>0])->ignore()->caller(__METHOD__)->execute(); }' | php maintenance/run.php eval
	fi
	# Actual native renderer output, not manually reconstructed edit links.
	for kind in debate argument; do
		source="$(php -r '$cases = require $argv[1]; echo $cases[$argv[2]];' "$source_root/tests/renderCases.php" "complete $kind $lang")"
		if [[ ${WD_NATIVE_HEADER_MENUS:-} == 1 && "$kind" == debate ]]; then
			if [[ "$lang" == fr ]]; then other=en; else other=fr; fi
			source=$(printf '%s\n%s\n' "$source" "[[$other:Example]]")
		fi
		save "WD edit controls $kind" "$source"
	done
fi
php maintenance/run.php runJobs --maxjobs 1000
php -d opcache.enable_cli=0 -S 127.0.0.1:8767 -t "$mw" > "$lab/http.log" 2>&1 &
server_pid=$!
ready=0
for attempt in {1..60}; do
	if ! kill -0 "$server_pid" 2>/dev/null; then break; fi
	if curl --silent --fail --max-time 2 'http://127.0.0.1:8767/index.php?title=Zebralab_home' >/dev/null; then
		ready=1
		break
	fi
	sleep 0.25
done
browser_test="$source_root/tests/nativeSearchHttp/browser.cjs"
if [[ ${WD_LOADER_STORE_TEST:-} == 1 ]]; then
	test "$skin" = vector-2022
	browser_test="$source_root/tests/nativeSearchHttp/loaderStore.cjs"
elif [[ ${WD_NATIVE_EDIT_CONTROLS:-} == 1 ]]; then
	browser_test="$source_root/tests/nativeSearchHttp/editControls.cjs"
fi
if [[ $ready != 1 ]] || ! node "$browser_test"; then
	tail -n 100 "$lab/http.log" >&2
	if [[ -f "$lab/exceptions.log" ]]; then
		tail -n 100 "$lab/exceptions.log" >&2
	fi
	exit 1
fi
