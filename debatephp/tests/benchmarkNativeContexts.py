#!/usr/bin/env python3
"""Paired, isolated measurements of native renderer boundaries.

Use the same PHP driver and fixtures for both source checkouts. The test driver
projects the validated parent-query syntax change into its frozen trace and
removes only the retired map properties from the historical reference payload;
the adjacent base and candidate use the same frozen title/section/topic trace convention.
Only the separate base may retain the exact former topic annotation.
All remaining effects are compared exactly. Timings use unmodified renderers.
"""
import argparse
import hashlib
import json
from pathlib import Path
import re
import subprocess

from nativeContract import MODES, check_sample_counts
from summarizeNativeBenchmark import METRICS, aggregate, series

CONTEXTS = ('native', 'native-schema')
DRIVER = Path(__file__).with_name('nativeCorpus.php').resolve()
# Reviewed retirement commit (#355); determine the old contract from Git,
# not the renderer result that the benchmark is supposed to verify.
ASSESSMENT_RETIREMENT = '6d8299c07f435f738c38e0d2ad69a798bb168af4'


def base_has_retired_assessment(root):
	if Path(subprocess.check_output(['git', '-C', str(root), 'rev-parse', '--show-toplevel'],
		text=True).strip()).resolve() != root:
		raise ValueError('Benchmark base must be an exact Git source checkout')
	result = subprocess.run(['git', '-C', str(root), 'merge-base', '--is-ancestor',
		ASSESSMENT_RETIREMENT, 'HEAD'], check=False)
	if result.returncode not in (0, 1):
		raise ValueError('Cannot establish the historical assessment contract')
	return result.returncode == 0


def signature(row):
	return row['sha256'], row.get('frozen_ask_queries', row['ask_queries'])


def compare(before, after, label):
	if before.keys() != after.keys():
		raise ValueError(f'{label}: different fixture sets')
	delta = {}
	title_delta = {}
	for name in before:
		if before[name].keys() != after[name].keys() or set(before[name]) != set(MODES):
			raise ValueError(f'{label}: {name}: different renderer modes')
		for mode in MODES:
			old, old_queries = signature(before[name][mode])
			new, new_queries = signature(after[name][mode])
			if old_queries != new_queries or old.keys() != new.keys():
				raise ValueError(f'{label}: {name}/{mode}: changed query trace or fields')
			changes = {k: [old[k], new[k]] for k in old if old[k] != new[k]}
			if changes:
				if not changes.keys() <= {'text', 'variables', 'preprocess'}:
					raise ValueError(f'{label}: {name}/{mode}: unexpected effect change')
				if after[name][mode].get('historical_title_sha256') == old:
					if set(changes) != {'text', 'preprocess'}:
						raise ValueError(f'{label}: {name}/{mode}: unexpected initialization effects')
					title_delta[name] = changes
				else:
					delta[name] = changes
	if title_delta:
		# Exact paired fingerprints retrieved from CI run 47709558715.
		# In addition, the historical reconstruction above must reproduce
		# every old field, not just the two changed fingerprints.
		actual = {'cases': len(title_delta), 'sha256': hashlib.sha256(json.dumps(title_delta, ensure_ascii=False,
			sort_keys=True, separators=(',', ':')).encode('utf-8')).hexdigest()}
		if actual != {'cases': 11, 'sha256': '305b0ad20c09342576d9fc10217a623391529e90714b0673f4096c9dad7b73a1'}:
			raise ValueError(f'{label}: unexpected paired automatic-title delta: {actual}')
		print(f'{label}: exact verified automatic-title migration ({len(title_delta)} cases)')
	if delta:
		# No fuzzy normalization: accept only the complete exact old/new digest
		# of the reviewed quotation migration, or identical fingerprints.
		fixture = json.loads((DRIVER.parent / 'fixtures' / 'quotation-typography-contract.json').read_text(encoding='utf-8'))
		actual = {'cases': len(delta), 'sha256': hashlib.sha256(json.dumps(delta, ensure_ascii=False,
			sort_keys=True, separators=(',', ':')).encode('utf-8')).hexdigest()}
		if actual != fixture['benchmark_delta']:
			raise ValueError(f'{label}: unexpected paired render delta: {actual}')
		print(f'{label}: exact verified quotation migration ({len(delta)} cases)')


def run(root, output, label, context, opcache, repeats, warmup, base_assessment_retired):
	path = output / f'{label}-{context}-opcache-{opcache}.json'
	with path.open('w', encoding='utf-8') as stream:
		subprocess.run([
			'php', '-d', f'opcache.enable_cli={opcache}', str(DRIVER),
			f'--root={root}', f'--context={context}',
			f'--repeats={repeats}', f'--warmup={warmup}',
			*(['--retirement-reference', '--adjacent-reference'] if label == 'base' else []),
			*(['--assessment-retirement-reference'] if label == 'base' and base_assessment_retired else []),
		], stdout=stream, check=True)
	with path.open(encoding='utf-8') as stream:
		result = json.load(stream)
	env, cases = result['environment'], result['cases']
	if (env['context'] != context or env['json_boundary'] != 'native'
		or env['semantic_boundary'] != 'native' or env['repeats'] != repeats
		or env['warmup'] != warmup or env['cases'] != len(cases)
		or bool(env['opcache_status']) != bool(opcache)):
		raise ValueError(f'{path}: invalid benchmark environment')
	for row in cases.values():
		for mode in MODES:
			check_sample_counts(row[mode])
	return result


def groups(rows):
	for module in ('Argument', 'Debate'):
		names = [name for name in rows if name.startswith(module + '/')]
		yield module + '/all', names
		for size in ('1', '4', '24', 'empty'):
			selected = [name for name in names if re.fullmatch(
				r'(Argument/argument|Debate/debate)-(fr|en|de|es|it|pt)-' + size, name)]
			if selected:
				yield f'{module}/{size}', selected


def report(before, after, label, repeats):
	print(f'\n{label}')
	for group, names in groups(before):
		for mode in MODES:
			print(f'  {group}/{mode}: {len(names)} cases')
			for key, scale, metric in METRICS:
				b, bm = aggregate(series(before, names, mode, key, repeats))
				a, am = aggregate(series(after, names, mode, key, repeats))
				delta = f'{(a / b - 1) * 100:+.2f}%' if b else 'n/a'
				print(f'    {metric}: {b / scale:.3f} -> {a / scale:.3f} ({delta}); '
					f'median per-case MAD {bm / scale:.3f} -> {am / scale:.3f}')


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--base-root', required=True, type=Path)
	parser.add_argument('--candidate-root', type=Path, default=DRIVER.parents[2])
	parser.add_argument('--output', required=True, type=Path)
	parser.add_argument('--repeats', type=int, default=10)
	parser.add_argument('--warmup', type=int, default=3)
	args = parser.parse_args()
	if not 1 <= args.repeats <= 1000 or not 0 <= args.warmup <= 100:
		parser.error('invalid repetition or warmup count')
	args.output.mkdir(parents=True, exist_ok=True)
	roots = {'base': args.base_root.resolve(), 'candidate': args.candidate_root.resolve()}
	base_assessment_retired = base_has_retired_assessment(roots['base'])
	print(f'Adjacent base assessment retired: {base_assessment_retired}')
	print('Isolated adjacent-revision comparison; sums of per-case medians, not production measurements.')
	print('native-schema uses schema filtering only; no live parser, revision lookup, SMW database or strip insertion.')
	for opcache in (0, 1):
		results = {}
		for i, context in enumerate(CONTEXTS):
			# Alternate checkout order to reduce systematic runner drift.
			order = ('base', 'candidate') if (i + opcache) % 2 == 0 else ('candidate', 'base')
			for label in order:
				results[label, context] = run(roots[label], args.output, label, context,
					opcache, args.repeats, args.warmup, base_assessment_retired)
		envs = [{k: v for k, v in result['environment'].items() if k not in ('context', 'json_boundary', 'semantic_boundary')}
			for result in results.values()]
		if any(env != envs[0] for env in envs):
			raise ValueError('Benchmark environments differ')
		print(f'\nPHP {envs[0]["php"]}; OPcache={opcache}; {envs[0]["cases"]} cases')
		for context in CONTEXTS:
			before = results['base', context]['cases']
			after = results['candidate', context]['cases']
			compare(before, after, context)
			boundaries = ' -> '.join(results[label, context]['environment']['json_boundary'] for label in roots)
			semantic = ' -> '.join(results[label, context]['environment']['semantic_boundary'] for label in roots)
			report(before, after, f'base -> candidate / {context} (JSON: {boundaries}; SMW: {semantic})', args.repeats)
		print('PASS: exact adjacent-revision fingerprints in both native contexts.')



if __name__ == '__main__':
	main()
