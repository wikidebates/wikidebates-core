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
		'rvprop' => 'ids|content', 'rvslots' => 'main',
	], $headers );
	$page = $data['query']['pages'][0];
	if ( isset( $page['missing'] ) ) {
		return null;
	}
	$rev = $page['revisions'][0];
	return [ 'pageid' => $page['pageid'], 'revid' => $rev['revid'], 'text' => $rev['slots']['main']['content'] ];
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

	$editor = loginEditor( 'ArgumentHttpEditor' );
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

	foreach ( [ [ 'vector-2022', false ], [ 'minerva', true ] ] as [ $skinName, $mobile ] ) {
		$page = request( $entry + [ 'q' => $childTitle, 'useskin' => $skinName ], $mobile, $editor );
		ensure( $page['status'] === 200 && str_contains( skin( $page ), 'skin-' . ( $mobile ? 'minerva' : 'vector' ) ),
			'Actual HTTP special page renders in ' . $skinName );
		// Treat each skin's form as a real browser would, preserving the actual
		// session-bound token and posting to the localized action.
		$xpath = document( $page['body'] );
		ensure( $xpath->query( '//*[@id="wk-addargument-form"][@data-state="exact"]' )->length === 1,
			'Server-side form exposes the exact visual state: ' . $skinName );
		ensure( $xpath->query( '//*[@id="wk-addargument-results"]//*[@data-state="exact"]' )->length === 1,
			'Server-side exact status is visible without JavaScript: ' . $skinName );
		ensure( $xpath->query( '//label[@for="wk-addargument-query"]' )->length === 1 &&
			$xpath->query( '//input[@id="wk-addargument-query"][@aria-describedby="wk-addargument-help"]' )->length === 1,
			'Search field retains its accessible label and help: ' . $skinName );
		$hasStyle = false;
		foreach ( $xpath->query( '//link[@rel="stylesheet"]' ) as $sheet ) {
			$href = urldecode( $sheet->getAttribute( 'href' ) );
			if ( str_contains( $href, 'ext.wikidebates.addArgument.styles' ) ||
				str_contains( $href, 'addArgument.styles' ) ) {
				$hasStyle = true;
				break;
			}
		}
		ensure( $hasStyle, 'The dedicated stylesheet is loaded even without JavaScript: ' . $skinName );
		$buttons = $xpath->query( '//button[@name="child"]' );
		ensure( $buttons->length === 1 && $buttons->item( 0 )->getAttribute( 'value' ) === $selection,
			'The displayed candidate uses its actual revision identity: ' . $skinName );
		ensure( $xpath->query( '//button[@id="wk-addargument-create"]' )->item( 0 )->hasAttribute( 'disabled' ),
			'Creation is disabled for an exact match: ' . $skinName );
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
	$handoff = redirectParams( request( $entry + [ 'q' => $newTitle, 'intent' => 'create' ], false, $editor ) );
	ensure( ( $handoff['target'] ?? '' ) === $newTitle, 'Creation URL contains the exact requested title' );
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
