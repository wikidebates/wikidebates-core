# Stable anonymous authentication navigation (candidate)

Observed FR, 14 December 2026: 7,324 GET requests to Userlogin,
CreateAccount and MobileOptions across the two reviewed five-minute
windows, all with returnto. The combined native login link was enabled
on FR at 15:55 UTC. The subsequent public HTML sample contains two
Connexion links with returnto on each of Vector and Minerva, no separate
CreateAccount link, and no MobileOptions link in that sample. This
supports the link-proliferation hypothesis, not a causal CPU estimate.

This opt-in feature is disabled by default. It targets only exact
native anonymous navigation links on ordinary GET article views,
including the existing Minerva final-menu adapter. Explicit actions,
special pages, login-private, logout, unexpected routes and query
parameters are not rewritten. The href is the native generic target.
The native return path and query are published separately as
ResourceLoader configuration, not as a crawlable variant href.
A small module restores the original href at activation, then resets
it. It does not intercept form submission or change permissions,
sessions, cookies, or access controls. Without JavaScript, or for a
context-menu navigation, the generic destination remains usable but
automatic return is not guaranteed. This is not a security boundary
and cannot stop robots with already-known URLs.

Local PHP 8.4 syntax and standalone pure transformations, plus six
Node synthetic DOM tests, passed. Manifest integration and real
MediaWiki/browser tests remain prerequisites. In particular verify
both actual skin copies of the login link, normal/keyboard/modified
clicks, signup from login, mobile preferences, logged-in users,
protected actions, CSP and the no-JavaScript fallback. Test the
currently installed private Minerva fork separately. Core branch
protection requires its normal PR and Farm integration checks.

After a tested deployment, opt in only on FR with
$wgWikidebatesGenericAuthNavigation = true;
Do not purge all HTML caches. Compare freshly rendered HTML against
already cached HTML, then observe expiry/regeneration and compare
special-page volumes, matched PHP CPU and FPM warnings. Disable the
flag if any navigation regression occurs. Cached older HTML may
continue to expose returnto; cached newer HTML remains usable via
the generic destination even if the script is unavailable.
No Cloudflare, robots, cache, notification or production configuration
change in this commit.

## Production follow-up: Minerva watchstar

FR enabled the pilot at 17:34:07 UTC on 14 December 2026. A fresh
public HTML response (confirmed graph-cache bypass) had both Vector
login links and Minerva menu login/settings links generic. The remaining
Minerva login URL was the separate `#ca-watch` toolbar anchor, generated
by ToolbarBuilder's anonymous fallback without returntoquery. It was
not a second menu login item.

Use the existing final Minerva template adapter, gated by the same
ordinary anonymous view policy. Only the exact native fallback of
the page-actions-watch entry is changed. Preserve its ID, tracking,
label, icon and absence of data-mw; real watch/unwatch links remain
untouched. Minerva's native CTA intercepts clicks and builds the
login/signup continuation with article_action=watch after activation.
Do not change that CTA, its permissions or its query. The generic
fallback still works without JavaScript, with the same limitation
on automatic return as the other generic links.

Local checks: the exact previous feature blob was restored and the
targeted PHP watch regression and PHP lint passed with the new blob;
the seven Node synthetic tests passed (including the new watch target).
The modified browser suite must exercise the independent fallback,
inventory initial variable URLs of the target families on the
plain-text fixture, verify the live native CTA and reset, no-JS
fallback and the registered watch action. Full real MediaWiki/browser
CI and coordinated delivery remain required. No cache purge or WAF
change; the existing FR opt-in stays active.
