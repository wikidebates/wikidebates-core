#!/usr/bin/env python3
"""Verify the frozen, Lua-validated Argument contract without a Lua runtime."""
import hashlib
import json
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parent
SNAPSHOT = ROOT / 'fixtures' / 'argument-contract.json'
RETIREMENT = SNAPSHOT.with_name('map-retirement-contract.json')
BASELINE = 'ad37f75b2257b3bf0cb16d47ecf67fd20383a26e'
EFFECTS = {'preprocess', 'ask', 'set', 'seo', 'variables'}


def digest(value):
	return hashlib.sha256(json.dumps(value, ensure_ascii=False, sort_keys=True,
		separators=(',', ':'), allow_nan=False).encode('utf-8')).hexdigest()


def fingerprint(result):
	if set(result) != {'text', 'effects'} or set(result['effects']) != EFFECTS:
		raise ValueError('Unexpected renderer result or effects: ' + repr(list(result)))
	return {'text': digest(result['text']),
		**{name: digest(value) for name, value in result['effects'].items()}}


def verify(php):
	snapshot = json.loads(SNAPSHOT.read_text(encoding='utf-8'))
	if snapshot['baseline'] != BASELINE or snapshot['format'] != 1:
		raise ValueError('Unexpected contract provenance or format')
	entries = snapshot['cases']
	if len(entries) != 87:
		raise ValueError('Fixture count differs from the frozen contract')
	corpus = []
	seen = set()
	for entry in entries:
		source = entry['case']
		name = source['name']
		if name in seen or entry['input_sha256'] != digest(source):
			raise ValueError('Fixture identity or input changed: ' + name)
		seen.add(name)
		corpus.append({**source, 'answers': entry['answers'],
			'publication_date': entry['publication_date']})
	proc = subprocess.run([php, '-n', str(ROOT / 'argument_context.php')],
		input=json.dumps(corpus, ensure_ascii=False), text=True, capture_output=True, check=True)
	actual = json.loads(proc.stdout)
	if len(actual) != len(corpus) or any(len(row) != 1 for row in actual):
		raise ValueError('Expected exactly one result per fixture')
	retirement = json.loads(SNAPSHOT.with_name('smw-retirement-contract.json').read_text(encoding='utf-8'))
	assert retirement['format'] == 1 and retirement['reference_commit'] == 'd0390e2a3e5ea7b1aec65f886882b28d0414ddcc'
	expected_cases = retirement['argument_cases']
	assert set(expected_cases) == seen
	differences = {}
	for entry, row in zip(entries, actual, strict=True):
		name = entry['case']['name']
		expected = expected_cases[name]
		got = fingerprint(row[0])
		if got != expected:
			differences[name] = {key: [expected.get(key), got[key]] for key in got if got[key] != expected.get(key)}
	if differences:
		print('ARGUMENT_CONTRACT_DIFF ' + json.dumps(differences, ensure_ascii=False, sort_keys=True))
		raise ValueError('Changed output/effects in ' + ', '.join(differences))
	print(f'PASS: {len(corpus)} frozen Argument cases; HTML/JSON-LD, preprocessing, no SMW reads/writes, SEO and no quotation variables')


if __name__ == '__main__':
	verify(sys.argv[1] if len(sys.argv) > 1 else 'php')
