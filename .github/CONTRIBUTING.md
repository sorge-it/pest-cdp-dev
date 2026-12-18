# Contributing

Report a bug or request a feature with a pull request, not an issue: issues are turned off for this
repository.
For a bug, a pull request with a failing test is enough, even without a fix. Vulnerabilities are
the exception: report them privately, as [SECURITY.md](SECURITY.md) says.

## Setup

You need macOS or Linux, Composer, and PHP 8.4 or later with each extension that
`composer check-platform-reqs --lock` lists, including `ext-posix`, `ext-sockets` and `ext-gd`.
The suite also needs `ext-pcntl`, `ext-pdo_sqlite`, `ps` and `lsof`; on Debian, install the
packages `procps` and `lsof`. Line coverage and mutation testing need pcov. The browser installer
needs `curl`, `unzip` and `zipinfo`.
In Docker on macOS, keep the checkout in the container's file system, not on a bind mount: the
suite puts user data directories and their locks under `.tmp/`, and these locks do not hold on a
bind mount of Docker Desktop.

```sh
composer install
vendor/bin/cdp-browser install
composer test
```

On Linux, run `sudo "$(command -v php)" vendor/bin/cdp-browser deps` before `install`. `deps`
installs the browser's system libraries on a Linux that
[the installer supports](https://github.com/sorge-it/cdp-browser-installer#compatibility). On
another Linux, see [the installer](https://github.com/sorge-it/cdp-browser-installer). On macOS,
skip `deps`.

The suite drives a real browser: the `chrome-headless-shell` of `.chrome-version`. If you skip
`vendor/bin/cdp-browser install`, the first test installs it. On Alpine and other musl systems, see
[the installer](https://github.com/sorge-it/cdp-browser-installer#alpine-and-other-musl-systems).

## Tests

Before you open a pull request, run `composer test` and `composer test:coverage`. `composer test`
runs Pint and Rector in check mode, PHPStan, the type coverage and the suite. The code must pass it
on PHP 8.4 and 8.5 and with Pest 4 and Pest 5. CI runs it on Ubuntu (x64, arm64), on macOS, on
Debian 13 (x64), and on Alpine Linux for musl (x64, arm64, with the system's Chromium).

- The suite runs one test after the other and takes minutes, more under load.
  `vendor/bin/pest --parallel` runs it in one process per core. `composer test` gives the suite
  no time limit.
- `vendor/bin/pest --testsuite=<name>` runs one suite; the table below names them.
- `composer.lock` holds Pest 5. For Pest 4, run this, then `composer test`:

  ```sh
  composer update -W --with pestphp/pest:^4.4 --with pestphp/pest-plugin:^4.0 --with pestphp/pest-plugin-type-coverage:^4.0 --with phpstan/phpstan:2.3.5
  ```

  `git checkout composer.lock && composer install` goes back to Pest 5.

- `composer test:coverage` checks for 100% line coverage and needs pcov. A test that starts a PHP
  process, such as the watchdog test, counts the lines of that process under pcov, not under
  Xdebug.
- `composer test:mutation` runs mutation testing on `src/`, one mutant after the other, and needs
  pcov. It fails below a score of 99%. It takes far longer than `composer test`; the `mutation`
  workflow runs it each week. In a mutant run on a file of `src/`, `Support\Aliases` sets the
  aliases when the package's Pest plugin boots, after Pest Mutate has put the mutated file in
  place, so the class of that file loads from the mutant.
  `Plugin` loads earlier, when Pest creates its plugins, so its mutants run as the original.
- `composer lint` runs Rector, then Pint, and fixes what they find.

The `tests` workflow runs on each pull request, on each push to `main`, on each tag `v*` and each
week. The `pest-plugin-browser API` workflow runs each week, when started by hand, and on a pull
request or a push to `main` that changes `tests/Fixtures/pest-plugin-browser-*.lock`,
`tests/Tools/api.php` or the workflow. The `speed` workflow runs `make -C demo measure`, then
`make -C demo check`, each week, when started by hand, and on a pull request or a push to `main`
that changes `src/`, `demo/`, `composer.json` or the workflow. It fails when the median wall time or
CPU time of this package is not below that of pest-plugin-browser 5.3.0, in 1 or in 4 processes.

`tests` runs the checks on five stacks: `locked`, the versions of `composer.lock` with Pest 5;
`pest-4`, the newest versions that Pest 4 allows; `lowest-pest-4` and `lowest-pest-5`, the lowest
versions that `composer.json` allows with Pest 4 and with Pest 5; and `newest`, the newest versions.
Each stack runs `composer test`, but `newest` runs `composer test:static`, the checks of
`composer test` without the suite, and `composer test:coverage` instead. Each stack but `locked`
audits what it installed. A job of its own runs `composer test:coverage` on the locked versions.
Only CI runs the rest of `tests`: zizmor and actionlint on the workflows, ESLint on the JavaScript
that the package sends to the browser, and `composer validate` and `composer audit` on
`composer.lock`. ESLint runs in Docker, so the package needs no Node:

```sh
docker build --tag eslint docker/eslint
docker run --rm --volume "$PWD:/src:ro" --workdir /src eslint src/Playwright
```

`tests/Fixtures/pest-plugin-browser-4.lock` and `-5.lock` hold the names and the public methods of
each class of pest-plugin-browser 4.3.1 and 5.3.0, as `php tests/Tools/api.php <checkout>` reads
them from the source. The suite compares the list of methods and the list of names of this package
with them. Each class of the original with public methods is in the list of methods or in
`NOT_LISTED` of the test. The `pest-plugin-browser API` workflow compares each API lock with
its tag. Each week it also compares each API lock with the newest release of its major version,
and the released major versions with the API locks. A difference is the signal to update the API
lock, the lists and the README.

The suite drives the real browser against a `php -S` server for `tests/Fixtures/site`, and against
a Laravel app of `orchestra/testbench`. There is one suite per domain, and each runs alone with
`vendor/bin/pest --testsuite=<name>`:

| Suite | What it proves |
|---|---|
| `DropIn` | The names, methods, settings and options of pest-plugin-browser 4.3.1 and 5.3.0, the names and methods as their locks hold them; each link inside the repository from the README, CHANGELOG, CONTRIBUTING and SECURITY |
| `Browser` | The Chrome process and its pipe: start, end, flags, no user data directory and no process left |
| `Page` | `visit()`, the context and device of a page, `script()`, the waits, selectors, actions, assertions and screenshots |
| `Resilience` | A browser that ends, a page that crashes or hangs, a flood of events, parallel workers |
| `App` | The Laravel app of the test, served in the test process |
| `License` | The license of each file: the SPDX tags, `LICENSES/` and `THIRD-PARTY-NOTICES.md` |
| `Example` | The examples of the README: each file runs, and the README shows it as it is |
| `Scope` | Each row out of scope, in [the README](../README.md#scope) and in [Scope](#scope) here, has its guard in `tests/Scope/out.php`, and no guard finds its behavior |

The dist of the package, the archive that Composer installs by default, holds `src/`, `resources/`,
the README, CHANGELOG, LICENSE and `composer.json`. It also holds `LICENSES/`, `NOTICE` and
`THIRD-PARTY-NOTICES.md`, for two reasons. The MIT license asks that each copy of the code of
pest-plugin-browser carry its copyright notice and license. The Apache license asks that each copy
of the code of Playwright carry Playwright's license and notice. `.gitattributes` keeps them in it.

`sorge-it/http-server` has its own suite in
[its repository](https://github.com/sorge-it/http-server).

## Scope

Read [When to use it and when not to](../README.md#when-to-use-it-and-when-not-to) and
[Scope](../README.md#scope) in the README first. I do not merge a feature out of scope.

The repository has rules of its own. They do not change a project that uses the package:

| Behavior | Scope |
|---|---|
| A differential test against pest-plugin-browser in this suite. The comparison runs in `demo/`, by hand and in the `speed` workflow. | out |
| A package in `require` that `src/` does not use | out |

- Each row out of scope, in the README and here, has its guard in
  [`tests/Scope/out.php`](../tests/Scope/out.php): a call that finds the behavior, or, under the key
  `none`, the reason why no call can. A new row out of scope comes with its guard.
- A change that removes a behavior out of scope adds the guard of its row, as above.

### Peers

A pull request keeps the behavior that the peers of the package decide, as the package does.
[Peers](../README.md#peers) names the four layers and the project that decides each behavior.

## Pull requests

### A bug

Open a pull request with:

- a test that fails on `main`, in the suite of its domain (see [Tests](#tests));
- the change, if you have one;
- a description of what went wrong and why the change fixes it, with the platform, the output of
  `php -v` and `composer show pestphp/pest`, and the browser.

If a coding agent drafts the change, review it, understand it and run the tests before you open
the pull request.

### A feature

A feature is welcome when it is within the [scope](#scope). Each method of pest-plugin-browser in
[the API table](../README.md#pest-plugin-browser-api) is built or out of scope. Open a pull
request with the change and its test, and name it in the CHANGELOG. Name the code it takes from
pest-plugin-browser or Playwright in `THIRD-PARTY-NOTICES.md`, with the copyright notice of each new
source. Update each part of the README that the change affects, such as
[the rules for tests](../README.md#rules-for-tests),
[the error messages](../README.md#error-messages) and [the scope](../README.md#scope).

The change keeps the signature of pest-plugin-browser and the behavior that the peers decide; a
difference needs its reason in the README.

### Review

I review a pull request once it is ready for review and the `tests` workflow passes. A bug report
without a fix may fail only in the test it adds. I may close an inactive draft, and I close,
without review, pull requests opened in bulk.
