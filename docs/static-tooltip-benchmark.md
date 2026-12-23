# Native static tooltip output benchmark

Run on a disposable MediaWiki 1.43 checkout with vendor dependencies and PHP 8.4:

```sh
MW_INSTALL_PATH=/path/to/isolated/mediawiki php tests/staticTooltipBenchmark.php
```

This reuses the isolated test environment (never the server's LocalSettings or database). It parses the complete FR/EN debate and argument fixtures before timing, then measures the actual output-only StaticTooltipMarkup::enhance function. Plain synthetic HTML and mixed HTML with a fixed number of edit/help/citation controls measure scaling independently of candidate count. The benchmark checks the intended transformations and idempotence; 3 warm-ups and 25 measured runs per case report median, p95, incremental peak PHP memory and uncompressed HTML bytes. No performance threshold is asserted from a single CI machine.

The MediaWiki 1.43 workflow runs both CLI OPcache settings and retains JSON samples on the benchmark PR or on manual dispatch with static_tooltip_benchmark enabled. Ordinary CI skips the measurement. This does not measure save transactions, full page rendering, compressed network transfer, whole-process RSS, cache-hit latency, or live performance. No changes to runtime code, production configuration, cache policy, or SMW are needed. Do not extrapolate the synthetic sizes to observed visitor sessions.

Use this benchmark after changes to tooltip markup or when investigating output latency, including requests using cached parser HTML. The synthetic FR/EN Vector and Minerva cases also measure native header capture and mobile section preparation, not final skin placement. Compare like-for-like modes and OPcache settings; rerun before drawing performance conclusions.
