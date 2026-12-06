<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Config\Config;
use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphChangeJournal as Journal;
use Wikimedia\Rdbms\DatabaseFactory;
use Wikimedia\Rdbms\IDatabase;

/**
 * Detached observations only. Never a source of production graph authority.
 * The hosting entry point owns a separate, nonpersistent SQL session and
 * can create only uniquely prefixed temporary tables. The ordinary-table
 * measurement entry point is used exclusively by disposable test harnesses.
 */
final class GraphSnapshotBenchmark {
	private static function check( bool $condition, string $message ): void {
		if ( !$condition ) {
			throw new \RuntimeException( $message );
		}
	}

	private static function same( mixed $expected, mixed $observed, string $message ): void {
		self::check( $expected === $observed, $message );
	}

	private static function bounds( int $limit, int $pauseMs ): void {
		if ( $limit < 1 || $limit > 2000 || $pauseMs < 0 || $pauseMs > 250 ) {
			throw new \InvalidArgumentException( 'Invalid benchmark bounds' );
		}
	}

	/** Count permanent tables by their exact generated names, not a LIKE pattern. */
	private static function permanentTables( IDatabase $db, string $prefix ): int {
		$names = [];
		foreach ( [ GraphStore::PAGES, GraphStore::EDGES, Journal::TABLE ] as $table ) {
			$raw = $db->tableName( $table, 'raw' );
			self::same( $prefix . $table, $raw, 'Unexpected benchmark table mapping' );
			$names[] = $db->addQuotes( $raw );
		}
		$in = implode( ',', $names );
		$row = $db->query( "SELECT COUNT(*) AS n FROM information_schema.TABLES
			WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN ($in)", __METHOD__ )->fetchObject();
		self::check( $row !== false, 'Permanent table metadata unavailable' );
		return (int)$row->n;
	}

	/**
	 * Use only a reviewed simple single-server configuration. Do not copy
	 * arbitrary load-balancer aliases, persistence, TLS overrides or DB
	 * service state. Never return credentials, server or database names.
	 */
	private static function sessionParameters( Config $config, string $prefix ): array {
		$lb = $config->get( 'LBFactoryConf' );
		$host = $config->get( 'DBserver' );
		$name = $config->get( 'DBname' );
		if ( $config->get( 'DBtype' ) !== 'mysql' || $config->get( 'DBservers' ) ||
			!is_array( $lb ) || array_diff( array_keys( $lb ), [ 'class' ] ) ||
			ltrim( $lb['class'] ?? '', '\\' ) !== 'Wikimedia\\Rdbms\\LBFactorySimple' ||
			$config->get( 'DBmwschema' ) !== null ||
			!is_string( $host ) || $host === '' || str_starts_with( $host, 'p:' ) ||
			!is_string( $name ) || $name === '' ) {
			throw new \InvalidArgumentException( 'Unsupported standalone MariaDB configuration' );
		}
		return [
			'host' => $host, 'user' => $config->get( 'DBuser' ), 'password' => $config->get( 'DBpassword' ),
			'dbname' => $name, 'tablePrefix' => $prefix, 'ssl' => (bool)$config->get( 'DBssl' ),
			'flags' => IDatabase::DBO_DEFAULT | ( $config->get( 'DBcompress' ) ? IDatabase::DBO_COMPRESS : 0 ),
			'sqlMode' => $config->get( 'SQLMode' ), 'connectTimeout' => 5, 'receiveTimeout' => 15,
			'errorLogger' => static function ( \Throwable $e ): void {},
		];
	}

	/**
	 * CLI-only hosting experiment; no use of the shared primary connection.
	 * Require disabled binary logging, as on the reviewed hosting server.
	 * A fresh unpredictable prefix prevents ordinary table-name shadowing
	 * and makes even a lost/reopened session fail rather than hit graph data.
	 * Any failure closes the connection; there is no permanent DDL fallback.
	 */
	public static function temporary( Config $config, array $paths, int $limit, string $language,
		int $pauseMs = 25 ): array {
		self::bounds( $limit, $pauseMs );
		self::check( PHP_SAPI === 'cli' && in_array( $language, [ 'fr', 'en' ], true ), 'Expected dedicated CLI wiki language' );
		$prefix = 'wdgb_' . bin2hex( random_bytes( 12 ) ) . '_';
		$parameters = self::sessionParameters( $config, $prefix );
		$factory = new DatabaseFactory( [ 'cliMode' => true ] );
		$db = $factory->create( 'mysql', $parameters );
		self::check( $db !== null, 'MariaDB adapter unavailable' );
		$started = hrtime( true );
		try {
			$server = $db->query( 'SELECT VERSION() AS version, @@GLOBAL.log_bin AS binlog,
				DATABASE() AS selected_database, CONNECTION_ID() AS session_id', __METHOD__ )->fetchObject();
			self::check( $server !== false && str_contains( strtolower( $server->version ), 'mariadb' ) &&
				(int)$server->binlog === 0 && $server->selected_database === $parameters['dbname'],
				'Expected selected MariaDB database with binary logging disabled' );
			$session = (int)$server->session_id;
			self::same( 0, self::permanentTables( $db, $prefix ), 'Generated benchmark names already exist' );
			$db->query( 'SET SESSION max_statement_time=5, SESSION lock_wait_timeout=5,
				SESSION innodb_lock_wait_timeout=5', __METHOD__ );
			foreach ( [ 'page', 'edge', 'change' ] as $suffix ) {
				$name = 'wk_argument_graph_' . $suffix;
				$raw = $db->tableName( $name, 'raw' );
				self::same( $prefix . $name, $raw, 'Expected only session-local graph identifiers' );
				$ddl = file_get_contents( dirname( __DIR__, 2 ) . "/sql/mysql/argument-graph-$suffix.sql" );
				$anchor = "CREATE TABLE /*_*/$name (";
				self::check( is_string( $ddl ) && str_starts_with( $ddl, $anchor ), 'Unexpected graph DDL' );
				$sql = 'CREATE TEMPORARY TABLE ' . $db->tableName( $name ) . ' (' . substr( $ddl, strlen( $anchor ) );
				$sql = str_replace( [ '/*i*/', '/*$wgDBTableOptions*/' ], [ '', 'ENGINE=InnoDB' ], $sql );
				$db->query( $sql, __METHOD__ );
			}
			$db->begin( __METHOD__ );
			$result = self::measurePrepared( $db, $paths, $limit, static fn () => $db->commit( __METHOD__ ),
				$started, true, $language, $pauseMs );
			$end = $db->query( 'SELECT CONNECTION_ID() AS session_id', __METHOD__ )->fetchObject();
			self::check( $end !== false && $session === (int)$end->session_id, 'Benchmark session changed' );
			$result['server_version'] = $server->version;
			$result['session_only'] = true;
		} finally {
			try {
				if ( $db->trxLevel() ) {
					$db->rollback( __METHOD__ );
				}
			} finally {
				$db->close( __METHOD__ );
			}
		}
		// Check from a fresh connection after the temporary tables are gone.
		$observer = $factory->create( 'mysql', $parameters );
		try {
			$permanent = self::permanentTables( $observer, $prefix );
			self::same( 0, $permanent, 'Unexpected permanent benchmark table' );
			$result['permanent_graph_tables'] = $permanent;
		} finally {
			$observer->close( __METHOD__ );
		}
		return $result;
	}

	/**
	 * Internal measurement body: the caller MUST create fresh isolated
	 * graph tables before calling. The only non-test caller is temporary().
	 * Do not pass an installed graph or the shared wiki primary handle.
	 */
	public static function measurePrepared( IDatabase $db, array $paths, int $limit, callable $commit,
		int $loadStart, bool $temporaryTables = false, ?string $expectedLanguage = null, int $pauseMs = 0 ): array {
		self::bounds( $limit, $pauseMs );
		$deadline = $loadStart + 900_000_000_000;
		$nodes = $arguments = $adjacency = $resolutions = $dependencyCounts = [];
		$edgeCount = $dangling = 0;
		$batches = [ GraphStore::PAGES => [], GraphStore::EDGES => [] ];
		$flush = static function ( string $table ) use ( &$batches, $db, $pauseMs, $deadline ): void {
			if ( $batches[$table] ) {
				self::check( hrtime( true ) < $deadline, 'Benchmark duration budget exhausted' );
				$db->insert( $table, $batches[$table], __METHOD__ );
				$batches[$table] = [];
				if ( $pauseMs ) {
					usleep( $pauseMs * 1000 );
				}
			}
		};
		$append = static function ( string $table, array $row ) use ( &$batches, $flush ): void {
			$batches[$table][] = $row;
			if ( count( $batches[$table] ) >= 100 ) {
				$flush( $table );
			}
		};
		// No intermediate PDO SQLite file. Every stream is checked by the
		// same reader used by the standalone loader, with the final series
		// boundary verified before any measurement checkpoint is installed.
		// A failed read aborts the disposable test or closes the temporary session.
		$report = GraphSnapshot::visitSeries( $paths, static function ( array $state, array $rows )
			use ( &$nodes, &$arguments, &$adjacency, &$resolutions, &$dependencyCounts, &$edgeCount, $append ): void {
			$id = $state['wagp_page'];
			self::check( !isset( $nodes[$id] ), 'Duplicate observation source' );
			$nodes[$id] = $state['wagp_kind'];
			if ( $nodes[$id] === RelationRows::ARGUMENT ) {
				$arguments[] = $id;
			}
			$dependencyCounts[] = count( json_decode( $state['wagp_dependencies'], true, 512, JSON_THROW_ON_ERROR ) );
			$append( GraphStore::PAGES, $state );
			foreach ( $rows as $row ) {
				$edgeCount++;
				$resolution = $row['wage_resolution'];
				$resolutions[$resolution] = ( $resolutions[$resolution] ?? 0 ) + 1;
				if ( $row['wage_child'] !== null ) {
					$adjacency[$id][$row['wage_child']] = true;
				}
				$append( GraphStore::EDGES, [ 'wage_parent' => $id ] + $row );
			}
		} );
		$flush( GraphStore::PAGES );
		$flush( GraphStore::EDGES );
		$commit();
		self::check( $expectedLanguage === null || $report['language'] === $expectedLanguage,
			'Observation language does not match the selected wiki' );
		// The target may be in a later shard. Count occurrences (not merely
		// distinct pairs) only after every state has been imported.
		foreach ( $db->newSelectQueryBuilder()->select( 'wage_child' )->from( GraphStore::EDGES )
			->where( 'wage_child IS NOT NULL' )->caller( __METHOD__ )->fetchResultSet() as $row ) {
			if ( ( $nodes[(int)$row->wage_child] ?? null ) !== RelationRows::ARGUMENT ) {
				$dangling++;
			}
		}
		$commit();
		self::same( $report['sources'], count( $nodes ), 'Every imported source retained' );
		self::same( $report['edges'], $edgeCount, 'Every imported occurrence retained' );
		self::same( $report['dependencies'], array_sum( $dependencyCounts ), 'Dependency observations retained' );
		self::same( $report['edges'], (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::EDGES )
			->caller( __METHOD__ )->fetchField(), 'All edges copied to measured adapter' );
		self::same( $report['sources'], (int)$db->newSelectQueryBuilder()->select( 'COUNT(*)' )->from( GraphStore::PAGES )
			->caller( __METHOD__ )->fetchField(), 'All states copied to measured adapter' );
		Journal::initialize( $db );
		$commit();
		// Artificial fence in disposable or session-local tables only.
		// NEVER a coverage claim; historical expiries stay unmodified.
		$contract = hash( 'sha256', 'offline benchmark only:' . $report['stream_sha256'] );
		$now = time();
		$epoch = Journal::epoch( $db );
		$commit();
		self::check( Journal::checkpoint( $db, $epoch, $contract, $now + 3600, $now ), 'Disposable measurement fence' );
		$commit();
		$loadMs = ( hrtime( true ) - $loadStart ) / 1e6;

		// Independent exhaustive traversal on the imported raw ID edge set,
		// including dangling IDs. It proves nothing about omitted wiki relations.
		// Use a stack, not the SQL CTE or the adaptive search implementation.
		$oracle = static function ( int $start ) use ( $adjacency ): array {
			$seen = [ $start => true ];
			$stack = [ $start ];
			while ( $stack ) {
				$id = array_pop( $stack );
				foreach ( $adjacency[$id] ?? [] as $child => $_ ) {
					if ( !isset( $seen[$child] ) ) {
						$seen[$child] = true;
						$stack[] = $child;
					}
				}
			}
			return $seen;
		};
		$stats = static function ( array $values ): array {
			sort( $values, SORT_NUMERIC );
			$n = count( $values );
			return $n === 0 ? [ 'n' => 0 ] : [
				'n' => $n, 'median' => round( ( $values[intdiv( $n - 1, 2 )] + $values[intdiv( $n, 2 )] ) / 2, 4 ),
				'p95' => round( $values[(int)ceil( $n * .95 ) - 1], 4 ), 'max' => round( $values[$n - 1], 4 ),
			];
		};
		$random = new \Random\Randomizer( new \Random\Engine\Mt19937( 308 ) );
		$withChildren = array_values( array_filter( $arguments, static fn ( int $id ): bool => isset( $adjacency[$id] ) ) );
		$rank = [];
		foreach ( array_slice( $random->shuffleArray( $withChildren ), 0, 256 ) as $id ) {
			$rank[$id] = count( $oracle( $id ) );
		}
		arsort( $rank, SORT_NUMERIC );
		$large = array_slice( array_keys( $rank ), 0, min( 64, (int)ceil( count( $rank ) / 4 ) ) );

		$summary = [
			'adapter' => $db->getType(), 'temporary_tables' => $temporaryTables,
			'snapshot' => $report, 'load_ms' => round( $loadMs, 3 ),
			'argument_nodes' => count( $arguments ), 'distinct_resolved_edges' => array_sum( array_map( 'count', $adjacency ) ),
			'resolutions' => $resolutions, 'dangling_or_wrong_kind_occurrences' => $dangling,
			'dependencies_per_state' => $stats( $dependencyCounts ), 'large_pool_descendants_including_self' => $stats( array_intersect_key( $rank, array_fill_keys( $large, true ) ) ),
			'seed' => 308, 'pairs_per_stratum_limit' => $limit, 'artificial_measurement_fence' => true,
			'pause_ms' => $pauseMs,
			'coverage_certified' => false, 'authoritative' => false, 'strata' => [],
		];
		foreach ( [
			'uniform' => [ $arguments, $limit, false ],
			'large-child' => [ $large, $limit, false ],
			'known-path' => [ $withChildren, min( 500, $limit ), true ],
		] as $label => [ $starts, $requested, $positiveOnly ] ) {
			$seenPairs = [];
			$expectedCounts = [ 'path' => 0, 'no_path' => 0 ];
			$fullSizes = [];
			$metrics = [];
			$methods = [
				'full-down' => static fn ( int $a, int $b ): array => GraphTraversal::walk( $db, $a, 'down', 100000, $contract, $now ),
				'full-up' => static fn ( int $a, int $b ): array => GraphTraversal::walk( $db, $b, 'up', 100000, $contract, $now ),
				'adaptive' => static fn ( int $a, int $b ): array => GraphTraversal::reachability( $db, $a, $b, $contract, $now, 250, 1500, $epoch ),
			];
			foreach ( $methods as $name => $method ) {
				$metrics[$name] = [ 'all_ms' => [], 'determinate_ms' => [], 'unavailable' => [], 'work' => [] ];
			}
			$target = min( $requested, count( $starts ) * max( 0, count( $arguments ) - 1 ) );
			for ( $attempt = 0; $starts && count( $seenPairs ) < $target && $attempt < max( 50, 20 * $target ); $attempt++ ) {
				self::check( hrtime( true ) < $deadline, 'Benchmark duration budget exhausted' );
				$a = $starts[$random->getInt( 0, count( $starts ) - 1 )];
				$closure = $oracle( $a );
				$ends = $arguments;
				if ( $positiveOnly ) {
					$ends = [];
					foreach ( $closure as $id => $_ ) {
						if ( $id !== $a && ( $nodes[$id] ?? null ) === RelationRows::ARGUMENT ) {
							$ends[] = $id;
						}
					}
				}
				if ( !$ends ) {
					continue;
				}
				$b = $ends[$random->getInt( 0, count( $ends ) - 1 )];
				$key = "$a:$b";
				if ( $a === $b || isset( $seenPairs[$key] ) ) {
					continue;
				}
				$expected = isset( $closure[$b] );
				$expectedCounts[$expected ? 'path' : 'no_path']++;
				$fullSizes[] = count( $closure );
				$names = array_keys( $methods );
				// Rotate method order across pairs instead of always warming the
				// same algorithm. Measure each pair once; distributions are paired,
				// mixed workload costs, not repeated latency of one hot endpoint.
				$rotation = count( $seenPairs ) % count( $names );
				$seenPairs[$key] = true;
				$names = array_merge( array_slice( $names, $rotation ), array_slice( $names, 0, $rotation ) );
				foreach ( $names as $name ) {
					$t = hrtime( true );
					$result = $methods[$name]( $a, $b );
					$ms = ( hrtime( true ) - $t ) / 1e6;
					$metrics[$name]['all_ms'][] = $ms;
					self::same( false, $result['authoritative'], 'No benchmark result is authoritative' );
					if ( $result['status'] !== 'candidate' ) {
						self::check( !array_key_exists( 'reachable', $result ), 'Unavailable result is not a negative verdict' );
						$reason = $result['reason'];
						$metrics[$name]['unavailable'][$reason] = ( $metrics[$name]['unavailable'][$reason] ?? 0 ) + 1;
						continue;
					}
					$observed = $name === 'adaptive' ? $result['reachable'] :
						isset( $result['nodes'][$name === 'full-down' ? $b : $a] );
					// Do not leak IDs or titles in errors/reports.
					self::same( $expected, $observed, 'Determinate SQL result matches independent imported-edge oracle' );
					$metrics[$name]['determinate_ms'][] = $ms;
					$metrics[$name]['work'][] = $name === 'adaptive' ? array_sum( $result['expanded'] ) : count( $result['nodes'] );
				}
				$commit();
				if ( $pauseMs && count( $seenPairs ) % 25 === 0 ) {
					usleep( $pauseMs * 1000 );
				}
			}
			$summary['strata'][$label] = [
				'requested' => $requested, 'pairs' => count( $seenPairs ), 'oracle' => $expectedCounts,
				'downward_closure_nodes' => $stats( $fullSizes ), 'methods' => [],
			];
			foreach ( $metrics as $name => $values ) {
				$summary['strata'][$label]['methods'][$name] = [
					'all_ms' => $stats( $values['all_ms'] ), 'determinate_ms' => $stats( $values['determinate_ms'] ),
					'unavailable' => $values['unavailable'], 'expanded_or_returned_nodes' => $stats( $values['work'] ),
				];
			}
		}
		$summary['status'] = count( $arguments ) >= 2 ? 'measured-observations' : 'insufficient-endpoints';
		return $summary;
	}
}
