# Phase 17 — bounded inference admission

The phase 16 live pilot (PHP 8.4.28) completed all five profiles.
There were 90 successful calls and 30 immediate busy responses out of
120 measured calls, plus four successful preflight calls. Serial
argument and combined median latencies were 24.464 and 25.681 ms,
respectively (different query texts). Both serial and two-client
40 ms staggered profiles were 24/24 successful. Synchronized two- and
four-client bursts were 12/24 and 6/24 successful. The instance stayed
the same, there were no transport errors or timeouts, and RSS increased
by only 600 KiB. These are small artificial bursts, not a production
failure-rate estimate. The simulated cache saw all 30 busy calls as
hits because the test repeated a tiny corpus; it does not establish
a production cache hit rate.

The private service currently fails fast whenever its one inference
lock is held. Keep the existing model, argument/debate indexes, PHP
client, ranking and shadow cache. Add an explicitly opt-in wait on
the same lock; do not introduce a second encoder or unbounded queue.

- 0 ms (default): existing nonblocking admission.
- 40 or 80 ms: only after nonblocking acquisition fails, wait for the
  configured bound and at most the estimated remaining PHP budget
  minus 50 ms. The estimate is based on server handler time, not the
  client's actual connection start. There is no guarantee of meeting
  the PHP 150 ms deadline, and the 50 ms reserve is not a hard bound
  on encoder execution time.
- The four existing connection slots limit the number of admitted
  requests; the lock still serializes inference and background
  reconciliation. No FIFO or duplicate-specific priority is promised.
  Health may be refused if all transport slots are occupied.
- The option applies to search, native-search and debate-search.
  Refusal still returns busy; no automatic retry.
- The startup option is WD_SEMANTIC_INFERENCE_WAIT_MS=40 or 80; leave
  unset/0 to preserve the default. Do not edit the live cron in this
  phase.

Run the unit suite and the bounded synthetic comparison from a separate
checkout:

	cd semantic-search
	OPENBLAS_NUM_THREADS=1 python -m unittest discover -v
	python benchmark_wait_synthetic.py --php php --output /private/new-report.jsonl

The synthetic encoder sleeps 25 or 35 ms with tiny fixed index results.
The actual PHP client and Unix transport are used, but there is no
real E5 model, MediaWiki, real index, or production socket access.
Compare status counts and successful latencies, not all-response
medians. This can validate synchronization and illustrate tradeoffs,
not measure production throughput. The experiment must next be
measured with real E5 in a controlled, reversible live pilot (one
instance at a time; do not duplicate the ~1.5 GiB resident model
without checking resources). Keep the 150 ms PHP deadline, check both
actions separately, and include less repetitive queries and
reconciliation interference before making a deployment decision.
