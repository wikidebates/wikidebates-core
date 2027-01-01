<?php

use MediaWiki\Extension\Wikidebates\Reading\VectorCacheEligibility;

/** Loopback-only real HTTP tests against the same disposable MariaDB fixture. */
final class WDGraphHttpLab {
	private string $state;
	private string $origin;
	private string $language;
	private $process;
	private array $matchedProcesses = [];
	private array $matchedOrigins = [];
	private array $measurements = [];
	private array $readingMeasurements = [];
	private ?string $fixtureSecurityEpoch = null;

	public function __construct( string $temporary, string $install, string $socket, string $database,
		string $language, array $review, string $deniedTitle, ?string $scopedContract = null, ?string $historicalCore = null ) {
		$dual = defined('WD_TEST_DUAL_WIKI_HTTP') && WD_TEST_DUAL_WIKI_HTTP === true;
		if ( getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) !== '1' ||
			(!$dual && !preg_match( '/^wd_isolated_[a-f0-9]{16}$/D', $database )) ||
			($dual && (!wdGraphHttpCiSocket($socket) || $database !== $language . 'wikidebates')) ||
			!is_file( $install . '/extensions/MinervaFileCache/extension.json' ) ||
			!is_file( $install . '/skins/MinervaNeue/skin.json' ) ||
			!is_file( $install . '/extensions/MobileFrontend/extension.json' ) ) {
			throw new RuntimeException( 'HTTP lab requires exact farm and disposable database' );
		}
		if ( $historicalCore !== null && ( $dual || $scopedContract !== null ||
			getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) !== '1' || getenv( 'CI' ) !== 'true' ||
			getenv( 'GITHUB_ACTIONS' ) !== 'true' ||
			realpath( $historicalCore ) !== realpath( getenv( 'GITHUB_WORKSPACE' ) . '/.historical-parent-core' ) ||
			!is_file( $historicalCore . '/extension.json' ) ) ) {
			throw new RuntimeException( 'Only the checked-out historical Core may serve this disposable comparison' );
		}
		$this->state = $temporary . '/graph-http';
		mkdir( $this->state, 0700 );
		foreach ( [ 'docroot', 'cache', 'html', 'legacy', 'reading' ] as $dir ) {
			mkdir( $this->state . '/' . $dir, 0700 );
		}
		if ($dual) {
			foreach (['farm-gate', 'farm-gate-peer-mismatch', 'peer-cache', 'peer-html',
				'peer-legacy', 'peer-reading'] as $dir) {
				check(mkdir($temporary . '/' . $dir, 0700), 'Private dual-wiki fixture directory');
			}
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
			'dual_wiki' => $dual, 'fixture_scoped_contract' => $scopedContract,
			'fixture_historical_core' => $historicalCore === null ? null : realpath( $historicalCore ),
			// Project namespace names are derived from these settings. A
			// different site name silently addresses a nonexistent main page.
			'sitename' => $config->get( 'Sitename' ),
			'meta_namespace' => $config->get( 'MetaNamespace' ),
			'meta_namespace_talk' => $config->get( 'MetaNamespaceTalk' ),
			'origin' => $this->origin,
		], JSON_THROW_ON_ERROR ) );
		$this->startServer();
	}

	/** The disposable database has no prefix; use the actual native wiki ID. */
	private function fixtureSecurityEpoch(string $next): void {
		$wiki = \MediaWiki\WikiMap\WikiMap::getCurrentWikiId();
		check(\MediaWiki\Extension\Wikidebates\Reading\FileSecurityFence::rotate(
			$this->state . '/html', $wiki, $this->fixtureSecurityEpoch, $next),
			'Independent private fixture security rotation');
		$this->fixtureSecurityEpoch = $next;
	}

	/** Reopen the same origin and caches, as with a real PHP worker reload. */
	private function startServer( bool $matchedParallel = false ): void {
		if ( getenv( 'WD_GRAPH_MATCHED_FPM' ) === '1' && isset( json_decode(
			file_get_contents( $this->state . '/config.json' ), true, 512, JSON_THROW_ON_ERROR
		)['fixture_matched_http_cache'] ) ) {
			require_once __DIR__ . '/argumentGraphMatchedFpm.php';
			$this->matchedProcesses = wdGraphStartMatchedFpm( $this->state, $this->origin, $matchedParallel );
			if ( $matchedParallel ) {
				// One real socket and four FPM workers; nginx/FPM schedule the queue.
				$this->matchedOrigins = array_fill( 0, 4, $this->origin );
			}
			return;
		}
		$this->process = $this->spawnHttpServer( $this->origin, $matchedParallel );
		if ( !$matchedParallel ) { return; }
		$this->matchedOrigins = [ $this->origin ];
		// PHP's shared CLI listening socket can assign every connection to
		// one process. Use four independent loopback listeners and the same
		// canonical Host, database, cache namespace and fixture settings.
		// Round-robin dispatch models a pool without timing a synthetic gate.
		try {
			for ( $i = 1; $i < 4; $i++ ) {
				$probe = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $error );
				check( is_resource( $probe ), 'Reserve private matched listener' );
				$origin = 'http://' . stream_socket_get_name( $probe, false );
				fclose( $probe );
				$this->matchedOrigins[] = $origin;
				$this->matchedProcesses[] = $this->spawnHttpServer( $origin, true );
			}
		} catch ( \Throwable $e ) {
			$this->stopServer();
			throw $e;
		}
	}

	private function spawnHttpServer( string $origin, bool $matchedParallel ) {
		$address = substr( $origin, strlen( 'http://' ) );
		$command = [ PHP_BINARY, '-d', 'opcache.enable_cli=0',
			'-d', 'output_buffering=0', '-d', 'zlib.output_compression=0',
			'-S', $address, '-t', $this->state . '/docroot', __DIR__ . '/argumentGraphHttpRouter.php' ];
		$environment = array_merge( getenv(), [ 'WD_GRAPH_HTTP_STATE' => $this->state ] );
		unset( $environment['PHP_CLI_SERVER_WORKERS'], $environment['WD_GRAPH_MATCHED_HTTP_PARALLEL'] );
		if ( $matchedParallel ) {
			check( getenv( 'CI' ) === 'true' && getenv( 'GITHUB_ACTIONS' ) === 'true' &&
				getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) === '1', 'Guarded disposable multiprocess HTTP server' );
			$environment['WD_GRAPH_MATCHED_HTTP_PARALLEL'] = '1';
		}
		$process = proc_open( $command,
			[ [ 'pipe', 'r' ], [ 'file', $this->state . '/server.log', 'a' ],
				[ 'file', $this->state . '/server.log', 'a' ] ], $pipes, null, $environment );
		if ( !is_resource( $process ) ) { throw new RuntimeException( 'Cannot start HTTP lab' ); }
		fclose( $pipes[0] );
		for ( $i = 0; $i < 100; $i++ ) {
			if ( !proc_get_status( $process )['running'] ) { break; }
			$ready = @file_get_contents( $origin . '/ready', false, stream_context_create( [
				'http' => [ 'timeout' => 0.3, 'follow_location' => 0, 'ignore_errors' => true ],
			] ) );
			if ( $ready === 'WD_GRAPH_HTTP_READY' ) { return $process; }
			usleep( 50000 );
		}
		proc_terminate( $process );
		proc_close( $process );
		throw new RuntimeException( 'Loopback fixture did not start' );
	}

	public function setFlag( string $flag, bool $enabled ): void {
		if ( !in_array( $flag, [ 'deny-parent', 'disable-html', 'rotate-domain', 'veto-output', 'veto-eligibility', 'veto-messages', 'elapsed-parser-deadline', 'allow-reading-cookies', 'shared-reading', 'reading-private-transform', 'vary-reading-cookie', 'vary-chronology-cookie', 'chronology-cold', 'chronology-extra-cookie', 'chronology-fake-cookie', 'chronology-body-marker', 'chronology-external-cluster', 'late-profile-hint', 'editorial-links', 'editorial-links-retention', 'semantic-cache', 'production-relation-profile' ], true ) ) {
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
	 * Comparable full responses, not a browser/LCP test. Every case/skin
	 * gets an isolated PHP process and previously unused app cache prefix
	 * and directory. The first request is measured separately; database
	 * pages and OS files may still be warm in both modes.
	 */
	public function benchmarkCompletePage( string $title, string|array $parents, string $mode,
		string $case = 'single', array $excluded = [] ): void {
		check( in_array( $mode, [ 'native-v4', 'historical-smw' ], true ) &&
			in_array( $case, [ 'single', 'transitive', 'stress', 'public' ], true ) &&
			getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) === '1', 'Known isolated comparison mode/case' );
		$required = (array)$parents;
		$absent = [ 'wk-graph-navigation-unavailable', ...$excluded ];
		$configPath = $this->state . '/config.json';
		$original = file_get_contents( $configPath );
		check( is_string( $original ), 'Actual disposable configuration' );
		$config = json_decode( $original, true, 512, JSON_THROW_ON_ERROR );
		$backends = getenv( 'WD_PARENT_NAV_REDIS_SOCKET' ) === false ? [ 'none/sql' ] : [ 'none/sql', 'redis' ];
		// Counterbalance order across FR/EN, direct/transitive and the two
		// engines, on the same runner, using the very same fixture database.
		if ( ( (int)( $this->language === 'en' ) + (int)( $case === 'transitive' ) +
			(int)( $mode === 'historical-smw' ) ) % 2 ) {
			$backends = array_reverse( $backends );
		}
		try {
			foreach ( $backends as $backend ) {
				$samples = $cold = $redisLookups = [];
				foreach ( [ 'vector', 'minerva' ] as $skin ) {
					$this->stopServer();
					$key = $case . '-' . $skin . '-' . str_replace( '/', '-', $backend );
					check( mkdir( $this->state . '/cache-matched-' . $key, 0700 ),
						'Previously unused private application cache directory' );
					$config['fixture_matched_http_cache'] = $key;
					check( file_put_contents( $configPath, json_encode( $config, JSON_THROW_ON_ERROR ) ) !== false,
						'Select exact fresh cache namespace' );
					$this->startServer();
					$beforeLookups = $this->matchedRedisLookups();
					// Keep the original first ten requests. Measure a separate
					// fixed window after them, without selecting the fastest runs.
					$warmup = $warm = [];
					for ( $i = 0; $i <= 18; $i++ ) {
						$response = $this->request( $title, $skin );
						$this->content( $response, $required, $absent );
						check( $response['cache'] !== 'HIT', 'Comparison does not use native full HTML replay' );
						check( !isset( $response['headers']['x-response-substitute'] ) &&
							!isset( $response['headers']['x-database-lagged'] ), 'Complete normal response' );
						$sample = end( $this->measurements );
						if ( $i === 0 ) {
							$cold[] = $sample;
						} elseif ( $i <= 9 ) {
							$warmup[] = $sample['milliseconds'];
						} else {
							$warm[] = $sample['milliseconds'];
							$samples[] = $sample;
						}
					}
					sort( $warm, SORT_NUMERIC );
					echo 'WD_GRAPH_MATCHED_SKIN=' . json_encode( [
						'language' => $this->language, 'mode' => $mode, 'case' => $case, 'skin' => $skin,
						'cache_backend' => $backend, 'first_ms' => end( $cold )['milliseconds'],
						'warmup_ms' => $warmup, 'warm_median_ms' => $warm[4],
					], JSON_THROW_ON_ERROR ) . "\n";
					$this->stopServer();
					$this->startServer( true );
					$this->benchmarkParallelPage( $title, $skin, $required, $mode, $case, $backend, $absent );
					if ( $beforeLookups !== null ) {
						$redisLookups[$skin] = $this->matchedRedisLookups() - $beforeLookups;
						check( $backend === 'redis' ? $redisLookups[$skin] > 0 : $redisLookups[$skin] === 0,
							'Redis key lookup counters match the selected backend' );
					}
				}
				echo 'WD_GRAPH_MATCHED_HTTP=' . json_encode( [ 'language' => $this->language,
					'mode' => $mode, 'case' => $case, 'full_html_cache' => false,
					'fresh_process_and_application_cache' => true, 'database_cold' => false,
					'cache_backend' => $backend, 'backend_order' => $backends,
					'server' => getenv( 'WD_GRAPH_MATCHED_FPM' ) === '1' ? 'nginx-php-fpm-opcache' : 'php-cli',
					'redis_key_lookups' => $redisLookups, 'cold_samples' => $cold, 'samples' => $samples ],
					JSON_THROW_ON_ERROR ) . "\n";
			}
		} finally {
			$this->stopServer();
			check( file_put_contents( $configPath, $original ) !== false, 'Restore ordinary private lab settings' );
			$this->startServer();
		}
	}

	/** Observe only counters of the private matched Redis container, not keys. */
	private function matchedRedisLookups(): ?int {
		$socket = getenv( 'WD_PARENT_NAV_REDIS_SOCKET' );
		if ( $socket === false ) { return null; }
		check( preg_match( '~^/tmp/wd-parent-redis-[a-zA-Z0-9]{8}/redis\\.sock$~D', $socket ) === 1 &&
			!is_link( $socket ) && filetype( $socket ) === 'socket', 'Private Redis counter socket' );
		$redis = new \Redis();
		check( $redis->connect( $socket ), 'Private Redis reachable' );
		try {
			$stats = $redis->info( 'stats' );
			check( isset( $stats['keyspace_hits'], $stats['keyspace_misses'] ), 'Private key lookup counters' );
			return (int)$stats['keyspace_hits'] + (int)$stats['keyspace_misses'];
		} finally { $redis->close(); }
	}

	/**
	 * Same completed, warm-cache views as the serial comparison, but issue
	 * real simultaneous loopback connections to distinct PHP workers.
	 * Measured bursts are not representative production traffic or FPM.
	 */
	private function benchmarkParallelPage( string $title, string $skin, array $required,
		string $mode, string $case, string $backend, array $absent ): void {
		$canonical = \MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey();
		$pathAndQuery = '/index.php?title=' . wfUrlencode( $canonical );
		$host = substr( $this->origin, strlen( 'http://' ) );
		same( 4, count( $this->matchedOrigins ), 'Four client dispatch slots' );
		$ua = $skin === 'minerva'
			? 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36'
			: VectorCacheEligibility::REVIEWED_DESKTOP_UA;
		$path = $this->state . '/matched-parallel.jsonl';
		if ( is_file( $path ) ) { unlink( $path ); }
		$results = [];
		// Preserve the first four-worker burst and the historical first pair.
		// Account for extra warmup separately before measuring 10/20/40 requests.
		foreach ( [ 'startup' => [ 4, 1 ], 'probe' => [ 2, 1 ], 'warmup' => [ 4, 4 ],
			2 => [ 2, 5 ], 4 => [ 4, 5 ], 8 => [ 8, 5 ] ] as $phase => [ $clients, $rounds ] ) {
			$samples = $bursts = [];
			$workers = [];
			$overlap = 0;
			for ( $round = 0; $round < $rounds; $round++ ) {
				$multi = curl_multi_init();
				$handles = $headers = $completed = $ids = [];
				$start = hrtime( true );
				try {
					for ( $i = 0; $i < $clients; $i++ ) {
						$id = "$case-$skin-$phase-$round-$i";
						$ids[] = $id;
						$headers[$id] = [];
						$h = curl_init( $this->matchedOrigins[( $i + $round ) % 4] . $pathAndQuery );
						check( $h !== false, 'Loopback curl handle' );
						curl_setopt_array( $h, [
							CURLOPT_RETURNTRANSFER => true, CURLOPT_FOLLOWLOCATION => false,
							CURLOPT_TIMEOUT => 30, CURLOPT_CONNECTTIMEOUT => 5,
							CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
							CURLOPT_PROXY => '', CURLOPT_FRESH_CONNECT => true,
							CURLOPT_FORBID_REUSE => true,
							CURLOPT_HTTPHEADER => [ 'User-Agent: ' . $ua, 'Accept-Encoding: identity',
								'Accept-Language: ' . $this->language, 'Host: ' . $host, 'X-WD-Lab-Request: ' . $id ],
							CURLOPT_HEADERFUNCTION => static function ( $handle, string $line ) use ( &$headers, $id ): int {
								if ( str_contains( $line, ':' ) ) {
									[ $name, $value ] = explode( ':', $line, 2 );
									$headers[$id][strtolower( $name )][] = trim( $value );
								}
								return strlen( $line );
							},
						] );
						$handles[$id] = $h;
						same( CURLM_OK, curl_multi_add_handle( $multi, $h ), 'Queue concurrent client' );
					}
					do {
						$status = curl_multi_exec( $multi, $running );
						same( CURLM_OK, $status, 'Real concurrent HTTP transport' );
						while ( $message = curl_multi_info_read( $multi ) ) {
							$completed[spl_object_id( $message['handle'] )] = $message['result'];
						}
						if ( $running && curl_multi_select( $multi, 1.0 ) === -1 ) { usleep( 1000 ); }
					} while ( $running );
					$bursts[] = ( hrtime( true ) - $start ) / 1e6;
					foreach ( $handles as $id => $h ) {
						same( CURLE_OK, $completed[spl_object_id( $h )] ?? null, 'Completed real concurrent response' );
						same( 200, curl_getinfo( $h, CURLINFO_RESPONSE_CODE ), 'Concurrent HTTP 200' );
						$body = curl_multi_getcontent( $h );
						check( is_string( $body ) && str_contains( $body, 'skin-' . $skin ) &&
							!str_contains( $body, 'WD_STALE_LEGACY_HTML_SENTINEL' ), 'Actual complete skin HTML' );
						$this->content( [ 'body' => $body ], $required, $absent );
						check( ( $headers[$id]['x-wikidebates-graph-html-cache'][0] ?? '' ) !== 'HIT' &&
							!isset( $headers[$id]['x-minerva-file-cache'] ) &&
							!isset( $headers[$id]['x-response-substitute'] ) &&
							!isset( $headers[$id]['x-database-lagged'] ), 'No replay or substituted concurrent response' );
						$samples[$id] = [
							'ms' => curl_getinfo( $h, CURLINFO_TOTAL_TIME ) * 1000,
							'ttfb_ms' => curl_getinfo( $h, CURLINFO_STARTTRANSFER_TIME ) * 1000,
						];
					}
				} finally {
					foreach ( $handles as $h ) { curl_multi_remove_handle( $multi, $h ); }
					curl_multi_close( $multi );
				}
				$observed = [];
				// The first server shutdown callback can finish just after the
				// client receives its last byte. Wait only for this lab receipt.
				for ( $attempt = 0; $attempt < 100; $attempt++ ) {
					$observed = [];
					foreach ( is_file( $path ) ? file( $path, FILE_IGNORE_NEW_LINES ) : [] as $line ) {
						$row = json_decode( $line, true );
						if ( is_array( $row ) && in_array( $row['id'], $ids, true ) ) {
							check( !isset( $observed[$row['id']] ), 'Unique observed request' );
							$observed[$row['id']] = $row;
						}
					}
					if ( count( $observed ) === $clients ) { break; }
					usleep( 10000 );
				}
				same( $clients, count( $observed ), 'Actual worker receipts for every client' );
				foreach ( $observed as $id => $row ) {
					$workers[$row['pid']] = true;
					$samples[$id]['cpu_ms'] = $row['cpu_us'] / 1000;
					$samples[$id]['server_ms'] = ( $row['end_ns'] - $row['start_ns'] ) / 1e6;
					foreach ( $observed as $peer ) {
						if ( $row['pid'] !== $peer['pid'] && $row['start_ns'] < $peer['end_ns'] &&
							$peer['start_ns'] < $row['end_ns'] ) {
							$overlap++;
							break;
						}
					}
				}
			}
			check( count( $workers ) >= 2 && $overlap > 0,
				"Actual application work overlapped on distinct workers: $mode/$case/$skin/$phase" .
				' workers=' . count( $workers ) . ' overlap=' . $overlap );
			$quantile = static function ( array $values, float $p ): float {
				sort( $values, SORT_NUMERIC );
				return round( $values[(int)ceil( count( $values ) * $p ) - 1], 3 );
			};
			$metrics = [];
			foreach ( [ 'ms', 'ttfb_ms', 'cpu_ms', 'server_ms' ] as $key ) {
				$values = array_column( $samples, $key );
				$metrics[$key] = [ 'p50' => $quantile( $values, .5 ), 'p95' => $quantile( $values, .95 ),
					'max' => round( max( $values ), 3 ) ];
			}
			$result = [
				'clients' => $clients, 'requests' => count( $samples ), 'workers_observed' => count( $workers ),
				'overlapping_requests' => $overlap, 'burst_wall_ms' => $bursts,
				'throughput_per_second' => round( count( $samples ) * 1000 / array_sum( $bursts ), 3 ),
				'metrics' => $metrics, 'samples' => array_values( $samples ),
			];
			$results[$phase] = $result;
		}
		echo 'WD_GRAPH_MATCHED_HTTP_PARALLEL=' . json_encode( [
			'language' => $this->language, 'mode' => $mode, 'case' => $case, 'skin' => $skin,
			'full_html_cache' => false, 'warm_application_cache' => true,
			'cache_backend' => $backend,
			'server' => getenv( 'WD_GRAPH_MATCHED_FPM' ) === '1' ? 'nginx-php-fpm-opcache' : 'php-cli-independent-listeners',
			'configured_workers' => 4,
			'configured_cli_workers' => getenv( 'WD_GRAPH_MATCHED_FPM' ) === '1' ? null : 4,
			'cpu_boundary' => 'router-to-first-shutdown-callback',
			'startup' => $results['startup'], 'probe' => $results['probe'], 'warmup' => $results['warmup'],
			'levels' => [ $results[2], $results[4], $results[8] ],
		], JSON_THROW_ON_ERROR ) . "\n";
	}

	/** Sample actual previously published HTML, not only a proof helper. */
	public function semanticReplay( string $title, string $parent, bool $expected,
		?callable $refresh = null ): void {
		$samples = [];
		foreach ( [ 'vector', 'minerva' ] as $skin ) {
			for ( $i = 0; $i < 3; $i++ ) {
				if ( $refresh !== null ) { $refresh(); }
				$before = $this->renderCount();
				$response = $this->request( $title, $skin );
				// The last committed parent may still be visible during repair,
				// but it must come from a fresh private render, not old HTML.
				$this->content( $response, [ $parent ], [ 'wk-graph-navigation-unavailable' ] );
				if ( $expected ) {
					same( 'HIT', $response['cache'], 'Unchanged relation uses actual existing HTML' );
					same( $before, $this->renderCount(), 'No full skin render for unchanged relation' );
					$this->transport( $response );
				} else {
					check( !in_array( $response['cache'], [ 'HIT', 'MISS' ], true ),
						'Last committed graph is never shared HTML during repair' );
					check( $this->renderCount() > $before, 'Changed relation is rendered afresh' );
				}
				$samples[] = end( $this->measurements );
			}
		}
		echo 'WD_GRAPH_SEMANTIC_HTTP=' . json_encode( [ 'language' => $this->language,
			'expected_replay' => $expected, 'samples' => $samples ], JSON_THROW_ON_ERROR ) . "\n";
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

	/** Run the real CLI entrypoint, with the same renderer configuration. */
	private function profileMaintenance( array $arguments ): string {
		$log = $this->state . '/maintenance-' . bin2hex( random_bytes( 8 ) ) . '.log';
		$process = proc_open( [ PHP_BINARY, __DIR__ . '/argumentGraphHttpMaintenance.php', ...$arguments ],
			[ [ 'pipe', 'r' ], [ 'file', $log, 'w' ], [ 'file', $log, 'a' ] ], $pipes, null,
			array_merge( getenv(), [ 'WD_GRAPH_HTTP_STATE' => $this->state ] ) );
		check( is_resource( $process ), 'Independent maintenance process started' );
		fclose( $pipes[0] );
		$deadline = hrtime( true ) + 45000000000;
		do {
			$status = proc_get_status( $process );
			if ( !$status['running'] ) { break; }
			usleep( 20000 );
		} while ( hrtime( true ) < $deadline );
		if ( $status['running'] ) {
			proc_terminate( $process, 9 );
			proc_close( $process );
			throw new RuntimeException( 'Disposable maintenance process exceeded 45 seconds' );
		}
		$exit = $status['exitcode'];
		proc_close( $process );
		$text = file_get_contents( $log );
		check( is_string( $text ) && $exit === 0, 'Actual maintenance exit ' . $exit . ': ' . $text );
		return $text;
	}

	/**
	 * Independent real supervisor, CLI children and HTTP origin. Hold one
	 * in-flight render across a committed relation removal; resume only
	 * after repair and certification. The governor uses actual CI resources.
	 */
	public function probeReviewedParallel(string $argument, string $healthTitle,
		string $remainingParent, string $removedParent, callable $renew, callable $mutate,
		callable $repair, callable $mutateAgain): void {
		$cfg = json_decode(file_get_contents($this->state . '/config.json'), true, 32, JSON_THROW_ON_ERROR);
		$wiki = \MediaWiki\WikiMap\WikiMap::getCurrentWikiId();
		same($cfg['database'], $wiki, 'Isolated CLI wiki matches the MariaDB fixture');
		$title = \MediaWiki\Title\Title::newFromText($argument);
		$id = (int)$title->getArticleID();
		$rev = (int)$title->getLatestRevID();
		check($id > 1 && $rev > 0, 'Actual queued target identity');
		$queue = new \MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue(dirname($this->state), $wiki);
		$journal = new \MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillJournal($queue, $wiki);
		$failures = new \MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFailures($queue);
		check($journal->snapshot() === null, 'Independent parallel fixture starts without a checkpoint');
		// Isolate the target from initial test-page creation events.
		foreach ($queue->pending(10000) as $record) {
			check($queue->acknowledge($record['pageId'], $record['revisionId'],
				$record['generation'] ?? null), 'Clear only disposable fixture edit event');
		}
		check($queue->enqueue($id, $rev), 'Queue the target actual revision');
		$queue->saveDailyCursor($id - 1);
		$initialRecord = $queue->current($id);
		$epoch = $renew();
		check(is_int($epoch) && $epoch > 0, 'Clean initial generation');
		$this->request($healthTitle, 'vector');

		$ini = $this->state . '/parallel-ini';
		check(mkdir($ini, 0700), 'Private descendant PHP ini directory');
		file_put_contents($ini . '/99-wd-parallel.ini',
			'auto_prepend_file=' . __DIR__ . '/argumentGraphParallelBootstrap.php' . "\n");
		$env = array_merge(getenv(), [
			'WD_GRAPH_HTTP_STATE' => $this->state,
			'WD_TEST_REVIEWED_PARALLEL' => '1',
			'PHP_INI_SCAN_DIR' => (getenv('PHP_INI_SCAN_DIR') ?: '') . ':' . $ini
		]);
		unset($env['WD_FARM_DEPLOY_LOCK_MODE'], $env['WD_FARM_DEPLOY_LOCK_FD']);
		$command = [PHP_BINARY, $cfg['install'] . '/maintenance/run.php'];
		$deploymentDirectory = $this->state . '/scheduled-deployment-lock';
		$spawn = static function (string $name, array $args, ?string $targetWiki = null,
			bool $shared = false) use ($command, $env, $wiki, $cfg, $deploymentDirectory): array {
			$log = $env['WD_GRAPH_HTTP_STATE'] . '/parallel-' . $name . '.log';
			$argv = [...$command, ...$args, '--wiki=' . ($targetWiki ?? $wiki)];
			if ($shared) {
				check(($cfg['dual_wiki'] ?? false) === true &&
					is_dir($deploymentDirectory) && !is_link($deploymentDirectory),
					'Shared deployment helper is restricted to the private named fixture');
				$helper = $cfg['install'] . '/maintenance/withFarmDeploymentLock.py';
				check(is_file($helper), 'Use the actual pinned Farm deployment helper');
				// Exercise the real helper and its inherited descriptor, but
				// use only the disposable directory, not the production CLI.
				$argv = ['/usr/bin/python3', '-B', '-c',
					'import runpy,sys; from pathlib import Path; module=runpy.run_path(sys.argv[1]); sys.exit(module["run_locked"](Path(sys.argv[2]),sys.argv[3:],True,0))',
					$helper, $deploymentDirectory, ...$argv];
			}
			$p = proc_open($argv,
				[['file', '/dev/null', 'r'], ['file', $log, 'w'], ['file', $log, 'a']],
				$pipes, null, $env);
			check(is_resource($p), 'Independent parallel ' . $name . ' process started');
			return [$p, $log];
		};
		$collect = static function (array &$child, int $seconds = 45): array {
			$deadline = hrtime(true) + $seconds * 1000000000;
			do {
				$status = proc_get_status($child[0]);
				if (!$status['running']) { break; }
				usleep(20000);
			} while (hrtime(true) < $deadline);
			check(!$status['running'], 'Independent parallel process did not drain: ' .
				substr((string)file_get_contents($child[1]), -2500));
			$exit = $status['exitcode'];
			proc_close($child[0]);
			$child[0] = null;
			return [$exit, (string)file_get_contents($child[1])];
		};
		$options = ['Wikidebates:prepareParallelCaches', '--execute', '--reviewed-graph',
			'--workers=3', '--minerva-devices=android,iphone', '--minerva-delay-ms=250',
			'--max-load=4', '--reserve-mb=2048', '--max-health-ms=2500', '--max-db-ms=500',
			'--max-seconds=600', '--health-title=' . $healthTitle];
		$target = $this->state . '/parallel-render-target';
		$entered = $this->state . '/parallel-render-entered';
		$release = $this->state . '/parallel-render-release';
		file_put_contents($target, $title->getPrefixedDBkey());
		$children = [];
		try {
			$children['first'] = $spawn('first', $options);
			$deadline = hrtime(true) + 60000000000;
			do {
				clearstatcache(true, $entered);
				if (is_file($entered) || !proc_get_status($children['first'][0])['running']) { break; }
				usleep(20000);
			} while (hrtime(true) < $deadline);
			check(is_file($entered), 'Actual anonymous render reached barrier (real governor): ' .
				substr((string)file_get_contents($children['first'][1]), -4000));
			$before = $journal->snapshot();
			check($before !== null && $before['state'] === 'running' &&
				$before['desired_workers'] >= 2 && !$before['stop_requested'],
				'Supervisor granted real queue and scan permits');
			same($initialRecord, $queue->current($id), 'In-flight page is not acknowledged');
			same($epoch, $renew(), 'Lease renewal keeps the real in-flight generation');
			$children['collision'] = $spawn('collision', [
				'Wikidebates:prepareDailyCaches', '--execute', '--limit=1',
				'--queue-limit=0', '--minerva-delay-ms=250', '--max-seconds=480', '--json'
			]);
			[$collisionExit, $collisionLog] = $collect($children['collision'], 8);
			$collisionReason = ($cfg['dual_wiki'] ?? false) ?
				'Farm preparation gate busy' : 'Another preparation worker owns the wiki lock';
			check($collisionExit !== 0 && str_contains($collisionLog, $collisionReason),
				'Ordinary worker is excluded by real supervisor lock');
			$mutate();
			touch($release);
			[$exit, $log] = $collect($children['first']);
			$paused = $journal->snapshot();
			check($exit === 0 && $paused['state'] === 'paused' &&
				$paused['pause_reason'] === 'graph-deferred' && $paused['desired_workers'] === 0 &&
				$paused['last_failure'] === null && $paused['stop_requested'],
				'Real supervisor collects graph-deferred children and pauses: ' . substr($log, -4000));
			same($before['metrics']['deferred'], $paused['metrics']['deferred'],
				'Graph pause does not consume page deferral budget');
			same($id - 1, $paused['lanes'][0]['after'], 'Interrupted page frontier did not advance');
			same($id - 1, $queue->dailyCursor(), 'Historical daily cursor preserved');
			check($queue->current($id) !== null, 'Interrupted target remains durably queued');
			check(!array_filter($failures->summary()['recent'],
				static fn(array $f): bool => $f['page_id'] === $id), 'Graph pause is not a target page error');
			$children['closed'] = $spawn('closed', $options);
			[$closedExit, $closedLog] = $collect($children['closed'], 12);
			check($closedExit === 0 && str_contains($closedLog, '"state":"graph-deferred"') &&
				$journal->snapshot() === $paused, 'Dirty graph refuses new session without changing checkpoint');
			$this->uncachedSnapshot($argument, [$remainingParent, $removedParent]);

			$newEpoch = $repair();
			check(is_int($newEpoch) && $newEpoch > $epoch, 'Real edited graph has a new sealed generation');
			$children['resume'] = $spawn('resume', $options);
			[$resumeExit, $resumeLog] = $collect($children['resume'], 100);
			$done = $journal->snapshot();
			check($resumeExit === 0 && $done['state'] === 'complete' &&
				$done['run_id'] !== $paused['run_id'] &&
				$done['metrics']['completed'] > $paused['metrics']['completed'] &&
				$done['metrics']['cache_created'] > 0 &&
				$done['metrics']['deferred'] === $paused['metrics']['deferred'] &&
				$done['last_failure'] === null && $queue->dailyCursor() === 0 &&
				$queue->current($id) === null, 'Resumed real workers complete the same lanes and queue: ' .
					substr($resumeLog, -4000));
			check(!isset($done['historical_scope']), 'Ordinary reviewed history retains all namespaces');
			// Check the actual files through independent ordinary requests
			// before issuing any new prewarm that could fill a missing entry.
			$renderCount = $this->renderCount();
			foreach ([
				['vector', VectorCacheEligibility::REVIEWED_DESKTOP_UA],
				['minerva', 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36'],
				['minerva', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1']
			] as [$skin, $ua]) {
				$r = $this->request($argument, $skin, [], [], $ua, $this->language);
				same('HIT', $r['cache'], 'Resumed actual canonical ' . $skin . ' HIT');
				$this->content($r, [$remainingParent], [$removedParent, 'wk-graph-navigation-unavailable']);
			}
			$this->assertReading($argument, 'already-valid', 'fragment-cache');
			$vector = $this->profileMaintenance(['Wikidebates:prepareVectorViewCache', '--page-id=' . $id, '--json']);
			check(preg_match('/"state"\s*:\s*"LOCAL_HIT"/', $vector), 'Resumed Vector CLI local admission');
			foreach (['android', 'iphone'] as $device) {
				$mobile = $this->profileMaintenance(['MinervaFileCache:prewarm', '--page-id=' . $id,
					'--device=' . $device, '--skip-valid']);
				check(preg_match('/"LOCAL_HIT"\s*:\s*1\b/', $mobile), 'Resumed Minerva CLI local admission');
			}
			same($renderCount, $this->renderCount(), 'All post-resume admission checks avoid new renders');
			// The production producer reuses these pinned validators. Exercise
			// its actual aggregate sample against the admitted fixture before
			// another trial or HTTP request can change the observed files.
			$coverageFence = \MediaWiki\Extension\Wikidebates\Reading\GraphPreparationWindow::capture();
			check($coverageFence !== null, 'Coverage fixture has a clean graph');
			// The parent uses a graph-only config; load the exact same extensions,
			// origins and cache directories as the independent CLI renderers.
			$coverage = json_decode($this->profileMaintenance(['coverage']), true, 32, JSON_THROW_ON_ERROR);
			check(is_array($coverage), 'Independent CLI coverage report');
			check($coverage['complete'] === true && $coverage['groups']['arguments']['joint']['all-admitted'] > 0,
				'Actual coverage sample observes the fully admitted fixture argument');
			foreach ($coverage['groups'] as $group) {
				same($group['selected'], $group['checked'] + $group['excluded_or_changed'],
					'Coverage sample accounts for every selected page');
				same($group['checked'], array_sum($group['joint']), 'Actual paired observations account for every checked page');
			}
			same($coverageFence, \MediaWiki\Extension\Wikidebates\Reading\GraphPreparationWindow::capture(),
				'Coverage sample preserves the clean graph generation');
			same($done, $journal->snapshot(), 'Coverage sample does not change the durable checkpoint');
			same($renderCount, $this->renderCount(), 'Coverage sample does not issue new renders');
			// A second explicitly requested, disposable trial reuses the real
			// supervisor and leaves the ordinary cursor to the daily command.
			$queue->saveDailyCursor($id - 1);
			$children['trial'] = $spawn('trial', [...$options, '--trial', '--new-cycle']);
			[$trialExit, $trialLog] = $collect($children['trial'], 100);
			$trial = $journal->snapshot();
			check($trialExit === 0 && $trial['state'] === 'trial-ended' &&
				$trial['trial'] === true && $trial['trial_end_reason'] === 'range-exhausted' &&
				$trial['last_failure'] === null && $queue->dailyCursor() === $id - 1,
				'Actual collected trial preserves ordinary cursor: ' . substr($trialLog, -3000));
			// Validate real stdout collection, not just the pure telemetry fixture.
			$assertMeasurements = static function (string $log, array $checkpoint, string $label) use ($spawn, $collect): void {
				$reports = [];
				$samples = [];
				foreach (explode("\n", $log) as $line) {
					if (!str_starts_with($line, '{"type":"wikidebates-parallel-backfill",')) { continue; }
					$row = json_decode($line, true);
					if (is_array($row) && ($row['mode'] ?? null) === 'execute') { $reports[] = $row; }
					if (is_array($row) && ($row['mode'] ?? null) === 'resources') { $samples[] = $row; }
				}
				check(count($reports) === 1, 'Expected exactly one collected supervisor report');
				$fingerprint = hash('sha256', 'wikidebates-trial-session:' . $checkpoint['run_id']);
				same($fingerprint, $reports[0]['trial_session_fingerprint'] ?? null, 'Collected report binds to journal session');
				same($checkpoint['historical_scope'] ?? 'all', $reports[0]['historical_scope'] ?? null,
					'Collected report identifies actual historical scope');
				check(count($samples) > 0, 'Actual trial has resource samples');
				same(count($samples), $reports[0]['trial_resource_measurements']['samples'] ?? null, 'Actual sample count matches final');
				foreach ($samples as $index => $sample) {
					same($fingerprint, $sample['trial_session_fingerprint'] ?? null, 'Resource sample binds to journal session');
					same($index + 1, $sample['trial_sample_index'] ?? null, 'Actual sample sequence');
				}
				$statusChild = $spawn($label . '-status', ['Wikidebates:prepareParallelCaches', '--status']);
				[$statusExit, $statusLog] = $collect($statusChild, 12);
				$status = json_decode(trim($statusLog), true);
				check($statusExit === 0 && is_array($status) && ($status['mode'] ?? null) === 'status' &&
					($status['checkpoint']['trial_session_fingerprint'] ?? null) === $fingerprint &&
					!array_key_exists('run_id', $status['checkpoint']), 'Independent status binds the trial without exposing private run ID');
				same($checkpoint['historical_scope'] ?? 'all', $status['checkpoint']['historical_scope'] ?? 'all',
					'Independent status confirms persisted historical scope');
				$m = $reports[0]['page_measurements'] ?? null;
				check(is_array($m) && $m['status'] === 'reconciled' &&
					$m['scope'] === 'supervisor-session', 'Real per-page observations reconcile: ' .
					substr($log, -3000));
				foreach (['completed', 'skipped', 'deferred', 'queue_acknowledged'] as $key) {
					same($checkpoint['metrics'][$key], $m['operations'][$key], 'Real observation counter ' . $key);
				}
				$historical = $checkpoint['metrics']['completed'] + $checkpoint['metrics']['skipped'] +
					$checkpoint['metrics']['deferred'];
				check($historical > 0 && $m['unique_historical_pages'] === $historical &&
					$m['unique_prepared_pages'] > 0 &&
					$m['unique_processed_pages'] === $historical + $m['unique_direct_queue_pages'] -
						$m['unique_both_sources'],
					'Actual historical and direct-edit pages are measured separately and deduplicated');
			};
			$assertMeasurements($trialLog, $trial, 'trial');

			// Keep the ordinary cursor nonzero while exercising the full ID
			// range. Stop after real progress rather than require an entire
			// extra rendering campaign from every CI run.
			// The real corpus has templates before the main-page IDs and project
			// pages after them. Require both witnesses so an accidentally
			// all-namespace query or upper bound cannot pass this fixture.
			$scopeDb = \MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
			$mainHighest = (int)$scopeDb->selectField('page', 'MAX(page_id)',
				['page_namespace' => NS_MAIN, 'page_is_redirect' => 0], __METHOD__);
			$technicalInside = (int)$scopeDb->newSelectQueryBuilder()->select('COUNT(*)')->from('page')
				->where(['page_is_redirect' => 0, $scopeDb->expr('page_namespace', '!=', NS_MAIN),
					$scopeDb->expr('page_id', '<=', $mainHighest)])
				->caller(__METHOD__)->fetchField();
			$allHighest = (int)$scopeDb->selectField('page', 'MAX(page_id)', ['page_is_redirect' => 0], __METHOD__);
			check($technicalInside > 0 && $allHighest > $mainHighest,
				'Actual non-main witnesses inside and above scoped historical range');
			same($newEpoch, $renew(), 'Renew clean generation before full-range trial');
			$children['full-trial'] = $spawn('full-trial',
				[...$options, '--trial', '--full-sweep', '--new-cycle']);
			$deadline = hrtime(true) + 60000000000;
			do {
				$progress = $journal->snapshot();
				if ($progress['run_id'] !== $trial['run_id'] && $progress['state'] === 'running' &&
					$progress['lanes'][0]['after'] > 0 && $progress['metrics']['completed'] > 0) {
					$journal->stop();
					break;
				}
				if (!proc_get_status($children['full-trial'][0])['running']) { break; }
				usleep(20000);
			} while (hrtime(true) < $deadline);
			// A terminal stop is idempotent and cannot rewind the cursor.
			$progress = $journal->snapshot();
			if ($progress['run_id'] !== $trial['run_id'] && $progress['state'] === 'running') {
				$journal->stop();
			}
			[$fullExit, $fullLog] = $collect($children['full-trial'], 100);
			$full = $journal->snapshot();
			check($fullExit === 0 && $full['state'] === 'trial-ended' &&
				$full['run_id'] !== $trial['run_id'] && $full['trial'] === true &&
				$full['start_after'] === 0 && $full['trial_cursor_before'] === $id - 1 &&
				$full['historical_scope'] === 'main-v1' && $full['high_watermark'] === $mainHighest &&
				$full['cache_signature'] !== $trial['cache_signature'] &&
				$full['lanes'][0]['after'] > 0 && $full['metrics']['completed'] > 0 &&
				in_array($full['trial_end_reason'], ['range-exhausted', 'stop-requested'], true) &&
				$full['last_failure'] === null && $queue->dailyCursor() === $id - 1,
				'Actual full-range trial starts at zero and preserves ordinary cursor: ' . substr($fullLog, -3000));
			$assertMeasurements($fullLog, $full, 'full-trial');
			$children['ordinary-after-trial'] = $spawn('ordinary-after-trial', [
				'Wikidebates:prepareDailyCaches', '--execute', '--limit=1', '--queue-limit=0',
				'--max-seconds=600', '--minerva-delay-ms=250', '--json'
			]);
			[$ordinaryExit, $ordinaryLog] = $collect($children['ordinary-after-trial'], 30);
			check($ordinaryExit === 0 && $queue->dailyCursor() > $id - 1,
				'Actual ordinary scan resumes after collected trial: ' . substr($ordinaryLog, -3000));
			$durableReconstruction = false;
			$scheduledAdmission = false;
			if (($cfg['dual_wiki'] ?? false) === true) {
				// Exercise the real two-wiki admission, with no production
				// identity exception in the supervisor or farm gate.
				$ordinaryCursor = $queue->dailyCursor();
				check($ordinaryCursor > 0, 'Nonzero cursor before durable reconstruction');
				$rebuild = [...$options, '--regime=maintenance', '--active-workers=2', '--full-sweep'];
				$oldCheckpoint = $journal->snapshot();
				$mismatch = $this->state . '/peer-gate-mismatch';
				touch($mismatch);
				try {
					$children['rebuild-mismatch'] = $spawn('rebuild-mismatch', [...$rebuild, '--new-cycle']);
					[$badExit, $badLog] = $collect($children['rebuild-mismatch'], 25);
					check($badExit !== 0 && str_contains($badLog,
						'Both wikis must report the same private farm preparation workspace.'),
						'Real peer gate mismatch refuses admission: ' . substr($badLog, -3000));
					same($oldCheckpoint, $journal->snapshot(), 'Mismatch cannot change historical checkpoint');
					same($ordinaryCursor, $queue->dailyCursor(), 'Mismatch cannot change ordinary cursor');
				} finally {
					unlink($mismatch);
				}

				// Force one real cold render in the disposable cache domain.
				// Hold it at the existing barrier, then collect all children.
				$this->setFlag('rotate-domain', true);
				if (is_file($entered)) { unlink($entered); }
				if (is_file($release)) { unlink($release); }
				same($newEpoch, $renew(), 'Clean generation before durable reconstruction');
				$children['rebuild'] = $spawn('rebuild', [...$rebuild, '--new-cycle']);
				$deadline = hrtime(true) + 90000000000;
				do {
					clearstatcache(true, $entered);
					if (is_file($entered) || !proc_get_status($children['rebuild'][0])['running']) { break; }
					usleep(20000);
				} while (hrtime(true) < $deadline);
				check(is_file($entered), 'Durable reconstruction reached real HTTP barrier: ' .
					substr((string)file_get_contents($children['rebuild'][1]), -4000));
				$active = $journal->snapshot();
				check($active['state'] === 'running' && $active['start_after'] === 0 &&
					$active['reconstruction_cursor_before'] === $ordinaryCursor &&
					$active['historical_scope'] === 'main-v1' && $active['high_watermark'] === $mainHighest &&
					$active['run_id'] !== $oldCheckpoint['run_id'] &&
					!isset($active['trial']), 'Real full reconstruction owns independent historical range');

				// The empty disposable peer may still execute its ordinary
				// queue-only coordinator while the primary owns its gate.
				$peer = $this->language === 'fr' ? 'en' : 'fr';
				$peerQueue = new \MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue(
					dirname($this->state), $peer . 'wikidebates');
				check($peerQueue->pending(1) === [], 'Named peer fixture has no editorial work');
				$children['rebuild-peer'] = $spawn('rebuild-peer', [
					'Wikidebates:prepareDailyCaches', '--execute', '--queue-only', '--limit=1',
					'--queue-limit=1', '--max-seconds=480', '--minerva-delay-ms=250', '--json'
				], $peer);
				[$peerExit, $peerLog] = $collect($children['rebuild-peer'], 10);
				check($peerExit === 0, 'Real peer direct coordinator can coexist: ' . substr($peerLog, -3000));
				$peerReport = json_decode(trim($peerLog), true, 32, JSON_THROW_ON_ERROR);
				check(($peerReport['wiki'] ?? null) === $peer . 'wikidebates' &&
					($peerReport['mode'] ?? null) === 'execute' &&
					($peerReport['queue_processed'] ?? null) === 0 &&
					($peerReport['scan_processed'] ?? null) === 0,
					'Peer coordinator actually ran against its own empty disposable database');

				// A second real relation edit lands during a full reconstruction.
				// Unlike the strict historical trial, the same supervisor must
				// wait for certification and resume without resetting lanes.
				$mutateAgain();
				touch($release);
				$deadline = hrtime(true) + 20000000000;
				do {
					$waiting = $journal->snapshot();
					if ($waiting['desired_workers'] === 0 || !proc_get_status($children['rebuild'][0])['running']) { break; }
					usleep(20000);
				} while (hrtime(true) < $deadline);
				check($waiting['state'] === 'running' && !$waiting['stop_requested'] &&
					$waiting['run_id'] === $active['run_id'] && $waiting['desired_workers'] === 0,
					'Same real reconstruction waits while the graph is dirty');
				same($active['metrics']['deferred'], $waiting['metrics']['deferred'],
					'Graph interruption does not consume page deferral budget');
				$nextEpoch = $repair();
				check($nextEpoch > $newEpoch, 'Second committed edit has a new sealed generation');
				$newEpoch = $nextEpoch;
				$deadline = hrtime(true) + 60000000000;
				do {
					$recovered = $journal->snapshot();
					if ($recovered['metrics']['completed'] + $recovered['metrics']['skipped'] >
						$waiting['metrics']['completed'] + $waiting['metrics']['skipped'] ||
						!proc_get_status($children['rebuild'][0])['running']) { break; }
					usleep(20000);
				} while (hrtime(true) < $deadline);
				check($recovered['state'] === 'running' && $recovered['run_id'] === $active['run_id'] &&
					!$recovered['stop_requested'] &&
					$recovered['metrics']['completed'] + $recovered['metrics']['skipped'] >
						$waiting['metrics']['completed'] + $waiting['metrics']['skipped'],
					'Actual same supervisor progresses after the new certified epoch');
				$journal->stop();
				[$rebuildExit, $rebuildLog] = $collect($children['rebuild'], 100);
				$rebuildPaused = $journal->snapshot();
				check($rebuildExit === 0 && $rebuildPaused['state'] === 'paused' &&
					$rebuildPaused['run_id'] === $active['run_id'] &&
					$rebuildPaused['reconstruction_cursor_before'] === $ordinaryCursor &&
					$rebuildPaused['historical_scope'] === 'main-v1' &&
					$rebuildPaused['last_failure'] === null &&
					$rebuildPaused['stop_requested'] === true && $rebuildPaused['desired_workers'] === 0 &&
					$rebuildPaused['metrics']['completed'] + $rebuildPaused['metrics']['skipped'] > 0 &&
					$queue->dailyCursor() === $ordinaryCursor,
					'Real reconstruction clean stop keeps durable progress: ' . substr($rebuildLog, -4000));

				// The primary historical coordinator must not advance until
				// the reconstruction is finished, even after worker collection.
				$children['rebuild-daily-blocked'] = $spawn('rebuild-daily-blocked', [
					'Wikidebates:prepareDailyCaches', '--execute', '--limit=1', '--queue-limit=0',
					'--max-seconds=480', '--minerva-delay-ms=250', '--json'
				]);
				[$blockedExit, $blockedLog] = $collect($children['rebuild-daily-blocked'], 15);
				check($blockedExit !== 0 && str_contains($blockedLog, 'An unfinished parallel backfill exists'),
					'Own historical scan remains blocked after collected pause');
				same($rebuildPaused, $journal->snapshot(), 'Rejected ordinary scan does not change reconstruction');
				same($ordinaryCursor, $queue->dailyCursor(), 'Rejected ordinary scan leaves cursor intact');

				// Resume the same fixed ranges with a different permit ceiling,
				// without --new-cycle. Every scanned page is accounted for once.
				same($newEpoch, $renew(), 'Clean generation before durable resume');
				$resumeOptions = array_map(static fn(string $arg): string =>
					$arg === '--active-workers=2' ? '--active-workers=3' : $arg, $rebuild);
				$children['rebuild-resume'] = $spawn('rebuild-resume', $resumeOptions);
				[$rebuildResumeExit, $rebuildResumeLog] = $collect($children['rebuild-resume'], 180);
				$rebuildDone = $journal->snapshot();
				check($rebuildResumeExit === 0 && $rebuildDone['state'] === 'complete' &&
					$rebuildDone['run_id'] !== $rebuildPaused['run_id'] &&
					$rebuildDone['high_watermark'] === $rebuildPaused['high_watermark'] &&
					$rebuildDone['reconstruction_cursor_before'] === $ordinaryCursor &&
					$rebuildDone['historical_scope'] === 'main-v1' &&
					$rebuildDone['cache_signature'] === $rebuildPaused['cache_signature'] &&
					$rebuildDone['last_failure'] === null &&
					$queue->dailyCursor() === $ordinaryCursor,
					'Actual resumed reconstruction exhausts its original ranges without cursor reset: ' .
					substr($rebuildResumeLog, -4000));
				foreach ($rebuildPaused['lanes'] as $lane => $oldLane) {
					$finishedLane = $rebuildDone['lanes'][$lane];
					check($finishedLane['start'] === $oldLane['start'] &&
						$finishedLane['end'] === $oldLane['end'] && $finishedLane['done'],
						'Exact durable range geometry preserved through real resume');
				}
				$db = \MediaWiki\MediaWikiServices::getInstance()->getConnectionProvider()->getPrimaryDatabase();
				$expectedPages = (int)$db->newSelectQueryBuilder()->select('COUNT(*)')->from('page')
					->where(['page_namespace' => NS_MAIN, 'page_is_redirect' => 0, $db->expr('page_id', '>', 0),
						$db->expr('page_id', '<=', $rebuildDone['high_watermark'])])
					->caller(__METHOD__)->fetchField();
				$scanned = static fn(array $checkpoint): int => $checkpoint['metrics']['completed'] +
					$checkpoint['metrics']['skipped'] + $checkpoint['metrics']['deferred'];
				check($scanned($rebuildDone) === $expectedPages &&
					$scanned($rebuildDone) >= $scanned($rebuildPaused) && $expectedPages > 0,
					'Durable resumed sweep accounts once for every actual nonredirect main page, excluding technical witnesses');
				$durableReconstruction = true;

				// The production threshold intentionally exceeds this small
				// corpus. Test actual admission refusals rather than inventing
				// a positive coverage sample or weakening the CPU gate.
				check(mkdir($deploymentDirectory, 0700), 'Private deployment lock directory for scheduler');
				$massiveRebuild = array_map(static fn(string $arg): string => match ($arg) {
					'--regime=maintenance' => '--regime=massive',
					default => $arg
				}, $rebuild);
				$children['massive-unlocked'] = $spawn('massive-unlocked', $massiveRebuild);
				[$exit, $log] = $collect($children['massive-unlocked'], 15);
				check($exit !== 0 && str_contains($log, 'Massive full reconstruction requires the shared deployment helper'),
					'Massive reconstruction refuses execution without the helper: ' . substr($log, -3000));
				same($rebuildDone, $journal->snapshot(), 'Refused massive admission preserves checkpoint');
				$scheduled = [...$rebuild, '--scheduled-reconstruction', '--json'];
				same($newEpoch, $renew(), 'Clean generation before actual scheduler admission checks');
				$children['schedule-unlocked'] = $spawn('schedule-unlocked', $scheduled);
				[$exit, $log] = $collect($children['schedule-unlocked'], 15);
				check($exit !== 0 && str_contains($log, 'the shared deployment helper and no --new-cycle'),
					'Scheduled supervisor refuses execution outside the helper: ' . substr($log, -3000));
				$children['schedule-forced'] = $spawn('schedule-forced',
					[...$scheduled, '--new-cycle'], null, true);
				[$exit, $log] = $collect($children['schedule-forced'], 15);
				check($exit !== 0 && str_contains($log, 'the shared deployment helper and no --new-cycle'),
					'Scheduled supervisor refuses caller-selected new cycle: ' . substr($log, -3000));
				$children['schedule-peer'] = $spawn('schedule-peer', $scheduled, null, true);
				[$exit, $log] = $collect($children['schedule-peer'], 60);
				$report = json_decode(trim($log), true, 32, JSON_THROW_ON_ERROR);
				check($exit === 0 && ($report['wiki'] ?? null) === $wiki &&
					($report['state'] ?? null) === 'schedule-deferred' &&
					($report['schedule']['reason'] ?? null) === 'peer-checkpoint-unavailable',
					'Actual scheduled supervisor refuses incomplete peer: ' . substr($log, -3000));
				same($rebuildDone, $journal->snapshot(), 'Refused schedule preserves completed reconstruction');
				same($ordinaryCursor, $queue->dailyCursor(), 'Refused schedule preserves ordinary cursor');

				// A terminal historical marker on the isolated empty peer
				// allows the real admission code to reach its evidence check.
				$peerJournal = new \MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillJournal(
					$peerQueue, $peer . 'wikidebates');
				check($peerJournal->snapshot() === null, 'Peer starts without historical marker');
				$fixturePeer = $peerJournal->activate(0, 2, 2, str_repeat('f', 64));
				foreach ([0, 1] as $lane) { $peerJournal->exhausted($fixturePeer['run_id'], $lane); }
				$peerJournal->markComplete($fixturePeer['run_id']);
				$peerDone = $peerJournal->snapshot();
				// Real lock contention is a clean deferral, not an invitation
				// to fall back to history or an error that retries immediately.
				$peerGate = new \MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFarmGate(
					dirname($this->state) . '/farm-gate', $peer . 'wikidebates');
				$busyGuard = $peerGate->tryDaily();
				check(is_resource($busyGuard), 'Actual peer coordinator guard acquired');
				try {
					$children['schedule-farm-busy'] = $spawn('schedule-farm-busy', $scheduled, null, true);
					[$exit, $log] = $collect($children['schedule-farm-busy'], 60);
					$report = json_decode(trim($log), true, 32, JSON_THROW_ON_ERROR);
					check($exit === 0 && ($report['scheduled_reconstruction'] ?? null) === true &&
						($report['state'] ?? null) === 'schedule-deferred' &&
						($report['schedule'] ?? null) === ['action' => 'wait', 'reason' => 'farm-gate-busy'],
						'Actual scheduled supervisor defers on real peer guard: ' . substr($log, -3000));
					same($rebuildDone, $journal->snapshot(), 'Contention leaves primary checkpoint intact');
					same($ordinaryCursor, $queue->dailyCursor(), 'Contention leaves primary cursor intact');
					same($peerDone, $peerJournal->snapshot(), 'Contention leaves peer checkpoint intact');
				} finally {
					fclose($busyGuard);
				}
				$children['schedule-no-evidence'] = $spawn('schedule-no-evidence', $scheduled, null, true);
				[$exit, $log] = $collect($children['schedule-no-evidence'], 60);
				$report = json_decode(trim($log), true, 32, JSON_THROW_ON_ERROR);
				check($exit === 0 && ($report['state'] ?? null) === 'schedule-deferred' &&
					in_array($report['schedule']['reason'] ?? null,
						['reviewed-context-unavailable', 'resource-pressure-or-unavailable',
							'two-observations-required', 'context-changed'], true),
					'Actual schedule without qualifying observations cannot create a checkpoint: ' . substr($log, -3000));
				same($peerDone, $peerJournal->snapshot(), 'Peer historical marker unchanged by schedule');
				same($rebuildDone, $journal->snapshot(), 'Missing evidence preserves completed reconstruction');
				same($ordinaryCursor, $queue->dailyCursor(), 'Missing evidence preserves ordinary cursor');
				$scheduledAdmission = true;
			}
			echo 'WD_REVIEWED_PARALLEL ' . json_encode([
				'language' => $this->language, 'actual_supervisor' => true, 'actual_edit_during_render' => true,
				'renewal_same_generation' => true, 'ordinary_worker_excluded' => true,
				'paused_without_frontier' => true, 'dirty_restart_refused' => true,
				'new_generation_resume' => true, 'canonical_http_hits' => 3,
				'canonical_cli_local_hits' => 3, 'reading_reused' => true,
				'collected_trial_preserved_cursor' => true, 'ordinary_after_trial' => true,
				'full_sweep_preserved_cursor' => true, 'distinct_page_measurements' => true,
				'main_scope_persisted' => true, 'nonmain_witnesses_excluded_from_history' => $durableReconstruction,
				'passive_paired_coverage' => true,
				'durable_reconstruction_resumed' => $durableReconstruction,
				'scheduled_admission_refuses_without_evidence' => $scheduledAdmission
			], JSON_THROW_ON_ERROR) . "\n";
		} finally {
			touch($release);
			foreach ($children as &$child) {
				if (is_resource($child[0])) {
					$journal->stop();
					try {
						$collect($child, 15);
					} catch (RuntimeException $error) {
						proc_terminate($child[0]);
						proc_close($child[0]);
						$child[0] = null;
					}
				}
			}
			unset($child);
			foreach ([$target, $entered, $release] as $path) {
				if (is_file($path)) { unlink($path); }
			}
		}
	}

	/** Real HTTP replay, canonical maintenance lookup, and Reading source. */
	/** New extension-owned profile, actual reviewed HTML/Reading and CLI paths. */
	public function probeStandardMobileProfile(string $argument, string $legacy, string $ordinary): void {
		check(getenv('CI') === 'true' && getenv('GITHUB_ACTIONS') === 'true' &&
			getenv('WD_TEST_DISPOSABLE_MARIADB') === '1' &&
			getenv('WD_TEST_STANDARD_MOBILE_PROFILE') === '1', 'Explicit disposable standard mobile fixture');
		// The controller does not load MinervaFileCache; the actual HTTP/CLI workers do.
		$android = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36';
		$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1';
		$firefox = 'Mozilla/5.0 (Android 14; Mobile; rv:140.0) Gecko/140.0 Firefox/140.0';
		$regional = $this->language === 'fr' ? 'fr-FR,fr;q=0.9,en;q=0.5' : 'en-US,en;q=0.9,fr;q=0.5';
		$flag = $this->state . '/standard-mobile-profile';
		$files = function (string $title): array {
			$key = hash('sha256', \MediaWiki\Title\Title::newFromText($title)->getPrefixedDBkey());
			$result = [];
			foreach (glob($this->state . '/html/*/' . substr($key, 0, 2) . '/' . $key . '/*.reviewed.cache') as $path) {
				clearstatcache(true, $path);
				$result[$path] = [hash_file('sha256', $path), fileinode($path), filemtime($path), filesize($path)];
			}
			ksort($result);
			return $result;
		};
		// Old keys are untouched, and toggling the new mode is not a purge.
		$oldAndroid = $this->request($legacy, 'minerva', [], [], $android);
		$oldIphone = $this->request($legacy, 'minerva', [], [], $iphone);
		same('MISS', $oldAndroid['cache'], 'Disabled: exact Android publication');
		same('MISS', $oldIphone['cache'], 'Disabled: exact iPhone publication');
		$original = $files($legacy);
		same(2, count($original), 'Old exact payloads distinct');
		check(touch($flag), 'Enable only the disposable shared profile');
		try {
			foreach ([$argument, $ordinary] as $title) {
				$before = $this->renderCount();
				$cold = $this->request($title, 'minerva', [], [], $android);
				same('MISS', $cold['cache'], 'New standard profile publishes one file');
				$this->transport($cold);
				$snapshot = $files($title);
				same(1, count($snapshot), 'Exactly one mobile payload');
				foreach ([[$iphone, $this->language], [$firefox, $regional], [$android, $regional]] as [$ua, $accept]) {
					$r = $this->request($title, 'minerva', [], [], $ua, $accept);
					same('HIT', $r['cache'], 'Different phone/browser/language preference uses same profile');
					same($cold['body'], $r['body'], 'Shared origin body unchanged');
					$this->transport($r);
				}
				$id = \MediaWiki\Title\Title::newFromText($title)->getArticleID();
				foreach (['android', 'iphone'] as $device) {
					$r = $this->profileMaintenance(['MinervaFileCache:prewarm', '--page-id=' . $id,
						'--device=' . $device, '--skip-valid']);
					check(preg_match('/"LOCAL_HIT"\s*:\s*1\b/', $r), 'Actual standard CLI hit: ' . $r);
				}
				same($before + 1, $this->renderCount(), 'Exactly one skin render');
				same($snapshot, $files($title), 'No writes on cross-browser and CLI hits');
				foreach ([['Cookie: wd_test_preference=private'], ['X-Device-Type: tablet'],
					['Cache-Control: no-cache']] as $headers) {
					$r = $this->request($title, 'minerva', $headers, [], $iphone);
					check(!in_array($r['cache'], ['HIT', 'MISS'], true), 'Nonstandard or private request bypasses');
					same($snapshot, $files($title), 'Bypass does not write shared or duplicate payload');
				}
			}
			$this->clearReading($argument);
			$this->assertReading($argument, 'created', 'minerva-file');
			$this->assertReading($argument, 'already-valid', 'fragment-cache');
			$this->warmSkin($argument, 'vector', [], []);
			$this->warmSkin($ordinary, 'vector', [], []);
			$stable = $this->parentRetentionSnapshot($argument, false, 2);
			same($stable['android'], $stable['iphone'], 'Same reviewed HTML for both phones');
			$coverage = json_decode($this->profileMaintenance(['coverage']), true, 32, JSON_THROW_ON_ERROR);
			check($coverage['complete'] === true, 'Complete passive coverage');
			foreach (['arguments', 'other'] as $group) {
				$g = $coverage['groups'][$group];
				check(isset($g['variants']['minerva']) &&
					!isset($g['variants']['minerva_android'], $g['variants']['minerva_iphone']),
					'Coverage counts one mobile profile');
				check(($g['joint']['all-admitted'] ?? 0) >= 1, 'Real complete page observed: ' . $group);
				same($g['checked'], array_sum($g['variants']['minerva']), 'One mobile observation per page');
			}
			same($stable, $this->parentRetentionSnapshot($argument, false, 2), 'Coverage preserves original files');
			same($original, $files($legacy), 'Old keys not overwritten or purged');
		} finally {
			unlink($flag);
		}
		// Revoking the standard profile must not authorize its derived Reading
		// bytes. The exact Vector source already exists independently.
		$this->assertReading($argument, 'created', 'vector-file');
		same($oldAndroid['body'], $this->request($legacy, 'minerva', [], [], $android)['body'], 'Rollback Android original');
		same($oldIphone['body'], $this->request($legacy, 'minerva', [], [], $iphone)['body'], 'Rollback iPhone original');
		same($original, $files($legacy), 'Original exact files survive toggle');
		echo "WD_STANDARD_MOBILE_GRAPH_HTTP=PASS\n";
	}

	/** All public page namespaces use the same explicitly approved durable policy. */
	public function probeDurablePublicScope(string $argument, string $debate, string $project, int $actor,
		callable $quarantine, string $legacy): void {
		check(getenv('CI') === 'true' && getenv('GITHUB_ACTIONS') === 'true' &&
			getenv('WD_TEST_DURABLE_PUBLIC_SCOPE') === '1' &&
			getenv('WD_TEST_INDIRECT_FILE_RETENTION') === '1' &&
			getenv('WD_TEST_PARENT_FILE_RETENTION') === '1', 'Explicit disposable durable scope fixture');
		$path = $this->state . '/config.json';
		$raw = file_get_contents($path);
		$cfg = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		$cfg['fixture_file_replay'] = ['security_epoch' => hash('sha256', 'fixture-public-scope'),
			'legacy_sources' => []];
		$cfg['fixture_indirect_file_retention'] = $cfg['fixture_file_replay']['security_epoch'];
		$this->fixtureSecurityEpoch($cfg['fixture_file_replay']['security_epoch']);
		$flag = $this->state . '/standard-mobile-profile';
		$vectorFlag = $this->state . '/standard-vector-profile';
		$standardVector = getenv('WD_TEST_STANDARD_VECTOR_PROFILE') === '1';
		$transition = $standardVector && getenv('WD_TEST_STANDARD_PROFILE_TRANSITION') === '1';
		$independentDeadline = getenv('WD_TEST_INDEPENDENT_FILE_DEADLINE') === '1';
		$legacyFiles = static function (string $title, string $state): array {
			$key = hash('sha256', \MediaWiki\Title\Title::newFromText($title)->getPrefixedDBkey());
			$result = [];
			foreach (glob($state . '/html/*/' . substr($key, 0, 2) . '/' . $key . '/*.reviewed.cache') as $file) {
				clearstatcache(true, $file);
				$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
				same(3, $entry['retention']['version'] ?? null, 'Original exact V3 file');
				$result[$file] = [hash_file('sha256', $file), fileinode($file), filemtime($file), $entry['expires']];
			}
			ksort($result);
			return $result;
		};
		$write = static function (array $config) use ($path): void {
			check(file_put_contents($path, json_encode($config, JSON_THROW_ON_ERROR)) !== false,
				'Disposable reviewed global policy');
		};
		$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1';
		$snapshot = function (string $title) use ($iphone): array {
			$body = $this->targetedHtmlSnapshot($title);
			$r = $this->request($title, 'minerva', [], [], $iphone);
			same('HIT', $r['cache'], 'Same durable mobile profile on iPhone');
			same($body['minerva'], hash('sha256', $r['body']), 'Original mobile bytes');
			$key = hash('sha256', \MediaWiki\Title\Title::newFromText($title)->getPrefixedDBkey());
			$files = [];
			foreach (glob($this->state . '/html/*/' . substr($key, 0, 2) . '/' . $key . '/*.reviewed.cache') as $f) {
				clearstatcache(true, $f);
				$entry = json_decode(gzdecode(file_get_contents($f)), true, 512, JSON_THROW_ON_ERROR);
				if (($entry['retention']['version'] ?? null) !== 3) {
					$stamp = $entry['reviewed_proof']['stamp'] ?? [];
					echo 'WD_DURABLE_PUBLIC_SCOPE_UNSEALED=' . json_encode([
						'skin' => $entry['identity']['skin'],
						'proof_version' => $stamp['version'] ?? null,
						'proof_reason' => $stamp['reason'] ?? null,
						'graph_dependent' => isset($stamp['epoch']),
						'recent_sample' => isset($stamp['recent_sample']),
						'node_count' => count($stamp['nodes'] ?? []),
					], JSON_THROW_ON_ERROR) . "\n";
				}
				same(3, $entry['retention']['version'] ?? null,
					'Actual original V3 publication, no lexical class: ' . $title . ' / ' . $entry['identity']['skin']);
				$files[$f] = [hash_file('sha256', $f), fileinode($f), filemtime($f), $entry['expires']];
			}
			same(2, count($files), 'Exactly one Vector and one Minerva payload');
			ksort($files);
			return ['body' => $body, 'files' => $files];
		};
		$event = function (string $name) use ($project, $actor): array {
			$id = \MediaWiki\Title\Title::newFromText($project)->getArticleID();
			$r = json_decode($this->profileMaintenance(['native-file-event', '--page-id=' . $id,
				'--event=' . $name, '--actor-id=' . $actor]), true, 32, JSON_THROW_ON_ERROR);
			same($name, $r['event'], 'Actual native project event');
			return $r;
		};
		$write($cfg);
		check(touch($flag), 'Use the actual shared mobile profile in disposable lab');
		try {
			if ($standardVector) {
				$this->warmSkin($legacy, 'vector', [], []);
				$legacyBody = $this->request($legacy, 'vector')['body'];
				if ($transition) {
					check(unlink($flag), 'Disable shared mobile profile before exact publication');
					$androidOriginal = $this->request($legacy, 'minerva');
					$iphoneOriginal = $this->request($legacy, 'minerva', [], [], $iphone);
					same('MISS', $androidOriginal['cache'], 'Original exact Android publication');
					same('MISS', $iphoneOriginal['cache'], 'Original exact iPhone publication');
					check(touch($flag), 'Restore shared mobile profile');
				}
				$legacyOriginal = $legacyFiles($legacy, $this->state);
				same($transition ? 3 : 1, count($legacyOriginal), 'Old exact originals are distinct');
				check(touch($vectorFlag), 'Enable only the disposable standard Vector profile');
				if ($transition) {
					$sources = [];
					$scope = [];
					$pageKey = \MediaWiki\Title\Title::newFromText($legacy)->getPrefixedDBkey();
					foreach (array_keys($legacyOriginal) as $file) {
						$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
						$source = \MediaWiki\Extension\Wikidebates\Reading\FileReplayPolicy::legacySource($entry['identity'], 'html');
						check(is_string($source), 'Exact original runtime source digest');
						$sources[$entry['identity']['skin']][] = $source;
						$digest = \MediaWiki\Extension\Wikidebates\Reading\FileReplayPolicy::scopeDigest($pageKey, $entry['identity']);
						check(is_string($digest), 'Original predecessor subject digest');
						$scope[] = $digest;
					}
					foreach ($sources as &$values) { $values = array_values(array_unique($values)); }
					unset($values);
					$inherited = ['security_epoch' => $cfg['fixture_file_replay']['security_epoch'], 'sources' => $sources];
					$approved = $inherited + ['scope' => array_values(array_unique($scope))];
					$probeTransition = function (bool $expected) use ($legacy, $legacyOriginal, $legacyFiles): void {
						foreach (['vector', 'minerva'] as $skin) {
							$probe = $this->state . '/local-probe.json';
							if (is_file($probe)) { unlink($probe); }
							$this->request($legacy, $skin, ['Cache-Control: no-cache', 'X-WD-Test-Local-Probe: ' . $skin]);
							check(is_file($probe), 'Actual predecessor eligibility probe');
							same($expected, json_decode(file_get_contents($probe), true, 32, JSON_THROW_ON_ERROR),
								'Expected predecessor local admission: ' . $skin);
						}
						same($legacyOriginal, $legacyFiles($legacy, $this->state), 'Probe neither writes nor removes originals');
					};
					$reject = static fn() => $probeTransition(false);
					$reject();
					// The production pilot uses the old two-field descriptor.
					// Check the exact same original files before and after the
					// inherited scope is removed, with no global opt-in yet.
					$pilot = $cfg;
					$pilot['fixture_file_replay']['scope'] = $approved['scope'];
					$pilot['fixture_indirect_file_retention'] = false;
					$pilot['fixture_standard_profile_transition'] = $inherited;
					$write($pilot);
					$probeTransition(true);
					$excluded = $pilot;
					$excluded['fixture_file_replay']['scope'] = [str_repeat('0', 64)];
					$write($excluded);
					$reject();
					$write($pilot);
					$probeTransition(true);
					echo "WD_SCOPED_PREDECESSOR_COMPATIBILITY=PASS\n";
					$wrong = $cfg;
					$wrong['fixture_standard_profile_transition'] = $inherited;
					$write($wrong);
					$reject(); // A global policy cannot inherit the old two-field pilot alias.
					foreach ([[], 'main', [str_repeat('0', 64)], array_fill(0, 257, str_repeat('0', 64)),
						[$approved['scope'][0], $approved['scope'][0]]] as $wrongScope) {
						$wrong = $cfg;
						$wrong['fixture_standard_profile_transition'] = array_replace($approved, ['scope' => $wrongScope]);
						$write($wrong);
						$reject();
					}
					$wrong = $cfg;
					$wrong['fixture_standard_profile_transition'] = $approved;
					$wrong['fixture_standard_profile_transition']['security_epoch'] = str_repeat('0', 64);
					$write($wrong);
					$reject();
					$wrong = $cfg;
					$wrong['fixture_standard_profile_transition'] = $approved;
					foreach ($wrong['fixture_standard_profile_transition']['sources'] as &$values) { $values = [str_repeat('0', 64)]; }
					unset($values);
					$write($wrong);
					$reject();
					$cfg['fixture_standard_profile_transition'] = $approved;
					$write($cfg);
					$before = $this->renderCount();
					$assertTransition = function () use ($legacy, $legacyBody, $androidOriginal, $iphone, $legacyOriginal, $legacyFiles): void {
						foreach ([['vector', null, $legacyBody], ['vector',
							'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:140.0) Gecko/20100101 Firefox/140.0', $legacyBody],
							['minerva', null, $androidOriginal['body']], ['minerva', $iphone, $androidOriginal['body']]] as [$skin, $ua, $body]) {
							$r = $this->request($legacy, $skin, [], [], $ua);
							same('HIT', $r['cache'], 'Shared profile reuses exact original in place');
							same($body, $r['body'], 'Original canonical bytes served, no rewriting');
							$this->transport($r);
						}
						$id = \MediaWiki\Title\Title::newFromText($legacy)->getArticleID();
						$cli = $this->profileMaintenance(['Wikidebates:prepareVectorViewCache', '--page-id=' . $id, '--json']);
						check(preg_match('/"state"\s*:\s*"LOCAL_HIT"/', $cli), 'Vector predecessor prewarm local hit: ' . $cli);
						$cli = $this->profileMaintenance(['MinervaFileCache:prewarm', '--page-id=' . $id, '--device=android', '--skip-valid']);
						check(preg_match('/"LOCAL_HIT"\s*:\s*1\b/', $cli), 'Mobile predecessor prewarm local hit: ' . $cli);
						$coverage = json_decode($this->profileMaintenance(['coverage']), true, 32, JSON_THROW_ON_ERROR);
						check($coverage['complete'] === true && $coverage['groups']['other']['joint']['all-admitted'] > 0,
							'Passive coverage counts the canonical predecessors as admitted');
						same($legacyOriginal, $legacyFiles($legacy, $this->state), 'All three original bytes, inodes, timestamps and deadlines preserved');
					};
					$assertTransition();
					$rotatedTransition = $cfg;
					$rotatedTransition['fixture_replay_cache_epoch'] = '20230101000000';
					$write($rotatedTransition);
					$assertTransition();
					same($before, $this->renderCount(), 'Original transition survives epoch rotation without rendering');
					$write($cfg);
					echo "WD_STANDARD_PROFILE_TRANSITION=PASS\n";
				}
			}
			if ($independentDeadline) {
				$cfg['fixture_independent_file_deadline'] = $cfg['fixture_file_replay']['security_epoch'];
				$cfg['fixture_short_parser_ttl'] = 35;
				$write($cfg);
			}
			$original = [];
			foreach ([$argument, $project] as $title) {
				$this->warm($title, []);
				$original[$title] = $snapshot($title);
			}
			if ($standardVector) {
				$firefox = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:140.0) Gecko/20100101 Firefox/140.0';
				$safari = 'Mozilla/5.0 (Macintosh; Intel Mac OS X 10_15_7) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Safari/605.1.15';
				$regional = $this->language === 'fr' ? 'fr-FR,fr;q=0.9,en;q=0.5' : 'en-US,en;q=0.9,fr;q=0.5';
				$desktop = VectorCacheEligibility::REVIEWED_DESKTOP_UA;
				$before = $this->renderCount();
				foreach ([$argument, $project] as $title) {
					foreach ([[$firefox, []], [$safari, []], [$desktop, ['Sec-CH-UA: "Chromium";v="130"',
						'Sec-CH-UA-Mobile: ?0', 'Sec-CH-UA-Platform: "Linux"']]] as [$ua, $headers]) {
						$response = $this->request($title, 'vector', $headers, [], $ua, $regional);
						same('HIT', $response['cache'], 'Standard Vector cross-browser hit');
						same($original[$title]['body']['vector'], hash('sha256', $response['body']),
							'One original standard desktop body');
						$this->transport($response);
					}
				}
				$id = \MediaWiki\Title\Title::newFromText($argument)->getArticleID();
				$cli = $this->profileMaintenance(['Wikidebates:prepareVectorViewCache', '--page-id=' . $id, '--json']);
				check(preg_match('/"state"\s*:\s*"LOCAL_HIT"/', $cli), 'Canonical Vector CLI local hit: ' . $cli);
				same($before, $this->renderCount(), 'Cross-browser and actual CLI hits require no render');
				foreach ([$argument, $project] as $title) {
					foreach ([['Cookie: wd_test_preference=private'], ['X-Device-Type: tablet'],
						['Sec-CH-UA-Mobile: ?1'], ['Cache-Control: no-cache']] as $headers) {
						$r = $this->request($title, 'vector', $headers, [], $firefox, $regional);
						check(!in_array($r['cache'], ['HIT', 'MISS'], true), 'Nonstandard desktop request bypasses');
					}
					same($original[$title], $snapshot($title), 'No duplicate or modified payload after bypass');
				}
				// Independently render the same effective context rather than
				// proving equivalence only by replaying the chosen file.
				$normalize = static fn(string $html): string => preg_replace([
					'/"wgRequestId"\s*:\s*"[A-Za-z0-9._:-]+"/',
					'/"wgBackendResponseTime"\s*:\s*[0-9]+(?=[,}])/',
				], ['"wgRequestId":"FIXTURE_REQUEST_ID"', '"wgBackendResponseTime":0'], $html);
				$canonical = $this->request($argument, 'vector')['body'];
				foreach ([$firefox, $safari] as $ua) {
					$fresh = $this->request($argument, 'vector', ['Cache-Control: no-cache'], [], $ua, $regional);
					same($normalize($canonical), $normalize($fresh['body']), 'Independent desktop render equivalence');
				}
				check(unlink($vectorFlag), 'Disable standard profile for exact rollback');
				$rollback = $this->request($legacy, 'vector');
				same('HIT', $rollback['cache'], 'Rollback admits old exact Vector original');
				same($legacyBody, $rollback['body'], 'Original exact body retained');
				if ($transition) {
					check(unlink($flag), 'Return to original exact mobile profile');
					$rollbackMobile = $this->request($legacy, 'minerva', [], [], $iphone);
					same('HIT', $rollbackMobile['cache'], 'Rollback admits the original distinct iPhone file');
					same($iphoneOriginal['body'], $rollbackMobile['body'], 'Original iPhone bytes retained');
					check(touch($flag), 'Restore standard mobile profile');
				}
				same($legacyOriginal, $legacyFiles($legacy, $this->state), 'Exact original not rewritten');
				check(touch($vectorFlag), 'Restore standard Vector profile');
				same($original[$argument], $snapshot($argument), 'Shared original survives profile toggle');
				echo "WD_STANDARD_VECTOR_GRAPH_HTTP=PASS\n";
			}
			// Real native protection null revisions retain the original
			// authenticated public subject without modifying its files.
			$protected = $event('subject-protect');
			check($protected['before']['revision'] !== $protected['after']['revision'], 'Actual protection null revision');
			same($original[$project], $snapshot($project), 'Protection preserves original public project files');
			$unprotected = $event('subject-unprotect');
			check($unprotected['before']['revision'] !== $unprotected['after']['revision'], 'Actual unprotection null revision');
			same($original[$project], $snapshot($project), 'Consecutive protection-only revisions preserve originals');
			echo "WD_PROTECTION_REVISION_CACHE=PASS\n";
			$this->assertReading($argument, 'created', 'vector-file');
			$this->assertReading($argument, 'already-valid', 'fragment-cache');
			$reading = $this->targetedFragmentFiles($argument);
			if ($standardVector) {
				$count = 0;
				foreach (array_keys($reading) as $file) {
					if (!str_ends_with($file, '.cache')) { continue; }
					$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
					same('vector', $entry['metadata']['_graph_html']['profile']['skin'] ?? null,
						'Reading binds original standard Vector profile');
					same(3, $entry['retention']['version'] ?? null, 'Derived Reading is original V3');
					$count++;
				}
				same(1, $count, 'One derived Reading payload');
				$coverage = json_decode($this->profileMaintenance(['coverage']), true, 32, JSON_THROW_ON_ERROR);
				check($coverage['complete'] === true && $coverage['groups']['arguments']['joint']['all-admitted'] > 0,
					'Passive coverage observes both standard profiles and Reading');
				same($original[$argument], $snapshot($argument), 'Coverage preserves original standard files');
				echo "WD_STANDARD_VECTOR_READING_COVERAGE=PASS\n";
			}
			if ($independentDeadline) {
				$sourceDeadlines = [];
				foreach (array_keys($original[$argument]['files']) as $file) {
					$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
					same(PHP_INT_MAX, $entry['expires'], 'HTML file TTL zero is independent of ParserOutput');
					check(is_int($entry['publication_source_expires'] ?? null), 'Original HTML source expiry recorded');
					$sourceDeadlines[] = $entry['publication_source_expires'];
				}
				foreach (array_keys($reading) as $file) {
					if (!str_ends_with($file, '.cache')) { continue; }
					$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
					same(PHP_INT_MAX, $entry['expires'], 'Reading file TTL zero independent of original parser expiry');
					same($entry['metadata']['_graph_html']['expires'], $entry['publication_source_expires'],
						'Original derived source expiry remains authenticated');
					$sourceDeadlines[] = $entry['publication_source_expires'];
				}
				// Real time expiry in the guarded disposable CI wiki. Never
				// alter original timestamps, entry bytes, MAC or parser clock.
				$last = max($sourceDeadlines);
				check($last <= time() + 40, 'Bounded source expiry in disposable test');
				while (time() <= $last) { usleep(100000); }
				$before = $this->renderCount();
				same($original[$argument], $snapshot($argument), 'HTML replays after actual source expiration');
				$this->assertReading($argument, 'already-valid', 'fragment-cache');
				$probe = json_decode(file_get_contents($this->state . '/reading-probe.json'), true, 32, JSON_THROW_ON_ERROR);
				same(null, $probe['profile_source_sha256'], 'Expired source cannot derive a new Reading file');
				same($reading, $this->targetedFragmentFiles($argument), 'Original Reading survives actual source expiration');
				same($before, $this->renderCount(), 'No new render after source expiration');
				echo "WD_INDEPENDENT_FILE_DEADLINE_HTTP=PASS\n";
				// Restore normal ParserCache policy for the remaining scenarios.
				unset($cfg['fixture_short_parser_ttl']);
				$write($cfg);
			}
			$rotated = $cfg;
			$rotated['fixture_replay_cache_epoch'] = '20230101000000';
			$write($rotated);
			foreach ($original as $title => $facts) {
				same($facts, $snapshot($title), 'Runtime epoch is not editorial revision: ' . $title);
			}
			$this->assertReading($argument, 'already-valid', 'fragment-cache');
			same($reading, $this->targetedFragmentFiles($argument), 'Reading original survives runtime rotation');
			$purge = $event('purge');
			same($purge['before']['revision'], $purge['after']['revision'], 'Project purge has no own edit');
			check($purge['before']['touched'] < $purge['after']['touched'], 'Real indirect touch');
			same($original[$project], $snapshot($project), 'Project original survives native purge');
			$null = $event('null-save');
			same($null['before']['revision'], $null['after']['revision'], 'Project null-save has no new revision');
			foreach (array_keys($original[$project]['files']) as $file) {
				clearstatcache(true, $file);
				check(!is_file($file), 'Explicit null-save removes the old project payload');
			}
			same($original[$argument], $snapshot($argument), 'Null-save leaves another page unchanged');
			$this->warm($project, ['Ordinary content independent of the graph']);
			$original[$project] = $snapshot($project);
			$save = $event('save');
			check($save['before']['revision'] !== $save['after']['revision'], 'Actual own revision changes');
			foreach (array_keys($original[$project]['files']) as $file) {
				clearstatcache(true, $file);
				check(!is_file($file), 'Actual project save hard-invalidates old payload');
			}
			check($save['graph_pending'] > 0 && !$save['global_pending'],
				'An actual ordinary edit leaves a dirty, non-quarantined graph');
			same($original[$argument], $snapshot($argument), 'Unrelated argument originals usable during editorial repair');
			$this->assertReading($argument, 'already-valid', 'fragment-cache');
			same($reading, $this->targetedFragmentFiles($argument), 'Historical Reading survives unrelated editorial repair');
			// With ordinary pending work, verify the historical graph parent
			// remains public, then revoke permissions and the actual original
			// revision independently. Never repair between the edit and refusal.
			$parent = \MediaWiki\Title\Title::newFromText('WD native recent A parent');
			$parentId = $parent->getArticleID();
			$parentEvent = function (string $name) use ($parentId, $actor): array {
				$r = json_decode($this->profileMaintenance(['native-file-event', '--page-id=' . $parentId,
					'--event=' . $name, '--actor-id=' . $actor]), true, 32, JSON_THROW_ON_ERROR);
				same($name, $r['event'], 'Actual native graph parent event');
				check($r['graph_pending'] > 0 && !$r['global_pending'], 'Ordinary pending, not quarantine');
				return $r;
			};
			$refuse = function (string $label) use ($argument, $original, $reading, $iphone): void {
				foreach ([
					['vector', VectorCacheEligibility::REVIEWED_DESKTOP_UA],
					['minerva', 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36'],
					['minerva', $iphone],
				] as [$skin, $ua]) {
					$probe = $this->state . '/local-probe.json';
					if (is_file($probe)) { unlink($probe); }
					$r = $this->request($argument, $skin, ['X-WD-Test-Local-Probe: ' . $skin], [], $ua);
					same('BYPASS; reason=retained-file', $r['cache'], 'Historical graph file refused: ' . $label);
					check(is_file($probe), 'Actual local prewarm refusal probe');
					same(false, json_decode(file_get_contents($probe), true, 32, JSON_THROW_ON_ERROR),
						'Local prewarm refusal: ' . $label);
				}
				$this->readApi($argument, 'vector', 'parser', $label);
				foreach ($original[$argument]['files'] as $file => $facts) {
					clearstatcache(true, $file);
					$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
					same($facts, [hash_file('sha256', $file), fileinode($file), filemtime($file), $entry['expires']],
						'Refusal preserves original HTML: ' . $label);
				}
				same($reading, $this->targetedFragmentFiles($argument), 'Refusal preserves original Reading: ' . $label);
			};
			$edited = $parentEvent('parent-edit');
			check($edited['before']['revision'] !== $edited['after']['revision'], 'Actual parent edit');
			foreach (array_keys($original[$argument]['files']) as $file) {
				$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
				$nodes = array_column($entry['reviewed_proof']['stamp']['nodes'], null, 'id');
				same($edited['before']['revision'], $nodes[$parentId]['revision'] ?? null,
					'Exact original incorporated parent revision');
			}
			same($original[$argument], $snapshot($argument), 'Parent edit retains original before repair');
			$this->assertReading($argument, 'already-valid', 'fragment-cache');
			$this->parentRetentionDeniedTitle($parent->getPrefixedText());
			try {
				$refuse('durable-source-permission');
			} finally {
				$this->parentRetentionDeniedTitle(null);
			}
			same($original[$argument], $snapshot($argument), 'Restored permission readmits original before repair');
			$this->assertReading($argument, 'already-valid', 'fragment-cache');
			$masked = $parentEvent('parent-hide');
			try {
				same($edited['before']['revision'], $masked['historical'], 'Real RevDel masks exactly the original parent');
				$refuse('durable-source-revision-hidden');
			} finally {
				$parentEvent('parent-restore');
			}
			same($original[$argument], $snapshot($argument), 'Restored revision readmits original before repair');
			$this->assertReading($argument, 'already-valid', 'fragment-cache');
			same($reading, $this->targetedFragmentFiles($argument), 'Restoration preserves Reading bytes');
			echo "WD_DURABLE_PUBLIC_SCOPE_SOURCE_REVOCATION=PASS\n";
			$this->warm($project, ['WD revised ordinary public content']);
			$new = $snapshot($project);
			$textHidden = $event('subject-text-hide');
			try {
				same($textHidden['before']['revision'], $textHidden['after']['revision'], 'Historical text hide leaves current project');
				same($new, $snapshot($project), 'Unincorporated historical text hide keeps original project payloads');
			} finally { $event('subject-text-restore'); }
			same($new, $snapshot($project), 'Pure historical reveal keeps original project payloads');
			echo "WD_UNRELATED_HISTORICAL_TEXT_CACHE=PASS\n";
			$hidden = $event('subject-hide');
			same($hidden['before']['revision'], $hidden['after']['revision'], 'Historical project RevDel leaves own latest revision');
			try {
				foreach (array_keys($new['files']) as $file) {
					clearstatcache(true, $file);
					check(!is_file($file), 'Project RevDel hard-invalidates old payload');
				}
			} finally {
				$event('subject-restore');
			}
			// New publications still need a clean graph. Repair through the
			// independent native worker, never fabricate a checkpoint.
			$id = \MediaWiki\Title\Title::newFromText($argument)->getArticleID();
			$repair = json_decode($this->profileMaintenance(['native-file-event',
				'--page-id=' . $id, '--event=repair', '--actor-id=' . $actor]), true, 32, JSON_THROW_ON_ERROR);
			check(in_array($repair['status'], ['empty', 'reconciled-candidates'], true),
				'Independent native repair before new debate publication');
			same($original[$argument], $snapshot($argument), 'Unrelated originals preserved after security event and repair');
			echo "WD_DURABLE_PUBLIC_SCOPE_PROJECT=PASS\n";
			if ($standardVector) {
				$late = $this->state . '/late-vector-profile-device';
				check(touch($late), 'Arm disposable late device override');
				try {
					$r = $this->request($debate, 'vector');
					same('BYPASS; reason=profile-changed', $r['cache'], 'Late device override refuses publication');
				} finally { unlink($late); }
			}
			$messageTitle = \MediaWiki\Title\Title::makeTitle(NS_MEDIAWIKI, 'Wd-durable-source-fixture');
			$messageId = $messageTitle->getArticleID();
			check($messageId > 0, 'Actual native interface message fixture');
			$messageEvent = function (string $name) use ($messageId, $actor): array {
				$r = json_decode($this->profileMaintenance(['native-file-event', '--page-id=' . $messageId,
					'--event=' . $name, '--actor-id=' . $actor]), true, 32, JSON_THROW_ON_ERROR);
				same($name, $r['event'], 'Actual native interface-source event');
				return $r;
			};
			$messageMarker = $this->state . '/durable-message-target';
			check(file_put_contents($messageMarker, \MediaWiki\Title\Title::newFromText($debate)->getPrefixedDBkey()) !== false,
				'Read actual interface message in an output-stage hook');
			$this->warm($debate, ['WD original public interface source']);
			$debateOriginal = $snapshot($debate);
			foreach (['vector', 'minerva'] as $skin) {
				check(str_contains($this->request($debate, $skin)['body'], 'WD original public interface source'),
					'Historical message bytes actually incorporated in ' . $skin);
			}
			$write($cfg);
			same($debateOriginal, $snapshot($debate), 'Durable debate survives another runtime change');
			echo "WD_DURABLE_PUBLIC_SCOPE_DEBATE=PASS\n";

			// The cold Project fixture has been hard-invalidated. Exercise
			// the actual LanguageLinks hook and the late skin output hook
			// separately. Keep ordinary strict caching; deny V3 and long TTL.
			$projectKey = \MediaWiki\Title\Title::newFromText($project)->getPrefixedDBkey();
			$digest = hash('sha256', $projectKey);
			$projectGlob = $this->state . '/html/*/' . substr($digest, 0, 2) . '/' . $digest . '/*.reviewed.cache';
			same([], glob($projectGlob), 'No old Project payload before untracked source tests');
			foreach (['durable-language-target', 'durable-late-language-target'] as $name) {
				$marker = $this->state . '/' . $name;
				check(file_put_contents($marker, $projectKey) !== false, 'Arm only the disposable foreign-link source');
				try {
					foreach (['vector', 'minerva'] as $skin) {
						$response = $this->request($project, $skin);
						same('MISS', $response['cache'], 'Ordinary strict HTML still publishes: ' . $name);
					}
					$files = glob($projectGlob);
					same(2, count($files), 'Both actual skins emitted strict files');
					foreach ($files as $file) {
						$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
						check(!isset($entry['retention']) && !isset($entry['publication_source_expires']) &&
							$entry['expires'] < PHP_INT_MAX, 'Untracked output source cannot acquire V3 or independent expiry');
					}
				} finally {
					unlink($marker);
					// Only the synthetic Project payloads are cleared to
					// exercise the next independent cold source producer.
					foreach (glob($projectGlob) as $file) {
						check(is_file($file) && !is_link($file) && unlink($file), 'Remove disposable strict fixture');
					}
				}
			}
			echo "WD_DURABLE_OUTPUT_BOUNDARY=PASS\n";
			// A temporary contested live marker must refuse both HTML and
			// Reading with a clean graph, without changing the original files.
			$fencePath = $this->state . '/html/.wd-file-security-' .
				hash('sha256', \MediaWiki\WikiMap\WikiMap::getCurrentWikiId()) . '.lock';
			$originalMarker = file_get_contents($fencePath);
			$editedMessage = $messageEvent('message-edit');
			check($editedMessage['before']['revision'] !== $editedMessage['after']['revision'], 'Actual ordinary message edit');
			same($originalMarker, file_get_contents($fencePath), 'Ordinary interface-source edit keeps global approval');
			same($debateOriginal, $snapshot($debate), 'Ordinary interface-source edit keeps the original durable files');
			$exclusive = fopen($fencePath, 'r+b');
			check(is_resource($exclusive) && flock($exclusive, LOCK_EX | LOCK_NB), 'Actual operator fence held');
			try {
				$refuse('durable-live-security-fence');
				$maskedMessage = $messageEvent('message-hide');
				same($editedMessage['before']['revision'], $maskedMessage['historical'], 'Real RevDel targets exact incorporated revision');
				same(\MediaWiki\Revision\RevisionRecord::DELETED_TEXT, $maskedMessage['historical_visibility'],
					'Native visibility change commits independently of the global marker lock');
			} finally { fclose($exclusive); }
			same($originalMarker, file_get_contents($fencePath), 'Editorial visibility change cannot rotate the explicit marker');
			same($original[$argument], $snapshot($argument), 'Temporary security lock preserves originals');
			$this->assertReading($argument, 'already-valid', 'fragment-cache');
			same($debateOriginal, $snapshot($debate), 'Editorial masking preserves unrelated durable files');
			// Use the real journal quarantine, not a dirty editorial entry.
			// This is the last operation in the disposable database: no
			// artificial acknowledgement or checkpoint clears the quarantine.
			$quarantine();
			$refuse('durable-quarantine');
			same($debateOriginal, $snapshot($debate), 'Independent debate remains admissible in graph quarantine');
			echo "WD_DURABLE_PUBLIC_SCOPE_QUARANTINE=PASS\n";

			// Cold independent Project render, already past initial file
			// eligibility, paused in the actual HTTP worker. Rotate from the
			// parent CLI while the worker still has its original config.
			$key = hash('sha256', \MediaWiki\Title\Title::newFromText($project)->getPrefixedDBkey());
			$glob = $this->state . '/html/*/' . substr($key, 0, 2) . '/' . $key . '/*.reviewed.cache';
			same([], glob($glob), 'Project has no prior payload after security invalidation');
			$target = $this->state . '/parallel-render-target';
			$entered = $this->state . '/parallel-render-entered';
			$release = $this->state . '/parallel-render-release';
			$log = $this->state . '/security-inflight.log';
			file_put_contents($target, \MediaWiki\Title\Title::newFromText($project)->getPrefixedDBkey());
			$url = $this->origin . '/index.php?title=' . wfUrlencode(
				\MediaWiki\Title\Title::newFromText($project)->getPrefixedDBkey());
			$script = '$body = file_get_contents($argv[1], false, stream_context_create(["http" => [' .
				'"timeout" => 25, "ignore_errors" => true, "follow_location" => 0, "header" => [' .
				'"User-Agent: " . $argv[2], "Accept-Language: " . $argv[3], "Accept-Encoding: identity"]]]));' .
				'if ($body === false) { exit(2); } echo json_encode($http_response_header, JSON_THROW_ON_ERROR);';
			$child = proc_open([PHP_BINARY, '-r', $script, $url, VectorCacheEligibility::REVIEWED_DESKTOP_UA, $this->language],
				[['file', '/dev/null', 'r'], ['file', $log, 'w'], ['file', $log, 'a']], $pipes);
			check(is_resource($child), 'Actual in-flight independent renderer');
			try {
				$until = hrtime(true) + 10000000000;
				do {
					clearstatcache(true, $entered);
					if (is_file($entered) || !proc_get_status($child)['running']) { break; }
					usleep(20000);
				} while (hrtime(true) < $until);
				check(is_file($entered), 'Actual renderer reached the late publication barrier');
				$this->fixtureSecurityEpoch('revoked');
				same("revoked\n", file_get_contents($fencePath), 'Explicit administrative withdrawal revokes global approval');
				touch($release);
				$until = hrtime(true) + 12000000000;
				do {
					$status = proc_get_status($child);
					if (!$status['running']) { break; }
					usleep(20000);
				} while (hrtime(true) < $until);
				check(!$status['running'] && $status['exitcode'] === 0, 'In-flight response completed');
				check(str_contains(file_get_contents($log), 'BYPASS; reason=security-fence'),
					'Old worker cannot publish after independent security withdrawal');
				same([], glob($glob), 'No late payload publication with old approval');
			} finally {
				touch($release);
				if (proc_get_status($child)['running']) { proc_terminate($child); }
				proc_close($child);
				foreach ([$target, $entered, $release] as $file) {
					if (is_file($file)) { unlink($file); }
				}
			}
			// Deliberately keep old runtime configuration. The independent
			// debate is admissible under SQL quarantine but not revocation.
			foreach (['vector', 'minerva'] as $skin) {
				$probe = $this->state . '/local-probe.json';
				if (is_file($probe)) { unlink($probe); }
				$r = $this->request($debate, $skin, ['X-WD-Test-Local-Probe: ' . $skin]);
				same('BYPASS; reason=retained-file', $r['cache'], 'Old global approval withdrawn for neutral debate');
				check(is_file($probe), 'Actual stale-config local probe');
				same(false, json_decode(file_get_contents($probe), true), 'Stale config cannot acknowledge prewarm');
			}
			foreach ($debateOriginal['files'] as $file => $facts) {
				clearstatcache(true, $file);
				$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
				same($facts, [hash_file('sha256', $file), fileinode($file), filemtime($file), $entry['expires']],
					'Independent revocation preserves old physical payload');
			}
			echo "WD_EXPLICIT_FILE_SECURITY_REVOCATION=PASS\n";
			// Independently exercise every native deletion under a new
			// synthetic epoch. No HTTP/cache admission under this epoch:
			// this is NOT a production reactivation or native-cache safety proof.
			check(mkdir($this->state . '/source-uploads', 0700), 'Isolated disposable media repository');
			$deleteCfg = $cfg;
			$deleteCfg['fixture_source_uploads'] = true;
			unset($deleteCfg['fixture_independent_file_deadline'], $deleteCfg['fixture_standard_profile_transition']);
			$sourceCache = function (string $mode) use ($actor): array {
				return json_decode($this->profileMaintenance(['native-source-cache-probe', '--mode=' . $mode,
					'--actor-id=' . $actor]), true, 32, JSON_THROW_ON_ERROR);
			};
			$epoch = hash('sha256', 'fixture-source-editorial-deletion');
			$deleteCfg['fixture_file_replay'] = ['security_epoch' => $epoch, 'legacy_sources' => []];
			$deleteCfg['fixture_indirect_file_retention'] = $epoch;
			$this->fixtureSecurityEpoch($epoch);
			$write($deleteCfg);
			foreach (['media-old-delete', 'media-delete', 'message-delete'] as $name) {
				if ($name === 'media-old-delete') {
					$messageEvent('media-setup');
					same($epoch . "\n", file_get_contents($fencePath), 'Ordinary media uploads preserve approval');
				}
				if ($name === 'message-delete') {
					$deleteCfg['fixture_native_cache_generation'] = 'before';
					$write($deleteCfg);
					$sourceCache('warm');
					$oldNative = $sourceCache('inspect');
					check($oldNative['parser_hit'] && $oldNative['message_present'] &&
						$oldNative['sidebar_hit'] === ['vector' => true, 'minerva' => true],
						'All three native caches hold the public source across real processes');
				}
				$exclusive = fopen($fencePath, 'r+b');
				check(is_resource($exclusive) && flock($exclusive, LOCK_EX | LOCK_NB), 'Actual contested explicit marker');
				try { $messageEvent($name); } finally { fclose($exclusive); }
				same($epoch . "\n", file_get_contents($fencePath), 'Editorial deletion keeps live approval: ' . $name);
			}
			foreach ($debateOriginal['files'] as $file => $facts) {
				clearstatcache(true, $file);
				$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
				same($facts, [hash_file('sha256', $file), fileinode($file), filemtime($file), $entry['expires']],
					'Native deletions preserve original payloads');
			}
			echo "WD_NATIVE_SOURCE_DELETION=PASS\n";
			$this->fixtureSecurityEpoch('revoked');
			// All deletion processes have returned and committed; no HTTP
			// request or security reapproval is allowed in this experiment.
			$deleteCfg['fixture_native_cache_generation'] = 'after';
			$write($deleteCfg);
			$newNative = $sourceCache('cold');
			same($oldNative['revision'], $newNative['revision'], 'Same dependent page revision across generations');
			same($oldNative['cache_epoch'], $newNative['cache_epoch'], 'No CacheEpoch change to manufacture a miss');
			check($oldNative['keys'] !== $newNative['keys'] && !$newNative['parser_hit'] &&
				!$newNative['message_present'] && $newNative['sidebar_hit'] === ['vector' => false, 'minerva' => false],
				'New native cache namespace is cold and contains no removed message');
			same("revoked\n", file_get_contents($fencePath), 'Cache isolation does not reapprove durable files');
			echo "WD_NATIVE_SOURCE_CACHE_GENERATION=PASS\n";
			echo "WD_LIVE_FILE_SECURITY_FENCE_HTTP=PASS\n";
			echo "WD_DURABLE_PUBLIC_SCOPE_HTTP=PASS\n";
		} finally {
			if (isset($messageMarker) && is_file($messageMarker)) { unlink($messageMarker); }
			if (is_file($vectorFlag)) { unlink($vectorFlag); }
			unlink($flag);
			file_put_contents($path, $raw);
		}
	}

	public function probeReviewedProfile( string $argument, string $outsideMain, string $otherMain ): void {
		$desktop = VectorCacheEligibility::REVIEWED_DESKTOP_UA;
		$firefox = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64; rv:140.0) Gecko/20100101 Firefox/140.0';
		$android = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36';
		$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1';
		$language = $this->language;
		$regional = $language === 'fr' ? 'fr-FR,fr;q=0.9,en;q=0.5' : 'en-US,en;q=0.9,fr;q=0.5';
		$cases = [ [ 'vector', $desktop, $firefox ], [ 'minerva', $android, $iphone ] ];
		$path = $this->state . '/profile-review.json';
		$write = static function ( array $review ) use ( $path ): void {
			file_put_contents( $path, json_encode( $review, JSON_THROW_ON_ERROR ) );
		};
		$old = [];
		foreach ( $cases as [ $skin, $first, $second ] ) {
			$r = $this->request( $argument, $skin, [ 'X-WD-Test-Profile-Environment: yes' ], [], $first, $language );
			same( 'MISS', $r['cache'], 'Disabled-by-default exact file created' );
			$old[$skin] = $r['body'];
			same( 'HIT', $this->request( $argument, $skin, [], [], $first, $language )['cache'], 'Old exact file exists' );
		}
		$digest = json_decode( file_get_contents( $this->state . '/profile-environment.json' ), true, 16, JSON_THROW_ON_ERROR );
		check( is_string( $digest ) && preg_match( '/^[a-f0-9]{64}$/D', $digest ), 'Actual web environment digest' );
		$cfg = json_decode( file_get_contents( $this->state . '/config.json' ), true, 32, JSON_THROW_ON_ERROR );
		$contract = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview::readerContract( $cfg['review'], $language );
		check( is_string( $contract ), 'Current reader contract' );
		$review = [ 'version' => 1, 'language' => $language, 'graph_contract' => $contract,
			'environment_sha256' => $digest, 'review_sha256' => str_repeat( '7', 64 ), 'scope' => 'main',
			'cohorts' => [
				'desktop' => [ [ $desktop, $language ], [ $desktop, $regional ], [ $firefox, $language ], [ $firefox, $regional ] ],
				'handset' => [ [ $android, $language ], [ $android, $regional ], [ $iphone, $language ], [ $iphone, $regional ] ],
			] ];
		$shared = [];
		try {
			$write( $review );
			foreach ( $cases as [ $skin, $first, $second ] ) {
				$before = $this->renderCount();
				$cold = $this->request( $argument, $skin, [ 'X-WD-Test-Local-Probe: ' . $skin ], [], $first, $language );
				same( false, json_decode( file_get_contents( $this->state . '/local-probe.json' ), true ),
					'Old exact file is not a successful profile preparation' );
				same( 'MISS', $cold['cache'], 'New reviewed key renders independently' );
				same( $before + 1, $this->renderCount(), 'Profile created by one skin render' );
				$shared[$skin] = $cold['body'];
				$hits = 0;
				foreach ( [ [ $second, $language ], [ $first, $regional ], [ $second, $regional ] ] as [ $ua, $accept ] ) {
					$r = $this->request( $argument, $skin, [ 'X-WD-Test-Local-Probe: ' . $skin ], [], $ua, $accept );
					same( true, json_decode( file_get_contents( $this->state . '/local-probe.json' ), true ),
						'Canonical maintenance lookup finds the same reviewed profile' );
					same( 'HIT', $r['cache'], 'Approved request reuses shared file' );
					same( $cold['body'], $r['body'], 'Cross-browser replay exact bytes' );
					same( $before + 1, $this->renderCount(), 'Profile replay skips skin render' );
					same( [], $r['headers']['set-cookie'] ?? [], 'Profile replay has no cookie' );
					$this->transport( $r );
					$hits++;
				}
				$normalize = static fn ( string $html ): string => preg_replace( [
					'/"wgRequestId"\s*:\s*"[A-Za-z0-9._:-]+"/',
					'/"wgBackendResponseTime"\s*:\s*[0-9]+(?=[,}])/',
					'/<!-- MobileFormatter took [0-9]+(?:\.[0-9]+)? seconds -->/',
				], [ '"wgRequestId":"FIXTURE_REQUEST_ID"', '"wgBackendResponseTime":0',
					'<!-- MobileFormatter took 0 seconds -->' ], $html );
				$r = $this->request( $argument, $skin, [ 'Cache-Control: no-cache' ], [], $second, $regional );
				same( 'BYPASS; reason=request-headers', $r['cache'], 'Explicit bypass remains authoritative' );
				same( $normalize( $cold['body'] ), $normalize( $r['body'] ), 'Independent uncached body matches profile' );
				$r = $this->request( $argument, $skin, [ 'Cookie: wd_test_preference=private' ], [], $second, $regional );
				check( !in_array( $r['cache'], [ 'HIT', 'MISS' ], true ), 'Cookie veto retains precedence' );
				foreach ( [ [ $second . ' WDUnreviewed/1.0', $language ], [ $second, 'de-DE,de;q=0.9' ] ] as [ $ua, $accept ] ) {
					same( 'MISS', $this->request( $argument, $skin, [], [], $ua, $accept )['cache'], 'Unapproved pair remains exact' );
					same( 'HIT', $this->request( $argument, $skin, [], [], $ua, $accept )['cache'], 'Exact fallback remains reusable' );
				}
				$r = $this->request( $argument, $skin, [ 'Sec-CH-UA: "WD Unknown";v="1"' ], [], $first, $language );
				same( $old[$skin], $r['body'], 'Unreviewed client hint stays in old exact domain' );
				same( 'MISS', $this->request( $outsideMain, $skin, [], [], $first, $language )['cache'], 'Outside-scope exact baseline' );
				same( 'MISS', $this->request( $outsideMain, $skin, [], [], $second, $language )['cache'], 'Outside scope cannot share' );
				echo 'WD_PROFILE_REVIEW ' . json_encode( [ 'language' => $language, 'skin' => $skin,
					'cross_variant_hits' => $hits, 'canonical_local_hit' => true,
					'old_exact_isolated' => true, 'unknown_exact_fallback' => true,
					'outside_scope_exact' => true, 'uncached_body_equal' => true ], JSON_THROW_ON_ERROR ) . "\n";
			}

			// Each real maintenance invocation has its own PHP process, CLI
			// setup, configuration and services; no mocked request context.
			$id = \MediaWiki\Title\Title::newFromText( $argument )->getArticleID();
			check( $id > 0, 'Actual target page exists' );
			$target = '--page-id=' . $id;
			$before = $this->renderCount();
			$vector = $this->profileMaintenance( [ 'Wikidebates:prepareVectorViewCache', $target, '--json' ] );
			check( preg_match( '/"state"\s*:\s*"LOCAL_HIT"/', $vector ), 'Vector CLI local shared hit: ' . $vector );
			foreach ( [ 'android', 'iphone' ] as $device ) {
				$mobile = $this->profileMaintenance( [ 'MinervaFileCache:prewarm', $target, '--device=' . $device, '--skip-valid' ] );
				check( preg_match( '/"LOCAL_HIT"\s*:\s*1\b/', $mobile ), 'Minerva CLI local shared hit: ' . $mobile );
			}
			$this->clearReading( $argument );
			$reading = $this->profileMaintenance( [ 'Wikidebates:prepareReadingCache', $target, '--json' ] );
			check( preg_match( '/"created"\s*:\s*1\b/', $reading ) &&
				preg_match( '/"vector-file"\s*:\s*1\b/', $reading ), 'Reading CLI uses the shared source: ' . $reading );
			same( $before, $this->renderCount(), 'All four actual CLI commands need no skin render' );
			echo 'WD_PROFILE_CLI ' . json_encode( [ 'language' => $language, 'vector_local' => true,
				'android_local' => true, 'iphone_local' => true, 'reading_created' => true,
				'additional_skin_renders' => 0 ], JSON_THROW_ON_ERROR ) . "\n";

			$this->clearReading( $argument );
			$this->assertReading( $argument, 'created', 'vector-file' );
			$probe = json_decode( file_get_contents( $this->state . '/reading-probe.json' ), true, 32, JSON_THROW_ON_ERROR );
			same( hash( 'sha256', $shared['vector'] ), $probe['profile_source_sha256'],
				'Reading uses the shared Vector file, not an old exact file' );

			$this->assertReading( $argument, 'already-valid', 'fragment-cache' );
			// A profile-derived fragment is not an independent authorization.
			// Changing just the profile (not the graph contract) must refuse it.
			$revoked = $review;
			$revoked['review_sha256'] = str_repeat( '4', 64 );
			$write( $revoked );
			$this->assertReading( $argument, 'created', 'vector-file' );
			$probe = json_decode( file_get_contents( $this->state . '/reading-probe.json' ), true, 32, JSON_THROW_ON_ERROR );
			same( hash( 'sha256', $old['vector'] ), $probe['profile_source_sha256'],
				'Revoked fragment rebuilt from independently admitted exact source' );
			$write( $review );
			$this->assertReading( $argument, 'already-valid', 'fragment-cache' );
			$this->clearReading( $argument );
			$this->assertReading( $argument, 'created', 'vector-file' );
			unlink( $path );
			$this->assertReading( $argument, 'created', 'vector-file' );
			$this->assertReading( $argument, 'already-valid', 'fragment-cache' );
			$write( $review );
			echo 'WD_PROFILE_READING_REVOCATION ' . json_encode( [ 'language' => $language,
				'rotated_profile_refused' => true, 'disabled_profile_refused' => true,
				'old_exact_fragment_reusable' => true ], JSON_THROW_ON_ERROR ) . "\n";

			foreach ( [ 'graph_contract', 'environment_sha256', 'language' ] as $field ) {
				$bad = $review;
				$bad[$field] = $field === 'language' ? ( $language === 'fr' ? 'en' : 'fr' ) : str_repeat( '8', 64 );
				$write( $bad );
				foreach ( $cases as [ $skin, $first, $second ] ) {
					$r = $this->request( $argument, $skin, [], [], $first, $language );
					same( 'HIT', $r['cache'], 'Wrong approval retains exact cache' );
					same( $old[$skin], $r['body'], 'Wrong approval cannot read shared file' );
				}
			}
			$bad = $review;
			$bad['cohorts']['desktop'][] = $bad['cohorts']['desktop'][0];
			$write( $bad );
			same( $old['vector'], $this->request( $argument, 'vector', [], [], $desktop, $language )['body'],
				'Malformed duplicate approval remains exact' );
			$revised = $review;
			$revised['review_sha256'] = str_repeat( '6', 64 );
			$write( $revised );
			foreach ( $cases as [ $skin, $first, $second ] ) {
				$this->setFlag( 'late-profile-hint', true );
				try {
					$r = $this->request( $argument, $skin, [], [], $first, $language );
					same( 'BYPASS; reason=profile-changed', $r['cache'], 'Late unsupported profile cannot publish' );
					check( str_contains( $r['body'], 'WD graph readable summary' ), 'Ordinary HTML is still returned' );
				} finally { $this->setFlag( 'late-profile-hint', false ); }
				same( 'MISS', $this->request( $argument, $skin, [], [], $first, $language )['cache'],
					'Rejected late render created no shared entry' );
				same( 'HIT', $this->request( $argument, $skin, [], [], $second, $language )['cache'],
					'Unchanged final profile is reusable' );
			}
			echo 'WD_PROFILE_FINAL ' . json_encode( [ 'language' => $language,
				'late_profile_veto' => true, 'no_publication_on_veto' => true,
				'stable_profile_hit' => true ], JSON_THROW_ON_ERROR ) . "\n";
			// A completely new profile domain, created by real maintenance
			// commands rather than pre-seeded browser requests. In particular
			// Android must create the only mobile file and iPhone must reuse
			// it locally without performing a second HTTP request.
			$coldReview = $review;
			$coldReview['review_sha256'] = str_repeat( '5', 64 );
			$write( $coldReview );
			$before = $this->renderCount();
			$vector = $this->profileMaintenance( [ 'Wikidebates:prepareVectorViewCache', $target, '--json' ] );
			check( preg_match( '/"state"\s*:\s*"CREATED"/', $vector ), 'Vector CLI cold publication: ' . $vector );
			$androidResult = $this->profileMaintenance( [ 'MinervaFileCache:prewarm', $target, '--device=android', '--skip-valid' ] );
			check( preg_match( '/"MISS"\s*:\s*1\b/', $androidResult ), 'Android CLI cold publication: ' . $androidResult );
			same( $before + 2, $this->renderCount(), 'Exactly one Vector and one mobile render' );
			$iphoneResult = $this->profileMaintenance( [ 'MinervaFileCache:prewarm', $target, '--device=iphone', '--skip-valid' ] );
			check( preg_match( '/"LOCAL_HIT"\s*:\s*1\b/', $iphoneResult ), 'iPhone CLI reuses Android publication locally: ' . $iphoneResult );
			$again = $this->profileMaintenance( [ 'Wikidebates:prepareVectorViewCache', $target, '--json' ] );
			check( preg_match( '/"state"\s*:\s*"LOCAL_HIT"/', $again ), 'Vector CLI reuses its own publication locally: ' . $again );
			$this->clearReading( $argument );
			$localCold = json_decode($this->profileMaintenance(['local-preparation-probe', $target]),
				true, 32, JSON_THROW_ON_ERROR);
			same('LOCAL_HIT', $localCold['vector'], 'Reviewed worker detects desktop native file locally');
			check(in_array($localCold['minerva'], ['LOCAL_HIT', 'android=LOCAL_HIT;iphone=LOCAL_HIT'], true),
				'Reviewed worker detects every required mobile variant locally');
			same(null, $localCold['reading'], 'Missing Reading is not admitted or created by the local probe');
			$reading = $this->profileMaintenance( [ 'Wikidebates:prepareReadingCache', $target, '--json' ] );
			$readingReport = json_decode( trim( $reading ), true, 32, JSON_THROW_ON_ERROR );
			same( 1, $readingReport['inspected'] ?? null, 'Reading CLI selects exactly the requested argument' );
			same( 1, $readingReport['statuses']['created'] ?? null, 'Reading CLI creates the new fragment' );
			same( 1, $readingReport['sources']['vector-file'] ?? null, 'Reading CLI uses reviewed HTML' );
			$localWarm = json_decode($this->profileMaintenance(['local-preparation-probe', $target]),
				true, 32, JSON_THROW_ON_ERROR);
			same('already-valid', $localWarm['reading'], 'Reviewed worker detects admitted Reading without child or source render');
			same($localCold['vector'], $localWarm['vector'], 'Desktop admission is unchanged after Reading fill');
			same($localCold['minerva'], $localWarm['minerva'], 'Mobile admission is unchanged after Reading fill');
			foreach ( $cases as [ $skin, $first, $second ] ) {
				same( 'HIT', $this->request( $argument, $skin, [], [], $second, $regional )['cache'],
					'Approved visitor reuses the CLI-created shared file' );
			}
			same( $before + 2, $this->renderCount(), 'No further render for Reading, second device, or visitors' );
			echo 'WD_PROFILE_CLI_COLD ' . json_encode( [ 'language' => $language,
				'vector_created' => true, 'android_created' => true, 'iphone_local' => true,
				'reading_created' => true, 'visitor_hits' => 2, 'total_skin_renders' => 2 ],
				JSON_THROW_ON_ERROR ) . "\n";

			// Compare the previous parent-side delay with deferred child-side
			// pacing using real independent CLI processes and a fresh shared
			// handset domain per variant. A/B order alternates by language.
			// Older Farm pins have no such option; their existing tests above
			// still run. The exact combined CI requires this witness.
			$pacingSource = $cfg['install'] . '/extensions/MinervaFileCache/src/TargetedHttpPacing.php';
			if ( is_file( $pacingSource ) ) {
				$delayMs = 1500;
				$measurements = [];
				$order = $language === 'fr' ? ['parent-delay', 'deferred-delay'] : ['deferred-delay', 'parent-delay'];
				foreach ( $order as $variant ) {
					$pairReview = $review;
					$pairReview['review_sha256'] = hash( 'sha256', 'disposable-paced-pair:' . $variant );
					$write( $pairReview );
					$renderBefore = $this->renderCount();
					$started = hrtime( true );
					$first = $this->profileMaintenance( [ 'MinervaFileCache:prewarm', $target,
						'--device=android', '--skip-valid', '--delay-ms=1500' ] );
					check( preg_match( '/"MISS"\s*:\s*1\b/', $first ), 'Fresh paced fixture Android creates HTML' );
					$firstMs = ( hrtime( true ) - $started ) / 1000000;
					$next = hrtime( true );
					if ( $variant === 'parent-delay' ) {
						usleep( $delayMs * 1000 );
					}
					$second = $this->profileMaintenance( [ 'MinervaFileCache:prewarm', $target,
						'--device=iphone', '--skip-valid', '--delay-ms=1500',
						...( $variant === 'deferred-delay' ? ['--pace-before-http'] : [] ) ] );
					check( preg_match( '/"LOCAL_HIT"\s*:\s*1\b/', $second ), 'Paced fixture iPhone reuses actual shared HTML locally' );
					$secondMs = ( hrtime( true ) - $next ) / 1000000;
					same( $renderBefore + 1, $this->renderCount(), 'Exactly one skin render for both mobile profiles' );
					same( 'HIT', $this->request( $argument, 'minerva', [], [], $iphone, $regional )['cache'],
						'Visitor reuses the actual paced CLI publication' );
					same( $renderBefore + 1, $this->renderCount(), 'Visitor requires no further render' );
					$measurements[$variant] = [
						'android_ms' => round( $firstMs, 2 ),
						'iphone_including_delay_ms' => round( $secondMs, 2 ),
						'pair_ms' => round( $firstMs + $secondMs, 2 ),
						'android' => 'MISS', 'iphone' => 'LOCAL_HIT', 'skin_renders' => 1,
					];
				}
				check( $measurements['parent-delay']['iphone_including_delay_ms'] >= $delayMs,
					'Control includes the entire previous parent delay' );
				echo 'WD_MOBILE_PACING_AB ' . json_encode( [
					'language' => $language, 'delay_ms' => $delayMs, 'order' => $order,
					'measurements' => $measurements, 'scope' => 'disposable-real-cli-shared-profile',
				], JSON_THROW_ON_ERROR ) . "\n";
			}

			// Start a bounded rollout with a new explicitly scoped approval.
			$pageTitle = \MediaWiki\Title\Title::newFromText( $argument );
			$identity = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle( $pageTitle );
			check( is_array( $identity ), 'Current public pilot page identity' );
			$pageDigest = \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile::pageDigest(
				$pageTitle, $identity['pageId'], $identity['revisionId'], $identity['touched'] );
			check( is_string( $pageDigest ), 'Pilot identity digest' );
			$pilot = $review;
			$pilot['scope'] = [ $pageDigest ];
			$write( $pilot );
			foreach ( $cases as [ $skin, $first, $second ] ) {
				same( 'MISS', $this->request( $argument, $skin, [], [], $first, $language )['cache'], 'Approved pilot publishes' );
				same( 'HIT', $this->request( $argument, $skin, [], [], $second, $regional )['cache'], 'Approved pilot shares' );
				same( 'MISS', $this->request( $otherMain, $skin, [], [], $first, $language )['cache'], 'Unapproved main page exact' );
				same( 'MISS', $this->request( $otherMain, $skin, [], [], $second, $language )['cache'], 'Unapproved main page cannot share' );
			}
			$vector = $this->profileMaintenance( [ 'Wikidebates:prepareVectorViewCache', $target, '--json' ] );
			check( preg_match( '/"state"\s*:\s*"LOCAL_HIT"/', $vector ), 'Scoped pilot CLI finds shared entry' );
			$this->clearReading( $argument );
			$this->assertReading( $argument, 'created', 'vector-file' );
			foreach ( [ [], [ $pageDigest, $pageDigest ], [ 'not-a-digest' ],
				[ \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile::pageDigest(
					$pageTitle, $identity['pageId'], $identity['revisionId'] + 1, $identity['touched'] ) ],
				[ \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile::pageDigest(
					$pageTitle, $identity['pageId'], $identity['revisionId'], '20000101000000' ) ],
				[ \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile::pageDigest(
					\MediaWiki\Title\Title::newFromText( $otherMain ), $identity['pageId'], $identity['revisionId'], $identity['touched'] ) ]
			] as $wrongScope ) {
				$bad = $pilot;
				$bad['scope'] = $wrongScope;
				$write( $bad );
				same( $old['vector'], $this->request( $argument, 'vector', [], [], $desktop, $language )['body'],
					'Malformed or different page identity cannot replay pilot HTML' );
			}
			$bad = $pilot;
			unset( $bad['scope'] );
			$write( $bad );
			$this->assertReading( $argument, 'created', 'vector-file' );
			same( $old['vector'], $this->request( $argument, 'vector', [], [], $desktop, $language )['body'],
				'Missing explicit scope cannot admit profile' );
			echo 'WD_PROFILE_PILOT ' . json_encode( [ 'language' => $language,
				'approved_identity_hit' => true, 'other_main_exact' => true, 'cli_local_hit' => true,
				'mismatched_identity_exact' => true, 'malformed_scope_exact' => true,
				'revoked_reading_refused' => true ], JSON_THROW_ON_ERROR ) . "\n";

			$write( $review );
			$this->assertExternalVeto( $argument, 'veto-eligibility', 'extension-veto' );
			$this->setFlag( 'deny-parent', true );
			try {
				foreach ( $cases as [ $skin, $first, $second ] ) {
					$r = $this->request( $argument, $skin, [ 'X-WD-Test-Local-Probe: ' . $skin ], [], $second, $regional );
					check( !in_array( $r['cache'], [ 'HIT', 'MISS' ], true ), 'Denied graph ancestor vetoes shared profile' );
					same( false, json_decode( file_get_contents( $this->state . '/local-probe.json' ), true ),
						'Denied ancestor also vetoes maintenance lookup' );
				}
				$this->clearReading( $argument );
				$this->assertReading( $argument, 'deferred-reviewed-html', null );
			} finally { $this->setFlag( 'deny-parent', false ); }
			foreach ( $cases as [ $skin, $first, $second ] ) {
				$r = $this->request( $argument, $skin, [], [], $second, $regional );
				same( 'HIT', $r['cache'], 'Restored public permission readmits original profile' );
				same( $shared[$skin], $r['body'], 'Same shared bytes after permission restoration' );
			}
			echo 'WD_PROFILE_REVIEW_PROTECTION ' . json_encode( [ 'language' => $language,
				'reading_source_shared' => true, 'review_binding' => true, 'review_rotation' => true,
				'external_veto' => true, 'ancestor_permission_veto' => true, 'local_veto' => true,
				'reading_veto' => true, 'restored_permission_hit' => true ], JSON_THROW_ON_ERROR ) . "\n";
		} finally {
			if ( is_file( $path ) ) { unlink( $path ); }
		}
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
		array $extra = [], bool $publicFill = false ): array {
		$path = $this->state . '/api-resources.json';
		if ( is_file( $path ) ) { unlink( $path ); }
		$ua = $skin === 'minerva'
			? 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36'
			: VectorCacheEligibility::REVIEWED_DESKTOP_UA;
		$query = http_build_query( [
			'action' => 'wikidebatesreading', 'page' => $title, 'useskin' => $skin,
			'uselang' => $this->language, 'format' => 'json', 'formatversion' => 2,
			...( $publicFill ? [ 'publicfill' => 1 ] : [] ),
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
		check( is_array( $data ) && ( $expected === 'public-render-required' ?
			!isset( $data['html'] ) : is_string( $data['html'] ?? null ) ), 'Real API fragment: ' . $label );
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
		check( ( $expected === 'public-render-required' || str_contains( $data['html'], 'WD graph readable summary' ) ) &&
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

	/** New derivation from original durable HTML, even after its native source expired. */
	public function assertReadingRetainedHtml(string $title, string $parent, int $actor,
		string $reader, string $password): void {
		check(getenv('CI') === 'true' && getenv('GITHUB_ACTIONS') === 'true' &&
			getenv('WD_TEST_READING_RETAINED_HTML') === '1' &&
			getenv('WD_TEST_INDEPENDENT_FILE_DEADLINE') === '1' &&
			getenv('WD_TEST_PARENT_FILE_RETENTION') === '1', 'Explicit disposable retained derivation fixture');
		$configPath = $this->state . '/config.json';
		$raw = file_get_contents($configPath);
		$cfg = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		$epoch = hash('sha256', 'fixture-reading-retained-html');
		$cfg['fixture_file_replay'] = ['security_epoch' => $epoch, 'legacy_sources' => []];
		$cfg['fixture_indirect_file_retention'] = $epoch;
		$cfg['fixture_independent_file_deadline'] = $epoch;
		$cfg['fixture_short_parser_ttl'] = 35;
		$cfg['fixture_html_file_ttl'] = 240;
		$cfg['fixture_reading_file_ttl'] = 0;
		$this->fixtureSecurityEpoch($epoch);
		$write = static function (array $config) use ($configPath): void {
			check(file_put_contents($configPath, json_encode($config, JSON_THROW_ON_ERROR)) !== false,
				'Disposable config only');
		};
		$write($cfg);
		$subject = \MediaWiki\Title\Title::newFromText($title);
		$key = hash('sha256', $subject->getPrefixedDBkey());
		$id = $subject->getArticleID();
		check(file_put_contents($this->state . '/shared-reading', $subject->getPrefixedDBkey()) !== false,
			'Count actual target argument parses');
		$paths = [];
		$read = static fn(string $p): array =>
			json_decode(gzdecode(file_get_contents($p)), true, 512, JSON_THROW_ON_ERROR);
		$original = function () use ($key, $read): array {
			$files = [];
			foreach (glob($this->state . '/html/*/' . substr($key, 0, 2) . '/' . $key . '/*.reviewed.cache') as $p) {
				clearstatcache(true, $p);
				$e = $read($p);
				$files[$p] = [hash_file('sha256', $p), fileinode($p), filemtime($p), $e['expires']];
			}
			ksort($files);
			return $files;
		};
		$parses = function (): int {
			$log = $this->state . '/reading-parses.log';
			clearstatcache(true, $log);
			return is_file($log) ? count(file($log)) : 0;
		};
		$probe = function (): array {
			$p = $this->state . '/reading-parser-probe.json';
			if (is_file($p)) { unlink($p); }
			$blank = \MediaWiki\SpecialPage\SpecialPage::getTitleFor('Blankpage')->getPrefixedDBkey();
			$this->request($blank, 'vector', ['X-WD-Test-Reading-Parser: inspect']);
			check(is_file($p), 'Actual native cache observation');
			return json_decode(file_get_contents($p), true, 32, JSON_THROW_ON_ERROR);
		};
		$restore = function () use (&$paths): void {
			foreach ($paths as $p => $temporary) {
				check(!file_exists($p) && rename($temporary, $p), 'Restore exact original disposable payload');
				unset($paths[$p]);
			}
		};
		try {
			$cookies = [];
			$token = $this->editorialRequest('/api.php?action=query&meta=tokens&type=login&format=json', $cookies);
			$loginToken = json_decode($token['body'], true, 512, JSON_THROW_ON_ERROR)['query']['tokens']['logintoken'];
			$login = $this->editorialRequest('/api.php', $cookies, [
				'action' => 'login', 'format' => 'json', 'lgname' => $reader,
				'lgpassword' => $password, 'lgtoken' => $loginToken
			]);
			same('Success', json_decode($login['body'], true, 512, JSON_THROW_ON_ERROR)['login']['result'],
				'Real registered session');
			$headers = ['Cookie: ' . self::cookieHeader($cookies)];
			$this->warm($title, []);
			$this->clearReading($title);
			$files = $original();
			same(2, count($files), 'Both actual HTML source files');
			$entries = [];
			foreach (array_keys($files) as $p) {
				$e = $read($p);
				same(3, $e['retention']['version'] ?? null, 'Original HTML V3 sealed at actual publication');
				same($e['created'] + 240, $e['expires'], 'Original finite HTML file deadline');
				check(is_int($e['publication_source_expires'] ?? null), 'Original native expiry preserved');
				$entries[$e['identity']['skin']] = ['entry' => $e, 'path' => $p];
			}
			$native = $probe();
			check($native['hit'], 'Native page-view cache is genuinely warm');
			$last = max([$native['expires'], ...array_values(array_map(
				static fn(array $e): int => $e['entry']['publication_source_expires'], $entries))]);
			check($last <= time() + 40, 'Real bounded native expiration');
			while (time() <= $last) { usleep(100000); }
			check(!$probe()['hit'], 'Native cache expired without editing any payload or clock');
			$event = json_decode($this->profileMaintenance(['native-file-event', '--page-id=' . $id,
				'--event=purge', '--actor-id=' . $actor]), true, 32, JSON_THROW_ON_ERROR);
			same($event['before']['revision'], $event['after']['revision'], 'Real indirect purge, no editorial change');
			check($event['before']['touched'] < $event['after']['touched'], 'Native touch has changed');
			$cfg['fixture_replay_cache_epoch'] = '20230101000000';
			$write($cfg);
			$before = $parses();
			$this->assertHit($title);
			same($files, $original(), 'Original HTML survives native expiry, purge and runtime epoch rotation');

			$verify = function (string $skin, array $response, int $ttl) use ($key, $read, $entries, $epoch): void {
				$paths = glob($this->state . '/reading/*/' . substr($key, 0, 2) . '/' . $key . '/*.cache');
				same(1, count($paths), 'One derived Reading payload');
				$derived = $read($paths[0]);
				$source = $entries[$skin]['entry'];
				$proof = $derived['metadata']['_graph_html'];
				$p = $proof['retained_html'];
				same(3, $derived['retention']['version'] ?? null, 'New independently authenticated V3 fragment');
				same($epoch, $derived['retention']['security_epoch'], 'Current approved security epoch');
				same($source['retention']['transclusions'], $derived['retention']['transclusions'],
					'Original source revisions, never inferred current ones');
				same($source['reviewed_proof']['stamp'], $proof['stamp'], 'Exact original page-view stamp');
				same($source['reviewed_proof']['body_sha256'], $proof['source_sha256'], 'Original HTML bytes bound');
				same($source['retention']['mac'], $p['source_mac'], 'Original source authentication retained');
				same($source['identity'], $p['identity'], 'Original render identity retained');
				same($source['publication_source_expires'], $p['source_expires'], 'Historical native expiry remains expired');
				same($source['expires'], $proof['expires'], 'Actual original file deadline');
				same($ttl === 0 ? $source['expires'] : min($source['expires'], $derived['created'] + $ttl),
					$derived['expires'], 'Never extend either source file or configured Reading lifetime');
				same($response['html'], $derived['body'], 'Stored bytes equal displayed bytes');
				check(!isset($response['_retained_html']), 'Request-local source never exposed');
			};

			$fragment = $this->readApi($title, 'minerva', 'vector-file', 'expired-native-vector');
			$verify('vector', $fragment, 0);
			$warm = $this->readingSnapshot($title);
			$hit = $this->readApi($title, 'vector', 'fragment-cache', 'expired-native-registered-hit', $headers, true);
			same($fragment['html'], $hit['html'], 'Registered reader shares retained Vector derivation');
			same($warm, $this->readingSnapshot($title), 'HIT leaves original fragment intact');
			$this->clearReading($title);
			$cfg['fixture_reading_file_ttl'] = 60;
			$write($cfg);
			// Temporarily remove just the original Vector file, preserving
			// its inode, bytes, original deadline and native generation.
			$p = $entries['vector']['path'];
			$tmp = $p . '.retained-reading-hidden';
			check(!file_exists($tmp) && rename($p, $tmp), 'Hide only disposable Vector source');
			$paths[$p] = $tmp;
			$fragment = $this->readApi($title, 'vector', 'minerva-file', 'expired-native-minerva', $headers, true);
			$verify('minerva', $fragment, 60);
			// The derived file does not depend on continued physical presence
			// of either HTML source (only its own signed security witness).
			$p = $entries['minerva']['path'];
			$tmp = $p . '.retained-reading-hidden';
			check(!file_exists($tmp) && rename($p, $tmp), 'Hide disposable Minerva source');
			$paths[$p] = $tmp;
			$warm = $this->readingSnapshot($title);
			$hit = $this->readApi($title, 'minerva', 'fragment-cache', 'expired-native-no-html-source');
			same($fragment['html'], $hit['html'], 'Derived file is independent of physical source file');
			same($warm, $this->readingSnapshot($title), 'No replacement on HIT');
			$restore();
			same($files, $original(), 'Exact original HTML bytes, inodes and deadlines unchanged');
			same($before, $parses(), 'All interactive derivations and hits skipped subject parsing');

			// Exercise the real background maintenance entry point, not just
			// the web path. It must not reparse or fetch a full page.
			$this->clearReading($title);
			$report = json_decode($this->profileMaintenance(['Wikidebates:prepareReadingCache',
				'--page-id=' . $id, '--json']), true, 32, JSON_THROW_ON_ERROR);
			same(1, $report['statuses']['created'], 'Background creates from retained HTML');
			same(1, $report['sources']['vector-file'], 'Background observes same source priority');
			$hit = $this->readApi($title, 'vector', 'fragment-cache', 'retained-background-hit');
			$verify('vector', $hit, 60);
			same($before, $parses(), 'No subject parsing in HTTP or background path');
			same($files, $original(), 'Background leaves all source files intact');

			// The existing historical graph/source permissions remain active.
			// An authentic but denied original cannot authorize a new file.
			$this->clearReading($title);
			$this->parentRetentionDeniedTitle($parent);
			try {
				$report = json_decode($this->profileMaintenance(['Wikidebates:prepareReadingCache',
					'--page-id=' . $id, '--json']), true, 32, JSON_THROW_ON_ERROR);
				same(1, $report['statuses']['deferred-reviewed-html'], 'Denied original cannot derive');
				same([], glob($this->state . '/reading/*/' . substr($key, 0, 2) . '/' . $key . '/*.cache'),
					'Denied original creates no new Reading payload');
				same($files, $original(), 'Permission refusal preserves source payloads');
			} finally { $this->parentRetentionDeniedTitle(null); }
			if (getenv('WD_TEST_READING_RETAINED_SECURITY') === '1') {
				// Separate destructive phase, using only the already guarded
				// native event worker and the exact disposable subject.
				$cfg['fixture_reading_file_ttl'] = 0;
				$write($cfg);
				$securityFragment = $this->readApi($title, 'vector', 'vector-file', 'security-original');
				$verify('vector', $securityFragment, 0);
				$payloads = function () use ($title): array {
					return array_filter($this->readingSnapshot($title),
						static fn(string $p): bool => str_ends_with($p, '.cache'), ARRAY_FILTER_USE_KEY);
				};
				$payload = $payloads();
				same(1, count($payload), 'Original signed derived payload before security events');
				$path = array_key_first($payload);
				$sealed = $read($path);
				// A modified descriptor is not authoritative, even if the body
				// is unchanged. Hold only the disposable Reading fill lock to
				// distinguish refusal from legitimate replacement.
				$temporary = $path . '.retained-security-original';
				$lock = fopen(dirname($path) . '/fill.lock', 'c');
				check(is_resource($lock) && flock($lock, LOCK_EX | LOCK_NB), 'Disposable fill fence');
				try {
					check(!file_exists($temporary) && rename($path, $temporary), 'Preserve exact original for corruption test');
					try {
						$forged = $sealed;
						$forged['metadata']['_graph_html']['retained_html']['source_mac'] = str_repeat('0', 64);
						check(file_put_contents($path, gzencode(json_encode($forged, JSON_THROW_ON_ERROR), 3)) !== false &&
							chmod($path, 0600), 'Only disposable derived envelope is corrupted');
						$this->readApi($title, 'minerva', 'parser', 'tampered-retained-provenance', $headers);
					} finally {
						if (is_file($path)) { unlink($path); }
						check(rename($temporary, $path), 'Restore original authenticated payload exactly');
					}
				} finally { fclose($lock); }
				same($payload, $payloads(), 'Corruption refusal restores the original inode and bytes');
				$hit = $this->readApi($title, 'minerva', 'fragment-cache', 'restored-after-tamper', $headers, true);
				same($securityFragment['html'], $hit['html'], 'Original admitted again after restoring exact bytes');

				$event = function (string $name, int $pageId) use ($actor): array {
					$r = json_decode($this->profileMaintenance(['native-file-event', '--page-id=' . $pageId,
						'--event=' . $name, '--actor-id=' . $actor]), true, 32, JSON_THROW_ON_ERROR);
					same($name, $r['event'], 'Actual native event');
					return $r;
				};
				$parentId = \MediaWiki\Title\Title::newFromText($parent)->getArticleID();
				$edited = $event('parent-edit', $parentId);
				check($edited['before']['revision'] !== $edited['after']['revision'], 'Actual parent edit has new revision');
				$nodes = array_column($sealed['metadata']['_graph_html']['stamp']['nodes'], null, 'id');
				same($edited['before']['revision'], $nodes[$parentId]['revision'] ?? null,
					'Original derived fragment binds the historical parent revision');
				$before = $parses();
				$hit = $this->readApi($title, 'vector', 'fragment-cache', 'after-ordinary-parent-save', $headers, true);
				same($securityFragment['html'], $hit['html'], 'Ordinary parent save preserves the derived content');
				same($payload, $payloads(), 'Ordinary parent save does not rewrite derived payload');
				same($before, $parses(), 'Parent save does not cause a new parse for the Reading HIT');
				$this->parentRetentionDeniedTitle($parent);
				try {
					$this->readApi($title, 'minerva', 'parser', 'retained-hit-permission-refusal', $headers);
					same($payload, $payloads(), 'Permission refusal does not replace original derived file');
				} finally { $this->parentRetentionDeniedTitle(null); }
				$hidden = $event('parent-hide', $parentId);
				try {
					same($edited['before']['revision'], $hidden['historical'], 'Real RevDel hides exactly the incorporated revision');
					$this->readApi($title, 'vector', 'parser', 'retained-hit-revdel-refusal', $headers);
					same($payload, $payloads(), 'A real historical visibility reduction refuses replay without rewriting');
					// The same historical revocation must also prevent new
					// publication from either still-present HTML source.
					check(rename($path, $temporary), 'Hide disposable Reading payload only');
					try {
						$report = json_decode($this->profileMaintenance(['Wikidebates:prepareReadingCache',
							'--page-id=' . $id, '--json']), true, 32, JSON_THROW_ON_ERROR);
						same(1, $report['statuses']['deferred-reviewed-html'], 'RevDel also blocks new background derivation');
						same([], $payloads(), 'No new payload from hidden historical revision');
					} finally {
						check(!file_exists($path) && rename($temporary, $path), 'Restore original derived payload');
					}
				} finally { $event('parent-restore', $parentId); }
				$hit = $this->readApi($title, 'minerva', 'fragment-cache', 'restored-historical-revision', $headers, true);
				same($securityFragment['html'], $hit['html'], 'Restored public revision readmits original');
				same($payload, $payloads(), 'RevDel restoration does not change original payload');
				same($files, $original(), 'Original HTML files untouched throughout source security events');

				$event('repair', $id);
				$saved = $event('save', $id);
				check($saved['before']['revision'] !== $saved['after']['revision'], 'Actual own editorial save');
				same([], $payloads(), 'Own revision change hard-invalidates derived Reading payload');
				same([], $original(), 'Own revision change hard-invalidates both HTML files');
				$event('repair', $id);
				$new = $this->readApi($title, 'vector', 'parser', 'after-own-revision-save', $headers);
				same($saved['after']['revision'], $new['revid'], 'Current saved revision is returned after own edit');
				check(str_contains($new['html'], 'WD graph readable summary after own save'),
					'New content is visible rather than the old derived fragment');
				echo "WD_READING_RETAINED_SECURITY=PASS\n";
			}
			echo "WD_READING_RETAINED_HTML=PASS\n";
		} finally {
			$restore();
			$this->clearReading($title);
			$this->setFlag('shared-reading', false);
			file_put_contents($configPath, $raw);
		}
	}

	/** Real independent file lifetime on a ParserCache-only source. */
	public function assertReadingParserDeadline(string $title): void {
		check(getenv('CI') === 'true' && getenv('GITHUB_ACTIONS') === 'true' &&
			getenv('WD_TEST_READING_PARSER_DEADLINE') === '1' &&
			getenv('WD_TEST_INDEPENDENT_FILE_DEADLINE') === '1' &&
			getenv('WD_TEST_PARENT_FILE_RETENTION') === '1', 'Explicit disposable deadline fixture');
		$path = $this->state . '/config.json';
		$raw = file_get_contents($path);
		$cfg = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		$epoch = hash('sha256', 'fixture-reading-parser-independent-deadline');
		$cfg['fixture_file_replay'] = ['security_epoch' => $epoch, 'legacy_sources' => []];
		$cfg['fixture_indirect_file_retention'] = $epoch;
		$cfg['fixture_independent_file_deadline'] = $epoch;
		$cfg['fixture_short_parser_ttl'] = 35;
		$this->fixtureSecurityEpoch($epoch);
		$write = static function (array $config) use ($path): void {
			check(file_put_contents($path, json_encode($config, JSON_THROW_ON_ERROR)) !== false,
				'Disposable config only');
		};
		$name = \MediaWiki\Title\Title::newFromText($title)->getPrefixedDBkey();
		$flag = $this->state . '/shared-reading';
		check(file_put_contents($flag, $name) !== false, 'Observe the actual subject parser only');
		$key = hash('sha256', $name);
		$files = function (string $store) use ($key): array {
			return glob($this->state . '/' . $store . '/*/' . substr($key, 0, 2) . '/' . $key . '/*.cache');
		};
		$parses = function (): int {
			$log = $this->state . '/reading-parses.log';
			clearstatcache(true, $log);
			return is_file($log) ? count(file($log)) : 0;
		};
		$probe = function (): array {
			$p = $this->state . '/reading-parser-probe.json';
			if (is_file($p)) { unlink($p); }
			$blank = \MediaWiki\SpecialPage\SpecialPage::getTitleFor('Blankpage')->getPrefixedDBkey();
			$this->request($blank, 'vector', ['X-WD-Test-Reading-Parser: inspect']);
			check(is_file($p), 'Native cache observation on unrelated special page');
			return json_decode(file_get_contents($p), true, 32, JSON_THROW_ON_ERROR);
		};
		try {
			foreach ([120, 0] as $ttl) {
				$cfg['fixture_reading_file_ttl'] = $ttl;
				$write($cfg);
				$this->clearReading($title);
				same([], $files('html'), 'No full HTML cache source in deadline-only fixture');
				// Real normal view with file-cache bypass, leaving native
				// ParserCache admission and native expiry completely unchanged.
				$this->request($title, 'vector', ['Cache-Control: no-cache']);
				$native = $probe();
				check($native['hit'] && $native['expires'] > time() && $native['expires'] <= time() + 40,
					'Genuine bounded native ParserCache HIT');
				$before = $parses();
				$fragment = $this->readApi($title, 'minerva', 'parser-cache', 'deadline-native-' . $ttl);
				same($before, $parses(), 'Derivation did not parse');
				$paths = $files('reading');
				same(1, count($paths), 'One Reading file');
				$entry = json_decode(gzdecode(file_get_contents($paths[0])), true, 512, JSON_THROW_ON_ERROR);
				same(3, $entry['retention']['version'] ?? null, 'Independent deadline requires original V3 evidence');
				same($native['expires'], $entry['publication_source_expires'] ?? null,
					'Actual source expiry is preserved, not re-signed as current');
				same($native['sha256'], $entry['metadata']['_graph_html']['source_sha256'], 'Original native bytes bound');
				same($ttl === 0 ? PHP_INT_MAX : $entry['created'] + $ttl, $entry['expires'],
					'Exact configured Reading file TTL, not native parser TTL');
				$original = $this->readingSnapshot($title);
				// Wait for the real cache to expire. No forged timestamp, no
				// manual modification of the immutable file or native cache.
				while (time() <= $native['expires']) { usleep(100000); }
				check(!$probe()['hit'], 'Native ParserCache genuinely expired');
				$hit = $this->readApi($title, 'vector', 'fragment-cache', 'deadline-after-native-expiry-' . $ttl);
				same($fragment['html'], $hit['html'], 'Reading survives native expiry');
				same($before, $parses(), 'Expired native source does not cause a parse on Reading HIT');
				same($original, $this->readingSnapshot($title), 'Original bytes, inode and deadlines unchanged');
				echo 'WD_READING_PARSER_DEADLINE ' . json_encode([
					'file_ttl' => $ttl, 'native_expires' => $native['expires'],
					'file_expires' => $entry['expires'], 'source' => $hit['source']
				], JSON_THROW_ON_ERROR) . "\n";
			}
			echo "WD_READING_PARSER_DEADLINE=PASS\n";
		} finally {
			$this->clearReading($title);
			$this->setFlag('shared-reading', false);
			file_put_contents($path, $raw);
		}
	}

	/** Real browser on the same isolated native wiki; no mocked JS or API. */
	private function readingBrowser(string $title, string $neutral, string $reader, string $password,
		string $mode): void {
		check(getenv('CI') === 'true' && getenv('GITHUB_ACTIONS') === 'true' &&
			getenv('WD_TEST_DISPOSABLE_MARIADB') === '1' &&
			getenv('WD_TEST_READING_REAL_BROWSER') === '1' &&
			in_array($mode, ['cold', 'blocked'], true), 'Explicit disposable real browser fixture');
		$log = $this->state . '/reading-browser-' . $mode . '.log';
		$transport = $this->state . '/reading-browser-transport.jsonl';
		$observe = $this->state . '/reading-browser-observe';
		check(file_put_contents($transport, '') === 0 && touch($observe), 'Observe actual browser wire facts');
		$process = proc_open(['node', __DIR__ . '/readingRealBrowser.cjs'],
			[['pipe', 'r'], ['file', $log, 'w'], ['file', $log, 'a']], $pipes, null, getenv());
		check(is_resource($process), 'Start actual Chromium integration');
		try {
			// Ephemeral disposable account only; never include password on the
			// command line, in logs, artifacts or GitHub Actions variables.
			$input = json_encode(['origin' => $this->origin, 'language' => $this->language,
				'title' => $title, 'neutral' => $neutral, 'reader' => $reader,
				'password' => $password, 'mode' => $mode, 'transportFile' => $transport], JSON_THROW_ON_ERROR);
			check(fwrite($pipes[0], $input) === strlen($input), 'Private browser input');
			fclose($pipes[0]);
			$deadline = hrtime(true) + 90000000000;
			do {
				$status = proc_get_status($process);
				if (!$status['running']) { break; }
				usleep(50000);
			} while (hrtime(true) < $deadline);
			if ($status['running']) {
				proc_terminate($process, 9);
				echo file_get_contents($log);
				echo 'WD_READING_BROWSER_ORIGIN ' . file_get_contents($transport) . "\n";
				throw new RuntimeException('Disposable browser exceeded 90 seconds');
			}
			$result = file_get_contents($log);
			echo $result;
			if ($status['exitcode'] !== 0) {
				echo 'WD_READING_BROWSER_ORIGIN ' . file_get_contents($transport) . "\n";
			}
			check($status['exitcode'] === 0 &&
				str_contains($result, 'WD_READING_REAL_BROWSER_' . strtoupper($mode) . '=PASS'),
				'Actual Chromium checks: ' . $mode);
		} finally {
			if (is_resource($pipes[0])) { fclose($pipes[0]); }
			proc_close($process);
			if (is_file($observe)) { unlink($observe); }
		}
	}

	/** Exercise real authenticated GETs; no mock user or simulated fragment hit. */
	public function assertSharedRegisteredReading( string $title, string $reader, string $password,
		?string $browserNeutral = null ): void {
		$cookies = [];
		$token = $this->editorialRequest( '/api.php?action=query&meta=tokens&type=login&format=json', $cookies );
		$loginToken = json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['logintoken'];
		$login = $this->editorialRequest( '/api.php', $cookies, [
			'action' => 'login', 'format' => 'json', 'lgname' => $reader,
			'lgpassword' => $password, 'lgtoken' => $loginToken,
		] );
		same( 'Success', json_decode( $login['body'], true, 512, JSON_THROW_ON_ERROR )['login']['result'],
			'Actual disposable Reading account authenticated' );
		$who = $this->editorialRequest( '/api.php?action=query&meta=userinfo&format=json', $cookies );
		$info = json_decode( $who['body'], true, 512, JSON_THROW_ON_ERROR )['query']['userinfo'];
		check( $info['id'] > 0 && $info['name'] === $reader && $cookies !== [],
			'Native userinfo confirms the registered session' );
		$headers = [ 'Cookie: ' . self::cookieHeader( $cookies ) ];
		$parseCount = function (): int {
			$path = $this->state . '/reading-parses.log';
			clearstatcache( true, $path );
			return is_file( $path ) ? count( file( $path ) ) : 0;
		};
		$this->clearReading( $title );
		try {
			$public = $this->readApi( $title, 'vector', 'parser', 'registered-fixture-public' );
			$warm = $this->readingSnapshot( $title );
			$this->readApi( $title, 'vector', 'parser', 'registered-disabled-warm', $headers );
			same( $warm, $this->readingSnapshot( $title ), 'Default registered path does not modify public files' );
			$this->setFlag( 'shared-reading', true );
			check( file_put_contents( $this->state . '/shared-reading',
				\MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey() ) !== false,
				'Observe actual parser activity only for the target argument' );
			$assertHit = function ( array $expected, string $label ) use ( $title, $headers, $parseCount, $reader ): void {
				$files = $this->readingSnapshot( $title );
				$before = $parseCount();
				foreach ( [ 'vector', 'minerva' ] as $skin ) {
					$hit = $this->readApi( $title, $skin, 'fragment-cache', $label . '-' . $skin, $headers, true );
					same( $expected['html'], $hit['html'], 'Registered reader receives the canonical public bytes' );
					same( $expected['revid'], $hit['revid'], 'Registered reader receives the saved revision' );
					check( !str_contains( $hit['html'], 'id="Parent_debates"' ) &&
						!str_contains( $hit['html'], 'mw-editsection' ) && !str_contains( $hit['html'], $reader ),
						'No parent section, edit controls or fixture username in shared fragment' );
				}
				same( $before, $parseCount(), 'Registered file HIT does not invoke the parser' );
				same( $files, $this->readingSnapshot( $title ), 'Registered HIT does not replace or extend files' );
			};
			$assertHit( $public, 'registered-direct' );
			$before = $parseCount();
			$this->readApi( $title, 'vector', 'parser', 'registered-no-cache', [ ...$headers, 'Cache-Control: no-cache' ] );
			check( $parseCount() > $before, 'The parse counter observes actual fallback' );
			same( $warm, $this->readingSnapshot( $title ), 'Registered bypass does not publish' );
			// Temporarily hide only exact disposable fixture payloads; keep
			// their generations, inodes, deadlines and bytes intact.
			$key = hash( 'sha256', \MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey() );
			$paths = [];
			$sourceFiles = function () use ( $key ): array {
				$files = [];
				foreach ( glob( $this->state . '/html/*/' . substr( $key, 0, 2 ) . '/' . $key . '/*.reviewed.cache' ) as $path ) {
					clearstatcache( true, $path );
					check( is_file( $path ) && !is_link( $path ), 'Disposable reviewed source' );
					$entry = json_decode( gzdecode( file_get_contents( $path ) ), true, 512, JSON_THROW_ON_ERROR );
					$files[$path] = [ $entry['identity']['skin'], hash_file( 'sha256', $path ), fileinode( $path ),
						filemtime( $path ), $entry['expires'] ];
				}
				ksort( $files );
				return $files;
			};
			$original = $sourceFiles();
			check( count( $original ) >= 2 && in_array( 'minerva', array_column( $original, 0 ), true ) &&
				in_array( 'vector', array_column( $original, 0 ), true ), 'Both actual source skins exist' );
			$hide = function ( string $skin ) use ( $original, &$paths ): void {
				foreach ( $original as $path => $facts ) {
					if ( $skin !== 'all' && $facts[0] !== $skin ) { continue; }
					$temporary = $path . '.shared-reading-hidden';
					check( !file_exists( $temporary ) && rename( $path, $temporary ), 'Hide only disposable source payload' );
					$paths[$path] = $temporary;
				}
			};
			$restore = function () use ( &$paths ): void {
				foreach ( $paths as $path => $temporary ) {
					check( !file_exists( $path ) && rename( $temporary, $path ), 'Restore exact disposable source payload' );
					unset( $paths[$path] );
				}
			};
			try {
				foreach ( [ [ 'both', null, 'vector-file' ], [ 'vector-only', 'minerva', 'vector-file' ],
					[ 'minerva-only', 'vector', 'minerva-file' ] ] as [ $label, $hiddenSkin, $source ] ) {
					if ( $hiddenSkin !== null ) { $hide( $hiddenSkin ); }
					$available = $sourceFiles();
					foreach ( [ [ 'anonymous', [] ], [ 'registered', $headers ] ] as [ $audience, $extra ] ) {
						$this->clearReading( $title );
						$before = $parseCount();
						$derived = $this->readApi( $title, 'minerva', $source, $label . '-' . $audience, $extra, $audience === 'registered' );
						same( $before, $parseCount(), 'File-first derivation never parses the subject' );
						same( $public['revid'], $derived['revid'], 'File-first derivation uses the saved revision' );
						$assertHit( $derived, $label . '-' . $audience . '-hit' );
						$warmAnonymous = $this->readApi( $title, 'vector', 'fragment-cache', $label . '-anonymous-hit' );
						same( $derived['html'], $warmAnonymous['html'], 'One public fragment for both audiences' );
						same( $available, $sourceFiles(), 'No full source file is modified by Reading' );
					}
					$restore();
				}
				$this->clearReading( $title );
				$hide( 'all' );
				$parserProbe = function ( string $mode ): array {
					$path = $this->state . '/reading-parser-probe.json';
					if ( is_file( $path ) ) { unlink( $path ); }
					$blank = \MediaWiki\SpecialPage\SpecialPage::getTitleFor( 'Blankpage' )->getPrefixedDBkey();
					$this->request( $blank, 'vector', [ 'X-WD-Test-Reading-Parser: ' . $mode ] );
					check( is_file( $path ), 'Native disposable ParserCache probe executed' );
					return json_decode( file_get_contents( $path ), true, 512, JSON_THROW_ON_ERROR );
				};
				$native = $parserProbe( 'inspect' );
				if ( is_file( $this->state . '/reading-parser-diagnostic.json' ) ) {
					echo 'WD_READING_PARSER_DIAGNOSTIC ' . file_get_contents( $this->state . '/reading-parser-diagnostic.json' ) . "\n";
				}
				check( $native['hit'] && $native['revision'] === $public['revid'] &&
					$native['expires'] > time(), 'Native page-view ParserCache is really warm' );
				foreach ( [ [ 'anonymous', [] ], [ 'registered', $headers ] ] as [ $audience, $extra ] ) {
					$this->clearReading( $title );
					$before = $parseCount();
					$fromParser = $this->readApi( $title, 'minerva', 'parser-cache', 'parser-cache-only-' . $audience, $extra,
						$audience === 'registered' );
					same( $before, $parseCount(), 'Native ParserCache-only source did not parse the argument' );
					same( $public['revid'], $fromParser['revid'], 'ParserCache derivation uses the current revision' );
					// The witness belongs to the actual warm cache, not a new
					// render that merely happens to use the same revision.
					$files = array_filter( array_keys( $this->readingSnapshot( $title ) ),
						static fn ( $path ) => str_ends_with( $path, '.cache' ) );
					same( 1, count( $files ), 'Exactly one canonical Reading payload from ParserCache' );
					$entry = json_decode( gzdecode( file_get_contents( reset( $files ) ) ), true, 512, JSON_THROW_ON_ERROR );
					$proof = $entry['metadata']['_graph_html'];
					same( 'page-view', $proof['stamp']['reason'], 'Preserve original native reason' );
					same( $native['sha256'], $proof['source_sha256'], 'Bind original cached ParserOutput bytes' );
					same( $native['expires'], $proof['expires'], 'Preserve original parser source deadline' );
					check( $entry['expires'] <= $native['expires'] &&
						$proof['parser_output']['version'] === 1, 'Strict new source cannot extend deadline' );
					$assertHit( $fromParser, 'parser-cache-' . $audience . '-hit' );
					$anonymousHit = $this->readApi( $title, 'vector', 'fragment-cache', 'parser-cache-anonymous-hit' );
					same( $fromParser['html'], $anonymousHit['html'], 'Common ParserCache-derived public fragment' );
				}
				same( $native, $parserProbe( 'inspect' ), 'Native ParserCache itself is untouched' );

				// A user-sensitive transform must not be used by the public
				// ParserCache projection or publish any personalized bytes.
				$this->clearReading( $title );
				$cold = $this->readingSnapshot( $title );
				$this->setFlag( 'reading-private-transform', true );
				try {
					$private = $this->readApi( $title, 'vector', 'parser', 'unreviewed-post-cache-transform', $headers );
					check( str_contains( $private['html'], 'PRIVATE_FIXTURE_MARKER' ),
						'The actual private transform ran only on the private fallback' );
					same( $cold, $this->readingSnapshot( $title ), 'Private transformed bytes never enter shared files' );
				} finally { $this->setFlag( 'reading-private-transform', false ); }

				$evicted = $parserProbe( 'evict' );
				check( $evicted['hit'] && $evicted['after'] === false && !$parserProbe( 'inspect' )['hit'],
					'Actual native ParserCache miss, without a fake rejection hook' );
				$before = $parseCount();
				$this->readApi( $title, 'minerva', 'parser', 'registered-all-caches-cold', $headers );
				check( $parseCount() > $before, 'Only after the real cache miss is the subject parsed' );
				same( $cold, $this->readingSnapshot( $title ), 'Registered cold fallback still does not publish private output' );
				check( !$parserProbe( 'inspect' )['hit'], 'Private API fallback did not repopulate public ParserCache' );
				$before = $parseCount();
				$required = $this->readApi( $title, 'minerva', 'public-render-required', 'registered-negotiate-cold', $headers, true );
				same( $before, $parseCount(), 'Registered negotiation performs no unnecessary private parse' );
				same( $cold, $this->readingSnapshot( $title ), 'Negotiation does not publish private output' );
				same( $public['pageid'], $required['pageid'], 'Requested public subject is bound to the authorized argument' );
				same( $public['revid'], $required['revid'], 'Requested public subject is bound to its current revision' );
				// Same real cookie-free GET as the browser, with a deliberately
				// user-sensitive hook still enabled in the separate HTTP worker.
				$this->setFlag( 'reading-private-transform', true );
				try {
					$fresh = $this->readApi( $title, 'vector', 'parser', 'public-cold-negotiated' );
				} finally { $this->setFlag( 'reading-private-transform', false ); }
				same( $before + 1, $parseCount(), 'Exactly one new subject parse on negotiated complete miss' );
				check( !str_contains( $fresh['html'], 'PRIVATE_FIXTURE_MARKER' ), 'Public request never runs as the reader' );
				same( $required['pageid'], $fresh['pageid'], 'Public result matches authorized subject' );
				same( $required['revid'], $fresh['revid'], 'Public result matches authorized revision' );
				$assertHit( $fresh, 'fresh-public-hit' );
				$who = $this->editorialRequest( '/api.php?action=query&meta=userinfo&format=json', $cookies );
				same( $reader, json_decode( $who['body'], true, 512, JSON_THROW_ON_ERROR )['query']['userinfo']['name'],
					'Original registered session remains logged in after the public fill' );
				echo "WD_READING_PUBLIC_COLD_FILL=PASS\n";
				$this->clearReading( $title );
				if (getenv('WD_TEST_READING_REAL_BROWSER') === '1') {
					check($browserNeutral !== null, 'Neutral real browser page supplied');
					foreach (['cold', 'blocked'] as $mode) {
						$this->clearReading($title);
						if ($parserProbe('inspect')['hit']) { $parserProbe('evict'); }
						check(!$parserProbe('inspect')['hit'], 'Actual native cache empty before browser');
						$before = $parseCount();
						$empty = $this->readingSnapshot($title);
						$this->setFlag('reading-private-transform', true);
						$blocked = $this->state . '/reading-browser-public-blocked';
						try {
							if ($mode === 'blocked') {
								check(touch($blocked), 'Fail only the disposable public HTTP producer');
							}
							$this->readingBrowser($title, $browserNeutral, $reader, $password, $mode);
						} finally {
							if (is_file($blocked)) { unlink($blocked); }
							$this->setFlag('reading-private-transform', false);
						}
						same($before + 1, $parseCount(), 'Exactly one real subject parse for browser ' . $mode);
						if ($mode === 'cold') {
							$hit = $this->readApi($title, 'minerva', 'fragment-cache', 'browser-published-anonymous-hit');
							check(!str_contains($hit['html'], 'PRIVATE_FIXTURE_MARKER'), 'Browser produced genuinely shared public file');
							$assertHit($hit, 'browser-published-shared-hit');
						} else {
							same($empty, $this->readingSnapshot($title), 'Failed public browser request never stores private fallback');
						}
					}
					$this->clearReading($title);
					echo "WD_READING_REAL_BROWSER=PASS\n";
				}
				echo "WD_READING_NATIVE_PARSER_CACHE=PASS\n";
			} finally {
				$restore();
			}
			same( $original, $sourceFiles(), 'All source files retain their original bytes, inode and deadline' );
			// Rewarm native ParserCache for later independent regression cases.
			$this->request( $title, 'vector', [ 'Cache-Control: no-cache' ] );
			$derived = $this->assertReading( $title, 'created', 'vector-file' );
			$assertHit( $derived, 'registered-background-derived' );
			echo "WD_REGISTERED_READING_REPLAY=PASS\n";
			echo "WD_READING_FILE_FIRST=PASS\n";
		} finally {
			$this->setFlag( 'shared-reading', false );
			$this->clearReading( $title );
		}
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
	/** Three real HTTP variants and targeted CLI reads; no skin render on hits. */
	public function parentRetentionSnapshot( string $title, bool $warmIphone = false, int $expectedFiles = 3 ): array {
		$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1';
		if ( $warmIphone ) {
			same( 'MISS', $this->request( $title, 'minerva', [], [], $iphone )['cache'], 'Cold iPhone exact file' );
		}
		$before = $this->renderCount();
		$cases = [
			'vector' => [ 'vector', VectorCacheEligibility::REVIEWED_DESKTOP_UA ],
			'android' => [ 'minerva', 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36' ],
			'iphone' => [ 'minerva', $iphone ],
		];
		$result = [];
		foreach ( $cases as $name => [ $skin, $ua ] ) {
			$r = $this->request( $title, $skin, [], [], $ua );
			same( 'HIT', $r['cache'], 'Actual retained HTML hit: ' . $name );
			$this->transport( $r );
			$result[$name] = hash( 'sha256', $r['body'] );
		}
		$id = \MediaWiki\Title\Title::newFromText( $title )->getArticleID();
		$target = '--page-id=' . $id;
		$r = $this->profileMaintenance( [ 'Wikidebates:prepareVectorViewCache', $target, '--json' ] );
		check( preg_match( '/"state"\s*:\s*"LOCAL_HIT"/', $r ), 'Actual retained Vector CLI local hit' );
		foreach ( [ 'android', 'iphone' ] as $device ) {
			$r = $this->profileMaintenance( [ 'MinervaFileCache:prewarm', $target, '--device=' . $device, '--skip-valid' ] );
			check( preg_match( '/"LOCAL_HIT"\s*:\s*1\b/', $r ), 'Actual retained mobile CLI hit ' . $device );
		}
		same( $before, $this->renderCount(), 'Three HTTP and CLI hits require no new skin render' );
		$key = hash( 'sha256', \MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey() );
		$files = [];
		foreach ( glob( $this->state . '/html/*/' . substr( $key, 0, 2 ) . '/' . $key . '/*' ) as $path ) {
			if ( !str_ends_with( $path, '.reviewed.cache' ) && basename( $path ) !== 'generation' ) { continue; }
			clearstatcache( true, $path );
			$files[$path] = [ hash_file( 'sha256', $path ), fileinode( $path ), filemtime( $path ) ];
		}
		check( count( array_filter( array_keys( $files ), static fn ( $path ) =>
			str_ends_with( $path, '.reviewed.cache' ) ) ) === $expectedFiles, 'Exact number of reviewed HTML files' );
		ksort( $files );
		$result['files'] = $files;
		return $result;
	}

	/** Only an exact, clean, disposable CI checkout can run the local release fixture. */
	private function fileReplayGit(string $root, array $args): string {
		$process = proc_open(['git', '-C', $root, ...$args],
			[['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
		check(is_resource($process), 'Start disposable Git command');
		fclose($pipes[0]);
		$out = stream_get_contents($pipes[1]);
		$error = stream_get_contents($pipes[2]);
		fclose($pipes[1]);
		fclose($pipes[2]);
		same(0, proc_close($process), 'Disposable Git command: ' . implode(' ', $args) . ': ' . $error);
		return trim($out);
	}

	/**
	 * Construct two local successor commits, then restore the starting
	 * checkout. The HTTP server and CLI children will actually load each
	 * successor after a fast-forward. No network, updater or production.
	 */
	private function fileReplayReleaseFixture(array $cfg): array {
		$workspace = realpath((string)getenv('GITHUB_WORKSPACE'));
		$root = realpath(dirname(__DIR__));
		$farm = is_string($workspace) && getenv('GITHUB_REPOSITORY') === 'wikidebates/MinervaNeue'
			? realpath($workspace . '/farm') : $workspace;
		check(getenv('GITHUB_ACTIONS') === 'true' && getenv('CI') === 'true' &&
			getenv('WD_TEST_DISPOSABLE_MARIADB') === '1' &&
			getenv('WD_TEST_PARENT_FILE_RETENTION') === '1' &&
			is_string($workspace) && is_string($farm) && is_string($root) &&
			($farm === $workspace || $farm === $workspace . '/farm') &&
			$farm === realpath($cfg['install']) &&
			$root === realpath($farm . '/extensions/Wikidebates') &&
			!is_file($farm . '/LocalSettings.php'),
			'Actual release experiment is restricted to the disposable CI clone');
		same($root, $this->fileReplayGit($root, ['rev-parse', '--show-toplevel']), 'Exact Core clone');
		same('', $this->fileReplayGit($root, ['status', '--porcelain', '--untracked-files=no']), 'Clean tracked files');
		$base = $this->fileReplayGit($root, ['rev-parse', 'HEAD']);
		check(preg_match('/\A[a-f0-9]{40}\z/D', $base) === 1, 'Starting Core commit');
		$maintenance = 'maintenance/prepareParallelCaches.php';
		$renderer = 'debatephp/src/ArgumentRenderer.php';
		$files = [$maintenance, $renderer];
		$commit = static function (string $file, string $message) use ($root): array {
			return ['-c', 'user.name=Disposable replay fixture', '-c', 'user.email=fixture@example.invalid',
				'-c', 'commit.gpgsign=false', 'commit', '--only', '-m', $message, '--', $file];
		};
		try {
			$code = file_get_contents($root . '/' . $maintenance);
			check(is_string($code) && str_starts_with($code, '<?php') && !str_ends_with(trim($code), '?>'),
				'Supported maintenance PHP fixture');
			check(file_put_contents($root . '/' . $maintenance, $code . "\n// Disposable file-replay maintenance release.\n") !== false,
				'Change real maintenance PHP source');
			$this->fileReplayGit($root, $commit($maintenance, 'Fixture maintenance release'));
			$first = $this->fileReplayGit($root, ['rev-parse', 'HEAD']);
			same($maintenance, $this->fileReplayGit($root, ['diff', '--name-only', $base, $first]), 'Maintenance-only first release');
			$code = file_get_contents($root . '/' . $renderer);
			$needle = "\t\treturn implode('', " . '$pieces' . ");";
			$replacement = "\t\t" . '$pieces[]' . " = '<div class=\"wd-replay-fixture\">WD_REPLAY_RENDER_V2</div>';\n" . $needle;
			check(is_string($code) && substr_count($code, $needle) === 1, 'Exact renderer fixture boundary');
			check(file_put_contents($root . '/' . $renderer, str_replace($needle, $replacement, $code)) !== false,
				'Change actual argument renderer output');
			$this->fileReplayGit($root, $commit($renderer, 'Fixture renderer release'));
			$second = $this->fileReplayGit($root, ['rev-parse', 'HEAD']);
			same($renderer, $this->fileReplayGit($root, ['diff', '--name-only', $first, $second]), 'Renderer-only second release');
			return ['root' => $root, 'base' => $base, 'first' => $first, 'second' => $second];
		} finally {
			// Only the two fixture paths may have been changed. Keep all
			// other tracked and untracked files intact.
			$this->fileReplayGit($root, ['restore', '--source=HEAD', '--', ...$files]);
			$this->fileReplayGit($root, ['checkout', '--detach', $base]);
			same('', $this->fileReplayGit($root, ['status', '--porcelain', '--untracked-files=no']), 'Restored fixture checkout');
		}
	}

	private function fileReplayFastForward(array $fixture, string $from, string $to): void {
		$root = $fixture['root'];
		same($fixture[$from], $this->fileReplayGit($root, ['rev-parse', 'HEAD']), 'Exact previous fixture commit');
		$this->stopServer();
		$this->fileReplayGit($root, ['merge', '--ff-only', $fixture[$to]]);
		same($fixture[$to], $this->fileReplayGit($root, ['rev-parse', 'HEAD']), 'Real fast-forward to exact successor');
		$this->startServer();
	}

	/** Real HTTP/CLI replay across a disposable SQL certification rotation. */
	public function parentRetentionAcrossRelease( string $title, string $formerParent, string $neutralTitle,
		string $neutralDerivedTitle, string $createdTitle, string $rankingTitle, string $rankingSource,
		string $sharedTitle, array $portalHistoricalSources, callable $refreshSources, callable $editRankingSource ): void {
		$before = $this->parentRetentionSnapshot( $title );
		$reading = $this->targetedFragmentFiles( $title );
		$fragment = $this->readApi( $title, 'minerva', 'fragment-cache', 'before-release' );
		$path = $this->state . '/config.json';
		$raw = file_get_contents( $path );
		$cfg = json_decode( $raw, true, 32, JSON_THROW_ON_ERROR );
		$originalContract = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview::readerContract(
			$cfg['review'], $this->language );
		check( is_string( $originalContract ), 'Original disposable contract' );
		$securityEpoch = hash( 'sha256', 'disposable-file-security-epoch' );
		$legacy = [];
		$count = 0;
		foreach ( [ 'html' => $before['files'], 'reading' => $reading ] as $kind => $files ) {
			foreach ( $files as $file => $facts ) {
				if ( !str_ends_with( $file, '.cache' ) ) { continue; }
				$entry = json_decode( gzdecode( file_get_contents( $file ) ), true, 512, JSON_THROW_ON_ERROR );
				same( 1, $entry['retention']['version'], 'Actual original V1 publication' );
				$source = \MediaWiki\Extension\Wikidebates\Reading\FileReplayPolicy::legacySource(
					$entry['identity'], $kind );
				check( is_string( $source ), 'Exact fixture predecessor identity' );
				$legacy[$source] = $securityEpoch;
				$count++;
			}
		}
		same( 4, $count, 'Three HTML and one direct Reading predecessor' );
		$cfg['fixture_file_replay'] = [ 'security_epoch' => $securityEpoch, 'legacy_sources' => $legacy ];
		$cfg['fixture_replay_cache_epoch'] = '20210101000000';
		$cfg['review']['reader_review_sha256'] = hash( 'sha256', 'disposable-successor-reader-review' );
		$nextContract = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview::readerContract(
			$cfg['review'], $this->language );
		check( is_string( $nextContract ) && $nextContract !== $originalContract, 'Distinct live successor contract' );
		$db = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphStore::database();
		$factory = \MediaWiki\MediaWikiServices::getInstance()->getDBLoadBalancerFactory();
		$publish = static function ( string $contract ) use ( $db, $factory ): void {
			$epoch = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal::epoch( $db );
			$factory->commitPrimaryChanges( __METHOD__ );
			check( \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal::checkpoint(
				$db, $epoch, $contract, time() + 300, time() ), 'Disposable checkpoint only' );
			$factory->commitPrimaryChanges( __METHOD__ );
		};
		$write = static function ( array $values ) use ( $path ): void {
			check( file_put_contents( $path, json_encode( $values, JSON_THROW_ON_ERROR ) ) !== false,
				'Disposable config updated' );
		};
		$fixture = getenv('WD_TEST_FILE_REPLAY_CHECKOUT') === '1' ? $this->fileReplayReleaseFixture($cfg) : null;
		$profilePath = $this->state . '/profile-review.json';
		check(!file_exists($profilePath), 'No prior disposable profile review');
		$writeProfile = static function (array $review) use ($profilePath): void {
			check(file_put_contents($profilePath, json_encode($review, JSON_THROW_ON_ERROR)) !== false,
				'Write only the disposable independent profile review');
		};
		$observeProfile = function () use ($sharedTitle): string {
			$probe = $this->state . '/profile-environment.json';
			if (is_file($probe)) { unlink($probe); }
			$this->request($sharedTitle, 'vector', ['Cache-Control: no-cache', 'X-WD-Test-Profile-Environment: yes']);
			check(is_file($probe), 'Independent current environment observation completed');
			$digest = json_decode(file_get_contents($probe), true, 16, JSON_THROW_ON_ERROR);
			check(is_string($digest) && preg_match('/\A[a-f0-9]{64}\z/D', $digest), 'Actual profile environment digest');
			return $digest;
		};
		$completed = false;
		try {
			if ($fixture !== null) {
				$this->fileReplayFastForward($fixture, 'base', 'first');
			}
			$publish( $nextContract );
			$this->setFlag( 'rotate-domain', true );
			$write( $cfg );
			same( $before, $this->parentRetentionSnapshot( $title ), 'Original HTML bytes/inode/mtime survive contract and epochs' );
			same( $fragment['html'], $this->readApi( $title, 'vector', 'fragment-cache', 'after-release' )['html'],
				'Original Reading survives contract and epochs' );
			same( $reading, $this->targetedFragmentFiles( $title ), 'Original Reading file unchanged' );
			$renderBeforeCoverage = $this->renderCount();
			$coverage = json_decode( $this->profileMaintenance( [ 'coverage' ] ), true, 32, JSON_THROW_ON_ERROR );
			check( $coverage['complete'] === true && $coverage['groups']['arguments']['joint']['all-admitted'] > 0,
				'Passive coverage recognizes the original admitted predecessor files' );
			foreach ( $coverage['groups'] as $group ) {
				same( $group['selected'], $group['checked'] + $group['excluded_or_changed'], 'Coverage accounts for selected pages' );
				same( $group['checked'], array_sum( $group['joint'] ), 'Coverage accounts for observed pages' );
			}
			same( $renderBeforeCoverage, $this->renderCount(), 'Coverage never renders' );
			same( $before, $this->parentRetentionSnapshot( $title ), 'Coverage preserves HTML' );
			same( $reading, $this->targetedFragmentFiles( $title ), 'Coverage preserves Reading' );
			if ($fixture !== null) {
				// Publish a genuinely graph-independent page under the first
				// new security review, then keep those original files across the
				// second real runtime/contract change. No synthetic stamp/seal.
				$this->warm($neutralTitle, ['WD ordinary retained neutral text']);
				$neutralBefore = $this->parentRetentionSnapshot($neutralTitle, true);
				$neutralFiles = array_filter($neutralBefore['files'],
					static fn(string $path): bool => str_ends_with($path, '.cache'), ARRAY_FILTER_USE_KEY);
				same(3, count($neutralFiles), 'Three real neutral HTML files');
				foreach (array_keys($neutralFiles) as $file) {
					$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
					same(3, $entry['retention']['version'], 'New neutral source-bearing seal');
					$stamp = $entry['reviewed_proof']['stamp'];
					same(2, $stamp['version'], 'Original neutral parser proof is V2');
					same(null, $stamp['epoch'], 'No graph dependency in original neutral file');
					same([], $stamp['nodes'], 'No graph nodes in original neutral file');
					same(null, $stamp['recent_sample'], 'Not a recent ranking proof');
				}
				// Separate real direct and derived Reading publications. Do
				// not mutate an existing payload to create a different proof.
				$neutralDirect = $this->readApi($neutralTitle, 'vector', 'parser', 'neutral-direct-cold');
				$this->warm($neutralDerivedTitle, ['WD ordinary retained neutral text']);
				$neutralDerived = $this->assertReading($neutralDerivedTitle, 'created', 'vector-file');
				$neutralReading = [];
				foreach ([$neutralTitle => 'wikidebates-current-api-parse', $neutralDerivedTitle => 'page-view'] as $name => $reason) {
					$files = array_filter($this->targetedFragmentFiles($name),
						static fn(string $path): bool => str_ends_with($path, '.cache'), ARRAY_FILTER_USE_KEY);
					same(1, count($files), 'Exactly one original neutral fragment for ' . $reason);
					$entry = json_decode(gzdecode(file_get_contents(array_key_first($files))), true, 512, JSON_THROW_ON_ERROR);
					same(3, $entry['retention']['version'], 'Actual new neutral Reading seal');
					$stamp = $entry['metadata']['_graph_cache'] ?? $entry['metadata']['_graph_html']['stamp'];
					same(2, $stamp['version'], 'Original neutral Reading proof is V2');
					same($reason, $stamp['reason'], 'Preserve exact direct/derived proof reason');
					same(null, $stamp['epoch'], 'No graph dependency in Reading');
					same([], $stamp['nodes'], 'No graph nodes in Reading');
					same(null, $stamp['recent_sample'], 'No recent sample in Reading');
					$neutralReading[$name] = $files;
				}
				// Real complete portal pages, including a mixed creation and
				// recent ranking output. Publish under the original review.
				$portalBefore = $portalReading = $portalBodies = [];
				foreach ([$createdTitle, $rankingTitle] as $name) {
					$this->warm($name, ['WD graph readable summary']);
					$portalBefore[$name] = $this->parentRetentionSnapshot($name, true);
					$fragmentResult = $name === $rankingTitle
						? $this->readApi($name, 'vector', 'parser', 'ranking-direct-cold')
						: $this->assertReading($name, 'created', 'vector-file');
					$portalBodies[$name] = $fragmentResult['html'];
					$portalReading[$name] = array_filter($this->targetedFragmentFiles($name),
						static fn(string $path): bool => str_ends_with($path, '.cache'), ARRAY_FILTER_USE_KEY);
					same(1, count($portalReading[$name]), 'One original portal Reading file');
					foreach ([$portalBefore[$name]['files'], $portalReading[$name]] as $files) {
						foreach (array_keys($files) as $file) {
							if (!str_ends_with($file, '.cache')) { continue; }
							$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
							same(3, $entry['retention']['version'], 'Portal has original source-bearing seal');
							check($entry['retention']['transclusions'] !== [], 'Portal has actual dynamic sources');
							$stamp = $entry['reviewed_proof']['stamp'] ?? $entry['metadata']['_graph_cache'] ??
								$entry['metadata']['_graph_html']['stamp'];
							same(2, $stamp['version'], 'Original portal proof is V2');
							if ($name === $rankingTitle) {
								check(is_string($stamp['recent_sample']) && $stamp['epoch'] > 0,
									'Original mixed portal has a real recent sample and epoch');
							} else {
								same(null, $stamp['epoch'], 'Creation-only portal is graph-neutral');
							}
						}
					}
				}
				// A bounded new V2 profile; one Vector and one mobile file
				// for three actual requests, plus a shared-derived fragment.
				$sharedPage = \MediaWiki\Title\Title::newFromText($sharedTitle);
				$sharedIdentity = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle($sharedPage);
				check(is_array($sharedIdentity), 'Public original profile subject');
				$factory->commitPrimaryChanges(__METHOD__);
				$profile = [
					'version' => 2, 'language' => $this->language, 'graph_contract' => $nextContract,
					'environment_sha256' => $observeProfile(), 'review_sha256' => hash('sha256', 'first-profile-review'),
					'file_security_epoch' => $securityEpoch, 'profile_epoch' => hash('sha256', 'stable-profile-equivalence'),
					'scope' => [\MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile::durablePageDigest(
						$sharedPage, $sharedIdentity['pageId'], $sharedIdentity['revisionId'])],
					'cohorts' => [
						'desktop' => [[VectorCacheEligibility::REVIEWED_DESKTOP_UA, $this->language]],
						// Use the canonical UA fixtures already exercised by parentRetentionSnapshot.
						// The parent coordinator does not load MinervaFileCache's CLI classes.
						'handset' => [
							['Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36', $this->language],
							['Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1', $this->language],
						],
					],
				];
				$writeProfile($profile);
				$this->warm($sharedTitle, ['WD graph readable summary']);
				$sharedBefore = $this->parentRetentionSnapshot($sharedTitle, false, 2);
				same($sharedBefore['android'], $sharedBefore['iphone'], 'Actual V2 handset profiles share identical bytes');
				$sharedFiles = array_filter($sharedBefore['files'],
					static fn(string $file): bool => str_ends_with($file, '.cache'), ARRAY_FILTER_USE_KEY);
				foreach (array_keys($sharedFiles) as $file) {
					$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
					same(3, $entry['retention']['version'], 'Actual shared HTML is source-sealed');
					$variant = json_decode($entry['variant'], true, 32, JSON_THROW_ON_ERROR);
					same('wikidebates-reviewed-html-profile-v2', $variant[7][0], 'New typed profile domain');
				}
				$sharedFragment = $this->assertReading($sharedTitle, 'created', 'vector-file');
				$sharedReading = array_filter($this->targetedFragmentFiles($sharedTitle),
					static fn(string $file): bool => str_ends_with($file, '.cache'), ARRAY_FILTER_USE_KEY);
				same(1, count($sharedReading), 'One actual shared-derived Reading file');
				$entry = json_decode(gzdecode(file_get_contents(array_key_first($sharedReading))), true, 512, JSON_THROW_ON_ERROR);
				same(3, $entry['retention']['version'], 'Actual shared-derived Reading is source-sealed');
				check(isset($entry['metadata']['_graph_html']['profile']), 'Original shared profile provenance');
			}
			if ($fixture !== null) {
				$this->fileReplayFastForward($fixture, 'first', 'second');
				$cfg['fixture_replay_cache_epoch'] = '20220101000000';
				$cfg['review']['reader_review_sha256'] = hash('sha256', 'disposable-second-reader-review');
				$secondContract = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview::readerContract(
					$cfg['review'], $this->language);
				check(is_string($secondContract) && $secondContract !== $nextContract, 'Second distinct reader contract');
				$publish($secondContract);
				$write($cfg);
				// The stable key is not a substitute for the current review.
				// Before its renewal, the previous contract must be refused.
				$lock = fopen(dirname(array_key_first($sharedFiles)) . '/fill.lock', 'c');
				check(is_resource($lock) && flock($lock, LOCK_EX | LOCK_NB), 'Hold disposable shared HTML fill lock');
				try {
					$this->assertLocal($sharedTitle, false);
					$this->assertBypass($sharedTitle);
					$this->readApi($sharedTitle, 'vector', 'parser', 'shared-profile-stale-review');
				} finally { fclose($lock); }
				$profile['graph_contract'] = $secondContract;
				$profile['environment_sha256'] = $observeProfile();
				$profile['review_sha256'] = hash('sha256', 'second-profile-review');
				$writeProfile($profile);
				$assertShared = function () use ($sharedTitle, $sharedBefore, $sharedFragment, $sharedReading): void {
					same($sharedBefore, $this->parentRetentionSnapshot($sharedTitle, false, 2),
						'Two original shared files and all three HTTP/CLI variants survive review and checkout');
					same($sharedFragment['html'], $this->readApi($sharedTitle, 'minerva', 'fragment-cache', 'shared-profile-release')['html'],
						'Original shared-derived fragment survives review and checkout');
					$files = array_filter($this->targetedFragmentFiles($sharedTitle),
						static fn(string $file): bool => str_ends_with($file, '.cache'), ARRAY_FILTER_USE_KEY);
					same($sharedReading, $files, 'Original shared-derived payload unchanged');
					$this->assertReading($sharedTitle, 'already-valid', 'fragment-cache');
				};
				$assertShared();
				// Explicit profile revocation, independent of graph/security
				// approval. Hold only the HTML fixture fill lock so probing a
				// different key does not create unrelated scratch payloads.
				$lock = fopen(dirname(array_key_first($sharedFiles)) . '/fill.lock', 'c');
				check(is_resource($lock) && flock($lock, LOCK_EX | LOCK_NB), 'Hold disposable shared HTML fill lock');
				try {
					$rotatedProfile = $profile;
					$rotatedProfile['profile_epoch'] = hash('sha256', 'revoked-profile-equivalence');
					$writeProfile($rotatedProfile);
					$this->assertLocal($sharedTitle, false);
					$this->assertBypass($sharedTitle);
					$this->readApi($sharedTitle, 'vector', 'parser', 'shared-profile-revoked');
				} finally {
					fclose($lock);
					$writeProfile($profile);
				}
				$assertShared();
				echo "WD_DURABLE_SHARED_PROFILE_REPLAY=PASS\n";
				// The separate scoped profile must not affect later fixtures.
				unlink($profilePath);
				same($before, $this->parentRetentionSnapshot($title), 'Original HTML survives second real PHP release');
				same($fragment['html'], $this->readApi($title, 'minerva', 'fragment-cache', 'second-php-release')['html'],
					'Original Reading survives second real PHP release');
				same($reading, $this->targetedFragmentFiles($title), 'Original Reading file unchanged after second release');
				$this->parentRetentionFreshView($title, ['WD_REPLAY_RENDER_V2'], [$formerParent]);
				same($before, $this->parentRetentionSnapshot($title), 'Fresh new renderer does not overwrite retained files');
				same($reading, $this->targetedFragmentFiles($title), 'Fresh render leaves original Reading unchanged');
				same($neutralBefore, $this->parentRetentionSnapshot($neutralTitle),
					'Original neutral HTML and CLI hits survive the actual second software release');
				foreach ([$neutralTitle => $neutralDirect['html'], $neutralDerivedTitle => $neutralDerived['html']] as $name => $html) {
					same($html, $this->readApi($name, 'minerva', 'fragment-cache', 'neutral-reading-after-release')['html'],
						'Original neutral Reading survives actual second software release');
					$files = array_filter($this->targetedFragmentFiles($name),
						static fn(string $path): bool => str_ends_with($path, '.cache'), ARRAY_FILTER_USE_KEY);
					same($neutralReading[$name], $files, 'Original neutral Reading file facts unchanged');
					$this->assertReading($name, 'already-valid', 'fragment-cache');
				}
				// Separate the explicit render epoch from operational config
				// edits and original anonymous-file security approval.
				if (getenv('WD_TEST_RENDER_CONFIG_FRESHNESS') === '1') {
					$probe = function (string $mode): array {
						return json_decode($this->profileMaintenance(['parser-config-probe', '--mode=' . $mode]),
							true, 32, JSON_THROW_ON_ERROR);
					};
					$configTest = $cfg;
					$configTest['fixture_parser_config_test'] = true;
					$write($configTest);
					try {
						$oldParser = $probe('warm');
						check($oldParser['snapshot']['marker_present'] === true, 'Actual original SITENAME in ParserOutput');
						$configTest['fixture_show_exception_details'] = false;
						$write($configTest);
						same($oldParser, $probe('observe'), 'Diagnostic-only config leaves ParserCache unchanged');
						same($neutralBefore, $this->parentRetentionSnapshot($neutralTitle),
							'Diagnostic-only config leaves original HTML unchanged');
						// A real render-setting change, explicitly reviewed in this
						// fixture. The native epoch is an invalidation boundary,
						// not a new identity for already published file bytes.
						$configTest['fixture_render_sitename'] = 'WDConfigRenderV2';
						$configTest['fixture_replay_cache_epoch'] = $oldParser['snapshot']['cache_time'];
						$write($configTest);
						$miss = $probe('observe');
						same($oldParser['revision'], $miss['revision'], 'Config change does not revise page');
						same(null, $miss['snapshot'], 'Native ParserCache refuses old output at explicit render boundary');
						same($neutralBefore, $this->parentRetentionSnapshot($neutralTitle),
							'Original three HTML files survive real render setting and epoch change');
						same($neutralDirect['html'], $this->readApi($neutralTitle, 'minerva', 'fragment-cache',
							'config-render-change')['html'], 'Original Reading survives same setting change');
						same($neutralReading[$neutralTitle], array_filter($this->targetedFragmentFiles($neutralTitle),
							static fn(string $path): bool => str_ends_with($path, '.cache'), ARRAY_FILTER_USE_KEY),
							'Original Reading bytes/inode/mtime preserved');
						// Native CacheTime refuses equality with the new epoch.
						$deadline = time() + 3;
						while (gmdate('YmdHis') <= $miss['cache_epoch'] && time() < $deadline) { usleep(100000); }
						$newParser = $probe('warm');
						check($newParser['snapshot']['marker_present'] === true &&
							$newParser['snapshot']['text_sha256'] !== $oldParser['snapshot']['text_sha256'],
							'Actual regenerated ParserOutput includes the new render setting');
						$this->parentRetentionFreshView($neutralTitle, ['WD config marker: WDConfigRenderV2.'], []);
						same($neutralBefore, $this->parentRetentionSnapshot($neutralTitle),
							'Fresh view does not replace original anonymous HTML');
						echo "WD_PARSER_RENDER_CONFIG_SEPARATION=PASS\n";
					} finally {
						$write($cfg + ['fixture_parser_config_test' => true]);
						$probe('warm');
						$write($cfg);
					}
				}
				$assertPortals = function () use ($portalBefore, $portalBodies, $portalReading): void {
					foreach ($portalBefore as $name => $snapshot) {
						same($snapshot, $this->parentRetentionSnapshot($name), 'Original portal HTML survives actual checkout');
						same($portalBodies[$name], $this->readApi($name, 'minerva', 'fragment-cache', 'portal-after-release')['html'],
							'Original portal Reading survives actual checkout');
						$files = array_filter($this->targetedFragmentFiles($name),
							static fn(string $path): bool => str_ends_with($path, '.cache'), ARRAY_FILTER_USE_KEY);
						same($portalReading[$name], $files, 'Original portal fragment unchanged');
						$this->assertReading($name, 'already-valid', 'fragment-cache');
					}
				};
				$assertPortals();
				// A historical author can disappear without changing the latest
				// revision. Prove refusal by actual file readers, not only the
				// manifest predicate, with a freshly certified graph.
				foreach ($portalHistoricalSources as $name => [$sourceId, $sourceRev, $visibility]) {
					$payloads = array_filter($portalBefore[$name]['files'] + $portalReading[$name],
						static fn(string $path): bool => str_ends_with($path, '.cache'), ARRAY_FILTER_USE_KEY);
					same(4, count($payloads), 'Three real HTML and one Reading portal payload');
					foreach (array_keys($payloads) as $file) {
						$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
						$witnessed = array_filter($entry['retention']['transclusions'],
							static fn(array $source): bool => $source['pageid'] === $sourceId &&
								$source['revision'] === $sourceRev);
						same(1, count($witnessed), 'Exact historical author revision incorporated in every original file');
					}
					$visibility(1);
					try {
						$refreshSources();
						$publish($secondContract);
						foreach ([
							['vector', VectorCacheEligibility::REVIEWED_DESKTOP_UA],
							['minerva', 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36'],
							['minerva', 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1'],
						] as [$skin, $ua]) {
							$probe = $this->state . '/local-probe.json';
							if (is_file($probe)) { unlink($probe); }
							$r = $this->request($name, $skin, ['X-WD-Test-Local-Probe: ' . $skin], [], $ua);
							same('BYPASS; reason=retained-file', $r['cache'],
								'Historical author RevDel refuses original HTML without holding a fill lock');
							check(is_file($probe), 'Actual local prewarm probe ran');
							same(false, json_decode(file_get_contents($probe), true, 32, JSON_THROW_ON_ERROR),
								'Historical author RevDel refuses actual local prewarm');
						}
						$this->readApi($name, 'vector', 'parser', 'portal-historical-author-hidden');
						foreach ($payloads as $file => $facts) {
							clearstatcache(true, $file);
							same($facts, [hash_file('sha256', $file), fileinode($file), filemtime($file)],
								'Historical author refusal preserves original bytes without a fill lock');
						}
					} finally {
						$visibility(0);
						$refreshSources();
						$publish($secondContract);
					}
					$assertPortals();
				}
				echo "WD_DYNAMIC_PORTAL_HISTORICAL_VISIBILITY=PASS\n";
				// A genuine ordinary source edit is different from RevDel:
				// the historical public revision remains eligible.
				$editRankingSource();
				$refreshSources();
				$publish($secondContract);
				$assertPortals();
				echo "WD_DYNAMIC_PORTAL_HISTORICAL_REPLAY=PASS\n";
				// Real permission refusal on an original ranking source.
				// Do not hold a fixture fill lock: the original must survive.
				$this->parentRetentionDeniedTitle($rankingSource);
				try {
					$this->assertLocal($rankingTitle, false);
					$this->assertBypass($rankingTitle);
					$this->readApi($rankingTitle, 'vector', 'parser', 'ranking-source-denied');
				} finally { $this->parentRetentionDeniedTitle(null); }
				$assertPortals();
				// A live clean certificate remains mandatory for rankings.
				$db->update(\MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal::TABLE,
					['wagc_valid_until' => time() - 1],
					['wagc_namespace' => -1, 'wagc_title' => '', 'wagc_page' => 0], __METHOD__);
				$factory->commitPrimaryChanges(__METHOD__);
				try {
					$this->assertLocal($rankingTitle, false);
					$this->assertBypass($rankingTitle);
					$this->readApi($rankingTitle, 'vector', 'parser', 'ranking-fence-expired');
					$this->assertLocal($createdTitle, true);
				} finally { $publish($secondContract); }
				$assertPortals();
				echo "WD_DYNAMIC_PORTAL_FILE_REPLAY=PASS\n";
			}
			$revoked = $cfg;
			$revoked['fixture_file_replay']['security_epoch'] = hash( 'sha256', 'disposable-revoked-security-epoch' );
			$write( $revoked );
			if ($fixture !== null) {
				// Hold only the neutral fixture's existing fill lock: a refusal
				// must not overwrite the original bytes during this observation.
				$neutralDir = dirname(array_key_first($neutralFiles));
				$neutralLock = fopen($neutralDir . '/fill.lock', 'c');
				check(is_resource($neutralLock) && flock($neutralLock, LOCK_EX | LOCK_NB), 'Hold disposable neutral fill lock');
				try {
					$this->assertLocal($neutralTitle, false);
					$this->assertBypass($neutralTitle);
					foreach ($neutralFiles as $file => $facts) {
						clearstatcache(true, $file);
						same($facts, [hash_file('sha256', $file), fileinode($file), filemtime($file)],
							'Revoked neutral file remains unchanged');
					}
				} finally { fclose($neutralLock); }
			}
			if ($fixture !== null) {
				foreach ($neutralReading as $name => $files) {
					$dir = dirname(array_key_first($files));
					$lock = fopen($dir . '/fill.lock', 'c');
					check(is_resource($lock) && flock($lock, LOCK_EX | LOCK_NB), 'Hold disposable Reading fill lock during explicit revocation');
					try {
						$this->readApi($name, 'vector', 'parser', 'neutral-reading-revoked');
						$actual = array_filter($this->targetedFragmentFiles($name),
							static fn(string $path): bool => str_ends_with($path, '.cache'), ARRAY_FILTER_USE_KEY);
						same($files, $actual, 'Revocation refuses but does not mutate locked neutral fragment');
					} finally { fclose($lock); }
				}
			}
			same( 4, $this->parentRetentionSecurityRefusal( $title, $formerParent, 'replay-security-revoked' ),
				'Explicit epoch rotation revokes all predecessor files' );
			$write( $cfg );
			if ($fixture !== null) {
				same($neutralBefore, $this->parentRetentionSnapshot($neutralTitle), 'Restored approval admits original neutral HTML');
				foreach ([$neutralTitle => $neutralDirect['html'], $neutralDerivedTitle => $neutralDerived['html']] as $name => $html) {
					// Security revocation was observed with the existing fill
					// lock, so the subsequent approval can read original bytes.
					same($html, $this->readApi($name, 'vector', 'fragment-cache', 'neutral-reading-restored')['html'],
						'Restored approval admits original neutral Reading');
					$files = array_filter($this->targetedFragmentFiles($name),
						static fn(string $path): bool => str_ends_with($path, '.cache'), ARRAY_FILTER_USE_KEY);
					same($neutralReading[$name], $files, 'Original neutral Reading retained after security round trip');
				}
				echo "WD_NEUTRAL_READING_REPLAY=PASS\n";
				echo 'WD_NEUTRAL_FILE_REPLAY ' . json_encode([
					'language' => $this->language, 'original_files' => 3, 'actual_software_checkout' => $fixture !== null,
					'http_cli_hits' => true, 'unchanged_files' => true, 'security_revocation' => true,
					'production_authority' => false,
				], JSON_THROW_ON_ERROR) . "\n";
			}
			same( $before, $this->parentRetentionSnapshot( $title ), 'Restored fixture approval permits original HTML' );
			same( $fragment['html'], $this->readApi( $title, 'minerva', 'fragment-cache', 'restored-replay-approval' )['html'],
				'Restored fixture approval permits original Reading' );
			same( $reading, $this->targetedFragmentFiles( $title ), 'Replay does not replace original Reading' );
			echo 'WD_FILE_CROSS_CONTRACT_REPLAY ' . json_encode( [
				'language' => $this->language, 'original_files' => 4, 'http_cli_hits' => 6,
				'reading_hit' => true, 'unchanged_files' => true, 'security_revocation' => true,
				'passive_coverage_admits' => true,
				'production_authority' => false, 'actual_software_checkout' => $fixture !== null,
				'actual_fast_forwards' => $fixture === null ? 0 : 2,
			], JSON_THROW_ON_ERROR ) . "\n";
			$completed = true;
		} catch (\Throwable $failure) {
			// Log the initiating failure, not a later cleanup exception.
			fwrite(STDERR, 'WD_RELEASE_REPLAY_FAILURE ' . get_class($failure) . ': ' . $failure->getMessage() . "\n");
			throw $failure;
		} finally {
			if (is_file($profilePath)) { unlink($profilePath); }
			if ($fixture !== null) {
				$this->stopServer();
				$this->fileReplayGit($fixture['root'], ['checkout', '--detach', $fixture['base']]);
				same('', $this->fileReplayGit($fixture['root'], ['status', '--porcelain', '--untracked-files=no']),
					'Restored original Core checkout');
			}
			file_put_contents( $path, $raw );
			$this->setFlag( 'rotate-domain', false );
			// Never recertify a failed or dirty disposable experiment in
			// cleanup. The failed fixture is torn down by its caller.
			if ($completed) {
				$publish( $originalContract );
				if ($fixture !== null) { $this->startServer(); }
			}
		}
	}

	/** A pilot is a serving and publication boundary, not just a warmer scope. */
	public function parentRetentionScopedPublication(string $title, string $outside): void {
		$path = $this->state . '/config.json';
		$raw = file_get_contents($path);
		$cfg = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		$policy = \MediaWiki\Extension\Wikidebates\Reading\FileReplayPolicy::class;
		$digest = static function (string $name) use ($policy): string {
			$t = \MediaWiki\Title\Title::newFromText($name);
			$identity = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle($t);
			check(is_array($identity), 'Pilot subject identity observed');
			$hash = $policy::scopeDigest($t->getPrefixedDBkey(), [
				'pageid' => $identity['pageId'], 'revision' => $identity['revisionId'],
				'touched' => $identity['touched']
			]);
			check(is_string($hash), 'Exact pilot scope digest');
			return $hash;
		};
		$approved = $digest($title);
		$excluded = $digest($outside);
		check($approved !== $excluded, 'Independent nonpilot subject');
		$cfg['fixture_file_replay'] = ['security_epoch' => hash('sha256', 'fixture-scoped-file-replay'),
			'legacy_sources' => [], 'scope' => [$approved]];
		// Even a configured matching epoch cannot turn a pilot into
		// global indirect invalidation relaxation.
		$cfg['fixture_indirect_file_retention'] = $cfg['fixture_file_replay']['security_epoch'];
		$clear = function (string $name): void {
			$key = hash('sha256', \MediaWiki\Title\Title::newFromText($name)->getPrefixedDBkey());
			foreach (glob($this->state . '/html/*/' . substr($key, 0, 2) . '/' . $key . '/*.cache') as $file) {
				check(is_file($file) && !is_link($file) && unlink($file), 'Remove disposable fixture file only');
			}
			$this->clearReading($name);
		};
		$clear($title);
		$clear($outside);
		try {
			check(file_put_contents($path, json_encode($cfg, JSON_THROW_ON_ERROR)) !== false, 'Scoped fixture review');
			$this->warm($title, ['WD graph readable summary changed']);
			$snapshot = $this->parentRetentionSnapshot($title, true);
			$direct = $this->readApi($title, 'vector', 'parser', 'pilot-direct');
			same($direct['html'], $this->readApi($title, 'minerva', 'fragment-cache', 'pilot-direct-hit')['html'],
				'Scoped direct Reading replay');
			$reading = $this->targetedFragmentFiles($title);
			$count = 0;
			foreach ([$snapshot['files'], $reading] as $files) {
				foreach ($files as $file => $facts) {
					if (!str_ends_with($file, '.cache')) { continue; }
					$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
					same(3, $entry['retention']['version'], 'Scoped actual V3 publication');
					$count++;
				}
			}
			same(4, $count, 'Three HTML and one direct Reading pilot files');
			same($snapshot, $this->parentRetentionSnapshot($title), 'Scoped HTTP and CLI replays preserve original');
			$this->clearReading($title);
			$this->assertReading($title, 'created', 'vector-file');
			$derivedCount = 0;
			foreach ($this->targetedFragmentFiles($title) as $file => $facts) {
				if (!str_ends_with($file, '.cache')) { continue; }
				$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
				same(3, $entry['retention']['version'], 'Scoped derived Reading publication');
				$derivedCount++;
			}
			same(1, $derivedCount, 'One scoped derived Reading file');
			$derived = $this->targetedFragmentFiles($title);
			// A real effective CacheEpoch change exercises candidate lookup
			// outside the original strict identity. This is not a new
			// source approval, a page edit or a parser freshness test.
			$rotated = $cfg;
			$rotated['fixture_replay_cache_epoch'] = ($cfg['fixture_replay_cache_epoch'] ?? '20200101000000') ===
				'20230101000000' ? '20240101000000' : '20230101000000';
			check(file_put_contents($path, json_encode($rotated, JSON_THROW_ON_ERROR)) !== false, 'Scoped CacheEpoch rotation');
			same($snapshot, $this->parentRetentionSnapshot($title), 'Scoped original HTML survives changed CacheEpoch');
			$this->readApi($title, 'minerva', 'fragment-cache', 'pilot-after-epoch');
			same($derived, $this->targetedFragmentFiles($title), 'Scoped original Reading survives changed CacheEpoch');
			$beforeCoverage = $this->renderCount();
			$coverage = json_decode($this->profileMaintenance(['coverage']), true, 32, JSON_THROW_ON_ERROR);
			check($coverage['complete'] === true && $coverage['groups']['arguments']['joint']['all-admitted'] > 0,
				'Passive diagnostic admits scoped retained argument');
			same($beforeCoverage, $this->renderCount(), 'Scoped coverage does not render');
			same($snapshot, $this->parentRetentionSnapshot($title), 'Scoped coverage preserves HTML');
			same($derived, $this->targetedFragmentFiles($title), 'Scoped coverage preserves Reading');
			check(file_put_contents($path, json_encode($cfg, JSON_THROW_ON_ERROR)) !== false, 'Restore exact original epoch');
			same($snapshot, $this->parentRetentionSnapshot($title), 'Original epoch restored without republishing');
			echo "WD_FILE_SCOPED_EPOCH_COVERAGE=PASS\n";
			$this->warm($outside, ['WD ordinary retained neutral text']);
			$outsideFiles = $this->parentRetentionSnapshot($outside, true);
			foreach ($outsideFiles['files'] as $file => $facts) {
				if (!str_ends_with($file, '.cache')) { continue; }
				$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
				check(!in_array($entry['retention']['version'] ?? null, [2, 3], true),
					'Excluded anonymous HTML request never publishes independent seal');
			}
			// Same epoch, different approved subject: the original exact
			// entry must no longer be replayed as a V3 hit.
			$cfg['fixture_file_replay']['scope'] = [$excluded];
			check(file_put_contents($path, json_encode($cfg, JSON_THROW_ON_ERROR)) !== false, 'Withdraw pilot subject');
			check($this->request($title, 'vector')['cache'] !== 'HIT', 'Removed scope refuses exact V3 HTML');
			$this->readApi($title, 'vector', 'parser', 'pilot-withdrawn-reading');
			echo "WD_FILE_SCOPED_PUBLICATION=PASS\n";
		} finally {
			file_put_contents($path, $raw);
			$clear($title);
			$clear($outside);
		}
	}

	/** Actual class publications with original output evidence and independent pilot. */
	public function literalClassPublication(array $pages, array $model, string $modelHash): void {
		$path = $this->state . '/config.json';
		$raw = file_get_contents($path);
		$cfg = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		$contract = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview::readerContract($cfg['review'], 'fr');
		check(is_string($contract), 'Exact disposable class contract');
		$this->request($pages['class'], 'vector', ['Cache-Control: no-cache', 'X-WD-Test-Profile-Environment: yes']);
		$environment = json_decode(file_get_contents($this->state . '/profile-environment.json'), true, 16, JSON_THROW_ON_ERROR);
		check(is_string($environment) && preg_match('/\A[a-f0-9]{64}\z/D', $environment), 'Actual renderer environment');
		$review = ['security_epoch' => hash('sha256','disposable-literal-class-epoch'), 'publication' => [
			'graph_contract' => $contract, 'environment_sha256' => $environment,
			'review_sha256' => hash('sha256','disposable-class-renderer-review'),
			'model' => $model, 'model_sha256' => $modelHash,
		]];
		$pilot = \MediaWiki\Title\Title::newFromText($pages['pilot']);
		$i = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle($pilot);
		check(is_array($i), 'Independent pilot subject');
		$scope = \MediaWiki\Extension\Wikidebates\Reading\FileReplayPolicy::scopeDigest($pilot->getPrefixedDBkey(),
			['pageid'=>$i['pageId'],'revision'=>$i['revisionId'],'touched'=>$i['touched']]);
		check(is_string($scope), 'Exact pilot digest');
		$cfg['fixture_file_replay'] = ['security_epoch'=>hash('sha256','disposable-class-pilot'),
			'legacy_sources'=>[], 'scope'=>[$scope]];
		$cfg['fixture_literal_class'] = $review;
		$policy = \MediaWiki\Extension\Wikidebates\Reading\LiteralFileReplayReview::validated($review, 'fr',
			$cfg['fixture_file_replay'], false);
		check(is_array($policy), 'Distinct disposable class approval');
		$epoch = $policy['epoch'];
		$write = static function (array $values) use ($path): void {
			check(file_put_contents($path,json_encode($values, JSON_THROW_ON_ERROR)) !== false,'Disposable config updated');
		};
		$seals = function (array $files, ?string $expectedEpoch, int $count, string $label) use ($model): void {
			$seen = 0;
			foreach ($files as $file=>$facts) {
				if (!str_ends_with($file,'.cache')) { continue; }
				$entry = json_decode(gzdecode(file_get_contents($file)),true,512,JSON_THROW_ON_ERROR);
				if ($expectedEpoch === null) {
					check(!in_array($entry['retention']['version'] ?? null,[2,3],true),$label . ': not independent V3');
				} else {
					// The guarded disposable fixture proof log contains only synthetic data.
					if (($entry['retention']['version'] ?? null) !== 3) {
						$debug = file($this->state . '/proof-debug.log', FILE_IGNORE_NEW_LINES);
						echo 'WD_LITERAL_FIXTURE_OUTPUT ' . json_encode(array_slice($debug ?: [],-5),JSON_THROW_ON_ERROR) . "\n";
					}
					same(3,$entry['retention']['version'] ?? null,$label . ': actual V3');
					same($expectedEpoch,$entry['retention']['security_epoch'],$label . ': exact class or pilot epoch');
					same([$model],$entry['retention']['transclusions'],$label . ': original template');
				}
				check(!array_key_exists('_file_class_publication',$entry['metadata'] ?? []),'Request-local proof not serialized');
				$seen++;
			}
			same($count,$seen,$label . ': exact file count');
		};
		try {
			$write($cfg);
			$this->warm($pages['class'],['WD graph readable summary']);
			$snapshot = $this->parentRetentionSnapshot($pages['class'],true);
			$seals($snapshot['files'],$epoch,3,'Class HTML');
			$this->clearReading($pages['class']);
			$derived = $this->assertReading($pages['class'],'created','vector-file');
			check(!isset($derived['_file_class_publication']),'Request-local proof not exported');
			$reading = $this->targetedFragmentFiles($pages['class']);
			$seals($reading,$epoch,1,'Strictly derived class Reading');
			same($snapshot,$this->parentRetentionSnapshot($pages['class']),'Class originals unchanged after replays');
			$this->warm($pages['pilot'],['WD graph readable summary']);
			$pilotFiles = $this->parentRetentionSnapshot($pages['pilot'],true);
			$seals($pilotFiles['files'],$cfg['fixture_file_replay']['security_epoch'],3,'Existing pilot independent');
			$this->readApi($pages['pilot'],'vector','parser','literal-pilot-direct');
			$pilotReading = $this->targetedFragmentFiles($pages['pilot']);
			$seals($pilotReading,$cfg['fixture_file_replay']['security_epoch'],1,'Pilot direct Reading');
			foreach (['syntax','language','late'] as $label) {
				$this->warm($pages[$label],['WD graph readable summary']);
				$other = $this->parentRetentionSnapshot($pages[$label],true);
				$seals($other['files'],null,3,'Unsupported ' . $label);
			}
			// Direct parser fallback is deliberately not a class publication.
			$this->readApi($pages['direct'],'vector','parser','literal-direct-api');
			$seals($this->targetedFragmentFiles($pages['direct']),null,1,'Unsupported direct class Reading');
			$frozen = $cfg;
			$frozen['fixture_literal_class']['publication'] = false;
			$frozen['fixture_replay_cache_epoch'] = '20230101000000';
			$write($frozen);
			same($snapshot,$this->parentRetentionSnapshot($pages['class']),'Freeze and CacheEpoch change preserve actual class HTML');
			$this->readApi($pages['class'],'minerva','fragment-cache','literal-frozen-reading');
			same($reading,$this->targetedFragmentFiles($pages['class']),'Freeze preserves original Reading bytes');
			same($pilotFiles,$this->parentRetentionSnapshot($pages['pilot']),'Class freeze preserves pilot');
			$this->readApi($pages['pilot'],'minerva','fragment-cache','literal-frozen-pilot');
			same($pilotReading,$this->targetedFragmentFiles($pages['pilot']),'Pilot Reading independent');
			$this->warm($pages['frozen'],['WD graph readable summary']);
			$noNew = $this->parentRetentionSnapshot($pages['frozen'],true);
			$seals($noNew['files'],null,3,'Freeze prevents new class publications');
			$before = $this->renderCount();
			$inventory = json_decode($this->profileMaintenance(['literal-class-inventory',
				'--model-sha256=' . $modelHash]), true, 32, JSON_THROW_ON_ERROR);
			check($inventory['complete'] === true && $inventory['uncertain'] === 0 &&
				$inventory['selected'] === $inventory['checked'] &&
				array_sum($inventory['source_status']) === $inventory['checked'] &&
				array_sum($inventory['parser_status']) === $inventory['checked'] &&
				$inventory['publication_authorized'] === false && $inventory['replay_authorized'] === false &&
				$inventory['features']['link-markup'] >= 1 && $inventory['excluded_features']['link-markup'] >= 1,
				'Real passive source inventory accounts for all selected subjects');
			if (!$inventory['supplemental_table_present']) {
				same(0, $inventory['compatible_observations'], 'Missing supplemental table never implies complete source evidence');
			}
			echo 'WD_LITERAL_CLASS_INVENTORY ' . json_encode($inventory, JSON_THROW_ON_ERROR) . "\n";
			echo "WD_LITERAL_CLASS_INVENTORY=PASS\n";
			$coverage = json_decode($this->profileMaintenance(['coverage']),true,32,JSON_THROW_ON_ERROR);
			check($coverage['complete'] === true && $coverage['groups']['arguments']['joint']['all-admitted'] >= 2,
				'Passive coverage observes both independently approved classes');
			same($before,$this->renderCount(),'Coverage does not render');
			same($snapshot,$this->parentRetentionSnapshot($pages['class']),'Coverage leaves originals unchanged');
			$frozen['fixture_literal_class']['security_epoch'] = hash('sha256','disposable-class-revoked');
			$write($frozen);
			check($this->request($pages['class'],'vector')['cache'] !== 'HIT','Explicit class revocation refuses original');
			$this->readApi($pages['class'],'minerva','parser','literal-revoked-reading');
			same($pilotFiles,$this->parentRetentionSnapshot($pages['pilot']),'Class revocation cannot revoke pilot');
			echo "WD_LITERAL_CLASS_HTTP=PASS\n";
		} finally { file_put_contents($path,$raw); }
	}

	/** New real files carry their own immutable source witness, not a migrated V1 list. */
	public function parentRetentionSourcePublication(string $title, int $actorId, callable $afterEvent): void {
		$path = $this->state . '/config.json';
		$raw = file_get_contents($path);
		$cfg = json_decode($raw, true, 32, JSON_THROW_ON_ERROR);
		$cfg['fixture_file_replay'] = ['security_epoch' => hash('sha256', 'fixture-new-source-seal'),
			'legacy_sources' => []];
		$indirect = getenv('WD_TEST_INDIRECT_FILE_RETENTION') === '1';
		if ($indirect) {
			$cfg['fixture_indirect_file_retention'] = $cfg['fixture_file_replay']['security_epoch'];
			$this->fixtureSecurityEpoch($cfg['fixture_file_replay']['security_epoch']);
		}
		// Old files are disposable fixtures only. Do not copy or re-sign them.
		$key = hash('sha256', \MediaWiki\Title\Title::newFromText($title)->getPrefixedDBkey());
		foreach (glob($this->state . '/html/*/' . substr($key, 0, 2) . '/' . $key . '/*.cache') as $file) {
			check(is_file($file) && !is_link($file) && unlink($file), 'Remove only disposable old HTML fixture');
		}
		$this->clearReading($title);
		try {
			check(file_put_contents($path, json_encode($cfg, JSON_THROW_ON_ERROR)) !== false, 'Fixture source policy');
			$this->warm($title, ['WD graph readable summary changed']);
			$snapshot = $this->parentRetentionSnapshot($title, true);
			$direct = $this->readApi($title, 'vector', 'parser', 'new-source-direct');
			same($direct['html'], $this->readApi($title, 'minerva', 'fragment-cache', 'new-source-direct-hit')['html'],
				'New source-bearing direct Reading hit');
			$reading = $this->targetedFragmentFiles($title);
			$originalSources = null;
			$count = 0;
			foreach ([$snapshot['files'], $reading] as $files) {
				foreach ($files as $file => $facts) {
					if (!str_ends_with($file, '.cache')) { continue; }
					$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
					same(3, $entry['retention']['version'], 'Actual new V3 publication');
					$sources = $entry['retention']['transclusions'];
					check(is_array($sources) && $sources !== [], 'Real nonempty transclusion witness');
					$originalSources ??= $sources;
					same($originalSources, $sources, 'Same historical sources across actual file variants');
					$count++;
				}
			}
			same(4, $count, 'Three HTML and one direct Reading V3 publication');
			same($snapshot, $this->parentRetentionSnapshot($title), 'New V3 HTML replays unchanged');
			same($reading, $this->targetedFragmentFiles($title), 'New V3 Reading replays unchanged');
			$this->clearReading($title);
			$this->assertReading($title, 'created', 'vector-file');
			$derivedCount = 0;
			foreach ($this->targetedFragmentFiles($title) as $file => $facts) {
				if (!str_ends_with($file, '.cache')) { continue; }
				$entry = json_decode(gzdecode(file_get_contents($file)), true, 512, JSON_THROW_ON_ERROR);
				same(3, $entry['retention']['version'], 'Actual new V3 derived publication');
				same($originalSources, $entry['retention']['transclusions'], 'Derived witness inherited from strict original HTML');
				$derivedCount++;
			}
			same(1, $derivedCount, 'One derived fragment');
			echo "WD_FILE_SOURCE_PUBLICATION=PASS\n";
			if ($indirect) {
				$this->parentRetentionNativeEvents($title, $actorId, $afterEvent);
			}
		} finally {
			file_put_contents($path, $raw);
		}
	}

	/** Real MediaWiki events, same files, with no synthetic deletion or edit. */
	private function parentRetentionNativeEvents(string $title, int $actorId, callable $afterEvent): void {
		$id = (int)\MediaWiki\Title\Title::newFromText($title)->getArticleID();
		$event = function (string $name, ?int $target = null) use ($id, $actorId, $afterEvent): array {
			$result = json_decode($this->profileMaintenance(['native-file-event', '--page-id=' . ($target ?? $id),
				'--event=' . $name, '--actor-id=' . $actorId]), true, 32, JSON_THROW_ON_ERROR);
			same($name, $result['event'], 'Actual native event result');
			$repaired = false;
			if (in_array($name, ['subject-delete', 'subject-move'], true)) {
				// Check deletion/move before any repair or further rendering.
				return $result;
			}
			if (in_array($name, ['template-edit', 'template-hide', 'template-restore', 'subject-hide', 'subject-restore', 'subject-undelete'], true)) {
				$repair = json_decode($this->profileMaintenance(['native-file-event', '--page-id=' . $id,
					'--event=repair', '--actor-id=' . $actorId]), true, 32, JSON_THROW_ON_ERROR);
				same('repair', $repair['event'], 'Independent verified native repair');
				check(in_array($repair['status'], ['empty', 'reconciled-candidates'], true),
					'Fresh worker completes verified repair');
				$repaired = $repair['status'] === 'reconciled-candidates';
			}
			$afterEvent($repaired);
			return $result;
		};
		$payloads = static fn(array $files): array => array_filter($files,
			static fn(string $path): bool => str_ends_with($path, '.cache'), ARRAY_FILTER_USE_KEY);
		$replacementPaths = [];
		$readingReplacementPaths = [];
		$snapshot = function () use ($title, $payloads, &$replacementPaths, &$readingReplacementPaths): array {
			$html = $this->parentRetentionSnapshot($title, false, 3 + count($replacementPaths));
			$html['files'] = array_diff_key($payloads($html['files']), array_flip($replacementPaths));
			return ['html' => $html, 'reading' => array_diff_key($payloads($this->targetedFragmentFiles($title)),
				array_flip($readingReplacementPaths))];
		};
		$before = $snapshot();
		$fragment = $this->readApi($title, 'minerva', 'fragment-cache', 'before-native-purge');
		$purge = $event('purge');
		same($purge['before']['revision'], $purge['after']['revision'], 'Real purge does not save wikicode');
		check($purge['after']['touched'] > $purge['before']['touched'], 'Real native touch changed');
		same($before, $snapshot(), 'Native purge retains all original payloads and HTTP/CLI hits');
		same($fragment['html'], $this->readApi($title, 'vector', 'fragment-cache', 'after-native-purge')['html'],
			'Native purge retains original derived Reading');
		$nullSave = $event('null-save');
		same($nullSave['before']['revision'], $nullSave['after']['revision'], 'Native null save does not revise page');
		foreach (array_keys($before['html']['files'] + $before['reading']) as $path) {
			clearstatcache(true, $path);
			check(!is_file($path), 'Explicit null save removes its old payload');
		}
		$this->warm($title, ['WD graph readable summary changed']);
		$this->parentRetentionSnapshot($title, true);
		$this->assertReading($title, 'created', 'vector-file');
		$before = $snapshot();
		$explicit = $event('explicit-purge');
		same($explicit['before']['revision'], $explicit['after']['revision'], 'Explicit purge does not revise page');
		foreach (array_keys($before['html']['files'] + $before['reading']) as $path) {
			clearstatcache(true, $path);
			check(!is_file($path), 'Explicit purge removes only its original payloads');
		}
		$this->warm($title, ['WD graph readable summary changed']);
		$this->parentRetentionSnapshot($title, true);
		$this->assertReading($title, 'created', 'vector-file');
		$before = $snapshot();
		$coverage = json_decode($this->profileMaintenance(['coverage']), true, 32, JSON_THROW_ON_ERROR);
		check($coverage['complete'] === true && $coverage['groups']['arguments']['joint']['all-admitted'] > 0,
			'Passive coverage includes renewed files after explicit refresh');
		same($before, $snapshot(), 'Coverage never modifies retained payloads');
		$save = $event('save');
		check($save['before']['revision'] !== $save['after']['revision'], 'Actual saved wikicode revises subject');
		foreach (array_keys($before['html']['files'] + $before['reading']) as $path) {
			clearstatcache(true, $path);
			check(!is_file($path), 'Actual own save removes old payload');
		}
		$this->warm($title, ['WD graph readable summary after own save', 'WD updated public template bytes']);
		$newHtml = $this->parentRetentionSnapshot($title, true);
		check($payloads($newHtml['files']) !== $before['html']['files'], 'New revision rebuilds actual HTML');
		$newFragment = $this->readApi($title, 'vector', 'parser', 'new-own-revision-direct');
		check(str_contains($newFragment['html'], 'WD graph readable summary after own save'), 'New actual Reading revision');
		$directBefore = $snapshot();
		$event('purge');
		same($directBefore, $snapshot(), 'New direct Reading and HTML survive another native purge');
		same($newFragment['html'], $this->readApi($title, 'minerva', 'fragment-cache', 'new-direct-after-purge')['html'],
			'Original new direct fragment retained');
		// The separate fixture template is genuinely transcluded in the
		// subject's saved summary. Test its original revision in served files.
		$template = \MediaWiki\Title\Title::newFromText('Template:WD retained source witness');
		$templateId = (int)$template->getArticleID();
		check($templateId > 0 && $this->has($newFragment['html'], 'WD updated public template bytes'),
			'Original native transclusion is visible in the cached fragment');
		$sourceRevision = null;
		foreach (array_keys($directBefore['html']['files'] + $directBefore['reading']) as $path) {
			$entry = json_decode(gzdecode(file_get_contents($path)), true, 512, JSON_THROW_ON_ERROR);
			$source = array_values(array_filter($entry['retention']['transclusions'],
				static fn(array $source): bool => $source['pageid'] === $templateId));
			same(1, count($source), 'Actual original native template recorded in every file');
			$sourceRevision ??= $source[0]['revision'];
			same($sourceRevision, $source[0]['revision'], 'Every actual file incorporates the same historical revision');
		}
		$edit = $event('template-edit', $templateId);
		same($sourceRevision, $edit['before']['revision'], 'Real template edit replaces exactly the incorporated revision');
		$event('purge');
		same($directBefore, $snapshot(), 'Template edit and native dependent purge retain original payloads');
		same($newFragment['html'], $this->readApi($title, 'vector', 'fragment-cache', 'edited-template')['html'],
			'Retained Reading preserves original template text');
		$this->parentRetentionFreshView($title, ['WD successor public template bytes'], ['WD updated public template bytes']);
		$hidden = $event('template-hide', $templateId);
		same($sourceRevision, $hidden['historical'], 'Real RevDel hides exactly the incorporated revision');
		try {
			$event('purge');
			same(4, $this->parentRetentionSecurityRefusal($title, 'WD updated public template bytes',
				'historical-template-hidden', 3, false), 'Three HTML and Reading refuse hidden original template without fixture fill locks');
			if (getenv('WD_TEST_REVIEWED_REPLACEMENT') === '1') {
				// The parent maintenance process can have loaded the predecessor
				// Store during the real checkout fixture. Inspect the exact on-disk
				// package; fresh HTTP/CLI children exercise its actual APIs below.
				$storePath = dirname(__DIR__, 3) . '/extensions/MinervaFileCache/src/Store.php';
				$storeBytes = file_get_contents($storePath);
				check(is_string($storeBytes) &&
					sha1('blob ' . strlen($storeBytes) . "\0" . $storeBytes) === '487eda3b7dc5b02c931d14405540fba3505d1e03',
					'Exact paired Farm has the reviewed second slot');
				$marker = $this->state . '/reviewed-replacement-enabled';
				check(touch($marker), 'Enable only the disposable replacement fixture');
				try {
					if (getenv('WD_TEST_INDEPENDENT_FILE_DEADLINE') !== '1') {
						// No native successor exists yet. The explicit CLI repair
						// must publish only a fresh parser-proven Reading replacement.
						$target = '--page-id=' . (int)\MediaWiki\Title\Title::newFromText($title)->getArticleID();
						$ordinary = json_decode($this->profileMaintenance([
							'Wikidebates:prepareReadingCache', $target, '--json']), true, 32, JSON_THROW_ON_ERROR);
						same(1, $ordinary['statuses']['deferred-reviewed-html'], 'Ordinary cron does not parse for a replacement');
						$repaired = json_decode($this->profileMaintenance([
							'Wikidebates:prepareReadingCache', $target, '--repair-replacement', '--json']), true, 32, JSON_THROW_ON_ERROR);
						same(1, $repaired['statuses']['created'], 'Explicit CLI repair publishes a fresh replacement');
						same(1, $repaired['sources']['parser'], 'Explicit repair uses fresh parser evidence');
						echo "WD_TARGETED_READING_REPAIR=PASS\n";
					}
					$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1';
					foreach ([
						['vector', VectorCacheEligibility::REVIEWED_DESKTOP_UA],
						['minerva', 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36'],
						['minerva', $iphone]
					] as [$skin, $ua]) {
						$first = $this->request($title, $skin, [], [], $ua);
						same('MISS', $first['cache'], 'Fresh successor published in its own slot');
						$this->content($first, ['WD successor public template bytes'], ['WD updated public template bytes']);
						$hit = $this->request($title, $skin, [], [], $ua);
						same('HIT', $hit['cache'], 'Fresh replacement replays independently');
						same($first['body'], $hit['body'], 'Replacement exposes exactly its freshly published bytes');
					}
					$replacementSnapshot = $this->parentRetentionSnapshot($title, false, 6);
					foreach ($directBefore['html']['files'] as $path => $facts) {
						same($facts, $replacementSnapshot['files'][$path], 'Original remains byte/inode/mtime identical');
					}
					$replacementPaths = array_values(array_filter(array_keys($replacementSnapshot['files']),
						static fn(string $path): bool => str_ends_with($path, '.replacement.reviewed.cache')));
					same(3, count($replacementPaths), 'Exactly one second physical slot per original variant');
					if (getenv('WD_TEST_INDEPENDENT_FILE_DEADLINE') === '1') {
						// Exercise the real maintenance path with both durable HTML
						// derivation and replacement enabled. Previously it selected
						// a retained proof that the replacement writer refuses.
						$configPath = $this->state . '/config.json';
						$originalConfig = file_get_contents($configPath);
						$replacementConfig = json_decode($originalConfig, true, 32, JSON_THROW_ON_ERROR);
						$replacementConfig['fixture_independent_file_deadline'] =
							$replacementConfig['fixture_file_replay']['security_epoch'];
						$sharedFlag = $this->state . '/shared-reading';
						check(!is_file($sharedFlag), 'Isolated replacement shared Reading fixture');
						try {
							check(file_put_contents($configPath, json_encode($replacementConfig, JSON_THROW_ON_ERROR)) !== false &&
								file_put_contents($sharedFlag, \MediaWiki\Title\Title::newFromText($title)->getPrefixedDBkey()) !== false,
								'Enable existing reviewed durable derivation in disposable wiki');
							$freshReading = $this->assertReading($title, 'created', 'vector-file');
							echo "WD_STRICT_REPLACEMENT_READING_SOURCE=PASS\n";
						} finally {
							file_put_contents($configPath, $originalConfig);
							if (is_file($sharedFlag)) { unlink($sharedFlag); }
						}
					} else {
						$freshReading = $this->readApi($title, 'vector', 'fragment-cache', 'fresh-reading-replacement');
					}
					check($this->has($freshReading['html'], 'WD successor public template bytes') &&
						!$this->has($freshReading['html'], 'WD updated public template bytes'),
						'Fresh Reading does not include hidden historical template');
					$hitReading = $this->readApi($title, 'minerva', 'fragment-cache', 'reading-replacement-hit');
					same($freshReading['html'], $hitReading['html'], 'Reading replacement independently replays');
					$readingFiles = $payloads($this->targetedFragmentFiles($title));
					$readingReplacementPaths = array_keys(array_diff_key($readingFiles, $directBefore['reading']));
					same(1, count($readingReplacementPaths), 'Exactly one additional Reading slot');
					check(str_ends_with($readingReplacementPaths[0], '.replacement.cache'), 'Separate ordinary Reading slot');
					same($directBefore['reading'], array_diff_key($readingFiles, array_flip($readingReplacementPaths)),
						'Original Reading hash, inode and mtime unchanged');
					$coverage = json_decode($this->profileMaintenance(['coverage']), true, 32, JSON_THROW_ON_ERROR);
					check($coverage['complete'] === true, 'Passive coverage observes both slots without preparing');
					same($readingFiles, $payloads($this->targetedFragmentFiles($title)), 'Coverage preserves both Reading files');
					echo "WD_REVIEWED_READING_REPLACEMENT=PASS\n";
					foreach ($replacementPaths as $path) {
						check(is_file($path), 'Coverage does not replace or remove the new slot');
					}
					echo "WD_REVIEWED_REPLACEMENT_HTTP=PASS\n";
				} finally {
					if (is_file($marker)) { unlink($marker); }
				}
			}
		} finally {
			$event('template-restore', $templateId);
		}
		$event('purge');
		same($directBefore, $snapshot(), 'Public restoration readmits original payloads without rewriting');
		same($newFragment['html'], $this->readApi($title, 'minerva', 'fragment-cache', 'restored-template')['html'],
			'Public restoration readmits original Reading');
		echo "WD_RETAINED_REFUSAL_WITHOUT_FILL_LOCK=PASS\n";
		echo "WD_RETAINED_TEMPLATE_HTTP=PASS\n";
		// Security events on the subject remain hard invalidations even when
		// the latest revision is unchanged and indirect retention is enabled.
		$originalPaths = [...array_keys($directBefore['html']['files'] + $directBefore['reading']), ...$replacementPaths, ...$readingReplacementPaths];
		$subjectHidden = $event('subject-hide');
		try {
			same($subjectHidden['before']['revision'], $subjectHidden['after']['revision'],
				'Historical subject RevDel leaves the latest revision unchanged');
			check($subjectHidden['historical'] > 0 && $subjectHidden['historical'] !== $subjectHidden['after']['revision'],
				'Actual historical subject revision is hidden');
			foreach ($originalPaths as $file) {
				clearstatcache(true, $file);
				check(!is_file($file), 'Native subject RevDel hard-invalidates each original V3 payload');
			}
		} finally {
			$subjectRestored = $event('subject-restore');
		}
		if ($replacementPaths !== []) { echo "WD_REVIEWED_REPLACEMENT_HARD_INVALIDATION=PASS\n"; }
		if ($readingReplacementPaths !== []) { echo "WD_REVIEWED_READING_REPLACEMENT_HARD_INVALIDATION=PASS\n"; }
		$replacementPaths = [];
		$readingReplacementPaths = [];
		same($subjectHidden['historical'], $subjectRestored['historical'], 'Restored exact historical subject revision');
		same($subjectHidden['after']['revision'], $subjectRestored['after']['revision'], 'Restore leaves subject revision unchanged');
		$this->warm($title, ['WD graph readable summary after own save', 'WD successor public template bytes']);
		$restoredHtml = $this->parentRetentionSnapshot($title, true);
		$this->readApi($title, 'vector', 'parser', 'subject-revdel-rebuild');
		$restoredSnapshot = $snapshot();
		check($restoredSnapshot !== $directBefore && $payloads($restoredHtml['files']) !== $directBefore['html']['files'],
			'Security invalidation rebuilds files rather than readmitting old subject payloads');
		echo "WD_RETAINED_SUBJECT_REVDEL=PASS\n";

		// Native deletion, restoration and movement are security boundaries
		// even though a restored/moved page may keep its original revision ID.
		// Compare effective retention generations, not just write fences:
		// an ordinary indirect purge can advance the latter without eviction.
		if (getenv('WD_TEST_NATIVE_SUBJECT_LIFECYCLE') === '1') {
			$paths = array_keys($restoredSnapshot['html']['files'] + $restoredSnapshot['reading']);
			same(4, count($paths), 'Exactly four original source-bearing subject payloads');
			$generations = static function (array $paths): array {
				$result = [];
				foreach (array_unique(array_map('dirname', $paths)) as $dir) {
					$current = file_get_contents($dir . '/generation');
					check(is_string($current) && preg_match('/\A[a-f0-9]{32}\z/D', $current), 'Real current write fence');
					$record = @file_get_contents($dir . '/retained-generation');
					$result[$dir] = is_string($record) &&
						preg_match('/\A([a-f0-9]{32}):([a-f0-9]{32})\z/D', $record, $parts) &&
						$parts[1] === $current ? $parts[2] : $current;
				}
				ksort($result);
				return $result;
			};
			$removed = static function (array $paths, string $operation): void {
				foreach ($paths as $file) {
					clearstatcache(true, $file);
					check(!is_file($file), $operation . ' removes the original payload');
				}
			};
			$hardChanged = static function (array $before, array $after, string $operation): void {
				same(array_keys($before), array_keys($after), 'Same cache directories');
				foreach ($before as $dir => $generation) {
					check($generation !== $after[$dir], $operation . ' changes the effective retention generation');
				}
			};
			$neutralKey = hash('sha256', 'WD_retained_neutral_content');
			$unrelated = [];
			foreach (glob($this->state . '/html/*/' . substr($neutralKey, 0, 2) . '/' . $neutralKey . '/*.reviewed.cache') as $file) {
				$unrelated[$file] = [hash_file('sha256', $file), fileinode($file), filemtime($file)];
			}
			same(3, count($unrelated), 'Independent earlier real HTML files exist');
			$beforeDelete = $generations($paths);
			$deleted = $event('subject-delete');
			same(0, $deleted['after']['revision'], 'Actual native subject deletion');
			$removed($paths, 'Delete');
			$afterDelete = $generations($paths);
			$hardChanged($beforeDelete, $afterDelete, 'Delete');
			$restored = $event('subject-undelete');
			same($deleted['before']['revision'], $restored['after']['revision'], 'Actual restoration keeps latest revision');
			$removed($paths, 'Restore');
			$hardChanged($afterDelete, $generations($paths), 'Restore');
			$this->warm($title, ['WD graph readable summary after own save', 'WD successor public template bytes']);
			$this->parentRetentionSnapshot($title, true);
			$this->readApi($title, 'vector', 'parser', 'subject-undelete-rebuild');
			$beforeMove = $snapshot();
			$movePaths = array_keys($beforeMove['html']['files'] + $beforeMove['reading']);
			same(4, count($movePaths), 'Four rebuilt source-bearing files after restoration');
			$beforeMoveGenerations = $generations($movePaths);
			$moved = $event('subject-move');
			same($id, $moved['pageid'], 'Native move keeps stable page identity');
			check($moved['move_null_revision'] === true && $moved['before']['revision'] !== $moved['after']['revision'],
				'Native move creates a technical null revision without changing wikicode');
			$removed($movePaths, 'Move');
			$hardChanged($beforeMoveGenerations, $generations($movePaths), 'Move');
			foreach ($unrelated as $file => $facts) {
				clearstatcache(true, $file);
				same($facts, [hash_file('sha256', $file), fileinode($file), filemtime($file)],
					'Unrelated original payload remains physically unchanged');
			}
			echo "WD_RETAINED_SUBJECT_LIFECYCLE=PASS\n";
		}
		echo 'WD_NATIVE_INDIRECT_FILE_RETENTION ' . json_encode([
			'language' => $this->language, 'native_purge' => true, 'changed_touched' => true,
			'null_save_rebuilds' => true, 'explicit_purge_rebuilds' => true, 'own_save_rebuilds' => true, 'direct_and_derived_reading' => true,
			'subject_revdel_hard_invalidates' => true,
			'original_hash_inode_mtime_preserved' => true, 'passive_coverage_admits' => true,
			'production_authority' => false,
		], JSON_THROW_ON_ERROR) . "\n";
	}

	/** Only disposable fixture files: restore the original inode after each refusal. */
	public function parentRetentionTamper( string $title, int $formerParent, bool $derived = false ): int {
		$key = hash( 'sha256', \MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey() );
		$paths = [];
		if ( !$derived ) {
			foreach ( glob( $this->state . '/html/*/' . substr( $key, 0, 2 ) . '/' . $key . '/*.reviewed.cache' ) as $path ) {
				$entry = json_decode( gzdecode( file_get_contents( $path ) ), true, 512, JSON_THROW_ON_ERROR );
				check( ( $entry['retention']['version'] ?? null ) === 1, 'Every reviewed HTML fixture is sealed' );
				if ( $entry['identity']['skin'] === 'vector' ) { $paths['html'] = $path; }
			}
			check( isset( $paths['html'] ), 'Vector fixture exists' );
		}
		foreach ( glob( $this->state . '/reading/*/' . substr( $key, 0, 2 ) . '/' . $key . '/*.cache' ) as $path ) {
			$entry = json_decode( gzdecode( file_get_contents( $path ) ), true, 512, JSON_THROW_ON_ERROR );
			if ( isset( $entry['metadata'][$derived ? '_graph_html' : '_graph_cache'] ) ) {
				$paths['reading'] = $path;
			}
		}
		check( isset( $paths['reading'] ), 'Expected direct or derived fixture exists' );
		$count = 0;
		foreach ( $paths as $kind => $path ) {
			$original = json_decode( gzdecode( file_get_contents( $path ) ), true, 512, JSON_THROW_ON_ERROR );
			check( ( $original['retention']['version'] ?? null ) === 1 &&
				preg_match( '/\A[a-f0-9]{64}\z/D', $original['retention']['mac'] ?? '' ),
				'Original real publication is sealed' );
			foreach ( [ 'omitted-parent', 'revision', 'reverse-digest', 'deadline', 'body-rehashed',
				'invalid-mac', 'legacy-unsealed' ] as $mutation ) {
				$entry = $original;
				if ( $kind === 'html' ) {
					$stamp =& $entry['reviewed_proof']['stamp'];
				} elseif ( $derived ) {
					$stamp =& $entry['metadata']['_graph_html']['stamp'];
				} else {
					$stamp =& $entry['metadata']['_graph_cache'];
				}
				$parents = array_column( $stamp['nodes'], 'id' );
				check( in_array( $formerParent, $parents, true ), 'Former parent in actual sealed source list' );
				switch ( $mutation ) {
					case 'omitted-parent':
						$stamp['nodes'] = array_values( array_filter( $stamp['nodes'],
							static fn( $node ) => $node['id'] !== $formerParent ) );
						break;
					case 'revision':
						foreach ( $stamp['nodes'] as &$node ) {
							if ( $node['id'] === $formerParent ) { $node['revision']++; }
						}
						unset( $node );
						break;
					case 'reverse-digest':
						$stamp['reverse_sha256'] = str_repeat( '0', 64 );
						break;
					case 'deadline':
						$entry['expires']++;
						break;
					case 'body-rehashed':
						$entry['body'] .= 'WD_TAMPERED_RETENTION_SENTINEL';
						if ( $kind === 'html' ) {
							$entry['reviewed_proof']['body_sha256'] = hash( 'sha256', $entry['body'] );
						} elseif ( $derived ) {
							$entry['metadata']['_graph_html']['fragment_sha256'] = hash( 'sha256', $entry['body'] );
						}
						break;
					case 'invalid-mac':
						$entry['retention']['mac'] = str_repeat( '0', 64 );
						break;
					case 'legacy-unsealed':
						unset( $entry['retention'] );
						break;
				}
				unset( $stamp );
				$backup = $path . '.fixture-original';
				check( !file_exists( $backup ) && rename( $path, $backup ), 'Protect original disposable inode' );
				try {
					$payload = gzencode( json_encode( $entry, JSON_THROW_ON_ERROR |
						JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES ), 3 );
					check( file_put_contents( $path, $payload ) === strlen( $payload ) && chmod( $path, 0600 ),
						'Install only disposable tampered snapshot' );
					if ( $kind === 'html' ) {
						$r = $this->request( $title, 'vector', [ 'X-WD-Test-Local-Probe: vector' ] );
						check( $r['cache'] !== 'HIT' && !str_contains( $r['body'], 'WD_TAMPERED_RETENTION_SENTINEL' ),
							'Real HTTP refuses ' . $mutation );
						same( false, json_decode( file_get_contents( $this->state . '/local-probe.json' ), true ),
							'Real local admission refuses ' . $mutation );
					} else {
						$r = $this->readApi( $title, 'vector', 'parser', 'retention-tampered-' . $mutation );
						check( !str_contains( $r['html'], 'WD_TAMPERED_RETENTION_SENTINEL' ),
							'Real Reading never returns tampered bytes' );
					}
					$count++;
				} finally {
					if ( is_file( $path ) ) { unlink( $path ); }
					check( rename( $backup, $path ), 'Restore original disposable file without changing inode' );
				}
			}
		}
		return $count;
	}


	/** Exercise actual file refusal without regenerating the fixture's old files. */
	public function parentRetentionSecurityRefusal( string $title, string $denied, string $label, int $sealVersion = 1, bool $holdFill = true ): int {
		$key = hash( 'sha256', \MediaWiki\Title\Title::newFromText( $title )->getPrefixedDBkey() );
		$before = [];
		$locks = [];
		try {
			foreach ( [ 'html', 'reading' ] as $kind ) {
				$dirs = glob( $this->state . '/' . $kind . '/*/' . substr( $key, 0, 2 ) . '/' . $key );
				same( 1, count( $dirs ), 'Exactly one disposable store directory' );
				$dir = $dirs[0];
				foreach ( glob( $dir . '/*.cache' ) as $path ) {
					$entry = json_decode( gzdecode( file_get_contents( $path ) ), true, 512, JSON_THROW_ON_ERROR );
					check( ( $entry['retention']['version'] ?? null ) === $sealVersion, 'Real old sealed file remains physically present' );
					$before[$path] = [ hash_file( 'sha256', $path ), fileinode( $path ), filemtime( $path ) ];
				}
				$lock = fopen( $dir . '/fill.lock', 'c' );
				check( is_resource( $lock ) && flock( $lock, LOCK_EX | LOCK_NB ), 'Hold existing disposable fill lock' );
				if ( $holdFill ) { $locks[] = $lock; }
				else { fclose( $lock ); }
			}
			same( 4, count( $before ), 'Three original HTML files and one original fragment' );
			$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1';
			foreach ( [
				[ 'vector', VectorCacheEligibility::REVIEWED_DESKTOP_UA ],
				[ 'minerva', 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36' ],
				[ 'minerva', $iphone ],
			] as [ $skin, $ua ] ) {
				$probe = $this->state . '/local-probe.json';
				if ( is_file( $probe ) ) { unlink( $probe ); }
				$r = $this->request( $title, $skin, [ 'X-WD-Test-Local-Probe: ' . $skin ], [], $ua );
				check( !in_array( $r['cache'], [ 'HIT', 'MISS' ], true ), 'Real HTML refuses original file: ' . $label );
				if ( !$holdFill ) {
					same( 'BYPASS; reason=retained-file', $r['cache'], 'Refusal preserves original without a held fixture lock' );
				}
				same( false, json_decode( file_get_contents( $probe ), true, 512, JSON_THROW_ON_ERROR ),
					'Actual local prewarm refuses original file: ' . $label );
				$this->content( $r, [ 'WD graph readable summary' ], [ $denied ] );
			}
			$r = $this->readApi( $title, 'vector', 'parser', $label );
			check( !$this->has( $r['html'], $denied ), 'Actual API does not replay former parent: ' . $label );
			foreach ( $before as $path => $facts ) {
				clearstatcache( true, $path );
				same( $facts, [ hash_file( 'sha256', $path ), fileinode( $path ), filemtime( $path ) ],
					'Refusal did not overwrite original fixture file' );
			}
			return 4;
		} finally {
			foreach ( $locks as $lock ) { fclose( $lock ); }
		}
	}

	public function parentRetentionDeniedTitle( ?string $title ): void {
		$path = $this->state . '/deny-retention-title';
		if ( $title === null ) {
			if ( is_file( $path ) ) { unlink( $path ); }
		} else {
			check( file_put_contents( $path, \MediaWiki\Title\Title::newFromText( $title )->getDBkey() ) !== false,
				'Disposable HTTP permission fixture set' );
		}
	}


	/** Combine the bounded profile pilot and retained-file policies in one real fixture. */
	public function parentRetentionSharedProfile( string $title, callable $editParent ): void {
		$desktop = VectorCacheEligibility::REVIEWED_DESKTOP_UA;
		$android = 'Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 Chrome/130.0 Mobile Safari/537.36';
		$iphone = 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_6 like Mac OS X) AppleWebKit/605.1.15 Version/17.6 Mobile/15E148 Safari/604.1';
		$cases = [ [ 'vector', $desktop ], [ 'minerva', $android ], [ 'minerva', $iphone ] ];
		$this->request( $title, 'vector', [ 'X-WD-Test-Profile-Environment: yes' ], [], $desktop );
		$digest = json_decode( file_get_contents( $this->state . '/profile-environment.json' ), true, 16, JSON_THROW_ON_ERROR );
		check( is_string( $digest ) && preg_match( '/\A[a-f0-9]{64}\z/D', $digest ), 'Actual retained profile environment' );
		$cfg = json_decode( file_get_contents( $this->state . '/config.json' ), true, 32, JSON_THROW_ON_ERROR );
		$contract = \MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphReadReview::readerContract( $cfg['review'], $this->language );
		$page = \MediaWiki\Title\Title::newFromText( $title );
		$identity = \MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::forTitle( $page );
		check( is_array( $identity ) && is_string( $contract ), 'Current exact public pilot identity and contract' );
		// Release the coordinator's read transaction before independent
		// HTTP/CLI publication and the subsequent editorial transaction.
		\MediaWiki\MediaWikiServices::getInstance()->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$pilot = [
			'version' => 1, 'language' => $this->language, 'graph_contract' => $contract,
			'environment_sha256' => $digest, 'review_sha256' => str_repeat( '9', 64 ),
			'scope' => [ \MediaWiki\Extension\Wikidebates\Reading\GraphHtmlProfile::pageDigest(
				$page, $identity['pageId'], $identity['revisionId'], $identity['touched'] ) ],
			'cohorts' => [
				'desktop' => [ [ $desktop, $this->language ] ],
				'handset' => [ [ $android, $this->language ], [ $iphone, $this->language ] ],
			],
		];
		$profilePath = $this->state . '/profile-review.json';
		check( !file_exists( $profilePath ), 'Start without another profile fixture' );
		$write = static function ( array $review ) use ( $profilePath ): void {
			check( file_put_contents( $profilePath, json_encode( $review, JSON_THROW_ON_ERROR ) ) !== false,
				'Write only disposable review' );
		};
		$write( $pilot );
		try {
			$before = $this->renderCount();
			$target = '--page-id=' . $identity['pageId'];
			check( preg_match( '/"state"\s*:\s*"CREATED"/',
				$this->profileMaintenance( [ 'Wikidebates:prepareVectorViewCache', $target, '--json' ] ) ), 'Scoped Vector publication' );
			check( preg_match( '/"MISS"\s*:\s*1\b/',
				$this->profileMaintenance( [ 'MinervaFileCache:prewarm', $target, '--device=android', '--skip-valid' ] ) ), 'Scoped Android publication' );
			check( preg_match( '/"LOCAL_HIT"\s*:\s*1\b/',
				$this->profileMaintenance( [ 'MinervaFileCache:prewarm', $target, '--device=iphone', '--skip-valid' ] ) ), 'iPhone shares Android file' );
			same( $before + 2, $this->renderCount(), 'Only two renders for the three canonical variants' );
			$shared = [];
			foreach ( $cases as [ $skin, $ua ] ) {
				$r = $this->request( $title, $skin, [], [], $ua );
				same( 'HIT', $r['cache'], 'Original scoped profile hit' );
				if ( isset( $shared[$skin] ) ) {
					same( $shared[$skin], $r['body'], 'Android and iPhone share exact bytes' );
				}
				$shared[$skin] = $r['body'];
			}
			$this->clearReading( $title );
			$derived = $this->assertReading( $title, 'created', 'vector-file' );
			$probe = json_decode( file_get_contents( $this->state . '/reading-probe.json' ), true, 32, JSON_THROW_ON_ERROR );
			same( hash( 'sha256', $shared['vector'] ), $probe['profile_source_sha256'], 'Derived fragment has actual scoped shared source' );
			$readingFiles = $this->targetedFragmentFiles( $title );
			$key = hash( 'sha256', $page->getPrefixedDBkey() );
			$snapshot = function () use ( $key, $shared ): array {
				$result = [];
				foreach ( glob( $this->state . '/html/*/' . substr( $key, 0, 2 ) . '/' . $key . '/*.reviewed.cache' ) as $path ) {
					$entry = json_decode( gzdecode( file_get_contents( $path ) ), true, 64, JSON_THROW_ON_ERROR );
					$variant = json_decode( $entry['variant'], true, 16, JSON_THROW_ON_ERROR );
					if ( !is_array( $variant[7] ?? null ) ) { continue; }
					check( ( $entry['retention']['version'] ?? null ) === 1, 'Shared file is sealed' );
					clearstatcache( true, $path );
					$result[$path] = [ hash_file( 'sha256', $path ), fileinode( $path ), filemtime( $path ) ];
				}
				ksort( $result );
				return $result;
			};
			$files = $snapshot();
			same( 2, count( $files ), 'Exactly one Vector and one mobile shared file' );
			echo "WD_PARENT_SHARED_STAGE=published\n";
			$editParent();
			echo "WD_PARENT_SHARED_STAGE=parent-edited\n";
			$renderBeforeReplay = $this->renderCount();
			foreach ( $cases as [ $skin, $ua ] ) {
				$r = $this->request( $title, $skin, [ 'X-WD-Test-Local-Probe: ' . $skin ], [], $ua );
				same( 'HIT', $r['cache'], 'Retained scoped profile survives parent edit' );
				same( $shared[$skin], $r['body'], 'Retained scoped profile exact bytes' );
				same( true, json_decode( file_get_contents( $this->state . '/local-probe.json' ), true ),
					'Same local admission after parent edit' );
			}
			check( preg_match( '/"state"\s*:\s*"LOCAL_HIT"/',
				$this->profileMaintenance( [ 'Wikidebates:prepareVectorViewCache', $target, '--json' ] ) ), 'Retained shared Vector CLI' );
			foreach ( [ 'android', 'iphone' ] as $device ) {
				check( preg_match( '/"LOCAL_HIT"\s*:\s*1\b/',
					$this->profileMaintenance( [ 'MinervaFileCache:prewarm', $target, '--device=' . $device, '--skip-valid' ] ) ),
					'Retained shared mobile CLI ' . $device );
			}
			same( $derived['html'], $this->readApi( $title, 'minerva', 'fragment-cache', 'retained-scoped-profile' )['html'],
				'Existing shared-derived fragment retained' );
			same( $renderBeforeReplay, $this->renderCount(), 'No new render on retained shared hits' );
			same( $files, $snapshot(), 'Original two shared files unchanged' );
			same( $readingFiles, $this->targetedFragmentFiles( $title ), 'Shared-derived fragment unchanged' );

			// Remove authorization without changing the saved file. The old
			// exact files have stale relations too, so no strict source can
			// publish a new Reading fragment until a fresh ordinary view.
			$rotated = $pilot;
			$rotated['review_sha256'] = str_repeat( 'a', 64 );
			$write( $rotated );
			$this->assertReading( $title, 'deferred-reviewed-html', null );
			// assertReading's ordinary Minerva view can create the new
			// profile; the original shared keys must remain unreachable.
			$desktopProbe = $this->request( $title, 'vector', [ 'X-WD-Test-Local-Probe: vector' ], [], $desktop );
			same( false, json_decode( file_get_contents( $this->state . '/local-probe.json' ), true ),
				'Rotated profile cannot use original shared file locally' );
			same( 'MISS', $desktopProbe['cache'], 'Rotated desktop profile uses a new file' );
			$write( $pilot );
			same( $derived['html'], $this->readApi( $title, 'vector', 'fragment-cache', 'restored-scoped-profile' )['html'],
				'Restored review admits original fragment, no renewal' );
			same( $readingFiles, $this->targetedFragmentFiles( $title ), 'Revocation probe did not replace retained fragment' );
			$oldFiles = array_intersect_key( $snapshot(), $files );
			same( $files, $oldFiles, 'Profile rotation never rewrites original files' );
			echo 'WD_PARENT_SHARED_PROFILE ' . json_encode( [
				'language' => $this->language, 'scoped' => true, 'initial_skin_renders' => 2,
				'retained_http_hits' => 3, 'retained_cli_hits' => 3, 'additional_replay_renders' => 0,
				'derived_retained' => true, 'rotated_profile_refused' => true,
				'original_profile_restored' => true, 'original_files_unchanged' => true,
				'production_authority' => false,
			], JSON_THROW_ON_ERROR ) . "\n";
		} finally {
			if ( is_file( $profilePath ) ) { unlink( $profilePath ); }
		}
	}


	public function parentRetentionNoNewDerived( string $title ): void {
		$this->clearReading( $title );
		$this->assertReading( $title, 'deferred-reviewed-html', null );
	}

	public function parentRetentionFreshView( string $title, array $required, array $absent ): void {
		$r = $this->request( $title, 'vector', [ 'Cache-Control: no-cache' ] );
		same( 'BYPASS; reason=request-headers', $r['cache'], 'Ordinary view bypasses anonymous files' );
		$this->content( $r, $required, $absent );
	}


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

	/** Real bounded maintenance, with the very same configuration and cache directory as HTTP. */
	public function canonicalizeFixture( int $parentId, bool $write ): array {
		check( $parentId > 0, 'Exact disposable parent ID' );
		$log = $this->profileMaintenance( [ 'canonicalize-fixture',
			'--after=' . ( $parentId - 1 ), $write ? '--write' : '--preview' ] );
		$events = [];
		foreach ( explode( "\n", $log ) as $line ) {
			if ( str_starts_with( $line, '{' ) ) {
				$events[] = json_decode( $line, true, 32, JSON_THROW_ON_ERROR );
			}
		}
		return $events;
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

	public function uncachedSnapshot( string $title, array $present ): void {
		foreach ( [ 'vector', 'minerva' ] as $skin ) {
			$response = $this->request( $title, $skin, [ 'If-Modified-Since: Tue, 01 Jan 2030 00:00:00 GMT' ] );
			check( !in_array( $response['cache'], [ 'HIT', 'MISS' ], true ), 'Snapshot cannot publish or replay ' . $title );
			$this->content( $response, $present, [ 'wk-graph-navigation-unavailable' ] );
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
			$exit = proc_close( $process );
			$process = null;
			same( 0, $exit, 'Real HTTP move completes before any worker repair' );
			clearstatcache( true, $fixtureLog );
			check( is_file( $fixtureLog ) &&
				str_contains( file_get_contents( $fixtureLog ), 'move-returned-success' ),
				'The real HTTP fixture received the POST and performed a successful MovePage operation' );
			check( !is_file( $log ) || !str_contains( file_get_contents( $log ), 'Move readiness wait started' ),
				'The committed native move does not wait for readiness' );
			$repair();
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


	/** The first response may wait, but it must never be an incomplete article. */
	private function pendingEditorView( array $response ): void {
		same( 503, $response['status'], 'Pending editorial view is not an article response' );
		check( str_contains( $response['cache_control'], 'no-store' ), 'Pending view is private and not cacheable' );
		same( '1', $response['retry_after'], 'Automatic retry has a one-second interval' );
		$this->content( $response, [ 'wk-graph-post-move-wait', 'http-equiv="refresh"' ],
			[ 'wk-graph-navigation-unavailable', 'data-wk-graph-navigation="unavailable"' ] );
		$dom = new DOMDocument();
		check( @$dom->loadHTML( '<?xml encoding="UTF-8">' . $response['body'], LIBXML_NONET ),
			'Parse actual editorial continuation' );
		$xpath = new DOMXPath( $dom );
		same( 1, $xpath->query( '//meta[@http-equiv="refresh" and @content="1"]' )->length,
			'Browser automatically retries the same GET, never the saving POST' );
		same( 0, $xpath->query( '//div[contains(@class,"bandeau-en-tete")]' )->length,
			'No incomplete or stale parent banners in the waiting response' );
	}

	/** Only the disposable loopback wiki; preserve its actual authenticated session. */
	private function editorialRequest( string $path, array &$cookies, ?array $post = null ): array {
		$parsed = parse_url( $path );
		check( is_array( $parsed ) && in_array( $parsed['path'] ?? '', [ '/api.php', '/index.php' ], true ),
			'Editorial test uses an actual disposable wiki entry point' );
		$url = $this->origin . $parsed['path'] . ( isset( $parsed['query'] ) ? '?' . $parsed['query'] : '' );
		$headers = [ 'Accept-Encoding: identity', 'User-Agent: ' . VectorCacheEligibility::REVIEWED_DESKTOP_UA ];
		if ( $cookies ) {
			$headers[] = 'Cookie: ' . self::cookieHeader( $cookies );
		}
		if ( $post !== null ) {
			$headers[] = 'Content-Type: application/x-www-form-urlencoded';
		}
		$body = file_get_contents( $url, false, stream_context_create( [ 'http' => [
			'method' => $post === null ? 'GET' : 'POST',
			'content' => $post === null ? '' : http_build_query( $post ),
			'header' => $headers, 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0,
		] ] ) );
		$status = (int)( explode( ' ', $http_response_header[0] ?? 'HTTP/1.1 0' )[1] ?? 0 );
		$location = '';
		$cacheControl = '';
		$retryAfter = '';
		foreach ( $http_response_header ?? [] as $header ) {
			if ( stripos( $header, 'Cache-Control: ' ) === 0 ) {
				$cacheControl = substr( $header, 15 );
			} elseif ( stripos( $header, 'Retry-After: ' ) === 0 ) {
				$retryAfter = substr( $header, 13 );
			} elseif ( stripos( $header, 'Set-Cookie: ' ) === 0 ) {
				[ $pair ] = explode( ';', substr( $header, 12 ), 2 );
				[ $name, $value ] = explode( '=', $pair, 2 );
				if ( $value === '' || preg_match( '/;\s*Max-Age=0(?:;|$)/i', $header ) ) {
					unset( $cookies[$name] );
				} else {
					$cookies[$name] = $value;
				}
			} elseif ( stripos( $header, 'Location: ' ) === 0 ) {
				$location = substr( $header, 10 );
			}
		}
		check( is_string( $body ), 'Disposable editorial HTTP response' );
		return [ 'status' => $status, 'body' => $body, 'location' => $location,
			'cache_control' => $cacheControl, 'retry_after' => $retryAfter ];
	}

	private static function cookieHeader( array $cookies ): string {
		return implode( '; ', array_map( static fn ( string $name ): string => $name . '=' . $cookies[$name],
			array_keys( $cookies ) ) );
	}

	/** Real independent session, not a forged identity in the request. */
	public function scopedLogin( string $name, string $password ): array {
		check( getenv( 'WD_TEST_SCOPED_HTTP' ) === '1', 'Explicit disposable scoped HTTP fixture' );
		$cookies = [];
		$token = $this->editorialRequest( '/api.php?action=query&meta=tokens&type=login&format=json', $cookies );
		$loginToken = json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['logintoken'];
		$login = $this->editorialRequest( '/api.php', $cookies, [
			'action' => 'login', 'format' => 'json', 'lgname' => $name, 'lgpassword' => $password, 'lgtoken' => $loginToken,
		] );
		same( 'Success', json_decode( $login['body'], true, 512, JSON_THROW_ON_ERROR )['login']['result'],
			'Actual scoped HTTP reader authenticated' );
		check( $cookies !== [], 'Authenticated reader has real session cookies' );
		return $cookies;
	}

	/** Genuine native move with its redirect; first saved-page GET before repair. */
	public function directionalEditorialMove( string $from, string $to, string $parent, array $cookies,
		callable $publish ): void {
		$form = $this->editorialRequest( '/index.php?' . http_build_query( [
			'title' => 'Special:MovePage', 'target' => $from, 'useskin' => 'vector-2022',
		] ), $cookies );
		if ( in_array( $form['status'], [ 302, 303 ], true ) ) {
			$form = $this->editorialRequest( $form['location'], $cookies );
		}
		same( 200, $form['status'], 'Actual native move form' );
		[ $action, $fields ] = self::editorialForm( $form['body'], 'movepage' );
		$fields['wpNewTitleMain'] = $to;
		$fields['wpNewTitleNs'] = '0';
		$fields['wpLeaveRedirect'] = '1';
		$fields['wpReason'] = 'Disposable directional move';
		unset( $fields['wpMovetalk'], $fields['wpMovesubpages'], $fields['wpFixRedirects'] );
		$moved = $this->editorialRequest( $action, $cookies, $fields );
		same( 200, $moved['status'], 'Actual native move response' );
		$publish();
		$view = $this->editorialRequest( '/index.php?' . http_build_query( [
			'title' => $to, 'useskin' => 'vector-2022',
		] ), $cookies );
		same( 200, $view['status'], 'First renamed article before graph repair' );
		$this->content( $view, [ $parent ], [
			'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable', 'data-wk-graph-navigation="unavailable"',
		] );
	}

	/** Save through the ordinary native API, without invoking private maintenance. */
	public function commitEditorialSave( string $title, string $source, array &$cookies, ?string $csrf = null ): array {
		if ( $csrf === null ) {
			$token = $this->editorialRequest( '/api.php?action=query&meta=tokens&format=json', $cookies );
			$csrf = json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['csrftoken'];
		}
		$saved = $this->editorialRequest( '/api.php', $cookies, [
			'action' => 'edit', 'format' => 'json', 'title' => $title, 'text' => $source,
			'nocreate' => 1, 'assert' => 'user', 'token' => $csrf,
			'summary' => 'Directional graph fixture',
		] );
		$edit = json_decode( $saved['body'], true, 512, JSON_THROW_ON_ERROR )['edit'] ?? [];
		same( 'Success', $edit['result'] ?? null, 'Actual native API change commits before directional proof' );
		check( (int)$edit['newrevid'] > (int)$edit['oldrevid'], 'Actual new revision' );
		return $edit;
	}

	/** Real neutral API save, then the first editor GET without any private callback. */
	public function immediateEditorialSave( string $title, string $source, string $parent, array $cookies,
		?int $graphRevision = null ): void {
		$observe = $this->state . '/observe-neutral-commit';
		$log = $this->state . '/neutral-commit.json';
		if ( is_file( $log ) ) { unlink( $log ); }
		file_put_contents( $observe, str_replace( ' ', '_', $title ) );
		$edit = $this->commitEditorialSave( $title, $source, $cookies );
		// A second request is only a loopback barrier; the observer ran
		// in PageSaveComplete, before the deferred metadata repair.
		$this->editorialRequest( '/api.php?action=query&meta=tokens&format=json', $cookies );
		unlink( $observe );
		check( is_file( $log ), 'Observe exact committed neutral revision before deferred repair' );
		$fact = json_decode( file_get_contents( $log ), true, 16, JSON_THROW_ON_ERROR );
		same( (int)$edit['newrevid'], $fact['revision'], 'Observed actual committed revision' );
		same( $graphRevision ?? (int)$edit['oldrevid'], $fact['graph_revision'], 'Graph observation still belongs to old body revision' );
		same( true, $fact['pending'], 'Only observation metadata remains to reconcile' );
		same( true, $fact['fence'], 'Neutral edit never invalidates committed graph certification: ' .
			json_encode( $fact, JSON_THROW_ON_ERROR ) );
		same( 'candidate', $fact['navigation'], 'Actual navigation available before graph metadata repair' );
		$started = hrtime( true );
		foreach ( [ 'vector-2022', 'minerva' ] as $skin ) {
			$view = $this->editorialRequest( '/index.php?' . http_build_query( [
				'title' => $title, 'useskin' => $skin,
			] ), $cookies );
			same( 200, $view['status'], 'Neutral API edit first GET before worker: ' . $skin );
			$this->content( $view, [ $parent ], [
				'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable',
				'data-wk-graph-navigation="unavailable"', 'http-equiv="refresh"',
			] );
		}
		echo 'WD_GRAPH_IMMEDIATE_EDITORIAL_SAVE=PASS ' . $this->language . ' ' .
			round( ( hrtime( true ) - $started ) / 1e6, 2 ) . " ms\n";
	}

	/** Native edit response, then both editor views before ANY scope or worker. */
	public function savedBodyBeforeGraphRepair( string $title, string $source, array $required,
		array $absent, array $cookies, callable $assertPending ): void {
		$this->commitEditorialSave( $title, $source, $cookies );
		$assertPending();
		foreach ( [ 'vector-2022', 'minerva' ] as $skin ) {
			$view = $this->editorialRequest( '/index.php?' . http_build_query( [
				'title' => $title, 'useskin' => $skin,
			] ), $cookies );
			same( 200, $view['status'], 'Changed source body first GET before graph repair: ' . $skin );
			$this->content( $view, $required, [ ...$absent,
				'wk-graph-post-move-wait', 'http-equiv="refresh"', 'wk-graph-navigation-unavailable',
			] );
			$assertPending();
		}
		echo "WD_GRAPH_SOURCE_BODY_BEFORE_REPAIR=PASS {$this->language}\n";
	}

	/** The first saved-page GET can use the directional proof or completed maintenance. */
	public function directionalEditorialSave( string $title, string $source, string $parent, array $cookies,
		callable $publish, ?array $cacheReader = null, ?callable $intervening = null,
		?string $scopeMeasurement = null, ?array $affected = null ): void {
		$token = $this->editorialRequest( '/api.php?action=query&meta=tokens&format=json', $cookies );
		$csrf = json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['csrftoken'];
		$observeNative = $cacheReader !== null && getenv( 'WD_TEST_SCOPED_HTTP' ) === '1';
		$nativeMarker = $this->state . '/observe-committed-projection';
		$nativeLog = $this->state . '/committed-projection.log';
		if ( $observeNative ) {
			$nativeOffset = is_file( $nativeLog ) ? count( file( $nativeLog ) ) : 0;
			file_put_contents( $nativeMarker, str_replace( ' ', '_', $title ) );
		}
		$workerMeasurement = in_array( $scopeMeasurement, [
			'worker-body-only', 'worker-edge-addition', 'worker-edge-removal',
		], true );
		$hintBefore = $workerMeasurement ? $this->moveHintStamp( false ) : null;
		$edit = $this->commitEditorialSave( $title, $source, $cookies, $csrf );
		$saveReturned = hrtime( true );
		$hintObservedMs = null;
		if ( $workerMeasurement ) {
			// No article GET or private maintenance has run. The ordinary
			// committed API edit itself must signal the existing observer.
			// Permit bounded post-response deferred work, not a resignal by a GET.
			$deadline = $saveReturned + 1000000000;
			do {
				$hint = $this->moveHintStamp( false );
				if ( $hint !== null && $hint !== $hintBefore ) { break; }
				usleep( 10000 );
			} while ( hrtime( true ) < $deadline );
			check( $hint !== null && $hint !== $hintBefore,
				'Actual API edit signals the existing observer before the first article GET or worker' );
			$hintObservedMs = round( ( hrtime( true ) - $saveReturned ) / 1e6, 3 );
		}
		if ( $observeNative ) {
			// The separate request is a loopback server barrier: complete
			// the edit's deferred updates before any private graph publication.
			$this->editorialRequest( '/api.php?action=query&meta=tokens&format=json', $cookies );
			unlink( $nativeMarker );
			check( is_file( $nativeLog ), 'Actual API save emitted native projection observation' );
			$events = [];
			foreach ( array_slice( file( $nativeLog, FILE_IGNORE_NEW_LINES ), $nativeOffset ) as $line ) {
				$event = json_decode( $line, true, 16, JSON_THROW_ON_ERROR );
				if ( (int)$event['revision'] === (int)$edit['newrevid'] ) {
					$events[$event['event']] = $event;
				}
			}
			check( isset( $events['save'], $events['native-output'] ), 'Exact API revision observed before publication' );
			$native = $events['native-output'];
			same( 'candidate', $native['projection'], 'Actual web saved revision has native projection' );
			check( $native['same_output'], 'Web native data update reuses its existing ParserOutput' );
			echo 'WD_GRAPH_WEB_COMMITTED_PROJECTION=' . json_encode( [
				'language' => $this->language, 'events' => array_keys( $events ),
				'cacheable' => $native['cacheable'],
				'cache_revision_matches' => (int)$native['cache_revision'] === (int)$edit['newrevid'],
				'parser_cache_saved' => isset( $events['parser-cache-save'] ),
			], JSON_THROW_ON_ERROR ) . "\n";
		}
		$beforePublishViewMs = null;
		check( ( $affected !== null ) === in_array( $scopeMeasurement,
			[ 'worker-edge-addition', 'worker-edge-removal' ], true ), 'Affected child only for topology measurements' );
		if ( $scopeMeasurement !== null && !$workerMeasurement ) {
			check( in_array( $scopeMeasurement, [ 'body-only', 'edge-removal' ], true ) &&
				$cacheReader === null, 'Measure only the actual private scope publication cases' );
			// Independent anonymous GET before the private producer runs.
			// Do not consume the editor's saved-page continuation/session.
			$requestStarted = hrtime( true );
			$closed = $this->request( $title, 'vector' );
			$beforePublishViewMs = round( ( hrtime( true ) - $requestStarted ) / 1e6, 3 );
			$this->content( $closed, [ $parent ], [ 'wk-graph-navigation-unavailable' ] );
		}
		$publicationStarted = hrtime( true );
		$maintenanceReport = $publish();
		$published = hrtime( true );
		$path = '/index.php?' . http_build_query( [ 'title' => $title, 'useskin' => 'vector-2022' ] );
		$oldProof = null;
		$revision = (int)$edit['newrevid'];
		// Read the actual root-revision ParserOutput observed by the
		// existing HTTP hook, not a fabricated session or saved cache key.
		$log = $this->state . '/proof-debug.log';
		$offset = static fn (): int => is_file( $log ) ? count( file( $log ) ) : 0;
		$proof = static function ( int $before ) use ( $revision, $log ): array {
			$lines = file( $log, FILE_IGNORE_NEW_LINES );
			foreach ( array_reverse( array_slice( $lines, $before ) ) as $line ) {
				$fact = json_decode( $line, true, 32, JSON_THROW_ON_ERROR );
				if ( (int)$fact['revision'] === $revision ) {
					return $fact['proof'] ?? [];
				}
			}
			throw new RuntimeException( 'No actual editorial ParserOutput for current revision' );
		};
		if ( $cacheReader !== null ) {
			check( $intervening !== null, 'Existing cache test requires independent intervening mutation' );
			$before = $offset();
			$warm = $this->editorialRequest( $path, $cacheReader );
			same( 200, $warm['status'], 'Independent session warms current saved article' );
			$this->content( $warm, [ $parent ], [ 'wk-graph-navigation-unavailable', 'wk-graph-post-move-wait' ] );
			$oldProof = $proof( $before );
			same( 4, $oldProof['version'] ?? null, 'Real warm current-revision semantic proof' );
			$intervening();
		}
		$affectedTiming = [];
		if ( $affected !== null ) {
			// First request for the changed child in the same actual editor
			// session, before warming the edited parent's saved article.
			$affectedPath = '/index.php?' . http_build_query( [
				'title' => $affected['title'], 'useskin' => 'vector-2022',
			] );
			$affectedStarted = hrtime( true );
			$affectedView = $this->editorialRequest( $affectedPath, $cookies );
			$affectedReturned = hrtime( true );
			same( 200, $affectedView['status'], 'Affected child returns complete article after actual repair' );
			$absent = [ 'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable',
				'data-wk-graph-navigation="unavailable"' ];
			if ( !$affected['present'] ) {
				$absent[] = $affected['parent'];
			}
			$this->content( $affectedView, $affected['present'] ? [ $affected['parent'] ] : [], $absent );
			$affectedTiming = [
				'affected_child_parent_present' => $affected['present'],
				'first_complete_affected_get_ms' => round( ( $affectedReturned - $affectedStarted ) / 1e6, 3 ),
				'save_response_to_affected_get_ms' => round( ( $affectedReturned - $saveReturned ) / 1e6, 3 ),
			];
		}
		$before = $offset();
		$viewStarted = hrtime( true );
		$view = $this->editorialRequest( $path, $cookies );
		$firstViewMs = round( ( hrtime( true ) - $viewStarted ) / 1e6, 3 );
		same( 200, $view['status'], 'First editorial GET succeeds after supplied proof or maintenance' );
		$this->content( $view, [ $parent ], [
			'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable', 'data-wk-graph-navigation="unavailable"',
		] );
		if ( $workerMeasurement ) {
			check( $cacheReader === null && is_array( $maintenanceReport ), 'Actual maintenance timing report' );
			echo 'WD_GRAPH_SAVE_WORKER_TIMING=' . json_encode( [
				'language' => $this->language, 'case' => substr( $scopeMeasurement, 7 ),
				'actual_edit_hint_changed_before_worker' => true,
				'save_response_to_hint_observed_ms' => $hintObservedMs,
				'save_response_to_callback_ms' => round( ( $publicationStarted - $saveReturned ) / 1e6, 3 ),
				'worker_callback_ms' => round( ( $published - $publicationStarted ) / 1e6, 3 ),
				'first_complete_editorial_get_ms' => $firstViewMs,
				'save_response_to_complete_get_ms' => round( ( hrtime( true ) - $saveReturned ) / 1e6, 3 ),
				'scheduler_included' => false, 'preflight_included' => false,
			] + $maintenanceReport + $affectedTiming, JSON_THROW_ON_ERROR ) . "\n";
		} elseif ( $scopeMeasurement !== null ) {
			echo 'WD_GRAPH_SAVE_SCOPE_TIMING=' . json_encode( [
				'language' => $this->language, 'case' => $scopeMeasurement,
				'prepublication_available' => true, 'postpublication_complete' => true,
				'prepublication_probe_ms' => $beforePublishViewMs,
				'fixture_prepare_publish_ms' => round( ( $published - $publicationStarted ) / 1e6, 3 ),
				'save_response_to_published_ms' => round( ( $published - $saveReturned ) / 1e6, 3 ),
				'first_complete_editorial_get_ms' => $firstViewMs,
				'scheduler_included' => false,
			], JSON_THROW_ON_ERROR ) . "\n";
		}
		if ( $oldProof !== null ) {
			same( $oldProof, $proof( $before ), 'Editorial continuation consumes existing v4 ParserOutput, not scoped reparse' );
			echo "WD_GRAPH_EDITORIAL_SEMANTIC_REUSE=PASS {$this->language}\n";
		}
	}

	/**
	 * Exercise both skins and saved-page ApiParse on the real HTTP entry
	 * points. Observe the actual ParserOutput proof, not just its HTML.
	 * The ordinary global case may reuse a valid previously stored file;
	 * closed/scoped cases must never consume or publish a shared entry.
	 */
	public function scopedViews( string $title, string $parent, string $mode, array $registered,
		?callable $refresh = null, bool $currentOnly = false ): void {
		check( getenv( 'WD_TEST_SCOPED_HTTP' ) === '1' &&
			in_array( $mode, [ 'global', 'scoped', 'closed', 'removed', 'snapshot-removed' ], true ), 'Explicit scoped view case' );
		$available = $mode === 'global' || $mode === 'scoped';
		$required = $available ? [ $parent ] : ( $mode === 'closed' ? [ 'wk-graph-navigation-unavailable' ] : [] );
		$absent = $available ? [ 'wk-graph-navigation-unavailable' ] : [ $parent ];
		if ( in_array( $mode, [ 'removed', 'snapshot-removed' ], true ) ) {
			$absent[] = 'wk-graph-navigation-unavailable';
		}
		$started = hrtime( true );
		$views = $apis = 0;
		$samples = [];
		foreach ( [ [], $registered ] as $cookies ) {
			// Under the explicit historical anonymous-file policy the canonical
			// anonymous page may be retained. The current API is still tested
			// anonymously, and both registered skins must use fresh relations.
			foreach ( $currentOnly && !$cookies ? [] : [ 'vector', 'minerva' ] as $skin ) {
				if ( $refresh !== null ) { $refresh(); }
				$log = $this->state . '/proof-debug.log';
				$before = is_file( $log ) ? count( file( $log ) ) : 0;
				$headers = $cookies ? [ 'Cookie: ' . self::cookieHeader( $cookies ) ] : [];
				// Canonical anonymous view tests actual file admission; the
				// authenticated request uses a real skin selection.
				$query = $cookies ? [ 'useskin' => $skin ] : [];
				$response = $this->request( $title, $skin, $headers, $query );
				$this->content( $response, $required, $absent );
				$sample = end( $this->measurements );
				$samples[] = [ 'kind' => 'view', 'audience' => $cookies ? 'registered' : 'anonymous',
					'skin' => $skin, 'cache' => $sample['cache'], 'elapsed_ms' => $sample['milliseconds'] ];
				if ( in_array( $mode, [ 'scoped', 'closed', 'snapshot-removed' ], true ) ) {
					check( !in_array( $response['cache'], [ 'HIT', 'MISS' ], true ),
						'Transient local or refused graph cannot replay or publish shared HTML' );
					$control = implode( ', ', $response['headers']['cache-control'] ?? [] );
					check( preg_match( '/(?:^|,\s*)(?:private|no-store)(?:,|$)/i', $control ) &&
						!preg_match( '/(?:^|,\s*)(?:public|s-maxage=[1-9][0-9]*)(?:,|$)/i', $control ),
						'Transient HTML is not shared-cacheable' );
					// A browser validator must not produce a stale 304.
					$conditional = $this->request( $title, $skin,
						[ ...$headers, 'If-Modified-Since: Tue, 01 Jan 2030 00:00:00 GMT' ], $query );
					$this->content( $conditional, $required, $absent );
					$sample = end( $this->measurements );
					$samples[] = [ 'kind' => 'conditional', 'audience' => $cookies ? 'registered' : 'anonymous',
						'skin' => $skin, 'cache' => $sample['cache'], 'elapsed_ms' => $sample['milliseconds'] ];
					check( !in_array( $conditional['cache'], [ 'HIT', 'MISS' ], true ),
						'Conditional request cannot replay or publish transient HTML' );
				}
				if ( in_array( $mode, [ 'scoped', 'snapshot-removed' ], true ) ) {
					$seen = false;
					foreach ( array_slice( file( $log, FILE_IGNORE_NEW_LINES ), $before ) as $line ) {
						$fact = json_decode( $line, true, 32, JSON_THROW_ON_ERROR );
						if ( in_array( $fact['scope_marker'] ?? null, [ 'scoped-uncacheable', 'snapshot-uncacheable' ], true ) ) {
							$seen = true;
							same( 0, $fact['expiry'], 'Actual scoped HTTP ParserOutput expires immediately' );
							same( false, $fact['cacheable'], 'Actual scoped HTTP ParserOutput is not cacheable' );
							same( [ 'status' => 'blocked' ], $fact['proof'], 'Scoped output has no shared graph proof' );
						}
					}
					check( $seen, 'Actual web parser used a private transient graph read' );
				}
				$views++;
			}
			if ( $refresh !== null ) { $refresh(); }
			$apiStarted = hrtime( true );
			$api = $this->editorialRequest( '/api.php?' . http_build_query( [
				'action' => 'parse', 'format' => 'json', 'formatversion' => 2,
				'prop' => 'text|revid', 'page' => $title,
			] ), $cookies );
			$samples[] = [ 'kind' => 'api', 'audience' => $cookies ? 'registered' : 'anonymous',
				'elapsed_ms' => round( ( hrtime( true ) - $apiStarted ) / 1e6, 2 ) ];
			same( 200, $api['status'], 'Actual saved-page ApiParse response' );
			$parsed = json_decode( $api['body'], true, 512, JSON_THROW_ON_ERROR );
			check( is_string( $parsed['parse']['text'] ?? null ), 'Actual current API HTML' );
			$this->content( [ 'body' => $parsed['parse']['text'] ], $required, $absent );
			check( preg_match( '/(?:^|,\s*)(?:private|no-store)(?:,|$)/i', $api['cache_control'] ) &&
				!preg_match( '/(?:^|,\s*)(?:public|s-maxage=[1-9][0-9]*)(?:,|$)/i', $api['cache_control'] ),
				'Reviewed saved-page API is not shared-cacheable' );
			$apis++;
		}
		// Separate request latency from proof preparation, assertions and aggregate lab time.
		echo 'WD_GRAPH_SCOPED_HTTP_SAMPLES ' . json_encode( [
			'language' => $this->language, 'case' => $mode, 'samples' => $samples,
		], JSON_THROW_ON_ERROR ) . "\n";
		echo 'WD_GRAPH_SCOPED_HTTP ' . json_encode( [
			'language' => $this->language, 'case' => $mode, 'views' => $views, 'api' => $apis,
			'elapsed_ms' => round( ( hrtime( true ) - $started ) / 1e6, 2 ),
		], JSON_THROW_ON_ERROR ) . "\n";
	}

	private static function editorialForm( string $html, string $id ): array {
		$dom = new DOMDocument();
		check( @$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET ), 'Parse disposable editorial form' );
		$xpath = new DOMXPath( $dom );
		$forms = $xpath->query( '//form[@id="' . $id . '"]' );
		check( $forms->length === 1, 'Expected actual editorial form ' . $id );
		$form = $forms->item( 0 );
		$pairs = [];
		foreach ( $xpath->query( './/input[@name] | .//textarea[@name]', $form ) as $field ) {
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
		return [ $form->getAttribute( 'action' ), $values ];
	}

	/** Read only the metadata of the existing disposable mutation hint. */
	private function moveHintStamp( bool $required = true ): ?array {
		$wiki = \MediaWiki\WikiMap\WikiMap::getCurrentWikiId();
		$path = dirname( $this->state ) . '/' . hash( 'sha256', $wiki ) . '/locks/graph-mutation-hint';
		clearstatcache( true, $path );
		$info = @lstat( $path );
		if ( $info === false && !$required ) { return null; }
		check( is_array( $info ) && $info['size'] === 0 && ( $info['mode'] & 0170777 ) === 0100600,
			'Existing private editorial hint is an empty regular file' );
		return [ $info['dev'], $info['ino'] ];
	}

	/** Exercise both actual special-page POSTs, with independent graph maintenance between them. */
	public function confirmRenameWithWorker( string $from, string $to, string $editor, string $password,
		int $parentId, callable $repairAfterMove, callable $repairAfterConfirm, array $required,
		bool $deferredConfirm = false, ?callable $lateMutation = null ): void {
		$cookies = [];
		$token = $this->editorialRequest( '/api.php?action=query&meta=tokens&type=login&format=json', $cookies );
		$loginToken = json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['logintoken'];
		$login = $this->editorialRequest( '/api.php', $cookies, [
			'action' => 'login', 'format' => 'json', 'lgname' => $editor, 'lgpassword' => $password, 'lgtoken' => $loginToken,
		] );
		same( 'Success', json_decode( $login['body'], true, 512, JSON_THROW_ON_ERROR )['login']['result'],
			'Actual disposable editor authenticated' );
		$move = $this->editorialRequest( '/index.php?' . http_build_query( [
			'title' => 'Special:MovePage', 'target' => $from, 'useskin' => 'vector-2022',
		] ), $cookies );
		if ( in_array( $move['status'], [ 302, 303 ], true ) ) {
			$move = $this->editorialRequest( $move['location'], $cookies );
		}
		same( 200, $move['status'], 'Actual native move form' );
		[ $action, $fields ] = self::editorialForm( $move['body'], 'movepage' );
		$fields['wpNewTitleMain'] = $to;
		$fields['wpNewTitleNs'] = '0';
		$fields['wpLeaveRedirect'] = '1';
		$fields['wpReason'] = 'Disposable combined rename';
		unset( $fields['wpMovetalk'], $fields['wpMovesubpages'], $fields['wpFixRedirects'] );
		$moved = $this->editorialRequest( $action, $cookies, $fields );
		same( 200, $moved['status'], 'Actual native move success page' );
		[ $action, $fields ] = self::editorialForm( $moved['body'], 'wk-rename-form' );
		same( [ $parentId ], array_map( 'intval', $fields['parents'] ?? [] ), 'One exact parent is offered' );
		// The observer is absent and no worker has repaired this committed
		// move yet. Both actual editor visits render the article but withhold navigation.
		$hint = $this->moveHintStamp();
		$anonCookies = [];
		$anonymous = $this->editorialRequest( '/index.php?' . http_build_query( [
			'title' => $to, 'useskin' => 'vector-2022',
		] ), $anonCookies );
		$this->content( $anonymous, [], [ 'wk-graph-post-move-wait' ] );
		same( $hint, $this->moveHintStamp(), 'Anonymous request cannot re-notify the observer' );
		foreach ( [ 'vector-2022', 'minerva' ] as $skin ) {
			$pending = $this->editorialRequest( '/index.php?' . http_build_query( [
				'title' => $to, 'useskin' => $skin,
			] ), $cookies );
			$this->pendingEditorView( $pending );
			check( str_contains( $pending['cache_control'], 'no-store' ), 'Wait response is not cacheable' );
			$next = $this->moveHintStamp();
			if ( $skin === 'vector-2022' ) {
				check( $next !== $hint, 'First matching pending GET re-notifies the private observer' );
			} else {
				same( $hint, $next, 'Repeated GET with the same pending token does not churn the hint' );
			}
			$hint = $next;
		}
		$repairAfterMove();
		$first = $this->editorialRequest( '/index.php?' . http_build_query( [
			'title' => $to, 'useskin' => 'vector-2022',
		] ), $cookies );
		same( 200, $first['status'], 'First actual article after independent repair' );
		$this->content( $first, $required, [ 'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable' ] );

		if ( $deferredConfirm ) {
			// A second independent mutation after the first gate was
			// consumed. No observer or repair may run before the first GET.
			$saved = $this->editorialRequest( $action, $cookies, $fields );
			same( 303, $saved['status'], 'Successful parent confirmation is not replayed' );
			parse_str( (string)parse_url( $saved['location'], PHP_URL_QUERY ), $query );
			same( $to, str_replace( '_', ' ', $query['title'] ?? '' ), 'Redirect preserves moved argument' );
			$hint = $this->moveHintStamp();
			foreach ( [ 'vector-2022', 'minerva' ] as $skin ) {
				$pending = $this->editorialRequest( '/index.php?' . http_build_query( [
					'title' => $to, 'useskin' => $skin,
				] ), $cookies );
				$this->pendingEditorView( $pending );
				check( str_contains( $pending['cache_control'], 'no-store' ), 'Wait response is not cacheable' );
				$next = $this->moveHintStamp();
				if ( $skin === 'vector-2022' ) {
					check( $next !== $hint, 'Parent rewrite has its own new notification budget' );
				} else {
					same( $hint, $next, 'Repeated parent rewrite GET does not churn the hint' );
				}
				$hint = $next;
			}
			$repairAfterConfirm();
			check( $lateMutation !== null, 'Delayed fixture requires a genuine second SQL mutation' );
			$lateMutation();
			same( $hint, $this->moveHintStamp(), 'Late SQL touch did not publish an editorial hint' );
			$pending = $this->editorialRequest( '/index.php?' . http_build_query( [
				'title' => $to, 'useskin' => 'minerva',
			] ), $cookies );
			// The late mutation only advances page_touched on the existing
			// parent revision. Its independently verified relation is unchanged.
			same( 200, $pending['status'], 'Neutral SQL touch does not block the article' );
			$this->content( $pending, $required,
				[ 'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable', 'data-wk-graph-navigation="unavailable"' ] );
			$next = $this->moveHintStamp();
			$pending = $this->editorialRequest( '/index.php?' . http_build_query( [
				'title' => $to, 'useskin' => 'vector-2022',
			] ), $cookies );
			same( 200, $pending['status'], 'Neutral SQL touch preserves both registered views' );
			$this->content( $pending, $required,
				[ 'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable', 'data-wk-graph-navigation="unavailable"' ] );
			same( $next, $this->moveHintStamp(), 'Neutral read does not churn the maintenance hint' );
			$repairAfterMove();
			foreach ( [ 'minerva', 'vector-2022' ] as $skin ) {
				$ready = $this->editorialRequest( '/index.php?' . http_build_query( [
					'title' => $to, 'useskin' => $skin,
				] ), $cookies );
				same( 200, $ready['status'], 'First real article after delayed parent confirmation' );
				$this->content( $ready, $required, [ 'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable' ] );
			}
			same( $next, $this->moveHintStamp(), 'Ready article does not publish an extra hint' );
			echo "WD_POST_MOVE_RENOTIFY_HTTP=PASS\n";
			return;
		}

		$wiki = \MediaWiki\WikiMap\WikiMap::getCurrentWikiId();
		$lockPath = dirname( $this->state ) . '/' . hash( 'sha256', $wiki ) . '/locks/graph-wakeup-active.lock';
		$guard = fopen( $lockPath, 'c+b' );
		check( is_resource( $guard ), 'Disposable confirmation observer lock opens' );
		chmod( $lockPath, 0600 );
		$process = null;
		$log = $this->state . '/move-readiness.log';
		try {
			check( flock( $guard, LOCK_EX | LOCK_NB ), 'Disposable confirmation observer active' );
			if ( is_file( $log ) ) { unlink( $log ); }
			$parsed = parse_url( $action );
			same( '/index.php', $parsed['path'], 'Confirmation posts to the actual special page' );
			$client = <<<'PHP'
$body = file_get_contents( $argv[1], false, stream_context_create( [
	'http' => [ 'method' => 'POST', 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0,
		'header' => [ 'Cookie: ' . $argv[2], 'Content-Type: application/x-www-form-urlencoded' ],
		'content' => $argv[3] ],
] ) );
if ( $body === false || !str_contains( $http_response_header[0] ?? '', ' 303 ' ) ) {
	fwrite( STDERR, 'Disposable confirmation HTTP status: ' . ( $http_response_header[0] ?? 'missing' ) . "\n" );
	exit( 1 );
}
foreach ( $http_response_header as $line ) {
	if ( stripos( $line, 'Location: ' ) === 0 ) {
		parse_str( (string)parse_url( substr( $line, 10 ), PHP_URL_QUERY ), $query );
		exit( str_replace( '_', ' ', $query['title'] ?? '' ) === $argv[4] ? 0 : 1 );
	}
}
exit( 1 );
PHP;
			$process = proc_open( [ PHP_BINARY, '-r', $client,
				$this->origin . '/index.php?' . ( $parsed['query'] ?? '' ),
				self::cookieHeader( $cookies ), http_build_query( $fields ), $to ],
				[ STDIN, STDOUT, STDERR ], $pipes );
			check( is_resource( $process ), 'Independent real confirmation POST launched' );
			$exit = proc_close( $process );
			$process = null;
			same( 0, $exit, 'Real confirmation redirects before independent graph repair' );
			check( !is_file( $log ) || !str_contains( file_get_contents( $log ), 'Move readiness wait started' ),
				'Confirmed parent edit does not wait for the worker' );
			$repairAfterConfirm();
			$first = $this->editorialRequest( '/index.php?' . http_build_query( [ 'title' => $to, 'useskin' => 'vector-2022' ] ), $cookies );
			same( 200, $first['status'], 'First editor return after confirmation' );
			$this->content( $first, $required, [ 'wk-graph-navigation-unavailable' ] );
			foreach ( [ 'vector', 'minerva' ] as $skin ) {
				$this->content( $this->request( $to, $skin ), $required, [ 'wk-graph-navigation-unavailable' ] );
			}
		} finally {
			if ( is_resource( $process ) ) {
				proc_terminate( $process );
				proc_close( $process );
			}
			fclose( $guard );
		}
	}

	/**
	 * Actual direct argument parents, not just the moved child's return.
	 * One parent is rewritten and the other keeps a customized label.
	 * Both must survive the independent second mutation and a late touch.
	 */
	public function parentViewsAfterMove( string $from, string $to, string $editor, string $password,
		int $selectedId, array $parents, string $root, string $customLabel, string $unrelated,
		callable $repair, callable $inspectSaved, callable $lateTouch ): void {
		$cookies = [];
		$token = $this->editorialRequest( '/api.php?action=query&meta=tokens&type=login&format=json', $cookies );
		$loginToken = json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['logintoken'];
		$login = $this->editorialRequest( '/api.php', $cookies, [
			'action' => 'login', 'format' => 'json', 'lgname' => $editor, 'lgpassword' => $password, 'lgtoken' => $loginToken,
		] );
		same( 'Success', json_decode( $login['body'], true, 512, JSON_THROW_ON_ERROR )['login']['result'],
			'Actual disposable parent-view editor authenticated' );
		$move = $this->editorialRequest( '/index.php?' . http_build_query( [
			'title' => 'Special:MovePage', 'target' => $from, 'useskin' => 'vector-2022',
		] ), $cookies );
		if ( in_array( $move['status'], [ 302, 303 ], true ) ) {
			$move = $this->editorialRequest( $move['location'], $cookies );
		}
		same( 200, $move['status'], 'Actual parent-view move form' );
		[ $action, $fields ] = self::editorialForm( $move['body'], 'movepage' );
		$fields['wpNewTitleMain'] = $to;
		$fields['wpNewTitleNs'] = '0';
		$fields['wpLeaveRedirect'] = '1';
		$fields['wpReason'] = 'Disposable direct parent navigation regression';
		unset( $fields['wpMovetalk'], $fields['wpMovesubpages'], $fields['wpFixRedirects'] );
		$moved = $this->editorialRequest( $action, $cookies, $fields );
		same( 200, $moved['status'], 'Actual parent-view move success' );
		[ $action, $fields ] = self::editorialForm( $moved['body'], 'wk-rename-form' );
		same( [ $selectedId ], array_map( 'intval', $fields['parents'] ?? [] ),
			'Only the exact displayed label is offered, not the customized parent' );

		$view = function ( string $title, string $skin ) use ( &$cookies ): array {
			return $this->editorialRequest( '/index.php?' . http_build_query( [
				'title' => $title, 'useskin' => $skin,
			] ), $cookies );
		};
		$pending = function ( string $title, string $skin ) use ( $view ): void {
			$result = $view( $title, $skin );
			$this->pendingEditorView( $result );
			check( str_contains( $result['cache_control'], 'no-store' ), 'Parent wait is private and not cacheable' );
		};
		$ready = function ( string $title, string $skin, array $required ) use ( $view ): void {
			$result = $view( $title, $skin );
			same( 200, $result['status'], 'First complete related article: ' . $title );
			$this->content( $result, $required,
				[ 'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable', 'data-wk-graph-navigation="unavailable"' ] );
		};
		$hint = $this->moveHintStamp();
		$pending( $parents[0], 'vector-2022' );
		$next = $this->moveHintStamp();
		check( $next !== $hint, 'Opening the affected parent re-notifies the existing worker' );
		$pending( $parents[1], 'minerva' );
		$pending( $to, 'vector-2022' );
		same( $next, $this->moveHintStamp(), 'Related parent and child share one pending-token hint' );
		$this->content( $view( $unrelated, 'vector-2022' ), [], [ 'wk-graph-post-move-wait' ] );
		// A root debate must not be asked for an argument-navigation stamp.
		$this->content( $view( $root, 'minerva' ), [], [ 'wk-graph-post-move-wait' ] );
		same( $next, $this->moveHintStamp(), 'Unrelated and debate views do not re-notify this continuation' );

		$repair();
		$ready( $to, 'vector-2022', [ ...$parents, $root ] );
		$ready( $parents[0], 'minerva', [ $root ] );
		$ready( $parents[1], 'vector-2022', [ $root, $customLabel ] );

		$saved = $this->editorialRequest( $action, $cookies, $fields );
		same( 303, $saved['status'], 'Actual selected parent confirmation commits once' );
		$inspectSaved();
		$hint = $this->moveHintStamp();
		$savedParent = $view( $parents[0], 'minerva' );
		same( 200, $savedParent['status'], 'Rewritten parent available before graph repair' );
		$this->content( $savedParent, [ $to ], [ 'wk-graph-post-move-wait', 'http-equiv="refresh"' ] );
		$pending( $parents[1], 'vector-2022' );
		$next = $this->moveHintStamp();
		check( $next !== $hint, 'Unchanged related parent re-notifies existing worker' );
		$pending( $to, 'minerva' );
		same( $next, $this->moveHintStamp(), 'Related views share the new confirmation budget' );
		$repair();

		// The child is already complete. The late SQL touch changes no
		// source revision or relation, so both parents remain readable.
		$ready( $to, 'minerva', [ ...$parents, $root ] );
		$lateTouch();
		same( $next, $this->moveHintStamp(), 'Late native touch has no editorial hint of its own' );
		$savedParent = $view( $parents[0], 'vector-2022' );
		same( 200, $savedParent['status'], 'Rewritten parent still shows its body after a late touch' );
		$this->content( $savedParent, [ $to ], [ 'wk-graph-post-move-wait', 'http-equiv="refresh"' ] );
		$ready( $parents[1], 'minerva', [ $root, $customLabel ] );
		$lateHint = $this->moveHintStamp();
		$ready( $parents[1], 'vector-2022', [ $root, $customLabel ] );
		same( $lateHint, $this->moveHintStamp(), 'Neutral read does not churn the maintenance hint' );
		$repair();
		$ready( $parents[0], 'vector-2022', [ $root, $to ] );
		$ready( $parents[1], 'minerva', [ $root, $customLabel ] );
		same( $lateHint, $this->moveHintStamp(), 'Actual complete parent views do not notify again' );
		echo "WD_POST_RENAME_PARENT_VIEWS_HTTP=PASS\n";
	}

	/** Actual API or source-form save followed by native undo or API/Web rollback, without an active observer. */
	public function nativeSaveUndoViews( string $title, string $editor, string $password,
		string $modifiedSource, callable $inspectSaved, callable $repair, array $required,
		array $related = [], string $reversion = 'undo', bool $sourceForm = false ): void {
		check( in_array( $reversion, [ 'undo', 'api', 'web' ], true ), 'Known native reversion route' );
		$cookies = [];
		$token = $this->editorialRequest( '/api.php?action=query&meta=tokens&type=login&format=json', $cookies );
		$loginToken = json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['logintoken'];
		$login = $this->editorialRequest( '/api.php', $cookies, [
			'action' => 'login', 'format' => 'json', 'lgname' => $editor, 'lgpassword' => $password, 'lgtoken' => $loginToken,
		] );
		same( 'Success', json_decode( $login['body'], true, 512, JSON_THROW_ON_ERROR )['login']['result'],
			'Actual disposable undo editor authenticated' );
		$token = $this->editorialRequest( '/api.php?action=query&meta=tokens&format=json', $cookies );
		$csrf = json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['csrftoken'];
		$redirectPath = null;
		$view = function ( string $skin ) use ( $title, &$cookies, &$redirectPath ): array {
			if ( $redirectPath !== null ) {
				parse_str( (string)parse_url( $redirectPath, PHP_URL_QUERY ), $query );
				return $this->editorialRequest( $redirectPath .
					( isset( $query['useskin'] ) ? '' : '&useskin=' . urlencode( $skin ) ), $cookies );
			}
			return $this->editorialRequest( '/index.php?' . http_build_query( [
				'title' => $title, 'useskin' => $skin,
			] ), $cookies );
		};
		$pending = function ( string $skin ) use ( $view, $required ): void {
			$result = $view( $skin );
			same( 200, $result['status'], 'Saved article body is available before graph repair' );
			$this->content( $result, $required, [
				'wk-graph-post-move-wait', 'http-equiv="refresh"', 'wk-graph-navigation-unavailable',
			] );
		};
		$ready = function ( string $skin ) use ( $view, $required ): void {
			$result = $view( $skin );
			same( 200, $result['status'], 'Ordinary mutation first complete article is available' );
			$this->content( $result, $required,
				[ 'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable', 'data-wk-graph-navigation="unavailable"' ] );
		};

		$relatedViews = function ( bool $undone, bool $pending, string $skin ) use ( $related, &$cookies ): void {
			// Until the worker commits, affected children see the preceding
			// committed graph. The real repair then changes the same assertions.
			$committed = $pending ? !$undone : $undone;
			foreach ( $related[(int)$committed] ?? [] as $name => $expected ) {
				$result = $this->editorialRequest( '/index.php?' . http_build_query( [
					'title' => $name, 'useskin' => $skin,
				] ), $cookies );
				same( 200, $result['status'], 'Direct old/new child view: ' . $name );
				$this->content( $result, [], [ 'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable', 'http-equiv="refresh"' ] );
				$dom = new DOMDocument();
				check( @$dom->loadHTML( '<?xml encoding="UTF-8">' . $result['body'], LIBXML_NONET ),
					'Parse current direct child navigation' );
				$xpath = new DOMXPath( $dom );
				foreach ( $expected['present'] as $parent ) {
					check( $xpath->query( '//div[contains(@class,"bandeau-en-tete")]//a[@title="' . $parent . '"]' )->length > 0,
						'Current child has parent ' . $parent );
				}
				foreach ( $expected['absent'] as $parent ) {
					same( 0, $xpath->query( '//div[contains(@class,"bandeau-en-tete")]//a[@title="' . $parent . '"]' )->length,
						'Current child no longer has parent ' . $parent );
				}
			}
		};

		$hint = $this->moveHintStamp();
		if ( $sourceForm ) {
			$currentRevision = function () use ( $title, &$cookies ): int {
				$path = '/api.php?' . http_build_query( [
					'action' => 'query', 'prop' => 'revisions', 'rvprop' => 'ids',
					'titles' => $title, 'format' => 'json', 'formatversion' => 2,
				] );
				$reply = $this->editorialRequest( $path, $cookies );
				return (int)json_decode( $reply['body'], true, 512, JSON_THROW_ON_ERROR )
					['query']['pages'][0]['revisions'][0]['revid'];
			};
			$before = $currentRevision();
			$form = $this->editorialRequest( '/index.php?' . http_build_query( [
				'title' => $title, 'action' => 'edit', 'useskin' => 'vector-2022',
			] ), $cookies );
			same( 200, $form['status'], 'Actual native source edit form opens' );
			[ $action, $fields ] = self::editorialForm( $form['body'], 'editform' );
			check( isset( $fields['wpTextbox1'], $fields['wpEditToken'] ), 'Actual native textarea and token exist' );
			$fields['wpTextbox1'] = $modifiedSource;
			$fields['wpSave'] = '1';
			$saved = $this->editorialRequest( $action, $cookies, $fields );
			check( in_array( $saved['status'], [ 302, 303 ], true ), 'Native source save redirects' );
			$redirectPath = $saved['location'];
			$edit = [ 'oldrevid' => $before, 'newrevid' => $currentRevision() ];
		} else {
			$saved = $this->editorialRequest( '/api.php', $cookies, [
				'action' => 'edit', 'format' => 'json', 'title' => $title, 'text' => $modifiedSource,
				'nocreate' => 1, 'assert' => 'user', 'token' => $csrf,
				'summary' => 'Disposable native save before actual undo',
			] );
			$edit = json_decode( $saved['body'], true, 512, JSON_THROW_ON_ERROR )['edit'] ?? [];
			same( 'Success', $edit['result'] ?? null, 'Actual native API edit commits' );
		}
		check( (int)$edit['oldrevid'] > 0 && (int)$edit['newrevid'] > (int)$edit['oldrevid'], 'Exact new saved revision' );
		$inspectSaved( false, (int)$edit['newrevid'] );
		check( $hint !== $this->moveHintStamp(), 'Native edit signals observer after commit' );
		$pending( 'vector-2022' );
		$relatedViews( false, true, 'minerva' );
		$repair();
		$ready( 'vector-2022' );
		$relatedViews( false, false, 'minerva' );

		if ( $reversion !== 'undo' ) {
			$token = $this->editorialRequest( '/api.php?action=query&meta=tokens&type=rollback&format=json', $cookies );
			$rollbackToken = json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['rollbacktoken'];
			check( is_string( $rollbackToken ) && $rollbackToken !== '', 'Real rollback token' );
			$hint = $this->moveHintStamp();
			if ( $reversion === 'api' ) {
				$parameters = [
					'action' => 'rollback', 'format' => 'json', 'title' => $title,
					'user' => $editor, 'assert' => 'user', 'summary' => 'Disposable native relation rollback',
				];
				$refused = $this->editorialRequest( '/api.php', $cookies, $parameters + [ 'token' => 'invalid' ] );
				same( 'badtoken', json_decode( $refused['body'], true, 512, JSON_THROW_ON_ERROR )['error']['code'] ?? null,
					'Invalid API rollback token is refused' );
			} else {
				// Exercise the actual RollbackAction with its native salted
				// token, not another edit API call or the undo edit form.
				$parameters = [ 'from' => $editor, 'hidediff' => '1', 'summary' => 'Disposable Web relation rollback' ];
				$path = '/index.php?' . http_build_query( [
					'title' => $title, 'action' => 'rollback', 'useskin' => 'minerva',
				] );
				$refused = $this->editorialRequest( $path, $cookies, $parameters + [ 'token' => 'invalid' ] );
				check( !preg_match( '/"wgRollbackSuccess"\s*:\s*true/', $refused['body'] ),
					'Invalid Web rollback does not report success' );
			}
			same( $hint, $this->moveHintStamp(), 'Refused rollback does not publish an editorial hint' );
			$afterRefusal = $this->editorialRequest( '/api.php?' . http_build_query( [
				'action' => 'query', 'prop' => 'revisions', 'titles' => $title,
				'rvprop' => 'ids', 'format' => 'json', 'formatversion' => 2,
			] ), $cookies );
			$observed = json_decode( $afterRefusal['body'], true, 512, JSON_THROW_ON_ERROR );
			same( (int)$edit['newrevid'], (int)( $observed['query']['pages'][0]['revisions'][0]['revid'] ?? 0 ),
				'Refused rollback preserves the exact current revision' );
			if ( $reversion === 'api' ) {
				$result = $this->editorialRequest( '/api.php', $cookies, $parameters + [ 'token' => $rollbackToken ] );
				$rolledBack = json_decode( $result['body'], true, 512, JSON_THROW_ON_ERROR )['rollback'] ?? [];
				same( (int)$edit['newrevid'], (int)( $rolledBack['old_revid'] ?? 0 ), 'Real rollback reverts exact saved revision' );
				same( (int)$edit['oldrevid'], (int)( $rolledBack['last_revid'] ?? 0 ), 'Rollback restores exact distinct-author baseline' );
				check( (int)( $rolledBack['revid'] ?? 0 ) > (int)$edit['newrevid'], 'Rollback creates a new committed revision' );
			} else {
				$result = $this->editorialRequest( $path, $cookies, $parameters + [ 'token' => $rollbackToken ] );
				same( 200, $result['status'], 'Native Web rollback returns its success page' );
				check( preg_match( '/"wgRollbackSuccess"\s*:\s*true/', $result['body'] ) === 1,
					'Native Web rollback exports its real success flag' );
			}
		} else {
			$form = $this->editorialRequest( '/index.php?' . http_build_query( [
				'title' => $title, 'action' => 'edit', 'undo' => $edit['newrevid'],
				'undoafter' => $edit['oldrevid'], 'useskin' => 'minerva',
			] ), $cookies );
			same( 200, $form['status'], 'Native undo form opens' );
			[ $action, $fields ] = self::editorialForm( $form['body'], 'editform' );
			check( isset( $fields['wpTextbox1'], $fields['wpEditToken'] ), 'Actual undo form supplies restored text and token' );
			$fields['wpSave'] = '1';
			$hint = $this->moveHintStamp();
			$undone = $this->editorialRequest( $action, $cookies, $fields );
			check( in_array( $undone['status'], [ 302, 303 ], true ), 'Native undo saves once and redirects' );
			$redirectPath = $undone['location'];
		}
		$inspectSaved( true, (int)$edit['newrevid'] );
		check( $hint !== $this->moveHintStamp(), 'Actual native reversion signals observer after commit' );
		$pending( 'minerva' );
		$relatedViews( true, true, 'vector-2022' );
		$repair();
		$ready( 'minerva' );
		$relatedViews( true, false, 'vector-2022' );
		if ( $reversion === 'api' ) {
			echo "WD_POST_NATIVE_RELATION_ROLLBACK_HTTP=PASS\n";
		} elseif ( $reversion === 'web' ) {
			echo "WD_POST_NATIVE_RELATION_WEB_ROLLBACK_HTTP=PASS\n";
		} else {
			echo $related ? "WD_POST_NATIVE_RELATION_UNDO_HTTP=PASS\n" : "WD_POST_NATIVE_SAVE_UNDO_HTTP=PASS\n";
		}
	}

	/** Ordinary existing-argument edit through a real non-VisualEditor PageForms form. */
	public function pageFormsSaveViews( string $title, string $editor, string $password,
		array $config, callable $inspectSaved, callable $repair, array $parents, bool $immediate = false ): void {
		// Load the exact production PageForms fork only for this fixture.
		$this->setFlag( 'editorial-links', true );
		$cookies = [];
		$token = $this->editorialRequest( '/api.php?action=query&meta=tokens&type=login&format=json', $cookies );
		$loginToken = json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['logintoken'];
		$login = $this->editorialRequest( '/api.php', $cookies, [
			'action' => 'login', 'format' => 'json', 'lgname' => $editor, 'lgpassword' => $password, 'lgtoken' => $loginToken,
		] );
		same( 'Success', json_decode( $login['body'], true, 512, JSON_THROW_ON_ERROR )['login']['result'],
			'Actual PageForms editor authenticated' );
		$meta = $this->editorialRequest( '/api.php?action=query&meta=siteinfo%7Ctokens&siprop=namespaces%7Cspecialpagealiases&format=json&formatversion=2', $cookies );
		$data = json_decode( $meta['body'], true, 512, JSON_THROW_ON_ERROR )['query'];
		$formNamespace = $data['namespaces'][106]['name'] ?? '';
		check( $formNamespace !== '', 'Real PageForms namespace' );
		$specialNamespace = $data['namespaces'][-1]['name'] ?? '';
		$formAliases = array_values( array_filter( $data['specialpagealiases'] ?? [],
			static fn ( array $entry ): bool => ( $entry['realname'] ?? null ) === 'FormEdit' ) );
		$localAlias = $formAliases[0]['aliases'][0] ?? '';
		check( $specialNamespace !== '' && count( $formAliases ) === 1 && $localAlias !== '',
			'Real localized PageForms special page' );
		$formSpecial = $specialNamespace . ':' . $localAlias;
		$formName = 'WD ordinary graph edit fixture';
		$template = $config['argumentTemplate'];
		$source = '{{{for template|' . $template . "}}}\n{{{field|summary|input type=textarea}}}\n" .
			"{{{end template}}}\n{{{standard input|save}}}";
		$created = $this->editorialRequest( '/api.php', $cookies, [
			'action' => 'edit', 'format' => 'json', 'title' => $formNamespace . ':' . $formName,
			'text' => $source, 'createonly' => 1, 'assert' => 'user', 'token' => $data['tokens']['csrftoken'],
		] );
		same( 'Success', json_decode( $created['body'], true, 512, JSON_THROW_ON_ERROR )['edit']['result'],
			'Actual ordinary PageForms form is saved' );
		if ( $immediate ) {
			// Prepare the fixture form itself, before either argument save.
			$repair();
		}
		foreach ( [ 'minerva', 'vector-2022' ] as $skin ) {
			$summary = 'WD ordinary PageForms save ' . $skin;
			// The Minerva edit button uses a Special:FormEdit subpage;
			// also cover the explicit form/target parameter route.
			$parameters = $skin === 'minerva' ?
				[ 'title' => $formSpecial . '/' . $formName . '/' . $title ] :
				[ 'title' => $formSpecial, 'form' => $formName, 'target' => $title ];
			$path = '/index.php?' . http_build_query( $parameters + [ 'useskin' => $skin ] );
			$form = $this->editorialRequest( $path, $cookies );
			same( 200, $form['status'], 'Ordinary localized PageForms form opens on the existing argument: ' .
				$skin . '; redirect=' . $form['location'] );
			[ , $fields ] = self::editorialForm( $form['body'], 'pfForm' );
			check( isset( $fields[$template]['summary'] ), 'Actual ordinary summary textarea exists' );
			$fields[$template]['summary'] = $summary;
			$fields['wpSave'] = '1';
			$hint = $this->moveHintStamp();
			$saved = $this->editorialRequest( $path, $cookies, $fields );
			check( in_array( $saved['status'], [ 302, 303 ], true ), 'Real ordinary PageForms save redirects' );
			parse_str( (string)parse_url( $saved['location'], PHP_URL_QUERY ), $query );
			same( $title, str_replace( '_', ' ', $query['title'] ?? '' ), 'Real form redirect targets the saved argument' );
			$inspectSaved( $summary );
			check( $hint !== $this->moveHintStamp(), 'Ordinary form save signals the observer after commit' );
			$viewPath = $saved['location'] . ( isset( $query['useskin'] ) ? '' : '&useskin=' . urlencode( $skin ) );
			// Even when other inputs still require the worker, the saved
			// body is not gated by graph publication.
			if ( !$immediate ) {
				$pending = $this->editorialRequest( $viewPath, $cookies );
				same( 200, $pending['status'], 'Saved form body available before repair' );
				$this->content( $pending, [ $summary, ...$parents ], [
					'wk-graph-post-move-wait', 'http-equiv="refresh"', 'wk-graph-navigation-unavailable',
				] );
				$repair();
			}
			$ready = $this->editorialRequest( $viewPath, $cookies );
			same( 200, $ready['status'], 'Ordinary form first complete article is available' );
			$this->content( $ready, $parents,
				[ 'wk-graph-post-move-wait', 'wk-graph-navigation-unavailable', 'data-wk-graph-navigation="unavailable"', 'http-equiv="refresh"' ] );
			$dom = new DOMDocument();
			check( @$dom->loadHTML( '<?xml encoding="UTF-8">' . $ready['body'], LIBXML_NONET ), 'Parse current form-save article' );
			$xpath = new DOMXPath( $dom );
			foreach ( $parents as $parent ) {
				check( $xpath->query( '//div[contains(@class,"bandeau-en-tete")]//a[@title="' . $parent . '"]' )->length > 0,
					'Actual parent navigation after ordinary form save: ' . $parent );
			}
		}
		$this->setFlag( 'editorial-links', false );
		echo $immediate ? "WD_GRAPH_IMMEDIATE_PAGEFORMS_SAVE=PASS\n" : "WD_POST_PAGEFORMS_SAVE_HTTP=PASS\n";
	}

	/** Real authenticated session and actual PageForms schema on the disposable wiki. */
	public function prepareArgumentLinkEditor( string $editor, string $password, array $config ): array {
		$this->setFlag( 'editorial-links', true );
		$cookies = [];
		$token = $this->editorialRequest( '/api.php?action=query&meta=tokens&type=login&format=json', $cookies );
		$loginToken = json_decode( $token['body'], true, 512, JSON_THROW_ON_ERROR )['query']['tokens']['logintoken'];
		$login = $this->editorialRequest( '/api.php', $cookies, [
			'action' => 'login', 'format' => 'json', 'lgname' => $editor, 'lgpassword' => $password, 'lgtoken' => $loginToken,
		] );
		same( 'Success', json_decode( $login['body'], true, 512, JSON_THROW_ON_ERROR )['login']['result'],
			'Actual disposable link editor authenticated' );
		$meta = $this->editorialRequest( '/api.php?action=query&meta=siteinfo%7Ctokens&siprop=namespaces&format=json&formatversion=2', $cookies );
		$data = json_decode( $meta['body'], true, 512, JSON_THROW_ON_ERROR )['query'];
		$formNamespace = $data['namespaces'][106]['name'] ?? '';
		check( $formNamespace !== '', 'Production PageForms fork exposes the localized form namespace' );
		$form = \MediaWiki\Extension\DebatePHP\MessageCatalog::siteNames( $this->language )['wk-reading-form-name'];
		$summary = $this->language === 'fr' ? 'résumé' : 'summary';
		$source = '{{{for template|' . $config['argumentTemplate'] . "}}}\n{{{field|" .
			$config['initializationParam'] . "|hidden}}}\n{{{field|" . $summary . "|input type=textarea}}}\n" .
			"{{{end template}}}\n{{{standard input|save}}}";
		$save = $this->editorialRequest( '/api.php', $cookies, [
			'action' => 'edit', 'format' => 'json', 'title' => $formNamespace . ':' . $form,
			'text' => $source, 'createonly' => 1, 'assert' => 'user', 'token' => $data['tokens']['csrftoken'],
		] );
		same( 'Success', json_decode( $save['body'], true, 512, JSON_THROW_ON_ERROR )['edit']['result'],
			'Actual disposable PageForms creation form is saved' );
		return $cookies;
	}

	/**
	 * Exercise the same native AddArgument and PageForms POSTs as the editor.
	 * The independent lab process can repair only after both source revisions
	 * are committed and the existing response readiness observation starts.
	 */
	public function argumentLinkWithWorker( array &$cookies, string $parent, int $parentId, string $role,
		string $child, ?string $selection, array $config, callable $repair, array $ancestors,
		array $descendantParents = [], string $postSkin = 'vector-2022', string $observerMode = 'active',
		?string $previousRole = null, bool $checkAnonymous = false ): void {
		$roleIndex = array_search( $role, array_keys( $config['types'] ), true );
		check( $roleIndex !== false, 'Exact bilingual link role' );
		$kind = $roleIndex % 2 === 0 ? 'is-pro' : 'is-against';
		$assertRole = static function ( string $html, string $kind, bool $expected, string $stage ) use ( $parent ): void {
			$dom = new DOMDocument();
			check( @$dom->loadHTML( '<?xml encoding="UTF-8">' . $html, LIBXML_NONET ), 'Parse actual role banner' );
			$xpath = new DOMXPath( $dom );
			$links = $xpath->query( '//div[contains(@class,"bandeau-en-tete") and contains(@class,"wk-icon-argument")' .
				' and contains(@class,"' . $kind . '")]//a[@title="' . $parent . '"]' );
			same( $expected, $links->length > 0, 'Actual direct parent role ' . $kind . ': ' . $stage );
		};
		$previousKind = null;
		if ( $previousRole !== null ) {
			$previousIndex = array_search( $previousRole, array_keys( $config['types'] ), true );
			check( $selection !== null && $previousIndex !== false && ( $previousIndex ^ 1 ) === $roleIndex,
				'Existing opposite role fixture' );
			$previousKind = $previousIndex % 2 === 0 ? 'is-pro' : 'is-against';
			foreach ( [ 'vector-2022', 'minerva' ] as $skin ) {
				// Warm the genuine anonymous rendering before the editorial
				// operation, then prove a current contributor sees only the
				// original role. No fabricated parser output or SMW store.
				$warm = $this->request( $child, $skin, [], [ 'useskin' => $skin ] );
				$assertRole( $warm['body'], $previousKind, true, 'anonymous before reuse' );
				$assertRole( $warm['body'], $kind, false, 'anonymous before reuse' );
				$view = $this->editorialRequest( '/index.php?' . http_build_query( [
					'title' => $child, 'useskin' => $skin,
				] ), $cookies );
				same( 200, $view['status'], 'Current editor view before reuse' );
				$assertRole( $view['body'], $previousKind, true, 'registered before reuse' );
				$assertRole( $view['body'], $kind, false, 'registered before reuse' );
			}
		}
		$entry = '/index.php?' . http_build_query( [
			'title' => $this->language === 'fr' ? 'Spécial:AjouterArgument' : 'Special:AddArgument',
			'parent' => $parentId, 'relation' => $role,
			'q' => $child, 'useskin' => $postSkin,
		] );
		if ( $selection === null ) {
			// The duplicate search and FormEdit handoff are real. Use the
			// reviewed marker as the normal contributor's Continue button does.
			$handoff = $this->editorialRequest( $entry . '&intent=create&reviewed=' . urlencode( $child ), $cookies );
			check( in_array( $handoff['status'], [ 302, 303 ], true ), 'Native AddArgument hands off to PageForms' );
			$path = $handoff['location'] . '&useskin=' . urlencode( $postSkin );
			$form = $this->editorialRequest( $path, $cookies );
			same( 200, $form['status'], 'Actual PageForms creation form' );
			[ , $fields ] = self::editorialForm( $form['body'], 'pfForm' );
			same( $role . '@' . $parentId, $fields['Argument'][$config['initializationParam']] ?? null,
				'Actual hidden initialization binds the exact parent and role' );
			$fields['Argument'][$this->language === 'fr' ? 'résumé' : 'summary'] = 'WD authenticated link fixture';
			$fields['wpSave'] = '1';
			$destination = $child;
		} else {
			$form = $this->editorialRequest( $entry, $cookies );
			same( 200, $form['status'], 'Actual existing argument selection form' );
			$dom = new DOMDocument();
			check( @$dom->loadHTML( '<?xml encoding="UTF-8">' . $form['body'], LIBXML_NONET ), 'Parse candidate form' );
			$xpath = new DOMXPath( $dom );
			same( 1, $xpath->query( '//button[@form="wk-addargument-attach" and @value="' . $selection . '"]' )->length,
				'Actual candidate has the exact existing child revision' );
			[ $path, $fields ] = self::editorialForm( $form['body'], 'wk-addargument-attach' );
			$fields['child'] = $selection;
			$destination = $parent;
			$bad = $fields;
			$bad['wpEditToken'] = 'invalid';
			$denied = $this->editorialRequest( $path, $cookies, $bad );
			same( 200, $denied['status'], 'Invalid attachment CSRF token is refused' );
			check( str_contains( $denied['body'], 'wk-addargument__notice--error' ), 'Bad-token notice is displayed' );
		}

		$wiki = \MediaWiki\WikiMap\WikiMap::getCurrentWikiId();
		$lockPath = dirname( $this->state ) . '/' . hash( 'sha256', $wiki ) . '/locks/graph-wakeup-active.lock';
		$guard = fopen( $lockPath, 'c+b' );
		check( is_resource( $guard ), 'Disposable link observer lock opens' );
		chmod( $lockPath, 0600 );
		$process = null;
		$log = $this->state . '/move-readiness.log';
		try {
			check( in_array( $observerMode, [ 'active', 'absent', 'stalled' ], true ), 'Known disposable observer mode' );
			check( flock( $guard, LOCK_EX | LOCK_NB ), 'Disposable link observer lock is uncontended' );
			if ( $observerMode === 'absent' ) {
				flock( $guard, LOCK_UN );
			}
			if ( is_file( $log ) ) { unlink( $log ); }
			if ( $observerMode !== 'active' ) {
				// No worker is allowed to repair until after this real successful
				// POST and the first view. A stalled observer keeps its liveness
				// lock but does no maintenance, exercising nonblocking writes.
				$saved = $this->editorialRequest( $path, $cookies, $fields );
				check( in_array( $saved['status'], [ 302, 303 ], true ), 'Successful link survives unavailable observer' );
				parse_str( (string)parse_url( $saved['location'], PHP_URL_QUERY ), $query );
				same( $destination, str_replace( '_', ' ', $query['title'] ?? '' ), 'Fallback preserves the real redirect' );
				$trace = is_file( $log ) ? file_get_contents( $log ) : '';
				check( !str_contains( $trace, 'Move readiness wait started' ),
					'Absent or stalled observer never delays the committed response' );
				if ( $selection === null ) {
					$closed = $this->editorialRequest( $saved['location'] . '&useskin=' . urlencode( $postSkin ), $cookies );
					$this->pendingEditorView( $closed );
					check( str_contains( $closed['cache_control'], 'no-store' ),
						'Pending creation continuation is private' );
				} else {
					$view = $this->editorialRequest( $saved['location'] . '&useskin=' . urlencode( $postSkin ), $cookies );
					same( 200, $view['status'], 'Edited parent available before link repair' );
					$this->content( $view, [ $child ], [ 'wk-graph-post-move-wait', 'http-equiv="refresh"' ] );
					foreach ( [ 'vector-2022', 'minerva' ] as $skin ) {
						$view = $this->editorialRequest( '/index.php?' . http_build_query( [
							'title' => $child, 'useskin' => $skin,
						] ), $cookies );
						same( 200, $view['status'], 'Existing argument immediately available before link repair / ' . $skin );
						$this->content( $view, [ $child, 'skin-' . $skin ], [
							'wk-graph-post-move-wait', 'http-equiv="refresh"', 'wk-graph-navigation-unavailable',
							'data-wk-graph-navigation="unavailable"',
						] );
						if ( $previousKind !== null ) {
							$assertRole( $view['body'], $previousKind, true, 'registered before repair / ' . $skin );
							$assertRole( $view['body'], $kind, false, 'unpublished role before repair / ' . $skin );
						}
					}
				}
				$repair();
			} else {
				$parsed = parse_url( $path );
				same( '/index.php', $parsed['path'], 'Link POST uses actual disposable special page' );
				$client = <<<'PHP'
$body = file_get_contents( $argv[1], false, stream_context_create( [
	'http' => [ 'method' => 'POST', 'timeout' => 20, 'ignore_errors' => true, 'follow_location' => 0,
		'header' => [ 'Cookie: ' . $argv[2], 'Content-Type: application/x-www-form-urlencoded' ],
		'content' => $argv[3] ],
] ) );
$status = (int)( explode( ' ', $http_response_header[0] ?? 'HTTP/1.1 0' )[1] ?? 0 );
if ( $body === false || !in_array( $status, [ 302, 303 ], true ) ) {
	fwrite( STDERR, 'Disposable link HTTP status: ' . $status . "\n" );
	exit( 1 );
}
foreach ( $http_response_header as $line ) {
	if ( stripos( $line, 'Location: ' ) === 0 ) {
		parse_str( (string)parse_url( substr( $line, 10 ), PHP_URL_QUERY ), $query );
		exit( str_replace( '_', ' ', $query['title'] ?? '' ) === $argv[4] ? 0 : 1 );
	}
}
exit( 1 );
PHP;
				$process = proc_open( [ PHP_BINARY, '-r', $client,
					$this->origin . '/index.php?' . ( $parsed['query'] ?? '' ),
					self::cookieHeader( $cookies ), http_build_query( $fields ), $destination ],
					[ STDIN, STDOUT, STDERR ], $pipes );
				check( is_resource( $process ), 'Independent real argument-link POST launched' );
				$exit = proc_close( $process );
				$process = null;
				same( 0, $exit, 'Real argument link redirects before independent graph repair' );
				check( !is_file( $log ) || !str_contains( file_get_contents( $log ), 'Move readiness wait started' ),
					'Active observer does not delay source link response' );
				$repair();
			}
			// A contributor must see current navigation on the first article
			// visit, not an anonymous file that is allowed to be older.
			$first = $this->editorialRequest( '/index.php?' . http_build_query( [
				'title' => $destination, 'useskin' => $postSkin,
			] ), $cookies );
			same( 200, $first['status'], 'First redirected editor article' );
			$this->content( $first, [ $child ], [ 'wk-graph-navigation-unavailable' ] );
			if ( $selection === null ) {
				$assertRole( $first['body'], $kind, true, 'actual creation redirect' );
			}
			foreach ( [ 'vector-2022', 'minerva' ] as $skin ) {
				$views = [ $child => [ $parent, ...$ancestors ] ] + $descendantParents;
				foreach ( $views as $name => $parents ) {
					$view = $this->editorialRequest( '/index.php?' . http_build_query( [
						'title' => $name, 'useskin' => $skin,
					] ), $cookies );
					same( 200, $view['status'], 'Registered current view: ' . $name );
					$this->content( $view, [ 'skin-' . $skin ], [ 'wk-graph-navigation-unavailable' ] );
					if ( $name === $child ) {
						$assertRole( $view['body'], $kind, true, 'registered after link / ' . $skin );
						if ( $previousKind !== null ) {
							$assertRole( $view['body'], $previousKind, true, 'registered preserved role / ' . $skin );
						}
						if ( $checkAnonymous ) {
							$anonymous = $this->request( $child, $skin, [], [ 'useskin' => $skin ] );
							$this->content( $anonymous, [ $parent ], [ 'wk-graph-navigation-unavailable' ] );
							$assertRole( $anonymous['body'], $kind, true, 'anonymous after link / ' . $skin );
							if ( $previousKind !== null ) {
								$assertRole( $anonymous['body'], $previousKind, true, 'anonymous preserved role / ' . $skin );
							}
						}
					}
					$dom = new DOMDocument();
					check( @$dom->loadHTML( '<?xml encoding="UTF-8">' . $view['body'], LIBXML_NONET ), 'Parse registered parent banners' );
					$xpath = new DOMXPath( $dom );
					foreach ( array_unique( $parents ) as $expected ) {
						check( $xpath->query( '//div[contains(@class,"bandeau-en-tete")]//a[@title="' . $expected . '"]' )->length > 0,
							'Current parent banner includes ' . $expected . ' on ' . $name . ' / ' . $skin );
					}
				}
				$view = $this->editorialRequest( '/index.php?' . http_build_query( [
					'title' => $parent, 'useskin' => $skin,
				] ), $cookies );
				same( 200, $view['status'], 'Registered parent view: ' . $parent );
				$this->content( $view, [ $child ], [ 'wk-graph-navigation-unavailable' ] );
			}
			echo ( $observerMode === 'active' ? 'WD_ARGUMENT_LINK_HTTP ' : 'WD_ARGUMENT_LINK_FALLBACK ' ) . json_encode( [
				'language' => $this->language, 'mode' => $selection === null ? 'creation' : 'reuse',
				'role' => $role, 'post_skin' => $postSkin, 'registered_views' => 2 * ( 2 + count( $descendantParents ) ),
				'retention' => is_file( $this->state . '/editorial-links-retention' ), 'observer' => $observerMode,
				'previous_role' => $previousRole, 'anonymous_current_views' => $checkAnonymous,
			], JSON_THROW_ON_ERROR ) . "\n";
		} finally {
			if ( is_resource( $process ) ) {
				proc_terminate( $process );
				proc_close( $process );
			}
			fclose( $guard );
		}
	}

	private function stopServer(): void {
		foreach ( $this->matchedProcesses as $process ) {
			proc_terminate( $process );
			proc_close( $process );
		}
		$this->matchedProcesses = $this->matchedOrigins = [];
		if (is_resource($this->process)) {
			proc_terminate($this->process);
			proc_close($this->process);
			$this->process = null;
		}
	}

	public function close(): void {
		$this->stopServer();
		echo json_encode( [ 'reviewed_html_http' => $this->measurements ], JSON_THROW_ON_ERROR ) . "\n";
		if ( $this->readingMeasurements !== [] ) {
			echo 'WD_REVIEWED_READING_API ' . json_encode( [
				'language' => $this->language, 'php' => PHP_VERSION,
				'samples' => $this->readingMeasurements,
			], JSON_THROW_ON_ERROR ) . "\n";
		}
		foreach ( [ 'server.log', 'matched-fpm.log', 'matched-nginx.log', 'reading-debug.log', 'exception-debug.log', 'proof-debug.log', 'move-readiness.log', 'move-fixture.log' ] as $name ) {
			$log = $this->state . '/' . $name;
			if ( is_file( $log ) ) {
				$lines = file( $log, FILE_IGNORE_NEW_LINES );
				fwrite( STDERR, $name . ":\n" . implode( "\n", array_slice( $lines, -40 ) ) . "\n" );
			}
		}
	}
}
