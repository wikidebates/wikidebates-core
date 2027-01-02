<?php

/** Isolated scheduling and liveness checks; no wiki or production paths. */
require_once dirname( __DIR__ ) . '/src/ArgumentGraph/GraphMoveReadiness.php';
require_once dirname( __DIR__ ) . '/src/Reading/CachePreparationQueue.php';

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphMoveReadiness as Readiness;
use MediaWiki\Extension\Wikidebates\Reading\CachePreparationQueue;

function expect( bool $value, string $label ): void {
	if ( !$value ) {
		throw new RuntimeException( $label );
	}
}

// The web-facing compatibility entry point must not touch the runtime or wait.
class_alias( stdClass::class, 'MediaWiki\\Title\\Title' );
expect( !Readiness::awaitAfterCommit( new \MediaWiki\Title\Title(), 1, 1 ),
	'Editorial exit does not attempt graph readiness or perform SQL' );

$now = 0.0;
$calls = 0;
$clock = static function () use ( &$now ): float { return $now; };
$sleep = static function ( float $ms ) use ( &$now ): void { $now += $ms; };
$observe = static function () use ( &$calls ): string { $calls++; return 'pending'; };
expect( !Readiness::waitUntilReady( $observe, static fn () => false, $clock, $sleep ),
	'Inactive observer does not wait' );
expect( $now === 0.0 && $calls === 0, 'No SQL probe or sleep when inactive' );
expect( Readiness::waitUntilReady( static fn () => 'ready', static fn () => true, $clock, $sleep ),
	'Already ready returns immediately' );
expect( $now === 0.0, 'Already ready has no sleep' );
expect( !Readiness::waitUntilReady( static fn () => 'unavailable', static fn () => true, $clock, $sleep ),
	'Known failure does not retry' );
expect( $now === 0.0, 'Known failure has no sleep' );
expect( !Readiness::waitUntilReady( $observe, static fn () => true, $clock, $sleep, 260 ),
	'Persistent pending stops at the remaining request budget' );
expect( $now === 260.0 && $calls === 4, 'Budget, including the final observation, is bounded' );
$now = 0.0;
expect( Readiness::waitUntilReady( static function () use ( &$now ): string {
	return $now >= 250 ? 'ready' : 'pending';
}, static fn () => true, $clock, $sleep ), 'Current reader readiness ends the wait' );
expect( $now === 250.0, 'No delay beyond the first successful check' );
$now = 0.0;
expect( !Readiness::waitUntilReady( $observe, static function () use ( &$now ): bool {
	return $now < 125;
}, $clock, $sleep ), 'A departed observer ends the wait' );
expect( $now === 125.0, 'No waiting for an absent observer' );

$root = sys_get_temp_dir() . '/wd-graph-readiness-' . bin2hex( random_bytes( 8 ) );
mkdir( $root, 0700 );
$wiki = $root . '/' . hash( 'sha256', 'fixture' );
$lock = $wiki . '/locks/graph-wakeup-active.lock';
$handle = null;
try {
	$queue = new CachePreparationQueue( $root, 'fixture' );
	expect( !$queue->graphWakeupObserverActive(), 'Absent queue does not create an observer lock' );
	expect( !file_exists( $wiki ), 'Liveness check is read-only' );
	$queue->enqueue( 1, 1 );
	expect( !$queue->graphWakeupObserverActive(), 'No lock means inactive' );
	$hint = $wiki . '/locks/graph-mutation-hint';
	expect( !file_exists( $hint ), 'Ordinary queue publication is not an editorial signal' );
	$queue->signalGraphMutation();
	clearstatcache( true, $hint );
	$first = lstat( $hint );
	expect( ( $first['mode'] & 0170777 ) === 0100600 && $first['size'] === 0 &&
		$first['nlink'] === 1, 'An editorial signal is an empty private regular file' );
	$queue->signalGraphMutation();
	clearstatcache( true, $hint );
	$second = lstat( $hint );
	expect( $first['ino'] !== $second['ino'], 'Same-second editorial signals atomically replace the file' );
	$record = $queue->current( 1 );
	expect( $queue->acknowledge( 1, 1, $record['generation'] ), 'Fixture cache record acknowledged' );
	clearstatcache( true, $hint );
	expect( lstat( $hint )['ino'] === $second['ino'], 'Cache acknowledgement does not change the editorial signal' );
	chmod( $hint, 0644 );
	try {
		$queue->signalGraphMutation();
		throw new LogicException( 'Unsafe graph mutation hint was accepted' );
	} catch ( RuntimeException $error ) {
		expect( $error->getMessage() === 'Invalid existing graph mutation hint', 'Public hint refused' );
	}
	unlink( $hint );
	symlink( $wiki . '/1.json', $hint );
	try {
		$queue->signalGraphMutation();
		throw new LogicException( 'Symlinked graph mutation hint was accepted' );
	} catch ( RuntimeException $error ) {
		expect( $error->getMessage() === 'Invalid existing graph mutation hint', 'Symlinked hint refused' );
	}
	unlink( $hint );

	$handle = fopen( $lock, 'x+b' );
	chmod( $lock, 0600 );
	expect( !$queue->graphWakeupObserverActive(), 'Unlocked file is not liveness' );
	expect( flock( $handle, LOCK_EX | LOCK_NB ), 'Fixture acquires the exclusive observer lock' );
	expect( $queue->graphWakeupObserverActive(), 'Held private lock indicates active observer' );
	chmod( $lock, 0644 );
	expect( !$queue->graphWakeupObserverActive(), 'Public lock refused' );
	chmod( $lock, 0600 );
	fclose( $handle );
	$handle = null;
	expect( !$queue->graphWakeupObserverActive(), 'Exited observer is no longer active' );
	unlink( $lock );
	symlink( $wiki . '/1.json', $lock );
	expect( !$queue->graphWakeupObserverActive(), 'Symlink refused without reading its contents' );
} finally {
	if ( is_resource( $handle ) ) {
		fclose( $handle );
	}
	foreach ( [ $lock, $wiki . '/locks/graph-mutation-hint', $wiki . '/locks/1.lock', $wiki . '/1.json' ] as $path ) {
		if ( is_file( $path ) || is_link( $path ) ) { unlink( $path ); }
	}
	if ( is_dir( $wiki . '/locks' ) ) { rmdir( $wiki . '/locks' ); }
	if ( is_dir( $wiki ) ) { rmdir( $wiki ); }
	rmdir( $root );
}
echo "OK: bounded move readiness and read-only private observer liveness\n";
