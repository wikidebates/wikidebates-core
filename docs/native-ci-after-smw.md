# Native CI after removal of Semantic MediaWiki

Routine Core CI no longer installs Semantic MediaWiki or Semantic Result Formats.
The supported test target is MediaWiki 1.43 and PHP 8.4 with the native SQL,
parser, revision and cache readers.

- AddArgument: real FR/EN PageForms and MariaDB concurrency, first-response
  rendering, attachment and rename checks.
- ArgumentMap: native parser/API parity, revision and redirect visibility,
  cache dependencies and the native maintenance benchmark.
- Fullstack: the existing 144 renderer fixtures, native source persistence,
  projection checks, Redis cache tests, Schema.org vocabulary, portal and
  metadata SQL tests. The SMW storage snapshot oracle is not a native oracle
  and is not reported as passing; historical fixtures remain available.
- Native graph and search workflows retain the real SQL and browser tests.
- The retired link preview property endpoint is tested to return no SMW data.

The historical SMW 7.3.1 baseline and three-version migration performance
workflows are no longer scheduled. Their exact workflows and reference
results remain in Git history at 181879a12887dd8b5993b216d9b28a115d48551a.
The old stored-property and SRF comparison harnesses are kept for historical
reproduction, not called by current integration jobs. Native-only behavior
must not be claimed to reproduce historical SMW storage or SRF HTML.
Native semantic search (including E5) and semantic cache invalidation
are separate from the removed extension and remain active.
