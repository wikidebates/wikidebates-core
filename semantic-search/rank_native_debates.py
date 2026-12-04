#!/usr/bin/env python3
"""Offline debate ranking: experimental policies, not used by the live site."""
import argparse
import json
import math
import re
import unicodedata
from collections import defaultdict
from pathlib import Path

SEMANTIC = ('query-title', 'passage-title', 'passage-metadata')
FLOORS = {'fr': (.85, .82, .82), 'en': (.83, .81, .81)}
STOP = {
	'fr': set('a au aux avec ce ces cet cette d dans de des du elle elles en est et eux faut il ils j l la le les leur lui m ne nous on ou par pas peut pour qu que qui s se son sur t un une vont vous y'.split()),
	'en': set('a an and are as at be been by can could do does for from had has have how i in is it its may not of on or our should than that the their them there they this to was we were what when where which who will with would you your'.split()),
}


def tokens(text):
	text = unicodedata.normalize('NFKD', text.casefold())
	text = ''.join(c for c in text if not unicodedata.combining(c))
	return re.findall(r'[^\W_]+', text, flags=re.UNICODE)


def one_edit(a, b):
	# For completed words only. Adjacent transposition counts as one error.
	if not a.isalpha() or not b.isalpha() or min(len(a), len(b)) < 5 or max(len(a), len(b)) > 48 or abs(len(a)-len(b)) > 1:
		return False
	if len(a) == len(b):
		diff = [i for i, (x, y) in enumerate(zip(a, b)) if x != y]
		return len(diff) == 1 or (len(diff) == 2 and diff[1] == diff[0] + 1 and a[diff[0]] == b[diff[1]] and a[diff[1]] == b[diff[0]])
	if len(a) > len(b):
		a, b = b, a
	return any(b[:i] + b[i+1:] == a for i in range(len(b)))


def phrase_match(q, title, *, prefix=False):
	if not q or len(q) > len(title):
		return False
	for offset in range(len(title) - len(q) + 1):
		part = title[offset:offset+len(q)]
		if part[:-1] == q[:-1] and (part[-1] == q[-1] or (prefix and len(q[-1]) >= 2 and part[-1].startswith(q[-1]))):
			return True
	return False


def title_evidence(query, title, wiki):
	q, t = tokens(query), tokens(title)
	if q and q == t:
		return 3
	if phrase_match(q, t):
		return 2
	words = list(dict.fromkeys(w for w in q if len(w) >= 2 and w not in STOP[wiki]))
	if not words:
		return 0
	matched = sum(any(w == v or one_edit(w, v) for v in t) for w in words)
	return int(matched == len(words))


def complete_debates(query, pages, limit=5):
	"""Independent title/alias completion. No semantic scores or broad OR query."""
	q = tokens(query)
	if not q or len(''.join(q)) < 2:
		return []
	matches = []
	for page in pages:
		t = tokens(page['title'])
		aliases = [tokens(s) for s in page.get('aliases', [])]
		if q == t or q in aliases:
			tier = 4
		elif phrase_match(q, t):
			tier = 3
		elif phrase_match(q, t, prefix=True):
			tier = 2
		elif any(phrase_match(q, a, prefix=True) for a in aliases):
			tier = 1
		else:
			continue
		matches.append((-tier, len(t), len(page['title']), page['page_id'], page))
	return [v[-1] for v in sorted(matches, key=lambda x: x[:-1])[:limit]]


def rank_debates(query, wiki, lexical, semantic, limit=10):
	"""Rank verified debate candidates. Keep native hits; gate additional hits.

	Native results may be content matches that title-only evidence cannot judge.
	The new sources may add candidates with complete title-word coverage or
	corroborating high semantic ranks. No forced number of results.
	"""
	if wiki not in FLOORS or not 1 <= limit <= 30:
		raise ValueError('unsupported wiki or limit')
	by_id = {}
	ranks = defaultdict(dict)
	scores = defaultdict(dict)
	for name, items in [('native', lexical.get('native-debate', [])), ('relaxed', lexical.get('relaxed-debate', [])), *((m, semantic.get(m, [])) for m in SEMANTIC)]:
		for rank, item in enumerate(items[:30], 1):
			pid, title = item['page_id'], item['title']
			if type(pid) is not int or pid <= 0 or not isinstance(title, str) or not title:
				raise ValueError('invalid candidate')
			if pid in ranks and name in ranks[pid]:
				continue
			if pid in by_id and by_id[pid]['title'] != title:
				raise ValueError('inconsistent title for page ID')
			by_id[pid] = {'page_id': pid, 'title': title}
			ranks[pid][name] = rank
			if name in SEMANTIC:
				score = item['score']
				if type(score) not in (int, float) or not math.isfinite(score) or not -1 <= score <= 1:
					raise ValueError('invalid semantic score')
				scores[pid][name] = score
	result = []
	for pid, item in by_id.items():
		r = ranks[pid]
		s = scores[pid]
		title = title_evidence(query, item['title'], wiki)
		# Three related encodings are not independent models; cap their total
		# influence and require corroboration, not an unconditional RRF union.
		strong = {m for m, floor in zip(SEMANTIC, FLOORS[wiki]) if r.get(m, 99) <= 5 and s.get(m, -1) >= floor}
		semantic_ok = 'passage-metadata' in strong and bool(strong.intersection(SEMANTIC[:2])) and any(r[m] <= 2 for m in strong)
		if 'native' not in r and not title and not semantic_ok:
			continue
		lex = sum(weight/(10+r[m]) for m, weight in [('native', 1.0), ('relaxed', .25)] if m in r)
		sem = sum(.75/(10+r[m]) for m, floor in zip(SEMANTIC, FLOORS[wiki]) if m in r and s[m] >= floor)
		# Exact whole title, contiguous query phrase, and complete word coverage
		# remain ahead of candidates with no title evidence.
		unanimous = len(strong) == 3 and all(r[m] == 1 for m in SEMANTIC)
		result.append((title, int(unanimous), int(semantic_ok), lex+sem, r.get('native', 99), pid, item))
	return [v[-1] for v in sorted(result, key=lambda x: (-x[0], -x[1], -x[2], -x[3], x[4], x[5]))[:limit]]


def main():
	p = argparse.ArgumentParser(description=__doc__)
	p.add_argument('report', type=Path)
	a = p.parse_args()
	report = json.loads(a.report.read_text(encoding='utf-8'))
	if report.get('complete') is not True:
		p.error('complete benchmark required')
	wiki = report['wiki']
	for row in report['rows']:
		items = rank_debates(row['query'], wiki, row['lexical'], row['semantic'])
		print(row['id'], row['query'], ' | '.join(i['title'] for i in items[:3]) or '(none)')


if __name__ == '__main__':
	main()
