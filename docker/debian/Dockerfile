# Debian 13, on glibc, with the lowest PHP the package requires. `cdp-browser deps` installs the
# libraries of the browser in the job, as a user runs it. A Dockerfile, so Dependabot updates the
# digests.
FROM composer:2.11.2@sha256:cd3a90dc5624c59a2f9ddf80dad08569f06416db31de519024f249d63bca554b AS composer

FROM php:8.4.27-cli@sha256:d63e8b80cd4c6cfd01cfa7c910522e299cdc7ca1a2b6d6563db48df3c17e6c55

COPY --from=composer /usr/bin/composer /usr/local/bin/composer

RUN apt-get -qq update \
    && apt-get -qq install -y --no-install-recommends unzip git procps lsof libpng-dev > /dev/null \
    && rm -rf /var/lib/apt/lists/* \
    && docker-php-ext-install gd pcntl sockets > /dev/null \
    && useradd --create-home tester
