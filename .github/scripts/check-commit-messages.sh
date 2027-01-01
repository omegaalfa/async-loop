#!/usr/bin/env bash
set -euo pipefail

: "${COMMIT_RANGE:?Commit range must be validated first.}"
# Keep Git failures separate from message filtering so they cannot pass silently.
COMMITS=$(git log --format='%s' --no-merges "$COMMIT_RANGE" --)
if [[ -z "$COMMITS" ]]; then
    echo '::error::No non-merge commit messages to validate.' >&2
    exit 1
fi
printf 'Commit messages:\n%s\n' "$COMMITS"

invalid=0
while IFS= read -r subject; do
    if [[ ! "$subject" =~ ^(feat|fix|docs|style|refactor|test|build|perf|ci|chore|revert|wip)(\([^\)]+\))?!?:\ .+ ]]; then
        printf 'Invalid Conventional Commit message: %s\n' "$subject" >&2
        invalid=1
    fi
done <<< "$COMMITS"
exit "$invalid"
