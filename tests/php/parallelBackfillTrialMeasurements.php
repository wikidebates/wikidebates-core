<?php

require_once __DIR__ . '/../../src/Reading/ParallelBackfillTrialMeasurements.php';

use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillTrialMeasurements;

$check = static function (bool $ok, string $message): void {
	if (!$ok) { throw new RuntimeException($message); }
};
$lanes = [
	['start' => 0, 'end' => 10, 'after' => 2, 'done' => false],
	['start' => 10, 'end' => 20, 'after' => 10, 'done' => false]
];
$final = $lanes;
$final[0]['after'] = 5;
$final[1]['after'] = 11;
$event = static fn(int $id, string $state): string => json_encode([
	'type' => ParallelBackfillTrialMeasurements::TYPE, 'page_id' => $id, 'state' => $state
], JSON_THROW_ON_ERROR) . "\n";
$before = ['completed' => 8, 'skipped' => 1, 'deferred' => 2, 'queue_acknowledged' => 3];
$after = ['completed' => 10, 'skipped' => 2, 'deferred' => 3, 'queue_acknowledged' => 6];
$m = new ParallelBackfillTrialMeasurements($lanes);
$first = $event(3, 'complete');
$check($m->consume('lane-0', "fixture diagnostic\n" . substr($first, 0, 15)) === "fixture diagnostic\n",
	'Ordinary diagnostic retained while partial record buffered');
$check($m->consume('queue', $event(3, 'acknowledged') . $event(3, 'acknowledged')) === '',
	'Repeated direct edit observations remain private');
$check($m->consume('lane-0', substr($first, 15) . $event(4, 'skipped-nonpublic') .
	$event(5, 'deferred')) === '', 'Fragmented and combined events parsed');
$m->consume('lane-1', $event(11, 'acknowledged'));
foreach (['queue', 'lane-0', 'lane-1'] as $worker) { $m->workerExited($worker); }
$result = $m->summarize($before, $after, $final);
$check($result['status'] === 'reconciled' && $result['events'] === 6 &&
	$result['unique_processed_pages'] === 4 && $result['unique_prepared_pages'] === 2 &&
	$result['unique_historical_pages'] === 4 && $result['unique_direct_queue_pages'] === 1 &&
	$result['unique_both_sources'] === 1 && $result['operations']['queue_acknowledged'] === 3,
	'Deduplicate both sources and repeated direct-edit work; distinguish preparation from skips');
$check($m->summarize($before, array_replace($after, ['completed' => 11]), $final)['reason'] ===
	'journal-event-mismatch', 'Lost event cannot yield a reconciled count');
$bad = $final;
$bad[0]['after'] = 4;
$check($m->summarize($before, $after, $bad)['reason'] === 'journal-lane-mismatch',
	'Reject a mismatched final frontier');
foreach ([
	['lane-0', $event(2, 'complete'), 'invalid-lane-event'],
	['lane-0', $event(11, 'complete'), 'invalid-lane-event'],
	['lane-0', $event(3, 'complete') . $event(3, 'complete'), 'invalid-lane-event'],
	['queue', $event(3, 'deferred'), 'invalid-queue-event'],
	['lane-9', $event(3, 'complete'), 'invalid-lane-event'],
	['unknown', $event(3, 'complete'), 'unknown-worker'],
	['lane-0', $event(3, 'unexpected'), 'invalid-page-event'],
	['lane-0', $event(0, 'complete'), 'invalid-page-event']
] as [$worker, $data, $reason]) {
	$m = new ParallelBackfillTrialMeasurements($lanes);
	$m->consume($worker, $data);
	$m->workerExited($worker);
	$check($m->summarize($before, $after, $final)['reason'] === $reason, 'Reject ' . $reason);
}
$m = new ParallelBackfillTrialMeasurements($lanes);
$m->consume('lane-0', substr($first, 0, -2));
$m->workerExited('lane-0');
$check($m->summarize($before, $before, $lanes)['reason'] === 'incomplete-page-event',
	'Incomplete record is not a successful empty measurement');
$m = new ParallelBackfillTrialMeasurements($lanes);
$check($m->consume('lane-0', 'ordinary tail') === '' && $m->workerExited('lane-0') === 'ordinary tail',
	'Preserve final ordinary diagnostic');
$check($m->summarize($before, $before, $lanes)['unique_processed_pages'] === 0,
	'Zero events and unchanged journal is a measured zero');
echo "OK: bounded trial page observations, deduplication and journal reconciliation\n";
