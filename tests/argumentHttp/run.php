<?php

/** Genuine HTTP requests with independent sessions; no production wiki or index. */
require dirname( __DIR__ ) . '/readingFragments/http.php';

$lang = $argv[1] ?? '';
$install = realpath( getenv( 'MW_INSTALL_PATH' ) ?: '' );
if ( !in_array( $lang, [ 'fr', 'en' ], true ) || !$install ||
	!is_file( $install . '/includes/Setup.php' ) || is_file( $install . '/LocalSettings.php' ) ) {
	throw new RuntimeException( 'Expected fr or en and an isolated MediaWiki checkout without LocalSettings.php' );
}
$root = sys_get_temp_dir() . '/wd-argument-http-' . bin2hex( random_bytes( 8 ) );
if ( !mkdir( $root, 0700 ) ) {
	throw new RuntimeException( 'Cannot create private HTTP laboratory' );
}
file_put_contents( $root . '/.disposable', 'argument-http' );
if ( !mkdir( $root . '/reading-cache', 0700 ) ) {
	throw new RuntimeException( 'Cannot initialize private reading-cache lab directory' );
}
putenv( 'WD_ARGUMENT_HTTP_ROOT=' . $root );
putenv( 'WD_ARGUMENT_HTTP_LANGUAGE=' . $lang );
putenv( 'MW_INSTALL_PATH=' . $install );
$server = null;
$log = $root . '/server.log';

function jsonRequest( array $params, array $headers = [], ?array $post = null ): array {
	$response = request( $params + [ 'api' => 1, 'format' => 'json', 'formatversion' => 2 ],
		false, $headers, $post );
	ensure( $response['status'] === 200, 'API request succeeds: ' . $response['status'] );
	$data = json_decode( $response['body'], true, 512, JSON_THROW_ON_ERROR );
	ensure( !isset( $data['error'] ), 'API has no error: ' . json_encode( $data['error'] ?? null ) );
	return $data;
}

function loginEditor( string $name ): array {
	$jar = [];
	$token = request( [ 'api' => 1, 'action' => 'query', 'meta' => 'tokens', 'type' => 'login',
		'format' => 'json' ], false );
	$cookie = absorbCookies( $jar, $token );
	$logged = request( [ 'api' => 1 ], false, [ 'Cookie: ' . $cookie ], [
		'action' => 'login', 'format' => 'json', 'lgname' => $name,
		'lgpassword' => 'Disposable-argument-http-2026!',
		'lgtoken' => json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['logintoken'],
	] );
	ensure( ( json_decode( $logged['body'], true )['login']['result'] ?? '' ) === 'Success',
		'Real HTTP login succeeds: ' . $name );
	return [ 'Cookie: ' . absorbCookies( $jar, $logged ) ];
}

function revision( string $title, array $headers ): ?array {
	$data = jsonRequest( [
		'action' => 'query', 'prop' => 'revisions', 'titles' => $title,
		'rvprop' => 'ids|content|comment', 'rvslots' => 'main',
	], $headers );
	$page = $data['query']['pages'][0];
	if ( isset( $page['missing'] ) ) {
		return null;
	}
	$rev = $page['revisions'][0];
	return [ 'pageid' => $page['pageid'], 'revid' => $rev['revid'], 'text' => $rev['slots']['main']['content'],
		'comment' => $rev['comment'] ];
}

/** These literal fixtures have no graph certificate. Test the actual source role, not an unreviewed breadcrumb. */
function nativeLiteralRelation( string $source, string $role, string $target ): bool {
	return preg_match( '~\{\{\s*' . preg_quote( $role, '~' ) . '\s*\|\s*page\s*=\s*' .
		preg_quote( $target, '~' ) . '\s*(?:\||\}\})~u', $source ) === 1;
}

function assertNativeSourceView( array $view, string $summary, string $stage ): void {
	ensure( $view['status'] === 200 && str_contains( $view['body'], $summary ),
		'Current readable argument content in source-only lab: ' . $stage );
}

function document( string $html ): DOMXPath {
	$dom = new DOMDocument();
	ensure( @$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET ), 'HTTP response contains parseable HTML' );
	return new DOMXPath( $dom );
}

/** Read the actual browser-submitted hidden and text fields, not guessed tokens. */
function formFields( DOMXPath $xpath, string $id ): array {
	$forms = $xpath->query( '//form[@id="' . $id . '"]' );
	ensure( $forms->length === 1, 'HTTP form is present: ' . $id );
	$pairs = [];
	foreach ( $xpath->query( './/input[@name] | .//textarea[@name]', $forms->item( 0 ) ) as $field ) {
		$type = strtolower( $field->getAttribute( 'type' ) );
		if ( $field->hasAttribute( 'disabled' ) ||
			in_array( $type, [ 'submit', 'button', 'reset', 'file', 'image' ], true ) ||
			( in_array( $type, [ 'checkbox', 'radio' ], true ) && !$field->hasAttribute( 'checked' ) ) ) {
			continue;
		}
		$value = $field->tagName === 'textarea' ? $field->textContent : $field->getAttribute( 'value' );
		$pairs[] = urlencode( $field->getAttribute( 'name' ) ) . '=' . urlencode( $value );
	}
	parse_str( implode( '&', $pairs ), $values );
	return $values;
}

function redirectParams( array $response ): array {
	// The development server's access log only records status codes. Retain
	// the actual exception response from this isolated lab on an unexpected
	// status, so failures in a real web request can be diagnosed precisely.
	if ( !in_array( $response['status'], [ 302, 303 ], true ) ) {
		$body = preg_replace( '~<(script|style)\b[^>]*>.*?</\1\s*>~is', '', $response['body'] );
		fwrite( STDERR, 'Unexpected HTTP ' . $response['status'] . " response:\n" .
			substr( html_entity_decode( strip_tags( $body ?? '' ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ), 0, 10000 ) . "\n" );
	}
	ensure( in_array( $response['status'], [ 302, 303 ], true ), 'Expected local redirect; HTTP ' . $response['status'] );
	$location = $response['headers']['location'][0] ?? '';
	$host = parse_url( $location, PHP_URL_HOST );
	ensure( $location !== '' && ( $host === null || $host === '127.0.0.1' ) &&
		parse_url( $location, PHP_URL_PATH ) === '/index.php', 'Redirect stays in the disposable wiki' );
	parse_str( (string)parse_url( $location, PHP_URL_QUERY ), $params );
	return $params;
}

/** Save through PageForms, refuse only the parent edit, then retry via AddArgument. */
function verifyFailedCreation( string $lang, array $editor ): void {
	$role = $lang === 'fr' ? 'Argument pour' : 'Pro argument';
	$summary = $lang === 'fr' ? 'résumé' : 'summary';
	$parentName = 'WD HTTP failed link parent';
	$other = loginEditor( 'ArgumentHttpOtherEditor' );
	foreach ( [ false, true ] as $mobile ) {
		$skin = $mobile ? 'minerva' : 'vector-2022';
		$childName = 'WD HTTP failed link child ' . $skin;
		$parent = revision( $parentName, $editor );
		$entry = [
			'title' => $lang === 'fr' ? 'Spécial:AjouterArgument' : 'Special:AddArgument',
			'parent' => $parent['pageid'], 'relation' => $role, 'useskin' => $skin,
		];
		$handoff = redirectParams( request( $entry + [
			'q' => $childName, 'reviewed' => $childName, 'intent' => 'create',
		], $mobile, $editor ) );
		$form = request( $handoff + [ 'useskin' => $skin ], $mobile, $editor );
		$values = formFields( document( $form['body'] ), 'pfForm' );
		$values['Argument'][$summary] = 'Saved despite automatic parent refusal';
		$saved = request( $handoff + [ 'useskin' => $skin ], $mobile, $editor, $values + [ 'wpSave' => '1' ] );
		$destination = redirectParams( $saved );
		$child = revision( $childName, $editor );
		ensure( $child !== null && str_contains( $child['text'], 'Saved despite automatic parent refusal' ) &&
			revision( $parentName, $editor ) === $parent, 'Only the child was saved on a real link failure: ' . $skin );
		ensure( $saved['status'] === 303 && ( $destination['recover'] ?? '' ) === (string)$child['revid'] &&
			( $destination['q'] ?? '' ) === $childName && ( $destination['parent'] ?? '' ) === (string)$parent['pageid'],
			'Failed creation redirects to the recovery page with the actual saved identity: ' .
			json_encode( [ 'status' => $saved['status'], 'destination' => $destination, 'revision' => $child['revid'] ],
				JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) );
		ensure( ( $saved['headers']['x-location'][0] ?? '' ) === ( $saved['headers']['location'][0] ?? '' ),
			'PageForms and MediaWiki agree on the failure redirect' );
		$warning = '//*[@id="wk-addargument-recovery"]';
		$unrelated = request( $destination, $mobile, $other );
		ensure( document( $unrelated['body'] )->query( $warning )->length === 0,
			'Another authenticated session cannot read the private notice' );
		$forged = $destination;
		$forged['q'] = 'WD HTTP unrelated recovery title';
		ensure( document( request( $forged, $mobile, $editor )['body'] )->query( $warning )->length === 0,
			'A changed recovery URL does not display or consume the notice' );
		$recovery = request( $destination, $mobile, $editor );
		$xpath = document( $recovery['body'] );
		ensure( $recovery['status'] === 200 && $xpath->query( $warning )->length === 1 &&
			$xpath->query( $warning . '//a' )->length === 1, 'Actual editor sees the warning and saved argument link: ' . $skin );
		$recoveryFields = formFields( $xpath, 'wk-addargument-form' );
		$blocked = request( $recoveryFields + [ 'useskin' => $skin ], $mobile, $editor );
		ensure( $blocked['status'] === 200 && document( $blocked['body'] )->query( '//form[@id="pfForm"]' )->length === 0,
			'Recovery cannot recreate the saved page, even without JavaScript' );
		$selection = $child['pageid'] . ':' . $child['revid'];
		$button = $xpath->query( '//button[@form="wk-addargument-attach" and @value="' . $selection . '"]' );
		ensure( $button->length === 1, 'Recovery offers the actual saved child for native attachment' );
		$replay = request( $destination, $mobile, $editor );
		ensure( document( $replay['body'] )->query( $warning )->length === 0,
			'Refreshing the recovery URL does not replay the one-shot notice' );
		$post = formFields( $xpath, 'wk-addargument-attach' ) + [ 'child' => $selection ];
		$retry = request( $entry, $mobile, $editor, $post );
		$return = redirectParams( $retry );
		ensure( $retry['status'] === 303 && str_replace( '_', ' ', $return['title'] ?? '' ) === $parentName,
			'Explicit native retry successfully returns to the parent' );
		$linked = revision( $parentName, $editor );
		ensure( $linked['revid'] !== $parent['revid'] && str_contains( $linked['text'], '|page=' . $childName ) &&
			revision( $childName, $editor ) === $child, 'Retry edits only the parent, never the existing argument' );
	}
}

/** Drive the actual Special:MovePage form, not the action=move API. */
function moveArgument( string $old, string $new, array $headers, bool $mobile = false ): array {
	$query = [ 'title' => 'Special:MovePage', 'target' => $old, 'useskin' => $mobile ? 'minerva' : 'vector-2022' ];
	$page = request( $query, $mobile, $headers );
	if ( in_array( $page['status'], [ 302, 303 ], true ) ) {
		$query = redirectParams( $page ) + $query;
		$page = request( $query, $mobile, $headers );
	}
	ensure( $page['status'] === 200, 'Native move form renders' );
	$xpath = document( $page['body'] );
	$values = formFields( $xpath, 'movepage' );
	$action = $xpath->query( '//form[@id="movepage"]' )->item( 0 )->getAttribute( 'action' );
	parse_str( (string)parse_url( $action, PHP_URL_QUERY ), $query );
	$values['wpNewTitleMain'] = $new;
	$values['wpNewTitleNs'] = '0';
	$values['wpLeaveRedirect'] = '1';
	$values['wpReason'] = 'Disposable rename fixture';
	unset( $values['wpMovetalk'], $values['wpMovesubpages'], $values['wpFixRedirects'] );
	$moved = request( $query + [ 'useskin' => $mobile ? 'minerva' : 'vector-2022' ], $mobile, $headers, $values );
	ensure( $moved['status'] === 200, 'Native move POST succeeds: ' . $moved['status'] );
	ensure( document( $moved['body'] )->query( '//*[@id="movepage-newlink"]' )->length === 1,
		'Native move success screen is preserved' );
	return $moved;
}

try {
	$init = proc_open( [ PHP_BINARY, __DIR__ . '/initialize.php' ], [ STDIN, STDOUT, STDERR ], $pipes );
	ensure( is_resource( $init ) && proc_close( $init ) === 0, 'HTTP fixture initialized' );
	$server = proc_open( [ PHP_BINARY, '-d', 'auto_prepend_file=' . __DIR__ . '/bootstrap.php',
		'-S', '127.0.0.1:8080', '-t', $install ],
		[ [ 'pipe', 'r' ], [ 'file', $log, 'a' ], [ 'file', $log, 'a' ] ], $pipes );
	ensure( is_resource( $server ), 'Loopback HTTP server launched' );
	fclose( $pipes[0] );
	$ready = false;
	for ( $i = 0; $i < 50; $i++ ) {
		$socket = @fsockopen( '127.0.0.1', 8080, $errno, $error, 0.1 );
		if ( $socket ) {
			fclose( $socket );
			$ready = true;
			break;
		}
		usleep( 100000 );
	}
	ensure( $ready, 'Disposable server is listening' );
	if ( getenv( 'WD_NET_SUMMARY_BROWSER' ) === '1' ) {
		ensure( getenv( 'WD_ARGUMENT_HTTP_NATIVE_FULL' ) !== '1', 'Net summary suite uses the minimal native lab' );
		$browser = proc_open( [ 'node', __DIR__ . '/netSummaryBrowser.cjs' ], [ STDIN, STDOUT, STDERR ], $pipes );
		ensure( is_resource( $browser ) && proc_close( $browser ) === 0,
			'Actual PageForms summary adapter and persisted revision comments' );
		return;
	}

	$editor = loginEditor( 'ArgumentHttpEditor' );
	if ( getenv( 'WD_MOVE_TITLE_BROWSER' ) === '1' && getenv( 'WD_ARGUMENT_HTTP_NATIVE_FULL' ) !== '1' ) {
		$browser = proc_open( [ 'node', __DIR__ . '/moveTitleBrowser.cjs' ], [ STDIN, STDOUT, STDERR ], $pipes );
		ensure( is_resource( $browser ) && proc_close( $browser ) === 0,
			'Real browser renames through the multiline field on both skins' );
		$browser = proc_open( [ 'node', __DIR__ . '/bibliographyBrowser.cjs' ], [ STDIN, STDOUT, STDERR ], $pipes );
		ensure( is_resource( $browser ) && proc_close( $browser ) === 0,
			'Real Page Forms bibliography tokens on both skins' );
	}
	verifyFailedCreation( $lang, $editor );

	// Real action=edit requests on all HTTP lab variants, including MariaDB
	// with full native rendering. The new graph guard must refuse the revision, not just hide
	// a UI control. Successful additions exercise the primary drift check.
	$cycleEditor = loginEditor( 'ArgumentHttpCycleEditor' );
	$cycleToken = jsonRequest( [ 'action' => 'query', 'meta' => 'tokens' ], $cycleEditor )['query']['tokens']['csrftoken'];
	$cycleA = 'WD HTTP cycle guard first';
	$cycleB = 'WD HTTP cycle guard second';
	$cycleMissing = 'WD HTTP cycle guard absent';
	$cycleSummary = $lang === 'fr' ? 'résumé' : 'summary';
	$cycleJust = 'justifications';
	$cycleObj = 'objections';
	$cycleEdit = static function ( string $name, string $text, ?int $base = null ) use ( $cycleEditor, $cycleToken ): array {
		$data = [
			'action' => 'edit', 'title' => $name, 'text' => $text,
			'token' => $cycleToken, 'errorformat' => 'raw',
		];
		if ( $base !== null ) {
			$data['baserevid'] = $base;
		}
		$response = request( [ 'api' => 1, 'format' => 'json', 'formatversion' => 2 ],
			false, $cycleEditor, $data );
		ensure( $response['status'] === 200, 'Cycle fixture API responds normally' );
		return json_decode( $response['body'], true, 512, JSON_THROW_ON_ERROR );
	};
	$cycleResult = $cycleEdit( $cycleA, '{{Argument|' . $cycleSummary . '=HTTP graph fixture}}' );
	ensure( ( $cycleResult['edit']['result'] ?? '' ) === 'Success', 'Create first argument through ordinary API' );
	$cycleResult = $cycleEdit( $cycleB, '{{Argument|' . $cycleObj . '={{Objection|page=' . $cycleA . '}}}}' );
	ensure( ( $cycleResult['edit']['result'] ?? '' ) === 'Success', 'Create verified ordinary argument edge' );
	$cycleBefore = revision( $cycleA, $cycleEditor );
	$cycleResult = $cycleEdit( $cycleA, '{{Argument|' . $cycleJust . '={{Justification|page=' . $cycleB . '}}}}',
		$cycleBefore['revid'] );
	ensure( str_contains( json_encode( $cycleResult, JSON_THROW_ON_ERROR ), 'wikidebates-argument-relation-cycle' ),
		'Real API returns the specific cycle error: ' . json_encode( $cycleResult ) );
	ensure( revision( $cycleA, $cycleEditor ) === $cycleBefore, 'Cyclic API edit cannot change the page or revision' );
	$cycleResult = $cycleEdit( $cycleA, '{{Argument|' . $cycleJust . '={{Justification|page=' . $cycleMissing . '}}}}',
		$cycleBefore['revid'] );
	ensure( ( $cycleResult['edit']['result'] ?? '' ) === 'Success', 'Safe missing target accepted by ordinary API' );
	$cycleResult = $cycleEdit( $cycleMissing, '{{Argument|' . $cycleObj . '={{Objection|page=' . $cycleA . '}}}}' );
	ensure( str_contains( json_encode( $cycleResult, JSON_THROW_ON_ERROR ), 'wikidebates-argument-relation-cycle' ),
		'Creation of a previously missing target cannot introduce a cycle' );
	ensure( revision( $cycleMissing, $cycleEditor ) === null, 'Refused creation leaves the target missing' );
	// Retargeting an alias changes the effective graph without editing an
	// argument. Exercise this with actual saved revisions, including an
	// intermediate redirect and a previously missing destination.
	$aliasA = 'WD HTTP cycle redirect source';
	$aliasB = 'WD HTTP cycle redirect old target';
	$aliasC = 'WD HTTP cycle redirect safe target';
	$aliasName = 'WD HTTP cycle redirect alias';
	$aliasIntermediate = 'WD HTTP cycle redirect intermediate';
	$aliasMissing = 'WD HTTP cycle redirect missing alias';
	$aliasOrdinary = 'WD HTTP cycle redirect ordinary terminal';
	$aliasInitial = [
		$aliasB => '{{Argument}}',
		$aliasC => '{{Argument}}',
		$aliasOrdinary => 'Ordinary public content, not an argument.',
		$aliasName => '#REDIRECT [[' . $aliasB . ']]',
		$aliasIntermediate => '#REDIRECT [[' . $aliasName . ']]',
		$aliasA => '{{Argument|justifications={{Justification|page=' . $aliasIntermediate . '}}' .
			'{{Justification|page=' . $aliasMissing . '}}}}',
	];
	foreach ( $aliasInitial as $name => $sourceText ) {
		$created = $cycleEdit( $name, $sourceText );
		ensure( ( $created['edit']['result'] ?? '' ) === 'Success',
			'Create ordinary redirect fixture: ' . $name . ' ' . json_encode( $created ) );
	}
	$aliasBefore = revision( $aliasName, $cycleEditor );
	$aliasSourceBefore = revision( $aliasA, $cycleEditor );
	foreach ( [
		'#REDIRECT [[' . $aliasA . ']]',
		'{{Argument|objections={{Objection|page=' . $aliasA . '}}}}',
	] as $cycleText ) {
		$rejected = $cycleEdit( $aliasName, $cycleText, $aliasBefore['revid'] );
		ensure( str_contains( json_encode( $rejected, JSON_THROW_ON_ERROR ), 'wikidebates-argument-relation-cycle' ),
			'Redirect retarget or conversion to argument cannot close a cycle through an intermediate alias: ' .
			json_encode( $rejected ) );
		ensure( revision( $aliasName, $cycleEditor ) === $aliasBefore,
			'Refused alias change preserves its exact previous revision' );
	}
	$rejected = $cycleEdit( $aliasMissing, '#REDIRECT [[' . $aliasA . ']]' );
	ensure( str_contains( json_encode( $rejected, JSON_THROW_ON_ERROR ), 'wikidebates-argument-relation-cycle' ),
		'Creating a redirect at a missing argument target cannot create a cycle: ' . json_encode( $rejected ) );
	ensure( revision( $aliasMissing, $cycleEditor ) === null, 'Refused alias creation leaves the title absent' );
	$accepted = $cycleEdit( $aliasName, '#REDIRECT [[' . $aliasC . ']]', $aliasBefore['revid'] );
	ensure( ( $accepted['edit']['result'] ?? '' ) === 'Success', 'Safe retarget to an argument is accepted' );
	$aliasCurrent = revision( $aliasName, $cycleEditor );
	ensure( $aliasCurrent['revid'] !== $aliasBefore['revid'], 'Safe redirect change creates its own revision' );
	$accepted = $cycleEdit( $aliasName, '#REDIRECT [[' . $aliasOrdinary . ']]', $aliasCurrent['revid'] );
	ensure( ( $accepted['edit']['result'] ?? '' ) === 'Success',
		'Retargeting to ordinary public content is not treated as an argument cycle: ' . json_encode( $accepted ) );
	ensure( revision( $aliasA, $cycleEditor ) === $aliasSourceBefore, 'Alias edits do not rewrite the referencing argument' );
	// Restore the valid argument terminal to keep the graph usable for
	// subsequent fixture renders.
	$aliasCurrent = revision( $aliasName, $cycleEditor );
	$accepted = $cycleEdit( $aliasName, '#REDIRECT [[' . $aliasC . ']]', $aliasCurrent['revid'] );
	ensure( ( $accepted['edit']['result'] ?? '' ) === 'Success', 'Restore the legitimate argument terminal' );
	$aliasTarget = revision( $aliasC, $cycleEditor );
	$rejected = $cycleEdit( $aliasC, '#REDIRECT [[' . $aliasA . ']]', $aliasTarget['revid'] );
	ensure( str_contains( json_encode( $rejected, JSON_THROW_ON_ERROR ), 'wikidebates-argument-relation-cycle' ),
		'Converting an existing argument to a redirect cannot close the cycle: ' . json_encode( $rejected ) );
	ensure( revision( $aliasC, $cycleEditor ) === $aliasTarget, 'Refused argument conversion does not change the target' );
	echo "OK: real API redirect retarget, alias conversion and missing redirect cycles ($lang)\n";

	if ( getenv( 'WD_ARGUMENT_HTTP_DB' ) === 'mariadb' ) {
		foreach ( [ 'source', 'target', 'control' ] as $suffix ) {
			$created = $cycleEdit( 'WD HTTP cycle lock ' . $suffix,
				'{{Argument|' . $cycleSummary . '=Independent lock fixture}}' );
			ensure( ( $created['edit']['result'] ?? '' ) === 'Success', 'Create real MariaDB lock fixture ' . $suffix );
		}
		$source = revision( 'WD HTTP cycle lock source', $cycleEditor );
		$linked = $cycleEdit( 'WD HTTP cycle lock source',
			'{{Argument|justifications={{Justification|page=WD HTTP cycle lock target}}' .
			'{{Justification|page=WD HTTP cycle lock missing}}}}', $source['revid'] );
		ensure( ( $linked['edit']['result'] ?? '' ) === 'Success',
			'The safe real MariaDB graph edit succeeds: ' . json_encode( $linked ) );
		$probe = json_decode( file_get_contents( $root . '/graph-lock-probe.json' ), true, 512, JSON_THROW_ON_ERROR );
		ensure( $probe === [ 'target' => 'locked', 'control' => 'available', 'missing' => 'locked', 'native_transaction' => true ],
			'Consulted row remains locked through revision insertion, unrelated row does not: ' . json_encode( $probe ) );
		$connection = new PDO( 'mysql:host=127.0.0.1;port=3307;dbname=wd_argument_http',
			'wd_argument_http', 'disposable-argument-http', [ PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION ] );
		$connection->beginTransaction();
		try {
			$released = $connection->query( "SELECT page_id FROM page WHERE page_namespace = 0 AND page_title = 'WD_HTTP_cycle_lock_target' FOR UPDATE NOWAIT" );
			ensure( (int)$released->fetchColumn() > 0, 'Graph lock released at native commit' );
		} finally {
			$connection->rollBack();
		}
		ensure( revision( 'WD HTTP cycle lock missing', $cycleEditor ) === null,
			'The rolled-back missing-key probe creates no wiki page' );
		$created = $cycleEdit( 'WD HTTP cycle lock missing', '{{Argument}}' );
		ensure( ( $created['edit']['result'] ?? '' ) === 'Success',
			'Missing title can be created normally after the source commit' );
		echo "OK: independent MariaDB lock probe at native save and after commit ($lang)\n";
		require __DIR__ . '/cycleRace.php';
	}
	echo 'OK: real API cycle prevention and missing-target creation (' . $lang . ")\n";

	if ( getenv( 'WD_ARGUMENT_HTTP_NATIVE_FULL' ) === '1' ) {
		$roles = $lang === 'fr' ? [ 'Argument pour', 'Argument contre', 'Justification', 'Objection' ] :
			[ 'Pro argument', 'Con argument', 'Justification', 'Objection' ];
		$summary = $lang === 'fr' ? 'résumé' : 'summary';
		$parentDebate = 'WD semantic creation debate';
		$parentArgument = 'WD semantic creation parent argument';
		foreach ( $roles as $index => $role ) {
			$parentName = $index < 2 ? $parentDebate : $parentArgument;
			$parent = revision( $parentName, $editor );
			$entry = [
				'title' => $lang === 'fr' ? 'Spécial:AjouterArgument' : 'Special:AddArgument',
				'parent' => $parent['pageid'], 'relation' => $role,
			];
			$childName = 'WD semantic HTTP child ' . $index;
			$mobile = $index % 2 === 1;
			$skinName = $mobile ? 'minerva' : 'vector-2022';
			$start = request( $entry + [ 'useskin' => $skinName ], $mobile, $editor );
			$startDoc = document( $start['body'] );
			$prefixes = $lang === 'fr' ? [
				"Cet argument sera un argument « pour » dans le débat\u{00a0}: ",
				"Cet argument sera un argument « contre » dans le débat\u{00a0}: ",
				"Cet argument sera une justification de\u{00a0}: ",
				"Cet argument sera une objection à\u{00a0}: ",
			] : [
				'This argument will be a “pro” argument in the debate: ',
				'This argument will be a “con” argument in the debate: ',
				'This argument will be a justification of: ',
				'This argument will be an objection to: ',
			];
			$banner = $startDoc->query( '//div[contains(@class,"wk-addargument__parent-banner") and contains(@class,"' .
				( $index % 2 === 0 ? 'is-pro' : 'is-against' ) . '")]' )->item( 0 );
			ensure( $start['status'] === 200 && $banner !== null &&
				$banner->textContent === $prefixes[$index] . $parentName . '.' &&
				$startDoc->query( './/a[@title="' . $parentName . '"]', $banner )->length === 1,
				'Correct localized prospective parent banner for ' . $role . ' in ' . $skinName );
			$hover = $startDoc->query( './/span[@class="hover-map" and not(@data-argument) and not(@data-debate)]' .
				'/a[@href and @title="' . $parentName . '"]', $banner );
			ensure( $hover->length === 1,
				'Parent banner uses the existing full map hover without a current argument: ' . $role . ' in ' . $skinName );
			// reviewed represents the explicit choice to create after searching.
			$handoff = redirectParams( request( $entry + [
				'q' => $childName, 'reviewed' => $childName, 'intent' => 'create',
				'useskin' => $skinName,
			], $mobile, $editor ) );
			$form = request( $handoff + [ 'useskin' => $skinName ], $mobile, $editor );
			ensure( $form['status'] === 200, 'Real semantic creation form: ' . $role );
			$values = formFields( document( $form['body'] ), 'pfForm' );
			$values['Argument'][$summary] = 'HTTP semantic creation fixture';
			$saved = request( $handoff + [ 'useskin' => $skinName ], $mobile, $editor, $values + [ 'wpSave' => '1' ] );
			$destination = redirectParams( $saved );
			ensure( str_replace( '_', ' ', $destination['title'] ?? '' ) === $childName,
				'Successful save redirects straight to its child: ' . $role );
			// Follow the actual redirect before making any revision lookup, purge,
			// API request, reload, or job-run request. No client JS executes.
			$view = request( $destination + [ 'useskin' => $skinName ], $mobile, $editor );
			assertNativeSourceView( $view, 'HTTP semantic creation fixture', 'first redirected view: ' . $role );
			$second = request( $destination + [ 'useskin' => $skinName ], $mobile, [] );
			assertNativeSourceView( $second, 'HTTP semantic creation fixture', 'first anonymous view: ' . $role );
			$child = revision( $childName, $editor );
			$linked = revision( $parentName, $editor );
			ensure( $child !== null && $linked['revid'] !== $parent['revid'] &&
				nativeLiteralRelation( $linked['text'], $role, $childName ),
				'Real native creation persists both source revisions and exact role: ' . $role );
			$childLabel = $lang === 'fr' ? 'titre-affiché' : 'displayed-title';
			ensure( !str_contains( $linked['text'], '|'. $childLabel . '=' . $childName ),
				'Automatic attachment does not duplicate the displayed title: ' . $role );
		}
		// Exercise the real rename POST with native rendering, too. Give the
		// renamed child a second parent so the internal API saves twice in
		// the same request, as it does on the production special page.
		$oldName = 'WD semantic HTTP child 0';
		$newName = 'WD semantic HTTP child corrected';
		$labelField = $lang === 'fr' ? 'titre-affiché' : 'displayed-title';
		$debateTemplate = $lang === 'fr' ? 'Débat' : 'Debate';
		$field = $lang === 'fr' ? 'arguments-pour' : 'pro-arguments';
		$secondParent = 'WD semantic rename second debate';
		$token = jsonRequest( [ 'action' => 'query', 'meta' => 'tokens' ], $editor )['query']['tokens']['csrftoken'];
		$extra = jsonRequest( [], $editor, [
			'action' => 'edit', 'title' => $secondParent,
			'text' => '{{' . $debateTemplate . "\n|$field={{" . $roles[0] .
				"\n|page=$oldName\n|$labelField=$oldName\n}}\n}}",
			'createonly' => '1', 'token' => $token,
		] );
		ensure( $extra['edit']['result'] === 'Success', 'Second real semantic parent created' );
		$legacy = revision( $parentDebate, $editor );
		$legacyText = $legacy['text'];
		foreach ( [ $oldName, 'WD semantic HTTP child 1' ] as $legacyName ) {
			$needle = "|page=$legacyName\n}}";
			ensure( substr_count( $legacyText, $needle ) === 1, 'Expected one automatic relation before seeding historical labels' );
			$legacyText = str_replace( $needle, "|page=$legacyName\n|$labelField=$legacyName\n}}", $legacyText );
		}
		$legacyEdit = jsonRequest( [], $editor, [
			'action' => 'edit', 'title' => $parentDebate, 'text' => $legacyText,
			'baserevid' => $legacy['revid'], 'token' => $token,
		] );
		ensure( $legacyEdit['edit']['result'] === 'Success', 'Historical explicit labels seeded for the existing rename tests' );
		$automaticParent = 'WD semantic automatic rename debate';
		$automaticEdit = jsonRequest( [], $editor, [
			'action' => 'edit', 'title' => $automaticParent,
			'text' => '{{' . $debateTemplate . "\n|$field={{" . $roles[0] . "\n|page=$oldName\n}}\n}}",
			'createonly' => '1', 'token' => $token,
		] );
		ensure( $automaticEdit['edit']['result'] === 'Success', 'Automatic rename fixture created' );
		$automaticBefore = revision( $automaticParent, $editor );
		$selectedAutomatic = 'WD semantic selected automatic rename debate';
		$createdAutomatic = jsonRequest( [], $editor, [
			'action' => 'edit', 'title' => $selectedAutomatic, 'text' => $automaticBefore['text'],
			'createonly' => '1', 'token' => $token,
		] );
		ensure( $createdAutomatic['edit']['result'] === 'Success', 'Second automatic parent created' );
		$selectedAutomaticBefore = revision( $selectedAutomatic, $editor );
		$automaticWarm = request( [ 'title' => str_replace( ' ', '_', $automaticParent ) ], false, [] );
		ensure( $automaticWarm['status'] === 200, 'Automatic parent warmed before move' );
		$before = [];
		foreach ( [ $parentDebate, $secondParent ] as $parent ) {
			$before[$parent] = revision( $parent, $editor );
		}
		$move = moveArgument( $oldName, $newName, $editor );
		// In this lab the actual reviewed graph is absent. Its first-view
		// relation assertions live in argumentGraphLinkHttp.php and the
		// reviewed HTTP rename suite, never in the retired SMW fallback.
		assertNativeSourceView( request( [ 'title' => str_replace( ' ', '_', $newName ) ], false, $editor ),
			'HTTP semantic creation fixture', 'native move' );
		ensure( revision( $automaticParent, $editor ) === $automaticBefore,
			'Automatic parent source is unchanged by the native move' );
		$dom = document( $move['body'] );
		$values = formFields( $dom, 'wk-rename-form' );
		$actualIds = array_map( 'intval', $values['parents'] ?? [] );
		$expectedIds = [ ...array_column( $before, 'pageid' ), $automaticBefore['pageid'], $selectedAutomaticBefore['pageid'] ];
		sort( $actualIds );
		sort( $expectedIds );
		ensure( $actualIds === $expectedIds, 'Explicit and automatic parents are all offered' );
		$values['parents'] = array_values( array_filter( $values['parents'],
			static fn ( $id ) => (int)$id !== $automaticBefore['pageid'] ) );
		$action = $dom->query( '//form[@id="wk-rename-form"]' )->item( 0 )->getAttribute( 'action' );
		parse_str( (string)parse_url( $action, PHP_URL_QUERY ), $query );
		$saved = request( $query, false, $editor, $values );
		$destination = redirectParams( $saved );
		ensure( $saved['status'] === 303 && str_replace( '_', ' ', $destination['title'] ?? '' ) === $newName,
			'Native multi-parent rename confirmation commits and redirects' );
		// Follow the actual 303, without an API read, manual purge or reload.
		assertNativeSourceView( request( $destination, false, $editor ), 'HTTP semantic creation fixture', 'confirmation redirect' );
		assertNativeSourceView( request( $destination, false, [] ), 'HTTP semantic creation fixture', 'anonymous view' );
		foreach ( $before as $parent => $record ) {
			$after = revision( $parent, $editor );
			ensure( $after['revid'] !== $record['revid'] &&
				$after['text'] === str_replace( "|page=$oldName\n|$labelField=$oldName", "|page=$newName\n|$labelField=$newName", $record['text'] ),
				'Native rename updates the exact displayed title and target: ' . $parent );
		}
		ensure( revision( $automaticParent, $editor ) === $automaticBefore,
			'Unselected automatic parent is not rewritten by confirmation' );
		$selectedAfter = revision( $selectedAutomatic, $editor );
		ensure( $selectedAfter['text'] === str_replace( "|page=$oldName\n", "|page=$newName\n", $selectedAutomaticBefore['text'] ),
			'Selected automatic title updates only its literal page' );
		$assertLocalLabel = static function ( string $parent, string $display, string $target ) use ( $editor ): void {
			foreach ( [ 'vector-2022', 'minerva' ] as $skin ) {
				$view = request( [ 'title' => $parent, 'useskin' => $skin ], $skin === 'minerva', $editor );
				$doc = document( $view['body'] );
				$links = $doc->query( '//a[@title="' . $target . '"]' );
				$found = false;
				foreach ( $links as $link ) {
					$found = $found || trim( $link->textContent ) === $display;
				}
				ensure( $view['status'] === 200 && $found, 'Actual renderer preserves literal display and link: ' . $skin . ' / ' . $parent );
			}
		};
		$assertLocalLabel( $automaticParent, $oldName, $oldName );
		$assertLocalLabel( $selectedAutomatic, $newName, $newName );
		// A customized displayed title must not be changed, and the move
		// still needs the same native semantic/cache treatment.
		$customOld = 'WD semantic HTTP child 1';
		$customNew = 'WD semantic HTTP child contextual';
		$record = revision( $parentDebate, $editor );
		$customText = str_replace( "|$labelField=$customOld", "|$labelField=Contextual label", $record['text'] );
		ensure( $customText !== $record['text'], 'Customized label fixture changes the existing parent' );
		$edit = jsonRequest( [], $editor, [
			'action' => 'edit', 'title' => $parentDebate, 'text' => $customText,
			'baserevid' => $record['revid'], 'token' => $token,
		] );
		ensure( $edit['edit']['result'] === 'Success', 'Customized label saved' );
		$customBefore = revision( $parentDebate, $editor );
		$customMove = moveArgument( $customOld, $customNew, $editor, true );
		ensure( document( $customMove['body'] )->query( '//form[@id="wk-rename-form"]' )->length === 0,
			'No follow-up proposal for a customized label' );
		assertNativeSourceView( request( [ 'title' => str_replace( ' ', '_', $customNew ), 'useskin' => 'minerva' ], true, $editor ),
			'HTTP semantic creation fixture', 'customized label native move' );
		ensure( revision( $parentDebate, $editor ) === $customBefore,
			'Custom parent is untouched until daily maintenance' );
		echo 'Verified native direct multi-parent rename, committed source and readable first views (' . $lang . ")\n";
		// Existing children keep their revisions. Warm their anonymous parser
		// output in separate HTTP requests, then exercise the actual attachment
		// POST and follow the redirect with no reload or intervening purge.
		foreach ( $roles as $index => $role ) {
			$childName = match ( $index ) {
				0 => $newName,
				1 => $customNew,
				default => 'WD semantic HTTP child ' . $index,
			};
			$parentName = $index < 2 ? $parentDebate : $parentArgument;
			$newRoleIndex = $index ^ 1;
			$newRole = $roles[$newRoleIndex];
			$skinName = $index % 2 === 0 ? 'vector-2022' : 'minerva';
			$mobile = $index % 2 === 1;
			$parent = revision( $parentName, $editor );
			$child = revision( $childName, $editor );
			$selection = $child['pageid'] . ':' . $child['revid'];
			$originalTarget = $index === 1 ? $customOld : $childName;
			ensure( nativeLiteralRelation( $parent['text'], $role, $originalTarget ) &&
				!nativeLiteralRelation( $parent['text'], $newRole, $childName ),
				'Exact original role only before attachment: ' . $role );
			for ( $round = 0; $round < 2; $round++ ) {
				assertNativeSourceView( request( [ 'title' => $childName, 'useskin' => $skinName ], $mobile ),
					'HTTP semantic creation fixture', 'warm existing child' );
			}
			$entry = [
				'title' => $lang === 'fr' ? 'Spécial:AjouterArgument' : 'Special:AddArgument',
				'parent' => $parent['pageid'], 'relation' => $newRole, 'q' => $childName,
			];
			$form = request( $entry + [ 'useskin' => $skinName ], $mobile, $editor );
			$doc = document( $form['body'] );
			$button = $doc->query( '//*[@id="wk-addargument-results"]//button[@name="child"]' )->item( 0 );
			ensure( $form['status'] === 200 && $button && $button->getAttribute( 'value' ) === $selection,
				'Exact existing argument can be attached in a second role' );
			$post = formFields( $doc, 'wk-addargument-attach' ) + [ 'child' => $selection ];
			$attached = request( $entry + [ 'useskin' => $skinName ], $mobile, $editor, $post );
			$destination = redirectParams( $attached );
			ensure( $attached['status'] === 303 && str_replace( '_', ' ', $destination['title'] ?? '' ) === $parentName,
				'Existing semantic attachment redirects to its parent' );
			$parentView = request( $destination + [ 'useskin' => $skinName ], $mobile, $editor );
			ensure( $parentView['status'] === 200, 'First redirected parent is readable' );
			foreach ( [ [], $editor ] as $headers ) {
				assertNativeSourceView( request( [ 'title' => $childName, 'useskin' => $skinName ], $mobile, $headers ),
					'HTTP semantic creation fixture', 'readable existing child after attachment: ' . $role );
			}
			$afterParent = revision( $parentName, $editor );
			ensure( revision( $childName, $editor ) === $child &&
				$afterParent['revid'] !== $parent['revid'] &&
				nativeLiteralRelation( $afterParent['text'], $newRole, $childName ) &&
				( nativeLiteralRelation( $afterParent['text'], $role, $originalTarget ) ||
					nativeLiteralRelation( $afterParent['text'], $role, $childName ) ),
				'Actual attachment writes only the parent and preserves both literal roles' );
		}
		require __DIR__ . '/renameTargets.php';
		$keptAutomatic = revision( $automaticParent, $editor );
		ensure( $keptAutomatic['text'] === str_replace( "|page=$oldName\n",
			"|page=$newName\n|$labelField=$oldName\n", $automaticBefore['text'] ),
			'Daily maintenance canonicalizes the unselected automatic relation and pins its former label' );
		$assertLocalLabel( $automaticParent, $oldName, $newName );
		if ( getenv( 'WD_ARGUMENT_HTTP_DB' ) === 'mariadb' ) {
			require __DIR__ . '/renameActualRace.php';
		}
		echo 'OK: ' . count( $GLOBALS['checks'] ) . ' native source, redirect, transaction and attachment HTTP assertions (no graph authority) (' . $lang . ")\n";
		return;
	}
	$other = loginEditor( 'ArgumentHttpOtherEditor' );
	$parentTitle = 'WD HTTP parent debate';
	$childTitle = 'WD HTTP existing argument';
	$parent = revision( $parentTitle, $editor );
	$child = revision( $childTitle, $editor );
	$role = $lang === 'fr' ? 'Argument pour' : 'Pro argument';
	$summary = $lang === 'fr' ? 'résumé' : 'summary';
	$initField = $lang === 'fr' ? 'initialisation' : 'initialization';
	$context = [ 'parent' => $parent['pageid'], 'relation' => $role ];
	// MediaWiki canonicalizes special-page GET aliases in the content language.
	// Assert the historical English alias redirects without dropping context.
	$entry = [ 'title' => $lang === 'fr' ? 'Spécial:AjouterArgument' : 'Special:AddArgument' ] + $context;
	if ( $lang === 'fr' ) {
		$alias = request( [ 'title' => 'Special:AddArgument' ] + $context, false, $editor );
		$destination = redirectParams( $alias );
		ensure( str_replace( '_', ' ', $destination['title'] ?? '' ) === $entry['title'] &&
			(string)$destination['parent'] === (string)$context['parent'] &&
			$destination['relation'] === $context['relation'], 'Localized canonical alias preserves the parent and relation' );
	}
	$exact = [ 'action' => 'wikidebatesargumentcandidates', 'q' => 'WD HTTP alias' ] + $context;
	$api = jsonRequest( $exact, $editor )['wikidebatesargumentcandidates'];
	$selection = $child['pageid'] . ':' . $child['revid'];
	ensure( $api['status'] === 'exact' && $api['exact']['selection'] === $selection &&
		$api['similar'] === [] && $api['searchAvailable'] === true,
		'Actual JSON formatversion=2 carries an exact resolved identity and an empty array' );
	$currentPartialTitle = $lang === 'fr'
		? "Dieu n'est pas un objet, seule une rencontre permet de l'appréhender"
		: 'God is not an object, only an encounter allows us to know him';
	$partialRevision = revision( $currentPartialTitle, $editor );
	$partialSelection = $partialRevision['pageid'] . ':' . $partialRevision['revid'];
	$partials = $lang === 'fr'
		? [ 'Considérer Dieu', 'Considérer Dieu comme', 'Considérer Dieu comme...', "Dieu n'est pas un objet",
			'Considérer Dieu comme un objet posé devant nous est une attitude fausse, il doit être appréhendé dans une relation',
			"Dieu n'est pas un objet, seule une rencontre permet de l'appréhend" ]
		: [ 'Considering God', 'Considering God as', 'Considering God as...', 'God is not an object',
			'Considering God as an object before us is mistaken, we must approach him through a personal',
			'God is not an object, only an encounter allows us to know' ];
	foreach ( $partials as $partialTitle ) {
		$partial = jsonRequest( [ 'action' => 'wikidebatesargumentcandidates', 'q' => $partialTitle ] + $context,
			$editor )['wikidebatesargumentcandidates'];
		ensure( $partial['status'] === 'missing' && $partial['searchAvailable'] === true &&
			( $partial['similar'][0]['selection'] ?? '' ) === $partialSelection &&
			$partial['similar'][0]['title'] === $currentPartialTitle,
			'Actual HTTP short or almost-complete current or renamed title returns the canonical identity first: ' . $partialTitle );
	}
	$dotted = jsonRequest( [ 'action' => 'wikidebatesargumentcandidates', 'q' => $childTitle . '.' ] + $context,
		$editor )['wikidebatesargumentcandidates'];
	ensure( $dotted['status'] === 'exact' && $dotted['exact']['selection'] === $selection,
		'An extra final period does not evade the exact check' );
	$legacyTitle = 'Zygomatic otters inhabit peatlands.';
	$legacy = revision( $legacyTitle, $editor );
	$legacyResult = jsonRequest( [ 'action' => 'wikidebatesargumentcandidates', 'q' => rtrim( $legacyTitle, '.' ) ] + $context,
		$editor )['wikidebatesargumentcandidates'];
	ensure( $legacyResult['status'] === 'exact' && $legacyResult['exact']['title'] === $legacyTitle &&
		$legacyResult['exact']['selection'] === $legacy['pageid'] . ':' . $legacy['revid'],
		'Old dotted title retains its actual page and revision identity' );
	$legacyBlocked = request( $entry + [ 'q' => rtrim( $legacyTitle, '.' ), 'intent' => 'create',
		'reviewed' => rtrim( $legacyTitle, '.' ) ], false, $editor );
	ensure( $legacyBlocked['status'] === 200 && document( $legacyBlocked['body'] )->query( '//form[@id="pfForm"]' )->length === 0,
		'A reviewed marker cannot bypass the legacy dotted-title duplicate check' );
	$abbrev = jsonRequest( [ 'action' => 'wikidebatesargumentcandidates', 'q' => 'There are many examples, etc.' ] + $context,
		$editor )['wikidebatesargumentcandidates'];
	ensure( $abbrev['status'] === 'exact' && $abbrev['exact']['title'] === 'There are many examples, etc.',
		'Abbreviation punctuation remains part of the actual title' );

	foreach ( [ [ 'vector-2022', false ], [ 'minerva', true ] ] as [ $skinName, $mobile ] ) {
		$page = request( $entry + [ 'q' => $childTitle, 'useskin' => $skinName ], $mobile, $editor );
		ensure( $page['status'] === 200 && str_contains( skin( $page ), 'skin-' . ( $mobile ? 'minerva' : 'vector' ) ),
			'Actual HTTP special page renders in ' . $skinName );
		// Treat each skin's form as a real browser would, preserving the actual
		// session-bound token and posting to the localized action.
		$xpath = document( $page['body'] );
		ensure( str_contains( skin( $page ), 'wk-addargument-page' ),
			'Only this special page opts into the focused skin layout: ' . $skinName );
		ensure( $xpath->query( '//*[@id="wk-addargument-form"][@data-state="exact"]' )->length === 1,
			'Server-side form exposes the exact visual state: ' . $skinName );
		ensure( $xpath->query( '//*[@id="wk-addargument-results"]//*[@data-state="exact"]' )->length === 1,
			'Server-side exact status is visible without JavaScript: ' . $skinName );
		ensure( $xpath->query( '//label[@for="wk-addargument-query"][contains(@class,"wk-addargument__sr-only")]' )->length === 1 &&
			$xpath->query( '//input[@id="wk-addargument-query"][@required][not(@aria-describedby="wk-addargument-help")]' )->length === 1 &&
			$xpath->query( '//*[@id="wk-addargument-form"]//*[contains(@class,"oo-ui-indicator-required")]' )->length === 0,
			'Required search input keeps its accessible name without a visible duplicate label or asterisk: ' . $skinName );
		ensure( $xpath->query( '//*[@id="wk-addargument-announcement"][@role="status"][contains(@class,"wk-addargument__sr-only")]' )->length === 1,
			'Live search announcement uses the same local screen-reader-only style: ' . $skinName );
		$guidance = $xpath->query( '//*[@class="wk-addargument__guidance"]' );
		ensure( $guidance->length === 1 &&
			$xpath->query( './/ol/li', $guidance->item( 0 ) )->length === 3 &&
			$xpath->query( './/ol/li/b | .//ol/li/strong', $guidance->item( 0 ) )->length === 3,
			'All three localized editorial recommendations retain their list and emphasis: ' . $skinName );
		$banner = $xpath->query( '//div[contains(@class,"wk-addargument__parent-banner") and contains(@class,"bandeau-en-tete") and contains(@class,"wk-icon-argument") and contains(@class,"is-pro")]' )->item( 0 );
		ensure( $banner !== null && $banner->textContent === ( $lang === 'fr' ?
			"Cet argument sera un argument « pour » dans le débat\u{00a0}: " : 'This argument will be a “pro” argument in the debate: ' ) . $parentTitle . '.' &&
			$xpath->query( './/a[@href and @title]', $banner )->length === 1,
			'The localized future-tense parent banner uses native relation classes and a link: ' . $skinName );
		ensure( $xpath->query( '//*[@class="wk-addargument"]/div[contains(@class,"wk-addargument__parent-banner") and not(preceding-sibling::*)]' )->length === 1 &&
			$xpath->query( '//*[@class="wk-addargument__title-note" or @class="wk-addargument__context"]' )->length === 0,
			'The single banner appears before the form; no duplicate note or context: ' . $skinName );
		$back = $xpath->query( '//a[@class="wk-addargument__cancel"]' )->item( 0 );
		ensure( $back !== null && $back->textContent === ( $lang === 'fr' ? 'Retour' : 'Back' ) &&
			$back->getAttribute( 'href' ) === $xpath->query( './/a', $banner )->item( 0 )->getAttribute( 'href' ),
			'Back returns to the parent: ' . $skinName );
		ensure( $xpath->query( '//*[@id="wk-addargument-help" or @class="wk-addargument__help"]' )->length === 0,
			'Redundant help is absent from the result page: ' . $skinName );
		$idlePage = request( $entry + [ 'useskin' => $skinName ], $mobile, $editor );
		$idleXpath = document( $idlePage['body'] );
		ensure( $idlePage['status'] === 200 &&
			$idleXpath->query( '//*[@id="wk-addargument-form"][@data-state="idle"]' )->length === 1 &&
			$idleXpath->query( '//*[@id="wk-addargument-help" or @class="wk-addargument__help"]' )->length === 0 &&
			$idleXpath->query( '//input[@id="wk-addargument-query"][@required][not(@aria-describedby="wk-addargument-help")]' )->length === 1,
			'Initial form also omits redundant help without leaving an invalid accessible description: ' . $skinName );
		ensure( $xpath->query( '//*[@id="wk-addargument-results"]//*[@class="wk-addargument__status-title"]' )->length === 1 &&
			$xpath->query( '//*[@id="wk-addargument-results"]//*[@class="wk-addargument__status-detail"]' )->length === 0,
			'Server-side search status has no redundant second paragraph: ' . $skinName );
		$continue = $xpath->query( '//button[@id="wk-addargument-create"]//*[contains(@class,"oo-ui-labelElement-label")]' )->item( 0 );
		ensure( $continue !== null && $continue->textContent === ( $lang === 'fr' ? 'Continuer' : 'Continue' ),
			'The normal handoff button is labeled Continue: ' . $skinName );
		ensure( $xpath->query( '//button[@id="wk-addargument-create"]/parent::*[contains(@class,"oo-ui-flaggedElement-primary") and contains(@class,"oo-ui-flaggedElement-progressive")]' )->length === 1,
			'Continue has the native primary progressive OOUI flags: ' . $skinName );
		$expectedHeading = $lang === 'fr' ? 'Entrez le titre de votre argument' : 'Enter the title of your argument';
		ensure( str_contains( $xpath->query( '//h1' )->item( 0 )->textContent, $expectedHeading ),
			'Visible special-page heading is localized independently of its route: ' . $skinName );
		ensure( $xpath->query( '//input[@id="wk-addargument-query"][contains(@class,"oo-ui-inputWidget-input")]' )->length === 1 &&
			$xpath->query( '//button[@id="wk-addargument-create"][contains(@class,"oo-ui-buttonElement-button")]' )->length === 1 &&
			$xpath->query( '//*[@id="wk-addargument-results"]//*[contains(@class,"oo-ui-flaggedElement-primary")]/button[@name="child"]' )->length === 1,
			'Native OOUI field and button markup is present without JavaScript: ' . $skinName );
		ensure( $xpath->query( '//a[@class="wk-addargument__candidate-title"][@target="_blank"][@rel="noopener"][@aria-label]' )->length === 1,
			'Candidate consultation preserves the title entry in the original tab: ' . $skinName );
		$hasStyle = false;
		$hasOOUI = false;
		foreach ( $xpath->query( '//link[@rel="stylesheet"]' ) as $sheet ) {
			$href = urldecode( $sheet->getAttribute( 'href' ) );
			if ( str_contains( $href, 'ext.wikidebates.addArgument.styles' ) ||
				str_contains( $href, 'addArgument.styles' ) ) {
				$hasStyle = true;
			}
			if ( str_contains( $href, 'oojs-ui-core.styles' ) || str_contains( $href, 'oojs-ui-core.' ) ) {
				$hasOOUI = true;
			}
		}
		ensure( $hasStyle && $hasOOUI, 'The dedicated and native OOUI stylesheets load without JavaScript: ' . $skinName );
		$styleQuery = http_build_query( [
			'modules' => 'ext.wikidebates.addArgument.styles|oojs-ui-core.styles',
			'only' => 'styles', 'lang' => $lang, 'skin' => $skinName,
		] );
		$style = file_get_contents( 'http://127.0.0.1:8080/load.php?' . $styleQuery, false,
			stream_context_create( [ 'http' => [ 'timeout' => 15 ] ] ) );
		ensure( $style !== false && str_contains( $style, '.oo-ui-buttonElement-framed' ) &&
			str_contains( $style, '.oo-ui-textInputWidget' ) &&
			str_contains( $style, '.wk-addargument__guidance' ) &&
			str_contains( $style, '.wk-addargument__sr-only' ) &&
			str_contains( $style, '#firstHeading' ),
			'ResourceLoader serves native OOUI controls together with the local layout CSS: ' . $skinName );
		ensure( $xpath->query( '//template[@id="wk-addargument-candidate-button"]//button[@type="button"][not(@name)][not(@form)]' )->length === 1,
			'The inactive native widget template has no form or child identity: ' . $skinName );
		$buttons = $xpath->query( '//*[@id="wk-addargument-results"]//button[@name="child"]' );
		ensure( $buttons->length === 1 && $buttons->item( 0 )->getAttribute( 'value' ) === $selection,
			'The displayed candidate uses its actual revision identity: ' . $skinName );
		ensure( $xpath->query( '//*[@id="wk-addargument-form"]//button[not(@form)]' )->length === 1 &&
			$idleXpath->query( '//*[@id="wk-addargument-form"]//button[not(@form)]' )->length === 1,
			'Continue is the only submit action in the title form: ' . $skinName );
		foreach ( [ $xpath, $idleXpath ] as $doc ) {
			ensure( $doc->query( '//*[@class="wk-addargument__search-row"]//input[@id="wk-addargument-query"]' )->length === 1 &&
				$doc->query( '//*[@class="wk-addargument__search-row"]//button[@id="wk-addargument-create"]' )->length === 1 &&
				$doc->query( '//*[@class="wk-addargument__search-row"]/following-sibling::*[@id="wk-addargument-results"]' )->length === 1 &&
				$doc->query( '//*[@class="wk-addargument__actions"]/a[@class="wk-addargument__cancel"]' )->length === 1 &&
				$doc->query( '//*[@class="wk-addargument__actions"]//button' )->length === 0,
				'Continue follows the title field above results; Back is alone below them: ' . $skinName );
		}
		$fields = formFields( $xpath, 'wk-addargument-form' );
		ensure( ( $fields['intent'] ?? '' ) === 'create' &&
			!$xpath->query( '//button[@id="wk-addargument-create"]' )->item( 0 )->hasAttribute( 'disabled' ),
			'Without JS Continue stays usable when a blocked title is edited: ' . $skinName );
		$blocked = request( $fields + [ 'useskin' => $skinName ], $mobile, $editor );
		ensure( $blocked['status'] === 200 &&
			document( $blocked['body'] )->query( '//*[@id="wk-addargument-results"]//*[@data-state="exact"]' )->length === 1,
			'The same exact title cannot hand off even with a reviewed marker: ' . $skinName );
		$fields['q'] = 'Zygomorphic quetzal ' . $skinName . '.';
		$changed = redirectParams( request( $fields + [ 'useskin' => $skinName ], $mobile, $editor ) );
		ensure( ( $changed['target'] ?? '' ) === rtrim( $fields['q'], '.' ) &&
			( $changed['wktitleoriginal'] ?? '' ) === $fields['q'],
			'Native Continue corrects the title and carries the notice: ' . $skinName );
		$correctedForm = request( $changed + [ 'useskin' => $skinName ], $mobile, $editor );
		ensure( $correctedForm['status'] === 200 &&
			document( $correctedForm['body'] )->query( '//*[@id="wk-title-period-notice"][@role="status"]' )->length === 1,
			'The corrected creation form informs the contributor without blocking: ' . $skinName );
		$abbrevTitle = 'Unique quetzal examples, etc.';
		$abbrevForm = redirectParams( request( $entry + [ 'q' => $abbrevTitle, 'reviewed' => $abbrevTitle,
			'intent' => 'create', 'useskin' => $skinName ], $mobile, $editor ) );
		ensure( ( $abbrevForm['target'] ?? '' ) === $abbrevTitle && !isset( $abbrevForm['wktitleoriginal'] ),
			'Native creation keeps etc. and does not display a correction notice: ' . $skinName );
	}
	$post = formFields( $xpath, 'wk-addargument-attach' ) + [ 'child' => $selection ];
	$invalid = $post;
	$invalid['wpEditToken'] = 'invalid';
	request( $entry, false, $editor, $invalid );
	request( $entry, false, [], $post );
	ensure( revision( $parentTitle, $editor ) === $parent, 'Invalid token and anonymous POST make no edit' );
	$blocked = request( $entry + [ 'q' => $childTitle, 'intent' => 'create' ], false, $editor );
	ensure( $blocked['status'] === 200 && document( $blocked['body'] )->query( '//form[@id="pfForm"]' )->length === 0,
		'Direct creation of an existing title cannot open an edit form' );
	$attached = request( $entry, false, $editor, $post );
	$return = redirectParams( $attached );
	ensure( $attached['status'] === 303 && str_replace( '_', ' ', $return['title'] ?? '' ) === $parentTitle,
		'Existing argument attachment redirects to its parent' );
	$updated = revision( $parentTitle, $editor );
	ensure( $updated['revid'] !== $parent['revid'] && str_contains( $updated['text'], '|page=' . $childTitle ),
		'Attachment modifies the actual parent revision' );
	ensure( revision( $childTitle, $editor ) === $child, 'Existing child revision and text remain identical' );
	request( $entry, false, $editor, $post );
	ensure( revision( $parentTitle, $editor ) === $updated, 'Repeated HTTP submission does not add another revision' );

	// Follow the real handoff URL, post the actual form fields, preview, then save.
	$newTitle = 'WD HTTP brand new argument';
	$handoff = redirectParams( request( $entry + [ 'q' => $newTitle . '.', 'intent' => 'create' ], false, $editor ) );
	ensure( ( $handoff['target'] ?? '' ) === $newTitle && ( $handoff['wktitleoriginal'] ?? '' ) === $newTitle . '.',
		'Creation URL contains the normalized requested title' );
	$creationForm = request( $handoff, false, $editor );
	$values = formFields( document( $creationForm['body'] ), 'pfForm' );
	ensure( ( $values['wkaddargumentparent'] ?? '' ) === (string)$parent['pageid'] &&
		( $values['Argument'][$initField] ?? '' ) === $role . '@' . $parent['pageid'],
		'Actual PageForms HTML carries the hidden initialization' );
	$values['Argument'][$summary] = 'HTTP preview and save fixture';
	$preview = request( $handoff, false, $editor, $values + [ 'wpPreview' => '1' ] );
	ensure( $preview['status'] === 200 && revision( $newTitle, $editor ) === null &&
		revision( $parentTitle, $editor ) === $updated, 'Preview creates neither page nor parent revision' );
	$previewDom = document( $preview['body'] );
	ensure( $previewDom->query( '//*[@id="wikiPreview"]' )->length === 1, 'Actual PageForms preview is rendered' );
	$reviewed = formFields( $previewDom, 'pfForm' );
	ensure( ( $reviewed['wkaddargumentparent'] ?? '' ) === (string)$parent['pageid'] &&
		( $reviewed['Argument'][$summary] ?? '' ) === 'HTTP preview and save fixture',
		'Preview preserves the workflow and contributor input' );
	$saved = request( $handoff, false, $editor, $reviewed + [ 'wpSave' => '1' ] );
	$created = revision( $newTitle, $editor );
	ensure( $created !== null && str_contains( $created['text'], 'HTTP preview and save fixture' ) &&
		str_contains( $created['text'], $initField . '=' . $role . '@' . $parent['pageid'] ),
		'Real PageForms POST saves the argument with its initialization; HTTP ' . $saved['status'] );
	$linked = revision( $parentTitle, $editor );
	ensure( str_contains( $linked['text'], '|page=' . $newTitle ) &&
		str_contains( $linked['text'], '|page=' . $childTitle ), 'Creation adds its link without losing the previous one' );

	// Two independent authenticated sessions interleave creation and stale submission.
	$raceTitle = 'WD HTTP concurrent creation';
	$raceUrl = redirectParams( request( $entry + [ 'q' => $raceTitle, 'intent' => 'create' ], false, $editor ) );
	$raceValues = formFields( document( request( $raceUrl, false, $editor )['body'] ), 'pfForm' );
	$raceValues['Argument'][$summary] = 'Stale contributor input';
	$token = jsonRequest( [ 'action' => 'query', 'meta' => 'tokens' ], $other )['query']['tokens']['csrftoken'];
	$otherSave = jsonRequest( [], $other, [
		'action' => 'edit', 'title' => $raceTitle, 'text' => '{{Argument|' . $summary . '=Other contributor content}}',
		'createonly' => '1', 'token' => $token,
	] );
	ensure( $otherSave['edit']['result'] === 'Success', 'Second independent HTTP session creates the title' );
	$raceRev = revision( $raceTitle, $other );
	$raceResult = request( $raceUrl, false, $editor, $raceValues + [ 'wpSave' => '1' ] );
	ensure( $raceResult['status'] === 200 && revision( $raceTitle, $other ) === $raceRev &&
		revision( $parentTitle, $editor ) === $linked, 'Stale creation cannot overwrite the other contributor or link it' );
	ensure( document( $raceResult['body'] )->query( '//form[@id="pfForm"]' )->length === 0,
		'Stale marked submission is not silently converted to ordinary editing' );

	// Real native rename, proposal, second confirmation and ordinary API edits.
	$oldName = 'WD HTTP rename old argument';
	$newName = 'WD HTTP rename corrected argument';
	$labelField = $lang === 'fr' ? 'titre-affiché' : 'displayed-title';
	$nameField = $lang === 'fr' ? 'nom' : 'name';
	$parentNames = [
		'WD HTTP rename debate parent', 'WD HTTP rename alias parent', 'WD HTTP rename deselected parent',
		'WD HTTP rename stale parent', 'WD HTTP rename con parent', 'WD HTTP rename objection parent',
		'WD HTTP rename mixed parent', 'WD HTTP rename custom parent', 'WD HTTP rename malformed parent',
		'WD HTTP rename ordinary backlink', 'WD HTTP rename retarget parent',
	];
	$before = [];
	foreach ( $parentNames as $name ) {
		$before[$name] = revision( $name, $editor );
	}
	$oldArgument = revision( $oldName, $editor );
	$moved = moveArgument( $oldName, $newName, $editor );
	$newArgument = revision( $newName, $editor );
	ensure( $newArgument['pageid'] === $oldArgument['pageid'] &&
		$newArgument['text'] === $oldArgument['text'], 'Move retains the original argument identity and text' );
	foreach ( $before as $name => $record ) {
		ensure( revision( $name, $editor ) === $record, 'Move alone never edits a parent: ' . $name );
	}
	$dom = document( $moved['body'] );
	ensure( $dom->query( '//*[@id="wk-rename-heading"]' )->length === 1, 'Proposal on native success screen' );
	$formNode = $dom->query( '//form[@id="wk-rename-form"]' )->item( 0 );
	$heading = $lang === 'fr' ? 'Renommer le titre affiché dans les pages parentes' : 'Rename the displayed title in parent pages';
	$intro = $lang === 'fr' ? 'Vous pouvez renommer du même coup le titre affiché dans les pages suivantes :' :
		'You can also rename the displayed title in the following pages:';
	ensure( $formNode && str_contains( $formNode->textContent, $heading ) &&
		str_contains( $formNode->textContent, $intro ), 'Compact proposal uses the requested heading and plural introduction' );
	ensure( !str_contains( $formNode->textContent, $oldName ) &&
		!str_contains( $formNode->textContent, $newName ) &&
		$dom->query( './/*[contains(@class,"wk-rename-comparison") or contains(@class,"wk-rename-preserve") or contains(@class,"wk-rename-parent-label")]', $formNode )->length === 0,
		'No duplicate old/new titles or redundant explanatory labels in the form' );
	// Native PHP OOUI components, not imitations of their controls.
	$nativeStyle = false;
	foreach ( $dom->query( '//link[@rel="stylesheet"]' ) as $sheet ) {
		if ( str_contains( urldecode( $sheet->getAttribute( 'href' ) ), 'mediawiki.special' ) ) {
			$nativeStyle = true;
			break;
		}
	}
	ensure( $nativeStyle, 'Success screen loads native special-page styles including MovePage frame width' );
	ensure( $dom->query( '//*[contains(@class,"movepage-wrapper") and contains(@class,"oo-ui-panelLayout-framed")]' .
		'//form[@id="wk-rename-form" and contains(@class,"oo-ui-formLayout")]' .
		'//fieldset[@id="wk-rename-heading" and contains(@class,"oo-ui-fieldsetLayout")]/legend' )->length === 1,
		'Proposal uses the same native OOUI panel, form and legend as MovePage' );
	ensure( $dom->query( '//*[@id="wk-rename-submit" and contains(@class,"oo-ui-flaggedElement-primary")' .
		' and contains(@class,"oo-ui-flaggedElement-progressive")]/button[@type="submit"]' )->length === 1,
		'Confirmation uses a native primary progressive submit button' );
	ensure( trim( $dom->query( '//*[@id="wk-rename-submit"]//span[contains(@class,"oo-ui-labelElement-label")]' )
		->item( 0 )->textContent ) === ( $lang === 'fr' ? 'Mettre à jour les titres affichés' : 'Update displayed titles' ),
		'Plural confirmation label has no number' );
	ensure( trim( $dom->query( '//*[@id="wk-rename-skip"]//span[contains(@class,"oo-ui-labelElement-label")]' )
		->item( 0 )->textContent ) === ( $lang === 'fr' ? 'Les conserver tels quels' : 'Keep them as they are' ),
		'Plural refusal preserves all offered displayed titles' );
	ensure( $dom->query( '//form[@id="wk-rename-form"]//*[contains(@class,"oo-ui-checkboxInputWidget")]' .
		'/input[@name="parents[]" and @checked]' )->length === 8,
		'All offered parents use native selected checkboxes' );
	$values = formFields( $dom, 'wk-rename-form' );
	$ids = array_map( 'intval', $values['parents'] ?? [] );
	sort( $ids );
	$expectedIds = array_merge( array_column( array_slice( $before, 0, 7 ), 'pageid' ),
		[ $before['WD HTTP rename retarget parent']['pageid'] ] );
	sort( $expectedIds );
	ensure( $ids === $expectedIds, 'Only eligible explicit relations are offered; all are checked by default' );
	$action = $dom->query( '//form[@id="wk-rename-form"]' )->item( 0 )->getAttribute( 'action' );
	parse_str( (string)parse_url( $action, PHP_URL_QUERY ), $postQuery );
	$bad = $values;
	$bad['wpEditToken'] = 'invalid';
	request( $postQuery, false, $editor, $bad );
	request( $postQuery, false, [], $values );
	request( $postQuery, false, $other, $values );
	$forged = $values;
	$forged['parents'][] = (string)$before['WD HTTP rename malformed parent']['pageid'];
	request( $postQuery, false, $editor, $forged );
	foreach ( $before as $name => $record ) {
		ensure( revision( $name, $editor ) === $record, 'Invalid or forged proposal makes no edit: ' . $name );
	}
	$staleName = 'WD HTTP rename stale parent';
	$staleText = $before[$staleName]['text'] . "\n<!-- A concurrent change -->";
	$otherEdit = jsonRequest( [], $other, [
		'action' => 'edit', 'title' => $staleName, 'text' => $staleText, 'token' => $token,
	] );
	ensure( $otherEdit['edit']['result'] === 'Success', 'Independent contributor changes one offered parent' );
	$stale = revision( $staleName, $other );
	$otherToken = jsonRequest( [ 'action' => 'query', 'meta' => 'tokens' ], $other )['query']['tokens']['csrftoken'];
	$aliasRecord = revision( 'WD HTTP rename retarget alias', $other );
	$retarget = jsonRequest( [], $other, [
		'action' => 'edit', 'title' => 'WD HTTP rename retarget alias',
		'text' => '#REDIRECT [[WD HTTP rename unrelated argument]]',
		'baserevid' => $aliasRecord['revid'], 'token' => $otherToken,
	] );
	ensure( $retarget['edit']['result'] === 'Success', 'Independent contributor changes a reviewed redirect target' );
	$deselectedId = $before['WD HTTP rename deselected parent']['pageid'];
	$values['parents'] = array_values( array_filter( $values['parents'],
		static fn ( $id ) => (int)$id !== $deselectedId ) );
	$applied = request( $postQuery, false, $editor, $values );
	ensure( $applied['status'] === 200, 'Partially refused proposal retains its report: HTTP ' . $applied['status'] );
	ensure( document( $applied['body'] )->query( '//p[contains(@class,"warningbox")]' )->length > 0,
		'An edit conflict is explicitly reported instead of hidden by the success redirect' );
	$after = [];
	foreach ( $before as $name => $record ) {
		$after[$name] = revision( $name, $editor );
	}
	$debateName = 'WD HTTP rename debate parent';
	$aliasName = 'WD HTTP rename alias parent';
	$exactBlock = "|page=$oldName\n|$labelField=$oldName\n";
	$correctedBlock = "|page=$newName\n|$labelField=$newName\n";
	ensure( $after[$debateName]['text'] === str_replace( "|page=$oldName\n|$labelField=A contextual label\n",
			"|page=$newName\n|$labelField=A contextual label\n",
			str_replace( $exactBlock, $correctedBlock, $before[$debateName]['text'] ) ) &&
		$after[$debateName]['revid'] !== $before[$debateName]['revid'],
		'All direct targets updated, while customized labels, unrelated and missing-page blocks stay byte-identical: ' .
		json_encode( [ 'before' => $before[$debateName], 'after' => $after[$debateName],
			'report' => substr( strip_tags( $applied['body'] ), 0, 8000 ) ], JSON_UNESCAPED_UNICODE ) );
	ensure( $after[$aliasName]['text'] === str_replace( "|page=WD HTTP rename alias\n|$labelField=$oldName\n", $correctedBlock, $before[$aliasName]['text'] ) &&
		$after[$aliasName]['revid'] !== $before[$aliasName]['revid'],
		'Explicit alias is resolved and replaced by the canonical target in the same revision' );
	$summary = $lang === 'fr' ? "Renommage d’un titre affiché : « {$newName} »" : "Renaming a displayed title: “{$newName}”";
	$expectedSections = [
		$debateName => $lang === 'fr' ? 'Arguments « pour »' : 'Pros',
		$aliasName => 'Justifications',
		'WD HTTP rename con parent' => $lang === 'fr' ? 'Arguments « contre »' : 'Cons',
		'WD HTTP rename objection parent' => 'Objections',
		'WD HTTP rename mixed parent' => null,
	];
	foreach ( $expectedSections as $name => $section ) {
		$expectedSummary = $section === null ? $summary : '/* ' . $section . ' */ ' . $summary;
		ensure( $after[$name]['comment'] === $expectedSummary, 'Stored revision uses exact localized edit summary: ' . $name .
			' expected=' . json_encode( $expectedSummary, JSON_UNESCAPED_UNICODE ) .
			' actual=' . json_encode( $after[$name]['comment'], JSON_UNESCAPED_UNICODE ) );
		ensure( $after[$name]['revid'] !== $before[$name]['revid'], 'The expected parent was edited: ' . $name );
		if ( $name !== $aliasName && $name !== $debateName ) {
			ensure( $after[$name]['text'] === str_replace( $exactBlock, $correctedBlock, $before[$name]['text'] ),
				'Role tracking changes only the intended title fields: ' . $name );
		}
	}
	ensure( $after[$staleName] === $stale, 'Concurrent parent edit is never overwritten or merged' );
	ensure( $after['WD HTTP rename retarget parent'] === $before['WD HTTP rename retarget parent'],
		'An independently retargeted alias prevents a reviewed rewrite' );
	foreach ( array_slice( $parentNames, 2 ) as $name ) {
		if ( $name !== $staleName && !array_key_exists( $name, $expectedSections ) ) {
			ensure( $after[$name] === $before[$name], 'Unselected or ineligible parent is unchanged until maintenance: ' . $name );
		}
	}
	request( $postQuery, false, $editor, $values );
	foreach ( $after as $name => $record ) {
		ensure( revision( $name, $editor ) === $record, 'Consumed proposal cannot be replayed: ' . $name );
	}
	ensure( revision( $newName, $editor ) === $newArgument, 'Follow-up never edits the renamed argument' );
	$mobileOld = 'WD HTTP rename mobile argument';
	$mobileNew = 'WD HTTP rename mobile corrected';
	$mobileBefore = revision( 'WD HTTP rename mobile parent', $editor );
	$mobileMoved = moveArgument( $mobileOld, $mobileNew, $editor, true );
	$mobileDom = document( $mobileMoved['body'] );
	ensure( str_contains( skin( $mobileMoved ), 'skin-minerva' ) &&
		$mobileDom->query( '//form[@id="wk-rename-form"]' )->length === 1,
		'Native success proposal is also present in Minerva' );
	$mobileValues = formFields( $mobileDom, 'wk-rename-form' );
	unset( $mobileValues['parents'] );
	$mobileAction = $mobileDom->query( '//form[@id="wk-rename-form"]' )->item( 0 )->getAttribute( 'action' );
	parse_str( (string)parse_url( $mobileAction, PHP_URL_QUERY ), $mobileQuery );
	$mobileApplied = request( $mobileQuery, true, $editor, $mobileValues );
	ensure( $mobileApplied['status'] === 303 &&
		str_replace( '_', ' ', redirectParams( $mobileApplied )['title'] ?? '' ) === $mobileNew,
		'Empty selection returns directly to the argument' );
	ensure( revision( 'WD HTTP rename mobile parent', $editor ) === $mobileBefore,
		'Empty selection leaves the parent for maintenance' );
	ensure( trim( $mobileDom->query( '//*[@id="wk-rename-submit"]//span[contains(@class,"oo-ui-labelElement-label")]' )
		->item( 0 )->textContent ) === ( $lang === 'fr' ? 'Mettre à jour le titre affiché' : 'Update displayed title' ),
		'Singular confirmation label has no number' );
	ensure( trim( $mobileDom->query( '//*[@id="wk-rename-skip"]//span[contains(@class,"oo-ui-labelElement-label")]' )
		->item( 0 )->textContent ) === ( $lang === 'fr' ? 'Le conserver tel quel' : 'Keep it as is' ),
		'Singular refusal preserves the offered displayed title' );
	$successOld = 'WD HTTP rename success argument';
	$successNew = 'WD HTTP rename success corrected';
	$successParent = 'WD HTTP rename success parent';
	$successBefore = revision( $successParent, $editor );
	$successMoved = moveArgument( $successOld, $successNew, $editor );
	$ownBefore = revision( $successNew, $editor );
	$successDom = document( $successMoved['body'] );
	ensure( $successDom->query( '//*[@id="wk-rename-toggle"]' )->length === 0,
		'One eligible parent needs no select-all control' );
	$singleIntro = $lang === 'fr' ? 'Vous pouvez renommer du même coup le titre affiché dans la page suivante :' :
		'You can also rename the displayed title in the following page:';
	ensure( str_contains( $successDom->query( '//form[@id="wk-rename-form"]' )->item( 0 )->textContent, $singleIntro ),
		'Compact singular introduction uses locale-correct colon spacing' );
	$successValues = formFields( $successDom, 'wk-rename-form' );
	ensure( !isset( $successValues['argument'] ), 'The moved argument is not offered for editing' );
	$successAction = $successDom->query( '//form[@id="wk-rename-form"]' )->item( 0 )->getAttribute( 'action' );
	parse_str( (string)parse_url( $successAction, PHP_URL_QUERY ), $successQuery );
	$forged = $successValues + [ 'argument' => '1' ];
	request( $successQuery, false, $editor, $forged );
	ensure( revision( $successNew, $editor ) === $ownBefore &&
		revision( $successParent, $editor ) === $successBefore, 'Obsolete own-name selection makes no edit' );
	$forged = $successValues;
	$forged['parents'][] = (string)$ownBefore['pageid'];
	request( $successQuery, false, $editor, $forged );
	ensure( revision( $successNew, $editor ) === $ownBefore &&
		revision( $successParent, $editor ) === $successBefore, 'Forged moved-page ID makes no edit' );
	$success = request( $successQuery, false, $editor, $successValues );
	ensure( $success['status'] === 303 &&
		str_replace( '_', ' ', redirectParams( $success )['title'] ?? '' ) === $successNew,
		'Fully successful confirmation returns directly to the renamed argument' );
	ensure( count( array_filter( file( $root . '/rename-attempts.log', FILE_IGNORE_NEW_LINES ),
		static fn ( string $name ): bool => $name === $successParent ) ) === 2,
		'One injected snapshot error retries once and still redirects normally' );
	$successAfter = revision( $successParent, $editor );
	ensure( $successAfter['text'] === str_replace(
		"|page=$successOld\n|$labelField=$successOld\n", "|page=$successNew\n|$labelField=$successNew\n", $successBefore['text'] ) &&
		$successAfter['revid'] !== $successBefore['revid'],
		'Target and displayed title change, but the explicit name remains untouched' );
	ensure( revision( $successNew, $editor ) === $ownBefore,
		'No additional revision of the renamed argument, even with an exact name field' );
	foreach ( [ 'only', 'custom' ] as $case ) {
		$ownOld = 'WD HTTP rename own ' . $case;
		$ownNew = $ownOld . ' corrected';
		$beforeMove = revision( $ownOld, $editor );
		$ownMove = moveArgument( $ownOld, $ownNew, $editor );
		$afterMove = revision( $ownNew, $editor );
		ensure( $afterMove['pageid'] === $beforeMove['pageid'] &&
			$afterMove['text'] === $beforeMove['text'] &&
			document( $ownMove['body'] )->query( '//form[@id="wk-rename-form"]' )->length === 0,
			'An own name alone never causes a follow-up proposal or content edit' );
	}
	// Reproduce an unexpected write-path exception with an open transaction.
	// Native deferred rollback must log the original error and the response
	// must report refusal, rather than trying to commit a broken transaction.
	$faultParent = 'WD HTTP rename fault parent';
	$faultBefore = revision( $faultParent, $editor );
	$faultMove = moveArgument( 'WD HTTP rename fault argument', 'WD HTTP rename fault corrected', $editor );
	$faultDom = document( $faultMove['body'] );
	$faultValues = formFields( $faultDom, 'wk-rename-form' );
	$faultAction = $faultDom->query( '//form[@id="wk-rename-form"]' )->item( 0 )->getAttribute( 'action' );
	parse_str( (string)parse_url( $faultAction, PHP_URL_QUERY ), $faultQuery );
	$fault = request( $faultQuery, false, $editor, $faultValues );
	ensure( $fault['status'] === 200 &&
		document( $fault['body'] )->query( '//p[contains(@class,"warningbox")]' )->length > 0 &&
		str_contains( file_get_contents( $root . '/exceptions.log' ), 'WD_ORIGINAL_RENAME_TRANSACTION_FAILURE' ) &&
		!str_contains( $fault['body'], 'Explicit transaction still active' ),
		'Open transaction exception reaches MediaWiki rollback, logs the original cause and reports refusal' );
	ensure( revision( $faultParent, $editor ) === $faultBefore, 'Failed confirmation does not change the parent' );

	// Simulate the exact production 1020 at the write boundary. A
	// persistent failure cannot roll back earlier committed parents or
	// prevent independent later parents from being updated.
	$retryOld = 'WD HTTP rename retry argument';
	$retryNew = 'WD HTTP rename retry corrected';
	$retryBefore = [];
	foreach ( [ 'a before', 'b transient', 'c persistent', 'd after' ] as $suffix ) {
		$name = 'WD HTTP rename retry ' . $suffix;
		$retryBefore[$name] = revision( $name, $editor );
	}
	$retryMove = moveArgument( $retryOld, $retryNew, $editor );
	$retryOwn = revision( $retryNew, $editor );
	$retryDom = document( $retryMove['body'] );
	$retryValues = formFields( $retryDom, 'wk-rename-form' );
	ensure( count( $retryValues['parents'] ) === 4, 'Four independent parent edits offered' );
	$retryAction = $retryDom->query( '//form[@id="wk-rename-form"]' )->item( 0 )->getAttribute( 'action' );
	parse_str( (string)parse_url( $retryAction, PHP_URL_QUERY ), $retryQuery );
	$retry = request( $retryQuery, false, $editor, $retryValues );
	$retryResult = document( $retry['body'] );
	$countText = $lang === 'fr' ? '3 pages mises à jour.' : '3 pages updated.';
	ensure( $retry['status'] === 200 && str_contains( $retry['body'], $countText ) &&
		$retryResult->query( '//p[contains(@class,"warningbox")]' )->length > 0,
		'Only committed parent revisions count as success, persistent conflict explicitly reported' );
	$attempts = array_count_values( file( $root . '/rename-attempts.log', FILE_IGNORE_NEW_LINES ) );
	ensure( $attempts['WD HTTP rename retry b transient'] === 2 &&
		$attempts['WD HTTP rename retry c persistent'] === 2, 'Transient and persistent errors each receive exactly one retry' );
	foreach ( $retryBefore as $name => $record ) {
		$after = revision( $name, $editor );
		if ( str_ends_with( $name, 'c persistent' ) ) {
			ensure( $after === $record, 'Repeated snapshot conflict leaves parent untouched' );
		} else {
			ensure( $after['text'] === str_replace( "|page=$retryOld\n|$labelField=$retryOld\n", "|page=$retryNew\n|$labelField=$retryNew\n", $record['text'] ) &&
				$after['revid'] !== $record['revid'], 'Independent parent committed: ' . $name );
			$history = jsonRequest( [
				'action' => 'query', 'prop' => 'revisions', 'titles' => $name, 'rvprop' => 'ids', 'rvlimit' => 2,
			], $editor )['query']['pages'][0]['revisions'];
			ensure( array_column( $history, 'revid' ) === [ $after['revid'], $record['revid'] ],
				'Exactly one new revision for successfully updated parent: ' . $name );
		}
	}
	ensure( revision( $retryNew, $editor ) === $retryOwn, 'Snapshot conflict recovery never edits the renamed argument' );
	request( $retryQuery, false, $editor, $retryValues );
	ensure( array_count_values( file( $root . '/rename-attempts.log', FILE_IGNORE_NEW_LINES ) ) === $attempts,
		'Consumed proposal cannot repeat failed or successful edits' );

	$noParents = moveArgument( 'WD HTTP rename without parents', 'WD HTTP renamed without parents', $editor );
	ensure( document( $noParents['body'] )->query( '//form[@id="wk-rename-form"]' )->length === 0,
		'No proposal when no eligible parent exists' );

	// Explicit native MovePage targets only; preserve IDs and ordinary pages.
	$editorialEditor = loginEditor( 'ArgumentHttpEditorialEditor' );
	$moveSource = 'WD editorial rename source';
	$moveTarget = 'WD editorial renamed argument';
	$before = revision( $moveSource, $editorialEditor );
	moveArgument( $moveSource, $moveTarget . '.', $editorialEditor );
	ensure( revision( $moveTarget, $editorialEditor )['pageid'] === $before['pageid'] &&
		revision( $moveTarget . '.', $editorialEditor ) === null, 'Native argument rename corrects the destination on the server' );
	$debateSource = 'WD editorial debate move source';
	$debateTarget = 'WD editorial renamed debate';
	$before = revision( $debateSource, $editorialEditor );
	moveArgument( $debateSource, $debateTarget . '.', $editorialEditor, true );
	ensure( revision( $debateTarget, $editorialEditor )['pageid'] === $before['pageid'] &&
		revision( $debateTarget . '.', $editorialEditor ) === null, 'Native debate rename also corrects the destination' );
	moveArgument( $debateTarget, 'WD editorial abbreviations, etc.', $editorialEditor, true );
	ensure( revision( 'WD editorial abbreviations, etc.', $editorialEditor )['pageid'] === $before['pageid'] &&
		revision( 'WD editorial abbreviations, etc', $editorialEditor ) === null, 'A legitimate abbreviation survives MovePage' );
	$ordinary = revision( 'WD ordinary rename source', $editorialEditor );
	moveArgument( 'WD ordinary rename source', 'WD ordinary moved page.', $editorialEditor );
	ensure( revision( 'WD ordinary moved page.', $editorialEditor )['pageid'] === $ordinary['pageid'],
		'Unrelated main-namespace pages are not normalized by the editorial move policy' );

	// Explicit new debate FormEdit target, actual form fields and a real save.
	// Use the English canonical alias via MediaWiki, as PageForms may
	// localize its special-page name differently across installations.
	$formEntry = [ 'title' => 'Special:FormEdit', 'form' => 'WD editorial debate form' ];
	$newDebate = 'Zygomorphic editorial debate';
	$initial = request( $formEntry + [ 'target' => $newDebate . '.' ], false, $editorialEditor );
	if ( in_array( $initial['status'], [ 302, 303 ], true ) ) {
		$destination = redirectParams( $initial );
		if ( !isset( $destination['wktitleoriginal'] ) ) {
			$initial = request( $destination, false, $editorialEditor );
		}
	}
	$debateHandoff = redirectParams( $initial );
	ensure( ( $debateHandoff['target'] ?? '' ) === $newDebate &&
		( $debateHandoff['wktitleoriginal'] ?? '' ) === $newDebate . '.', 'Explicit new debate target is corrected before opening FormEdit' );
	$debateForm = request( $debateHandoff, false, $editorialEditor );
	$debateDoc = document( $debateForm['body'] );
	ensure( $debateForm['status'] === 200 && $debateDoc->query( '//*[@id="wk-title-period-notice"]' )->length === 1,
		'New debate shows the same non-blocking correction notice' );
	$debateValues = formFields( $debateDoc, 'pfForm' );
	$debateTemplate = $lang === 'fr' ? 'Débat' : 'Debate';
	$debateField = $lang === 'fr' ? 'sujet' : 'topic';
	$debateValues[$debateTemplate][$debateField] = 'Editorial subject';
	$debateSave = request( $debateHandoff, false, $editorialEditor, $debateValues + [ 'wpSave' => '1' ] );
	ensure( in_array( $debateSave['status'], [ 200, 302, 303 ], true ) &&
		revision( $newDebate, $editorialEditor ) !== null && revision( $newDebate . '.', $editorialEditor ) === null,
		'The actual debate form creates only the corrected page' );
	$existing = revision( 'WD editorial existing debate.', $editorialEditor );
	$existingForm = request( $formEntry + [ 'target' => 'WD editorial existing debate.' ], false, $editorialEditor );
	if ( in_array( $existingForm['status'], [ 302, 303 ], true ) ) {
		$existingForm = request( redirectParams( $existingForm ), false, $editorialEditor );
	}
	ensure( $existingForm['status'] === 200 &&
		document( $existingForm['body'] )->query( '//form[@id="pfForm"]' )->length === 1 &&
		revision( 'WD editorial existing debate.', $editorialEditor ) === $existing,
		'Ordinary edits of an existing dotted title keep the original identity' );
	$before = revision( $newDebate, $editorialEditor );
	$collision = request( $debateHandoff, false, $editorialEditor );
	ensure( $collision['status'] === 200 && document( $collision['body'] )->query( '//form[@id="pfForm"]' )->length === 0 &&
		revision( $newDebate, $editorialEditor ) === $before, 'A stale corrected creation cannot become an edit of an existing debate' );

	echo 'OK: ' . count( $GLOBALS['checks'] ) . ' genuine HTTP assertions (' . $lang . ")\n";
} catch ( Throwable $error ) {
	foreach ( [ $log, $root . '/exceptions.log' ] as $diagnostic ) {
		if ( is_file( $diagnostic ) ) {
			fwrite( STDERR, basename( $diagnostic ) . ":\n" . substr( file_get_contents( $diagnostic ), -20000 ) . "\n" );
		}
	}
	throw $error;
} finally {
	if ( is_resource( $server ) ) {
		proc_terminate( $server );
		proc_close( $server );
	}
	if ( @file_get_contents( $root . '/.disposable' ) === 'argument-http' ) {
		$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root,
			FilesystemIterator::SKIP_DOTS ), RecursiveIteratorIterator::CHILD_FIRST );
		foreach ( $iterator as $path ) {
			$path->isDir() && !$path->isLink() ? rmdir( $path->getPathname() ) : unlink( $path->getPathname() );
		}
		rmdir( $root );
	}
}
