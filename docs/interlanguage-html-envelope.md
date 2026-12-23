# Distinct preassembled interlanguage HTML candidate (#398)

Draft envelope only. No producer, disk admission, serving path or setting is
enabled. The user decision in #398 (comment 7680253175) requires preassembled
anonymous HTML and a measured non-regression against native Vector HTMLFileCache
and the current GraphHtmlCache. Do not introduce dynamic HTML rewriting, a
process per anonymous GET, a new parser, or broad source scans on that path.

The experimental format is `WikidebatesInterlanguageGraphHTML-1`, not
HTML-1. It is intentionally limited to a positive automatic direct native
pair with the dependent subject in main namespace. The original complete
HTML, local graph stamp, local V3 historical source manifest, exact identity,
variant, headers, generation and deadline are authenticated using the
existing FilePublicationSeal V3 serializer with an independently derived
key. The original pair metadata binds source and dependent wiki/page/revision/
title, source/peer languages and the two separate interwiki security epochs.
No transient transport credential or private foreign source witness is stored.
This is not a migration or a second MAC on an existing file.

Shape checks and a MAC do not establish original producer provenance,
complete output/SEO correspondence, current permission or a replay grant.
Never use a fresh observation to certify a historic file or synthesize a
local source manifest. The existing FileTransclusionWitness Interlanguage
veto is unchanged. Before any new publication, an explicitly reviewed
producer must prove the original local non-interlanguage sources and all
original interlanguage UI/SEO regions, authenticate the actual bilateral
observation, and hold the appropriate local and pair fences through atomic
publication. The live admission path must separately retain current local
subject/permissions and source checks, require fresh paired authorization
and exact pair agreement under the leases, through synchronous output.
A remap, new source revision or changed epoch cannot justify sending stale
complete HTML. A failure is not proof of no match. The cost of the necessary
checks must be measured, not removed to obtain a better benchmark.

The new format has no legacy/Reading compatibility or strict-only fallback.
Initial candidate verification is exact-identity, with no indirect-generation
or separate deadline approval. Use the existing Store atomics and page lock
in a separate explicit format adapter, keep independent filenames, audit
prune/coverage/rollback and all readers before activation. A future off-path
recomposition producer may reuse a proven public base without re-parsing,
but must create an independently authenticated new publication from its own
complete provenance; never rename/re-sign an old file or extend its deadline.
Scope and benchmark results will determine whether this representation is
acceptable. Unit fixtures are not a native HTTP or production HIT.
