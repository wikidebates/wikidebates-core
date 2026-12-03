"""Bounded in-memory counters for the private semantic search socket.

No raw titles, identifiers, vectors or individual timings are exported.
The optional shadow FIFO estimates reuse without skipping any inference.
"""

import bisect
import hashlib
import hmac
import os
import threading
import time
from collections import OrderedDict

from index import WIKIS

BOUNDS_MS = (1, 2, 5, 10, 20, 30, 40, 50, 75, 100, 150, 200, 350, 500, 1000)
STATUSES = ('ok', 'busy', 'timeout', 'internal_error')
TRANSPORT = ('connection_busy', 'invalid_request', 'handler_timeout',
	'handler_error', 'send_error', 'send_deadline')
SHADOW_TTL = 300
SHADOW_CAPACITY = 1024


class Histogram:
	def __init__(self):
		self.counts = [0] * (len(BOUNDS_MS) + 1)
		self.total_ms = 0.0
		self.max_ms = 0.0

	def add(self, seconds):
		ms = max(0.0, seconds * 1000)
		self.counts[bisect.bisect_left(BOUNDS_MS, ms)] += 1
		self.total_ms += ms
		self.max_ms = max(self.max_ms, ms)

	def snapshot(self):
		return {'counts': self.counts.copy(), 'n': sum(self.counts),
			'sum_ms': round(self.total_ms, 3), 'max_ms': round(self.max_ms, 3)}


class Metrics:
	def __init__(self, shadow=False, clock=time.monotonic):
		self.clock = clock
		self.started = clock()
		self.instance_id = os.urandom(16).hex()
		self.lock = threading.Lock()
		self.secret = os.urandom(32) if shadow else None
		self.transport = dict.fromkeys(TRANSPORT, 0)
		self.wikis = {wiki: {
			'statuses': dict.fromkeys(STATUSES, 0),
			'dispatch': {status: Histogram() for status in STATUSES},
			'encode': Histogram(), 'scan': Histogram(),
			'shadow': dict.fromkeys(('hits', 'misses', 'busy_hits', 'evictions', 'expired'), 0),
			'keys': OrderedDict(),
		} for wiki in WIKIS}

	def transport_event(self, event):
		with self.lock:
			self.transport[event] += 1

	def _expire(self, data, now):
		keys = data['keys']
		while keys and next(iter(keys.values())) <= now:
			keys.popitem(last=False)
			data['shadow']['expired'] += 1

	def begin(self, wiki, title):
		if self.secret is None:
			return None, False
		key = hmac.digest(self.secret, title.encode('utf-8'), hashlib.sha256)
		with self.lock:
			data = self.wikis[wiki]
			self._expire(data, self.clock())
			return key, key in data['keys']

	def finish(self, wiki, probe, status, elapsed, encode=None, scan=None):
		key, hit = probe
		with self.lock:
			data = self.wikis[wiki]
			data['statuses'][status] += 1
			data['dispatch'][status].add(elapsed)
			if encode is not None:
				data['encode'].add(encode)
			if scan is not None:
				data['scan'].add(scan)
			if key is None:
				return
			stats = data['shadow']
			stats['hits' if hit else 'misses'] += 1
			if hit and status == 'busy':
				stats['busy_hits'] += 1
			now = self.clock()
			self._expire(data, now)
			keys = data['keys']
			# Simulate fixed expiry from a successful miss, not sliding expiry
			# from hits. Never populate on a failed or refused search.
			if not hit and status == 'ok' and key not in keys:
				if len(keys) >= SHADOW_CAPACITY:
					keys.popitem(last=False)
					stats['evictions'] += 1
				keys[key] = now + SHADOW_TTL

	def snapshot(self):
		with self.lock:
			now = self.clock()
			wikis = {}
			for wiki, data in self.wikis.items():
				self._expire(data, now)
				wikis[wiki] = {
					'statuses': data['statuses'].copy(),
					'dispatch': {status: hist.snapshot() for status, hist in data['dispatch'].items()},
					'encode': data['encode'].snapshot(), 'scan': data['scan'].snapshot(),
					'shadow': data['shadow'].copy() | {'entries': len(data['keys'])},
				}
			return {
				'instance_id': self.instance_id,
				'uptime_s': round(now - self.started, 3),
				'bucket_upper_ms': list(BOUNDS_MS),
				'transport': self.transport.copy(), 'wikis': wikis,
				'shadow_enabled': self.secret is not None,
				'shadow_ttl_s': SHADOW_TTL, 'shadow_capacity_per_wiki': SHADOW_CAPACITY,
			}
