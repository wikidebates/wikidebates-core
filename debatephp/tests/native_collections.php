<?php
require __DIR__ . '/../../tests/bootstrap.php';
require __DIR__ . '/frozen_contract.php';
require __DIR__ . '/frozenSemanticReadResult.php';

use MediaWiki\Extension\DebatePHP\FifoCache;
use MediaWiki\Extension\DebatePHP\SerializedData;
use MediaWiki\Extension\DebatePHP\SemanticReadResult;

$checks = 0;
// Snapshot semantics include structural mutation, holes and shared nested objects.
$nested = (object)['name' => 'before'];
$values = [1 => false, 2 => '', 3 => '0', 4 => $nested, 6 => 'after hole'];
$expected = [1 => false, 2 => '', 3 => '0', 4 => $nested];
$sequence = SemanticReadResult::sequence($values);
$values[2] = 'changed'; $values[5] = 'filled'; $nested->name = 'after';
same($expected, iterator_to_array($sequence), 'Sequence captures values immediately, keeps nested identity, stops at hole');
$checks++;
mt_srand(806);
for ($sample = 0; $sample < 400; $sample++) {
	$values = [];
	for ($i = 0; $i < 30; $i++) {
		$key = mt_rand(-1, 20);
		$values[$key] = [null, false, '', 0, '0', 'é'][mt_rand(0, 5)];
	}
	$expected = [];
	for ($index = 1; array_key_exists($index, $values) && $values[$index] !== null; $index++) {
		$expected[$index] = $values[$index];
	}
	same($expected, iterator_to_array(SemanticReadResult::sequence($values)), 'Sparse/dense native sequence contract');
	$checks++;
}

// Frozen exact FIFO states, including null/duplicate-key quirks.
$contract = new FrozenNativeContract('fifo-states');
$contractValue = static fn($value) => $value === $nested ? ['shared-object'] : $value;
$keys = [null, false, true, '', '0', 0, 1, 'a', 'b', 'é'];
foreach ([null, false, -1, 0, 1, 2, 5, '2', 2.5] as $limit) {
	$cache = new FifoCache($limit);
	for ($operation = 0; $operation < 400; $operation++) {
		$key = $keys[mt_rand(0, count($keys) - 1)];
		$value = [null, false, '', 0, '0', $nested, 'value'][mt_rand(0, 6)];
		$alias = $cache;
		$alias->put($key, $value);
		$actual = [];
		foreach ($keys as $probe) {
			$entry = $cache->get($probe);
			if (is_object($entry)) {
				same($nested, $entry, 'FIFO retains shared object identity');
				$checks++;
			}
			$actual[] = $contractValue($entry);
		}
		$contract->add([$limit, $key, $contractValue($value)], $actual);
	}
}

$contract->verify();

// Explicit serialized data contracts, independent of the implementation.
same([1 => '0', 2 => "\0A\0", 3 => " B "], SerializedData::csvValues("\v0\f, \t\0A\0\r, B ,, "), 'CSV trims ASCII whitespace, not NUL or NBSP');
foreach ([null, false] as $limit) {
	same([1 => 'A', 2 => 'B', 3 => 'C'], SerializedData::split('A|B|C', '|', $limit), 'Absent/false split limit remains unlimited');
}
foreach ([0, 1, -1] as $limit) {
	same([1 => 'A', 2 => 'B|C'], SerializedData::split('A|B|C', '|', $limit), 'Explicit split limit allows at least one split');
}
same([1 => 'A', 2 => 'B', 3 => 'C'], SerializedData::split('A|B|C', '|', 2), 'Split limit counts separators');
same([1 => ''], SerializedData::split(null, '|'), 'Empty input keeps its single empty field');
same([1 => 'A|B'], SerializedData::split('A|B', ''), 'Empty separator retains original text');
same(['page' => '0', 'title' => '0', 'warnings' => "W⟬extra"], SerializedData::argumentItems("⟭\t0\f⟬\v⟬W⟬extra", true)[0], 'Argument defaults its title and preserves warning delimiters');
same([], SerializedData::argumentItems('A⟬B', true), 'Required item separator');
same(['a' => '0', 'b' => "\0B\0", 'c' => ''], SerializedData::recordValues("\v0\f|\0B\0", '|', ['a', 'b', 'c']), 'Record missing fields and byte-exact trim');
same([], SerializedData::quotes('not a serialized quote'), 'Quotes require their field separator');
same([['page' => 'A', 'title' => 'B', 'warnings' => '']], SerializedData::argumentItems('A⟬B', false), 'Debate permits a single field-delimited record');
$checks += 14;

// The direct decoder is stateless, including after a caller mutates a result.
$raw = " 0, A, A, , B ";
$expected = [1 => '0', 2 => 'A', 3 => 'A', 4 => 'B'];
$first = SerializedData::csvValues($raw);
same($expected, $first, 'Direct CSV keeps literal zero and duplicate order');
$first[1] = 'caller mutation';
same($expected, SerializedData::csvValues($raw), 'Caller mutation cannot affect the next decode');
same([1 => 'é', 2 => '0', 3 => 'é'], SerializedData::csvValues('é⟬0⟬é', '⟬'), 'Custom separator');
same([], SerializedData::csvValues(null), 'Absent input');
try { SerializedData::csvValues('a', ''); throw new LogicException('Expected empty separator error'); }
catch (ValueError $e) { $checks++; }
same([1 => 'a', 2 => 'b'], SerializedData::csvValues('a, b'), 'Failed decoding cannot poison subsequent results');
$checks += 5;
echo "$checks native collection assertions: snapshots, nil, FIFO eviction, aliases and isolated preprocessing\n";
