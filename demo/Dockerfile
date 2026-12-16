FROM composer:2.11.2@sha256:cd3a90dc5624c59a2f9ddf80dad08569f06416db31de519024f249d63bca554b AS composer

# Node 24 LTS for Playwright 1.65, which supports Node 22, 24 and 26; Debian 13 ships Node 20.
FROM node:24.24.0-trixie-slim@sha256:dba4ec110a0d6a2f5c030319586a231e634325e344b80577e25f9cbf303aa6f7 AS node

# VHS records the terminal. PHP runs both stacks of the demo; Node runs Playwright for the original.
# VHS 2 has no Chrome, so libnss3 comes from apt: both browsers of the demo need it to start.
# ca-certificates lets curl download the browser of this package.
FROM ghcr.io/charmbracelet/vhs:v2.0.0@sha256:7aeb3b71e4bb872e0177b6945a622c252ee9ced46b7a0007ede1b96c557799ca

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
