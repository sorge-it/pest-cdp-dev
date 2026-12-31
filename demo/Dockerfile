FROM composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer

# Node 24 LTS for Playwright 1.65, which supports Node 22, 24 and 26; Debian 13 ships Node 20.
FROM node:24.24.0-trixie-slim@sha256:dba4ec110a0d6a2f5c030319586a231e634325e344b80577e25f9cbf303aa6f7 AS node

# VHS records the terminal. PHP runs both stacks of the demo; Node runs Playwright for the original.
# VHS 2 has no Chrome, so libnss3 comes from apt: both browsers of the demo need it to start.
# ca-certificates lets curl download the browser of this package.
FROM ghcr.io/charmbracelet/vhs:v2.0.1@sha256:fa3ee7d3a83ff04336b62cb9071ba81ad6a8ef3f55942d15b3d3cc40252b961c

RUN apt-get update \
 && apt-get install -y --no-install-recommends php-cli php-curl php-mbstring php-xml ca-certificates curl unzip git \
    fonts-noto-color-emoji libnss3 libstdc++6 \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules/npm /usr/local/lib/node_modules/npm
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
 && node --version

ENTRYPOINT []
