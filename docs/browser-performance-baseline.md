# Reproducible browser performance baseline

Use the existing explicit, bounded anonymous probe. It does not change application
startup, prefetch, cache configuration or production data.

```sh
npm ci --prefix tests --include=dev --ignore-scripts
node tests/node_modules/playwright-core/cli.js install chromium
node --test tests/js/page-performance-probe.test.cjs
node maintenance/probePagePerformance.cjs --url=https://fr.wikidebates.org/wiki/PAGE --skin=vector --rounds=3 --out=fr-vector.json
```

Use a real canonical title in place of PAGE. Install the project's Playwright
dependency first. An optional CHROMIUM_PATH selects a system browser instead of
the pinned Playwright Chromium. If the pinned Playwright browser installer does not
support the local OS (for example Ubuntu 26.04), use an already installed Chromium
with `export CHROMIUM_PATH=/snap/bin/chromium` after confirming it launches, and
keep its version fixed across campaigns. Select representative small and large debates, an argument
and a non-debate page (use --argument=no when no reading interaction is intended).
The probe checks the actual skin: do not assume the mobile user agent or a
different viewport automatically selects Minerva on every host.

## Schema 3: separate bounded interactions

The default `--cache=sequence` preserves the previous cold/then-warm protocol.
Use `--cache=fresh` for up to three independent browser contexts. Neither
option purges the server cache. Compare like sampling strategies.

Use one interaction per navigation (no cumulative menu/portal/argument clicks):
- `--interaction=argument` (default; `--argument=yes` still works).
  For collapsed Minerva sections, open the real MobileFrontend heading first.
  Preparation duration and request counts are reported separately from the
  argument click-to-ready metric.
- `--interaction=menu --skin=minerva`: open the main menu; wait for its native
  control and drawer to be on-screen; record the native marker and fallback
  ResourceLoader state.
- `--interaction=portal-modified` or `--interaction=portal-created` on a public
  page with the appropriate recent-debate button; measure its own expansion,
  including the native recent-debate API request count.
- `--interaction=none` (or `--argument=no`): navigation only.

Missing targets, timeouts, errors and unexpected navigation are explicit
statuses, not zero-duration successes. No forced clicks or automatic retry.
Schema 3 keeps the schema-2 navigation fields and observation window. It adds
initial main-thread long-task counts, duration and summed portions above 50 ms
(not Lighthouse TBT), and aggregate observed same-origin ResourceLoader bundle
costs. Packed module labels identify a combined response; they do not establish
individual module weights. No raw resource URLs or arbitrary query values are
written. Post-interaction long tasks and experience are cumulative for the page.

The initial production reference (schema 2, 12 navigations) is preserved in
[Core issue #378](https://github.com/wikidebates/wikidebates-core/issues/378),
including the original archive and checksum. The new mobile preparation and
interaction metrics have no equivalent in that archive.

## Optional ResourceLoader cache diagnosis

Use `--loader-cache=yes` with `--interaction=none --cache=sequence` for a
separate diagnostic campaign. The opt-in Chromium DevTools observation records
bounded same-origin loader requests with sanitized packed module labels,
version/language/skin, cache directive flags/ages, browser cache indicators,
observed response and network status (including 304 when available) and
encoded transfer length. Unknown, redirected and truncated observations are
explicit. No raw URLs, cookies, arbitrary headers or bodies are written.
Neither caching nor request headers are changed. A second read-only module
store snapshot after an additional 2.5 seconds permits the ordinary debounced
write without forcing it; snapshots report only selected module states,
current-version membership, declarator code-unit length and numeric cache
statistics, never code. MW 1.43's internal store rejects declarators over
100,000 code units and debounces writes for at least two seconds before an
idle callback. HTTP resource sizes are not exactly declarator lengths.
This is a plausible explanation for the intermittent standalone jQuery/Vue
downloads in #378, not a reason to raise the core store limit.
The diagnostic also checks the actual persisted MW store record, independently
of in-memory membership, using only the loader's own key and a bounded read.
It reports validity/mismatch/absence and selected current-version membership,
without exporting the key, vary string, module code, or any other storage.
The disposable FR/EN ResourceLoader experiment uses MW 1.43.12's exact loader
blob (also present in the deployed Farm), the pinned Vector fork, and a small
control module. It observes normal persistence and subsequent reuse, without
forcing store writes. A separate paired laboratory run uses the ordinary lazy search activation
and then temporarily assigns jquery and vue distinct, non-reserved public
ResourceLoader groups in the disposable checkout only. This tests whether
the first and second request have identical module identities and versions
and whether Chromium can reuse the ordinary HTTP cache. The test restores
the original definitions on exit. Compare all cold and warm request counts,
transfers and cache sources; a reduction in duplicate transfer can cost an
extra initial HTTP request. This is not a production grouping proposal or
a measurement of production cache behavior.

### Measured paired experiment, 8 December 2026

[Exact run 48158731673](https://github.com/wikidebates/wikidebates-core/actions/runs/48158731673/job/147805140934)
used Chromium 141.0.7390.37, a fresh context followed by a second navigation
to the same page, and the actual lazy Vector search. Both languages persisted
the small control (16,157 code units), not jquery (140,685) or vue (149,638).

| Language | Mode | Cold observed load.php requests / bytes | Warm observed load.php requests / bytes |
| --- | --- | ---: | ---: |
| FR | Normal | 10 / 930,815 | 6 / 291,300 |
| FR | Isolated | 12 / 931,748 | 6 / 0 |
| EN | Normal | 10 / 929,341 | 6 / 291,300 |
| EN | Isolated | 12 / 930,274 | 6 / 0 |

Counts include browser-cache request events, not wire requests. Normal warm
navigation had four disk-cache events and two network transfers; the isolated
variant had six disk-cache events and no transfer. The two large standalone
responses retained the exact same version in both rounds. The extra cold
cost was 933 bytes and two requests in each language, including headers.
The loopback PHP server does not reproduce production HTTP compression or CDN
behavior. These are two navigations in one context per language and mode, not
a latency benchmark. No Minerva, authenticated, cross-page, compression, or
release-invalidation conclusion follows from this experiment. Keep these
separate validation gates for any proposed production change.

Do not mix this optional instrumentation with latency baselines: observation
itself can add overhead and the diagnostic deliberately allows a later close.
The default schema-3 measurements remain unchanged.

## Interpretation and comparability

- Keep the URL, exact deployed gitlinks, Chromium version, machine, connection,
  viewport and measurement window fixed in before/after comparisons.
- Report all raw samples; repeat campaigns and compare medians and ranges rather
  than cherry-picking the best sample. Do not compare unlike browser cache states.
- By default the first round has a fresh browser context; subsequent rounds reuse it.
  With `--cache=fresh`, each round has its own new context.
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
- Only aggregate timings, counts, selected cache headers and sanitized loader bundle labels are emitted; no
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

The normal browser regression workflow exercises the real probe against bounded
loopback HTTP fixtures with actual CSS, JavaScript, API POSTs, collapsed mobile
sections, a drawer and an expansion. This verifies instrumentation, not production
performance or compatibility with every deployed page.

## Optional interaction phase observation (#393)

The ordinary readyMs timer starts before Playwright's click command. It
includes scrolling/actionability checks, input dispatch, page work and the
ready wait; preparation also includes locator discovery and, on Minerva, the
real collapsed-section toggle. It is not a pure server or UI-render duration.

For a separate diagnostic run, pass `--interaction-phases=yes` with
`--interaction=argument` or `--interaction=menu`. Do not combine with
`--loader-cache=yes` or compare these instrumented samples to ordinary latency
baselines. The probe observes trusted input, event capture, first animation
frame at which the surface meets the readiness predicate, and the following
frame. These are browser-clock observations, not proof of actual paint. A
surface already ready before the click and missing timestamps remain explicit.
The click command's duration is recorded separately (it can overlap page work).
The section observer uses the exact selected collapsible section and any visible
argument link, including when its first link is hidden or the heading is nested.
For the menu, firstVisibleFrame denotes the first observed frame at which the
checked, visible drawer intersects the viewport; readyFrame still requires the
drawer to reach its final left edge. The difference includes the CSS transition,
not necessarily JavaScript execution.

Native reading requests are identified by their actual API action, including
POSTs. Only numerical timing offsets and status flags are retained; no request
URL, body, title, response body or identifier is reported. In the opt-in
diagnostic only, freeze all timing and completion flags before inspecting the
already completed same-origin JSON response, with 4 MiB encoded and decoded
size checks. Retain only the request method (GET/POST) and the existing,
allowlisted reading source (fragment-cache, parser, vector-file, minerva-file);
unknown, redirected, oversized, malformed or incomplete responses yield null.
No extra request, production instrumentation or response HTML is retained.
For a completed, non-redirected request, the opt-in report additionally
reduces the recorded request headers to cookie/authorization/range presence
and the no-cache/no-store directive flag. For GET it reports only whether
an unexpected parameter name exists, using the current FragmentService
allowlist; POST query admission is unknown. Unavailable headers remain null.
No cookie values, credentials, header values, parameter names or URLs enter
the report. Cookie names are reduced to fixed counters for known MediaWiki
session/identity, client preference, anonymous client ID, MobileFrontend
preference and HTTPS cookies, plus possible MediaWiki, other and malformed
names. The cookie prefix is used locally if exposed by the loaded MediaWiki
configuration and is never retained. A suffix match without a known prefix
is only a candidate, not an identification. A missing or oversized header
inventory stays unknown. These categories are diagnostic only and never
authorize cache admission; unrecognized names remain unclassified. These flags describe what the browser sent, not what the server
received or whether a server-side session, graph proof, permission, config
or storage guard accepted the request. The fixture intentionally exercises
a synthetic HttpOnly cookie and cache-control directive without adding
either to real measurement requests.
A fragment-cache source is not proof of an HTTP cache hit, and a parser source
does not by itself quantify CPU, SQL or a specific failed admission guard. The Playwright
epoch-based request start is converted to the browser's performance time origin.
Unknown/redirected/incomplete timing is not treated as a successful critical
path. Requests before the click, during the click-to-ready window and after
the observed ready frame are distinguished. The extra 1.2-second post-ready
observation can reveal the existing deferred neighbor requests; it does not
trigger them or prove why they occurred. No site code, cache, requests, or
normal probe execution path changes when the option is disabled.

Run bounded repeated FR/EN Vector and Minerva campaigns on the same machine
and browser version, alternating fresh and sequence contexts. Compare the
automation delay, click-to-ready browser interval, reading request timing,
and section/menu frame observations separately. Any inferred post-response
work is not a precise rendering cost; request durations also contain network
and server effects. The loopback browser fixtures validate instrumentation,
not the cause of the production timing differences.
