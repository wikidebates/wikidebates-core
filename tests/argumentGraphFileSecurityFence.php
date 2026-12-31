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

// Exercise the actual Core admission/HTML consumer boundary, using the
// existing filesystem fence and an isolated strict graph predicate. No
// replacement implementation of fileAdmitted(), and no SQL in this test.
require_once __DIR__ . '/../src/Reading/FileReplayPolicy.php';
require_once __DIR__ . '/../src/Reading/GraphFileRetention.php';
require_once __DIR__ . '/../src/Reading/GraphHtmlCache.php';

class FenceTestServices {
	public static array $config = [];
	public static function getInstance(): self { return new self(); }
	public function getMainConfig(): self { return $this; }
	public function get(string $key): mixed {
		if (!array_key_exists($key, self::$config)) {
			throw new RuntimeException('Unexpected fixture config key: ' . $key);
		}
		return self::$config[$key];
	}
}
class FenceTestWiki {
	public static function getCurrentWikiId(): string { return 'frwikidebates'; }
}
class MailAddress {
	public function __construct(public string $address) {}
}
class UserMailer {
	public static array $messages = [];
	public static function send($to, $from, $subject, $body): self {
		self::$messages[] = [$to->address, $subject, $body];
		if (count(self::$messages) > 1) { throw new RuntimeException('Simulated outage'); }
		return new self();
	}
	public function isOK(): bool { return true; }
}
class FenceTestTitle {}
class FenceTestGraphProof {
	public static bool $admit = true;
	public static int $calls = 0;
	public static $during = null;
	public static function admits(...$args): bool {
		self::$calls++;
		if (self::$during !== null) { (self::$during)(); }
		return self::$admit;
	}
}
class_alias(FenceTestServices::class, 'MediaWiki\\MediaWikiServices');
class_alias(FenceTestWiki::class, 'MediaWiki\\WikiMap\\WikiMap');
class_alias(FenceTestTitle::class, 'MediaWiki\\Title\\Title');
class_alias(FenceTestGraphProof::class, 'MediaWiki\\Extension\\Wikidebates\\ArgumentGraph\\GraphRenderCache');
class_alias(LegacySourceGuards::class, 'MediaWiki\\Extension\\MinervaFileCache\\Store');
class_alias(CompleteHistoryGuard::class, 'MediaWiki\\Page\\MovePage');
class_alias(CompleteHistoryGuard::class, 'MediaWiki\\Page\\MergeHistory');

$root = sys_get_temp_dir() . '/wd-file-consume-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
	$wiki = FenceTestWiki::getCurrentWikiId();
	$epoch = str_repeat('d', 64);
	$next = str_repeat('e', 64);
	FenceTestServices::$config = [
		'MinervaFileCacheDirectory' => $root,
		'WikidebatesNativeGraphFileReplayReview' => [
			'security_epoch' => $epoch, 'legacy_sources' => [],
		],
		'WikidebatesNativeGraphIndirectFileRetention' => $epoch,
		'WikidebatesFileRevocationRecipient' => 'alerts@example.invalid',
		'EnableEmail' => true,
		'PasswordSender' => 'wiki@example.invalid',
	];
	$identity = ['pageid' => 1, 'revision' => 2, 'touched' => '20261215010000'];
	$stamp = ['test' => 'strict-original'];
	$entry = [
		'identity' => $identity, 'expires' => time() + 60,
		'variant' => 'test-variant', 'body' => '<p>Original public bytes</p>',
		'reviewed_proof' => ['stamp' => $stamp, 'body_sha256' => hash('sha256', '<p>Original public bytes</p>')],
	];
	$admit = new ReflectionMethod(
		\MediaWiki\Extension\Wikidebates\Reading\GraphHtmlCache::class, 'admits');
	$title = new FenceTestTitle();
	$consumeCalls = 0;
	$consume = static function () use (&$consumeCalls, $root, $wiki, $epoch): void {
		$consumeCalls++;
		check(!Fence::withdraw($root, $wiki, $epoch), 'Withdrawal cannot cross admitted output handoff');
	};
	$invoke = static fn(?array $candidate = null, ?callable $callback = null): bool =>
		$admit->invoke(null, $candidate, $title, $identity, true, $callback);
	check(!$invoke($entry, $consume) && $consumeCalls === 0, 'Missing live marker refuses before consumption');
	check(Fence::rotate($root, $wiki, null, $epoch), 'Initialize disposable approved marker');
	check(!$invoke(null, $consume) && $consumeCalls === 0, 'Cold miss never invokes the consumer');
	FenceTestGraphProof::$during = static function () use ($root, $wiki, $epoch): void {
		check(!Fence::withdraw($root, $wiki, $epoch), 'Same fence held during admission predicate');
	};
	check($invoke($entry, $consume) && $consumeCalls === 1, 'One admitted callback under the live fence');
	check(FenceTestGraphProof::$calls === 1, 'No duplicated graph validation');
	check($invoke($entry) && $consumeCalls === 1, 'Existing observation-only boolean contract');
	FenceTestGraphProof::$admit = false;
	check(!$invoke($entry, $consume) && $consumeCalls === 1, 'Refused strict proof never invokes consumer');
	FenceTestGraphProof::$admit = true;
	$expired = array_replace($entry, ['expires' => time() - 1]);
	check(!$invoke($expired, $consume) && $consumeCalls === 1, 'Expired candidate never invokes consumer');
	$corrupt = array_replace($entry, ['body' => 'different']);
	check(!$invoke($corrupt, $consume) && $consumeCalls === 1, 'Mismatched body stamp refused before graph validation');
	$failure = new RuntimeException('Fixture consumer failed');
	try {
		$invoke($entry, static function () use ($failure): void { throw $failure; });
		throw new LogicException('Consumer exception was swallowed');
	} catch (RuntimeException $error) {
		check($error === $failure, 'The original output exception propagates, not a false miss');
	}
	check(UserMailer::$messages === [], 'Busy and refused operations never notify');
	check(Fence::withdraw($root, $wiki, $epoch), 'Fence released even when consumer throws');
	check(Fence::withdraw($root, $wiki, $epoch) && count(UserMailer::$messages) === 1,
		'Only the first native withdrawal notifies');
	[$to, $subject, $body] = UserMailer::$messages[0];
	check($to === 'alerts@example.invalid' && str_contains($subject, $wiki) &&
		!str_contains($subject . $body, $epoch) && !str_contains($body, $root), 'Sanitized wiki alert');
	check(!$invoke($entry, $consume) && $consumeCalls === 1, 'Withdrawn approval refuses subsequent consumption');
	check(Fence::rotate($root, $wiki, 'revoked', $next), 'Explicit new disposable approval');
	check(!$invoke($entry, $consume), 'Old worker cannot consume after rotation');
	check(Fence::rotate($root, $wiki, $next, 'revoked') && count(UserMailer::$messages) === 2 &&
		!Fence::acquire($root, $wiki, $next), 'CLI withdrawal survives failed mail for the next incident');
	echo "FILE_SECURITY_FENCE_CONSUMPTION=PASS\n";
} finally {
	foreach (glob($root . '/.*.lock') as $path) { unlink($path); }
	rmdir($root);
}
