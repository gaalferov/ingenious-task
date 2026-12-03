#!/usr/bin/env bash
# PostToolUse (Edit|Write) hook: host-side and read-only, no Docker. Reminds Claude of two
# project rules when an edited PHP file breaks them. Fail-soft: never blocks, exits 0 without jq.
set -u

command -v jq >/dev/null 2>&1 || exit 0

INPUT=$(cat)
FILE=$(printf '%s' "$INPUT" | jq -r '.tool_input.file_path // ""' 2>/dev/null)

case "$FILE" in
  *.php) ;;
  *) exit 0 ;;
esac
[ -f "$FILE" ] || exit 0

ROOT="${CLAUDE_PROJECT_DIR:-$(pwd)}"
REL="${FILE#"$ROOT"/}"
[ "$REL" = "$FILE" ] && exit 0

# Framework files stay as Laravel ships them (see AGENTS.md); vendor is not ours.
case "$REL" in
  bootstrap/*|config/*|public/*|routes/*|vendor/*) exit 0 ;;
esac

NOTES=""
if ! grep -qE '^declare\(strict_types=1\);' "$FILE"; then
  NOTES="${NOTES}- ${REL} is missing \`declare(strict_types=1);\` (required in application code)."$'\n'
fi
if grep -qE '\\(App|Modules)\\[A-Za-z0-9_\\]+::class' "$FILE"; then
  NOTES="${NOTES}- ${REL} has an inline fully-qualified class name (\\App\\...::class or \\Modules\\...::class). Add a \`use\` import and use the short name."$'\n'
fi

if [ -n "$NOTES" ]; then
  jq -n --arg ctx "PHP convention check:"$'\n'"${NOTES}" '{hookSpecificOutput: {hookEventName: "PostToolUse", additionalContext: $ctx}}'
fi
exit 0
