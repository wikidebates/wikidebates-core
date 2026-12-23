<?php

require_once __DIR__ . '/../../src/Reading/ParallelBackfillRegimePolicy.php';

use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillRegimePolicy;

$passed = 0;
$check = static function (bool $ok, string $message) use (&$passed): void {
	if (!$ok) { throw new RuntimeException($message); }
	$passed++;
};
$now = 20000;
$context = ['wiki' => 'frwikidebates', 'signature' => str_repeat('a', 64), 'graph_epoch' => 19];
$health = ['cpu_capacity' => 12, 'load_1m' => 1.5, 'available_mb' => 50000, 'database_ms' => 10];
$stratum = static function (int $population, int $all, int $proof = 0, bool $argument = true): array {
	$n = min(200, $population);
	$variants = $argument ? ['vector', 'minerva_android', 'minerva_iphone', 'reading'] :
		['vector', 'minerva_android', 'minerva_iphone'];
	$counts = ['admitted' => $all, 'missing' => $n - $all - $proof, 'proof-refused' => $proof];
	return ['population' => $population, 'selected' => $n, 'checked' => $n,
		'excluded_or_changed' => 0, 'variants' => $n ? array_fill_keys($variants, $counts) : [],
		'admitted_durability' => $all ? array_fill_keys($variants, ['independent-elapsed' => $all]) : [],
		'durable_joint' => ['all-durable' => $all, 'all-durable-source-elapsed' => $all],
		'joint' => ['all-admitted' => $all, 'some-admitted' => 0, 'none-admitted' => $n - $all, 'uncertain' => 0]];
};
$sample = static function (int $all = 10, int $proof = 0) use ($now, $context, $stratum): array {
	$base = ['context' => $context, 'mode' => 'html', 'complete' => true, 'profile_aware' => true,
		'groups' => ['arguments' => $stratum(24133, $all, $proof), 'other' => $stratum(221, 1, 0, false)],
		'queues' => ['frwikidebates' => 699, 'enwikidebates' => 1559]];
	return [
		$base + ['seed' => 'sample-a', 'started_at' => $now - 180, 'finished_at' => $now - 170],
		$base + ['seed' => 'sample-b', 'started_at' => $now - 90, 'finished_at' => $now - 80]
	];
};
$run = static fn(array $rows, string $current = 'maintenance', array|null|false $ctx = false, ?array $h = null): array =>
	ParallelBackfillRegimePolicy::recommend($current, $ctx === false ? $context : $ctx, $rows, $h ?? $health, $now);
$expect = static function (array $rows, string $reason, string $regime = 'maintenance',
	string $current = 'maintenance', array|null|false $ctx = false, ?array $h = null) use ($run, $check): void {
	$result = $run($rows, $current, $ctx, $h);
	$check($result['reason'] === $reason && $result['regime'] === $regime &&
		$result['execution_authorized'] === false, 'Unexpected regime decision: ' . $reason);
};
$rows = $sample();
$expect($rows, 'large-observed-gap', 'massive');
// Distinct completed samples may span ordinary generation changes.
$rolling = $rows;
$rolling[0]['context']['graph_epoch'] = 17;
$rolling[1]['context']['graph_epoch'] = 18;
$expect($rolling, 'large-observed-gap', 'massive');
$expect($rolling, 'large-observed-gap', 'massive', 'maintenance',
	array_replace($context, ['graph_epoch' => 20]));
$rolling[0]['context']['graph_epoch'] = 19;
$expect($rolling, 'invalid-stale-or-repeated-observation');
$standard = $rows;
foreach ($standard as &$row) {
	$row['mobile_profile'] = 'standard';
	foreach ($row['groups'] as &$group) {
		$group['variants']['minerva'] = $group['variants']['minerva_android'];
		$group['admitted_durability']['minerva'] = $group['admitted_durability']['minerva_android'];
		unset($group['variants']['minerva_android'], $group['variants']['minerva_iphone'],
			$group['admitted_durability']['minerva_android'], $group['admitted_durability']['minerva_iphone']);
	}
	unset($group);
}
unset($row);
$expect($standard, 'large-observed-gap', 'massive');
$expect([$standard[0], $rows[1]], 'invalid-stale-or-repeated-observation');
$bad = $standard;
$bad[1]['mobile_profile'] = 'unknown';
$expect($bad, 'invalid-stale-or-repeated-observation');
$bad = $standard;
$bad[1]['groups']['arguments']['variants']['minerva_iphone'] = ['missing' => 200];
$expect($bad, 'invalid-stale-or-repeated-observation');
$check($run($rows)['observations'][0]['estimated_candidate_gaps_lower'] > 22000,
	'Gap estimate must weight populations, not average stratum percentages');
$expect($sample(100), 'hysteresis');
$expect($sample(100), 'hysteresis', 'massive', 'massive');
$expect($sample(199), 'coverage-restored', 'maintenance', 'massive');
$mixed = $sample(199);
$mixed[0]['groups'] = $rows[0]['groups'];
$expect($mixed, 'hysteresis', 'massive', 'massive');
$expect($sample(1, 20), 'admission-uncertain');
$expect($sample(1, 20), 'admission-uncertain', 'maintenance', 'massive');
$expect($rows, 'reviewed-context-unavailable', 'maintenance', 'maintenance', null);
$expect([], 'two-observations-required');
$expect([$rows[0]], 'two-observations-required');
$expect($rows, 'invalid-current-regime', 'maintenance', 'unknown');
$mutations = [
	['seed', 'sample-a'], ['finished_at', $now + 1], ['started_at', $now - 2000],
	['started_at', $now - 160], ['complete', false], ['profile_aware', false], ['mode', 'parser'],
	['context', array_replace($context, ['wiki' => 'enwikidebates'])],
	['context', array_replace($context, ['signature' => str_repeat('b', 64)])],
	['context', array_replace($context, ['graph_epoch' => 20])],
	['queues', ['frwikidebates' => 10]], ['queues', ['frwikidebates' => -1, 'enwikidebates' => 0]]
];
foreach ($mutations as [$key, $value]) {
	$bad = $rows;
	$bad[1][$key] = $value;
	$expect($bad, 'invalid-stale-or-repeated-observation');
}
$bad = $rows;
$bad[0]['started_at'] -= 500;
$expect($bad, 'invalid-stale-or-repeated-observation');
$bad = $rows;
foreach ($bad as &$row) { $row['started_at'] -= 500; $row['finished_at'] -= 500; }
unset($row);
$expect($bad, 'invalid-stale-or-repeated-observation', 'maintenance', 'massive');
$bad = $rows;
$bad[1]['groups']['arguments']['checked']--;
$expect($bad, 'invalid-stale-or-repeated-observation');
$bad = $rows;
$bad[1]['groups']['arguments']['joint']['none-admitted']--;
$expect($bad, 'invalid-stale-or-repeated-observation');
$bad = $rows;
unset($bad[1]['groups']['arguments']['variants']['reading']);
$expect($bad, 'invalid-stale-or-repeated-observation');
$bad = $rows;
$bad[1]['groups']['arguments']['variants']['vector'] = ['admitted' => 200];
$expect($bad, 'invalid-stale-or-repeated-observation');
$bad = $rows;
$bad[1]['groups']['arguments']['variants']['vector'] = ['admitted' => 1, 'busy' => 199];
$expect($bad, 'invalid-stale-or-repeated-observation');
$bad = $rows;
$bad[1]['groups']['arguments']['variants']['vector']['unexpected'] = 0;
$expect($bad, 'invalid-stale-or-repeated-observation');
$bad = $rows;
$bad[1]['groups']['arguments']['population'] = 10000;
$expect($bad, 'population-changed');
$bad = $rows;
$bad[1]['queues']['enwikidebates'] += 200;
$expect($bad, 'edit-queue-growing', 'maintenance', 'massive');
$bad = $rows;
$bad[1]['queues']['frwikidebates'] += 200;
$expect($bad, 'edit-queue-growing');
foreach ([['cpu_capacity', 4], ['cpu_capacity', null], ['load_1m', NAN],
	['load_1m', 4.1], ['available_mb', 2047], ['database_ms', 501], ['database_ms', null]] as [$key, $value]) {
	$expect($rows, 'resource-pressure-or-unavailable', 'maintenance', 'massive', $context,
		array_replace($health, [$key => $value]));
}
// Exclusions stay in the denominator; proof-refused marginals may overlap.
$bad = $rows;
foreach ($bad as &$row) {
	$row['groups']['arguments'] = ['population' => 24133, 'selected' => 200, 'checked' => 180,
		'excluded_or_changed' => 20, 'variants' => array_fill_keys(
			['vector', 'minerva_android', 'minerva_iphone', 'reading'], ['missing' => 180]),
		'joint' => ['all-admitted' => 0, 'some-admitted' => 0, 'none-admitted' => 180, 'uncertain' => 0]];
}
unset($row);
$expect($bad, 'admission-uncertain');
$bad = $rows;
foreach ($bad as &$row) {
	$row['groups']['arguments'] = $stratum(24133, 10, 1);
}
unset($row);
$result = $run($bad);
$check($result['regime'] === 'massive' &&
	$result['observations'][0]['candidate_gap_fraction_lower'] < $run($rows)['observations'][0]['candidate_gap_fraction_lower'],
	'Marginal proof refusals must reduce the candidate-gap estimate');
$small = $rows;
foreach ($small as &$row) {
	$row['groups'] = ['arguments' => $stratum(300, 10), 'other' => $stratum(0, 0, 0, false)];
}
unset($row);
$expect($small, 'hysteresis');
$expect($sample(1), 'durability-not-proven');
$legacy = $rows;
foreach ($legacy as &$row) {
	unset($row['groups']['arguments']['admitted_durability'], $row['groups']['arguments']['durable_joint']);
}
unset($row);
$expect($legacy, 'durability-not-proven', 'maintenance', 'massive');
$strict = $sample(199);
foreach ($strict as &$row) {
	$group = &$row['groups']['arguments'];
	$group['admitted_durability'] = array_fill_keys(array_keys($group['variants']), ['strict-only' => 199]);
	$group['durable_joint'] = ['all-durable' => 0, 'all-durable-source-elapsed' => 0];
	unset($group);
}
unset($row);
$expect($strict, 'durability-not-proven', 'maintenance', 'massive');
$notElapsed = $rows;
$notElapsed[1]['groups']['arguments']['admitted_durability']['reading'] = ['derived-after-source' => 10];
$expect($notElapsed, 'durability-not-proven');
$pending = $rows;
$pending[1]['groups']['arguments']['admitted_durability']['vector'] = ['independent-pending' => 10];
$pending[1]['groups']['arguments']['durable_joint']['all-durable-source-elapsed'] = 0;
$expect($pending, 'durability-not-proven');
$bad = $rows;
$bad[1]['groups']['arguments']['admitted_durability']['vector']['unexpected'] = 0;
$expect($bad, 'durability-not-proven');
$bad = $rows;
$bad[1]['groups']['arguments']['durable_joint']['all-durable'] = 11;
$expect($bad, 'durability-not-proven');
$partial = $rows;
$partial[1]['groups']['arguments']['admitted_durability']['vector'] = ['independent-elapsed' => 8, 'strict-only' => 2];
$partial[1]['groups']['arguments']['durable_joint'] = ['all-durable' => 8, 'all-durable-source-elapsed' => 8];
$expect($partial, 'durability-not-proven');
$near = $rows;
$near[1]['groups']['arguments']['admitted_durability']['reading'] = ['derived-elapsed' => 9, 'strict-only' => 1];
$near[1]['groups']['arguments']['durable_joint'] = ['all-durable' => 9, 'all-durable-source-elapsed' => 9];
$expect($near, 'large-observed-gap', 'massive');
$check($run($rows)['observations'][0]['argument_durable_fraction'] === 0.05, 'Durable coverage uses selected denominator');
echo "OK: $passed cache-regime policy assertions; recommendation only, no execution authority\n";
