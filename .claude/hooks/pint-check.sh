#!/usr/bin/env bash
# Stop hook: checks (never fixes) the style of git-changed PHP files with Pint in the app container.
# Blocks the stop once with a hint when Pint finds issues. Fail-soft: exits 0 without jq, without
# changed PHP files, when the app container is not running, or when Pint itself cannot run.
set -u

command -v jq >/dev/null 2>&1 || exit 0

INPUT=$(cat)
ACTIVE=$(printf '%s' "$INPUT" | jq -r '.stop_hook_active // false' 2>/dev/null)
[ "$ACTIVE" = "true" ] && exit 0

cd "${CLAUDE_PROJECT_DIR:-$(pwd)}" 2>/dev/null || exit 0
git rev-parse --is-inside-work-tree >/dev/null 2>&1 || exit 0
git -c core.quotePath=false status --porcelain --untracked-files=all 2>/dev/null | grep -qE '\.php"?$' || exit 0
docker compose ps --status running --services 2>/dev/null | grep -qx app || exit 0

OUTPUT=$(docker compose exec -T -u sail app vendor/bin/pint --test --dirty 2>&1)
STATUS=$?
if [ "$STATUS" -ne 0 ] && printf '%s' "$OUTPUT" | grep -q 'FAIL'; then
  echo "Pint found style issues in changed PHP files. Run make lint-fix." >&2
  exit 2
fi
exit 0
