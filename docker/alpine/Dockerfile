# Alpine, on musl, with PHP 8.5. Chrome for Testing does not start there, so `cdp-browser deps`
# installs the chromium of Alpine in the job, as a user runs it. A Dockerfile, so Dependabot
# updates the digests.
FROM composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer

FROM php:8.5.13-cli-alpine@sha256:da21a23e16c35e400bdc9f2e5377fdf89a9c13d32c0dfea9cf65f19349f288d4

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

RUN apk add --no-cache unzip git procps lsof libpng shadow runuser > /dev/null \
    && apk add --no-cache --virtual .build $PHPIZE_DEPS libpng-dev linux-headers > /dev/null \
    && docker-php-ext-install gd pcntl sockets > /dev/null \
    && apk del .build > /dev/null \
    && useradd --create-home tester
