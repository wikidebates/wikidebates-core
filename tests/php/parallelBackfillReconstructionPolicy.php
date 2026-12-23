<?php

require_once __DIR__ . '/../../src/Reading/ParallelBackfillRegimePolicy.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillJournal.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillReconstructionPolicy.php';

require_once __DIR__ . '/../../src/Reading/ParallelBackfillDeploymentYield.php';

use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillDeploymentYield as DeploymentYield;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillReconstructionPolicy as Scheduler;

$passed = 0;
$check = static function (bool $ok, string $message) use (&$passed): void {
	if (!$ok) { throw new RuntimeException($message); }
	$passed++;
};
$farm = '/home/users/webmaster/www/farm.wikidebates.org/w';
$check(DeploymentYield::applies($farm, 'shared'), 'Installed shared sweep is eligible');
$check(!DeploymentYield::applies($farm, 'exclusive') && !DeploymentYield::applies($farm, false) &&
	!DeploymentYield::applies('/tmp/other-farm', 'shared'), 'No other lock or checkout is targeted');
$directory = sys_get_temp_dir() . '/wd-deployment-yield-' . bin2hex(random_bytes(12));
if (!mkdir($directory, 0700)) { throw new RuntimeException('Cannot create private fixture'); }
try {
	$check(!DeploymentYield::pendingAt($directory), 'Idle updater permits cache reconstruction');
	$pending = $directory . '/pending.json';
	file_put_contents($pending, '{}');
	$check(DeploymentYield::pendingAt($directory), 'Durable pending record stops optional work, even if malformed');
	$check(file_get_contents($pending) === '{}', 'Observation never alters or deletes pending record');
	unlink($pending);
	$check(!DeploymentYield::pendingAt($directory), 'Release completion permits later reconstruction');
	symlink($directory . '/missing', $pending);
	$check(DeploymentYield::pendingAt($directory), 'Dangling pending entry conservatively defers');
	unlink($pending);
	$check(DeploymentYield::pendingAt($directory . '/missing'), 'Unavailable journal directory defers');
} finally {
	if (is_link($directory . '/pending.json') || file_exists($directory . '/pending.json')) {
		unlink($directory . '/pending.json');
	}
	rmdir($directory);
}
$now = 20000;
$signature = str_repeat('a', 64);
$context = ['wiki' => 'frwikidebates', 'signature' => str_repeat('b', 64), 'graph_epoch' => 19];
$health = ['cpu_capacity' => 12, 'load_1m' => 1.5, 'available_mb' => 50000, 'database_ms' => 10];
$sample = static function (bool $warm, int $first = 19700) use (&$context): array {
	$n = $warm ? 200 : 10;
	$base = ['context' => $context, 'mode' => 'html', 'complete' => true, 'profile_aware' => true,
		'queues' => ['frwikidebates' => 10, 'enwikidebates' => 20],
		'groups' => ['arguments' => ['population' => 10000, 'selected' => 200, 'checked' => 200,
			'excluded_or_changed' => 0, 'variants' => array_fill_keys(
				['vector', 'minerva_android', 'minerva_iphone', 'reading'], ['admitted' => $n, 'missing' => 200 - $n]),
			'admitted_durability' => array_fill_keys(
				['vector', 'minerva_android', 'minerva_iphone', 'reading'], ['independent-elapsed' => $n]),
			'durable_joint' => ['all-durable' => $n, 'all-durable-source-elapsed' => $n],
			'joint' => ['all-admitted' => $n, 'some-admitted' => 0, 'none-admitted' => 200 - $n, 'uncertain' => 0]],
			'other' => ['population' => 0, 'selected' => 0, 'checked' => 0, 'excluded_or_changed' => 0,
				'variants' => [], 'admitted_durability' => [],
				'durable_joint' => ['all-durable' => 0, 'all-durable-source-elapsed' => 0], 'joint' => ['all-admitted' => 0, 'some-admitted' => 0, 'none-admitted' => 0, 'uncertain' => 0]]]];
	return [$base + ['seed' => 'sample-a-' . $first, 'started_at' => $first, 'finished_at' => $first],
		$base + ['seed' => 'sample-b-' . $first, 'started_at' => $first + 60, 'finished_at' => $first + 60]];
};
$checkpoint = ['wiki' => 'frwikidebates', 'state' => 'complete', 'cache_signature' => $signature];
$plan = static fn(?array $cp, array $rows, ?array $recovery = null, ?string $sig = null, ?array $h = null): array =>
	Scheduler::plan($cp, $sig ?? $signature, $context, $rows, $h ?? $health, $now, $recovery);
$check($plan($checkpoint, $sample(false))['action'] === 'start', 'Fresh large gap admits first full cycle as advice');
$check($plan(null, $sample(false))['action'] === 'wait', 'No historical checkpoint: no automatic initial fill');
$check($plan($checkpoint, $sample(true))['action'] === 'maintenance', 'Healthy coverage remains ordinary');
$check($plan($checkpoint, [$sample(false)[0]])['action'] === 'maintenance', 'One observation insufficient');
$history = ['cycle' => str_repeat('c', 64), 'cache_signature' => $signature, 'completed_at' => 19600];
$checkpoint['last_reconstruction'] = $history;
$check($plan($checkpoint, $sample(false))['reason'] === 'already-reconstructed-without-new-loss',
	'Persistent missing files after completed reconstruction cannot loop');
$overlap = $sample(false, 19600);
$overlap[1]['started_at'] = $overlap[1]['finished_at'] = 19720;
$check($plan($checkpoint, $overlap)['reason'] === 'fresh-post-reconstruction-observations-required',
	'Observations older than completed reconstruction cannot start a second cycle');
$recovery = Scheduler::recovery(null, $checkpoint, $signature, $context, $sample(true), $health, $now);
$check(Scheduler::validRecovery($recovery) && $recovery['at'] === 19760 && $recovery['cycle'] === $history['cycle'],
	'Two fresh warm observations rearm same signature');
$check($plan($checkpoint, $sample(false), $recovery)['action'] === 'maintenance',
	'Gap observations must both follow recovery');
$check($plan($checkpoint, $sample(false, 19800), $recovery)['action'] === 'start',
	'Later independently observed loss can justify reconstruction');
$check($plan($checkpoint, $sample(false, 19800), null, str_repeat('d', 64))['action'] === 'start',
	'Changed cache signature can justify a new cycle with fresh evidence');
$bad = $recovery;
$bad['evidence_signature'] = str_repeat('e', 64);
$check($plan($checkpoint, $sample(false, 19800), $bad)['action'] === 'maintenance', 'Other validator release cannot rearm');
$next = $checkpoint;
$next['last_reconstruction']['cycle'] = str_repeat('d', 64);
$check($plan($next, $sample(false, 19800), $recovery)['action'] === 'maintenance',
	'Recovery for previous completed cycle cannot be reused');
$check(Scheduler::recovery($recovery, $next, $signature, null, [], $health, $now) === null,
	'Changed completion clears recovery even without graph context');
$check(Scheduler::recovery($recovery, $checkpoint, $signature, null, [], $health, $now) === $recovery,
	'Graph unavailability alone does not forget previously proved recovery');
$paused = $checkpoint + ['scheduled_reconstruction' => true, 'reconstruction_cursor_before' => 4];
$paused['state'] = 'paused';
$check($plan($paused, [])['action'] === 'wait', 'Resume requires fresh durability evidence');
$check($plan($paused, $sample(true))['action'] === 'resume', 'A proved durable cycle may resume after coverage improved');
$legacy = $sample(false);
unset($legacy[1]['groups']['arguments']['admitted_durability']);
$check($plan($paused, $legacy)['reason'] === 'durability-not-proven', 'An unfinished cycle cannot bypass the durability gate');
$check($plan($checkpoint, $legacy)['action'] === 'maintenance', 'No new cycle from incomplete durability evidence');
$check($plan($paused + ['manual_stop_requested' => true], $sample(false))['action'] === 'wait', 'Operator stop is sticky');
$check($plan(array_replace($paused, ['scheduled_reconstruction' => false]), $sample(false))['action'] === 'wait',
	'Explicit manual reconstruction is not commandeered');
$check($plan(array_replace($paused, ['state' => 'failed']), $sample(false))['action'] === 'wait', 'Failure requires review');
$check($plan(array_replace($paused, ['state' => 'retired']), $sample(false))['action'] === 'wait', 'Retirement requires review');
$check($plan($paused, [], null, str_repeat('f', 64))['reason'] === 'reconstruction-signature-changed',
	'Changed signature cannot adopt unfinished frontier');
$check($plan($paused, [], null, null, array_replace($health, ['load_1m' => 8]))['action'] === 'wait',
	'Resume checks current resources');
$running = array_replace($paused, ['state' => 'running', 'heartbeat_at' => $now - 30]);
$check($plan($running, [])['action'] === 'wait', 'Recent heartbeat does not trigger a restart');
$running['heartbeat_at'] = $now - 100;
$check($plan($running, [])['action'] === 'wait', 'A stale scheduled run still needs evidence');
$check($plan($running, $sample(false))['action'] === 'resume', 'Stale scheduled run may request guarded resume');
echo "OK: $passed reconstruction scheduling assertions\n";
