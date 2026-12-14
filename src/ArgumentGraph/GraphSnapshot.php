<?php

namespace MediaWiki\Extension\Wikidebates\ArgumentGraph;

use MediaWiki\Extension\DebatePHP\ArgumentMapProjection;
use MediaWiki\Extension\Wikidebates\AutoParentLink;
use MediaWiki\MediaWikiServices;

/**
 * Detached, private graph-only observations for offline benchmarks.
 * No wiki schema installation, no GraphStore writes, no certificate.
 * The loader deliberately accepts only a new local SQLite file.
 */
final class GraphSnapshot {
	private const FORMAT = 'wikidebates-graph-observation-v1';
	private const MAX_SOURCES = 100000;
	private const MAX_LINE = 16 * 1024 * 1024;
	private const STATE_FIELDS = [
		'wagp_page', 'wagp_revision', 'wagp_title', 'wagp_touched', 'wagp_fingerprint', 'wagp_kind',
		'wagp_language', 'wagp_status', 'wagp_format', 'wagp_valid_until', 'wagp_dependencies', 'wagp_edges_hash',
	];
	private const EDGE_FIELDS = [
		'wage_type', 'wage_position', 'wage_target_raw', 'wage_target_title', 'wage_target_page',
		'wage_target_revision', 'wage_child', 'wage_resolution', 'wage_trace',
	];

	/**
	 * A detached CLI script must use its own graph classes, and must not
	 * silently combine them with a different installed projection/parser
	 * contract. Compare the direct runtime dependencies before exporting.
	 * This is a conservative compatibility check, not an OPcache or
	 * complete deployment attestation.
	 */
	public static function bindExportCode(): void {
		$root = dirname( __DIR__, 2 );
		foreach ( [
			ArgumentMapProjection::class => 'debatephp/src/ArgumentMapProjection.php',
			AutoParentLink::class => 'src/AutoParentLink.php',
			\MediaWiki\Extension\Wikidebates\TemplateSyntax::class => 'src/TemplateSyntax.php',
			\MediaWiki\Extension\Wikidebates\Reading\AnonymousCacheSafety::class => 'src/Reading/AnonymousCacheSafety.php',
		] as $class => $relative ) {
			$actual = ( new \ReflectionClass( $class ) )->getFileName();
			$expectedHash = hash_file( 'sha256', "$root/$relative" );
			if ( !is_string( $actual ) || !is_string( $expectedHash ) ||
				hash_file( 'sha256', $actual ) !== $expectedHash ) {
				throw new \RuntimeException( 'Installed runtime differs from export checkout: ' . $class );
			}
		}
		foreach ( [ 'GraphStore', 'GraphCandidate', 'GraphInventory', 'RelationRows' ] as $name ) {
			$class = __NAMESPACE__ . '\\' . $name;
			$file = __DIR__ . "/$name.php";
			if ( !class_exists( $class, false ) ) {
				require_once $file;
			}
			if ( ( new \ReflectionClass( $class ) )->getFileName() !== realpath( $file ) ) {
				throw new \RuntimeException( 'Graph export cannot mix checkouts: ' . $name );
			}
		}
	}

	/** No overwrite or URL/stream wrappers. Create the private file before writing. */
	private static function newFile( string $path ) {
		if ( !str_starts_with( $path, '/' ) || str_contains( $path, "\0" ) ) {
			throw new \InvalidArgumentException( 'Expected absolute local output path' );
		}
		$old = umask( 0077 );
		try {
			$file = @fopen( $path, 'xb' );
		} finally {
			umask( $old );
		}
		if ( !$file ) {
			throw new \RuntimeException( 'Output file must not already exist and must be writable' );
		}
		if ( ( fstat( $file )['mode'] & 0777 ) !== 0600 ) {
			fclose( $file );
			throw new \RuntimeException( 'Expected private output file mode 0600' );
		}
		return $file;
	}

	private static function writeLine( $file, array $record, ?\HashContext $hash ): void {
		$line = json_encode( $record, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR ) . "\n";
		if ( strlen( $line ) > self::MAX_LINE || fwrite( $file, $line ) !== strlen( $line ) ) {
			throw new \RuntimeException( 'Snapshot record too large or incomplete write' );
		}
		if ( $hash !== null ) {
			hash_update( $hash, $line );
		}
	}

	/**
	 * Explicit maintenance only, in a dedicated CLI process. Scan real
	 * main-namespace inventory without needing ANY staging tables.
	 * Fresh parsing is opt-in and other installed parser hooks may run.
	 * No stable global snapshot is implied by a completed keyset range.
	 */
	public static function export( string $path, int $after, ?int $through, int $limit,
		bool $fresh = false, int $pauseMs = 250 ): array {
		if ( $after < 0 || $limit < 1 || $limit > self::MAX_SOURCES ||
			$pauseMs < 0 || $pauseMs > 60000 ) {
			throw new \InvalidArgumentException( 'Invalid snapshot bounds' );
		}
		$services = MediaWikiServices::getInstance();
		$db = GraphStore::database();
		$language = $services->getContentLanguage()->getCode();
		if ( $db->trxLevel() || !AutoParentLink::supportedConfig( $language ) ) {
			throw new \LogicException( 'Expected a dedicated supported wiki maintenance process' );
		}
		$commit = static fn () => $services->getDBLoadBalancerFactory()->commitPrimaryChanges( __METHOD__ );
		$through ??= GraphInventory::upperBound( $db, false );
		if ( $through < $after ) {
			throw new \InvalidArgumentException( 'Invalid inventory range' );
		}
		$commit();
		$file = self::newFile( $path );
		$hash = hash_init( 'sha256' );
		$header = [
			'event' => 'start', 'format' => self::FORMAT, 'language' => $language,
			'projection' => ArgumentMapProjection::DATA_KEY, 'start_after' => $after,
			'through' => $through, 'limit' => $limit, 'fresh_projection' => $fresh,
			'started_at' => time(), 'authoritative' => false,
		];
		$totals = [
			'scanned' => 0, 'exported' => 0, 'edges' => 0, 'dependencies' => 0,
			'status' => [], 'origin' => [], 'min_valid_until' => null,
			'parser_limits' => [],
		];
		try {
			self::writeLine( $file, $header, $hash );
			$exhausted = false;
			while ( $totals['scanned'] < $limit ) {
				$ids = GraphInventory::nextIds( $db, false, $after, $through,
					min( $fresh ? 10 : 100, $limit - $totals['scanned'] ) );
				if ( !$ids ) {
					$exhausted = true;
					break;
				}
				foreach ( $ids as $id ) {
					$prepared = GraphStore::preparePage( $id, false, $fresh );
					$candidate = $prepared['candidate'];
					$status = $prepared['status'];
					$origin = $prepared['origin'];
					if ( $candidate instanceof GraphCandidate ) {
						$record = GraphStore::snapshotRows( $candidate );
						self::writeLine( $file, [ 'event' => 'candidate', 'origin' => $origin ] + $record, $hash );
						$totals['exported']++;
						$totals['edges'] += count( $record['edges'] );
						$totals['dependencies'] += count( $candidate->dependencies );
						$totals['min_valid_until'] = $totals['min_valid_until'] === null ?
							$candidate->validUntil : min( $totals['min_valid_until'], $candidate->validUntil );
					}
					// Excluded and unavailable sources have aggregate counts
					// only. No hidden source name, identity or text is exported.
					foreach ( $prepared['parser_limit_issues'] ?? [] as $metric => $reason ) {
						$totals['parser_limits'][$metric][$reason] = ( $totals['parser_limits'][$metric][$reason] ?? 0 ) + 1;
					}
					$totals['status'][$status] = ( $totals['status'][$status] ?? 0 ) + 1;
					$totals['origin'][$origin] = ( $totals['origin'][$origin] ?? 0 ) + 1;
					$totals['scanned']++;
					$after = $id;
				}
				$commit();
				if ( $pauseMs > 0 ) {
					usleep( $pauseMs * 1000 );
				}
			}
			if ( !$exhausted ) {
				$exhausted = GraphInventory::nextIds( $db, false, $after, $through, 1 ) === [];
			}
			$upper = GraphInventory::upperBound( $db, false );
			$commit();
			$footer = [
				'event' => 'complete', 'resume_after' => $after, 'exhausted_bound' => $exhausted,
				'current_upper_bound' => $upper, 'finished_at' => time(),
				'coverage_certified' => false, 'authoritative' => false,
				'stream_sha256' => hash_final( $hash ),
			] + $totals;
			self::writeLine( $file, $footer, null );
			if ( !fflush( $file ) ) {
				throw new \RuntimeException( 'Unable to flush graph snapshot' );
			}
			return $header + [ 'summary' => $footer ];
		} finally {
			fclose( $file );
		}
	}

	private static function requireRecord( bool $condition, string $reason ): void {
		if ( !$condition ) {
			throw new \UnexpectedValueException( 'Invalid graph snapshot: ' . $reason );
		}
	}

	private static function readLine( $file ): ?array {
		$line = fgets( $file, self::MAX_LINE + 1 );
		if ( $line === false ) {
			return null;
		}
		self::requireRecord( str_ends_with( $line, "\n" ), 'unterminated or oversized record' );
		$record = json_decode( $line, true, 512, JSON_THROW_ON_ERROR );
		self::requireRecord( is_array( $record ), 'record shape' );
		return [ $record, $line ];
	}

	private static function uint( mixed $value, bool $nullable = false ): bool {
		return ( $nullable && $value === null ) || ( is_int( $value ) && $value > 0 && $value <= 4294967295 );
	}

	private static function digest( mixed $value ): bool {
		return is_string( $value ) && preg_match( '/^[0-9a-f]{64}$/D', $value ) === 1;
	}

	private static function name( mixed $value, bool $nullable = false ): bool {
		return ( $nullable && $value === null ) ||
			( is_string( $value ) && $value !== '' && strlen( $value ) <= 255 && !str_contains( $value, "\0" ) );
	}

	/**
	 * Shared transfer-integrity reader, without a database dependency.
	 * The callback receives validated rows BEFORE the footer is verified.
	 * Callers must stage only in a reversible or disposable destination
	 * and discard everything on any exception or inconsistent series.
	 * Neither the stream digest nor a complete range proves coverage.
	 */
	public static function visit( string $source, callable $visit ): array {
		if ( !str_starts_with( $source, '/' ) || !is_file( $source ) ) {
			throw new \InvalidArgumentException( 'Expected a local input file' );
		}
		$input = fopen( $source, 'rb' );
		if ( !$input ) {
			throw new \RuntimeException( 'Unable to read snapshot' );
		}
		try {
			$first = self::readLine( $input );
			$header = $first[0] ?? [];
			self::requireRecord( ( $header['event'] ?? null ) === 'start' &&
				( $header['format'] ?? null ) === self::FORMAT &&
				( $header['projection'] ?? null ) === ArgumentMapProjection::DATA_KEY &&
				in_array( $header['language'] ?? null, [ 'fr', 'en' ], true ) &&
				( $header['authoritative'] ?? null ) === false &&
				is_int( $header['start_after'] ?? null ) && $header['start_after'] >= 0 &&
				is_int( $header['through'] ?? null ) && $header['through'] >= $header['start_after'] &&
				is_int( $header['limit'] ?? null ) && $header['limit'] >= 1 && $header['limit'] <= self::MAX_SOURCES,
				'header' );
			$hash = hash_init( 'sha256' );
			hash_update( $hash, $first[1] );
			$last = $header['start_after'];
			$sources = $edges = $dependencies = 0;
			$minimum = null;
			$footer = null;
			while ( ( $entry = self::readLine( $input ) ) !== null ) {
				[ $record, $line ] = $entry;
				if ( ( $record['event'] ?? null ) === 'complete' ) {
					$footer = $record;
					break;
				}
				$state = $record['state'] ?? null;
				$rows = $record['edges'] ?? null;
				self::requireRecord( ( $record['event'] ?? null ) === 'candidate' &&
					in_array( $record['origin'] ?? null, [ 'parser-cache', 'private-projection' ], true ) &&
					is_array( $state ) && array_keys( $state ) === self::STATE_FIELDS &&
					is_array( $rows ) && array_is_list( $rows ) && ++$sources <= $header['limit'], 'candidate shape' );
				$id = $state['wagp_page'];
				$kind = $state['wagp_kind'];
				self::requireRecord( self::uint( $id ) && $id > $last && $id <= $header['through'] &&
					self::uint( $state['wagp_revision'] ) && self::name( $state['wagp_title'] ) &&
					is_string( $state['wagp_touched'] ) && preg_match( '/^[0-9]{14}$/D', $state['wagp_touched'] ) &&
					self::digest( $state['wagp_fingerprint'] ) && in_array( $kind, [ 0, 1, 2 ], true ) &&
					$state['wagp_language'] === $header['language'] && $state['wagp_format'] === $header['projection'] &&
					$state['wagp_status'] === ( $kind === 0 ? GraphCandidate::NO_CALL_STATUS : 'candidate' ) &&
					is_int( $state['wagp_valid_until'] ) && $state['wagp_valid_until'] > 0 &&
					is_string( $state['wagp_dependencies'] ) && self::digest( $state['wagp_edges_hash'] ) &&
					( $kind !== 0 || !$rows ), 'state fields or order' );
				$deps = json_decode( $state['wagp_dependencies'], true, 512, JSON_THROW_ON_ERROR );
				self::requireRecord( is_array( $deps ) && array_is_list( $deps ), 'dependency list' );
				$positions = [];
				$lastRole = 0;
				foreach ( $rows as $edge ) {
					self::requireRecord( is_array( $edge ) && array_keys( $edge ) === self::EDGE_FIELDS, 'edge fields' );
					$role = $edge['wage_type'];
					$position = $edge['wage_position'];
					self::requireRecord( in_array( $role, $kind === 1 ? [ 1, 2 ] : [ 3, 4 ], true ) &&
						$role >= $lastRole && $position === ( $positions[$role] ?? 0 ) + 1 &&
						is_string( $edge['wage_target_raw'] ) && self::name( $edge['wage_target_title'], true ) &&
						self::uint( $edge['wage_target_page'], true ) && self::uint( $edge['wage_target_revision'], true ) &&
						self::uint( $edge['wage_child'], true ) &&
						is_string( $edge['wage_resolution'] ) && strlen( $edge['wage_resolution'] ) <= 40 &&
						( $edge['wage_trace'] === null || is_string( $edge['wage_trace'] ) ), 'edge row' );
					$lastRole = $role;
					$positions[$role] = $position;
				}
				self::requireRecord( GraphStore::edgeHash( $rows ) === $state['wagp_edges_hash'] &&
					RelationRows::targetObservations( $rows ) !== null, 'edge digest or observations' );
				$visit( $state, $rows );
				$last = $id;
				$edges += count( $rows );
				$dependencies += count( $deps );
				$minimum = $minimum === null ? $state['wagp_valid_until'] : min( $minimum, $state['wagp_valid_until'] );
				hash_update( $hash, $line );
			}
			$computed = hash_final( $hash );
			self::requireRecord( $footer !== null && self::readLine( $input ) === null &&
				( $footer['coverage_certified'] ?? null ) === false && ( $footer['authoritative'] ?? null ) === false &&
				( $footer['stream_sha256'] ?? null ) === $computed && ( $footer['exported'] ?? null ) === $sources &&
				( $footer['edges'] ?? null ) === $edges && ( $footer['dependencies'] ?? null ) === $dependencies &&
				array_key_exists( 'min_valid_until', $footer ) && $footer['min_valid_until'] === $minimum &&
				is_int( $footer['scanned'] ?? null ) && $footer['scanned'] >= $sources &&
				$footer['scanned'] <= $header['limit'] && is_int( $footer['resume_after'] ?? null ) &&
				$footer['resume_after'] >= $last && $footer['resume_after'] <= $header['through'] &&
				is_bool( $footer['exhausted_bound'] ?? null ), 'missing or inconsistent completion record' );
			return [
				'status' => 'loaded-observations', 'language' => $header['language'],
				'sources' => $sources, 'edges' => $edges, 'dependencies' => $dependencies,
				'exhausted_bound' => $footer['exhausted_bound'], 'scanned' => $footer['scanned'],
				'start_after' => $header['start_after'], 'through' => $header['through'],
				'stream_sha256' => $computed, 'coverage_certified' => false, 'authoritative' => false,
			];
		} finally {
			fclose( $input );
		}
	}

	/**
	 * Visit explicitly ordered, contiguous ranges of one language.
	 * A one-file partial observation is useful diagnostically; multiple
	 * shards must each exhaust their declared bound. Never infer missing
	 * page states from counts or stitch overlapping ranges.
	 */
	public static function visitSeries( array $paths, callable $visit ): array {
		if ( !array_is_list( $paths ) || !$paths || count( $paths ) > 32 ) {
			throw new \InvalidArgumentException( 'Expected 1..32 ordered observation streams' );
		}
		$result = null;
		$hashes = [];
		$last = null;
		foreach ( $paths as $path ) {
			$part = self::visit( $path, $visit );
			if ( count( $paths ) > 1 ) {
				self::requireRecord( $part['exhausted_bound'] &&
					( $last === null || ( $part['start_after'] === $last &&
						$part['language'] === $result['language'] ) ), 'incomplete, overlapping or mixed-language series' );
			}
			$last = $part['through'];
			$hashes[] = $part['stream_sha256'];
			if ( $result === null ) {
				$result = $part;
			} else {
				foreach ( [ 'sources', 'edges', 'dependencies', 'scanned' ] as $field ) {
					$result[$field] += $part[$field];
				}
				$result['through'] = $part['through'];
				self::requireRecord( $result['scanned'] <= self::MAX_SOURCES, 'series exceeds observation budget' );
			}
		}
		$result['streams'] = count( $hashes );
		if ( count( $hashes ) > 1 ) {
			$result['stream_sha256'] = hash( 'sha256', implode( '', $hashes ) );
		}
		return $result;
	}

	/**
	 * Only an isolated SQLite file. Never connect to the source wiki.
	 * All stream and edge verification is shared with the adapter trial.
	 * No checkpoint is published; rollback/remove the new file on error.
	 */
	public static function loadSqlite( string $source, string $destination ): array {
		$db = null;
		$created = false;
		try {
			$out = self::newFile( $destination );
			fclose( $out );
			$created = true;
			$db = new \PDO( 'sqlite:' . $destination, null, null, [ \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION ] );
			$db->beginTransaction();
			foreach ( [ 'page', 'edge', 'change' ] as $table ) {
				$sql = file_get_contents( dirname( __DIR__, 2 ) . "/sql/sqlite/argument-graph-$table.sql" );
				if ( $sql === false ) {
					throw new \RuntimeException( 'Cannot read graph schema' );
				}
				$db->exec( $sql );
			}
			$db->exec( "INSERT INTO wk_argument_graph_change
				(wagc_namespace,wagc_title,wagc_page,wagc_generation,wagc_valid_until)
				VALUES (-1,'',0,1,0)" );
			$statement = static function ( string $table, array $fields ) use ( $db ): \PDOStatement {
				return $db->prepare( 'INSERT INTO ' . $table . ' (' . implode( ',', $fields ) . ') VALUES (' .
					implode( ',', array_fill( 0, count( $fields ), '?' ) ) . ')' );
			};
			$stateInsert = $statement( GraphStore::PAGES, self::STATE_FIELDS );
			$edgeInsert = $statement( GraphStore::EDGES, [ 'wage_parent', ...self::EDGE_FIELDS ] );
			$result = self::visit( $source, static function ( array $state, array $rows ) use ( $stateInsert, $edgeInsert ): void {
				$stateInsert->execute( array_values( $state ) );
				foreach ( $rows as $edge ) {
					$edgeInsert->execute( [ $state['wagp_page'], ...array_values( $edge ) ] );
				}
			} );
			$db->commit();
			return $result;
		} catch ( \Throwable $e ) {
			if ( $db !== null && $db->inTransaction() ) {
				$db->rollBack();
			}
			$db = null;
			if ( $created ) {
				unlink( $destination );
			}
			throw $e;
		}
	}
}
