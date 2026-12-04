#!/usr/bin/env python3
"""Anonymous HTTP search baseline; no edits, cookies, or semantic daemon calls."""

import argparse
import json
import math
import os
import tempfile
import time
from collections import defaultdict
from pathlib import Path
from urllib.error import HTTPError, URLError
from urllib.parse import urlencode, urlsplit
from urllib.request import Request, urlopen

MODES = ('rest-title', 'action-prefix', 'action-text', 'rest-page')

# Exploratory queries, not relevance judgments or verified existing page titles.
SEEDS = {
	'fr': {
		'prefix': ['nucl', 'intelligence art', 'revenu uni', 'végan', 'libre ar'],
		'keyword': ['nucléaire', 'laïcité', 'immigration', 'éducation', 'abolition de la peine de mort'],
		'question': ['Faut-il interdire les voitures en ville ?', 'Les robots vont-ils supprimer des emplois ?', 'Peut-on vivre sans travailler ?', 'Les animaux souffrent-ils ?', 'La démocratie est-elle le meilleur régime ?'],
		'paraphrase': ['des sociétés sans croyances religieuses', 'la richesse se répartit mal', 'l’énergie du vent est intermittente', 'des machines remplacent les salariés', 'les enfants apprennent à leur rythme'],
		'orthography': ['nucleaire', 'laicite', 'inteligence artificielle', 'immigraton', 'rechauffement climatique'],
		'name': ['Marx', 'Platon', 'Gandhi', 'ONU', 'Union européenne'],
		'negative': ['zzwdprobe987xyz', 'qzxvbn introuvable'],
	},
	'en': {
		'prefix': ['nucl', 'artificial int', 'basic inc', 'vegan', 'free wi'],
		'keyword': ['nuclear power', 'secularism', 'immigration', 'education', 'death penalty'],
		'question': ['Should cars be banned in cities?', 'Will robots take our jobs?', 'Can we live without working?', 'Do animals suffer?', 'Is democracy the best system?'],
		'paraphrase': ['societies without religious beliefs', 'wealth is distributed unequally', 'wind power is intermittent', 'machines replace workers', 'children learn at their own pace'],
		'orthography': ['nucelar power', 'artifical intelligence', 'immigraton', 'climat change', 'democrazy'],
		'name': ['Marx', 'Plato', 'Gandhi', 'UN', 'European Union'],
		'negative': ['zzwdprobe987xyz', 'qzxvbn nonexistent'],
	},
}


def cases_for(lang):
	return [{'id': f'{lang}-{kind}-{i + 1}', 'kind': kind, 'query': query}
		for kind, queries in SEEDS[lang].items() for i, query in enumerate(queries)]


def endpoint(base, mode, query, limit):
	if mode.startswith('rest-'):
		return base + '/rest.php/v1/search/' + mode[5:] + '?' + urlencode({'q': query, 'limit': limit})
	params = {'action': 'query', 'format': 'json', 'formatversion': 2}
	if mode == 'action-prefix':
		params.update(list='prefixsearch', pssearch=query, pslimit=limit, psnamespace=0)
	elif mode == 'action-text':
		params.update(list='search', srsearch=query, srlimit=limit, srnamespace=0, srwhat='text', srprop='')
	else:
		raise ValueError('unknown mode')
	return base + '/api.php?' + urlencode(params)


def parse_items(mode, payload):
	if not isinstance(payload, dict) or 'error' in payload:
		raise ValueError('API error or invalid response')
	if mode.startswith('rest-'):
		items = payload['pages']
		id_key = 'id'
	else:
		items = payload['query']['prefixsearch' if mode == 'action-prefix' else 'search']
		id_key = 'pageid'
	if not isinstance(items, list):
		raise ValueError('invalid result list')
	result = []
	for item in items:
		pid, title = item[id_key], item['title']
		if type(pid) is not int or pid <= 0 or not isinstance(title, str) or not title:
			raise ValueError('invalid page identity')
		result.append({'page_id': pid, 'title': title})
	return result


def fetch(mode, url, timeout):
	started = time.perf_counter()
	row = {'ok': False, 'items': []}
	try:
		request = Request(url, headers={'User-Agent': 'WikidebatesNativeSearchAudit/1.0', 'Accept': 'application/json'})
		with urlopen(request, timeout=timeout) as response:
			row.update(http_status=response.status, age=response.headers.get('Age'),
				cache_control=response.headers.get('Cache-Control'))
			body = response.read(2_000_001)
			if len(body) > 2_000_000:
				raise ValueError('oversized response')
		row.update(ok=True, items=parse_items(mode, json.loads(body)))
	except HTTPError as exc:
		row.update(http_status=exc.code, error='HTTPError')
	except (URLError, TimeoutError, OSError, ValueError, KeyError, TypeError) as exc:
		row['error'] = type(exc).__name__
	row['ms'] = round((time.perf_counter() - started) * 1000, 3)
	return row


def stats(rows):
	good = [row for row in rows if row['ok']]
	times = sorted(row['ms'] for row in good)
	return {'n': len(rows), 'ok': len(good), 'errors': len(rows) - len(good),
		'empty': sum(not row['items'] for row in good),
		'median_ms': times[math.ceil(len(times) * .5) - 1] if times else None,
		'p95_ms': times[math.ceil(len(times) * .95) - 1] if times else None}


def summarize(rows):
	groups = defaultdict(list)
	for row in rows:
		groups[(row['wiki'], row['mode'])].append(row)
	return {wiki: {mode: stats(groups[(wiki, mode)]) for mode in MODES
		if (wiki, mode) in groups} for wiki in sorted({row['wiki'] for row in rows})}


def write_report(path, report):
	# Publish atomically without overwriting an earlier measurement.
	fd, temp = tempfile.mkstemp(prefix='.native-search-', dir=path.parent)
	try:
		with os.fdopen(fd, 'w', encoding='utf-8') as stream:
			json.dump(report, stream, ensure_ascii=False, indent='\t', allow_nan=False)
			stream.write('\n')
		os.link(temp, path)
	finally:
		os.unlink(temp)


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--wiki', choices=['fr', 'en', 'both'], default='both')
	parser.add_argument('--output', type=Path, required=True)
	parser.add_argument('--rounds', type=int, choices=range(1, 4), default=2)
	parser.add_argument('--limit', type=int, choices=range(1, 21), default=10)
	parser.add_argument('--delay', type=float, default=.35)
	parser.add_argument('--timeout', type=float, default=10)
	parser.add_argument('--base-fr', default='https://fr.wikidebates.org/w')
	parser.add_argument('--base-en', default='https://en.wikidebates.org/w')
	args = parser.parse_args()
	if not (.2 <= args.delay <= 10 and 1 <= args.timeout <= 60):
		parser.error('delay must be .2..10 s and timeout 1..60 s')
	if args.output.exists() or args.output.is_symlink():
		parser.error('output already exists')
	bases = {'fr': args.base_fr.rstrip('/'), 'en': args.base_en.rstrip('/')}
	for base in bases.values():
		parts = urlsplit(base)
		if parts.scheme not in ('http', 'https') or not parts.hostname or parts.username or parts.password or parts.query or parts.fragment:
			parser.error('bases must be HTTP(S) script paths without credentials, query, or fragment')
	wikis = ['fr', 'en'] if args.wiki == 'both' else [args.wiki]
	rows = []
	started = time.time()
	for wiki in wikis:
		cases = cases_for(wiki)
		for round_no in range(args.rounds):
			for i, case in enumerate(cases):
				# Rotate order to avoid favoring the same endpoint with a warm cache.
				shift = (i + round_no) % len(MODES)
				for mode in MODES[shift:] + MODES[:shift]:
					row = fetch(mode, endpoint(bases[wiki], mode, case['query'], args.limit), args.timeout)
					rows.append({'wiki': wiki, 'round': round_no + 1, 'mode': mode, **case, **row})
					time.sleep(args.delay)
					if row.get('http_status') in (429, 503) or sum(not r['ok'] for r in rows[-8:]) == 8:
						write_report(args.output, {'complete': False, 'summary': summarize(rows), 'rows': rows})
						raise SystemExit('Stopped after overload or eight consecutive failures; partial report saved.')
			print(f'{wiki}: round {round_no + 1}/{args.rounds}', flush=True)
	report = {'complete': True, 'started_unix': started, 'rounds': args.rounds,
		'limit': args.limit, 'delay_s': args.delay, 'summary': summarize(rows), 'rows': rows}
	write_report(args.output, report)
	print(json.dumps(report['summary'], ensure_ascii=False))


if __name__ == '__main__':
	main()
