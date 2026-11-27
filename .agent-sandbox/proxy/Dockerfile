FROM debian:trixie-20261104-slim@sha256:a72b4433de1cf7d6bae0c4cee74d0547f58601a643b3375f070c51600d63b6b2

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
