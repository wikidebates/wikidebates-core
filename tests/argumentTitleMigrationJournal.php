<?php

require dirname( __DIR__ ) . '/src/ArgumentTitleMigrationJournal.php';
use MediaWiki\Extension\Wikidebates\ArgumentTitleMigrationJournal;

function verify( bool $value, string $message ): void {
	if ( !$value ) {
		throw new RuntimeException( $message );
	}
}

function refuses( callable $fn ): void {
	try {
		$fn();
	} catch ( Throwable $error ) {
		return;
	}
	throw new RuntimeException( 'Expected a fail-closed refusal.' );
}

umask( 0077 );
$dir = sys_get_temp_dir() . '/wd-title-ledger-' . bin2hex( random_bytes( 8 ) );
mkdir( $dir, 0700 );
$path = $dir . '/fr.jsonl';
try {
	$ledger = new ArgumentTitleMigrationJournal( $path );
	$state = $ledger->state();
	verify( $state === [ 'cursor' => 0, 'pending' => null, 'end_reached' => false ], 'Initial ledger' );
	$state['pending'] = [ 'attempt' => [ 'id' => 17, 'revision' => 20 ], 'queue_observed' => false ];
	$ledger->record( [ 'type' => 'attempt' ], $state );
	refuses( static fn () => new ArgumentTitleMigrationJournal( $path ) );
	unset( $ledger );
	$reopened = new ArgumentTitleMigrationJournal( $path );
	verify( $reopened->state() === $state, 'Interrupted attempt survives reopen' );
	$state['cursor'] = 17;
	$state['pending'] = null;
	$reopened->record( [ 'type' => 'verified' ], $state );
	unset( $reopened );
	$reopened = new ArgumentTitleMigrationJournal( $path );
	verify( $reopened->state() === $state, 'Verified cursor survives reopen' );
	unset( $reopened );
	$original = file_get_contents( $path );
	file_put_contents( $path, '{"torn":', FILE_APPEND );
	refuses( static fn () => new ArgumentTitleMigrationJournal( $path ) );
	file_put_contents( $path, str_replace( '"cursor":17', '"cursor":18', $original ) );
	refuses( static fn () => new ArgumentTitleMigrationJournal( $path ) );
	chmod( $path, 0644 );
	refuses( static fn () => new ArgumentTitleMigrationJournal( $path ) );
	symlink( $path, $dir . '/alias.jsonl' );
	refuses( static fn () => new ArgumentTitleMigrationJournal( $dir . '/alias.jsonl' ) );
	$handle = fopen( $dir, 'r' );
	verify( $handle !== false && fsync( $handle ), 'Host supports directory durability' );
	fclose( $handle );
	echo "WD_REDUNDANT_TITLE_DURABLE_JOURNAL=PASS\n";
} finally {
	@unlink( $dir . '/alias.jsonl' );
	@unlink( $path );
	rmdir( $dir );
}
