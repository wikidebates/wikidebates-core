<?php

require __DIR__ . '/bootstrap.php';

use MediaWiki\Extension\Wikidebates\Reading\{FragmentStore, ReviewedCacheCoverage};

$root = sys_get_temp_dir() . '/wd-refusal-signals-' . bin2hex(random_bytes(8));
mkdir($root, 0700);
try {
	$store = new FragmentStore($root, 'test', 60, 16384);
	$unlimited = new FragmentStore($root, 'test', 0, 16384);
	$method = new ReflectionMethod(ReviewedCacheCoverage::class, 'diskSignals');
	$strict = new ReflectionMethod(FragmentStore::class, 'validatedDecodedEntry');
	$gen = str_repeat('a', 32);
	$identity = ['format'=>5, 'pageid'=>7, 'revision'=>9, 'touched'=>'20261213080000',
		'epoch'=>'new', 'coreEpoch'=>'new', 'sourceEpoch'=>'new', 'graphContract'=>str_repeat('b', 64)];
	$entry = ['identity'=>$identity, 'generation'=>$gen, 'created'=>time()-10,
		'expires'=>time()+300, 'body'=>'fixture', 'metadata'=>['_graph_cache'=>['version'=>3]]];
	$signals = static fn($store, $entry, $current, $replay = false) =>
		$method->invoke(null, $store, $entry, $gen, 'fixture', $current, $replay);

	same(['decode-failed'], $signals($store, null, $identity), 'Decode failure remains unknown');
	same($entry, $strict->invoke($store, $entry, $gen, $identity), 'Strict current fixture is valid');
	$old = array_replace($identity, ['touched'=>'20261212080000', 'epoch'=>'old',
		'coreEpoch'=>'old', 'sourceEpoch'=>'old', 'graphContract'=>str_repeat('c', 64)]);
	$changed = array_replace($entry, ['identity'=>$old]);
	same(null, $strict->invoke($store, $changed, $gen, $identity), 'Strict runtime drift refused');
	same(['identity-touched', 'identity-render-epoch', 'identity-graph-contract', 'seal-absent',
		'replay-candidate-disabled'], $signals($store, $changed, $identity), 'Overlapping runtime drift observations');
	$changed['identity']['revision'] = 8;
	$changed['generation'] = str_repeat('d', 32);
	$changed['expires'] = time()-5;
	$changed['created'] = time()-300;
	foreach (['identity-subject', 'identity-touched', 'identity-render-epoch', 'identity-graph-contract',
		'write-generation-mismatch', 'stored-deadline-elapsed', 'configured-ttl-elapsed'] as $signal) {
		check(in_array($signal, $signals($store, $changed, $identity), true), 'Expected overlap: ' . $signal);
	}
	check(!in_array('configured-ttl-elapsed', $signals($unlimited, $changed, $identity), true), 'Zero TTL not expired');
	$sealed = $changed + ['retention'=>['version'=>3, 'mac'=>str_repeat('e',64),
		'security_epoch'=>str_repeat('f',64), 'transclusions'=>[]]];
	$observed = $signals($store, $sealed, $identity, true);
	check(in_array('stored-deadline-elapsed', $observed, true) &&
		!in_array('configured-ttl-elapsed', $observed, true), 'Original publication deadline semantics');
	check(in_array('sealed-candidate-refused', $observed, true) &&
		!in_array('seal-shape-refused', $observed, true), 'Shape is not authentication');
	$sealed['retention']['mac'] = 'bad';
	check(in_array('seal-shape-refused', $signals($store, $sealed, $identity), true), 'Malformed seal');
	$malformed = ['identity'=>'bad', 'generation'=>null, 'body'=>[], 'metadata'=>false, 'expires'=>'bad'];
	$observed = $signals($store, $malformed, $identity);
	foreach (['identity-malformed', 'write-generation-mismatch', 'deadline-malformed', 'payload-shape-refused'] as $signal) {
		check(in_array($signal, $observed, true), 'Malformed input: ' . $signal);
	}
	// The diagnostic never accesses a path or creates a directory.
	same([], glob($root . '/*'), 'No writes from diagnostic');
	echo "WD_DISK_REFUSAL_SIGNALS=PASS\n";
} finally {
	rmdir($root);
}
