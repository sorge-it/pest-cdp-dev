# The browser tests of the project that PROJECT names, with the pest-plugin-browser of its lock
# (target original) and with this package in its place (target cdp). The build clones each project at
# a fixed commit.
ARG PROJECT=relaticle

FROM composer:2.11.3@sha256:7300b1d7254fa3d1db0d6b30f006f7898fc768f28db6720607cb66e59566032f AS composer
FROM node:24.24.0-trixie-slim@sha256:fc3d17e5f2086c620cceb5410af6a7b1e44e6e3079865fbd991101784c896fe6 AS node
FROM mlocati/php-extension-installer:2@sha256:584fcc217b94a10187367552f6571cd8680ee4bf22bd752f1087a7d55e35e7de AS extensions

FROM php:8.5.13-cli-trixie@sha256:e33c9c494e41d56e18c4e9609b98dbdeac68682916cd7d2917582492a6e15618 AS base
SHELL ["/bin/bash", "-euo", "pipefail", "-c"]
COPY --from=composer /usr/bin/composer /usr/local/bin/composer
COPY --from=extensions /usr/bin/install-php-extensions /usr/local/bin/
COPY --from=node /usr/local/bin/node /usr/local/bin/node
COPY --from=node /usr/local/lib/node_modules /usr/local/lib/node_modules
RUN ln -s ../lib/node_modules/npm/bin/npm-cli.js /usr/local/bin/npm \
 && ln -s ../lib/node_modules/npm/bin/npx-cli.js /usr/local/bin/npx \
 && apt-get -qq update \
 && apt-get -qq install -y --no-install-recommends git unzip procps openssh-client postgresql redis-server > /dev/null \
 && npx --yes playwright@1.65.1 install-deps chromium > /dev/null \
 && rm -rf /var/lib/apt/lists/* /root/.npm \
 && install-php-extensions bcmath exif gd imagick intl pcntl pdo_mysql pdo_pgsql redis sockets zip > /dev/null \
 && echo 'memory_limit=2G' > /usr/local/etc/php/conf.d/works-with.ini \
 && useradd --create-home tester && install -d -o tester /project /output
USER tester
ENV HOME=/home/tester PATH=/usr/lib/postgresql/17/bin:$PATH PGDATA=/home/tester/postgres \
    PLAYWRIGHT_BROWSERS_PATH=/home/tester/playwright CDP_BROWSER_PATH=/home/tester/cdp-browser \
    COMPOSER_NO_INTERACTION=1 COMPOSER_PROCESS_TIMEOUT=0 npm_config_audit=false npm_config_fund=false npm_config_update_notifier=false
RUN initdb --username=postgres --auth=trust --encoding=UTF8 --locale=C.UTF-8 > /dev/null
WORKDIR /project

FROM base AS relaticle
ADD --chown=tester --keep-git-dir=true https://github.com/relaticle/relaticle.git#8d0ce27fb11214278263d28558275ba15d9f841e .
ENV DATABASE=relaticle_testing TESTS="tests/Browser --configuration phpunit.ci.xml --no-tia"
RUN composer install --no-progress --prefer-dist && cp .env.ci .env && php artisan key:generate && php artisan passport:keys --force
RUN npx --yes pnpm@12.30.1 install --frozen-lockfile && npx pnpm@12.30.1 run build
RUN RELATICLE_FEATURE_EMAIL_INTEGRATION=true php artisan docs:search-records && node packages/Cloud/bin/build-docs-search.mjs public/pagefind

FROM base AS trypost
ADD --chown=tester --keep-git-dir=true https://github.com/trypostit/trypost.git#48f59545ef2f12db3eb65113ed29c4ec01de9f38 .
ENV DATABASE=trypost_test DB_USERNAME=postgres TESTS="tests/Browser --no-tia"
RUN cp .env.ci .env && composer install --no-progress --prefer-dist && php artisan key:generate && php artisan passport:keys --force
RUN npm ci && npm run build

FROM base AS coolify
ADD --chown=tester --keep-git-dir=true https://github.com/coollabsio/coolify.git#28de2d2097845284b28138e28c0683b8d73a10cb .
# Without the tests that wait forever with pest-plugin-browser 4: the run would not end.
ENV TESTS="tests/v4/Browser --filter=/^(?!.*(\
cancels.editing.without.saving|edits.a.token.from.the.token.list|edits.Compose.application.domain.redirects|\
uses.compact.application.domains|uses.compact.preview.domains|cancels..deletes.the.account|switches.back.to.the.built.in.Dark|\
reflects.application.UI.docker.run.options|updates.deploy.relevant.fields|creates.a.file.with.the.typed.name|\
toggles.the.checkbox.even.when|inherits.the.internal.port|keeps.domain.settings.out.of.the.overview|\
renders.an.automatically.added.redirect|keeps.the.active.input.focused|sorts.the.top.paths.table))/"
RUN composer install --no-progress --prefer-dist
RUN npm ci && npm run build

FROM ${PROJECT} AS original
RUN npx playwright install --only-shell chromium
COPY run.php /works-with/
ENTRYPOINT ["php", "/works-with/run.php", "original"]

FROM original AS cdp
COPY --from=package composer.json /package/
COPY --from=package resources /package/resources
COPY --from=package src /package/src
# A stable version, as a project can refuse a development version. No update scripts of the project:
# they can need its development environment.
RUN composer config repositories.package '{"type": "path", "url": "/package", "options": {"symlink": false, "versions": {"sorge-it/pest-plugin-browser-cdp": "1.999.0"}}}' \
 && composer remove --dev --no-update pestphp/pest-plugin-browser \
 && composer require --dev --no-progress --no-scripts sorge-it/pest-plugin-browser-cdp:1.999.0 \
 && composer dump-autoload \
 && test ! -e vendor/pestphp/pest-plugin-browser
# Both packages run the version of Chrome that the Playwright of the project installs.
RUN chrome=$(find "$PLAYWRIGHT_BROWSERS_PATH" -name '*headless*shell' -type f -executable) \
 && vendor/bin/cdp-browser pin "$("$chrome" --version | grep -oE '[0-9]+(\.[0-9]+){3}')" \
 && vendor/bin/cdp-browser install \
 && rm -rf "$PLAYWRIGHT_BROWSERS_PATH" node_modules/playwright node_modules/playwright-core
ENTRYPOINT ["php", "/works-with/run.php", "cdp"]
