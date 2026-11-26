#!/bin/bash
set -euo pipefail
IFS=$'\n\t'

ALLOWED_DOMAINS=(
  api.anthropic.com
  claude.ai
  claude.com
  platform.claude.com
  mcp-proxy.anthropic.com
  downloads.claude.ai
  storage.googleapis.com
  registry.npmjs.org
  bridge.claudeusercontent.com
  code.claude.com
  github.com
  raw.githubusercontent.com
  api.github.com
  codeload.github.com
  objects.githubusercontent.com
  repo.packagist.org
  packagist.org
)
LOCAL_SERVICES=(postgres valkey)
DOCKER_DNS=127.0.0.11

DOCKER_DNS_RULES=$(iptables-save -t nat | grep "127\.0\.0\.11" || true)
if [ -z "$DOCKER_DNS_RULES" ]; then
  echo "ERROR: no Docker DNS NAT rules found; recreate the container and run this script once" >&2
  exit 1
fi

iptables -F
iptables -X
iptables -t nat -F
iptables -t nat -X
iptables -t mangle -F
iptables -t mangle -X
ipset destroy allowed-domains 2>/dev/null || true

iptables -t nat -N DOCKER_OUTPUT 2>/dev/null || true
iptables -t nat -N DOCKER_POSTROUTING 2>/dev/null || true
echo "$DOCKER_DNS_RULES" | xargs -L 1 iptables -t nat

iptables -A INPUT -i lo -j ACCEPT
iptables -A OUTPUT -o lo -j ACCEPT
iptables -A OUTPUT -p udp -d "$DOCKER_DNS" --dport 53 -j ACCEPT
iptables -A OUTPUT -p tcp -d "$DOCKER_DNS" --dport 53 -j ACCEPT

ipset create allowed-domains hash:net
for domain in "${ALLOWED_DOMAINS[@]}"; do
  ips=$(dig +short A "$domain" | grep -E '^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$' || true)
  if [ -z "$ips" ]; then
    echo "ERROR: cannot resolve $domain" >&2
    exit 1
  fi
  for ip in $ips; do
    ipset add -exist allowed-domains "$ip"
  done
done

GITHUB_META=$(curl -fsS --connect-timeout 10 https://api.github.com/meta)
GITHUB_RANGES=$(printf '%s' "$GITHUB_META" | php -r '$d = json_decode(stream_get_contents(STDIN), true); foreach (["web", "api", "git"] as $k) { foreach ($d[$k] ?? [] as $c) { if (strpos($c, ":") === false) { echo $c, PHP_EOL; } } }' | sort -u)
if [ -z "$GITHUB_RANGES" ]; then
  echo "ERROR: could not read GitHub's published IP ranges" >&2
  exit 1
fi
for cidr in $GITHUB_RANGES; do
  ipset add -exist allowed-domains "$cidr"
done

for service in "${LOCAL_SERVICES[@]}"; do
  ip=$(getent hosts "$service" | awk '{print $1}' | head -n1)
  if [ -z "$ip" ]; then
    echo "ERROR: cannot resolve local service $service" >&2
    exit 1
  fi
  iptables -A OUTPUT -d "$ip" -j ACCEPT
  iptables -A INPUT -s "$ip" -j ACCEPT
done

iptables -P INPUT DROP
iptables -P FORWARD DROP
iptables -P OUTPUT DROP
iptables -A INPUT -m state --state ESTABLISHED,RELATED -j ACCEPT
iptables -A OUTPUT -m state --state ESTABLISHED,RELATED -j ACCEPT
iptables -A OUTPUT -p tcp --dport 443 -m set --match-set allowed-domains dst -j ACCEPT
iptables -A OUTPUT -j REJECT --reject-with icmp-admin-prohibited

must_fail() {
  if curl --connect-timeout 5 -fsS "$1" >/dev/null 2>&1; then
    echo "ERROR: $1 is reachable but must be blocked" >&2
    exit 1
  fi
}
must_succeed() {
  if ! curl --connect-timeout 10 -fsS "$1" >/dev/null 2>&1; then
    echo "ERROR: $1 must be reachable" >&2
    exit 1
  fi
}

must_connect() {
  if ! curl --connect-timeout 10 -sS -o /dev/null "$1" 2>/dev/null; then
    echo "ERROR: cannot connect to $1" >&2
    exit 1
  fi
}

must_fail https://pixelforge.promptedit.dev
must_fail https://example.com
must_fail http://host.docker.internal
must_succeed https://repo.packagist.org/packages.json
must_succeed https://registry.npmjs.org/
must_connect https://github.com
must_connect https://codeload.github.com

echo "firewall ok"
