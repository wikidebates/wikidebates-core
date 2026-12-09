<?php

use MediaWiki\Extension\Wikidebates\Reading\VectorCacheEligibility;

/** Loopback-only real HTTP tests against the same disposable MariaDB fixture. */
final class WDGraphHttpLab {
	private string $state;
	private string $origin;
	private string $language;
	private $process;
	private array $measurements = [];
	private array $readingMeasurements = [];

	public function __construct( string $temporary, string $install, string $socket, string $database,
		string $language, array $review, string $deniedTitle ) {
		if ( getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
			!preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $database ) ||
			!is_file( $install . '/extensions/MinervaFileCache/extension.json' ) ||
			!is_file( $install . '/skins/MinervaNeue/skin.json' ) ||
			!is_file( $install . '/extensions/MobileFrontend/extension.json' ) ) {
			throw new RuntimeException( 'HTTP lab requires exact farm and disposable database' );
		}
		$this->state = $temporary . '/graph-http';
		mkdir( $this->state, 0700 );
		foreach ( [ 'docroot', 'cache', 'html', 'legacy', 'reading' ] as $dir ) {
			mkdir( $this->state . '/' . $dir, 0700 );
		}
		$probe = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $error );
		if ( !$probe ) { throw new RuntimeException( 'Cannot reserve loopback test port' ); }
		$address = stream_socket_get_name( $probe, false );
		fclose( $probe );
		$this->origin = 'http://' . $address;
		$this->language = $language;
		$config = \MediaWiki\MediaWikiServices::getInstance()->getMainConfig();
		file_put_contents( $this->state . '/config.json', json_encode( [
			'install' => realpath( $install ), 'socket' => $socket, 'database' => $database,
			'language' => $language, 'review' => $review, 'denied' => $deniedTitle,
			// Project namespace names are derived from these settings. A
			// different site name silently addresses a nonexistent main page.
			'sitename' => $config->get( 'Sitename' ),
			'meta_namespace' => $config->get( 'MetaNamespace' ),
			'meta_namespace_talk' => $config->get( 'MetaNamespaceTalk' ),
			'origin' => $this->origin,
		], JSON_THROW_ON_ERROR ) );
		$this->process = proc_open( [ PHP_BINARY, '-d', 'output_buffering=0', '-d', 'zlib.output_compression=0',
			'-S', $address, '-t', $this->state . '/docroot', __DIR__ . '/argumentGraphHttpRouter.php' ],
			[ [ 'pipe', 'r' ], [ 'file', $this->state . '/server.log', 'a' ],
				[ 'file', $this->state . '/server.log', 'a' ] ], $pipes, null,
			array_merge( getenv(), [ 'WD_GRAPH_HTTP_STATE' => $this->state ] ) );
		if ( !is_resource( $this->process ) ) { throw new RuntimeException( 'Cannot start HTTP lab' ); }
		fclose( $pipes[0] );
		for ( $i = 0; $i < 100; $i++ ) {
			if ( !proc_get_status( $this->process )['running'] ) { break; }
			$ready = @file_get_contents( $this->origin . '/ready', false, stream_context_create( [
				'http' => [ 'timeout' => 0.3, 'follow_location' => 0, 'ignore_errors' => true ],
			] ) );
			if ( $ready === 'WD_GRAPH_HTTP_READY' ) { return; }
			usleep( 50000 );
		}
		$this->close();
		throw new RuntimeException( 'Loopback fixture did not start' );
	}

	public function setFlag( string $flag, bool $enabled ): void {
		if ( !in_array( $flag, [ 'deny-parent', 'disable-html', 'rotate-domain', 'veto-output', 'veto-eligibility', 'veto-messages', 'allow-reading-cookies', 'vary-reading-cookie', 'vary-chronology-cookie', 'chronology-cold', 'chronology-extra-cookie', 'chronology-fake-cookie', 'chronology-body-marker', 'chronology-external-cluster', 'variant-profile' ], true ) ) {
			throw new InvalidArgumentException( 'Unknown HTTP fixture flag' );
		}
		$path = $this->state . '/' . $flag;
		if ( $enabled ) { touch( $path ); }
		elseif ( is_file( $path ) ) { unlink( $path ); }
	}

	private function renderCount(): int {
		$path = $this->state . '/renders.log';
		return is_file( $path ) ? count( file( $path ) ) : 0;
	}

	private function request( string $title, string $skin, array $extra = [], array $query = [],
		?string $userAgent = null, ?string $acceptLanguage = null ): array {
		$ua = $skin === 'minerva'
			? 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36'
			: VectorCacheEligibility::REVIEWED_DESKTOP_UA;
		$start = hrtime( true );
		$canonical = \MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey();
		// Match Title::getFullURL() for the fixture's ArticlePath, including
		// literal namespace colons. Distinct encoded URLs are distinct cache variants.
		$url = $query === [] ? $this->origin . '/index.php?title=' . wfUrlencode( $canonical ) :
			$this->origin . '/index.php?' . http_build_query( [ 'title' => $canonical ] + $query, '', '&', PHP_QUERY_RFC3986 );
		$body = file_get_contents( $url,
			false, stream_context_create( [ 'http' => [
				'method' => 'GET', 'timeout' => 30, 'ignore_errors' => true, 'follow_location' => 0,
				'header' => [ 'User-Agent: ' . ( $userAgent ?? $ua ), 'Accept-Encoding: identity',
					'Accept-Language: ' . ( $acceptLanguage ?? $this->language ), ...$extra ],
			] ] ) );
		$ms = ( hrtime( true ) - $start ) / 1e6;
		$headers = [];
		foreach ( $http_response_header ?? [] as $line ) {
			if ( str_contains( $line, ':' ) ) {
				[ $name, $value ] = explode( ':', $line, 2 );
				$headers[strtolower( $name )][] = trim( $value );
			}
		}
		$status = (int)( explode( ' ', $http_response_header[0] ?? 'HTTP/1.1 0' )[1] ?? 0 );
		$cache = $headers['x-wikidebates-graph-html-cache'][0] ?? '';
		$this->measurements[] = [ 'title' => $title, 'skin' => $skin, 'http' => $status,
			'cache' => $cache, 'milliseconds' => round( $ms, 2 ),
			'header_names' => array_keys( $headers ),
			'connection' => $headers['connection'] ?? [],
			'cache_control' => $headers['cache-control'] ?? [],
			'vary' => $headers['vary'] ?? [],
			'response_substitute' => $headers['x-response-substitute'] ?? [] ];
		check( is_string( $body ) && $status === 200, 'Real HTTP page ' . $title . ': ' . $status .
			' location=' . ( $headers['location'][0] ?? '-' ) );
		check( !str_contains( $body, 'WD_STALE_LEGACY_HTML_SENTINEL' ),
			'Reviewed HTTP must never replay an unmarked native file, even at early entry point' );
		check( str_contains( $body, 'skin-' . $skin ), 'Expected actual skin ' . $skin );
		check( !isset( $headers['x-minerva-file-cache'] ), 'Reviewed mode never reports a legacy cache hit' );
		return [ 'body' => $body, 'cache' => $cache, 'headers' => $headers ];
	}

	private function has( string $body, string $text ): bool {
		return str_contains( $body, $text ) || str_contains( $body, str_replace( ' ', '_', $text ) );
	}

	private function content( array $response, array $required, array $absent ): void {
		foreach ( $required as $text ) {
			check( $this->has( $response['body'], $text ), 'HTTP content includes ' . $text );
		}
		foreach ( $absent as $text ) {
			check( !$this->has( $response['body'], $text ), 'HTTP excludes former or denied ' . $text );
		}
	}

	private function transport( array $response ): void {
		same( [ 'private, no-store, max-age=0' ], $response['headers']['cache-control'] ?? [],
			'Reviewed file response is never storable by browser or CDN' );
		check( !isset( $response['headers']['etag'] ) && !isset( $response['headers']['last-modified'] ),
			'Reviewed file response does not use HTTP validators' );
	}

	/** Install actual legacy view/history filenames without using the reviewed store. */
	public function seedLegacy( string $title ): void {
		$key = \MediaWiki\Cache\CacheKeyHelper::getKeyForPage( \MediaWiki\Title\Title::newFromText( $title ) );
		$filename = str_replace( '.', '%2E', urlencode( $key ) ) . '.html';
		mkdir( $this->state . '/legacy/history', 0700 );
		$body = '<html><body class="skin-vector">WD_STALE_LEGACY_HTML_SENTINEL' .
			str_repeat( ' legacy', 150 ) . '</body></html>';
		foreach ( [ '', '/history' ] as $part ) {
			$path = $this->state . '/legacy' . $part . '/' . $filename;
			check( file_put_contents( $path, $body ) === strlen( $body ), 'Legacy snapshot physically planted' );
		}
		// The early ActionEntryPoint path also serves history in unreviewed mode.
		$history = $this->request( $title, 'vector', [], [ 'action' => 'history' ] );
		check( $history['cache'] !== 'HIT', 'History never replays legacy or reviewed view HTML' );
		check( is_file( $this->state . '/legacy/' . $filename ),
			'Legacy view still exists; admission rather than a purge must reject it' );
	}

	public function warm( string $title, array $required, array $absent = [] ): void {
		$this->warmGroup( [ [ $title, $required, $absent ] ] );
	}

	/**
	 * Probe all independent cold/warm pairs before failing the fixture.
	 * Never enter the dependent edit/permission phases on a failed baseline.
	 */
	public function warmGroup( array $pages ): void {
		$failures = [];
		foreach ( $pages as [ $title, $required, $absent ] ) {
			foreach ( [ 'vector', 'minerva' ] as $skin ) {
				try {
					$this->warmSkin( $title, $skin, $required, $absent );
				} catch ( \RuntimeException $error ) {
					$failures[] = $skin . ' / ' . $title . ': ' . $error->getMessage();
				}
			}
		}
		check( $failures === [], 'Independent reviewed HTTP cache pairs: ' . implode( "\n", $failures ) );
	}

	private function warmSkin( string $title, string $skin, array $required, array $absent ): void {
		$first = $this->request( $title, $skin );
		same( 'MISS', $first['cache'], 'Cold reviewed ' . $skin . ' publishes ' . $title );
		$this->content( $first, $required, $absent );
		$this->transport( $first );
		check( !isset( $first['headers']['x-response-substitute'] ) && !isset( $first['headers']['x-database-lagged'] ),
			'Healthy baseline must not be a substituted or lagged response' );
		$before = $this->renderCount();
		$second = $this->request( $title, $skin );
		same( 'HIT', $second['cache'], 'Warm reviewed ' . $skin . ' replays ' . $title );
		same( $first['body'], $second['body'], 'Full HTML replay preserves exact bytes' );
		same( $before, $this->renderCount(), 'HTML hit skips actual skin rendering' );
		$this->transport( $second );
		if ( $skin === 'vector' ) {
			foreach ( [ 'CREATED' => $first, 'REUSED' => $second ] as $expected => $response ) {
				same( $expected, VectorCacheEligibility::reviewedResponseState( 200, $response['cache'],
					$response['headers']['cache-control'][0] ?? '', $response['body'], $skin ),
					'Actual HTTP response satisfies reviewed Vector prewarm contract' );
			}
		}
	}

	/**
	 * Test-only comparison of independently rendered exact request variants.
	 * No normalized lookup, header rewrite or runtime cache-policy change.
	 * Equality on the fixture is evidence, not an authorization to share HTML.
	 */
	public function probeVariantEquivalence( array $pages ): void {
		check( getenv( 'WD_TEST_VARIANT_STUDY' ) === '1' &&
			getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) === '1', 'Isolated variant study only' );
		$android = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36';
		$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1';
		$desktop = VectorCacheEligibility::REVIEWED_DESKTOP_UA;
		$language = $this->language;
		$regional = $language === 'fr' ? 'fr-FR,fr;q=0.9,en;q=0.5' : 'en-US,en;q=0.9,fr;q=0.5';
		$foreign = $language === 'fr' ? 'en-US,en;q=0.9' : 'fr-FR,fr;q=0.9';
		$families = [
			'desktop' => [ 'vector', $desktop, [
				'chrome-version' => [ str_replace( '130.0.0.0', '140.0.0.0', $desktop ), $language ],
				'windows-chrome' => [ 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Safari/537.36', $language ],
				'windows-firefox' => [ 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:140.0) Gecko/20100101 Firefox/140.0', $language ],
				'mac-safari' => [ 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.6 Safari/605.1.15', $language ],
				'regional-language' => [ $desktop, $regional ],
				'foreign-language' => [ $desktop, $foreign ],
			] ],
			'android' => [ 'minerva', $android, [
				'chrome-version' => [ str_replace( '130.0', '140.0', $android ), $language ],
				'android-model' => [ 'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/140.0.0.0 Mobile Safari/537.36', $language ],
				'android-firefox' => [ 'Mozilla/5.0 (Android 15; Mobile; rv:140.0) Gecko/140.0 Firefox/140.0', $language ],
				'regional-language' => [ $android, $regional ],
				'foreign-language' => [ $android, $foreign ],
			] ],
			'iphone' => [ 'minerva', $iphone, [
				'safari-version' => [ str_replace( [ '17_6', '17.6' ], [ '18_6', '18.6' ], $iphone ), $language ],
				'ios-chrome' => [ 'Mozilla/5.0 (iPhone; CPU iPhone OS 18_6 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) CriOS/140.0.0.0 Mobile/15E148 Safari/604.1', $language ],
				'regional-language' => [ $iphone, $regional ],
				'foreign-language' => [ $iphone, $foreign ],
			] ],
		];
		// Record exact body equality, then one explicitly identified volatile
		// request identifier separately. Do not ignore arbitrary scripts,
		// comments, language, modules, links, or skin differences.
		$withoutRequestId = static fn ( string $html ): string => preg_replace(
			'/"wgRequestId"\s*:\s*"[A-Za-z0-9._:-]+"/', '"wgRequestId":"FIXTURE_REQUEST_ID"', $html
		);
		// Additional known per-render measurements, confirmed by the first
		// experiment. Normalize only in the comparison, never in the response.
		$withoutDiagnostics = static function ( string $html ) use ( $withoutRequestId ): string {
			return preg_replace( [
				'/"wgBackendResponseTime"\s*:\s*[0-9]+(?=[,}])/',
				'/<!-- MobileFormatter took [0-9]+(?:\.[0-9]+)? seconds -->/',
			], [ '"wgBackendResponseTime":0', '<!-- MobileFormatter took 0 seconds -->' ],
				$withoutRequestId( $html ) );
		};
		$semanticHeaders = [ 'content-type', 'content-language', 'vary', 'link',
			'x-frame-options', 'content-security-policy', 'content-security-policy-report-only',
			'referrer-policy', 'x-content-type-options', 'permissions-policy', 'feature-policy',
			'feature-policy-report-only', 'origin-trial', 'report-to', 'cross-origin-opener-policy',
			'cross-origin-resource-policy', 'cross-origin-embedder-policy', 'cache-control' ];
		$render = function ( string $title, string $skin, string $ua, string $accept ): array {
			$before = $this->renderCount();
			$first = $this->request( $title, $skin, [], [], $ua, $accept );
			check( $first['cache'] !== 'HIT' && $this->renderCount() === $before + 1,
				'Comparison requires an independent skin render, not replay' );
			$this->transport( $first );
			$warm = null;
			if ( $first['cache'] === 'MISS' ) {
				$second = $this->request( $title, $skin, [], [], $ua, $accept );
				same( 'HIT', $second['cache'], 'Exact variant can replay' );
				same( $first['body'], $second['body'], 'Exact variant replay preserves full body' );
				same( $before + 1, $this->renderCount(), 'Exact hit skips skin rendering' );
				same( [], $second['headers']['set-cookie'] ?? [], 'Replay never emits a client cookie' );
				$this->transport( $second );
				$warm = $second['cache'];
			}
			return $first + [ 'warm' => $warm ];
		};
		$compare = static function ( array $baseline, array $other ) use ( $withoutRequestId, $withoutDiagnostics, $semanticHeaders ): array {
			$a = $withoutDiagnostics( $baseline['body'] );
			$b = $withoutDiagnostics( $other['body'] );
			$changedHeaders = [];
			foreach ( $semanticHeaders as $name ) {
				if ( ( $baseline['headers'][$name] ?? [] ) !== ( $other['headers'][$name] ?? [] ) ) {
					$changedHeaders[] = $name;
				}
			}
			$firstDiff = null;
			if ( $a !== $b ) {
				$i = 0;
				$limit = min( strlen( $a ), strlen( $b ) );
				while ( $i < $limit && $a[$i] === $b[$i] ) { $i++; }
				// Disposable synthetic HTML only. Retain the location and
				// short differing excerpts, not any response header values.
				$firstDiff = [ 'offset' => $i,
					'baseline' => substr( $a, max( 0, $i - 35 ), 120 ),
					'variant' => substr( $b, max( 0, $i - 35 ), 120 ) ];
			}
			return [ 'cold' => $other['cache'], 'warm' => $other['warm'],
				'raw_equal' => $baseline['body'] === $other['body'],
				'equal_without_request_id' => $withoutRequestId( $baseline['body'] ) === $withoutRequestId( $other['body'] ),
				'equal_without_diagnostics' => $a === $b,
				'changed_headers' => $changedHeaders,
				'cookie_count' => count( $other['headers']['set-cookie'] ?? [] ),
				'body_bytes' => strlen( $other['body'] ), 'first_difference' => $firstDiff ];
		};
		foreach ( $pages as $kind => $title ) {
			$androidBaseline = null;
			foreach ( $families as $family => [ $skin, $ua, $variants ] ) {
				$baseline = $render( $title, $skin, $ua, $language );
				same( 'MISS', $baseline['cache'], 'Canonical fixture variant is cacheable' );
				if ( $family === 'android' ) {
					$androidBaseline = $baseline;
				} elseif ( $family === 'iphone' ) {
					check( is_array( $androidBaseline ), 'Independent Android baseline exists' );
					echo 'WD_VARIANT_STUDY ' . json_encode( [
						'language' => $language, 'page_kind' => $kind, 'family' => 'mobile',
						'case' => 'android-versus-iphone',
					] + $compare( $androidBaseline, $baseline ), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";
				}
				foreach ( $variants as $label => [ $otherUa, $accept ] ) {
					$other = $render( $title, $skin, $otherUa, $accept );
					echo 'WD_VARIANT_STUDY ' . json_encode( [
						'language' => $language, 'page_kind' => $kind, 'family' => $family,
						'case' => $label,
					] + $compare( $baseline, $other ), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";
				}
				// Fresh independent control with the same headers as baseline.
				// The guarded loopback server is sequential. Only this fixture's
				// own cache payloads are removed, never locks or generations.
				$key = hash( 'sha256', \MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey() );
				foreach ( glob( $this->state . '/html/*/' . substr( $key, 0, 2 ) . '/' . $key . '/*.cache' ) as $file ) {
					check( is_file( $file ) && !is_link( $file ) && unlink( $file ), 'Clear disposable HTML payload' );
				}
				$control = $render( $title, $skin, $ua, $language );
				echo 'WD_VARIANT_STUDY ' . json_encode( [
					'language' => $language, 'page_kind' => $kind, 'family' => $family,
					'case' => 'same-headers-independent-control',
				] + $compare( $baseline, $control ), JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE ) . "\n";
			}
		}
	}

	/** Actual cross-browser replay; never runs outside the guarded lab. */
	public function probeProfileReuse( string $argument, string $outsideMain ): void {
		check( getenv( 'WD_TEST_VARIANT_PROFILE' ) === '1', 'Profile experiment only' );
		$desktop = VectorCacheEligibility::REVIEWED_DESKTOP_UA;
		$firefox = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:140.0) Gecko/20100101 Firefox/140.0';
		$android = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36';
		$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1';
		$language = $this->language;
		$regional = $language === 'fr' ? 'fr-FR,fr;q=0.9,en;q=0.5' : 'en-US,en;q=0.9,fr;q=0.5';
		$cases = [ [ 'vector', $desktop, $firefox ], [ 'minerva', $android, $iphone ] ];
		// Prime exact files first. The new key must not read an old exact file.
		foreach ( $cases as [ $skin, $first, $second ] ) {
			$old = $this->request( $argument, $skin, [], [], $first, $language );
			same( 'MISS', $old['cache'], 'Old exact file created' );
			same( 'HIT', $this->request( $argument, $skin, [], [], $first, $language )['cache'], 'Old exact file exists' );
		}
		$this->setFlag( 'variant-profile', true );
		try {
			foreach ( $cases as [ $skin, $first, $second ] ) {
				$before = $this->renderCount();
				$cold = $this->request( $argument, $skin, [], [], $first, $language );
				same( 'MISS', $cold['cache'], 'New key cannot replay old exact file' );
				same( $before + 1, $this->renderCount(), 'New profile renders independently' );
				$hits = 0;
				foreach ( [ [ $second, $language ], [ $first, $regional ], [ $second, $regional ] ] as [ $agent, $accept ] ) {
					$r = $this->request( $argument, $skin, [], [], $agent, $accept );
					same( 'HIT', $r['cache'], 'Compatible request reuses profile file' );
					same( $cold['body'], $r['body'], 'Cross-browser replay exact bytes' );
					same( $before + 1, $this->renderCount(), 'Cross-browser replay skips skin render' );
					same( [], $r['headers']['set-cookie'] ?? [], 'Profile replay never emits cookie' );
					$this->transport( $r );
					$hits++;
				}
				// Unknown browser or language remains in the exact-key domain.
				foreach ( [ [ $second . ' WDUnreviewed/1.0', $language ], [ $second, 'de-DE,de;q=0.9' ] ] as [ $agent, $accept ] ) {
					$r = $this->request( $argument, $skin, [], [], $agent, $accept );
					same( 'MISS', $r['cache'], 'Unreviewed input cannot read profile file' );
					same( 'HIT', $this->request( $argument, $skin, [], [], $agent, $accept )['cache'], 'Exact fallback remains reusable' );
				}
				$r = $this->request( $argument, $skin, [ 'Cache-Control: no-cache' ], [], $second, $regional );
				same( 'BYPASS; reason=request-headers', $r['cache'], 'Explicit bypass remains authoritative' );
				$r = $this->request( $argument, $skin, [ 'Cookie: wd_test_preference=private' ], [], $second, $regional );
				check( !in_array( $r['cache'], [ 'HIT', 'MISS' ], true ), 'Cookie veto retains precedence' );
				// The actual independent render should match the shared HTML
				// after excluding only the three established timing/ID fields.
				$normalize = static fn ( string $html ): string => preg_replace( [
					'/"wgRequestId"\s*:\s*"[A-Za-z0-9._:-]+"/',
					'/"wgBackendResponseTime"\s*:\s*[0-9]+(?=[,}])/',
					'/<!-- MobileFormatter took [0-9]+(?:\.[0-9]+)? seconds -->/',
				], [ '"wgRequestId":"FIXTURE_REQUEST_ID"', '"wgBackendResponseTime":0',
					'<!-- MobileFormatter took 0 seconds -->' ], $html );
				$uncached = $this->request( $argument, $skin, [ 'Cache-Control: no-cache' ], [], $second, $regional );
				same( $normalize( $cold['body'] ), $normalize( $uncached['body'] ), 'Independent uncached content matches profile' );
				// Outside main namespace do not share even the studied agents.
				same( 'MISS', $this->request( $outsideMain, $skin, [], [], $first, $language )['cache'], 'Outside-scope exact baseline' );
				same( 'MISS', $this->request( $outsideMain, $skin, [], [], $second, $language )['cache'], 'Outside scope cannot share' );
				echo 'WD_PROFILE_PROTOTYPE ' . json_encode( [ 'language' => $language, 'skin' => $skin,
					'cross_variant_hits' => $hits, 'old_exact_isolated' => true, 'unknown_exact_fallback' => true,
					'outside_scope_exact' => true, 'uncached_body_equal' => true ], JSON_THROW_ON_ERROR ) . "\n";
			}
			$this->assertExternalVeto( $argument, 'veto-eligibility', 'extension-veto' );
			$this->setFlag( 'deny-parent', true );
			try {
				foreach ( $cases as [ $skin, $first, $second ] ) {
					$r = $this->request( $argument, $skin, [], [], $second, $regional );
					check( !in_array( $r['cache'], [ 'HIT', 'MISS' ], true ), 'Denied graph ancestor vetoes shared profile' );
				}
			} finally { $this->setFlag( 'deny-parent', false ); }
			foreach ( $cases as [ $skin, $first, $second ] ) {
				same( 'HIT', $this->request( $argument, $skin, [], [], $second, $regional )['cache'], 'Valid permission readmits shared profile' );
			}
			echo 'WD_PROFILE_PROTECTION ' . json_encode( [ 'language' => $language,
				'external_veto' => true, 'ancestor_permission_veto' => true, 'restored_permission_hit' => true ],
				JSON_THROW_ON_ERROR ) . "\n";
		} finally { $this->setFlag( 'variant-profile', false ); }
	}

	/** Real HTTP candidate: preserve native emission, never store its header. */
	public function probeChronologyCold( array $pages ): void {
		$this->setFlag( 'chronology-cold', true );
		try {
			$title = $pages[0];
			foreach ( [ 'vary-chronology-cookie', 'chronology-extra-cookie', 'chronology-body-marker', 'chronology-external-cluster' ] as $flag ) {
				$this->setFlag( $flag, true );
				try {
					$response = $this->request( $title, 'vector', [ 'X-WD-Test-Local-Probe: vector' ] );
					same( false, json_decode( file_get_contents( $this->state . '/local-probe.json' ), true, 512, JSON_THROW_ON_ERROR ),
						'No preexisting file for negative case ' . $flag );
					same( 'BYPASS; reason=header-set-cookie', $response['cache'], 'Reject ' . $flag );
					check( count( $response['headers']['set-cookie'] ?? [] ) >= 1, 'Native response header remains present' );
					echo json_encode( [ 'type' => 'chronology-negative', 'language' => $this->language,
						'flag' => $flag, 'cache' => $response['cache'] ], JSON_THROW_ON_ERROR ) . "\n";
				} finally { $this->setFlag( $flag, false ); }
			}
			$this->setFlag( 'chronology-cold', false );
			$this->setFlag( 'chronology-fake-cookie', true );
			try {
				$response = $this->request( $title, 'vector' );
				same( 'BYPASS; reason=header-set-cookie', $response['cache'], 'A lookalike is not a native cookie' );
				check( count( $response['headers']['set-cookie'] ?? [] ) === 1, 'Fake cookie fixture emitted only its own header' );
			} finally {
				$this->setFlag( 'chronology-fake-cookie', false );
				$this->setFlag( 'chronology-cold', true );
			}
			foreach ( $pages as $title ) {
				$observations = [];
				foreach ( [ 'vector', 'minerva' ] as $skin ) {
					$first = $this->request( $title, $skin, [ 'X-WD-Test-Local-Probe: ' . $skin ] );
					same( false, json_decode( file_get_contents( $this->state . '/local-probe.json' ), true, 512, JSON_THROW_ON_ERROR ),
						'Cold candidate must not have a preexisting snapshot' );
					same( 'MISS', $first['cache'], 'Native chronology response publishes safe HTML' );
					$cookies = $first['headers']['set-cookie'] ?? [];
					same( 'RETRY_REVIEWED_COOKIE_CHRONOLOGY', VectorCacheEligibility::reviewedResponseFailure(
						'BYPASS; reason=header-set-cookie', $cookies ), 'Original response retains the native cookie' );
					$this->transport( $first );
					$before = $this->renderCount();
					$second = $this->request( $title, $skin, [ 'X-WD-Test-Local-Probe: ' . $skin ] );
					same( true, json_decode( file_get_contents( $this->state . '/local-probe.json' ), true, 512, JSON_THROW_ON_ERROR ),
						'Existing-only local admission of the new snapshot' );
					same( 'HIT', $second['cache'], 'Next ordinary request reuses the actual snapshot' );
					same( [], $second['headers']['set-cookie'] ?? [], 'Native client cookie is never replayed' );
					same( $first['body'], $second['body'], 'Public HTML bytes match' );
					same( $before, $this->renderCount(), 'Replay skips skin rendering' );
					$this->transport( $second );
					$observations[] = [ 'skin' => $skin, 'cold' => $first['cache'], 'warm' => $second['cache'],
						'cold_cookie_count' => count( $cookies ), 'warm_cookie_count' => 0, 'same_bytes' => true ];
				}
				echo json_encode( [ 'type' => 'chronology-snapshot-candidate', 'language' => $this->language,
					'fixture_title' => $title, 'observations' => $observations ], JSON_THROW_ON_ERROR ) . "\n";
			}
			$this->assertReading( $pages[0], 'created', 'vector-file' );
			$this->readApi( $pages[0], 'vector', 'fragment-cache', 'chronology-snapshot-derived' );
			$this->assertCookieBypass( $pages[0] );
		} finally { $this->setFlag( 'chronology-cold', false ); }
	}

	/** External policies remain authoritative, including after the early HTTP veto. */
	public function assertExternalVeto( string $title, string $flag, string $reason ): void {
		$this->setFlag( $flag, true );
		try {
			foreach ( [ 'vector', 'minerva' ] as $skin ) {
				$response = $this->request( $title, $skin,
					[ 'If-Modified-Since: Tue, 01 Jan 2030 00:00:00 GMT' ] );
				same( 'BYPASS; reason=' . $reason, $response['cache'], 'External cache veto retained: ' . $flag );
				if ( $flag === 'veto-messages' ) {
					same( [ 'true' ], $response['headers']['x-response-substitute'] ?? [],
						'MediaWiki marks a response without database messages as a substitute' );
				}
				$this->transport( $response );
			}
		} finally { $this->setFlag( $flag, false ); }
	}

	/** Exercise local prewarm admission against an actual web-written snapshot. */
	public function assertLocal( string $title, bool $expected ): void {
		foreach ( [ 'vector', 'minerva' ] as $skin ) {
			$path = $this->state . '/local-probe.json';
			if ( is_file( $path ) ) { unlink( $path ); }
			$this->request( $title, $skin, [ 'X-WD-Test-Local-Probe: ' . $skin ] );
			check( is_file( $path ), 'Test-only local admission probe executed' );
			same( $expected, json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR ),
				'Local prewarm admission for ' . $skin . ' / ' . $title );
		}
	}

	public function assertReading( string $title, string $status, ?string $source, string $mode = 'prepare' ): array {
		$path = $this->state . '/reading-probe.json';
		if ( is_file( $path ) ) { unlink( $path ); }
		$this->request( $title, 'minerva', [ 'X-WD-Test-Reading-Probe: ' . $mode ] );
		check( is_file( $path ), 'Test-only reading probe executed' );
		$data = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
		same( [ 'status' => $status, 'source' => $source ], $data['preparation'], 'Reading preparation outcome' );
		check( !isset( $data['result']['_graph_html'] ) && !isset( $data['result']['_graph_cache'] ),
			'Internal proof must not leave the reading service' );
		if ( $source !== null ) {
			check( str_contains( $data['result']['html'] ?? '', 'WD graph readable summary' ),
				'Derived fragment retains the argument summary' );
		}
		return $data['result'];
	}

	/** Delete only synthetic fragment entries between sequential cold samples. */
	private function clearReading( string $title ): void {
		$key = hash( 'sha256', \MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey() );
		foreach ( glob( $this->state . '/reading/*/' . substr( $key, 0, 2 ) . '/' . $key . '/*.cache' ) as $path ) {
			check( is_file( $path ) && !is_link( $path ) && unlink( $path ),
				'Only disposable fragment payload is cleared; keep generation and locks' );
		}
	}

	/** Real ApiEntryPoint, without the FauxRequest preparation hook. */
	public function readApi( string $title, string $skin, string $expected, string $label,
		array $extra = [] ): array {
		$path = $this->state . '/api-resources.json';
		if ( is_file( $path ) ) { unlink( $path ); }
		$ua = $skin === 'minerva'
			? 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36'
			: VectorCacheEligibility::REVIEWED_DESKTOP_UA;
		$query = http_build_query( [
			'action' => 'wikidebatesreading', 'page' => $title, 'useskin' => $skin,
			'uselang' => $this->language, 'format' => 'json', 'formatversion' => 2,
		], '', '&', PHP_QUERY_RFC3986 );
		$start = hrtime( true );
		$body = file_get_contents( $this->origin . '/api.php?' . $query, false,
			stream_context_create( [ 'http' => [
				'method' => 'GET', 'timeout' => 30, 'ignore_errors' => true, 'follow_location' => 0,
				'header' => [ 'User-Agent: ' . $ua, 'Accept-Encoding: identity',
					'Accept-Language: ' . $this->language, ...$extra ],
			] ] ) );
		$elapsed = ( hrtime( true ) - $start ) / 1e6;
		$status = (int)( explode( ' ', $http_response_header[0] ?? 'HTTP/1.1 0' )[1] ?? 0 );
		$cacheControl = [];
		foreach ( $http_response_header ?? [] as $header ) {
			if ( stripos( $header, 'Cache-Control:' ) === 0 ) {
				$cacheControl[] = strtolower( trim( substr( $header, strlen( 'Cache-Control:' ) ) ) );
			}
		}
		$control = implode( ', ', $cacheControl );
		check( is_string( $body ) && $status === 200, 'Real reading API HTTP 200: ' . $label );
		$data = json_decode( $body, true, 512, JSON_THROW_ON_ERROR )['wikidebatesreading'] ?? null;
		check( is_array( $data ) && is_string( $data['html'] ?? null ), 'Real API fragment: ' . $label );
		check( is_file( $path ), 'Real reading API resource observation completed' );
		$resource = json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
		$this->readingMeasurements[] = [
			'case' => $label, 'skin' => $skin, 'http' => $status,
			'source' => $data['source'] ?? null, 'expected' => $expected,
			'http_ms' => round( $elapsed, 3 ), 'php_wall_ms' => round( $resource['wall_ms'], 3 ),
			'cpu_us' => $resource['cpu_us'], 'peak_bytes' => $resource['peak_bytes'],
			'response_bytes' => strlen( $body ),
		];
		same( $expected, $data['source'] ?? null, 'Real reading API source: ' . $label );
		check( str_contains( $data['html'], 'WD graph readable summary' ) &&
			!isset( $data['_graph_html'] ) && !isset( $data['_graph_cache'] ) && !isset( $data['_expires'] ),
			'Real API preserves readable summary and does not expose internal proofs' );
		check( preg_match( '/(?:^|,\\s*)(?:private|no-store)(?:,|$)/', $control ) &&
			!preg_match( '/(?:^|,\\s*)public(?:,|$)/', $control ),
			'Reviewed real API is not a shared HTTP cache response' );
		return $data;
	}

	/** Paired cold/warm HTTP samples, with the reviewed full HTML already valid. */
	public function benchmarkReadingApi( string $title ): void {
		try {
			for ( $round = 0; $round < 4; $round++ ) {
				$skins = $round % 2 === 0 ? [ 'vector', 'minerva' ] : [ 'minerva', 'vector' ];
				foreach ( $skins as $skin ) {
					$this->clearReading( $title );
					$cold = $this->readApi( $title, $skin, 'parser', 'cold-' . $round );
					$warm = $this->readApi( $title, $skin, 'fragment-cache', 'warm-' . $round );
					same( $cold['html'], $warm['html'], 'Real API cache replay preserves exact fragment bytes' );
				}
			}
			$this->readApi( $title, 'vector', 'parser', 'cookie-bypass', [ 'Cookie: wd_test_preference=personal' ] );
			$this->readApi( $title, 'vector', 'fragment-cache', 'after-cookie-bypass' );
		} finally {
			$this->clearReading( $title );
		}
	}

	/** Exact fixture payload and generation identities, never production files. */
	private function readingSnapshot( string $title ): array {
		$key = hash( 'sha256', \MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey() );
		$result = [];
		foreach ( glob( $this->state . '/reading/*/' . substr( $key, 0, 2 ) . '/' . $key . '/*' ) as $path ) {
			clearstatcache( true, $path );
			if ( is_file( $path ) ) {
				$result[$path] = [ hash_file( 'sha256', $path ), fileinode( $path ), filemtime( $path ) ];
			}
		}
		return $result;
	}

	/** Test actual API replay with inert synthetic cookie names, not a proxy challenge. */
	public function assertReviewedCookieReplay( string $title ): void {
		$cookie = [ 'Cookie: cf_clearance=fixture; _ga=fixture; _ga_TEST123=fixture' ];
		$chronology = [ $cookie[0] . '; cpPosIndex=1%40' . time() . '%23' . str_repeat( 'a', 32 ) ];
		$this->clearReading( $title );
		try {
			$cold = $this->readingSnapshot( $title );
			$this->readApi( $title, 'vector', 'parser', 'cookie-disabled-cold', $cookie );
			same( $cold, $this->readingSnapshot( $title ), 'Default cookie miss does not write' );
			$this->setFlag( 'allow-reading-cookies', true );
			$this->readApi( $title, 'vector', 'parser', 'cookie-enabled-cold', $cookie );
			$this->readApi( $title, 'vector', 'parser', 'chronology-enabled-cold', $chronology );
			same( $cold, $this->readingSnapshot( $title ), 'Opt-in cookie miss cannot initialize or publish' );
			$normal = $this->readApi( $title, 'vector', 'parser', 'cookie-fixture-producer' );
			$warm = $this->readingSnapshot( $title );
			foreach ( [ 'vector', 'minerva' ] as $skin ) {
				$hit = $this->readApi( $title, $skin, 'fragment-cache', 'cookie-replay', $cookie );
				same( $normal['html'], $hit['html'], 'Cookie replay preserves canonical public fragment' );
				$hit = $this->readApi( $title, $skin, 'fragment-cache', 'chronology-replay', $chronology );
				same( $normal['html'], $hit['html'], 'Single-primary chronology replay preserves public bytes' );
				$hit = $this->readApi( $title, $skin, 'fragment-cache', 'cookie-replay-different-value',
					[ 'Cookie: _ga=different-fixture' ] );
				same( $normal['html'], $hit['html'], 'Cookie value does not select or change shared bytes' );
				foreach ( [
					'unknown' => [ 'Cookie: _ga=fixture; unknown=fixture' ],
					'chronology-malformed' => [ 'Cookie: _ga=fixture; cpPosIndex=broken' ],
					'chronology-routing' => [ $chronology[0] . '; UseDC=master' ],
					'duplicate' => [ 'Cookie: _ga=fixture; _ga=another' ],
					'unapproved-suffix' => [ 'Cookie: _ga_OTHER=fixture' ],
					'no-cache' => [ ...$cookie, 'Cache-Control: no-cache' ],
				] as $label => $headers ) {
					$this->readApi( $title, $skin, 'parser', 'cookie-veto-' . $label, $headers );
				}
			}
			$this->setFlag( 'vary-reading-cookie', true );
			$this->readApi( $title, 'vector', 'parser', 'cookie-vary-veto', $cookie );
			$this->setFlag( 'vary-reading-cookie', false );
			$this->setFlag( 'vary-chronology-cookie', true );
			$this->readApi( $title, 'vector', 'parser', 'chronology-vary-veto', $chronology );
			$this->setFlag( 'vary-chronology-cookie', false );
			$this->setFlag( 'allow-reading-cookies', false );
			$this->readApi( $title, 'vector', 'parser', 'chronology-disabled-warm', $chronology );
			$this->readApi( $title, 'vector', 'parser', 'cookie-disabled-warm', $cookie );
			same( $warm, $this->readingSnapshot( $title ), 'All cookie-bearing paths preserve existing files' );
		} finally {
			$this->setFlag( 'allow-reading-cookies', false );
			$this->setFlag( 'vary-reading-cookie', false );
			$this->setFlag( 'vary-chronology-cookie', false );
			$this->clearReading( $title );
		}
	}

	/** Fixture-only: expire an actual v3 API file, leaving its graph proof intact. */
	public function expireTargetedDirectReading( string $title ): void {
		$key = hash( 'sha256', \MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey() );
		$paths = glob( $this->state . '/reading/*/' . substr( $key, 0, 2 ) . '/' . $key . '/*.cache' );
		same( 1, count( $paths ), 'One private reviewed direct fragment fixture' );
		$path = $paths[0];
		check( is_file( $path ) && !is_link( $path ), 'Disposable direct fragment file' );
		$entry = json_decode( gzdecode( file_get_contents( $path ) ), true, 512, JSON_THROW_ON_ERROR );
		$proof = $entry['metadata']['_graph_cache'] ?? null;
		check( is_array( $proof ) &&
			$proof['version'] === \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache::REVERSE_PROOF_VERSION &&
			$proof['reason'] === \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache::API_REASON &&
			!isset( $entry['metadata']['_graph_html'] ), 'Direct API has actual v3 provenance' );
		check( is_int( $entry['expires'] ) && $entry['expires'] > time() && $entry['expires'] < PHP_INT_MAX,
			'Unlimited configured TTL still preserves a finite parser deadline' );
		$entry['expires'] = time() - 1;
		check( file_put_contents( $path, gzencode( json_encode( $entry, JSON_THROW_ON_ERROR ) ) ) !== false,
			'Expire only the disposable direct payload' );
	}

	/** Corrupt only the disposable fragment file; never the full HTML source. */
	public function corruptReading( string $title, string $kind ): void {
		$key = hash( 'sha256', \MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey() );
		$paths = glob( $this->state . '/reading/*/' . substr( $key, 0, 2 ) . '/' . $key . '/*.cache' );
		same( 1, count( $paths ), 'One private reviewed fragment fixture' );
		$path = $paths[0];
		$entry = json_decode( gzdecode( file_get_contents( $path ) ), true, 512, JSON_THROW_ON_ERROR );
		check( isset( $entry['metadata']['_graph_html'] ) &&
			$entry['metadata']['_graph_html']['stamp']['reason'] === 'page-view',
			'Derived fragment retains actual page-view provenance' );
		if ( $kind === 'body' ) {
			$entry['body'] .= 'INVALID_DERIVED_FRAGMENT';
		} elseif ( $kind === 'reason' ) {
			$entry['metadata']['_graph_html']['stamp']['reason'] =
				\MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphRenderCache::API_REASON;
		} elseif ( $kind === 'expiry' ) {
			$entry['metadata']['_graph_html']['expires'] = time() - 1;
		} else {
			throw new InvalidArgumentException( 'Unknown corruption fixture' );
		}
		file_put_contents( $path, gzencode( json_encode( $entry, JSON_THROW_ON_ERROR ) ) );
	}

	public function warmMinervaFirst( string $title, array $required ): void {
		$this->warmSkin( $title, 'minerva', $required, [] );
		$this->assertReading( $title, 'created', 'minerva-file' );
		$this->warmSkin( $title, 'vector', $required, [] );
	}

	public function assertCookieBypass( string $title ): void {
		foreach ( [ 'vector', 'minerva' ] as $skin ) {
			$response = $this->request( $title, $skin, [ 'Cookie: wd_test_preference=personal' ] );
			check( !in_array( $response['cache'], [ 'HIT', 'MISS' ], true ),
				'Cookie-bearing request cannot replay or publish anonymous HTML' );
		}
	}

	/** Only for the disposable targeted-replay experiment. */
	public function targetedHtmlSnapshot( string $title ): array {
		$before = $this->renderCount();
		$snapshot = [];
		foreach ( [ 'vector', 'minerva' ] as $skin ) {
			$response = $this->request( $title, $skin );
			same( 'HIT', $response['cache'], 'Targeted replay requires a real ' . $skin . ' hit' );
			$this->transport( $response );
			$snapshot[$skin] = hash( 'sha256', $response['body'] );
		}
		same( $before, $this->renderCount(), 'Targeted HTML replay performed no skin rendering' );
		return $snapshot;
	}

	public function targetedDerived( string $title ): array {
		$this->clearReading( $title );
		return $this->assertReading( $title, 'created', 'vector-file' );
	}

	public function targetedFragmentFiles( string $title ): array {
		return $this->readingSnapshot( $title );
	}

	public function assertHit( string $title ): void {
		foreach ( [ 'vector', 'minerva' ] as $skin ) {
			$response = $this->request( $title, $skin, [ 'If-Modified-Since: Tue, 01 Jan 2030 00:00:00 GMT' ] );
			same( 'HIT', $response['cache'], 'Still admitted on conditional request: ' . $title );
			$this->transport( $response );
		}
	}

	public function assertBypass( string $title ): void {
		foreach ( [ 'vector', 'minerva' ] as $skin ) {
			$response = $this->request( $title, $skin );
			check( $response['cache'] !== 'HIT', 'Disabling graph HTML cache refuses old file' );
		}
	}

	public function closed( string $title, array $absent, string $marker ): void {
		foreach ( [ 'vector', 'minerva' ] as $skin ) {
			$response = $this->request( $title, $skin, [ 'If-Modified-Since: Tue, 01 Jan 2030 00:00:00 GMT' ] );
			check( !in_array( $response['cache'], [ 'HIT', 'MISS' ], true ), 'Closed graph cannot publish or replay ' . $title );
			$this->content( $response, [ $marker ], $absent );
		}
	}

	/**
	 * Use an independent real HTTP MovePage response and a disposable
	 * worker controlled by the parent test. No production runner is used.
	 */
	public function moveWithWorker( string $from, string $to, int $actor, callable $repair,
		array $required, array $absent = [] ): void {
		$wiki = \MediaWiki\WikiMap\WikiMap::getCurrentWikiId();
		$lockPath = dirname( $this->state ) . '/' . hash( 'sha256', $wiki ) .
			'/locks/graph-wakeup-active.lock';
		$guard = fopen( $lockPath, 'c+b' );
		check( is_resource( $guard ), 'Disposable observer lock opens' );
		chmod( $lockPath, 0600 );
		$process = null;
		$log = $this->state . '/move-readiness.log';
		$fixtureLog = $this->state . '/move-fixture.log';
		$request = $this->state . '/move-request.json';
		try {
			check( flock( $guard, LOCK_EX | LOCK_NB ), 'Disposable observer is active' );
			foreach ( [ $log, $fixtureLog ] as $previousLog ) {
				if ( is_file( $previousLog ) ) { unlink( $previousLog ); }
			}
			file_put_contents( $request, json_encode( [
				'from' => $from, 'to' => $to, 'actor' => $actor,
			], JSON_THROW_ON_ERROR ) );
			$client = <<<'PHP'
$body = file_get_contents( $argv[1], false, stream_context_create( [
	'http' => [ 'method' => 'POST', 'timeout' => 15,
		'ignore_errors' => true, 'follow_location' => 0,
		'header' => [ 'X-WD-Test-Move: run', 'Content-Type: application/x-www-form-urlencoded' ],
		'content' => 'fixture=1' ],
] ) );
if ( $body === false || !str_contains( $http_response_header[0] ?? '', ' 200 ' ) ) {
	fwrite( STDERR, 'Disposable move HTTP status: ' . ( $http_response_header[0] ?? 'missing' ) . "\n" );
	exit( 1 );
}
PHP;
			$blank = \MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'Blankpage' )->getPrefixedDBkey();
			$process = proc_open( [ PHP_BINARY, '-r', $client,
				$this->origin . '/index.php?' . http_build_query( [ 'title' => $blank ], '', '&', PHP_QUERY_RFC3986 ) ],
				[ STDIN, STDOUT, STDERR ], $pipes );
			check( is_resource( $process ), 'Independent HTTP move request launched' );
			$deadline = hrtime( true ) + 10000000000;
			$started = false;
			while ( hrtime( true ) < $deadline ) {
				clearstatcache( true, $log );
				$started = is_file( $log ) &&
					str_contains( file_get_contents( $log ), 'Move readiness wait started' );
				if ( $started || !proc_get_status( $process )['running'] ) { break; }
				usleep( 10000 );
			}
			clearstatcache( true, $fixtureLog );
			check( is_file( $fixtureLog ) &&
				str_contains( file_get_contents( $fixtureLog ), 'move-returned-success' ),
				'The real HTTP fixture received the POST and performed a successful MovePage operation' );
			check( $started && proc_get_status( $process )['running'],
				'The committed native move response entered the readiness barrier' );
			$repair();
			$exit = proc_close( $process );
			$process = null;
			same( 0, $exit, 'Real HTTP move completes successfully' );
			check( str_contains( file_get_contents( $log ), 'Move readiness ready after' ),
				'The move response verified current parents before completion' );
			// This is the first article request after the successful move
			// response. No retry, manual refresh or maintenance here.
			foreach ( [ 'vector', 'minerva' ] as $skin ) {
				$this->content( $this->request( $to, $skin ), $required,
					[ ...$absent, 'wk-graph-navigation-unavailable' ] );
			}
		} finally {
			if ( is_resource( $process ) ) {
				proc_terminate( $process );
				proc_close( $process );
			}
			if ( is_file( $request ) ) { unlink( $request ); }
			fclose( $guard );
		}
	}

	public function close(): void {
		if ( is_resource( $this->process ) ) {
			proc_terminate( $this->process );
			proc_close( $this->process );
			$this->process = null;
		}
		echo json_encode( [ 'reviewed_html_http' => $this->measurements ], JSON_THROW_ON_ERROR ) . "\n";
		if ( $this->readingMeasurements !== [] ) {
			echo 'WD_REVIEWED_READING_API ' . json_encode( [
				'language' => $this->language, 'php' => PHP_VERSION,
				'samples' => $this->readingMeasurements,
			], JSON_THROW_ON_ERROR ) . "\n";
		}
		foreach ( [ 'server.log', 'reading-debug.log', 'exception-debug.log', 'proof-debug.log', 'move-readiness.log', 'move-fixture.log' ] as $name ) {
			$log = $this->state . '/' . $name;
			if ( is_file( $log ) ) {
				$lines = file( $log, FILE_IGNORE_NEW_LINES );
				fwrite( STDERR, $name . ":\n" . implode( "\n", array_slice( $lines, -40 ) ) . "\n" );
			}
		}
	}
}
