"""Frozen native renderer fingerprints and timing sample integrity checks."""
import hashlib
import json
from pathlib import Path

MODES = ('optimized',)
FIXTURE = Path(__file__).with_name('fixtures') / 'smw-retirement-contract.json'


def verify_frozen(rows):
	expected = json.loads(FIXTURE.read_text(encoding='utf-8'))
	if expected['format'] != 1 or expected['reference_commit'] != 'd0390e2a3e5ea7b1aec65f886882b28d0414ddcc':
		raise ValueError('Unexpected native baseline provenance')
	if len(rows) != expected['native_count'] or any(set(row) != set(MODES) for row in rows.values()):
		raise ValueError('Native corpus changed')
	entries = list(rows.items())
	blocks = [hashlib.sha256(json.dumps(entries[i:i + 10], ensure_ascii=False,
		sort_keys=True, separators=(',', ':'), allow_nan=False).encode('utf-8')).hexdigest()
		for i in range(0, len(entries), 10)]
	if blocks != expected['native_blocks']:
		raise ValueError('Native renderer output or effects changed')


def check_sample_counts(row):
	for sample in row['samples']:
		if sample['semantic_read_calls'] != len(row['ask_queries']):
			raise ValueError('Timed semantic read count differs from the untimed trace')
