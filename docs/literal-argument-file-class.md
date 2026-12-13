# Scalable literal argument file class: evidence only

Related: #398 and #432. The eight existing V3 pilot identities remain unchanged.

An exact per-page scope is useful as a controlled pilot, not a production
authorization list for tens of thousands of arguments. The next design
must distinguish a class-specific independent publication epoch from the
existing pilot epoch. The class should certify newly published bytes, not
promote old V1/V2 files or reinterpret a pilot seal as a class seal.

This increment implements a conservative reusable source classifier and an
aggregate passive inventory. It does NOT change FileReplayPolicy, the
renderer, ParserCache, the file envelope or any admission path.

* The first French class only recognizes a single literal Argument root,
  named unique text fields, and empty reviewed-but-not-yet-supported
  fields. Unknown markup, fields, nested syntax and nonempty references,
  topic links, foreign links and relation lists are refused. This is
  intentionally narrower than the real editorial grammar.
* Require an independently reviewed exact model hash and verified native
  forwarding definition; a freshly observed hash is not an approval.
* Existing ParserOutput evidence must be strictly admitted for the current
  page view, have the exact original model revision, and no unknown
  modules/styles. No parser invocation is used to turn an unavailable
  historical witness into a positive observation.
* The bounded inventory samples at most 200 existing main arguments with
  a fresh random seed by default, uses batched current media/interwiki/
  language/supplemental footprints and checks subject/model/fence stability.
  These link footprints are diagnostic exclusions only, never historical
  source evidence. No title, text, page ID, private path or credential is
  included in the report. Do not select future test pages from the
  independent coverage sample.
* Run only with the normal shared Farm deployment lock and load guard.
  Example maintenance invocation (after review and installation):
  php maintenance/run.php extensions/Wikidebates/maintenance/inspectLiteralArgumentFileClass.php --wiki=fr --model-sha256=<independently-reviewed-hash>

The class is not yet a complete renderer review. In particular, the
Interlanguage central LanguageLinks hook can read supplemental links
outside ParserOutput, and output-stage messages/skins may add other
sources. A before/after count in SQL is not proof of the actual original
render. The next integration must obtain original output-stage evidence
or explicitly exclude unsupported outputs, require a reviewed publication
contract, and preserve the separate pilot authority. A class epoch can
be domain-separated from the pilot epoch and authenticate the original
class publication within the existing V3 envelope. A class hit must not
read or parse wikitext again. Class withdrawal/revocation, old software
compatibility, direct and HTML-derived Reading, security events, ordinary
V1 behavior and coverage diagnostics need actual HTTP/SQL tests before
any new class approval.

No production change or approval is part of this draft. English and
indirect retention remain separate, unapproved scopes.

## Candidate class publication and replay (disabled by default)

The independent class review is false by default. It contains exactly an
administrative security_epoch seed and a publication descriptor (or false
to freeze new class publications). The V3 envelope authenticates a
domain-separated class epoch, not the pilot seed. The descriptor identifies
the current reviewed graph contract, renderer environment, independent
review digest, original Argument model identity and exact public model
SHA256. Changing or freezing a valid publication descriptor does not revoke
already signed compatible files. Explicitly rotate the administrative
epoch to revoke the class. No global, indirect, shared-profile or legacy
approval is inferred. The class review and a valid exact pilot can coexist.

The actual output hook runs after MediaWiki applies onLanguageLinks.
Capture only one actual ParserOutput, its exact historical model witness,
its saved public source revision, reviewed model bytes and empty language
links in the ParserOutput and actual OutputPage. Check the latter again
at the final HTML output boundary. Unknown modules/styles and additional
sources are refused. Never turn a later database query into a witness.
Only exact HTML variants are classified. Background Reading can inherit
class evidence only from a strictly current authenticated original class
HTML file, same source proof, identity and deadline; direct ApiParse is
not yet class-certified. Unsupported publications follow the previous
strict policy. No source text or classification on a class HIT; existing
MAC, visibility, graph, generation, subject, variant and expiry checks
remain required.

The reviewed main-namespace reconstruction signature now binds normalized
read authority (base/scope, indirect and class epoch); changing only
publication approval does not reset it. Legacy all-scope signature stays
unchanged. No queue acknowledgement, cursor reset or automatic activation.

The class is a candidate, NOT a completed renderer review. Before installing
an approval, obtain real HTTP/SQL evidence for both HTML skins, original
language links including supplemental links, final hooks/messages/skin
sources, direct and derived Reading behavior, epoch revocation, actual
software changes and security events. The initial grammar is deliberately
narrow and its population coverage is not measured. Keep the existing
pilot and no class approval in production until these checks are complete.

## Diagnostic v2: independent coverage and overlapping source families

The passive sample now batches category membership, page identity and public permission observations before and after the scan. Existing ParserCache admission and original witness compatibility are counted independently of lexical class eligibility. Overlapping feature counts (including excluded-only counts) identify the largest opportunities for expanding the grammar; they do not sum to a population percentage. No unknown field name or source text is emitted. Missing supplemental table, unavailable source, changed page and missing ParserCache are not positive evidence. The report still grants no publication or replay authority. Do not select subsequent pilot pages from this sample.
