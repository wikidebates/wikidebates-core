#!/usr/bin/env python3
"""One-time audit against the exact pre-repair source with one quote corrected."""
import argparse
import hashlib
import json
from pathlib import Path
import subprocess
import sys

ROOT = Path(__file__).resolve().parents[2]
BASE = '168d2e6cbfe6b16b7f50e71e85d02a04c73ec9c8'
sys.path.insert(0, str(ROOT / 'debatephp/tests/integration'))
from nativeContract import FIXTURE, MODES
from argument_contract import SNAPSHOT, fingerprint
from fullstack_contract import SNAPSHOT as FULLSTACK, validate_rows

OLD = '<div class="bandeau-titre>'
NEW = '<div class="bandeau-titre">'


def emit(label, value):
	print(label + ' ' + json.dumps(value, ensure_ascii=True, separators=(',', ':')), flush=True)


def prepare(base):
	if subprocess.check_output(['git', '-C', str(base), 'rev-parse', 'HEAD'], text=True).strip() != BASE:
		raise ValueError('Unexpected reference revision')
	if subprocess.check_output(['git', '-C', str(base), 'status', '--porcelain'], text=True).strip():
		raise ValueError('Reference checkout must be clean')
	if base == ROOT:
		raise ValueError('Reference must be a separate checkout')
	path = base / 'debatephp/src/ArgumentRenderer.php'
	source = path.read_bytes()
	if source.count(OLD.encode()) != 1:
		raise ValueError('Expected exactly one malformed literal in reference')
	path.write_bytes(source.replace(OLD.encode(), NEW.encode()))
	diff = subprocess.check_output(['git', '-C', str(base), 'diff', '--name-only'], text=True).strip()
	if diff != 'debatephp/src/ArgumentRenderer.php':
		raise ValueError('Unexpected files modified in corrected reference')
	print('Corrected reference: exactly one HTML quote added to ' + BASE, flush=True)


def native(base):
	path = base / 'debatephp/src/ArgumentRenderer.php'
	original = subprocess.check_output(['git', '-C', str(base), 'show', BASE + ':debatephp/src/ArgumentRenderer.php'])
	repaired = original.replace(OLD.encode(), NEW.encode())
	if original.count(OLD.encode()) != 1 or path.read_bytes() != repaired:
		raise ValueError('Reference differs by more than the intended quote')
	driver = ROOT / 'debatephp/tests/nativeCorpus.php'
	for context in ('native', 'native-schema'):
		rows = [json.loads(subprocess.check_output(['php', str(driver), '--root=' + str(root),
			'--context=' + context], text=True)) for root in (base, ROOT)]
		if rows[0] != rows[1]:
			raise ValueError(context + ': candidate differs from the quote-only reference')
		print('Exact repaired native reference: ' + context + ', ' + str(len(rows[0])) + ' cases', flush=True)
		if context == 'native':
			entries = [(name, {mode: {'sha256': modes[mode]['sha256'], 'ask_queries': modes[mode]['ask_queries']}
				for mode in MODES}) for name, modes in rows[0].items()]
			if len(entries) != json.loads(FIXTURE.read_text(encoding='utf-8'))['cases']:
				raise ValueError('Native corpus size changed')
			emit('REPAIRED_NATIVE_BLOCKS', [hashlib.sha256(json.dumps(entries[i:i + 10], ensure_ascii=True,
				separators=(',', ':')).encode('ascii')).hexdigest() for i in range(0, len(entries), 10)])

	entries = json.loads(SNAPSHOT.read_text(encoding='utf-8'))['cases']
	data = json.dumps([{**entry['case'], 'answers': entry['answers'], 'publication_date': entry['publication_date']}
		for entry in entries], ensure_ascii=False)
	def run(root):
		return json.loads(subprocess.check_output(['php', '-n', str(root / 'debatephp/tests/argument_context.php')],
			input=data, text=True))
	try:
		path.write_bytes(original)
		original_rows = run(base)
	finally:
		path.write_bytes(repaired)
	repaired_rows = run(base)
	if repaired_rows != run(ROOT) or len(entries) != len(original_rows):
		raise ValueError('Argument candidate differs from corrected reference')
	changes = []
	for index, (entry, old_row, new_row) in enumerate(zip(entries, original_rows, repaired_rows, strict=True)):
		if len(old_row) != 1 or len(new_row) != 1:
			raise ValueError('Unexpected Argument row')
		old, new = old_row[0], new_row[0]
		if {**old, 'text': old['text'].replace(OLD, NEW)} != new:
			raise ValueError('Unexpected Argument output delta: ' + entry['case']['name'])
		before, after = fingerprint(old), fingerprint(new)
		if entry['expected'] not in (before, after):
			raise ValueError('Argument frozen contract differs outside this migration')
		if before != after:
			if any(before[k] != after[k] for k in before if k != 'text'):
				raise ValueError('Argument side effects changed')
			changes.append([index, entry['case']['name'], after['text']])
	if not changes:
		raise ValueError('No Argument banner repair exercised')
	emit('REPAIRED_ARGUMENT_TEXT', changes)


def fullstack(base, candidate):
	expected = json.loads(FULLSTACK.read_text(encoding='utf-8'))['cases']
	before = validate_rows(json.loads(base.read_text(encoding='utf-8')))
	after = validate_rows(json.loads(candidate.read_text(encoding='utf-8')))
	if before != after:
		raise ValueError('Candidate differs from the quote-only full-stack reference')
	changes = []
	for index, (old, new) in enumerate(zip(expected, after, strict=True)):
		old_fields, new_fields = old['fields'], new['fields']
		if {**old, 'fields': {**old_fields, 'html': new_fields['html']}} != new:
			raise ValueError('Unexpected non-HTML full-stack change: ' + old['name'])
		if old_fields['html'] != new_fields['html']:
			changes.append([index, new['name'], new_fields['html']])
	emit('REPAIRED_FULLSTACK_HTML', changes)
	print('Exact repaired full-stack reference: 144 cases; all non-HTML fields preserved', flush=True)


if __name__ == '__main__':
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('mode', choices=('prepare', 'native', 'fullstack'))
	parser.add_argument('reference', type=Path)
	parser.add_argument('candidate', type=Path, nargs='?')
	args = parser.parse_args()
	if args.mode == 'prepare':
		prepare(args.reference.resolve())
	elif args.mode == 'native':
		native(args.reference.resolve())
	else:
		if args.candidate is None:
			parser.error('candidate render JSON required')
		fullstack(args.reference, args.candidate)
