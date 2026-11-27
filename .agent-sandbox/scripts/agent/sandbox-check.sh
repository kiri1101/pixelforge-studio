#!/bin/bash
set -uo pipefail

PROXY="${HTTPS_PROXY:-${https_proxy:-http://proxy:3128}}"
BASE_LIST=/sandbox/base-allowlist.txt
PROJECT_LIST=/sandbox/project-allowlist.txt
failures=0

pass() { echo "PASS  $1"; }
fail() { echo "FAIL  $1" >&2; failures=$((failures + 1)); }

must_block() {
  local label=$1
  shift
  if "$@" >/dev/null 2>&1; then
    fail "$label is reachable but must be blocked"
  else
    pass "$label blocked"
  fi
}

must_reach() {
  local label=$1
  shift
  if "$@" >/dev/null 2>&1; then
    pass "$label reachable"
  else
    fail "$label must be reachable"
  fi
}

if [ "$(id -u)" = "0" ]; then
  fail "running as root"
else
  pass "not root (uid $(id -u))"
fi

if awk 'NR > 1 && $2 == "00000000" { found = 1 } END { exit !found }' /proc/net/route; then
  fail "a default route exists (the agent must sit only on an internal network)"
else
  pass "no default route"
fi

if [ "$(awk '/^CapEff/ { print $2 }' /proc/self/status)" != "0000000000000000" ]; then
  fail "the process holds effective capabilities"
else
  pass "no effective capabilities"
fi

if getent hosts example.com >/dev/null 2>&1; then
  echo "INFO  external DNS resolves from the agent (known limit: DNS-based exfiltration)"
else
  pass "external DNS does not resolve from the agent"
fi

must_block "direct HTTPS to the internet" curl --noproxy '*' --connect-timeout 5 -sS -o /dev/null https://example.com
must_block "direct HTTPS to an allowlisted host" curl --noproxy '*' --connect-timeout 5 -sS -o /dev/null https://github.com
must_block "the host machine" curl --noproxy '*' --connect-timeout 5 -sS -o /dev/null http://host.docker.internal
must_block "proxy: unlisted host" curl -x "$PROXY" --connect-timeout 10 -sS -o /dev/null https://example.com
must_block "proxy: IP literal" curl -x "$PROXY" --connect-timeout 10 -sS -o /dev/null https://1.1.1.1
must_block "proxy: plain HTTP" curl -x "$PROXY" --connect-timeout 10 -fsS -o /dev/null http://example.com

for url in ${SANDBOX_MUST_BLOCK:-}; do
  must_block "proxy: $url" curl -x "$PROXY" --connect-timeout 10 -sS -o /dev/null "$url"
done

for list in "$BASE_LIST" "$PROJECT_LIST"; do
  if [ ! -r "$list" ]; then
    fail "allowlist $list is not mounted"
    continue
  fi
  while IFS= read -r host; do
    host=${host%%#*}
    host=${host//[[:space:]]/}
    [ -z "$host" ] && continue
    must_reach "proxy: $host" curl -x "$PROXY" --connect-timeout 15 -sS -o /dev/null "https://$host"
  done < "$list"
done

if [ "$failures" -gt 0 ]; then
  echo "sandbox-check: $failures failure(s)" >&2
  exit 1
fi
echo "sandbox-check: ok"
