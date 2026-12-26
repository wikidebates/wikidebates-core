<?php

/** Reuse the Farm's private FPM pool pattern for matched HTTP only. */
function wdGraphStartMatchedFpm( string $state, string $origin, bool $parallel ): array {
	check( getenv( 'CI' ) === 'true' && getenv( 'GITHUB_ACTIONS' ) === 'true' &&
		getenv( 'WD_TEST_DISPOSABLE_MARIADB' ) === '1' &&
		getenv( 'WD_TEST_HISTORICAL_SMW_HTTP' ) === '1' &&
		getenv( 'WD_GRAPH_MATCHED_FPM' ) === '1' && function_exists( 'posix_geteuid' ) &&
		posix_geteuid() !== 0 && preg_match( '~^/tmp/wikidebates-[a-f0-9]{16}/graph-http$~D', $state ) &&
		preg_match( '~^http://(127\.0\.0\.1:[0-9]{1,5})$~D', $origin, $address ) &&
		is_executable( '/usr/sbin/php-fpm8.4' ) && is_executable( '/usr/sbin/nginx' ),
		'Private, non-root FPM comparison on CI only' );
	$router = __DIR__ . '/argumentGraphHttpRouter.php';
	check( preg_match( '~^/[a-zA-Z0-9_./-]+$~D', $router ) === 1,
		'Fixed checked-out test router' );
	// Never pass the runner's arbitrary environment or credentials to FPM.
	$env = [
		'CI' => 'true', 'GITHUB_ACTIONS' => 'true', 'WD_TEST_DISPOSABLE_MARIADB' => '1',
		'WD_TEST_HISTORICAL_SMW_HTTP' => '1', 'WD_GRAPH_MATCHED_FPM' => '1',
		'WD_GRAPH_HTTP_STATE' => $state,
	];
	if ( $parallel ) { $env['WD_GRAPH_MATCHED_HTTP_PARALLEL'] = '1'; }
	foreach ( [ 'GITHUB_WORKSPACE', 'WD_PARENT_NAV_REDIS_SOCKET', 'WD_TEST_SCOPED_HTTP',
		'WD_TEST_GRAPH_IDENTITY_USER', 'WD_TEST_GRAPH_IDENTITY_REVIEW' ] as $key ) {
		$value = getenv( $key );
		if ( $value !== false ) {
			check( preg_match( '~^[a-zA-Z0-9_./: -]+$~D', $value ) === 1, 'Literal fixture environment: ' . $key );
			$env[$key] = $value;
		}
	}
	$socket = $state . '/matched-fpm.sock';
	check( !file_exists( $socket ) && !is_link( $socket ), 'Unused private FastCGI socket' );
	$pool = "[global]\nerror_log=$state/matched-fpm.log\npid=$state/matched-fpm.pid\ndaemonize=no\n" .
		"[matched]\nlisten=$socket\nlisten.mode=0600\npm=static\npm.max_children=" . ( $parallel ? 4 : 1 ) .
		"\nclear_env=yes\ncatch_workers_output=yes\n";
	foreach ( $env as $key => $value ) {
		$pool .= "env[$key]=\"$value\"\n";
	}
	$pool .= "php_admin_flag[opcache.enable]=on\nphp_admin_value[opcache.file_update_protection]=0\n" .
		"php_admin_flag[display_errors]=off\nphp_admin_value[output_buffering]=0\n" .
		"php_admin_flag[zlib.output_compression]=off\n";
	check( file_put_contents( $state . '/matched-fpm.conf', $pool ) === strlen( $pool ),
		'Private pool configuration' );

	// Fixed router for only the two matched endpoints, no static files or
	// production site config. The real HTTP frontend and pool own scheduling.
	$nginx = "master_process off;\nworker_processes 1;\npid $state/matched-nginx.pid;\n" .
		"error_log $state/matched-nginx.log warn;\nevents { worker_connections 128; }\n" .
		"http {\naccess_log off;\nclient_body_temp_path $state/nginx-client;\n" .
		"proxy_temp_path $state/nginx-proxy;\nfastcgi_temp_path $state/nginx-fastcgi;\n" .
		"uwsgi_temp_path $state/nginx-uwsgi;\nscgi_temp_path $state/nginx-scgi;\n" .
		"server { listen " . $address[1] . "; server_name localhost;\n" .
		"location ~ ^/(ready|index\\.php)$ {\n" .
		"fastcgi_pass unix:$socket;\nfastcgi_buffering off;\n" .
		"fastcgi_param SCRIPT_FILENAME \"$router\";\n" .
		"fastcgi_param DOCUMENT_ROOT $state/docroot;\n";
	foreach ( [
		'QUERY_STRING' => '$query_string', 'REQUEST_METHOD' => '$request_method',
		'CONTENT_TYPE' => '$content_type', 'CONTENT_LENGTH' => '$content_length',
		'SCRIPT_NAME' => '$fastcgi_script_name', 'REQUEST_URI' => '$request_uri',
		'DOCUMENT_URI' => '$document_uri', 'SERVER_PROTOCOL' => '$server_protocol',
		'REQUEST_SCHEME' => '$scheme', 'REMOTE_ADDR' => '$remote_addr',
		'REMOTE_PORT' => '$remote_port', 'SERVER_ADDR' => '$server_addr',
		'SERVER_PORT' => '$server_port', 'SERVER_NAME' => '$server_name',
		'GATEWAY_INTERFACE' => 'CGI/1.1', 'REDIRECT_STATUS' => '200',
	] as $key => $value ) {
		$nginx .= "fastcgi_param $key $value;\n";
	}
	$nginx .= "}\nlocation / { return 404; }\n}\n}\n";
	check( file_put_contents( $state . '/matched-nginx.conf', $nginx ) === strlen( $nginx ),
		'Private HTTP frontend configuration' );
	$processes = [];
	$start = static function ( array $command ) use ( $state ) {
		$p = proc_open( $command, [ [ 'file', '/dev/null', 'r' ],
			[ 'file', $state . '/server.log', 'a' ], [ 'file', $state . '/server.log', 'a' ] ],
			$pipes, null, [ 'PATH' => '/usr/sbin:/usr/bin:/bin' ] );
		check( is_resource( $p ), 'Private process started' );
		return $p;
	};
	try {
		$processes[] = $start( [ '/usr/sbin/php-fpm8.4', '-F', '-y', $state . '/matched-fpm.conf',
			'-d', 'opcache.enable=1', '-d', 'opcache.file_update_protection=0' ] );
		for ( $i = 0; $i < 100; $i++ ) {
			if ( !proc_get_status( $processes[0] )['running'] ) { break; }
			clearstatcache( true, $socket );
			if ( file_exists( $socket ) && filetype( $socket ) === 'socket' ) { break; }
			usleep( 50000 );
		}
		check( file_exists( $socket ) && filetype( $socket ) === 'socket', 'Private FastCGI ready' );
		$processes[] = $start( [ '/usr/sbin/nginx', '-p', $state . '/', '-c',
			$state . '/matched-nginx.conf', '-g', 'daemon off;' ] );
		for ( $i = 0; $i < 100; $i++ ) {
			if ( !proc_get_status( $processes[1] )['running'] ) { break; }
			$ready = @file_get_contents( $origin . '/ready', false, stream_context_create( [
				'http' => [ 'timeout' => 0.3, 'follow_location' => 0, 'ignore_errors' => true ],
			] ) );
			if ( $ready === 'WD_GRAPH_FPM_OPCACHE_READY' ) { return array_reverse( $processes ); }
			usleep( 50000 );
		}
		throw new RuntimeException( 'Matched HTTP FPM/OPcache did not start' );
	} catch ( \Throwable $e ) {
		foreach ( array_reverse( $processes ) as $p ) {
			proc_terminate( $p );
			proc_close( $p );
		}
		foreach ( [ 'matched-fpm.log', 'matched-nginx.log' ] as $log ) {
			if ( is_file( $state . '/' . $log ) ) {
				fwrite( STDERR, implode( "", array_slice( file( $state . '/' . $log ), -20 ) ) );
			}
		}
		throw $e;
	}
}
