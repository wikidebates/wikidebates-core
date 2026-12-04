# Phase 31 — final engineering decision and operational handoff

The scoped search improvement study is complete through production
functional validation and the initial HTTP comparison. This is not
a claim of exhaustive relevance or a production latency SLA.
See [phase 30](native-search-study-phase30.md) for measurements,
including two HTTP read timeouts.

## Selected architecture

- MediaWiki 1.43 / PHP 8.4 with CirrusSearch as the native engine.
  Do not replace native search or change exact navigation, redirects,
  namespace profiles, operators, pagination or native results.
- Grouped autocomplete: independent verified cached debate title/alias
  catalogue plus native argument completion. No E5 call. Phase 29A
  conservatively filters fuzzy padding only when at least three
  selected canonical arguments have literal title/verified alias
  evidence. Retain the native order and typo fallback.
- Ordinary first-page full search: supplementary debates/arguments
  panel, verified current public pages, fast-memo classification,
  reference debate fusion and V2 argument ranking (no V1 parent
  bonus). Combine lexical and semantic candidates. Defer the optional
  debate OR search, but restore it on failure or empty ranked output.
  Recover empty debate groups using strict title/alias prefixes.
  Phase 29C focuses secondary native-only debate suggestions only
  with the tested strong anchor and complete verified semantic
  evidence. Preserve order and do not refill.
- Reuse the single local E5 encoder and existing NumPy index scan,
  separate argument title and debate representation snapshots,
  one bounded semantic request when eligible. Preserve the 150 ms
  PHP transport budget and the validated 80 ms daemon admission wait.
  Do not activate a persistent semantic result cache from the
  repeated-query shadow statistics.
- Keep existing permissions and primary revision/content checks.
  Do not substitute category-only classification, remove stale
  candidate checks, or modify duplicate detection. No body-chunk
  index, HNSW migration or new encoder is required for this release.
- Preserve the existing export schedules (arguments every ten minutes,
  debates at minute 5 modulo 10) and shared export lock. The study
  does not alter the daemon launch command, cron or production state.

## Evidence and retained decisions

| Phase | Result / decision |
| --- | --- |
| 1–25 | Baseline, candidate ranking and optimization; phase 24 passed 160 live prefix-rescue pairs; 5 useful empty debate groups recovered; pooled warmed CLI mean 77.662 ms, P95 116.402 ms. |
| 26–27 | SMW default namespace mismatch caused missing implicit-profile panel. Explicitly exclude property and concept namespaces from ordinary search defaults in local configuration. 6/6 post-fix checks. |
| 28 | 33/33 functional HTTP/API checks; ordinary hybrid results consistent across both skins. |
| 29A | 88-query completion replay, only 2 useful changes; Core #301 / Farm #388 deployed and verified. |
| 29B/C | 24 targeted captures and 160 reused historical captures. 15 secondary debate occurrences removed on 9/160 historical queries; first result preserved. Core #302 / Farm #389 deployed. |
| 30 | 20/20 warm-up pairs, 58/60 measured HTTP pairs; 48/48 aggregate semantic successes. See the separate timeout and latency analysis. |

Keep the earlier phase documents and experimental maintenance scripts
as evidence. The final deployed decision is narrower than some earlier
experiments; the phase documents' earlier opt-in and provisional
statements reflect the historical state. Corpus reuse, title-based
relevance judgments and overlapping witnesses limit generalization.
Do not repeatedly tune thresholds on those same cases.

## Configuration and safe rollback

The extension manifest keeps search feature flags off by default.
Production uses local explicit opt-in; do not overwrite local settings
or secrets with this documentation. The namespace correction is:

```php
$wgNamespacesToBeSearchedDefault[102] = false;
$wgNamespacesToBeSearchedDefault[108] = false;
```

Apply in the common local configuration so SMW's additive defaults
do not restore the property and concept namespaces. Users may still
select them explicitly in advanced search.

For a reversible incident response, disable only the supplementary
full-search panel in local configuration:

```php
$wgWikidebatesNativeSearchResultsEnabled = false;
```

This preserves native search, autocomplete and the existing duplicate
service. If grouped autocomplete itself needs to be disabled, also
set `$wgWikidebatesNativeSearchEnabled = false;` after verifying the
effective skin configuration. Re-test ordinary, exact-title and
advanced search after any local change. Do not stop or restart E5
just to remove the supplementary panel.

Continue using protected coordinated Core/Farm deployments and exact
gitlinks. A documentation commit does not require re-encoding,
database schema updates or a service restart.

## Remaining operational checks

Keep hybrid search enabled for its demonstrated functional benefit,
subject to observing the HTTP timeout issue. Use aggregate metrics
deltas from the same daemon instance, not cumulative counters or
shadow-cache hits as evidence of reliability. Preserve the distinction
between HTTP errors, PHP transport failures and daemon errors. If
timeouts recur, correlate timestamps from HTTP, PHP-FPM and search
backend logs, collect server-side stage timings in a bounded diagnostic,
and compare native and hybrid under matched conditions. Do not publish
visitor queries, private logs, socket credentials or raw HTML.

No new ranking or performance experiment is warranted on the same
corpus now. If a new relevance problem justifies changes, use a fresh,
balanced bilingual corpus with graded judgments, including coverage
of useful secondary debates and advanced/negative controls. Production
browser interaction and real-user latency remain useful observations;
the phase-30 benchmark did not measure them.

No automatic production configuration or deployment change is part
of this documentation-only handoff.
