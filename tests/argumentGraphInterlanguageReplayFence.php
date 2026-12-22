<?php

use MediaWiki\Extension\Wikidebates\Reading\FileSecurityFence as Fence;
use MediaWiki\Extension\Wikidebates\Reading\InterlanguageReplayFence as Pair;

require_once __DIR__ . '/../src/Reading/FileSecurityFence.php';
require_once __DIR__ . '/../src/Reading/InterlanguageReplayFence.php';

function checkPair(bool $ok, string $message): void {
	if (!$ok) {
		throw new RuntimeException($message);
	}
}

class PairTestWiki {
	public static string $wiki = 'frwikidebates';
	public static function getCurrentWikiId(): string { return self::$wiki; }
}
class PairTestConfig {
	public static mixed $review = false;
	public static function getInstance(): self { return new self(); }
	public function getMainConfig(): self { return $this; }
	public function get(string $key): mixed {
		if ($key !== Pair::CONFIG) {
			throw new RuntimeException('Unexpected fixture setting');
		}
		return self::$review;
	}
}
class PairTestNativeGuard {
	public const WIKIDEBATES_INTERLANGUAGE_VISIBILITY_GUARD_VERSION = 1;
}
class_alias(PairTestWiki::class, 'MediaWiki\\WikiMap\\WikiMap');
class_alias(PairTestConfig::class, 'MediaWiki\\MediaWikiServices');
class_alias(PairTestNativeGuard::class, 'RevDelList');
class_alias(PairTestNativeGuard::class, 'MediaWiki\\Page\\DeletePage');
class_alias(PairTestNativeGuard::class, 'MediaWiki\\Page\\MovePage');

$root = sys_get_temp_dir() . '/wd-ill-fence-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
	$fr = 'frwikidebates';
	$en = 'enwikidebates';
	$a = str_repeat('a', 64);
	$b = str_repeat('b', 64);
	$c = str_repeat('c', 64);
	$localEpoch = str_repeat('d', 64);
	$config = new PairTestConfig();
	$acquire = static fn() => Pair::acquireForPair($config, $fr, $en);
	$markers = [Pair::marker($fr), Pair::marker($en)];
	checkPair(Pair::onBeforeVisibilityReduction(), 'Disabled guard preserves ordinary administrative operation');
	checkPair($acquire() === null && scandir($root) === ['.', '..'], 'Disabled reader creates no files');
	$withdraw = static fn(string $wiki, string $epoch) =>
		Pair::withdrawForConfigurationChange($config, $wiki, $epoch);
	checkPair(!$withdraw($fr, $a) && scandir($root) === ['.', '..'],
		'Explicit configuration withdrawal must not report success when disabled');
	$review = [
		'version' => 1, 'directory' => $root,
		'epochs' => [$fr => $a, $en => $b],
	];
	PairTestConfig::$review = $review;
	checkPair(!$withdraw($fr, $a) && scandir($root) === ['.', '..'],
		'Explicit withdrawal cannot initialize missing marker');
	checkPair(Fence::rotate($root, $markers[0], null, $a), 'Approve disposable source marker');
	checkPair(Fence::rotate($root, $markers[1], null, $b), 'Approve disposable dependent marker');
	checkPair(Fence::rotate($root, $fr, null, $localEpoch), 'Separate existing FR V3 marker');
	checkPair(Fence::rotate($root, $en, null, $localEpoch), 'Separate existing EN V3 marker');
	checkPair($acquire() === null, 'Absent fourth native capability refuses');
	class_alias(PairTestNativeGuard::class, 'MediaWiki\\Page\\MergeHistory');
	foreach ([
		$review + ['extra' => true],
		array_replace($review, ['version' => 2]),
		array_replace($review, ['epochs' => [$fr => $a, $en => $a]]),
		array_replace($review, ['epochs' => [$fr => $a]]),
		array_replace($review, ['directory' => $root . '/.']),
	] as $invalid) {
		PairTestConfig::$review = $invalid;
		checkPair($acquire() === null && !Pair::onBeforeVisibilityReduction(),
			'Invalid opt-in refuses instead of downgrading');
		checkPair(!$withdraw($fr, $a), 'Malformed descriptor cannot authorize configuration change');
	}
	PairTestConfig::$review = $review;
	chmod($root, 0755);
	checkPair($acquire() === null, 'Non-private root refused');
	checkPair(!$withdraw($fr, $a), 'Non-private root cannot authorize configuration change');
	chmod($root, 0700);
	checkPair(Pair::acquireForPair($config, $fr, $fr) === null &&
		Pair::acquireForPair($config, $fr, 'unknownWiki') === null, 'Wrong pair refused');
	PairTestWiki::$wiki = 'unknownWiki';
	checkPair($acquire() === null && !Pair::onBeforeVisibilityReduction(), 'Wrong runtime refused');
	PairTestWiki::$wiki = $fr;
	checkPair(!$withdraw($en, $b) && !$withdraw($fr, $b) && !$withdraw($fr, 'revoked'),
		'Wrong runtime or wrong expected epoch cannot withdraw');
	// Force failure on the second sorted marker and prove the first
	// shared lock is released; no waiting or partial lease.
	$path = $root . '/.wd-file-security-' . hash('sha256', $markers[0]) . '.lock';
	$exclusive = fopen($path, 'r+b');
	checkPair(flock($exclusive, LOCK_EX | LOCK_NB), 'Hold source exclusive');
	checkPair($acquire() === null, 'Busy second marker refuses pair');
	checkPair(!$withdraw($fr, $a), 'Busy marker refuses explicit configuration change');
	checkPair(Fence::withdraw($root, $markers[1], $b), 'Partial first lock released');
	fclose($exclusive);
	checkPair(Fence::rotate($root, $markers[1], 'revoked', $c), 'Explicit new dependent approval');
	checkPair($acquire() === null, 'Stale dependent epoch refused');
	PairTestWiki::$wiki = $en;
	checkPair(!$withdraw($en, $b) && !$withdraw($en, $c),
		'Stale runtime cannot withdraw the newly approved marker');
	PairTestWiki::$wiki = $fr;
	$review['epochs'][$en] = $c;
	PairTestConfig::$review = $review;

	$held = $acquire();
	checkPair(is_array($held) && array_keys($held) === [$en, $fr] &&
		count(array_filter($held, 'is_resource')) === 2, 'Both exact locks acquired in stable order');
	$reverse = Pair::acquireForPair($config, $en, $fr);
	checkPair(is_array($reverse) && array_keys($reverse) === [$en, $fr], 'Order independent of caller');
	Pair::release($reverse);
	PairTestWiki::$wiki = $en;
	checkPair(!Pair::onBeforeVisibilityReduction(), 'Dependent mutation cannot cross pair lease');
	checkPair(!$withdraw($en, $c), 'Dependent configuration change cannot cross pair lease');
	PairTestWiki::$wiki = $fr;
	checkPair(!Pair::onBeforeVisibilityReduction(), 'Source mutation cannot cross pair lease');
	checkPair(!$withdraw($fr, $a), 'Source configuration change cannot cross pair lease');
	Pair::release($held);
	checkPair(Pair::onBeforeVisibilityReduction() && Pair::onBeforeVisibilityReduction(),
		'Native withdrawal succeeds and is idempotent after release');
	PairTestWiki::$wiki = $en;
	checkPair($acquire() === null, 'Either revoked marker denies both runtimes');
	$local = Fence::acquire($root, $fr, $localEpoch);
	checkPair(is_resource($local), 'Independent interlanguage withdrawal preserves local V3 marker');
	Fence::release($local);
	checkPair(Fence::rotate($root, $markers[0], 'revoked', $b), 'New explicit source approval');
	checkPair($acquire() === null, 'Old worker cannot adopt new approval');
	$review['epochs'][$fr] = $b;
	PairTestConfig::$review = $review;
	$held = $acquire();
	checkPair(is_array($held), 'Both explicitly reviewed new approvals acquire');
	try {
		throw new RuntimeException('Disposable consumer exception');
	} catch (RuntimeException $error) {
		checkPair($error->getMessage() === 'Disposable consumer exception', 'Exception propagated');
	} finally {
		Pair::release($held);
	}
	checkPair(Pair::onBeforeVisibilityReduction(), 'Dependent withdrawal after release');
	checkPair($acquire() === null, 'Dependent withdrawal also refuses source pair');

	// Only the dependent marker is revoked at this point; withdraw the
	// remaining source approval through the native hook before reset.
	PairTestWiki::$wiki = $fr;
	checkPair(Pair::onBeforeVisibilityReduction(), 'Withdraw remaining live source approval before fixture reset');
	PairTestWiki::$wiki = $en;

	// Keep the original native success checks above. Use fresh approvals
	// to exercise the separate explicit configuration operation.
	$e = str_repeat('e', 64);
	$f = str_repeat('f', 64);
	checkPair(Fence::rotate($root, $markers[0], 'revoked', $e), 'Fresh source approval for CLI case');
	checkPair(Fence::rotate($root, $markers[1], 'revoked', $f), 'Fresh dependent approval for CLI case');
	$review['epochs'] = [$fr => $e, $en => $f];
	PairTestConfig::$review = $review;
	$held = $acquire();
	checkPair(is_array($held), 'Fresh pair approved before CLI case');
	Pair::release($held);
	checkPair($withdraw($en, $f) && $withdraw($en, $f), 'Explicit dependent withdrawal after release');
	checkPair($acquire() === null, 'Explicit dependent withdrawal denies pair');
	PairTestWiki::$wiki = $fr;
	checkPair($acquire() === null, 'Explicit dependent withdrawal denies other runtime');
	checkPair($withdraw($fr, $e) && $withdraw($fr, $e), 'Explicit source withdrawal after release');
	foreach ([$fr, $en] as $wiki) {
		$local = Fence::acquire($root, $wiki, $localEpoch);
		checkPair(is_resource($local), 'Both independent local markers remain live');
		Fence::release($local);
	}
	PairTestConfig::$review = false;
	checkPair(!$withdraw($fr, $e), 'Disabled config cannot attest a successful withdrawal');
	echo "INTERLANGUAGE_REPLAY_CONFIGURATION_WITHDRAWAL=PASS\n";
	echo "INTERLANGUAGE_REPLAY_FENCE=PASS\n";
} finally {
	foreach (glob($root . '/.*.lock') as $path) {
		unlink($path);
	}
	rmdir($root);
}
