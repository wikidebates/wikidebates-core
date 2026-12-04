# Native search study — phase 12: browser integration gate

The feature branches have been reconciled with current main. The new
argument ranking remains opt-in, with no change to the tested weights.

The disposable HTTP laboratory in tests/nativeSearchHttp installs a
fresh MediaWiki SQLite wiki, enables the actual extension and skin,
and creates six synthetic public pages. It checks the real private
API response (types, canonical redirects, unsupported syntax), then
uses Chromium to exercise the actual native search widgets and
ResourceLoader. Each language is tested first with the feature off,
then on. The empty grouped result must fall back to ordinary native
suggestions. The ordinary page must not appear in the nonempty
grouped selection. A local marker toggles only the disposable wiki.

The public Core workflow pins the exact Vector feature commit.
The private Minerva repository runs the same shared harness in its
own CI with its own candidate source. No private source or token is
copied into a public workflow. All requests stay on loopback; no E5
model, production database or existing LocalSettings is used.

The SQLite search backend deliberately cannot exercise the grouped
CirrusSearch full-search panel. The test only checks that native
Special:Search remains available with the panel flag enabled.
Real CirrusSearch, the actual combined E5 daemon and production HTTP
latency are still separate release gates. Do not equate unit tests or
the successful execution of the lab with those remaining validations.
