#!/usr/bin/env python3
"""Reproduce the exact assessment retirement fingerprints from the #354 artifact."""
import hashlib
import json
from pathlib import Path
import re
import sys
import zipfile

from fullstack_contract import digest, html_contract

EXPECTED = 'c2157ccdbaef95d6b648da48fb78c4e06659a4094a90f60128c0f4927ecf758d'
SECTION = re.compile(
	r'<h2 class="navigation-not-searchable noprint wk-icon-before wk-icon-selfeval">'
	r'<span class="mw-headline" id="([^"]+)">[^<]*</span></h2>'
	r'<div class="boite-info navigation-not-searchable noprint">(?:(?!<h2\b).)*?'
	r'<div class="wk-btn wk-auto-id mw-ui-button navigation-not-searchable"[^>]*>.*?</a></div></div>',
	re.S,
)

def project(raw):
	assert hashlib.sha256(raw).hexdigest() == EXPECTED
	out = {}
	for row in json.loads(raw):
		html = row['variants']['optimized']['html']
		count = html.count('wk-auto-id')
		if not count:
			continue
		found = list(SECTION.finditer(html))
		assert len(found) == count
		removed = SECTION.sub('', html)
		numbers = []
		for section in found:
			pattern = (r'<li class="toclevel-1"><a href="#' + re.escape(section.group(1)) +
				r'"><span class="tocnumber">(\d+)</span> <span class="toctext">[^<]*</span></a></li>\n')
			match = re.search(pattern, removed)
			assert match
			numbers.append(int(match[1]))
			removed = re.sub(pattern, '', removed, count=1)
		def shift(match):
			number = int(match[1])
			return '<span class="tocnumber">' + str(number - sum(n < number for n in numbers)) + match[2] + '</span>'
		removed = re.sub(r'<span class="tocnumber">(\d+)((?:\.\d+)*)</span>', shift, removed)
		assert 'wk-auto-id' not in removed and 'wk-icon-selfeval' not in removed
		out[row['name']] = [digest(html_contract(html, row['subject_id'])),
			digest(html_contract(removed, row['subject_id']))]
	assert len(out) == 42
	return out

if __name__ == '__main__':
	with zipfile.ZipFile(sys.argv[1]) as archive:
		projected = project(archive.read('native-renders.json'))
	fixture = Path(__file__).resolve().parents[1] / 'fixtures' / 'assessment-retirement-contract.json'
	assert projected == json.loads(fixture.read_text(encoding='utf-8'))['html']
	print('PASS: 42 assessment-retirement fingerprints reproduced from successful #354 artifact')
