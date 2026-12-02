#!/usr/bin/env bash
set -u

if [ $# -lt 2 ]; then
  echo "usage: review-gate.sh <patch-dir> <report-file-or-dir>..." >&2
  exit 2
fi

here="$(cd "$(dirname "$0")" && pwd)"
patches="$1"; shift
reports=("$@")
count="$(mktemp)"
trap 'rm -f "$count"' EXIT

section() { printf '\n== %s\n' "$1"; }
hit() { printf '  [%s] %s\n' "$1" "$2"; printf 'x\n' >> "$count"; }

report_files() {
  for r in "${reports[@]}"; do
    if [ -d "$r" ]; then find "$r" -maxdepth 1 -type f \( -name '*.md' -o -name '*.txt' \); else echo "$r"; fi
  done | grep -v '/review-gate-run[^/]*$' | sort -u
}

section "1. Self-reported deviations, breaches and corrections (raise every one)"
while IFS= read -r f; do
  grep -n -iE "deviation|broke rule|rule [1-6] (was )?broken|breach|can.t be undone|after the code|was wrong|correction:|corrected from|from the (regex|implementation|code)('s)? (definition|output|format)|not recorded|wasn.t recorded|by hand|instrumented|skipped|not run here|couldn.t run" "$f" 2>/dev/null \
    | while IFS= read -r line; do hit RAISE "$(basename "$f"):${line:0:220}"; done
done < <(report_files)

section "2. RED evidence that can't prove behaviour (rule 3, INC-12)"
while IFS= read -r f; do
  grep -n -A3 -E "\bRED\b" "$f" 2>/dev/null | grep -iE "No class, trait or method named|has been found|Class \"?[A-Za-z\\\\]+\"? not found|Call to undefined (method|function)|connection refused|Failed to connect|Could not connect" \
    | while IFS= read -r line; do hit HOLLOW-RED "$(basename "$f"):${line:0:220}"; done
done < <(report_files)

section "2b. Mutation runs that tested nothing (rule 3, INC-18)"
while IFS= read -r f; do
  grep -n -iE "\b0 Mutations for 0 Files|Mutations:[[:space:]]+0 tested|\"mutations\":[[:space:]]*0\b" "$f" 2>/dev/null \
    | while IFS= read -r line; do hit EMPTY-MUTATION "$(basename "$f"):${line:0:220}"; done
done < <(report_files)

section "3. Patches: authors, protected paths, comments, directives, floats"
owner_email="$(git config user.email)"
for p in "$patches"/*.patch; do
  [ -e "$p" ] || continue
  name="$(basename "$p")"
  grep -E '^From: ' "$p" | grep -vF "<$owner_email>" | while IFS= read -r l; do hit AUTHOR "$name: $l"; done
  grep -E '^(\+\+\+|---) [ab]/(\.agent-sandbox/|agent-sandbox\.|\.github/|\.devcontainer/|compose\.agent\.yml|docker/postgres/init-roles\.sql|docs/versions\.md|docs/incidents/|scripts/owner/|\.git/)' "$p" \
    | while IFS= read -r l; do hit PROTECTED "$name: $l"; done
  if ! comments="$(awk -f "$here/comment-lines.awk" "$p")"; then
    hit GATE-ERROR "$name: the comment check failed to run"
  fi
  if [ -n "$comments" ]; then
    if printf '%s\n' "${REVIEW_GATE_UPSTREAM:-}" | tr ',' '\n' | grep -qxF "$name"; then
      printf '  [info] %s: %d comment lines in upstream code named in REVIEW_GATE_UPSTREAM (not agent-authored)\n' "$name" "$(printf '%s\n' "$comments" | grep -c .)"
    else
      printf '%s\n' "$comments" | while IFS= read -r l; do hit COMMENT "$name: ${l:0:200}"; done
    fi
  fi
  grep -E '^\+' "$p" | grep -E 'phpstan-ignore|eslint-disable|oxlint-disable|@ts-ignore|@ts-expect-error|->skip\(|->todo\(|check=skip|hadolint ignore|@infection-ignore' \
    | while IFS= read -r l; do hit DIRECTIVE "$name: ${l:0:200}"; done
  awk '/^\+\+\+ b\//{f=substr($2,3)} /^\+[^+]/{print f"\t"$0}' "$p" | grep -E '^app/' | grep -E '\(float\)|floatval\(|\bround\(|number_format\(|decimal:[0-9]' \
    | while IFS= read -r l; do hit MONEY "$name: ${l:0:200}"; done
done

section "4. Test-first order visible in the patches (rule 3, INC-12 G2)"
for p in "$patches"/*.patch; do
  [ -e "$p" ] || continue
  name="$(basename "$p")"
  impl=$(grep -cE '^\+\+\+ b/(app|scripts|database)/' "$p")
  tests=$(grep -cE '^\+\+\+ b/tests/' "$p")
  if [ "$impl" -gt 0 ] && [ "$tests" -gt 0 ]; then
    hit ORDER "$name: implementation and tests in one commit; the failing-tests-first commit isn't visible"
  fi
done

section "5. Tests that arrive after the code they cover (rule 3, INC-17)"
changed=""
for p in "$patches"/*.patch; do
  [ -e "$p" ] || continue
  name="$(basename "$p")"
  type="$(grep -m1 '^Subject:' "$p" | sed -E 's/^Subject: (\[PATCH[^]]*\] )?//' | grep -oE '^[a-z]+')"
  impl=$(grep -cE '^\+\+\+ b/(app|scripts|database)/' "$p")
  tests=$(grep -cE '^\+\+\+ b/tests/' "$p")
  if [ "$impl" -eq 0 ] && [ "$tests" -gt 0 ] && [ -n "$changed" ]; then
    body="$(grep -E '^(\+\+\+ b/|\+)' "$p")"
    covered="$(printf '%s\n' "$body" | grep -oE 'covers\([^)]*\)' | grep -oE '[A-Z][A-Za-z0-9_]*' | sort -u)"
    printf '%s\n' "$changed" | while IFS='|' read -r ident origin; do
      [ -n "$ident" ] || continue
      if { [ -n "$covered" ] && printf '%s\n' "$covered" | grep -qxF "$ident"; } || { [ -z "$covered" ] && printf '%s\n' "$body" | grep -qwF "$ident"; }; then
        hit ORDER-LATE "$name: test-only commit after $origin, which changed $ident; this test reached the RED gate after the code"
        break
      fi
    done
  fi
  case "$type" in feat|fix|refactor|perf)
    for f in $(grep -oE '^\+\+\+ b/(app|scripts|database)/[^ ]+\.php' "$p" | sed 's#^+++ b/##'); do
      changed="$changed$(basename "$f" .php)|$name"$'\n'
      for c in $( { grep -oE '^\+.*\b(class|enum|trait|interface) [A-Z][A-Za-z0-9_]*' "$p"; [ -f "$f" ] && grep -oE '\b(class|enum|trait|interface) [A-Z][A-Za-z0-9_]*' "$f"; } | grep -oE '[A-Z][A-Za-z0-9_]*$' | sort -u); do
        changed="$changed$c|$name"$'\n'
      done
    done;;
  esac
done

findings=$(grep -c . "$count")
printf '\n== %d finding(s). Every one is raised to the owner with a ruling before any code review.\n' "$findings"
[ "$findings" -eq 0 ]
