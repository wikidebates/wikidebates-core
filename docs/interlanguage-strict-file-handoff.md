# Strict interlanguage file handoff (draft #398)

The new coordinator is intentionally not hooked into Article or Reading yet.
The reviewed caller must supply the actual current request identity/profile
and ordinary native cache eligibility, use the same Store as publication and
invalidation, and consume only by synchronously handing off the exact original
reviewed headers/body. The manifest setting defaults to false. The private
transport descriptor is independently provisioned, never read from a file
entry or request. It names one source/dependent pair, one trusted local
socket and private canonical transport key file. The envelope seal uses the
local SecretKey with its distinct existing domain; the transport key must
be different.

Require the explicit all-source local review and actual local security
marker, both interlanguage markers and original exact generation, exact
current identity, seal, original source deadline, strict graph proof and
current exact graph epoch. Recent samples and independent deadlines are
not admitted by this increment. Reuse the native graph and historical
source visibility checks plus a fresh authenticated source and native
dependent observation. No stored response reuse, parser/DOM, re-signing
or output recomposition. Ordinary edits are not locked as visibility
reductions: this preserves the existing current observation semantics,
not serializability of every ordinary edit.

The Farm companion rechecks the exact generation nonblockingly immediately
before handoff, under a shared lock, without reading/decompressing the
body twice. No SQL or remote call under that short lock. Both visibility
fences remain held. Consumer exceptions propagate once handoff begins;
the enclosing HTTP boundary must mark emission started and never attempt
an ordinary render afterwards. A rejection before emission is an ordinary
miss. Existing HTML/Reading admission and coverage are unchanged.

The isolated test uses real security marker locks and envelope with native
observer/transport and Store doubles. The companion Store tests real page
generation locking. Native HTTP integration with actual FPM, response
vetoes, exact request profile, publication, revocations and measurements
is still required before activation. No claim of durable coverage yet.

## Native publication companion

The separate publication flag defaults to false. The same Article candidate and native final buffer now support a new original positive direct-pair publication on an exact-profile MISS. Discovery reuses the bounded native mapping selector; it is not absence or source authority. The first and final authenticated source exchanges run while both pair leases and the real local security lease are retained. The final body, actual original ParserOutput graph stamp, local sources and strict deadline are checked before the existing atomic generation CAS. A successful write has a distinct MISS diagnostic; failures do not publish ordinary copies. Old strict-only ordinary MAIN entries do not shadow the opted-in exact-profile writer; review existing sealed entries and deployment migration separately. No hook is added to the parser producer, no intermediate file or CLI process, no extension of original deadlines. The actual native HTTP integration and durable policy remain separate gates.

## Explicit durable extension

A third opt-in must match the independent local security epoch, in addition to the ordinary all-source and independent-deadline approvals. New publications alone carry an explicit MAC-bound retained generation, even if the configured file deadline happens to be shorter than the source deadline. No older strict file gains rights. Only the original touched timestamp can differ; title, local revision, skin, profile, deployment epochs and contract must remain exact. The original source deadline must be live at the instant of publication. No re-sign or rewrite of originals. The private pair observation remains fresh and exact, including the foreign revision. The already-authenticated local historical source/subject predicates of GraphFileRetention are reused for neutral and closed reverse witnesses; global graph quarantine remains a veto on graph-dependent files. No recent-sample, cross-release or profile-transition approval. The Store captures the current write generation under its read lock and the final handoff compares it and the original signed retained generation again; a hard invalidation or a racing indirect invalidation refuses. Coverage accounting is not extended. Native integration with actual elapsed source deadline, touch, source revocation and quarantine remains required.

## Standard profile companion

An independent pair profile review, equal to the current local security epoch, is required in addition to the native standard profile and global all-source approval. Only the already selected actual standard Vector or Minerva key may be used. The existing distinct format replacement retains all canonical origin, URL, effective language and skin fields. Exact predecessors and optional reviewed cohorts are not promoted or used as aliases. Revalidate the actual request profile after native rendering and after source admission, before the final short Store lock. Local output readiness is still checked under the lock. On any failure during an opted-in foreign producer scope, ordinary publication stays forbidden. No production equivalence is inferred from this change. Actual shared-profile HTTP equivalence and request-refusal tests are required before activation.

## Maintenance lookup

The existing targeted Vector/Minerva prewarm hook now checks the same independently admitted canonical pair candidate before ordinary fallback. It returns a boolean only, uses the actual authenticated pair reader and final generation fence with a no-op handoff, and neither initializes storage nor renders. Standard profile selection is the existing CLI canonical selector, rechecked before the final Store lock. No HTTP request is fabricated. Ordinary strict-only entries cannot shadow an opted-in foreign producer in this scheduling shortcut. The foreign envelope is never returned through the ordinary Reading source contract. HTTP prewarm's existing responseState recognizes the MISS/HIT prefix; this acknowledgement remains a scheduling result, not a durable coverage count.

## Reading derivation envelope (inactive)

The separate Reading format and derived HMAC domain do not enter the ordinary FragmentService or FragmentStore. A new derivative can be signed only with the authentic durable HTML source, original source descriptor, same subject/deployed epochs, inherited historical local sources and original pair. It may never outlive the original HTML file. The historical ParserOutput deadline remains distinct and the original touched timestamp is retained. The descriptor contains a digest of the original profile key, not raw browser data. An old strict source or ordinary fragment cannot be promoted. Verifying this envelope is integrity only. Remaining integration: separate isolated storage key and explicit retained generation, a source admission scope permitting canonical extraction outside the short Store lock, publication under the live pair/local leases and original generation checks, fresh native pair observation on fragment HIT, current profile and historical graph/source checks, and a response boundary retaining leases through actual API serialization. No DOM, source HTML lookup or render on fragment HIT. Until those gates are implemented and tested, there is no Reading activation or coverage credit.

## Isolated Reading storage and final commit (inactive)

The distinct `.interlanguage.cache` suffix uses the existing Reading page generation and hard/indirect invalidation domain. Ordinary read and publish reject the representation; prune preserves its original expiry without touching its bytes. The structural reader returns only the original and observed live generation, with nonblocking locking and no cold initialization. A new derivative has an explicit retained generation and the minimum of the original HTML file expiry and the configured Reading TTL. No unsigned fallback. The trusted fill caller must keep both visibility leases and invoke a one-shot final commit synchronously inside the HTML source generation fence after independent admission. Compression and signing occur outside the short Store locks; final lock order HTML then Reading (nonblocking). The final Reading handoff compares both generations and propagates exceptions. These storage methods do not authenticate the live pair or authorize API output; no production caller, coverage credit or activation yet.

## Source admission scope for Reading derivation (inactive)

The native HTML reader now shares its exact admission predicates with a dedicated durable-only derivation scope. It retains both pair markers and the local marker throughout extraction and sealing, reads the original once and repeats the private foreign/native dependent observation, historical graph and local sources, contract and profile checks before the final source generation lock. No DOM or transport under the short lock. Only the supplied one-shot synchronous commit may enter that lock, then the nonblocking fragment CAS. A strict source never enters the scope; a no-op, deferred callback, changed binding/profile/history or racing generation cannot publish. Ordinary HTML handoff keeps the single native observation and synchronous emission contract. Actual FragmentService derivation and the API response boundary still need wiring; no new registered caller or activation.

## Native Reading service and API companion

An explicit Reading approval equal to the local security epoch is required. Only canonical cookie-free external JSON requests are eligible in this first increment. The service uses the same canonical Vector/Minerva selector and stores the original source variant digest, not raw request metadata. A MISS uses the actual FragmentExtractor and the normal static enhancement under the authenticated HTML derivation scope, then independently admits the committed fragment. A HIT checks the fragment MAC, fresh foreign and dependent observations, original profile, same deployed identity and historical local graph/sources without opening HTML storage or doing DOM work. The native companion must prepare the actual JSON bytes under both visibility leases, without writing them to the response; final nonblocking Reading generation CAS hands those bytes into the native response buffer. A late refusal throws and the native error path discards private prepared bytes. Internal, non-JSON, personalized and unreviewed requests stay on the original path. No production activation or coverage credit before native tests.

## Autonomous Reading preparation

The existing CLI WarmFragmentsJob now invokes the very same dedicated pair admission and canonical extraction before its ordinary no-parser fallback. An existing admissible fragment produces only an already-valid scheduling receipt, after the final generation fence; a missing one can be built from an admitted durable HTML file and then re-admitted. No fake HTTP request, API JSON serialization, body disclosure or renderer. Unsupported subjects no longer initialize per-page Reading storage before a real pair HTML source has been admitted. Native CLI/HTTP integration and coverage measurement remain required.

## Passive joint coverage of native pair files

The existing bounded CLI sampler now checks the native positive-pair candidate first, using the same final-generation handoff as Article and Reading, without retaining any body. A separate Reading observation only opens existing storage and never calls preparation, HTML source extraction or a renderer. The original source deadline in the authenticated Reading descriptor distinguishes derived-after-source, derived-elapsed and pending from no separation. An existing pair file whose admission fails is uncertain unless the ordinary fallback is actually admitted. Ordinary strict-only HTML cannot shadow the opted-in positive writer. All counts retain the original per-page joint denominator and the ordinary/standard profile distinction. This is canonical, sequential passive evidence, not proof of all real visitor requests or activation authority. External and Core validators remain pinned; native Farm controls still required before production credit.

The dependent runtime does not autoload the central-only native witness register. The coverage guard checks that exact package file relative to the already pinned and loaded InterlanguageExtension class without importing it. It still checks all directly invoked local validators. The local package hash is not an attestation of the independently running private source service; the original authenticated source observation and deployment reviews remain mandatory.

## Coordinated candidate and ordinary security handoff

The already tested positive-pair series is integrated onto current Core main without replacing its unrelated graph or editorial changes. The independent ordinary HTML security-fence fix (#481) is included: the same admission predicate is evaluated once under the original local lease, which now spans the synchronous native ordinary response handoff. The ordinary and pair branches share the monotonic emission-started flag. Exceptions after handoff do not become a fresh view. The ordinary observation/derivation boolean API stays unchanged; no new replay authority or Reader format. Exact coverage fingerprints and the original #481 regression are carried into the coordinated candidate. This is a draft integration, not deployment or approval.
