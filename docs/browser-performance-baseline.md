# Reproducible browser performance baseline

Use the existing explicit, bounded anonymous probe. It does not change application
startup, prefetch, cache configuration or production data.

```sh
npm ci --prefix tests --ignore-scripts
node tests/node_modules/playwright-core/cli.js install chromium
node --test tests/js/page-performance-probe.test.cjs
node maintenance/probePagePerformance.cjs --url=https://fr.wikidebates.org/wiki/PAGE --skin=vector --rounds=3 --out=fr-vector.json
```

Use a real canonical title in place of PAGE. Install the project's Playwright
dependency first. An optional CHROMIUM_PATH selects a system browser instead of
the pinned Playwright Chromium. Select representative small and large debates, an argument
and a non-debate page (use --argument=no when no reading interaction is intended).
The probe checks the actual skin: do not assume the mobile user agent or a
different viewport automatically selects Minerva on every host.

## Interpretation and comparability

- Keep the URL, exact deployed gitlinks, Chromium version, machine, connection,
  viewport and measurement window fixed in before/after comparisons.
- Report all raw samples; repeat campaigns and compare medians and ranges rather
  than cherry-picking the best sample. Do not compare unlike browser cache states.
- The first round has a fresh browser context; subsequent rounds reuse it.
  Server/CDN cache status is observed independently through response headers.
  A browser-cold run does not establish a server-cold run. Do not purge production
  or use cache-busting requests just to obtain a sample.
- Schema 2 retains the previous measurements and adds observed CSS/JS transfer
  bytes (including HTTP headers), same-origin API/REST counts, initial CLS and
  an interaction latency estimate. Unknown cross-origin asset transfers are
  counted separately. Resource timing truncation invalidates byte/count
  completeness; the separate request-event counts are not resource entries or
  network-wire request counts (browser-cache loads can generate request events).
- The estimate groups Event Timing entries by interaction ID. It is not a
  representative field INP; an absent measurement stays null. CLS uses maximum
  session windows excluding recent input; initial CLS and the post-click
  experience are separate. The first-argument ready time is not INP.
- Only aggregate timings, counts and selected cache headers are emitted; no
  API payloads, user identifiers, cookies or resource URLs are written.

## Reference campaign (remaining measurements)

Repeat with FR/EN and actual Vector 2022/Minerva, browser cold/warm, anonymous and
authenticated. Authenticated measurements and server-cold experiments belong
in an isolated disposable environment using a test account; do not extend the
anonymous production probe with credentials or purge controls. Use the same
content/revisions, config and permissions on both candidates, with exact
component pins. Record the authenticated identity class, not its name.

Reuse PageForms' existing tests/benchmarks/form-performance.js for form
open/render timing and the existing graph, reading fragments and SEO
benchmarks for server work. Capture request-scoped PHP CPU, peak memory,
database query count and cache hit/miss evidence in the isolated environment,
rather than inferring them from TTFB or adding public timing headers. This probe
does not measure those server metrics. Mark unmeasured cells explicitly.

Keep reference reports outside tracked source files. A scheduled or manual
campaign must remain bounded and must not edit public pages, authenticate
against production or purge caches. There is no new scheduled CI workflow.

The normal browser regression workflow exercises the real probe against a bounded
loopback HTTP fixture with actual CSS, JavaScript, an API POST and an argument
interaction. This verifies instrumentation, not production performance.
