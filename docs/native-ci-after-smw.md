# Native CI after removal of Semantic MediaWiki

Routine Core CI no longer installs Semantic MediaWiki or Semantic Result Formats.
The supported test target is MediaWiki 1.43 and PHP 8.4 with the native SQL,
parser, revision and cache readers.

- AddArgument: real FR/EN PageForms, exact committed source roles before
  POSTSEND, MariaDB concurrency, attachment and rename checks. This small
  source-only lab has no reviewed graph authority; it must not pretend to
  certify parent banners. The native Farm HTTP campaign uses real graph
  staging, SQL journal capture, independent post-commit repair and actual
  reader certification for first-response parent banners, all four roles,
  redirects, both skins, cache and mutation recovery. The daily native
  canonicalization fixture checks actual warm fragment invalidation,
  refusal while the SQL journal is dirty, and replay after repair.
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
Native semantic search (including E5), native SQL journal capture, reviewed
graph readers and their cache-admission/invalidation policies are separate
from the removed extension and remain active. Do not revive the retired SMW
semantic-cache tracking, eager purge or compatibility integration.

Current entry points are `tests/fullstackNative.php`,
`tests/fullstackArgumentMapNative.php`, `tests/fullstackArgumentCreationNative.php`
and the reviewed native graph HTTP suite. Use the exact disposable workflow
configuration, never a production database. The old SMW live-cache procedure
is an archive. Historical restore and absence checks do not authorize a new
SMW installation.
