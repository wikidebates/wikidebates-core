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


# Only these immutable initialization fixtures changed: the automatic
# Page Forms query now carries the canonical target, not a duplicate label.
INITIALIZATION_CASES = {'init-fr', 'init-en'} | {
	'initialization-' + lang + '-' + role
	for lang in ('fr', 'en') for role in ('pro', 'con', 'justification', 'objection')
}


def historical_initialization(result, case):
	if case['name'] not in INITIALIZATION_CASES:
		return result
	role = case['args']['initialization'].split('@', 1)[0]
	label = 'titre-affiché' if case['args']['lang'] == 'fr' else 'displayed-title'
	prefix = role + '[99]'
	page = prefix + '[page]=' + case['title']
	current = '| query string = ' + page + '| link text = '
	former = '| query string = ' + page + '&' + prefix + '[' + label + ']=' + case['title'] + '| link text = '
	# Require exactly the new page-only query in both independent traces.
	if result['text'].count(current) != 1 or sum(s.count(current) for s in result['effects']['preprocess']) != 1:
		raise ValueError('Missing or duplicated page-only initialization query: ' + case['name'])
	return {'text': result['text'].replace(current, former, 1),
		'effects': {**result['effects'], 'preprocess': [
			s.replace(current, former, 1) for s in result['effects']['preprocess']]}}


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
	retirement = json.loads(RETIREMENT.read_text(encoding='utf-8'))
	assert retirement['format'] == 1 and retirement['reference_commit'] == 'a7f95875df031adde80568402855a58bd3271800'
	changes = retirement['argument_set']
	assert len(changes) == 86 and set(changes) <= seen
	quotation = json.loads(SNAPSHOT.with_name('quotation-typography-contract.json').read_text(encoding='utf-8'))
	assert quotation['format'] == 1
	quote_fields = quotation['argument_fields']
	assert set(quote_fields) <= seen
	differences = {}
	for entry, row in zip(entries, actual, strict=True):
		expected = dict(entry['expected'])
		if entry['case']['name'] in changes:
			expected['set'] = changes[entry['case']['name']]
		name = entry['case']['name']
		for field, (old, new) in quote_fields.get(name, {}).items():
			assert field in {'text', 'preprocess', 'variables'} and expected[field] == old
			expected[field] = new
		result = row[0]
		got = fingerprint(historical_initialization(
			{'text': result['text'], 'effects': result['frozen_effects']}, entry['case']))
		if got != expected:
			differences[name] = {key: [expected.get(key), got[key]] for key in got if got[key] != expected.get(key)}
	if differences:
		print('ARGUMENT_CONTRACT_DIFF ' + json.dumps(differences, ensure_ascii=False, sort_keys=True))
		raise ValueError('Changed output/effects in ' + ', '.join(differences))
	print(f'PASS: {len(corpus)} frozen Argument cases; HTML/JSON-LD, preprocessing, SMW reads/writes, SEO and variables')


if __name__ == '__main__':
	verify(sys.argv[1] if len(sys.argv) > 1 else 'php')
