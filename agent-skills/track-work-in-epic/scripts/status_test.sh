#!/usr/bin/env bash
# Tests for scripts/status with a stub bd on PATH; no real beads server is touched.
set -u
STATUS="$(cd "$(dirname "$0")" && pwd)/status"
T=$(mktemp -d); trap 'rm -rf "$T"' EXIT
fail=0
check() { if grep -qF -- "$2" <<<"$3"; then echo "ok   $1"; else echo "FAIL $1: missing [$2]"; echo "$3" | sed 's/^/     /'; fail=1; fi; }
refute() { if grep -qF -- "$2" <<<"$3"; then echo "FAIL $1: unexpected [$2]"; fail=1; else echo "ok   $1"; fi; }

mkdir -p "$T/bin" "$T/repo/.beads" "$T/global/.beads" "$T/home/.claude/projects"
cat >"$T/bin/bd" <<EOF
#!/usr/bin/env bash
dir=""; while [[ \$# -gt 0 ]]; do [[ \$1 == -C ]] && { dir=\$2; shift; }; shift; done
f="$T/\$(basename "\$dir").json"; [[ -f \$f ]] && cat "\$f" || echo '[]'
EOF
chmod +x "$T/bin/bd"
export PATH="$T/bin:$PATH" HOME="$T/home" SESSION_BEADS_GLOBAL="$T/global" AGENTIC_OVERSEER_STATE="$T/state" CLAUDE_CODE_SESSION_ID=s1
unset AGENTIC_DEV_ROLE BEADS_DIR

out=$(cd "$T/repo" && bash "$STATUS")
check "no epic: full setup" "## Set up the epic" "$out"
check "no epic: names the session label" "label add <epic-id> session:s1" "$out"
check "no epic: picks the repo db" "bd -C $(cd "$T/repo" && pwd -P) create" "$out"

out=$(cd /tmp && bash "$STATUS")
check "no repo db: picks the global db" "bd -C $(cd "$T/global" && pwd -P) create" "$out"

echo '[{"id":"repo-1","status":"open","title":"Repo epic"}]' >"$T/repo.json"
out=$(cd "$T/repo" && bash "$STATUS")
check "epic exists: lists it" "repo-1 [open] Repo epic" "$out"
check "epic exists: short reminder" "Use it." "$out"
refute "epic exists: no setup steps" "## Set up the epic" "$out"

exit $fail
