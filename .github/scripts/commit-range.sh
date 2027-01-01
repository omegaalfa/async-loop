#!/usr/bin/env bash
set -euo pipefail

fail() {
    echo "::error::$*" >&2
    exit 1
}

case "${EVENT_NAME:-}" in
    pull_request|push) ;;
    *) fail 'Unsupported event for commit validation.' ;;
esac

for sha in "${BASE_SHA:-}" "${HEAD_SHA:-}"; do
    [[ "$sha" =~ ^[0-9a-fA-F]{40}$ ]] || fail 'Base and head must be full commit SHAs.'
done

git cat-file -e "${HEAD_SHA}^{commit}" || fail 'Head SHA is not an available commit.'
if [[ "$EVENT_NAME" == push && "$BASE_SHA" == 0000000000000000000000000000000000000000 ]]; then
    # A new branch has no previous commit: check its complete reachable history.
    COMMIT_RANGE="$HEAD_SHA"
else
    git cat-file -e "${BASE_SHA}^{commit}" || fail 'Base SHA is not an available commit.'
    COMMIT_RANGE="${BASE_SHA}..${HEAD_SHA}"
fi

[[ "$(git rev-list --count "$COMMIT_RANGE" --)" -gt 0 ]] || fail 'Commit range is empty.'
printf 'COMMIT_RANGE=%s\n' "$COMMIT_RANGE" >> "$GITHUB_ENV"
printf 'Commit range: %s\n' "$COMMIT_RANGE"
