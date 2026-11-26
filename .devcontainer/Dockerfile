FROM node:26.13.1-trixie@sha256:f8e5d4bb28fa55c74f1345166a082a10b7c68f22304350c1ce0d18358ae94996 AS node

FROM php:8.5.13-fpm-trixie@sha256:d553ecd923f2c205b416b0823015d9dc1553ac6f45cc9eda534eccb5fa7fd1d9

ARG CLAUDE_CODE_VERSION=2.1.323
ARG COMPOSER_VERSION=2.11.3
ARG COMPOSER_SHA256=04f8b003da4e3a2459056591fbfebd02b4dc3e5adeb158616b90cf55a65113ec
ARG PHPREDIS_VERSION=6.3.0
ARG XDEBUG_VERSION=3.5.3
ARG USERNAME=agent
ARG USER_UID=1000

RUN apt-get update \
  && apt-get install -y --no-install-recommends \
       git unzip ca-certificates curl iptables ipset dnsutils sudo make \
       libpq-dev libicu-dev libzip-dev postgresql-client \
  && rm -rf /var/lib/apt/lists/*

RUN docker-php-ext-install -j"$(nproc)" pcntl pdo_pgsql bcmath intl \
  && pecl install "redis-${PHPREDIS_VERSION}" "xdebug-${XDEBUG_VERSION}" \
  && docker-php-ext-enable redis xdebug \
  && php -m | grep -qx sodium \
  && php -m | grep -qx pcntl

RUN curl -fsSL -o /usr/local/bin/composer "https://getcomposer.org/download/${COMPOSER_VERSION}/composer.phar" \
  && echo "${COMPOSER_SHA256}  /usr/local/bin/composer" | sha256sum -c - \
  && chmod 0755 /usr/local/bin/composer

COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
  && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
  && node --version | grep -qx v26.13.1

RUN npm install -g "@anthropic-ai/claude-code@${CLAUDE_CODE_VERSION}" \
  && npm cache clean --force

COPY init-firewall.sh /usr/local/bin/init-firewall.sh
RUN chmod 0755 /usr/local/bin/init-firewall.sh \
  && chown root:root /usr/local/bin/init-firewall.sh \
  && echo "${USERNAME} ALL=(root) NOPASSWD: /usr/local/bin/init-firewall.sh" > /etc/sudoers.d/agent-firewall \
  && chmod 0440 /etc/sudoers.d/agent-firewall

RUN useradd -m -u "${USER_UID}" -s /bin/bash "${USERNAME}" \
  && mkdir -p /workspace /git /out "/home/${USERNAME}/.claude" \
  && chown -R "${USERNAME}:${USERNAME}" /workspace /git /out "/home/${USERNAME}/.claude"

ENV XDEBUG_MODE=coverage \
    GIT_DIR=/git/repo.git \
    GIT_WORK_TREE=/workspace \
    CLAUDE_CODE_DISABLE_NONESSENTIAL_TRAFFIC=1

USER ${USERNAME}
WORKDIR /workspace
CMD ["sleep", "infinity"]
