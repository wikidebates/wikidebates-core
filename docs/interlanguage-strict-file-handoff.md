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
