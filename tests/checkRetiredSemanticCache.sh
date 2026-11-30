#!/usr/bin/env bash
# Guard against reintroducing the retired dependent-page cache implementation.
set -euo pipefail
cd "$(git rev-parse --show-toplevel)"
pattern='SemanticCacheGuard|SemanticCacheHooks|SemanticPageCacheHooks|SemanticPurgeState|SemanticRevisionStore|SemanticPurgeScope|SemanticTouchBarrier|SemanticTouchRecovery|recoverSemanticTouch|semanticTouchBarrier\.php|legacyTouchDispatch\.php|enqueueInvalidation|retryBlockedInvalidation|confirmTouched|WikidebatesSemanticCache(Tracking|EagerPurge|PurgeBatchSize|PurgeLog)|MeasureSemanticCacheGuard|fullstackSemantic(Cache|Http|Purge)|semanticHttpBootstrap\.php|readingFragments/semantic(Purge)?Scope\.php|tests/semanticPurge(Followup)?\.php'
if git grep -n -E "$pattern" -- '*.php' '*.json' '*.py' '*.cjs' '*.sh' '*.yml' '*.yaml' ':!tests/checkRetiredSemanticCache.sh'; then
	printf '%s\n' 'A tracked executable source still references the retired semantic dependency cache.' >&2
	exit 1
else
	status=$?
	[[ "$status" == 1 ]] || exit "$status"
fi
printf '%s\n' 'OK: no executable source references retired semantic dependency-cache classes or pilot entry points'
