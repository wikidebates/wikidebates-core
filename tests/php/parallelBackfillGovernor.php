<?php

require_once __DIR__ . '/../../src/Reading/ParallelBackfillGovernor.php';
require_once __DIR__ . '/../../src/Reading/ParallelBackfillFpmStatus.php';

use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillGovernor;
use MediaWiki\Extension\Wikidebates\Reading\ParallelBackfillFpmStatus;

$controller = new ParallelBackfillGovernor(4, 10.0, 2048, 2500);
if ($controller->permitted() !== 2) {
	throw new RuntimeException('Initial concurrency must be conservative');
}
for ($i = 0; $i < 3; $i++) {
	$controller->sample(3.0, 12000, 200, 100);
}
if ($controller->permitted() !== 3) {
	throw new RuntimeException('Healthy throughput must increase one worker at a time');
}
$controller->sample(10.1, 12000, 200, 100);
if ($controller->permitted() !== 1) {
	throw new RuntimeException('High load must promptly reduce worker count');
}
$controller->sample(2.0, 1024, 200, 100);
if ($controller->permitted() !== 0) {
	throw new RuntimeException('Insufficient memory must pause all new pages');
}
$controller->sample(10.1, 12000, 200, 100);
if ($controller->permitted() !== 0) {
	throw new RuntimeException('A paused supervisor must not restart while load is above its limit');
}
for ($i = 0; $i < 6; $i++) {
	$controller->sample(2.0, 12000, 200, 100);
}
if ($controller->permitted() !== 2) {
	throw new RuntimeException('Recovery must be gradual');
}
$controller->sample(2.0, 12000, 429, 50);
if ($controller->permitted() !== 0) {
	throw new RuntimeException('HTTP 429 must pause all new pages');
}
$controller->sample(2.0, 12000, 200, 5000);
if ($controller->permitted() !== 0) {
	throw new RuntimeException('Unresponsive public site must remain protected');
}
$controller->sample(null, null, null, null);
if ($controller->permitted() !== 0) {
	throw new RuntimeException('Unavailable health signals must fail closed');
}

$fpmJson = '{"active processes":4,"idle processes":2,"listen queue":0}';
$fpm = ParallelBackfillFpmStatus::parse($fpmJson);
if ($fpm !== ['active' => 4, 'idle' => 2, 'listen_queue' => 0] ||
	ParallelBackfillFpmStatus::parse('{"listen queue":4}') !== null) {
	throw new RuntimeException('Invalid FPM scoreboard was accepted');
}
$fpmController = new ParallelBackfillGovernor(4, 10.0, 2048, 2500);
$fpmController->sample(2.0, 12000, 200, 100, $fpm, true);
if ($fpmController->permitted() !== 2) {
	throw new RuntimeException('Healthy PHP-FPM queue must not block initial workers');
}
$fpmController->sample(2.0, 12000, 200, 100,
	['active' => 4, 'idle' => 0, 'listen_queue' => 2], true);
if ($fpmController->permitted() !== 0) {
	throw new RuntimeException('PHP-FPM listen backlog must stop new cache renders');
}
$fpmController->sample(2.0, 12000, 200, 100, null, true);
if ($fpmController->permitted() !== 0) {
	throw new RuntimeException('Unavailable configured FPM scoreboard must fail closed');
}

$databaseController = new ParallelBackfillGovernor(4, 10.0, 2048, 2500, 500);
$databaseController->sample(2.0, 12000, 200, 100, null, false, 10, true);
if ($databaseController->permitted() !== 2) {
	throw new RuntimeException('Healthy indexed database query must not delay initial renders');
}
$databaseController->sample(2.0, 12000, 200, 100, null, false, 850, true);
if ($databaseController->permitted() !== 0) {
	throw new RuntimeException('Slow PRIMARY queries must pause new render operations');
}
$databaseController->sample(2.0, 12000, 200, 100, null, false, null, true);
if ($databaseController->permitted() !== 0) {
	throw new RuntimeException('Unavailable primary SQL latency must fail closed');
}
// Reproduce EN: hard load pause, then sustained soft pressure while HTTP
// and PRIMARY remain healthy. A genuine outage must not become resumable.
$pressure = new ParallelBackfillGovernor(6, 6.0, 2048, 2500, 500);
$pressure->sample(7.3, 47748, 200, 288, null, false, 1, true);
$pressure->sample(6.26, 47740, 200, 242, null, false, 0, true);
if (!$pressure->recoverableLoadPressure(6.26, 47740, 200, 242, null, false, 0, true) ||
	$pressure->recoverableLoadPressure(6.26, 47740, 429, 242, null, false, 0, true) ||
	$pressure->recoverableLoadPressure(6.26, 47740, 500, 242, null, false, 0, true) ||
	$pressure->recoverableLoadPressure(6.26, 47740, 200, 242, null, false, null, true) ||
	$pressure->recoverableLoadPressure(6.26, 1024, 200, 242, null, false, 0, true) ||
	$pressure->recoverableLoadPressure(6.26, 47740, 200, 242, null, true, 0, true) ||
	$pressure->recoverableLoadPressure(6.26, 47740, 200, 242, null, false, 0, false) ||
	$pressure->recoverableLoadPressure(5.9, 47740, 200, 242, null, false, 0, true)) {
	throw new RuntimeException('Measured load pause must not mask failed health evidence');
}

// Fixed historical ranges can outlive a change of active worker ceiling.
$validate = static function (string $regime, bool $trial, int $lanes, int $active, float $load,
	?int $cpus = null, int $ram = 2048, int $http = 2500, int $sql = 500, bool $reconstruction = false): bool {
	try {
		ParallelBackfillGovernor::validateReviewedLimits($regime, $trial, $lanes, $active,
			$load, $ram, $http, $sql, $cpus, $reconstruction);
		return true;
	} catch (InvalidArgumentException $error) {
		return false;
	}
};
if (!$validate('maintenance', false, 12, 2, 4) ||
	!$validate('maintenance', true, 12, 3, 4) ||
	$validate('maintenance', false, 12, 4, 4) ||
	$validate('maintenance', false, 12, 3, 4.1) ||
	!$validate('massive', true, 12, 9, 9, 12) ||
	$validate('massive', true, 12, 10, 9, 12) ||
	!$validate('massive', true, 12, 6, 6, 12) ||
	$validate('massive', false, 12, 9, 9, 12) ||
	!$validate('massive', false, 8, 6, 6, 12, 2048, 2500, 500, true) ||
	!$validate('massive', false, 12, 9, 9, 12, 2048, 2500, 500, true) ||
	$validate('massive', false, 12, 9, 9, null, 2048, 2500, 500, true) ||
	$validate('massive', false, 12, 10, 9, 12, 2048, 2500, 500, true) ||
	$validate('massive', false, 12, 9, 9, 11, 2048, 2500, 500, true) ||
	$validate('massive', true, 12, 9, 9, 12, 2048, 2500, 500, true) ||
	$validate('massive', true, 12, 11, 10, 12) ||
	$validate('massive', true, 8, 10, 8, 12) ||
	$validate('massive', true, 12, 9, 9, null) ||
	$validate('massive', true, 12, 9, 9, 8) ||
	$validate('massive', true, 12, 6, 7, 12) ||
	$validate('massive', true, 12, 9, 9, 12, 2047) ||
	$validate('massive', true, 12, 9, 9, 12, 2048, 2501) ||
	$validate('massive', true, 12, 9, 9, 12, 2048, 2500, 501) ||
	$validate('unknown', true, 12, 2, 4, 12)) {
	throw new RuntimeException('Reviewed maintenance/massive envelope is not safely bounded');
}
if (ParallelBackfillGovernor::affinityCapacity("Name:\tphp\nCpus_allowed_list:\t0-3,8-15\n") !== 12 ||
	ParallelBackfillGovernor::affinityCapacity("Cpus_allowed_list:\t0-3,3-5\n") !== null ||
	ParallelBackfillGovernor::affinityCapacity("Cpus_allowed_list:\t7-3\n") !== null ||
	ParallelBackfillGovernor::affinityCapacity("Name:\tphp\n") !== null ||
	ParallelBackfillGovernor::effectiveCpuCapacity(12, ["max 100000\n", "max 100000"]) !== 12 ||
	ParallelBackfillGovernor::effectiveCpuCapacity(12, ["1000000 100000", "650000 100000"]) !== 6 ||
	ParallelBackfillGovernor::effectiveCpuCapacity(12, ["50000 100000"]) !== null ||
	ParallelBackfillGovernor::effectiveCpuCapacity(12, []) !== null ||
	ParallelBackfillGovernor::effectiveCpuCapacity(12, ["max 0"]) !== null ||
	ParallelBackfillGovernor::effectiveCpuCapacity(12, ["invalid"]) !== null) {
	throw new RuntimeException('Linux CPU capacity must honor affinity and every observed quota');
}
$massive = new ParallelBackfillGovernor(10, 10.0, 2048, 2500, 500);
for ($tick = 0; $tick < 24; $tick++) {
	$massive->sample(3.0, 50000, 200, 100, null, false, 10, true);
}
if ($massive->permitted() !== 10) {
	throw new RuntimeException('Healthy massive run must reach its approved ceiling');
}
$massive->sample(10.1, 50000, 200, 100, null, false, 10, true);
if ($massive->permitted() !== 5) {
	throw new RuntimeException('Massive soft pressure must halve permits');
}
$massive->sample(3.0, 50000, 200, 100, null, false, 501, true);
if ($massive->permitted() !== 0) {
	throw new RuntimeException('Massive SQL overload must pause preparations');
}
for ($tick = 0; $tick < 3; $tick++) {
	$massive->sample(3.0, 50000, 200, 100, null, false, 10, true);
}
if ($massive->permitted() !== 1) {
	throw new RuntimeException('Massive recovery must start with the direct-edit permit');
}
// Runtime uses the same ceiling as admission: nine local permits,
// including direct edits, leave one peer permit and two spare CPUs.
foreach ([[9, 9.0, 12, true], [9, 9.0, 11, false],
	[9, 9.0, null, false], [10, 9.0, 12, false],
	[6, 6.0, 9, true], [6, 7.0, 12, false],
	[1, 1.0, 12, false], [17, 16.0, 32, false],
	[9, NAN, 12, false], [9, 0.0, 12, false]] as [$active, $load, $capacity, $expected]) {
	if (ParallelBackfillGovernor::massiveCpuEnvelopeValid($active, $load, $capacity) !== $expected) {
		throw new RuntimeException('Runtime CPU envelope differs from reviewed admission');
	}
}
$runtime = new ParallelBackfillGovernor(9, 9.0, 2048, 2500, 500);
for ($tick = 0; $tick < 21; $tick++) {
	$runtime->sample(3.0, 50000, 200, 100, null, false, 10, true,
		ParallelBackfillGovernor::massiveCpuEnvelopeValid(9, 9.0, 12));
}
if ($runtime->permitted() !== 9) {
	throw new RuntimeException('Approved nine-local-permit ceiling not reached');
}
$runtime->sample(1.0, 50000, 200, 10, null, false, 1, true,
	ParallelBackfillGovernor::massiveCpuEnvelopeValid(9, 9.0, 11));
if ($runtime->permitted() !== 0) {
	throw new RuntimeException('Reduced CPU quota must stop new work even with otherwise healthy probes');
}
for ($tick = 0; $tick < 12; $tick++) {
	$runtime->sample(1.0, 50000, 200, 10, null, false, 1, true,
		ParallelBackfillGovernor::massiveCpuEnvelopeValid(9, 9.0, null));
}
if ($runtime->permitted() !== 0) {
	throw new RuntimeException('Unobservable CPU quota cannot grant work');
}
echo "OK: automatic concurrency reduction, pause, gradual recovery and reviewed CPU envelopes\n";
