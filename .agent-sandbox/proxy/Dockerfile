FROM debian:trixie-20261218-slim@sha256:faa19aad47c2bab02ff384beff2e98af8a452d6a089015a639b502e123d48979

ARG SQUID_VERSION=6.13-2+deb13u4

RUN apt-get update \
  && apt-get install -y --no-install-recommends "squid=${SQUID_VERSION}" "squid-common=${SQUID_VERSION}" ca-certificates \
  && rm -rf /var/lib/apt/lists/* \
  && squid -v | head -n1

COPY squid.conf /etc/squid/squid.conf
COPY base-allowlist.txt /etc/squid/base-allowlist.txt

EXPOSE 3128
USER proxy
CMD ["squid", "-N", "-f", "/etc/squid/squid.conf"]
