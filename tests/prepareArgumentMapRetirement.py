#!/usr/bin/env python3
"""Derive retirement expectations from the last green revision, never the candidate."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys

BASE = 'a7f95875df031adde80568402855a58bd3271800'
PROPERTIES = {
	'Carte des arguments', 'Liste des arguments pour', 'Liste des arguments contre',
	'Liste des justifications', 'Liste des objections', 'Argument map',
	'Pro list', 'Con list', 'Justification list', 'Objection list'
}
DB_KEYS = {name.replace(' ', '_') for name in PROPERTIES}

def main():
	baseline, renders = map(Path, sys.argv[1:])
	baseline = baseline.resolve()
	assert subprocess.check_output(['git', '-C', str(baseline), 'rev-parse', 'HEAD'], text=True).strip() == BASE
	tests = baseline / 'debatephp/tests'
	sys.path[:0] = [str(tests), str(tests / 'integration')]
	import nativeContract
	import argument_contract
	import fullstack_contract

	# Check the untouched reference output against its independently frozen contract.
	driver = tests / 'nativeCorpus.php'
	old = json.loads(subprocess.check_output(['php', str(driver)]))
	nativeContract.verify_frozen(old)
	source = driver.read_text()
	marker = "\t\t\t$hashes = [];"
	assert source.count(marker) == 1
	php_keys = '[' + ', '.join("'" + key + "'" for key in sorted(PROPERTIES)) + ']'
	# Only project the legacy reference payload, not any candidate result.
	driver.write_text(source.replace(marker,
		"\t\t\t$result['set'] = array_map(static fn(array $props): array => "
		"array_diff_key($props, array_fill_keys(" + php_keys + ", true)), $result['set']);\n" + marker))
	try:
		new = json.loads(subprocess.check_output(['php', str(driver)]))
	finally:
		driver.write_text(source)
	assert list(old) == list(new)
	entries = []
	changed = 0
	for name in old:
		a, b = old[name]['optimized'], new[name]['optimized']
		assert a['ask_queries'] == b['ask_queries']
		assert {k:v for k,v in a['sha256'].items() if k != 'set'} == {k:v for k,v in b['sha256'].items() if k != 'set'}
		changed += a['sha256']['set'] != b['sha256']['set']
		entries.append((name, {'optimized': {'sha256': b['sha256'], 'ask_queries': b['ask_queries']}}))
	assert changed > 0
	blocks = [hashlib.sha256(json.dumps(entries[i:i+10], ensure_ascii=True,
		separators=(',', ':')).encode('ascii')).hexdigest() for i in range(0,len(entries),10)]
	print('WD_RETIRE_NATIVE ' + json.dumps(blocks, separators=(',', ':')))

	argument = json.loads(argument_contract.SNAPSHOT.read_text())
	corpus = [{**entry['case'], 'answers': entry['answers'],
		'publication_date': entry['publication_date']} for entry in argument['cases']]
	actual = json.loads(subprocess.check_output(['php', '-n', str(tests / 'argument_context.php')],
		input=json.dumps(corpus, ensure_ascii=False), text=True))
	assert len(actual) == len(argument['cases']) == 87
	for i, (entry, row) in enumerate(zip(argument['cases'], actual, strict=True)):
		assert len(row) == 1
		assert entry['input_sha256'] == argument_contract.digest(entry['case'])
		a = argument_contract.fingerprint(row[0])
		assert a == entry['expected'], entry['case']['name']
		effects = row[0]['effects']
		effects['set'] = [{k:v for k,v in props.items() if k not in PROPERTIES} for props in effects['set']]
		b = argument_contract.fingerprint(row[0])
		assert {k:v for k,v in a.items() if k != 'set'} == {k:v for k,v in b.items() if k != 'set'}
		if a['set'] != b['set']:
			print('WD_RETIRE_ARGUMENT ' + json.dumps([i,b['set']], separators=(',', ':')))

	fullstack_contract.verify(renders)
	rows = json.loads(renders.read_text())
	before = fullstack_contract.validate_rows(rows)
	for row in rows:
		variant = row['variants']['optimized']
		for key in ('semantic_snapshot','stored_semantics'):
			if key not in variant:
				continue
			properties = variant[key]['properties']
			# Some PHP empty maps are serialized as lists; preserve those shapes.
			if isinstance(properties, dict):
				for name in DB_KEYS & properties.keys():
					del properties[name]
	after = fullstack_contract.validate_rows(rows)
	for i, (a,b) in enumerate(zip(before, after, strict=True)):
		assert {k:v for k,v in a.items() if k != 'fields'} == {k:v for k,v in b.items() if k != 'fields'}
		delta = {k:v for k,v in b['fields'].items() if v != a['fields'][k]}
		assert delta.keys() <= {'semantic_snapshot','stored_semantics'}
		if delta:
			print('WD_RETIRE_FULLSTACK ' + json.dumps([i,delta], separators=(',', ':')))
	print('WD_RETIRE_COMPLETE 129 87 144')

if __name__ == '__main__':
	main()
