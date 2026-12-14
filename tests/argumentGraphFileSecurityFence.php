<?php

use MediaWiki\Extension\Wikidebates\Reading\FileSecurityFence as Fence;

require_once __DIR__ . '/../src/Reading/FileSecurityFence.php';

function check(bool $ok, string $message): void {
	if (!$ok) { throw new RuntimeException($message); }
}

class LegacySourceGuards {
	public const SOURCE_VISIBILITY_GUARD_VERSION = 1;
}
class UnsupportedVisibilityGuard {
	public const SOURCE_VISIBILITY_GUARD_VERSION = 2;
}
class CompleteHistoryGuard {
	public const WIKIDEBATES_SOURCE_HISTORY_GUARD_VERSION = 1;
}
class LegacyHistoryGuard {}
class UnsupportedHistoryGuard {
	public const WIKIDEBATES_SOURCE_HISTORY_GUARD_VERSION = 2;
}
$capability = new ReflectionMethod(Fence::class, 'supportsSourceGuards');
$store = LegacySourceGuards::class;
$native = CompleteHistoryGuard::class;
check(!$capability->invoke(null, 'MissingSourceGuards', $native, $native), 'Missing Store refuses');
check(!$capability->invoke(null, $store, 'MissingMoveGuard', $native), 'Missing move class refuses');
check(!$capability->invoke(null, $store, $native, 'MissingMergeGuard'), 'Missing merge class refuses');
check(!$capability->invoke(null, $store, LegacyHistoryGuard::class, $native), 'Pre-history move refuses');
check(!$capability->invoke(null, $store, $native, LegacyHistoryGuard::class), 'Pre-history merge refuses');
check(!$capability->invoke(null, $store, UnsupportedHistoryGuard::class, $native), 'Unknown move version refuses');
check(!$capability->invoke(null, $store, $native, UnsupportedHistoryGuard::class), 'Unknown merge version refuses');
check(!$capability->invoke(null, UnsupportedVisibilityGuard::class, $native, $native), 'Unknown visibility version refuses');
check($capability->invoke(null, $store, $native, $native), 'All three exact native capabilities admit');

$root = sys_get_temp_dir() . '/wd-file-security-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
	$wiki = 'frwikidebates';
	$old = str_repeat('a', 64);
	$new = str_repeat('b', 64);
	check(Fence::acquire($root, $wiki, $old) === false && scandir($root) === ['.', '..'],
		'Missing marker refuses without writing');
	check(Fence::rotate($root, $wiki, null, $old), 'Explicit initialization');
	$path = $root . '/.wd-file-security-' . hash('sha256', $wiki) . '.lock';
	$inode = fileinode($path);
	check(!Fence::rotate($root, $wiki, null, $new), 'No implicit adoption');
	check(Fence::acquire($root, 'enwikidebates', $old) === false, 'Wiki isolation');
	check(Fence::acquire($root, $wiki, $new) === false, 'Wrong config refuses');
	$a = Fence::acquire($root, $wiki, $old);
	$b = Fence::acquire($root, $wiki, $old);
	check(is_resource($a) && is_resource($b), 'Parallel readers/publications share the fence');
	check(!Fence::rotate($root, $wiki, $old, 'revoked'), 'Rotation cannot pass an active publication');
	Fence::release($a);
	Fence::release($b);
	check(!Fence::rotate($root, $wiki, $new, 'revoked'), 'Wrong expected epoch refuses');
	check(Fence::rotate($root, $wiki, $old, 'revoked'), 'Independent revocation');
	check(Fence::acquire($root, $wiki, $old) === false, 'Old config immediately refused');
	check(Fence::rotate($root, $wiki, 'revoked', $new), 'New distinct review approved');
	check(Fence::acquire($root, $wiki, $old) === false, 'Old worker cannot regain admission');
	$guard = Fence::acquire($root, $wiki, $new);
	check(is_resource($guard), 'New config admitted');
	check(!Fence::withdraw($root, $wiki, $new), 'Native withdrawal cannot pass an active reader/publication');
	Fence::release($guard);
	check(!Fence::withdraw($root, $wiki, $old), 'Stale config cannot modify the new approval');
	check(!Fence::withdraw($root, 'enwikidebates', $new), 'Native withdrawal does not initialize another wiki');
	check(Fence::withdraw($root, $wiki, $new), 'Native withdrawal before reducing visibility');
	check(Fence::withdraw($root, $wiki, $new), 'Repeated native withdrawal is idempotent');
	check(Fence::acquire($root, $wiki, $new) === false, 'Native withdrawal blocks the old approval');
	$fresh = str_repeat('c', 64);
	check(Fence::rotate($root, $wiki, 'revoked', $fresh), 'Only explicit CLI approval reopens the marker');
	$new = $fresh;
	clearstatcache(true, $path);
	check(fileinode($path) === $inode, 'All rotations preserve stable inode');
	$exclusive = fopen($path, 'r+b');
	check(flock($exclusive, LOCK_EX | LOCK_NB), 'Actual operator exclusive lock');
	check(Fence::acquire($root, $wiki, $new) === false, 'Contested marker refuses, does not wait');
	ftruncate($exclusive, 0);
	fflush($exclusive);
	fclose($exclusive);
	check(Fence::acquire($root, $wiki, $new) === false, 'Interrupted rotation fails closed');
	check(!Fence::rotate($root, $wiki, $new, 'revoked'), 'Malformed marker is never implicitly repaired');
	check(!Fence::withdraw($root, $wiki, $new), 'Native event refuses on malformed marker');
	echo "FILE_SECURITY_FENCE=PASS\n";
} finally {
	foreach (glob($root . '/.*.lock') as $path) { unlink($path); }
	rmdir($root);
}
