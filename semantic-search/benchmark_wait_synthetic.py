"""Compare opt-in waits over private temporary sockets with a synthetic encoder.

No real model, index, production socket, MediaWiki or cron is accessed.
"""

import argparse
import json
import os
import tempfile
import threading
import time
from pathlib import Path

from benchmark import report
from benchmark_contention import grouped, workers
from test_inference_wait import make_server


def main():
	parser = argparse.ArgumentParser(description=__doc__)
	parser.add_argument('--php', default='php')
	parser.add_argument('--output', type=Path, required=True)
	args = parser.parse_args()
	os.umask(0o077)
	with args.output.open('x') as out:
		for work_ms in (25, 35):
			for wait_ms in (0, 40, 80):
				def encode(title):
					time.sleep(work_ms / 1000)
					return title

				with tempfile.TemporaryDirectory(prefix='wd-wait-') as tmp:
					path = Path(tmp) / 'test.sock'
					with make_server(path, wait_ms, encode) as server:
						thread = threading.Thread(target=server.serve_forever,
							kwargs={'poll_interval': 0.01})
						thread.start()
						try:
							for concurrency in (1, 2, 4):
								rows, seconds = workers(args.php, path, concurrency,
									24 // concurrency, 250, 'mixed', 0)
								if not rows:
									raise RuntimeError('no results')
								result = {
									'synthetic': True,
									'work_ms': work_ms, 'wait_ms': wait_ms,
									'workers': concurrency, 'expected_requests': 24,
									**report(rows, seconds),
									'by_action': grouped(rows, seconds, 'action'),
									'rows': rows,
								}
								out.write(json.dumps(result, allow_nan=False) + '\n')
								out.flush()
								print(json.dumps({key: value for key, value in result.items()
									if key not in ('rows', 'by_action')}, allow_nan=False), flush=True)
								if len(rows) != 24 or any(row['status'] not in ('ok', 'busy') for row in rows):
									raise RuntimeError('synthetic transport failed')
								if concurrency == 1 and any(row['status'] != 'ok' for row in rows):
									raise RuntimeError('unexpected refusal in serial control')
						finally:
							server.shutdown()
							thread.join()


if __name__ == '__main__':
	main()
