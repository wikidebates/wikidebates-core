<?php

/** Both additions pass in independent snapshots; only the first may commit. */
foreach ( [ 'OFF', 'ON' ] as $snapshotMode ) {
	$raceStem = 'WD HTTP cycle race ' . strtolower( $snapshotMode ) . ' ';
	$racePrefix = $root . '/cycle-race-' . strtolower( $snapshotMode ) . '-';
	$raceBefore = [];
	foreach ( [ 'first', 'second' ] as $side ) {
		$name = $raceStem . $side;
		$created = $cycleEdit( $name, '{{Argument|' . $cycleSummary . '=Reciprocal race fixture}}' );
		ensure( ( $created['edit']['result'] ?? '' ) === 'Success', 'Create reciprocal race fixture ' . $side );
		$raceBefore[$side] = revision( $name, $cycleEditor );
	}
	$raceWorkers = [];
	$waitRaceFile = static function ( string $side, string $suffix ) use ( $racePrefix, &$raceWorkers ): array {
		$path = $racePrefix . $side . '.' . $suffix;
		$deadline = microtime( true ) + 25;
		do {
			clearstatcache( true, $path );
			if ( is_file( $path ) ) {
				$data = json_decode( file_get_contents( $path ), true );
				if ( is_array( $data ) ) {
					return $data;
				}
			}
			if ( !proc_get_status( $raceWorkers[$side] )['running'] ) {
				throw new RuntimeException( 'Cycle race worker exited: ' .
					file_get_contents( $racePrefix . $side . '.log' ) );
			}
			usleep( 20000 );
		} while ( microtime( true ) < $deadline );
		throw new RuntimeException( 'Cycle race worker timed out: ' . $side . ' / ' . $suffix );
	};
	try {
		foreach ( [ 'first', 'second' ] as $side ) {
			$workerLog = $racePrefix . $side . '.log';
			$process = proc_open( [ PHP_BINARY, __DIR__ . '/cycleRaceWorker.php', $side, $snapshotMode ], [
				0 => [ 'file', '/dev/null', 'r' ],
				1 => [ 'file', $workerLog, 'a' ],
				2 => [ 'file', $workerLog, 'a' ],
			], $pipes );
			ensure( is_resource( $process ), 'Independent graph race worker launched: ' . $side );
			$raceWorkers[$side] = $process;
		}
		foreach ( [ 'first' => 'second', 'second' => 'first' ] as $side => $other ) {
			$ready = $waitRaceFile( $side, 'ready' );
			ensure( $ready['base'] === $raceBefore[$side]['revid'] &&
				$ready['target_revision'] === $raceBefore[$other]['revid'],
				'Both reciprocal edits validated before either write: ' . $side );
		}

		// Do not allow the second writer to obtain a fresh snapshot after the
		// first commits. It has already finished its initial graph traversal.
		touch( $racePrefix . 'first.go' );
		$first = $waitRaceFile( 'first', 'result' );
		ensure( $first['success'] && !$first['graph_changed'] && $first['db_conflict'] === null &&
			$first['snapshot_mode'] === $snapshotMode && $first['new_revision'] > 0,
			'The first verified addition commits: ' . json_encode( $first ) );
		$firstRecord = revision( $raceStem . 'first', $cycleEditor );
		ensure( $firstRecord['revid'] === $first['new_revision'] &&
			str_contains( $firstRecord['text'], '|page=' . $raceStem . 'second' ),
			'The first revision is actually committed before releasing the second writer' );
		touch( $racePrefix . 'second.go' );
		$second = $waitRaceFile( 'second', 'result' );
		$refused = $second['graph_changed'] || ( $snapshotMode === 'ON' &&
			$second['db_conflict'] === 1020 && is_string( $second['db_conflict_origin'] ) );
		ensure( !$second['success'] && $refused && $second['new_revision'] === null &&
			$second['snapshot_mode'] === $snapshotMode &&
			$second['snapshot_target_before'] === $raceBefore['first']['revid'] &&
			$second['snapshot_target_after'] === $raceBefore['first']['revid'],
			'The late current read refuses the reciprocal edge despite the old snapshot: ' . json_encode( $second ) );
		ensure( revision( $raceStem . 'second', $cycleEditor ) === $raceBefore['second'],
			'The refused reciprocal edit writes no revision' );
		ensure( revision( $raceStem . 'first', $cycleEditor ) === $firstRecord,
			'The first successful addition is preserved' );
		echo "OK: two actual MariaDB write transactions, stale reciprocal proof refused ($lang, snapshot=$snapshotMode)\n";
	} finally {
		foreach ( $raceWorkers as $side => $worker ) {
			if ( proc_get_status( $worker )['running'] ) {
				proc_terminate( $worker );
			}
			proc_close( $worker );
			if ( is_file( $racePrefix . $side . '.log' ) ) {
				echo file_get_contents( $racePrefix . $side . '.log' );
			}
		}
	}
}
