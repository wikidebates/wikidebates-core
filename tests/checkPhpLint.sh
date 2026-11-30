#!/usr/bin/env bash
# Compile every tracked PHP file, including bundled extensions and tools.
# PHP can report a compile-time deprecation while php -l still exits zero.
set -euo pipefail

cd "$(git rev-parse --show-toplevel)"
git ls-files -z -- '*.php' | (
	count=0
	failures=0
	while IFS= read -r -d '' file; do
		count=$((count + 1))
		if ! output=$(php -n -d error_reporting=-1 -d display_errors=stderr -d log_errors=0 -l "$file" 2>&1) ||
			[[ "$output" != "No syntax errors detected in $file" ]]; then
			printf 'PHP lint diagnostic: %s\n%s\n' "$file" "$output" >&2
			failures=$((failures + 1))
		fi
	done
	printf 'PHP %s: %d tracked files checked, %d files with diagnostics\n' "$(php -n -r 'echo PHP_VERSION;')" "$count" "$failures"
	((count > 0 && failures == 0))
)
