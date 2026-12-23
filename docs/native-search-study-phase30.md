# Phase 30 — production HTTP comparison

## Scope and reproducibility

Measured on 2026-12-04, after coordinated Core #302 / Farm #389
deployment. The supplied phase-30C archive records these exact versions:

- Farm: fd44e39a370de0b98c23c18a01aaf873ca14e9cb
- Core gitlink: c82713796ceda0822b07505e3b108c65b5ec161e

Private evidence: wd-search-phase30c.O2ycXn.tar.gz
(SHA-256 dda633ec1087446bfb41e404ec69509d1767584faa15caae9605f1641383f232).
The archive contains benchmark.py (SHA-256
b39a552a01630f715b212afb7727768b557ac4756beaf84b8013c1f5b197ec00),
results.json, summary.json, HTML responses, the log and aggregate
semantic metrics. Keep these raw reports private. Hashes identify the
supplied evidence; they do not prove independently how it was collected.

Use the same anonymous ordinary first-page Special:Search GET with
profile=default, fulltext=1 and an explicit skin. Use the localized
French special-page title to avoid redirects. The native control adds
only wdbench=1, an otherwise unused parameter rejected by the panel's
request allowlist. Do not change production flags. Check final HTTPS
URL, domain, parameters, profile, form, ordered native main links and
estimated total, expected panel presence and selected debate witnesses.
The comparison establishes equality of the extracted native result
lists, not byte-identical HTML or all possible search behavior.

Five queries per language, both Vector 2022 and Minerva:

| FR | EN |
| --- | --- |
| eutha | basic inco |
| euthanasie | basic income |
| avortement | free wi |
| anonymat internet | freedom of speech |
| zqrvk670f (negative) | zqrvk670e (negative) |

One warm-up round (20 pairs), three measured rounds (60 pairs), serial
HTTP requests with 350 ms spacing, per-round seeded shuffle, alternating
which mode runs first for each query/skin. HTTP latency includes the full
HTML response, connection and transfer; no browser JS execution.
The timeout is a 30 s socket timeout, not a strict 30 s wall-clock cap.

Phase 30 initially stopped on the localized FR special-page URL.
Phase 30B corrected the URL check but stopped after nine successful
warm-up pairs on a native Minerva negative-control read timeout.
Phase 30C permits one warm-up retry on timeout, records measured failures
without retry, and stops on HTTP 429/503 or three consecutive failures.
Only phase 30C is included in the measured latency table.

## Functional outcome

All 20 warm-up pairs passed without retry. All 60 measured pairs were
attempted; 58 passed, including 47/48 positive and 11/12 negative pairs.
Every successful native/hybrid pair preserved the extracted native
result list and totals. No unexpected panel in negative controls, no
unexpected first debate or forbidden witness in a successful response.
For every query, the successful hybrid responses had identical ordered
debate and argument selections across skins and repetitions.

Eutha and free wi have zero native results but recover their intended
debate. Euthanasie has three debates (euthanasia, assisted suicide,
capital punishment), no longer the France-rightward-shift or abortion
debates. Avortement has the abortion debate only. Basic income has
basic income and capitalism, no longer sex education. Freedom of
speech has three debates, without sex education. The filter remains
deliberately narrower than the normal native list.

## Latency of completed valid pairs

All values in milliseconds. Percentiles use the recorded nearest-rank
P95 and ordinary median; paired delta = hybrid minus native for the
same successful pair. P95 for groups of 11–12 is their maximum.

| Sample | Pairs | Native mean | Hybrid mean | Native median | Hybrid median | Native P95 | Hybrid P95 | Mean delta | Median delta |
| --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| Positive | 47 | 1355.035 | 1456.214 | 940.482 | 1136.053 | 3210.577 | 3459.804 | 101.179 | 221.330 |
| Negative | 11 | 1300.819 | 1778.981 | 1008.822 | 1629.002 | 3947.954 | 2826.184 | 478.162 | 398.560 |

Positive mean overhead +7.47%; difference of marginal medians +20.79%;
neither is the median paired overhead. Hybrid is slower in 33/47 positive
pairs. Across all valid pairs, median paired overhead is 301.056 ms.
Positive pairs first running native (24) have mean delta -126.043 ms
and median 181.482 ms; pairs first running hybrid (23 valid of 24)
have mean delta 338.281 ms and median 319.849 ms.

| Positive subset | Valid pairs | Median paired delta |
| --- | ---: | ---: |
| FR Vector | 12 | 115.979 |
| FR Minerva | 12 | 464.928 |
| EN Vector | 12 | 464.431 |
| EN Minerva | 11 | 146.368 |

All 158 HTTP 200 responses across warm-up and measurement report
Cloudflare DYNAMIC and private, must-revalidate, max-age=0. That does
not control origin cache, network, competing load or different URLs.
The substantial order effect and negative-control overhead show
that these noisy HTTP deltas cannot isolate the PHP computation cost.
The repeated corpus and small subgroups do not establish population
latency, causality or a skin-specific performance difference.

## Failures (not included in latency table)

Measured native: 60/60 HTTP 200; hybrid: 58/60 HTTP 200.
Both hybrid read timeouts occurred in round 3, hybrid-first:

- FR Vector, zqrvk670f: 35198.311 ms elapsed to error;
  native response 1481.921 ms.
- EN Minerva, freedom of speech: 32421.208 ms elapsed to error;
  native response 1437.206 ms.

No other measured errors or skipped requests. Native also timed out
once during the earlier aborted phase 30B; do not pool these phases
or claim that hybrid caused (or could not have caused) either timeout.
Including elapsed time to error, rather than only completed responses,
yields mean time to response/error 1348.580 ms native and 2593.840 ms
hybrid across all 60 attempts. These are not successful-response
latency estimates, but illustrate why the conditional latency table
alone cannot establish acceptable tail behavior.

## Semantic service

Same daemon instance, 280.114 s measurement interval.
Aggregate counts are global and not per-request tracing.

| Metric | FR | EN |
| --- | ---: | ---: |
| Successful calls | 24 | 24 |
| Mean dispatch (ms) | 21.091 | 17.605 |
| Mean encoding (ms) | 15.629 | 15.575 |
| Mean scan (ms) | 5.421 | 1.988 |
| P95 dispatch bucket upper bound (ms) | 30 | 20 |

Zero busy, timeout or internal errors and zero transport errors.
The 48 successes match the number of positive hybrid attempts, but
there is no request-level attribution. All 48 performed encoding and
scanning. The shadow FIFO recorded 48 hits, reflecting repetition
inside the 300 s TTL; it is not an active inference/result cache and
does not estimate the ordinary visitor hit rate. The metrics contain
no evidence of E5 saturation during this run.

## Decision

Functional acceptance is satisfied for this corpus. Completed HTTP
pairs suggest modest average overhead, with substantial variability
and two failures requiring observation. No new algorithm, model,
index, cron, threshold or transport-timeout change is justified.
Retain the scoped hybrid panel and autocomplete, preserve native
fallback, and inspect origin HTTP/PHP/CirrusSearch and infrastructure
logs if long response times recur. Do not declare the latency or
reliability question definitively closed.
