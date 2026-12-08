<?php

require_once dirname( __DIR__ ) . '/src/ArgumentGraph/GraphHookFingerprint.php';

use MediaWiki\Extension\Wikidebates\ArgumentGraph\GraphHookFingerprint;

function fixtureHook( int $value ): Closure {
	return static function () use ( $value ) { return $value; };
}

function fixtureDescription( Closure $closure ): string {
	return '*closure#' . spl_object_hash( $closure ) . '*';
}

function fixtureStable( Closure $closure ): ?array {
	return GraphHookFingerprint::stableDescriptions( [ fixtureDescription( $closure ) ], [ $closure ], false );
}

function fixtureAssert( bool $condition, string $message ): void {
	if ( !$condition ) {
		throw new RuntimeException( $message );
	}
}

if ( ( $argv[1] ?? '' ) === '--child' ) {
	$allocations = [];
	for ( $i = 0; $i < (int)$argv[2]; $i++ ) {
		$allocations[] = new stdClass();
	}
	$closure = fixtureHook( 7 );
	echo json_encode( [ fixtureDescription( $closure ), fixtureStable( $closure ) ], JSON_THROW_ON_ERROR );
	exit;
}

$child = static function ( int $count ): array {
	$process = proc_open( [ PHP_BINARY, __FILE__, '--child', (string)$count ],
		[ 0 => [ 'pipe', 'r' ], 1 => [ 'pipe', 'w' ], 2 => [ 'pipe', 'w' ] ], $pipes );
	fixtureAssert( is_resource( $process ), 'Cannot launch independent PHP process' );
	fclose( $pipes[0] );
	$output = stream_get_contents( $pipes[1] );
	$error = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	fixtureAssert( proc_close( $process ) === 0, 'Child failed: ' . $error );
	return json_decode( $output, true, 512, JSON_THROW_ON_ERROR );
};
$a = $child( 0 );
$b = $child( 100 );
fixtureAssert( $a[0] !== $b[0] && $a[1] !== null && $a[1] === $b[1],
	'Independent processes with different object identities must agree' );

$first = fixtureHook( 1 );
$second = fixtureHook( 2 );
$same = fixtureHook( 1 );
fixtureAssert( fixtureStable( $first ) === fixtureStable( $same ) &&
	fixtureStable( $first ) !== fixtureStable( $second ), 'Scalar capture changes must be detected' );
$desc = [ 'Class::first', fixtureDescription( $first ), fixtureDescription( $second ), 'Class::last' ];
$stable = GraphHookFingerprint::stableDescriptions( $desc, [ 'Class::first', $first, $second, 'Class::last' ], false );
fixtureAssert( $stable !== null && $stable[0] === $desc[0] && $stable[3] === $desc[3] &&
	$stable[1] !== $stable[2], 'Named handlers and order must be preserved' );
fixtureAssert( GraphHookFingerprint::stableDescriptions( $desc, [ $second, $first ], false ) === null,
	'Mismatched registration identity/order must fail' );
fixtureAssert( GraphHookFingerprint::stableDescriptions( $desc, [ $first ], false ) === null,
	'Unresolved closure must fail' );
$legacy = GraphHookFingerprint::stableDescriptions( [ fixtureDescription( $first ) ], [ [ $first, 42 ] ], false );
$normalized = GraphHookFingerprint::stableDescriptions( [ fixtureDescription( $first ) ], [
	[ 'callback' => $first, 'functionName' => fixtureDescription( $first ), 'args' => [ 42 ] ],
], true );
fixtureAssert( $legacy !== null && $legacy === $normalized && $legacy !== fixtureStable( $first ),
	'Extra argument changes must be bound, independently of normalization' );

$reference = 7;
$ref = static function () use ( &$reference ) { return $reference; };
$object = new stdClass();
$obj = static function () use ( $object ) { return $object; };
$mutable = static function () { static $value = 0; return ++$value; };
$bound = ( function () { return $this; } )->bindTo( $object );
$adapter = strlen( ... );
$nested = static function () {
	return static fn () => 1;
};
fixtureAssert( fixtureStable( $nested ) !== null, 'Nested callback on a later line is not ambiguous' );
$ambiguousA = static fn () => 1; $ambiguousB = static fn () => 2;
foreach ( [ $ref, $obj, $mutable, $bound, $adapter, $ambiguousA, $ambiguousB ] as $unsupported ) {
	fixtureAssert( fixtureStable( $unsupported ) === null, 'Unattestable callback must fail closed' );
}
fixtureAssert( GraphHookFingerprint::stableDescriptions( [ fixtureDescription( $first ) ],
	[ [ $first, $object ] ], false ) === null, 'Unattestable extra argument must fail' );

$path = tempnam( sys_get_temp_dir(), 'wd-hook-' );
try {
	file_put_contents( $path, '<?php return static function () { return 1; };' );
	$one = fixtureStable( require $path );
	file_put_contents( $path, '<?php return static function () { return 2; };' );
	$two = fixtureStable( require $path );
	fixtureAssert( $one !== null && $two !== null && $one !== $two, 'Defining source change must be detected' );
} finally {
	unlink( $path );
}
echo "OK: independent PHP identities, source, scalar captures, hook order, raw/normalized extra args and fail-closed cases\n";
