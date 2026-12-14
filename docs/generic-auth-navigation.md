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
