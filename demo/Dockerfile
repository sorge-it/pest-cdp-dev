FROM composer:2.11.2@sha256:cd3a90dc5624c59a2f9ddf80dad08569f06416db31de519024f249d63bca554b AS composer

# VHS records the terminal. PHP runs both stacks of the demo; Node runs Playwright for the original.
# VHS 2 has no Chrome, so libnss3 comes from apt: both browsers of the demo need it to start.
FROM ghcr.io/charmbracelet/vhs:v2.0.0@sha256:7aeb3b71e4bb872e0177b6945a622c252ee9ced46b7a0007ede1b96c557799ca

RUN apt-get update \
 && apt-get install -y --no-install-recommends php-cli php-curl php-mbstring php-xml nodejs npm curl unzip git \
    fonts-noto-color-emoji libnss3 \
 && rm -rf /var/lib/apt/lists/*

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

ENTRYPOINT []
