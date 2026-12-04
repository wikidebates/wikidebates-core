"""Refresh existing public debate manifests without launching another encoder."""

import argparse
import fcntl
import json
import os
import stat
import subprocess
import tempfile
from pathlib import Path

from debate_index import load, plan, read_export, replace_file
from index import WIKIS
from storage import private_directory


def current_rows(directory, wiki):
	snapshot = load(directory / f'{wiki}.sqlite3', wiki)
	return {pid: entry[:3] for pid, entry in snapshot.entries.items()}


def prepare(directory, wiki, path):
	raw, target, _ = read_export(path, wiki)
	old = current_rows(directory, wiki)
	changed = plan(old, target)
	manifest = directory / f'{wiki}.json'
	try:
		_, previous, _ = read_export(manifest, wiki)
	except FileNotFoundError:
		previous = None
	report = {
		'wiki': wiki, 'current': len(old), 'target': len(target),
		'changed': len(changed), 'added': len(target.keys() - old.keys()),
		'removed': len(old.keys() - target.keys()),
		'revision_only': sum(pid in old and old[pid][1:] == target[pid][1:] for pid in changed),
		'needs_publish': previous != target,
		'snapshot_matches_target': old == target,
	}
	return raw, report


def refresh(base, mw, php, publish):
	directory = private_directory(base / 'state/debates')
	source = Path(__file__).resolve().parent
	with tempfile.TemporaryDirectory(prefix='debate-export.', dir=base / 'state') as tmp:
		work = Path(tmp)
		prepared = {}
		for wiki in WIKIS:
			path = work / f'{wiki}.json'
			subprocess.run([php, 'maintenance/run.php',
				str(source.parent / 'maintenance/ExportNativeSearchDebates.php'),
				f'--wiki={wiki}', f'--output={path}'],
				cwd=mw, env=dict(os.environ, MW_INSTALL_PATH=str(mw)), check=True, timeout=120)
			prepared[wiki] = prepare(directory, wiki, path)
		# Validate both before publishing either. Each individual manifest
		# is atomic; the two wikis are not a single filesystem transaction.
		for wiki, (raw, report) in prepared.items():
			published = publish and report['needs_publish']
			if published:
				replace_file(directory / f'{wiki}.json', lambda path: Path(path).write_bytes(raw))
			print(json.dumps(report | {'published': published}), flush=True)


def check(base):
	directory = private_directory(base / 'state/debates')
	ready = True
	for wiki in WIKIS:
		_, report = prepare(directory, wiki, directory / f'{wiki}.json')
		ready = ready and report['snapshot_matches_target']
		print(json.dumps(report), flush=True)
	return 0 if ready else 1


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--base', type=Path, default=Path(os.environ.get(
		'WD_SEMANTIC_BASE', str(Path.home() / 'wikidebates-semantic'))))
	parser.add_argument('--mw', type=Path, default=Path(os.environ.get(
		'MW_INSTALL_PATH', str(Path.home() / 'www/farm.wikidebates.org/w'))))
	parser.add_argument('--php', default=os.environ.get('WD_SEMANTIC_PHP', 'php'))
	mode = parser.add_mutually_exclusive_group(required=True)
	mode.add_argument('--preview', action='store_true')
	mode.add_argument('--publish', action='store_true')
	mode.add_argument('--check', action='store_true')
	args = parser.parse_args()
	os.umask(0o077)
	base = args.base.resolve(strict=True)
	state = private_directory(base / 'state')
	if not (state / 'index.sqlite3').is_file():
		raise RuntimeError('existing argument index required')
	# Share the existing argument export lock. Never overlap the two jobs.
	fd = os.open(state / 'export.lock', os.O_CREAT | os.O_RDWR | os.O_NOFOLLOW, 0o600)
	try:
		info = os.fstat(fd)
		if not stat.S_ISREG(info.st_mode) or info.st_uid != os.getuid() or info.st_mode & 0o077:
			raise RuntimeError('unexpected export lock')
		try:
			fcntl.flock(fd, fcntl.LOCK_EX | fcntl.LOCK_NB)
		except BlockingIOError:
			print(json.dumps({'skipped': 'another export is running'}), flush=True)
			return 75
		if args.check:
			return check(base)
		refresh(base, args.mw.resolve(strict=True), args.php, args.publish)
		return 0
	finally:
		os.close(fd)


if __name__ == '__main__':
	raise SystemExit(main())
