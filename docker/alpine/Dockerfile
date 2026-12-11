# Alpine, on musl, with PHP 8.5. Chrome for Testing does not start there, so `cdp-browser deps`
# installs the chromium of Alpine in the job, as a user runs it. A Dockerfile, so Dependabot
# updates the digests.
FROM composer:2.11.2@sha256:cd3a90dc5624c59a2f9ddf80dad08569f06416db31de519024f249d63bca554b AS composer

FROM php:8.5.13-cli-alpine@sha256:b9d7db51a2b83c41420ba04de0b90e6078d4b6440e5cc480fc4dc51b18e0b6db

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

RUN apk add --no-cache unzip git procps lsof libpng shadow runuser > /dev/null \
    && apk add --no-cache --virtual .build $PHPIZE_DEPS libpng-dev linux-headers > /dev/null \
    && docker-php-ext-install gd pcntl sockets > /dev/null \
    && apk del .build > /dev/null \
    && useradd --create-home tester
