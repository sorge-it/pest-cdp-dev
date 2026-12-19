# Pest browser tests without Node or Playwright

[![Tests](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/tests.yml?query=branch%3Amain)
[![pest-plugin-browser API](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/pest-plugin-browser.yml/badge.svg?branch=main)](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/pest-plugin-browser.yml?query=branch%3Amain)
[![Latest Version](https://img.shields.io/packagist/v/sorge-it/pest-plugin-browser-cdp)](https://packagist.org/packages/sorge-it/pest-plugin-browser-cdp)
[![PHP Version](https://img.shields.io/packagist/dependency-v/sorge-it/pest-plugin-browser-cdp/php)](composer.json)
[![License](https://img.shields.io/packagist/l/sorge-it/pest-plugin-browser-cdp)](LICENSE)

**Pest browser tests without Node or Playwright: 38% less wall time and 47% less CPU time than
pest-plugin-browser with Playwright, for the same 100 demo tests in 4 processes.**
`pest-plugin-browser-cdp` replaces
[pest-plugin-browser](https://github.com/pestphp/pest-plugin-browser) 4.x and 5.x up to 5.3.x, on
PHP 8.4 or later, and drives Chrome or Chromium from PHP over the Chrome DevTools Protocol (CDP), by
default the headless Chrome `chrome-headless-shell`.

It is for projects that run end-to-end (E2E) browser tests in Chrome or Chromium, on Pest 4 from
4.4, or Pest 5, on macOS or Linux, and whose CI or Docker image has Node only for Playwright. It
does not run on Windows and does not drive Firefox or Safari; see
[when to use it and when not to](#when-to-use-it-and-when-not-to). After the switch, the test image
needs no Node, no npm package `playwright` and no `npx playwright install`. Your asset build, for
example with Vite, may still need Node; run it in a separate stage or job.

![The same 100 Pest browser tests in 4 processes with pest-plugin-browser 5.3.0 and Playwright, then with pest-plugin-browser-cdp: 6.1 s of wall time instead of 9.9 s, 12.5 s of CPU time instead of 23.7 s, 569 MB of memory instead of 762 MB, and nothing left after the run with either stack; the GIF plays at twice the speed](https://raw.githubusercontent.com/sorge-it/pest-plugin-browser-cdp/main/demo/output/demo.gif)

The demo runs the same 100 tests against a small shop in 4 processes with each stack. In the medians
of 5 runs in Docker with 4 CPUs, pest-plugin-browser 5.3.0 needs 9.9 s of wall time and 23.7 s of
CPU time, this package 6.1 s and 12.5 s ([measurements](#measurements)). The
[`speed` workflow](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/speed.yml?query=branch%3Amain)
measures both stacks again on a GitHub runner and fails when this package does not need less wall
time and less CPU time.

**Built for AI coding agents and CI.** A wait that times out, and a path in a test that no Laravel
app serves, each fail with a message that names the cause ([error messages](#error-messages)).
No process is left running after the run ([B1 and B5](#browser-process)), and the next browser
start removes a user data directory that a killed run left behind ([B2](#browser-process)).

- **Testing a Laravel app?** Replace pest-plugin-browser with this package. `visit('/')` opens one
  of your app's routes, and the page sees the test's `RefreshDatabase` transaction, its
  `actingAs()` user and its fakes; see [a test with Laravel](#a-test-with-laravel).
- **Testing another app with Pest?** `visit()` takes the full URL of your running app; see
  [a test without Laravel](#a-test-without-laravel).
- **Using Laravel Dusk?** This package does not run Dusk tests: it has pest-plugin-browser's API,
  not Dusk's; see [comparison](#comparison-with-pest-plugin-browser-and-laravel-dusk).

The API, its names and its behavior come from pest-plugin-browser by the Pest team. This package
follows them and takes the code it reuses under its license; see [license](#license).
[`chrome-php/chrome`](https://github.com/chrome-php/chrome) is the CDP client.

## Contents

1. [Why this exists](#why-this-exists)
2. [Installation](#installation)
3. [Quick start](#quick-start)
4. [Examples](#examples): [with Laravel](#a-test-with-laravel),
   [without Laravel](#a-test-without-laravel), [a failed assertion](#a-failed-assertion)
5. [Rules for tests](#rules-for-tests), with [error messages](#error-messages)
6. [When to use it and when not to](#when-to-use-it-and-when-not-to), with [scope](#scope)
7. [Comparison with pest-plugin-browser and Laravel Dusk](#comparison-with-pest-plugin-browser-and-laravel-dusk)
8. [Measurements](#measurements)
9. [Configuration](#configuration)
10. [pest-plugin-browser API](#pest-plugin-browser-api), with [Livewire](#livewire)
11. [How it works](#how-it-works): [peers](#peers), [classes and aliases](#classes-and-aliases),
    [page context](#page-context), [browser flags](#browser-flags),
    [differences on purpose](#differences-on-purpose), [limits](#limits),
    [app server](#app-server), [calls and retries](#calls-and-retries),
    [parallel workers](#parallel-workers), [browser process](#browser-process),
    [browser connection](#browser-connection) and
    [selectors, actions and screenshots](#selectors-actions-and-screenshots)
12. [Security](#security)
13. [Requirements](#requirements)
14. [Support](#support)
15. [License](#license), with [trademarks](#trademarks)
16. [About the author](#about-the-author)

Sections 1 to 8 are for users. Sections 9 to 13 are the reference documentation. Sections 14 to 16
are about the project.

## Why this exists

I built this because my browser tests left Playwright's Node servers behind on Debian; 5.3.0 fixed
that case, but a `SIGTERM` still leaves one ([B5](#browser-process)).
— [Stefan Sorge](#about-the-author)

"The original" means pest-plugin-browser. It starts its Playwright server through a shell. That
server runs on Node, and this README calls it the Node server. PHP sends each call over a WebSocket
to Node, and Node sends it to Chrome over CDP. Each step costs memory and CPU, and each step can
fail. This package removes the middle step: PHP speaks CDP to Chrome. The
[measurements](#measurements) show what the middle step costs.

**Known problems.** These are reports against the original: pull requests to pest-plugin-browser
and issues in Pest and Playwright, as of 2026-12-08. Each ID in the list below links to the table
of its rule, which names the fix in this package and the reports; a test with the same ID covers it.

Not fixed in a release of pest-plugin-browser, though some of the reports are closed:

- **The Node server's protocol can change** between minor versions, as Playwright 1.62
  did for pest-plugin-browser 5.0.0 ([C1](#browser-connection)).
- **A wait does not wait:** `waitForEvent()` returns at once ([C4](#browser-connection)).
- **A call without a response waits forever** ([C6](#browser-connection)).
- **No Alpine Linux:** [Playwright 1.65.1](https://github.com/microsoft/playwright/blob/v1.65.1/docs/src/docker.md#alpine)
  does not support musl ([C8](#browser-connection)).
- **Parallel runs** share one state file ([W3](#parallel-workers)), and a child of
  `pcntl_fork()` closes its parent's browser ([B3](#browser-process)).
- **The app server** sends a file in `public/` chunked, without `Content-Length`, unless its name
  ends in `.js` ([A4](#app-server)).
- **A `SIGTERM` to the run**, as CI sends to cancel a job, leaves the Node server running
  ([B5](#browser-process), [Pest #1825](https://github.com/pestphp/pest/issues/1825)).

Reports against Playwright describe Chrome processes that stay after Ctrl+C or a crash, user data
directories that stay after `SIGKILL`, and a hung Chrome that blocks the run
([B1, B2 and B4](#browser-process)). These reports are closed: two as completed, the others as
not planned or as duplicates. This package handles each case itself.

Fixed in a release: 5.0.0 fixed part of [R1](#calls-and-retries). 5.0.1 fixed [A6](#app-server).
5.1.0 fixed [A1](#app-server), [A8](#app-server) and [A10](#app-server), and parts of
[A9](#app-server) and [R1](#calls-and-retries). 5.2.0 fixed [A2](#app-server),
[C3](#browser-connection) and [R3](#calls-and-retries), and parts of [A5](#app-server),
[A9](#app-server), [C5](#browser-connection), [C7](#browser-connection), [R1](#calls-and-retries),
[R5](#calls-and-retries) and [W3](#parallel-workers). 5.3.0 fixed [A3](#app-server),
[A5](#app-server), [C2](#browser-connection), [R2](#calls-and-retries), [R4](#calls-and-retries),
[R5](#calls-and-retries), [W1](#parallel-workers) and [W2](#parallel-workers), and parts of
[A9](#app-server), [B5](#browser-process), [C4](#browser-connection), [C5](#browser-connection),
[R1](#calls-and-retries) and [W3](#parallel-workers). amphp/http-server 3.4.7 fixed
[A7](#app-server); 5.3.0 requires it, and a new install of 4.3.1 gets it. [R5](#calls-and-retries)
was reported against 5.0.1: 5.2.0 catches an unhandled rejection, and 5.3.0 has the page report each
error to PHP through a binding. Pest 4 needs the 4.x line, and 4.3.1 has none of these fixes except
[A7](#app-server). This package solves these problems on Pest 4 too.

## Installation

You need PHP 8.4 or later with `ext-fileinfo`, `ext-posix`, `ext-sockets` and `ext-zlib`, macOS
(tested on arm64) or Linux with glibc (on musl, with the system's Chromium), and
[Pest](https://pestphp.com/docs/installation) 4 from 4.4, or Pest 5; see
[requirements](#requirements) and, before the first run, [security](#security).

1. Replace pest-plugin-browser. This package replaces it in Composer, so remove it first, if your
   project has it:

   ```sh
   composer remove --dev pestphp/pest-plugin-browser
   composer require --dev sorge-it/pest-plugin-browser-cdp
   ```

2. On Linux only: install the browser's system libraries and `curl`, `unzip` and `zipinfo`, which
   `pin` and `install` need. `deps` needs root; as root, drop `sudo`. On macOS, skip this step.

   ```sh
   sudo "$(command -v php)" vendor/bin/cdp-browser deps
   ```

   - On Debian 13 and Ubuntu 24.04 or later, `deps` installs them through apt. It knows only the
     package names in use since the 64-bit `time_t` transition. On an older release or without apt,
     install `curl`, `unzip` and `zipinfo`, do steps 3 and 4, then install the libraries that `ldd`
     lists as `not found` for each path that `install` prints.
   - On Alpine Linux, `deps` installs the system's `chromium` and `chromium-chromedriver` through
     apk, but not `curl`, `unzip` or `zipinfo`. Skip step 3, and set
     `CDP_BROWSER_CHROME=/usr/bin/chromium` and `CDP_BROWSER_CHROMEDRIVER=/usr/bin/chromedriver`
     for step 4 and for each test run;
     `install` then only checks this pair and downloads nothing.

3. Pin the browser:

   ```sh
   vendor/bin/cdp-browser pin <version>
   ```

   `<version>` is a version of Chrome for Testing; the
   [Chrome for Testing dashboard](https://googlechromelabs.github.io/chrome-for-testing/) lists the
   current Stable. `pin` writes `.chrome-version`: the version and the SHA-256 checksum of each
   archive. Commit this file. The package reads `.chrome-version` in the working directory and
   does not ship one. To compute each checksum, `pin` downloads the archives of all four platforms
   once.

4. Install the browser:

   ```sh
   vendor/bin/cdp-browser install
   ```

   Without `install`, the first call after a run's first `visit()` downloads and installs the
   pinned browser and its ChromeDriver; it prints nothing while it downloads. Without
   `.chrome-version`, that call fails and names the file.

   So run `install` as a step of its own in CI, and before a run with `--parallel` or under a time
   limit, such as a CI step's timeout or a coding agent's shell-tool timeout. Give `install`
   a time limit of its own that is longer than the download takes;
   [browser process](#browser-process) says how the installer ends with the run.

5. Let Pest run the browser tests. A new Laravel app runs only `tests/Unit` and `tests/Feature`:
   without this step, `vendor/bin/pest` passes and runs no browser test. Add a test suite to
   `phpunit.xml`:

   ```xml
   <testsuite name="Browser">
       <directory>tests/Browser</directory>
   </testsuite>
   ```

   Skip this if a suite already covers all of `tests/`, as the `./tests` suite of `pest --init`
   does outside Laravel.

   With Laravel, add `'Browser'` to the `in()` that extends your `TestCase` in `tests/Pest.php`:

   ```php
   pest()->extend(Tests\TestCase::class)->in('Feature', 'Browser');
   ```

`install` puts the browser in `CDP_BROWSER_PATH` when it is set, otherwise in the user's cache
directory, `~/.cache/cdp-browser` by default. The installer shows how to cache it in
[GitHub Actions](https://github.com/sorge-it/cdp-browser-installer#github-actions) and describes its
[cache directory](https://github.com/sorge-it/cdp-browser-installer#cache-directory).

`pin`, and `install` of the pinned browser, stop when they run as root, because a file that root
owns breaks the next run as the test user. Where root installs the browser, as in a `RUN` step of a
Dockerfile for CI, add `--allow-root`. Set `CDP_BROWSER_PATH` to a directory that the test user can
read, so that the tests find the browser that root installed:

```dockerfile
# after composer install and COPY .chrome-version
ENV CDP_BROWSER_PATH=/opt/cdp-browser
RUN vendor/bin/cdp-browser deps && vendor/bin/cdp-browser install --allow-root
```

Run the container with an init process, such as `docker run --init`; see
[requirements](#requirements).

To use the system's browser instead of the pinned one, on any platform, set
`CDP_BROWSER_CHROME` to its path, together with `CDP_BROWSER_CHROMEDRIVER`. Then the package does
not read `.chrome-version`, and `install` only checks both paths.

The browser and the commands come from
[`sorge-it/cdp-browser-installer`](https://github.com/sorge-it/cdp-browser-installer).

## Quick start

After the installation, a pest-plugin-browser test runs unchanged within the
[rules for tests](#rules-for-tests). With Laravel, save this test as
`tests/Browser/HomePageTest.php`:

```php
<?php

declare(strict_types=1);

it('shows the home page', function (): void {
    visit('/')->assertSee('Documentation')->assertNoJavaScriptErrors();
});
```

The home page of a new Laravel app shows `Documentation`; if yours does not, replace it with text
from your home page. Run the test:

```sh
vendor/bin/pest tests/Browser/HomePageTest.php
```

With Laravel, `visit('/')` opens a route of the app: a URL that starts with `/` goes to the app of
the test. Without Laravel, `visit()` takes a full URL; see
[a test without Laravel](#a-test-without-laravel). A URL without a scheme, such as
`example.com/shop`, gets `https://`.

## Examples

The suite of this package runs each test of this section, and a test checks that this README
shows it as it is.

### A test with Laravel

The test creates a user in the `RefreshDatabase` transaction and logs in as that user with
`actingAs()`. The page sees both, because the package serves the app from the test process, as
pest-plugin-browser does. A server in another process, such as `php artisan serve`, cannot see a
transaction that the test has not committed.

The test needs the `users` table, the `User` model and the `UserFactory` of a new Laravel app
without a starter kit. Do step 5 of [installation](#installation) first. Save the test as
`tests/Browser/DashboardTest.php`:

```php
<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('greets the user of the test on the dashboard', function (): void {
    $user = User::factory()->createOne(['name' => 'Ada Lovelace']);

    $this->actingAs($user);

    visit('/dashboard')
        ->assertSee('Hello, Ada Lovelace')
        ->assertNoJavaScriptErrors();
});
```

Add the route `/dashboard`, which greets the user who is logged in, to `routes/web.php`. Keep each
`use` line once: a new app already imports `Route`.

```php
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;

Route::get('/dashboard', static function (): string {
    $user = Auth::user();
    assert($user instanceof User);

    return '<h1>Hello, '.e($user->name).'</h1>';
})->middleware('auth');
```

The suite runs the test as
[`tests/Example/Laravel/DashboardTest.php`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Example/Laravel/DashboardTest.php),
against the app in
[`tests/Example/TestCase.php`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Example/TestCase.php)
with the route in
[`tests/Example/routes/web.php`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Example/routes/web.php).

### A test without Laravel

Without Laravel, the package serves no app. The page `public/products.html` shows three products,
and three more after each click on **Load more**; copy it from
[`tests/Fixtures/site/products.html`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Fixtures/site/products.html).
Save the test as `tests/Browser/ProductsTest.php`, and do step 5 of [installation](#installation):

```php
<?php

declare(strict_types=1);

it('shows more products after a click on Load more', function (): void {
    visit((getenv('APP_URL') ?: 'http://127.0.0.1:8000').'/products.html')
        ->assertSee('Product 3')
        ->assertDontSee('Product 4')
        ->click('Load more')
        ->assertSee('Product 6')
        ->assertNoJavaScriptErrors();
});
```

The suite runs it as
[`tests/Example/WithoutLaravel/ProductsTest.php`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Example/WithoutLaravel/ProductsTest.php),
against [`tests/Fixtures/site/products.html`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Fixtures/site/products.html).

Start your app, give its URL to the test, here through `APP_URL`, and stop the app after the run:

```sh
php -S 127.0.0.1:8000 -t public > /dev/null 2>&1 & server=$!
APP_URL=http://127.0.0.1:8000 vendor/bin/pest; rc=$?
kill "$server"; [ "$rc" -eq 0 ]
```

### A failed assertion

When the click loads nothing, the test fails at `assertSee('Product 6')`. The message names the
text, the URL and the screenshot, and adds the page's console logs and JavaScript errors, if
there are any:

```text
Expected to see text [Product 6] on the page initially with the url [http://127.0.0.1:8000/products.html], but it was not found or not visible. A screenshot of the page has been saved to [Tests/Browser/Screenshots/it_shows_more_products_after_a_click_on_Load_more].

The following console logs were found:
- 3 products shown
```

The wording is pest-plugin-browser's, with its capital `T` and without `.png`: the file is
`tests/Browser/Screenshots/<name>.png`. A test checks the message against the example's page.

## Rules for tests

| Rule | What happens otherwise |
|---|---|
| Leave out the settings of `pest()->browser()`, the options of `visit()` and the selector engines that [scope](#scope) marks `out` | The call throws a `NotImplementedException` that names the section Scope. |
| Let Pest run `tests/Browser`, as step 5 of [installation](#installation) says | `vendor/bin/pest` passes and runs no browser test. |
| With Laravel, let each browser test extend your `TestCase`, as step 5 says | The test fails before `visit('/dashboard')` or at the first call after it: the path needs the Laravel app of the test. |
| Give each method with a selector, such as `click()`, the whole text of an element, `@name`, an `id`, a `name`, or a Playwright selector that matches one element, such as CSS or `role=button[name="Save"]`. To take one of several matches, add `>> nth=N` to a Playwright selector, such as `role=button[name="Delete"] >> nth=1`. [Selectors, actions and screenshots](#selectors-actions-and-screenshots) names the methods that count or look inside every match, such as `assertPresent()`, `assertCount()` and `assertSeeIn()` | A Playwright selector that matches two elements fails, and a substring of an element's text matches nothing. |
| Write `:root main` for a tag, and `[name="user[email]"]` for a name with `[`. A selector that starts with `#`, `.` or `[` is a Playwright selector, such as CSS. So is one that holds one of `[ ] # > + ~ : * \| ^ , = ( )`, or a `.` before a letter, `_` or `-`, unless it ends with `[]`, as `items[]` does. Write `text="Delete (3)"` for a text with one of these characters; it finds an element that holds that text itself, not in a child element | `button` or `nav a` is read as an `id`, a `name` or the text of an element. Then `click()` waits until the timeout; for a single word such as `button`, it names `:root button` when the tag matches a visible element. `assertMissing()` passes, and `assertSeeIn('main', …)` and `assertPresent('main')` fail although the element is there. A name with `[`, such as `user[email]`, is read as a Playwright selector, and so is a text with one of these characters, such as `Delete (3)`. |
| Give `withHost()` a name below `.localhost`, such as `app.localhost`, or a name that DNS or `/etc/hosts` resolves to `127.0.0.1` | The page does not open: the browser names `net::ERR_NAME_NOT_RESOLVED`. |
| Build your assets before the run, for example with `npm run build` | `@vite` throws [`ViteManifestNotFoundException`](https://github.com/laravel/framework/blob/v13.43.0/src/Illuminate/Foundation/Vite.php) ("Vite manifest not found at: …"), and the page shows the app's error page. |
| Fill a field with `fill()` or `type()`, a select with `select()`, a checkbox with `check()` or `uncheck()`, a radio with `radio()` and a file input with `attach()`, not with `script()` | A value set with `script()` fires no `input` event, so a component that listens for it does not see the value. `fill()` refuses a select, a checkbox, a radio and a file input. |
| Commit `.chrome-version`, unless `CDP_BROWSER_CHROME` and `CDP_BROWSER_CHROMEDRIVER` are set, and run Pest in the directory that holds it | The first call after `visit()` fails and names the file. |
| Run `vendor/bin/cdp-browser install` as a step of its own before a run with `--parallel` or under a time limit, as step 4 of [installation](#installation) says | The first browser start downloads the browser and prints nothing; when a time limit ends the run, the next run downloads again what it had not finished ([browser process](#browser-process)). |
| Run `pin` and `install` as the test user; add `--allow-root` only where root installs the browser | `pin`, and `install` of the pinned browser, stop, because a file that root owns breaks the next run as the test user. |
| For `headed()`, `--headed`, `--debug` and a test with `debug()`, set `CDP_BROWSER_CHROME` and `CDP_BROWSER_CHROMEDRIVER` to a Chrome with a window and a ChromeDriver, as [configuration](#configuration) shows; on Linux, also run an X server, for example with `xvfb-run` | The browser does not start: the message names `CDP_BROWSER_CHROME`; without an X server, the message is Playwright's. |
| Set flags in `tests/Pest.php`, before the first `visit()` | A browser with other flags restarts at the next `visit()`, and the old browser's pages close. |
| Start a container with an init process, such as `docker run --init` or `init: true` in Docker Compose | Each browser start leaves zombie processes when process 1, such as `tail -f /dev/null`, does not reap them. |
| With Laravel, keep a request body under 8 MB, or raise the limit with `Limits::setRequestBody()`, and keep it under the `post_max_size` of the PHP that runs Pest; keep a file under its `upload_max_filesize` ([A8 and A9](#app-server)) | The page gets a 413; over `post_max_size`, the 413 comes from the app, as in production. A file over `upload_max_filesize` gets an error. |
| Keep a screenshot under 16 MB, with `fullPage: false` for the viewport, or raise the limit with `Limits::setMessage()` | `screenshot()` fails at once and names `Limits::setMessage()`. |
| Between an action that calls `fetch()`, such as a `wire:click` of Livewire, and a check of the server, such as `assertDatabaseHas()`, wait on the page for the response, for example with `assertSee()` of text that only the response shows. This holds with Laravel, and for any app with `httpCredentials` or the credentials of `proxy` | The app server answers a request only while the test process waits for the browser. With credentials, Chrome holds each request of the page until the test process reads the browser again. So the check can run before the request reaches the server, and the test passes or fails by chance. A call that passes at once, such as `assertSee()` of text that was there before the action, does not wait for the request. With a timeout of 1000 ms or less, `assertSee()` reads once and does not wait. A form post needs no call: `click()` waits for its navigation, unless it has `noWaitAfter: true`. |
| After an action, check a state that the page sets in a later frame or task, such as Alpine's `x-show` with `x-transition` or a CSS transition, with an assertion of the page, such as `assertVisible()` or `assertScript()`: it checks again in the browser until the timeout, as the example below shows | `script()`, `text()`, `value()` and `attribute()` read once, and can read before the page has set the state. In the original, each call goes through the Node server, so the same read can pass there by chance. |

The menu of
[`tests/Fixtures/site/menu.html`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Fixtures/site/menu.html)
fades in after a click, as with `x-transition`. Copy it to `public/menu.html`, save the test as
`tests/Browser/MenuTest.php` and run it as [a test without Laravel](#a-test-without-laravel)
shows; the suite runs it as
[`tests/Example/WithoutLaravel/MenuTest.php`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Example/WithoutLaravel/MenuTest.php):

```php
<?php

declare(strict_types=1);

it('shows the menu once it has faded in', function (): void {
    visit((getenv('APP_URL') ?: 'http://127.0.0.1:8000').'/menu.html')
        ->click('Menu')
        ->assertScript("getComputedStyle(document.querySelector('#menu')).opacity", '1');
});
```

### Error messages

Search for a part of the message:

| Message, in part | Cause | Fix |
|---|---|---|
| `There is no pin file at …` | Pest runs in a directory without `.chrome-version`. | Run Pest where `.chrome-version` is, or write it with `vendor/bin/cdp-browser pin <version>`. |
| `Another install in …` | Another install of the same version in the same cache, such as one by another worker of `--parallel`, by another run or by `vendor/bin/cdp-browser install`, held its lock longer than `CDP_BROWSER_LOCK_TIMEOUT` ([browser process](#browser-process)). | Run `vendor/bin/cdp-browser install` as a step of its own before the tests, as step 4 of [installation](#installation) says, or raise `CDP_BROWSER_LOCK_TIMEOUT`. |
| `The browser installer did not start` | PHP could not start a `php` process on `PHP_BINARY` for the installer or its watchdog, or they did not lead process groups of their own within 5 s. | Check that `PHP_BINARY` runs and that no debugger such as Xdebug stops it. Check the limits on processes and open files. |
| `The browser installer ended …` | `by signal …`: a signal ended it, such as one from the OOM killer, or Ctrl+C or a time limit stopped the run. `with exit code …` or `without a path`: it ended without a message, as after an `exit` in a file that `vendor/autoload.php` or `auto_prepend_file` loads, or after a fatal error that PHP did not show. | After `by signal 9`, check the memory of the host or the container. Otherwise run `vendor/bin/cdp-browser install` with the PHP that runs Pest and `-d display_errors=stderr`: when it prints a fatal error, fix it; when it prints nothing, search the files that `vendor/composer/autoload_files.php` lists, and `auto_prepend_file`, for an `exit`. |
| `The browser watchdog could not be started` | PHP could not start a `php` process on `PHP_BINARY` for the browser watchdog, or the watchdog ended or did not lead a session of its own within 5 s. This 5 s limit does not change with the timeout. | Check that `PHP_BINARY` runs and that no debugger such as Xdebug stops it. Check the limits on processes and open files. On a busy host, run fewer `--parallel` workers. |
| `… did not happen within … ms on …` | The page did not reach the state, or answer its last check, in time. The text after the URL says what the last check found, such as `no element matches` or `no element has this id, name or whole text`. For a single word such as `main` that matches only as the tag of a visible element, it names `:root main`, or `:root main >> nth=0` for several. | Check the selector and the page. Raise the timeout with `pest()->browser()->timeout()` only for a slow page. |
| `Expected element […] to be present in the DOM` | No element matches the selector. A tag such as `main` is read as an `id`, a `name` or the text of an element. | Check the selector and the page. Write `:root main` for a tag. |
| `Expected to see text […] within element […]` | No visible element inside the element of the selector holds the text, or no element matches the selector, as in the row above. | Check the text and the selector. |
| `… matches … elements on …; a strict locator needs one` | A Playwright selector, such as CSS, matches more than one element, in a method that needs one, as [selectors, actions and screenshots](#selectors-actions-and-screenshots) names. | Narrow the selector, or add `>> nth=0`. |
| ``The selector `…` on … is not valid`` | Playwright 1.65.1 does not parse the selector, or its engine refuses it, such as `Unknown engine "foo"` for `foo=bar` or `"level" attribute is only supported for roles` for `role=button[level=2]`. A method that runs once, such as `click()`, fails at once; any other method of the page repeats the call until the timeout, as the original does. | Fix the selector as the text after `is not valid:` says. |
| `… on … failed: …` | `fill()`, `type()`, `clear()` or `append()` got an element that takes no text, such as a select, a checkbox, a radio or a `div` without `contenteditable`, or a value that the field does not take, such as a word for a number or `yesterday` for a date. `select()` got no select. `check()` or `uncheck()` got no checkbox or radio, a box whose click did not change its state, or, for `uncheck()`, a checked radio. `attach()` got no file input. A call that the original retries is retried until the timeout. For a frame: `Selector "…" resolved to …, <iframe> was expected`: the part before `internal:control=enter-frame` matched an element that is not an `iframe` or a `frame`. `frameLocator() matched elements in multiple frames`: a selector with `internal:control=any-frame` matched in more than one frame. | Give the selector of a field that takes the call, or a value in the format of the field, such as `2026-11-28` for a date. For a select, use `select()`; for a checkbox, `check()` or `uncheck()`; for a radio, `radio()`; for a file input, `attach()`. For a frame: before `enter-frame`, give a selector of the `iframe` itself, such as `#editor` or `#box >> iframe`. Narrow an `any-frame` selector to one frame, or enter that frame with `enter-frame`. |
| `…: expected …` | An option of `visit()` or `navigate()` has a value that the Playwright 1.65.1 validator refuses, such as `null` or a string for a number. The message names the path of the value, such as `viewport.width`, and what it expects, such as `colorScheme: expected one of (dark\|light\|no-preference\|no-override)`. | Give a value of the type that the message names, or leave the option out. |
| `… ended with exit code … before it responded on its DevTools pipe` | The browser did not start. A browser with a window adds the end of its error output after `Browser logs:`, as Playwright does. | On Linux, do step 2 of [installation](#installation). Without a window, start the browser by hand with `--headless --no-sandbox --dump-dom about:blank` to read its output; if you removed `--no-sandbox`, start it without that flag. |
| `… has no window: chrome-headless-shell runs only headless` | `headed()`, `--headed`, `--debug` or `debug()` asks for a window, and the pinned browser, `chrome-headless-shell`, has none. | Set `CDP_BROWSER_CHROME` to a Chrome with a window, such as `/usr/bin/google-chrome` or `/Applications/Google Chrome.app/Contents/MacOS/Google Chrome`, and `CDP_BROWSER_CHROMEDRIVER` to a ChromeDriver that responds to `--version`, such as the one whose path `install` prints, for that run. |
| `Looks like you launched a headed browser without having a XServer running` | A browser with a window started on Linux without an X server, such as in a container. The message is Playwright's. | Run Pest under `xvfb-run`, or without `headed()`, `--headed`, `--debug` and `debug()`. |
| `The specified browser type is not supported` | `--browser`, `Playwright::setDefaultBrowserType()` or `Playwright::browser()` got a browser other than Chrome, such as `firefox`. | Give `--browser chrome`, or leave the option out. |
| `… is not supported when running tests in parallel` | A run with `--parallel` has `--headed`, `--debug`, `--diff` or `--slow-mo` other than `--slow-mo 0`, or the same setting in `tests/Pest.php`. 5.3.0 refuses the same. | Run without `--parallel`, or without the option. |
| `Error setting storage state:` | The option `storageState` of `visit()` has a cookie that Playwright refuses, such as one without `url` and without `domain` and `path`, a credential with a `signCount` below 0, or a database or a file that the browser does not take. The line after it names the cause, as Playwright does. | Fix the value that the second line names. |
| `Attempted to fetch page information in multiple pages` | A call on the pages of `visit()` with a list of URLs gave something other than a page, such as the value of `url()` or `script()`. | Take the list apart and call it on one page: `[$home, $about] = visit(['/', '/about'])`. |
| `The path … needs the Laravel app of the test, and no app serves this test` | `navigate()`, or the first call after `visit()`, got a path, but no Laravel app serves the test. | With Laravel, let the test extend your `TestCase`; see step 5 of [installation](#installation). Without Laravel, give a full URL. |

## When to use it and when not to

Use it for browser tests that use pest-plugin-browser's API on Pest 4 from 4.4, or Pest 5, where
Chrome is enough and the CI or Docker image should not need Node.

Do not use it for:

- Laravel Dusk tests: the package has pest-plugin-browser's API, not Dusk's. Use Laravel Dusk.
- calling Playwright's API from PHP: the package has pest-plugin-browser's API. Use
  [`playwright-php/playwright`](https://github.com/playwright-php/playwright), which needs Node 20
  or later for its Playwright server
  ([README of 1.6.0](https://github.com/playwright-php/playwright/blob/v1.6.0/README.md)).
- Firefox or Safari: the package drives Chrome and Chromium only. Use pest-plugin-browser, which
  drives Firefox and Safari through Playwright.
- the Windows build of PHP: the package needs `ext-posix`, which that build does not have. Use
  pest-plugin-browser.
- PHP below 8.4: the package needs PHP 8.4 or later. On PHP 8.3, use pest-plugin-browser 4.
- tests that need pest-plugin-browser 5.4 or later: the package replaces only the releases below
  5.4, and Composer refuses it next to a package that needs 5.4. Use pest-plugin-browser.
- a project that keeps some tests on pest-plugin-browser: the package replaces it in Composer, so
  the project has either the package or pest-plugin-browser, not both. Use pest-plugin-browser for
  the whole project.
- serving an app other than Laravel from the test process: the app server serves Laravel only.
  Start your app yourself and give `visit()` its full URL, as
  [a test without Laravel](#a-test-without-laravel) shows.

### Scope

The package lets a pest-plugin-browser test run unchanged, with Chrome or Chromium and without
Node.

The reference is the original, pest-plugin-browser 5.3.0, with the peers of each layer in the
order that [peers](#peers) gives. On Pest 4, the package behaves as on Pest 5: where 4.3.1 differs
from 5.3.0, it follows 5.3.0. Pest's own messages and snapshots follow the installed Pest.
Where the scope and the reference disagree, the scope wins.

The table below decides each behavior it names. This question decides any other:

> Is it something that a test, with Chrome or Chromium, can call or see through the API of
> pest-plugin-browser: the methods [its table](#pest-plugin-browser-api) lists, `Support\Selector`,
> the command-line options of the original, and the environment variables `PEST_BROWSER_STATE_FILE`
> and `GITHUB_STEP_SUMMARY` of pest-plugin-browser, those by which Pest detects CI, and
> `PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES` of Playwright? Yes: in scope, and it behaves as the first
> peer of its layer that has a rule for the case ([peers](#peers)); the original is the last peer of
> each layer. No: out of scope, not replicated. In scope, the package differs from that peer only to
> save memory or CPU, to gain speed, to simplify the build, to run without Node, to solve a known
> problem of the original or a fault in its code, to name the cause of a failure, to close a
> security hole or, in layer 4, to let the page see the app of the test, with its reason in the
> README.

| Behavior | Scope |
|---|---|
| A pest-plugin-browser test runs here unchanged, for each method marked `built` in the [pest-plugin-browser API](#pest-plugin-browser-api), within the limits that the [rules for tests](#rules-for-tests) name | in |
| With Laravel, the page sees the app of the test: `actingAs()`, fakes and `RefreshDatabase`. The test process serves it, as the original does. Without Laravel, there is no app server. | in |
| Each problem of the original in [why this exists](#why-this-exists) or in [differences on purpose](#differences-on-purpose), solved with a test; `Limits`; the cleanup of processes and user data directories | in |
| The `Minimal` profile by default; your own profile and your own flags, set in `tests/Pest.php` or in a test before its first `visit()` | in |
| The browser: the `chrome-headless-shell` that `.chrome-version` pins, or the Chrome or Chromium that `CDP_BROWSER_CHROME` names, with `CDP_BROWSER_CHROMEDRIVER` set. `sorge-it/cdp-browser-installer` installs the pinned one and checks either, also at the first call after `visit()`, with its own environment variables, such as `CDP_BROWSER_PATH` and `CDP_BROWSER_LOCK_TIMEOUT`. | in |
| A second profile in the package, such as one with Playwright's flags | out |
| A public method that pest-plugin-browser does not have, on a class of its API that the [pest-plugin-browser API](#pest-plugin-browser-api) lists. `__call()` of `Configuration` and `Api\Webpage` and `__callStatic()` of `Playwright` only throw a `BadMethodCallException` with `Call to undefined method`, to name the cause of a failure; `Configuration` throws a `NotImplementedException` for `httpServer()`, `inFirefox()` and `inSafari()`. | out |
| A Laravel binding: a service provider, a config file or package discovery. `tests/Pest.php` sets everything. | out |
| A driver for an app other than Laravel, such as Symfony | out |
| The methods of the objects that `AwaitableWebpage::page()` and `Playwright::browser()` return, and of the objects that their methods return, such as `page()->locator()` or `Playwright::browser()->launch()`: the [pest-plugin-browser API](#pest-plugin-browser-api) does not list them, although the API locks do. A method that is missing here fails with PHP's `Call to undefined method`. The methods that are there are `@internal` and can change in any release. | out |
| `Playwright\Client`: this package has no Node server and no client for its protocol. For the color scheme, use `inDarkMode()`, `inLightMode()`, `--dark` or `--light`. | out |
| `Execution`, `BrowserAlreadyClosedException`, `PlaywrightNotInstalledException`, `PlaywrightOutdatedException`, `PortNotFoundException` and `ServerNotFoundException` of the original: they serve its Node server and its pause loop, which this package does not have. A test that loads one fails with `Class … not found`, and a `catch` of one catches nothing. | out |
| The option `clientCertificates` of `visit()`: Playwright sends the requests through a TLS proxy of its own in Node. A list with a certificate throws a `NotImplementedException` that names this section; an empty list sends nothing, as in Playwright. | out |
| The option `recordVideo` of `visit()`: Playwright records each page with ffmpeg. The option throws a `NotImplementedException` that names this section. | out |
| The engine `aria-template=`, which Playwright uses for `toMatchAriaSnapshot()`, a method that pest-plugin-browser does not have. A selector with it throws a `NotImplementedException` that names it. | out |
| A pin file other than `.chrome-version` in the working directory. Run `vendor/bin/cdp-browser pin` and `install` there, without `--pin-file`. | out |
| `Configuration::httpServer()`, which 5.x adds: an app other than Laravel needs a server of your own | out |
| `Configuration::inFirefox()` and `Configuration::inSafari()` throw a `NotImplementedException` that names this section: the package drives Chrome and Chromium only. `--browser` takes `chrome` only, and `Playwright::setDefaultBrowserType()` and `Playwright::browser()` take `BrowserType::CHROME` only; these three throw the `BrowserNotSupportedException` of the original for `firefox` and `safari`, or for `BrowserType::FIREFOX` and `BrowserType::SAFARI`. Its message names `chrome` as the only supported type. | out |
| Windows: the package needs `ext-posix`, which PHP does not have there | out |
| PHP below 8.4 | out |

## Comparison with pest-plugin-browser and Laravel Dusk

The table compares the three packages. The pest-plugin-browser and Dusk cells come from their
documentation and source; the demo numbers come from [measurements](#measurements).

| | pest-plugin-browser 5.3.0 with Playwright | Laravel Dusk 8.9.0 | pest-plugin-browser-cdp | Source |
|---|---|---|---|---|
| Drives the browser through | the Node server, over a WebSocket | ChromeDriver, over WebDriver | CDP over a pipe, from PHP | [composer.json of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/composer.json), [Dusk docs](https://laravel.com/docs/13.x/dusk), [How it works](#how-it-works) |
| Release | 5.3.0, by the Pest team; 4.3.1 for Pest 4 | 8.9.0, by the Laravel team | by Stefan Sorge; CHANGELOG.md lists each release | [pest-plugin-browser on Packagist](https://packagist.org/packages/pestphp/pest-plugin-browser), [laravel/dusk on Packagist](https://packagist.org/packages/laravel/dusk), [CHANGELOG.md](CHANGELOG.md) |
| PHP | 8.4 or later; 8.3 or later with 4.3.1 | 8.2 or later | 8.4 or later | [composer.json of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/composer.json), [of 4.3.1](https://github.com/pestphp/pest-plugin-browser/blob/v4.3.1/composer.json), [laravel/dusk on Packagist](https://packagist.org/packages/laravel/dusk), [Requirements](#requirements) |
| Test runner | 5.3.0 needs Pest 5.2.1 or later; 4.3.1 needs Pest 4.4.5 or later | PHPUnit or Pest, through `php artisan dusk` | Pest 4 from 4.4, or Pest 5 | [composer.json of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/composer.json), [of 4.3.1](https://github.com/pestphp/pest-plugin-browser/blob/v4.3.1/composer.json), [Dusk docs](https://laravel.com/docs/13.x/dusk), [Requirements](#requirements) |
| Platforms | Playwright's, as its docs list them as of 2026-11-16: Debian 12 and 13 and Ubuntu 22.04, 24.04 and 26.04 on x64 or arm64, Windows 11 or later, Windows Server 2019 or later, WSL, macOS 14 or later | those of ChromeDriver; the docs list no supported platform | macOS (tested on arm64), and Linux with glibc; Alpine Linux with the system's Chromium; no Windows | [Playwright docs](https://playwright.dev/docs/intro), [Dusk docs](https://laravel.com/docs/13.x/dusk), [Requirements](#requirements) |
| Debugging | `--headed`, `--debug`, `--slow-mo` and `--trace`; a failure saves a screenshot and adds the console logs, and with `--trace` a trace that `npx playwright show-trace` opens | a screenshot and the page source of a failed test, and the console log of each test; `screenshot()`, `storeConsoleLog()` and `storeSource()` | `--headed`, `--debug`, `--slow-mo` and `--trace`, with a Chrome that has a window for the first two; a failure saves a screenshot and adds the console logs, and with `--trace` a trace for the Playwright trace viewer | [Pest docs](https://pestphp.com/docs/browser-testing), [Plugin.php of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Plugin.php), [BrowserExpectationFailedException.php of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Exceptions/BrowserExpectationFailedException.php), [Dusk docs](https://laravel.com/docs/13.x/dusk), [ProvidesBrowser.php of 8.9.0](https://github.com/laravel/dusk/blob/v8.9.0/src/Concerns/ProvidesBrowser.php), [Configuration](#configuration) |
| Node and npm | needed: `npm install playwright@latest` and `npx playwright install` | not needed | not needed | [Pest docs](https://pestphp.com/docs/browser-testing), [laravel/dusk on Packagist](https://packagist.org/packages/laravel/dusk), [Requirements](#requirements) |
| Serves the app of the test | from the test process, with amphp | a server in another process, such as `php artisan serve` | from the test process, with `sorge-it/http-server` | [LaravelHttpServer.php of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Drivers/LaravelHttpServer.php), [Dusk docs](https://laravel.com/docs/13.x/dusk), [How it works](#how-it-works) |
| The page sees `RefreshDatabase` | yes | no: "your Dusk tests should never use the `RefreshDatabase` trait" | yes | [LaravelHttpServer.php of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Drivers/LaravelHttpServer.php), [Dusk docs](https://laravel.com/docs/13.x/dusk), [A test with Laravel](#a-test-with-laravel) |
| API | pest-plugin-browser's | Dusk's | pest-plugin-browser's | [pest-plugin-browser API](#pest-plugin-browser-api), [Dusk docs](https://laravel.com/docs/13.x/dusk) |
| Browsers | Chrome, Firefox, Safari | Chrome; another one through a Selenium server | Chrome and Chromium | [Pest docs](https://pestphp.com/docs/browser-testing), [Dusk docs](https://laravel.com/docs/13.x/dusk), [Scope](#scope) |
| Demo wall time | 24.7 s in 1 Pest process and 9.9 s in 4, with Playwright 1.65.2 | not measured | 16.7 s in 1 Pest process and 6.1 s in 4 | [Measurements](#measurements) |
| Demo CPU time | 22.6 s in 1 Pest process and 23.7 s in 4 | not measured | 11.4 s in 1 Pest process and 12.5 s in 4 | [Measurements](#measurements) |
| Demo memory | 452 MB in 1 Pest process and 762 MB in 4 | not measured | 244 MB in 1 Pest process and 569 MB in 4 | [Measurements](#measurements) |
| Left after the demo on Debian | nothing; 5.3.0 starts the Node server with `exec` through the shell | not measured | nothing | [Measurements](#measurements), [PlaywrightNpmServer.php of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Playwright/Servers/PlaywrightNpmServer.php) |

## Measurements

**The demo.** The demo runs the same 100 browser tests in 10 test files against a small shop, with
pest-plugin-browser 5.3.0 and Playwright 1.65.2, and with this package. Each file opens a product
and goes back and forward, adds it to the cart, and checks out with a form. `php -S` serves the shop
outside Pest, so the CPU time and the memory do not include an app server. The demo lives in
[`demo/`](https://github.com/sorge-it/pest-plugin-browser-cdp/tree/main/demo) and runs in Docker
with 4 CPUs, as many as a GitHub-hosted Linux runner has for a public repository.

The CPU time is that of the container: `demo/app/measure.php` reads its cgroup's CPU counter before
and after each run, and subtracts the CPU time of the shop and of `demo/app/run.php`, which starts
the run. So it includes short-lived processes, and a process left after the run, until `run.php`
ends it 0.5 s after Pest. `run.php` prints the wall time, the CPU time of its samples and the peak
memory: until Pest ends, it samples Pest and each process that Pest starts, with a pause of 20 ms
between two samples. The memory is the peak of the sum of their PSS (proportional set size). PSS
counts the private memory of a process and its share of the memory that it shares with other
processes. The samples miss the CPU time of a process after its last sample, and a process that
starts and ends between two samples, so their CPU time is lower than that of the cgroup. From the
same samples, `run.php` splits the CPU time and the memory between Chrome, Node and PHP.

[VHS](https://github.com/charmbracelet/vhs), a tool that records a terminal session as a GIF,
shares these 4 CPUs with the tests while it records, so the numbers of the two runs in the GIF
differ from the table, and their CPU time is that of the samples. The GIF's last screen shows the
medians of the table in 4 processes. The table shows the median and the range of 5 runs of each
stack in 1 Pest process and in 4 (`--parallel --processes=4`), made without the recording, from
[`demo/output/measure.txt`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/demo/output/measure.txt)
(2026-12-19). That file also holds the versions: Debian 13 on arm64, where `/bin/sh` is dash, PHP
8.4.28, Node 24.24.0 and Pest 5.4.0. The [`speed`
workflow](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/speed.yml?query=branch%3Amain)
runs the same measurement on x64 each week and for each change to the package or the demo, keeps its
`measure.txt` as an artifact, and fails when the median wall time or CPU time of this package is not
below that of the original, in 1 or in 4 processes.

| Stack | Pest processes | Wall time | CPU time | Memory | Left after the run |
|---|---|---|---|---|---|
| pest-plugin-browser 5.3.0, Playwright 1.65.2, Chrome for Testing 159.0.8154.6 | 1 | 24.7 s (24.2 to 27.0 s) | 22.6 s (21.8 to 25.3 s) | 452 MB (442 to 460 MB) | nothing |
| pest-plugin-browser 5.3.0, as above | 4 | 9.9 s (9.9 to 11.1 s) | 23.7 s (22.8 to 26.3 s) | 762 MB (757 to 769 MB) | nothing |
| pest-plugin-browser-cdp of 2026-12-19, Chrome for Testing 159.0.8154.6 | 1 | 16.7 s (16.1 to 17.0 s) | 11.4 s (11.1 to 11.8 s) | 244 MB (243 to 251 MB) | nothing |
| pest-plugin-browser-cdp, as above | 4 | 6.1 s (6.0 to 6.5 s) | 12.5 s (12.0 to 13.3 s) | 569 MB (563 to 578 MB) | nothing |

Both stacks run the same Chrome: the Chrome for Testing that Playwright 1.65.2 installs, which
[`demo/app/cdp/.chrome-version`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/demo/app/cdp/.chrome-version)
pins for this package; `measure.php` stops when the two Chromes differ. Playwright runs on Node 24
LTS, one of the versions 22, 24 and 26 that [Playwright's docs](https://playwright.dev/docs/intro)
list as of 2026-12-16. The memory medians differ by 208 MB in 1 process and by 193 MB in 4. In 4
processes, the samples give these medians: Chrome 15.5 s and 432 MB with Playwright, 8.6 s and 403
MB with this package; Node 3.9 s and 198 MB; PHP 2.1 s and 133 MB with Playwright, 1.6 s and 166 MB
with this package. The medians of the parts do not add up exactly to the median of the sum. After
one more run of the original in 1 process, a check watched the Node server for 30 s after Pest had
ended. The Node server ended within 1 s: 5.3.0 fixed the case of dash in [B5](#browser-process).

**Chrome CPU time in a private app.** On 2026-10-28, a Laravel app with 246 browser tests ran with
3 workers, once with Playwright and once with this package. The app is private, so these runs
cannot be repeated from this repository; the demo can. Chrome used about 319 s of CPU time with
Playwright and about 101 s with this package. The runs varied by about ±15 s. More runs then added
one part of Playwright at a time to this package:

- the `Network` domain on each page, where this package sends `Network.disable`: 34 s more CPU time
  for Chrome and 40 s more for PHP ([P1](#browser-flags))
- the 300 KB script that Playwright puts in each page, next to the smaller locator that this
  package had at the time: 9 s, within the spread ([P2](#browser-flags))
- Chromium 148 of [Playwright 1.60](https://github.com/microsoft/playwright/releases/tag/v1.60.0)
  instead of Chrome 155: 20 s
- the 13 other flags of Playwright 1.60: 3 s, within the spread ([P4](#browser-flags))

Together these parts account for about 66 s of the 218 s by which Chrome's CPU time differs
between the two runs, 12 s of them within the spread and 20 s from the older Chromium; the other
152 s are not explained.

## Configuration

Set the timeout, the browser flags and the limits in `tests/Pest.php`, before the first
`visit()`:

```php
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Limits;

pest()->browser()->timeout(10_000);                            // 5000 ms by default
// Chromium::addArguments('--enable-unsafe-swiftshader');      // only for WebGL without a GPU
// Chromium::addArguments('--proxy-server=http://proxy:3128'); // only behind a proxy
// Limits::setRequestBody(32 * 1024 * 1024);                   // only for bodies over 8 MB, under post_max_size
// Limits::setMessage(64 * 1024 * 1024);                       // only for screenshots over 16 MB
```

`pest()->browser()->timeout()` sets the time that a call and a wait may take, in milliseconds.
`Chromium::addArguments()` adds a flag, `Chromium::removeArguments()` removes one, and
`Chromium::useProfile()` sets a profile of your own. `Chromium::reset()` goes back to the default
profile with nothing added or removed, for example after a test that changed the flags.
[Browser flags](#browser-flags) lists the flags of the default profile and
the rules for a change. `Limits::setRequestBody()` and `Limits::setMessage()` set the
[limits](#limits): the request body limit and the message limit.

On Linux, the default profile starts the browser with `--no-sandbox`, because most containers need
the flag. On macOS, the browser starts with its sandbox. Where Linux gives Chrome a user namespace,
this line turns the sandbox on:

```php
Chromium::removeArguments('--no-sandbox');
```

The browser installer runs in `php` processes on `PHP_BINARY`
([browser process](#browser-process)). They read the `php.ini` that `PHP_BINARY` finds, but no
`-c`, `-n` or `-d` option of the run. So set Xdebug for a run with `XDEBUG_MODE`, which they
inherit.

Set these in `tests/Pest.php`; each except `withHost()` also has an option for one run:

```php
pest()->browser()->headed();                  // --headed: each browser starts with a window
pest()->browser()->slowMo();                  // --slow-mo [ms]: each action then waits 500 ms
pest()->browser()->debug();                   // --debug: a window; a failed test waits for a key
pest()->browser()->trace();                   // --trace: a failed test keeps a Playwright trace
pest()->browser()->withHost('app.localhost'); // each path of visit() opens on this host
```

A window needs a Chrome that has one. The pinned `chrome-headless-shell` has none, so a run with
`headed()`, `--headed` or `--debug`, or with a test that calls `debug()`, takes a Chrome with a
window from `CDP_BROWSER_CHROME`. The installer also needs `CDP_BROWSER_CHROMEDRIVER`, the path
of a ChromeDriver that responds to `--version`, such as the one whose path
`vendor/bin/cdp-browser install` prints; this package does not start it:

```sh
CDP_BROWSER_CHROME=/usr/bin/google-chrome CDP_BROWSER_CHROMEDRIVER=/usr/bin/chromedriver \
    vendor/bin/pest --headed
```

On Linux, a window needs an X server; in a container, run Pest under `xvfb-run`. With `--debug` or
`pest()->browser()->debug()`, a failed browser test with an open page names its failure, prints
`Press any key to continue...` and waits; its failure saves no screenshot, because the page stays
open.
A test that calls `debug()` on its page runs alone, with a window, and waits there for a key.
`dd()` prints the HTML of the page and ends the run; `shell()` and `tinker()` open Pest's shell,
which needs the Laravel app of the test. The actions that wait for `slowMo` are those that
Playwright slows down, such as `click()`, `fill()`, `hover()`, a key and `navigate()`; a read or an
assertion does not wait. `--headed`, `--debug`, `--diff` and `--slow-mo` other than `--slow-mo 0` do
not run with `--parallel`, as in 5.3.0; `--browser chrome`, `--dark`, `--light` and `--trace` reach
each worker. `withHost()` of a page and the option `host` of `visit()` win over the host of
`pest()->browser()->withHost()`, and `pest()->browser()->withHost(null)` removes that host again.

With `--trace` or `trace()`, a browser test records a Playwright 1.65.1 trace for each URL that it
passes to `visit()`. The trace holds each call of the test as a step with its line, the calls to the
browser in it and their log. It also holds a screencast, a DOM snapshot of each frame, each request
of the page with its response and its body, each WebSocket of the page with its frames, the console,
the errors of the page, and the PHP stack of each call with its source. With
`PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES` set, the trace keeps no frames of a WebSocket, but still
its time and its size, as Playwright does. The snapshots come before and after each call, and at the
input of a click, a key or another input. The snapshot at the input marks the element of the action,
so the trace viewer highlights it. A call of the keyboard or the mouse has none before it, and
`title()` has none. A failed test keeps its traces in `tests/Browser/Traces`: `<test>.zip` for its
first URL, `<test>-2.zip` for its second, and so on. Its failure names the file; a passed test keeps
none, and the first browser test of a run removes the traces of the previous run. After the run, the
package opens [trace.playwright.dev](https://trace.playwright.dev), the Playwright trace viewer,
with `open` or `xdg-open`; drop the file onto the page, which reads it in the browser and uploads
nothing. `trace(false)` keeps the traces and opens nothing. In CI, the package opens nothing and
lists each trace in the GitHub Actions job summary; upload `tests/Browser/Traces` as an artifact to
keep them.

## pest-plugin-browser API

The table below comes from the release of pest-plugin-browser that the first line of each API lock
names:
[`pest-plugin-browser-4.lock`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Fixtures/pest-plugin-browser-4.lock)
for Pest 4, and
[`pest-plugin-browser-5.lock`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Fixtures/pest-plugin-browser-5.lock)
for Pest 5. The 5.x line adds the trace (`Configuration::trace()`, the `--trace` option and three
methods of `Playwright`), `offline()` and `online()`, `slowMo` (`Configuration::slowMo()`, the
`--slow-mo` option and two methods of `Playwright`), `Configuration::httpServer()` and
`Playwright::hasContexts()`; 5.3.0 adds `withCookie()` and `withCookies()` of
`PendingAwaitablePage`, `assertFocused()`, `assertNotFocused()`, `Playwright::forget()` and the
options of `click()` and `press()`. No 5.x release up to 5.3.0 removes a method of this table.
`httpServer()`, `inFirefox()` and `inSafari()` are out of [scope](#scope). A test compares this
table with the classes of the package.

`Configuration` is what `pest()->browser()` returns, `Browsable::visit()` is `visit()`, and
`PendingAwaitablePage` is what `visit()` returns.
`Webpage` takes each call on the page; `press()` is `click()`, as in the original.
[Selectors, actions and screenshots](#selectors-actions-and-screenshots) describes each of its
methods, and [page context](#page-context) the settings of a page. The table lists the classes
under `Api\` first, then `Browsable`, `Configuration` and `Playwright`.

| Method | State |
|---|---|
| `ArrayablePendingAwaitablePage::count()` | built |
| `ArrayablePendingAwaitablePage::getIterator()` | built |
| `ArrayablePendingAwaitablePage::offsetExists()` | built |
| `ArrayablePendingAwaitablePage::offsetGet()` | built |
| `ArrayablePendingAwaitablePage::offsetSet()` | built |
| `ArrayablePendingAwaitablePage::offsetUnset()` | built |
| `AwaitableWebpage::page()` | built |
| `From::amsterdam()` | built |
| `From::berlin()` | built |
| `From::chicago()` | built |
| `From::houston()` | built |
| `From::london()` | built |
| `From::losAngeles()` | built |
| `From::miami()` | built |
| `From::newYork()` | built |
| `From::paris()` | built |
| `From::sanFrancisco()` | built |
| `From::sydney()` | built |
| `From::tokyo()` | built |
| `From::toronto()` | built |
| `Livewire::test()` | built |
| `On::desktop()` | built |
| `On::galaxyNote20()` | built |
| `On::galaxyS22()` | built |
| `On::galaxyS23()` | built |
| `On::galaxyS24Ultra()` | built |
| `On::galaxyTabS8()` | built |
| `On::huaweiP50()` | built |
| `On::iPadMini()` | built |
| `On::iPadPro()` | built |
| `On::iPhone14Pro()` | built |
| `On::iPhone15()` | built |
| `On::iPhone15Pro()` | built |
| `On::iPhoneSE()` | built |
| `On::macbook14()` | built |
| `On::macbook16()` | built |
| `On::macbookAir()` | built |
| `On::mobile()` | built |
| `On::oneplus11()` | built |
| `On::pixel6a()` | built |
| `On::pixel7()` | built |
| `On::pixel8()` | built |
| `On::surfaceLaptop5()` | built |
| `On::surfacePro9()` | built |
| `On::xiaomi13()` | built |
| `PendingAwaitablePage::from()` | built |
| `PendingAwaitablePage::geolocation()` | built |
| `PendingAwaitablePage::inDarkMode()` | built |
| `PendingAwaitablePage::inLightMode()` | built |
| `PendingAwaitablePage::on()` | built |
| `PendingAwaitablePage::withCookie()` | built |
| `PendingAwaitablePage::withCookies()` | built |
| `PendingAwaitablePage::withHost()` | built |
| `PendingAwaitablePage::withLocale()` | built |
| `PendingAwaitablePage::withTimezone()` | built |
| `PendingAwaitablePage::withUserAgent()` | built |
| `TestableLivewire::assertNotSet()` | built |
| `TestableLivewire::assertNotSetStrict()` | built |
| `TestableLivewire::assertSet()` | built |
| `TestableLivewire::assertSetStrict()` | built |
| `Webpage::append()` | built |
| `Webpage::assertAriaAttribute()` | built |
| `Webpage::assertAttribute()` | built |
| `Webpage::assertAttributeContains()` | built |
| `Webpage::assertAttributeDoesntContain()` | built |
| `Webpage::assertAttributeMissing()` | built |
| `Webpage::assertButtonDisabled()` | built |
| `Webpage::assertButtonEnabled()` | built |
| `Webpage::assertChecked()` | built |
| `Webpage::assertCount()` | built |
| `Webpage::assertDataAttribute()` | built |
| `Webpage::assertDisabled()` | built |
| `Webpage::assertDontSee()` | built |
| `Webpage::assertDontSeeIn()` | built |
| `Webpage::assertDontSeeLink()` | built |
| `Webpage::assertEnabled()` | built |
| `Webpage::assertFocused()` | built |
| `Webpage::assertFragmentBeginsWith()` | built |
| `Webpage::assertFragmentIs()` | built |
| `Webpage::assertFragmentIsNot()` | built |
| `Webpage::assertHostIs()` | built |
| `Webpage::assertHostIsNot()` | built |
| `Webpage::assertIndeterminate()` | built |
| `Webpage::assertMissing()` | built |
| `Webpage::assertNoAccessibilityIssues()` | built |
| `Webpage::assertNoBrokenImages()` | built |
| `Webpage::assertNoConsoleLogs()` | built |
| `Webpage::assertNoJavaScriptErrors()` | built |
| `Webpage::assertNoMissingImages()` | built |
| `Webpage::assertNoSmoke()` | built |
| `Webpage::assertNotChecked()` | built |
| `Webpage::assertNotFocused()` | built |
| `Webpage::assertNotPresent()` | built |
| `Webpage::assertNotSelected()` | built |
| `Webpage::assertPathBeginsWith()` | built |
| `Webpage::assertPathContains()` | built |
| `Webpage::assertPathEndsWith()` | built |
| `Webpage::assertPathIs()` | built |
| `Webpage::assertPathIsNot()` | built |
| `Webpage::assertPortIs()` | built |
| `Webpage::assertPortIsNot()` | built |
| `Webpage::assertPresent()` | built |
| `Webpage::assertQueryStringHas()` | built |
| `Webpage::assertQueryStringMissing()` | built |
| `Webpage::assertRadioNotSelected()` | built |
| `Webpage::assertRadioSelected()` | built |
| `Webpage::assertRoute()` | built |
| `Webpage::assertSchemeIs()` | built |
| `Webpage::assertSchemeIsNot()` | built |
| `Webpage::assertScreenshotMatches()` | built |
| `Webpage::assertScript()` | built |
| `Webpage::assertSee()` | built |
| `Webpage::assertSeeAnythingIn()` | built |
| `Webpage::assertSeeIn()` | built |
| `Webpage::assertSeeLink()` | built |
| `Webpage::assertSeeNothingIn()` | built |
| `Webpage::assertSelected()` | built |
| `Webpage::assertSourceHas()` | built |
| `Webpage::assertSourceInHas()` | built |
| `Webpage::assertSourceInMissing()` | built |
| `Webpage::assertSourceMissing()` | built |
| `Webpage::assertTitle()` | built |
| `Webpage::assertTitleContains()` | built |
| `Webpage::assertUrlIs()` | built |
| `Webpage::assertValue()` | built |
| `Webpage::assertValueIsNot()` | built |
| `Webpage::assertVisible()` | built |
| `Webpage::attach()` | built |
| `Webpage::attribute()` | built |
| `Webpage::back()` | built |
| `Webpage::check()` | built |
| `Webpage::clear()` | built |
| `Webpage::click()` | built |
| `Webpage::content()` | built |
| `Webpage::dd()` | built |
| `Webpage::debug()` | built |
| `Webpage::drag()` | built |
| `Webpage::fill()` | built |
| `Webpage::forward()` | built |
| `Webpage::hover()` | built |
| `Webpage::keys()` | built |
| `Webpage::navigate()` | built |
| `Webpage::offline()` | built |
| `Webpage::online()` | built |
| `Webpage::press()` | built |
| `Webpage::pressAndWaitFor()` | built |
| `Webpage::radio()` | built |
| `Webpage::refresh()` | built |
| `Webpage::resize()` | built |
| `Webpage::rightClick()` | built |
| `Webpage::screenshot()` | built |
| `Webpage::screenshotElement()` | built |
| `Webpage::script()` | built |
| `Webpage::select()` | built |
| `Webpage::shell()` | built |
| `Webpage::submit()` | built |
| `Webpage::text()` | built |
| `Webpage::tinker()` | built |
| `Webpage::type()` | built |
| `Webpage::typeSlowly()` | built |
| `Webpage::uncheck()` | built |
| `Webpage::url()` | built |
| `Webpage::value()` | built |
| `Webpage::wait()` | built |
| `Webpage::waitForEvent()` | built |
| `Webpage::waitForKey()` | built |
| `Webpage::waitForText()` | built |
| `Webpage::withKeyDown()` | built |
| `Webpage::withinFrame()` | built |
| `Browsable::visit()` | built |
| `Configuration::debug()` | built |
| `Configuration::diff()` | built |
| `Configuration::headed()` | built |
| `Configuration::httpServer()` | out of scope |
| `Configuration::inChrome()` | built |
| `Configuration::inDarkMode()` | built |
| `Configuration::inFirefox()` | out of scope |
| `Configuration::inLightMode()` | built |
| `Configuration::inSafari()` | out of scope |
| `Configuration::slowMo()` | built |
| `Configuration::timeout()` | built |
| `Configuration::trace()` | built |
| `Configuration::userAgent()` | built |
| `Configuration::withHost()` | built |
| `Playwright::browser()` | built |
| `Playwright::close()` | built |
| `Playwright::defaultBrowserType()` | built |
| `Playwright::defaultColorScheme()` | built |
| `Playwright::forget()` | built |
| `Playwright::hasContexts()` | built |
| `Playwright::headed()` | built |
| `Playwright::host()` | built |
| `Playwright::isHeadless()` | built |
| `Playwright::reset()` | built |
| `Playwright::setColorScheme()` | built |
| `Playwright::setDefaultBrowserType()` | built |
| `Playwright::setHost()` | built |
| `Playwright::setShouldDebugAssertions()` | built |
| `Playwright::setShouldDiffOnScreenshotAssertions()` | built |
| `Playwright::setShouldTrace()` | built |
| `Playwright::setSlowMo()` | built |
| `Playwright::setTimeout()` | built |
| `Playwright::setUserAgent()` | built |
| `Playwright::shouldDebugAssertions()` | built |
| `Playwright::shouldOpenTraces()` | built |
| `Playwright::shouldShowDiffOnScreenshotAssertions()` | built |
| `Playwright::shouldTrace()` | built |
| `Playwright::slowMo()` | built |
| `Playwright::timeout()` | built |
| `Playwright::usingTimeout()` | built |

### Livewire

`Pest\Browser\Api\Livewire::test()` opens a Livewire component, given by name, class or instance,
with its parameters, on a page of its own with Livewire's styles and scripts. It returns a
`TestableLivewire`, which sends each call to the page. `Livewire\Livewire::test()` is the test of
Livewire itself and opens no browser. `assertSet()`, `assertNotSet()`, `assertSetStrict()` and
`assertNotSetStrict()` read a property of the component in the page and check it with Pest's
`toEqual()`, or in the strict variants with `toBe()`, until the timeout has passed, as 5.3.0 does,
also under a timeout of 1000 ms or less. A value that differs fails with Pest's message and without
a screenshot, as in 5.3.0. A read that fails with a browser error, such as on a page without the
component, fails with that error at the timeout, and saves a screenshot when any other call of the
page would. Under `withoutExceptionHandling()`, an app error ends the wait at once and fails the
test with that error, after a read that passed and after one that failed, as in 5.3.0. With a trace,
each assertion is one step with its reads. `Livewire::visit()` of
[livewire/livewire 4.x](https://github.com/livewire/livewire/blob/4.x/src/LivewireManager.php) calls
`Livewire::test()` of pest-plugin-browser when that class exists, so it runs here.
[livewire/livewire 3.x](https://github.com/livewire/livewire/blob/3.x/src/LivewireManager.php)
always uses Dusk. The package does not require livewire/livewire. As in 5.3.0, a test that calls
`Livewire::visit()` is a browser test, and one that calls only `Livewire::test()` of
`Pest\Browser\Api\Livewire` is a browser test only below `tests/Browser/`.

## How it works

[Differences on purpose](#differences-on-purpose) lists where the package behaves differently from
the original or Playwright; [browser flags](#browser-flags) names P1 to P4, and [limits](#limits)
the limits of a page. The rule tables, from [app server](#app-server) to
[browser connection](#browser-connection), list each solved problem with its test. [Peers](#peers)
says which project decides a behavior.

### Peers

Where the package chooses a behavior, it follows a peer. A call goes from the test through four
layers, from the outside in, and the response goes the same way back. In each row, a peer comes
before the peer it builds on: Playwright drives Chrome, FrankenPHP is built on Caddy, and Caddy on
Go. In each row, the first peer with a rule for the case decides; pest-plugin-browser comes last.
The package differs from that rule only to save memory or CPU, to gain speed, to simplify the build,
to run without Node, to solve a known problem of the original or a fault in its code, to name the
cause of a failure, to close a security hole or, in layer 4, to let the page see the app of the
test, and the row of the difference says so.

| # | Layer | Who calls whom | Peers, from the outside in |
|---|---|---|---|
| 1 | API | the test calls the package | pest-plugin-browser |
| 2 | Browser control | the package starts Chrome and speaks CDP | Playwright, Chrome, pest-plugin-browser |
| 3 | HTTP server | Chrome loads the page from the app server | FrankenPHP, Caddy, Go, Node, pest-plugin-browser |
| 4 | App state | the server calls Laravel's kernel | FrankenPHP (classic), pest-plugin-browser |

FrankenPHP in its classic mode, not under Octane, is the peer: it starts each request with a new
app. Layer 4 differs from it, as the row of the app of the test in [scope](#scope) says: the test
and the app share one service container, so that a page sees the transaction, the user and the fakes
of the test. What the test holds stays; the queued cookies and the scoped instances that a request
leaves are discarded.

### Classes and aliases

The code lives in the namespace `SorgeIt\PestPluginBrowserCdp`. When Composer loads the package,
`Support\Aliases` points each name of pest-plugin-browser that the package has to its class, with
`class_alias()`. It sets all aliases at once, because PHP loads no class for a type check. The
package replaces pest-plugin-browser in Composer
(`"replace": {"pestphp/pest-plugin-browser": "^4.0 || >=5.0 <5.4"}`), so Composer never installs
both. The range ends before 5.4.0: a project that asks for 5.4 gets a conflict from Composer, not a
missing method. The public API is each method that the
[pest-plugin-browser API](#pest-plugin-browser-api) marks `built`, `Support\Selector`, and the
settings of this package (`Chromium`, `Limits`, `Profiles\Flag`, `Profiles\Minimal` and
`Profiles\Profile`). `Configuration`, `Playwright` and the enums and exceptions of that API carry
`@internal`, as in 5.3.0, where `Enums\City` lacks it; their methods marked `built` are public all
the same. Everything else is `@internal`. The classes under `Playwright\` keep the names of
pest-plugin-browser where it has them, and some of them port Playwright code (Apache-2.0) to PHP; no
Node server runs. The parts in the table below except `Api\AwaitableWebpage` and
`SorgeIt\HttpServer` are internal; their names can change in any release.

| Part | Does |
|---|---|
| `Cdp\Worker` | Starts one browser for each Pest worker, at the first call after `visit()`. After each test, it closes the contexts of that test. At the end of the run, it closes the browser. Before each start, it runs the installer in `php` processes. |
| `Cdp\Chrome` | Starts the browser from a list of arguments and sends its output to `/dev/null`: when PHP does not read a pipe, the pipe fills up and blocks the browser. A browser with a window writes its error output to a pipe, which PHP reads for the message of a failed start, as Playwright does for a missing X server, and closes once the browser has answered, so the output cannot grow. `close()` removes the user data directory, but only in the process that started the browser. When PHP ends without `close()`, even by `SIGTERM` or `SIGKILL`, a watchdog process ends the browser and removes the user data directory. PHP, the browser and the watchdog hold a lock in the user data directory. Each start removes each old user data directory whose lock is free. When a call to the browser itself times out, the browser ends at once. |
| `Cdp\Pipe` | Speaks CDP over `--remote-debugging-pipe`, on descriptors 3 and 4, as Playwright does. It opens no port, so no other process can connect to the browser. When the browser does not read a write within the timeout, the pipe closes, and the next `visit()` starts a new browser. |
| `Cdp\Connection` | Replaces the connection of chrome-php. A read handles each message that has arrived; chrome-php handles only what one `receiveData()` returned. A response that comes after its timeout is dropped. The class reads protected properties of chrome-php, so the package requires chrome-php 1.17.1 or a later 1.17 release. |
| `Cdp\Json` | Chrome can write a lone surrogate, which `json_decode()` refuses. This class puts U+FFFD in its place. |
| `Exceptions\GoneException` | The browser ended, or the page crashed or closed. A call or a wait then fails at once, not at the timeout, and is not retried. |
| `Exceptions\LimitException` | A response is larger than `Limits::message()`. The call fails at once, names the limit and is not retried, so a script with a side effect runs once. |
| `Playwright\Context` (dialogs) | Dismisses each `alert`, `confirm` and `prompt`, and accepts each `beforeunload`, as Playwright does without a handler. |
| `Playwright\Context` | Opens one CDP browser context for each `visit()`, with its own cookies, storage and cache, after `Playwright\ContextOptions` has checked the options as Playwright 1.65.1 does. It sets the cookies, the permissions, the position, the proxy, the storage state and the network of the page there, also for each cross-site frame and each service worker, as [page context](#page-context) describes. |
| `Playwright\Page` | One tab. `goto()` and `reload()` wait for the `load` event of the document that the page ends on. Each wait ends at the timeout and names the page. After each action that Playwright 1.65.1 slows down, such as a click, a key or `goto()`, it waits for `slowMo` milliseconds while the app serves the page, also after a failure, as `_doSlowMo()` of Playwright does; an action inside another one does not wait again. |
| `Playwright\Locator` | Finds the elements of a selector again at each call. It knows the Playwright 1.65.1 selector engines and their chains with `>>`, and matches text, roles, labels and the layout of the page as Playwright does. A click waits until the element is visible, enabled, stable and on top. Then it clicks with the CDP mouse. |
| `Playwright\Page` (isolated world) | Runs the locator, `content()`, `url()`, `title()` and the preparation of a screenshot in an isolated world of each document, as Playwright runs its own code. This code sees the DOM of the page, but not its globals. So a page with fake timers or its own `querySelectorAll()` does not stop a click. `script()` runs in the main world of the page, as in 4.3.1 and 5.3.0, and so does the locator of a selector with an engine of the option `selectorEngines` without `contentScript`, as in Playwright. In the main world, the locator keeps a reference to the page's `requestAnimationFrame` from its first call in the document, as Playwright's builtins do, and keeps its state out of the page's globals. |
| `Api\AwaitableWebpage` | As in pest-plugin-browser, retries a failed call until `Playwright::timeout()` has passed, if it is over 1000 ms, and reports a browser error as a failed expectation. A call that the browser did not respond to in time is not retried; see [calls and retries](#calls-and-retries). |
| `Exceptions\BrowserExpectationFailedException` | As in pest-plugin-browser, adds five things to the message of a failure on a page: a screenshot in `tests/Browser/Screenshots/<test>.png`, the path of the trace with `--trace`, the console logs, the JavaScript errors and the app's last error. A page that is gone or does not respond gets no screenshot, console logs or JavaScript errors, so the failure does not wait twice. With `--debug` or `pest()->browser()->debug()`, it saves no screenshot, as in 5.3.0. |
| `Playwright\Tracing` | Records the trace of a context in trace format 10 of Playwright 1.65.1, as `tracing.ts` does. Each action carries the class, the method and the parameters of the call that 5.3.0 sends to Playwright, such as `Frame.click`, so the trace viewer gives it Playwright's title. The screencast comes from `Page.startScreencast` as JPEG frames: each frame within 500 ms of a call, otherwise one every 200 ms, as `ScreencastTracingRecorder` in `tracing.ts` does. The events and each frame go to a temporary directory of the trace as they arrive, so a long test does not hold them in memory. `Support\Zip` streams each file into the archive with zlib, so the trace needs no `zip` extension, and switches to ZIP64 at 65,535 entries or 4 GiB. Each frame, also a cross-site one, gives a DOM snapshot before, at and after each call, as the flags of the method in `protocolMetainfo.ts` say. `snapshotter.js`, the streamer of `snapshotterInjected.ts`, takes it. A snapshot names only what changed since the last one of its frame, and the `iframe` of a frame links to its snapshot. As `markTargetElements()` does, the locator marks each element that an action acts on, and, for a read of one element, the first match; any other read marks none. So the snapshot at the input of an action highlights its target. |
| `Playwright\HarTracer` | Records each request of the pages and the service workers of a traced context as a HAR entry in `trace.network`, after `harTracer.ts` of Playwright 1.65.1: the response, the redirect, the failure, the cookies, the timings and the sizes. Each WebSocket of a page gets an entry from the `Network.webSocket*` events of CDP, with its handshake, its error and its sent and received frames in a file of `resources/`. With `PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES` set, it keeps no frames, but still the time and the size, as `tracing.ts` does. As in Playwright, a new document in the main frame stops recording the page's WebSockets, and the end of the trace writes each entry that has not ended in the order of its start. The body of a response, except that of a script, and the body of a request go to `resources/` at once, up to 5 MB each; see [differences on purpose](#differences-on-purpose). A trace turns on the `Network` domain in each session of its context, and its end turns it off again, unless the context is offline or sends extra headers ([P1](#browser-flags)). |
| `Support\JavaScriptSerializer` | Returns the value of `script()` as pest-plugin-browser does: a date as `DateTimeImmutable`, a BigInt as a string, `NaN` and `Infinity` as floats. |
| `Drivers\LaravelHttpServer` | Serves the app of the test to the browser from the test process, as pest-plugin-browser does with amphp. `visit('/path')` loads from the same app. So the page sees the `RefreshDatabase` transaction, the user of `actingAs()`, `config()` set at run time, and the fakes. Before each browser test, it points `app.url` and the URL generator at the server and calls `forceScheme('http')`; at each request, it points them at the host of the request ([A10](#app-server)). It sends the files in `public/` directly. For a page that `visit()` opens, it clears what Livewire, Inertia and Ziggy keep from one request for the next, as pest-plugin-browser does. |
| `Drivers\FormBody` | Reads the fields and files of a request body as PHP does ([A9](#app-server)). A test sends each body of a set to `php -S` and compares what the app gets. |
| `SorgeIt\HttpServer` | The HTTP/1.1 server below it, without an event loop ([`sorge-it/http-server`](https://github.com/sorge-it/http-server)). While the test waits for the browser, the wait loop selects over the pipe and the server sockets. So the server responds to a request while the test waits for the page. |
| `Filters\UsesBrowserTestCaseMethodFilter` | Marks a test as a browser test, as pest-plugin-browser does: a file below `tests/Browser/`, or a closure whose first call of `visit(` follows whitespace, `(`, `,` or `:`, or that calls `Livewire::visit()`. Any other test keeps its app as it is. A browser test that calls `debug()` runs alone, through Pest's `only()`, with a window; with `--debug`, each browser test has a window. |

The browser starts with the flags of the `Minimal` profile; see [browser flags](#browser-flags).

### Page context

A page opens as with pest-plugin-browser: the desktop device (1728 × 1117 CSS pixels, device pixel
ratio 2), the locale `en-US`, the timezone `UTC`, the light color scheme, no preference for reduced
motion and a timeout of 5000 ms.

Each page of `visit()` has a browser context of its own, with the settings of its chain. As in
pest-plugin-browser, the first setting of a kind wins:
`withHost('a.localhost')->withHost('b.localhost')` opens `a.localhost`, and an option of `visit()`
wins over each setting of the chain.

- **Cookies.** `withCookie('name', 'value', $options)` and `withCookies([...])` set cookies in the
  context before the page opens, so the first request sends them. They add up in the order of the
  calls. `$options` takes the fields of a Playwright cookie: `url`, `domain`, `path`, `expires`,
  `httpOnly`, `secure`, `sameSite` and `partitionKey`. A cookie without `url` and `domain` gets the
  URL of the page, as in 5.3.0. A cookie with a `url` gets its host as the domain, the directory of
  its path as the path, and `secure` for `https`. A wrong value fails with Playwright's
  message, such as `cookies[0].sameSite: expected one of (Strict|Lax|None)` or
  `Cookie should have either url or path`.
- **Host.** `withHost('app.localhost')`, or the option `host` of `visit()`, opens a path on that
  host with the port of the app server, such as `http://app.localhost:49152/dashboard`. It changes
  only a path: a full URL, or a name such as `example.com`, opens as without it, and its later paths
  stay on its own host. A path of `navigate()` stays on the host of `withHost()`. The app
  sees the host in `request()->getHost()`, in `Route::domain()`, and in the URLs of `route()`,
  `url()` and `asset()` ([A10](#app-server)). The browser resolves the name: Chrome gives each
  name below `.localhost` the loopback address; another name needs DNS or `/etc/hosts`.
- **Position.** `geolocation($latitude, $longitude)` gives the page that position, with an
  accuracy of 0 and the permission `geolocation` for every origin. `from()->berlin()` and the 12
  other cities of `Enums\City` set the position, the timezone and the locale of the city, as in
  5.3.0. The options `geolocation` and `permissions` of `visit()` take Playwright's values,
  such as `['permissions' => ['notifications']]`. A position out of range or an unknown permission
  fails with Playwright's message, such as `Unknown permission: teleport`.
- **Network.** `offline()` takes each page of the context off the network, and `online()` puts it
  back, as `setOffline()` of Playwright does: a request fails, `navigator.onLine` follows, and the
  page gets the `offline` or `online` event. A page that the context opens later starts in the same
  state. The option `offline` of `visit()` opens the page without the network, so its first call
  fails with `net::ERR_INTERNET_DISCONNECTED`, as in Playwright.
- **Several pages.** `visit(['/', '/about'])` gives one page for each URL, under the keys of the
  list, each in a context of its own; a page opens at its first call. A call goes to each page in
  the order of the list, and a setting such as `on()->mobile()` or `withLocale()` holds for each
  page. A call that reads, such as `url()`, fails after the first page with
  `Attempted to fetch page information in multiple pages`. Take the list apart to read one page:
  `[$home, $about] = visit(['/', '/about'])`. The list also takes `foreach`, `count()`, `isset()`,
  `$pages[1]` and `unset()`; a key that it does not have fails with `Offset … does not exist.`
- **Options of `visit()`.** As in 5.3.0, each option goes to the context and to the navigation,
  and each drops a key that the Playwright 1.65.1 validator does not know, such as a typo; so
  does `navigate()`. A wrong value of the context fails before the context and its page exist; a
  wrong `waitUntil` or `referer` fails at the navigation, after them, as in Playwright and 5.3.0.
  Each fails with the message of the validator, such as
  `viewport.width: expected integer, got string`, or of the checks of a new context, such
  as `"deviceScaleFactor" option is not supported with null "viewport"`: the device of `visit()`
  always sets a scale factor, so `noDefaultViewport` fails as in 5.3.0. A backed enum is its value.
  `screen` sets `screen.width` and `screen.height` until a `resize()`, which sets them to the
  viewport. `forcedColors` and `contrast` set the media features `forced-colors` and
  `prefers-contrast`; without them, they are `none` and `no-preference`, and `no-override` leaves
  them to the browser. `javaScriptEnabled: false` runs no script of the page; `script()` still
  works. `bypassCSP` lets a page run what its Content Security Policy forbids, and
  `ignoreHTTPSErrors` opens a page whose certificate the browser does not trust; each also holds in
  a cross-site frame. `serviceWorkers: 'block'` makes `navigator.serviceWorker.register()`
  register nothing. A download goes to a directory of the context in the user data directory, which
  goes with the context; `acceptDownloads: 'deny'` cancels it.
- **Headers, credentials and proxy.** `extraHTTPHeaders` takes a list of `['name' => …, 'value'
  => …]`, as Playwright gets it from 5.3.0, and sends each header with each request of the page;
  of two headers with the same name, regardless of case, the last wins. `httpCredentials` takes a
  list of `['username' => …, 'password' => …]` with an optional `origin`. When a server asks for
  credentials, the package answers with the first entry that has no `origin` or the origin of the
  request. A wrong password ends with the 401 response: a second request for credentials is
  canceled. As in Playwright, `send` changes only the requests of
  `APIRequestContext`, which pest-plugin-browser does not have; a page sends the credentials when
  the server asks for them. `proxy` takes `server`, `bypass`, `username` and `password`, and sends
  each request of the page through the proxy, with the credentials when the proxy asks for them.
  As in Playwright, the loopback, such as `127.0.0.1` or `localhost`, also goes through the proxy,
  unless `bypass` names one of its hosts, such as `'bypass' => '127.0.0.1'`: then Chrome sends the
  whole loopback past the proxy. A server without a scheme, such as `127.0.0.1:3128`, is `http`.
  A SOCKS proxy fails with credentials, as in Playwright.
- **Storage state.** `storageState` takes the state that `storageState()` of Playwright gives, as
  an array: `cookies`, `origins` with the `localStorage`, the IndexedDB databases and the OPFS files
  of each origin, and the WebAuthn `credentials`. As in Playwright, the context gets the cookies,
  then one temporary page of the context opens each origin in turn, with an empty page for each of
  its requests, writes the storage of that origin, and closes after the last one. A credential with
  empty keys gets a new pair, and with an empty `id` or `userHandle` 16 random bytes. Each page of
  the context has the credentials in a Chrome virtual authenticator. A path of a file fails, as in
  5.3.0, with `storageState: expected object, got string`; read the file with `json_decode()` first.
- **Frames and workers.** A cross-site frame that Chrome runs in a process of its own, each
  dedicated worker of a page and each service worker of the context get the state of the context,
  as in Playwright: offline, the extra headers and the HTTP authentication credentials. A frame
  also gets the position, the emulation and the WebAuthn credentials of its page.
- **Selector engines.** `selectorEngines` adds engines by name, each with the `source` of an object
  with `queryAll(root, selector)`, as `['name' => 'tag', 'source' => '({ queryAll: (root, name) =>
  [...root.querySelectorAll(name)] })']`. As in Playwright, an engine runs where the page runs and
  sees its globals, or with `'contentScript' => true` in the isolated world of the locator. A name
  that Playwright keeps, such as `css`, fails with its message. `strictSelectors`,
  `testIdAttributeName` and `baseURL` have no effect on the calls of 5.3.0, as in Playwright: 5.3.0
  sends the strictness of each locator, names `data-testid` itself for `@`, and gives the
  navigation a full URL.

### Browser flags

The browser starts with the flags of a profile. `Profiles\Minimal` is the default and the only
profile of the package. Set the profile and the flags in `tests/Pest.php`; see
[configuration](#configuration).

- A profile is a class that implements `Profiles\Profile`: `flags()` gives a list of
  `Profiles\Flag`. A flag can say what it does, why the profile has it and where it comes from;
  each flag of `Minimal` says all three. `Chromium::useProfile(new YourProfile)` sets the profile.
- An added flag takes the place of a flag of the profile with the same name: Chrome takes the last
  value of a name, such as the value of `--disable-features`. Removing a name removes each flag of
  that name; removing a flag with its value removes only that flag. When a flag is added and
  removed, the last call counts.
- The package sets `--remote-debugging-pipe`, `--user-data-dir` and the first page itself, and opens
  no port. A call with one of these flags, with `--remote-debugging-port` or with an argument that
  does not start with `--` throws an `InvalidArgumentException` that names the reason.
- A browser that runs with other flags restarts at the next `visit()`, and the pages of the old
  one close. Set the flags before the first `visit()` of a test.

`Minimal` keeps the flags that make a page look and run as with pest-plugin-browser, and those
that keep the browser quiet. The package differs from Playwright on purpose; the costs come
from the private app that the section [Measurements](#measurements) describes:

| Difference | Why | Cost with Playwright |
|---|---|---|
| `Network.disable` on each page (P1) | Nothing listens to the network events, and each event of a request carries its whole body. A page that is offline, or has the option `extraHTTPHeaders`, has the network on, as in Playwright: only with the network on does Chrome fail a `fetch()` of an offline page and send the extra headers. A trace has it on while it records, because it keeps each request. With the network on, the package sets `maxPostDataSize` of `Network.enable` to 1, so an event carries no request body. While the page is offline, its requests end before they reach the network. | 34 s of browser CPU time and 40 s of PHP CPU time |
| The locator runs in an isolated world, with its own smaller code (P2) | Playwright puts a 300 KB script in each page; the locator of this package is less than half that size. | 9 s of browser CPU time in the runs of 2026-10-28, against the smaller locator of that time |
| The package sends each function to a document once (P3) | A call then sends the function's name and the arguments. | not measured; a call of this package with a CSS selector sends less than 1 KB |
| `Minimal` leaves out 13 flags of Playwright 1.60: `--disable-field-trial-config`, `--disable-client-side-phishing-detection`, `--disable-component-extensions-with-background-pages`, `--disable-edgeupdater`, `--disable-features=AvoidUnnecessaryBeforeUnloadCheckSync,BoundaryEventDispatchTracksNodeRemoval,DestroyProfileOnBrowserClose,DialMediaRouteProvider,GlobalMediaControls,HttpsUpgrades,LensOverlay,MediaRouter,PaintHolding,ThirdPartyStoragePartitioning,Translate,AutoDeElevate,RenderDocument,OptimizationHints,msForceBrowserSignIn,msEdgeUpdateLaunchServicesPreferredVersion`, `--allow-pre-commit-input`, `--no-service-autorun`, `--export-tagged-pdf`, `--disable-search-engine-choice-screen`, `--unsafely-disable-devtools-self-xss-warnings`, `--edge-skip-compat-layer-relaunch`, `--disable-infobars`, `--enable-unsafe-swiftshader` (P4) | A simpler build: `Minimal` has only the flags with a reason in its table. A page that needs one of these, such as WebGL without a GPU, gets it with `Chromium::addArguments()`. | 3 s of browser CPU time, within the spread of the runs of about ±15 s |

#### `Minimal` profile flags

| Flag | Does | Why | Source |
|---|---|---|---|
| `--headless` | Starts the browser without a window. `chrome-headless-shell` has none in any case. | The command line matches Playwright's. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromium.ts |
| `--enable-automation` | Marks the browser as driven by automation. | `Browser.getBrowserCommandLine` of CDP works only with it. `navigator.webdriver` is true without it as well (2026-10-28). | Puppeteer 25.16, packages/puppeteer-core/src/node/ChromeLauncher.ts |
| `--disable-dev-shm-usage` | Puts shared memory in the directory for temporary files, not in `/dev/shm`, which a container makes small. | The browser starts in a container. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--force-color-profile=srgb` | Renders all colors in sRGB, whatever the display. | A page renders as with pest-plugin-browser, and a screenshot is the same picture. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--hide-scrollbars` | Draws no scrollbars, so a screenshot shows only the page. | A page renders as with pest-plugin-browser, and a screenshot is the same picture. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromium.ts |
| `--mute-audio` | Plays no sound. | A test on a desktop machine is silent. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromium.ts |
| `--blink-settings=primaryHoverType=2,availableHoverTypes=2,primaryPointerType=4,availablePointerTypes=4` | Tells CSS media queries that the device has a mouse that can hover, as a desktop has. | A page renders as with pest-plugin-browser, and a screenshot is the same picture. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromium.ts |
| `--disable-background-networking` | Stops the requests the browser makes on its own, such as for Safe Browsing. | The browser sends no request of its own: a test sees only its page's requests, and the browser's own requests cost no CPU. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-background-timer-throttling` | Runs the timers of a page in the background at full rate. | The timers of a page run at full rate, even in a page that a parallel test hides. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-backgrounding-occluded-windows` | Treats a window that another one covers as visible. | The timers of a page run at full rate, even in a page that a parallel test hides. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-renderer-backgrounding` | Gives the renderer of a page in the background the same priority as one in the foreground. | The timers of a page run at full rate, even in a page that a parallel test hides. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-back-forward-cache` | Loads a page again when the history goes back to it, instead of from memory. | A page that the history goes back to loads again, as with pest-plugin-browser. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-breakpad` | Turns off the crash reporter. | The browser sends no request of its own: a test sees only its page's requests, and the browser's own requests cost no CPU. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-component-update` | Downloads no update of a component after the start. | The browser sends no request of its own: a test sees only its page's requests, and the browser's own requests cost no CPU. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-default-apps` | Installs no default apps. | The browser sends no request of its own: a test sees only its page's requests, and the browser's own requests cost no CPU. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-extensions` | Loads no extension. | The browser sends no request of its own: a test sees only its page's requests, and the browser's own requests cost no CPU. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-hang-monitor` | Shows no dialog for a page that does not respond. | No dialog or prompt of the browser stops a test. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-ipc-flooding-protection` | Does not slow down a page that navigates or changes its history very often. | A test that navigates fast is not slowed down. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-popup-blocking` | Opens each popup. | A popup opens as with pest-plugin-browser. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-prompt-on-repost` | Sends a form again on reload without asking. | No dialog or prompt of the browser stops a test. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--disable-sync` | Turns off the sync of the user data directory with an account. | The browser sends no request of its own: a test sees only its page's requests, and the browser's own requests cost no CPU. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--metrics-recording-only` | Records metrics, but sends none. | The browser sends no request of its own: a test sees only its page's requests, and the browser's own requests cost no CPU. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--no-first-run` | Skips the dialogs of the first start. | No dialog or prompt of the browser stops a test. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--no-default-browser-check` | Does not ask to be the default browser. | No dialog or prompt of the browser stops a test. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--password-store=basic` | Keeps passwords in the user data directory, not in the system keyring. | No dialog or prompt of the browser stops a test. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--use-mock-keychain` | Does not use the macOS Keychain, so no dialog asks for access. | No dialog or prompt of the browser stops a test. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--enable-features=CDPScreenshotNewSurface` | Takes a screenshot from a new surface, so it does not wait for more frames. | A screenshot takes less time, as with pest-plugin-browser. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromiumSwitches.ts |
| `--no-sandbox` | Starts the renderers without Chrome's sandbox. Most containers give Chrome no user namespace for it. | On Linux only, where most containers give Chrome no user namespace for its sandbox. Playwright sets it on every platform unless `chromiumSandbox` is true; on macOS, the package leaves it out to close a security hole, so `chrome-headless-shell` starts with its sandbox and renders. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromium.ts |

With `headed()`, `--headed` or `--debug`, the browser starts without `--headless`,
`--hide-scrollbars`, `--mute-audio` and `--blink-settings`, because Playwright sets these four only
for a browser without a window.

### Differences on purpose

This section names where the package differs from pest-plugin-browser or Playwright 1.65.1, and the
reason for each difference. [Browser flags](#browser-flags) names four more, P1 to P4, with their
cost, [limits](#limits) the limits of 8 MB and 16 MB, and [security](#security) one more: the 421
for a `Host` header that is neither the server's own address nor a host of the test, to close a
security hole of the original.

Each topic starts with a word in bold, in the order of the README.

**Window.** `headed()`, `--headed`, `--debug` and a test with `debug()` start the Chrome of
`CDP_BROWSER_CHROME`, as [configuration](#configuration) shows. Playwright starts its `chromium` for
a window, not `chromium-headless-shell`; the browser installer pins only `chrome-headless-shell`,
which has no window, so a start with it fails at once and names `CDP_BROWSER_CHROME`. The reason: a
simpler build, with one pinned browser.

**Browser type.** `--browser` without a value fails with
`The "--browser" argument requires a value. Usage: --browser <browser-type> (e.g., chrome).`, where
5.3.0 also names `firefox` and `webkit`. The usage names only a type that runs: `--browser firefox`
and `--browser webkit` fail with `The specified browser type is not supported`. The reason: to name
the cause of a failure.

**Trace.** A failed test with `--trace` names [trace.playwright.dev](https://trace.playwright.dev)
in its failure, and a run outside CI opens that page with `open` or `xdg-open`; you drop the trace
file onto it. 5.3.0 opens the trace with `node_modules/.bin/playwright show-trace` and names
`npx playwright show-trace` in the failure; its GitHub Actions job summary names both. The reason:
no Node.

A trace takes the DOM snapshot in the isolated world of each frame, from the first call of the
document on; Playwright takes it in the main world of the page, from an init script. A style sheet
that the page changes through the CSSOM, for example with `insertRule()`, keeps its text from the
document, and a custom element keeps no state of its own in the snapshot. The reason: a simpler
build, because the snapshot runs in the isolated world of the locator ([P2](#browser-flags)).

The snapshot before a call waits at most 1 s; on a page that does not answer, a call can fail up to
1 s after its timeout, and a call that timed out has no snapshot after it. Playwright takes the time
of the snapshot from the timeout of the call. The reason: to name the cause of a failure. A call
measures its timeout from its own start, as in 5.3.0, and its message names it.

A trace keeps no body of a request or a response that is larger than 5 MB or whose size it cannot
know before it fetches the body, such as a compressed body from the cache; the entry keeps the size
that it knows. Playwright keeps each body. The reason: to save memory. Chrome gives a body whole,
and PHP holds it several times while it decodes it.

**Livewire.** The page of `Livewire::test()` holds the HTML of the component as it is. 5.3.0 puts
that HTML into the Blade template of the page, so Blade runs it a second time: text of the
component such as `{{ 1 + 1 }}` shows as `2`, and an `@php` in it runs. This fixes a fault in the
code of 5.3.0.

**Page context.** A request for credentials that `httpCredentials` or `proxy` does not answer ends
with the 401 of the server or the 407 of the proxy. Playwright 1.65.1 leaves it to the browser:
`chromium-headless-shell` shows that answer, but a distribution's Chromium, such as Alpine's, fails
a navigation with `net::ERR_INVALID_AUTH_CREDENTIALS` and holds a `fetch()` for good. The reason: to
name the cause of a failure, the same with each build.

With `httpCredentials` or the credentials of `proxy`, each request of the page waits until the
test process reads the browser again; Playwright lets it go on at once in Node
([rules for tests](#rules-for-tests)). The reason: no Node.

The WebAuthn credentials of `storageState` are in a Chrome virtual authenticator for the page,
which also answers each frame of the page. Playwright 1.65.1 answers `navigator.credentials` with
a script in each frame and signs in Node. Here Chrome checks a request as for a real key: a
cross-origin frame needs `allow="publickey-credentials-get"`, and the `rpId` must be the host of
the page or a domain above it, not an IP address. The reason: no Node, and a simpler build. PHP has
no signer outside the page without `ext-openssl`; Chrome makes the credentials and signs with them
itself.

A path of `navigate()` stays on the host of `withHost()`, such as
`http://app.localhost:49152/settings` after `visit('/dashboard')->withHost('app.localhost')`. 5.3.0
sets the host only while the page opens, so its `navigate('/settings')` goes to `127.0.0.1`, and
the cookies of the host are missing
([`PendingAwaitablePage` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Api/PendingAwaitablePage.php)).
This fixes a fault in the code of 5.3.0.

`pest()->browser()->withHost()` binds no server to the host. The app server stays on `127.0.0.1`
and answers the host with its port; the browser resolves the name, so it must be below `.localhost`
or resolve to `127.0.0.1`, as the [rules for tests](#rules-for-tests) say. 5.3.0 also binds its
Node server to the host. The reason: no Node.

**Sandbox.** On macOS, the browser starts with Chrome's sandbox. Playwright passes `--no-sandbox` on
every platform unless `chromiumSandbox` is true, and 5.3.0 does not set `chromiumSandbox`
([browser flags](#browser-flags)). The reason: to close a security hole of the original.

**App server.** A path in a test that no Laravel app serves fails at once. The first call after
`visit('/dashboard')`, and `navigate('/dashboard')`, then throw an exception that names the path and
the fix. The original hands the path to the browser, which reports only an invalid URL. The message
of a wait that times out names the setting that gives a slow page more time,
`pest()->browser()->timeout()`. The reason: to name the cause of a failure.

A request of a page ends with its test. In 4.3.1 and 5.3.0 the server runs for the whole worker, so
a request from a page that closed, still waiting in a socket, gets its response from the app of the
next test, with its routes and its database. Under `withoutExceptionHandling()`, its error fails the
next test. Here the server stops after each test and listens on a new port for the next. This fixes
a fault in the code of 4.3.1 and 5.3.0.

PHP collects garbage cycles after each test that opened a page or served the app. A request during
the test may hold a large body in a cycle, and the next test needs that memory at once, not at
PHP's next garbage collection. A test without a page or a server pays nothing. The reason: to save
memory.

The server reads a file in `public/`, `response()->file()` and `download()` in pieces; only a script
in `public/` whose asset URL it rewrites ([A4](#app-server)) is read whole. A range of a video
(206), `streamDownload()` and a file deleted after sending go through a temporary file. The reason:
to save memory.

**Calls and retries.** `script()` and `assertScript()` do not retry a script the browser did not
respond to in time. In 4.3.1 an attempt has no limit: Playwright drops the `timeout` of an
evaluation, so a longer script is never cut short. 5.2.0 cuts each attempt at 1 s and runs the
script again; 5.3.0 gives each attempt the time that is left. Here each attempt has the time that
[R2](#calls-and-retries) gives, and a script that throws gets one last attempt after a timeout over
1000 ms, as in 4.3.1 and 5.3.0. When the value of `assertScript()` differs from the expected one, it
runs the script again at each attempt until the timeout, as in 5.3.0. This fixes a fault in the code
of 5.3.0, where a script with a side effect, such as a `fetch()` that posts, runs twice for one slow
response.

An assertion other than `assertScript()` only reads the page: when its last attempt gets no
response, the failure reports the message of the previous attempt, not the timeout. The reason: to
name the cause of a failure.

`pest()->browser()->timeout(0)` gives each call to the browser and each wait a timeout of one day;
in Playwright, 0 means no timeout. The reason: a known problem, a call without a response that
waits forever ([C6](#browser-connection)); here a browser that hangs fails the test after a day.

`waitForEvent()` waits. In 4.3.1 and 5.3.0 it returns at once: `Page::waitForLoadState()` builds the
generator of its call and never runs it, so no message reaches the browser. Here it returns when the
page has the state, `load`, `domcontentloaded` or `networkidle`, or fails at the timeout. A page
that never stops requesting never reaches `networkidle`. This fixes a fault in the code of 4.3.1
and 5.3.0.

**Browser process.** `Playwright::forget()` ends the browser of the worker at once, and the next
`visit()` starts a new one. In 5.3.0 the browser belongs to the Node server, and `forget()` leaves
it running there. Here the package owns the process, and a forgotten one would keep running until
the run ends. The reason: a known problem, processes that stay
([browser process](#browser-process)).

**Selectors and frames.** A selector that enters a frame and fails names the selector, such as
`Frame locators are not allowed inside composite locators, while querying "body >> internal:has=…"`.
Playwright names the JavaScript locator that its code generator writes for it. A test in PHP writes
the selector, not that locator, so the message names the selector. For the same reason, the option
`testIdAttributeName` of `visit()` changes no message: Playwright reads it only to write such a
locator, `getByTestId()`, for each match of a strict selector. The reason for both: to name the
cause of a failure.

In the callback of `withinFrame()`, the calls that Playwright has only on a page go to the tab: the
keyboard, the mouse, `screenshot()`, `resize()`, `refresh()`, `back()` and `forward()`. 5.3.0
makes a `Page` from the GUID of the frame and sends these calls to the frame, which has no such
method in Playwright, so they fail
([`InteractsWithFrames` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Api/Concerns/InteractsWithFrames.php)).
So `withKeyDown()` and `screenshot()` work in a frame here. This fixes a fault in the code of 5.3.0.

**Actions.** `attach()` with a path that is not a readable file, such as a directory, fails before
the page is asked; the original sends a directory as an empty file. The reason: to name the cause of
a failure.

A click option with the value `NAN` or `INF` fails with its own message, such as
`delay: expected a finite number, got NAN`: JSON, which carries the options to Playwright, has no
such number. The reason: to name the cause of a failure.

**Assertions.** `assertIndeterminate()` first asserts, as `assertNotChecked()` does, that the
element is not checked, then reads the property `indeterminate` of that same element: the element of
the selector, or the field of its label, also one found by its text, such as
`assertIndeterminate('Partly')` for the checkbox in the label `Partly`. 4.3.1 and 5.3.0 look the
selector up again with `document.querySelector()`, which throws for a text selector and, for a
selector of the label, finds the label instead of its checkbox
([`assertIndeterminate()` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Api/Concerns/MakesElementAssertions.php)).
`assertRadioNotSelected()` without a value reads every radio of the group, and `assertCount()`
counts every match; 4.3.1 and 5.3.0 read the first 100, where their `Locator::count()` stops
([`count()` of 4.3.1](https://github.com/pestphp/pest-plugin-browser/blob/v4.3.1/src/Playwright/Locator.php),
[`count()` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Playwright/Locator.php)).
So `assertCount('ul > li', 150)` passes here for 150 items and fails there with `found 100`. Both
fix a fault in the code of 4.3.1 and 5.3.0.

`assertNoAccessibilityIssues()` also finds the violations of a cross-origin frame. 5.3.0 loads
axe-core into such a frame too, but axe-core takes the answers of its own origin only, unless
`allowedOrigins` names others. So 5.3.0 silently skips that frame
([`injectAxe()` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Playwright/Page.php)).
Here each axe-core that the package loads takes the answers of every origin. A page with its own
`window.axe` keeps its settings. The report names an element in a shadow root by the selector of
each host and of the element, joined by a space, as it joins the selectors of the frames on the
way. axe-core gives that target as a list inside the list, and 5.3.0 fails on it with a `TypeError`
([`AccessibilityFormatter` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Support/AccessibilityFormatter.php)).
Both fix a fault in the code of 5.3.0.

**Screenshots.** The comparison of `assertScreenshotMatches()` follows `expectScreenshot()` of
Playwright 1.65.1, with these differences:

- A screenshot that fails, such as during a navigation, fails the assertion with the browser
  error. Playwright waits for a navigation before each screenshot and takes a failed one again.
  The reason: to name the cause of a failure.
- When the timeout passes while the first screenshot still differs, there is no previous screenshot
  to compare it with. The message has the form of each timeout message of the package,
  ``A match with the snapshot did not happen within … ms on …``; Playwright says
  `Timeout 30000ms exceeded`. The reason: to name the cause of a failure.
- Image data that is not a whole zlib stream fails with
  `The image data of the PNG is not a whole zlib stream.`, where pngjs gives the message of zlib in
  Node. The reason: no Node, and PHP has no such message.
- When the image data is shorter than its width and height need, the missing bytes read as zeros, as
  pngjs reads them under Node 24; so do missing bytes in `IHDR` or `tRNS`, where Node throws a
  `RangeError`. The reason: no Node, and one result for each PNG.

5.3.0 is meant to write the diff view on each failure and to open it with `--diff`, but with
Playwright 1.61 or later its client throws first, so 5.3.0 never writes it and `--diff` does
nothing. This package writes it on each failure with a diff and opens it with `--diff`
([selectors, actions and screenshots](#selectors-actions-and-screenshots)). This fixes a fault in
the code of 5.3.0.

5.3.0 calls `exec()` with the path in double quotes: a `"` in the path of the project breaks the
call, a shell runs a `$(…)` or a backtick in it, and the program's error output shows in the
run. This package runs `open` or `xdg-open` with the path as its one argument, without a shell,
and drops the output. The reason: to close a security hole of the original.

`screenshotElement()` with a selector without a match fails with ``Element not found: no element
matches the selector `…` on ….``, where 5.3.0 says `Element not found`. The reason: to name the
cause of a failure.

The diff view has the tabs `Diff` and `Slider` of 5.3.0, but its slider is a range input with CSS,
where 5.3.0 loads Alpine.js and `image-compare` of Cloud Four. The reason: a simpler build, with no
third-party script to license and pin.

### Limits

What a page sends is bounded:

- A request from the page may have a body of up to 8 MB ([A8](#app-server)). The server reads
  and drops the rest of a larger one, so the browser shows the 413.
- The fields and files of a form are bounded by `post_max_size`, `upload_max_filesize`,
  `max_file_uploads`, `max_input_vars` and `max_multipart_body_parts` of the PHP that runs Pest,
  and by a `MAX_FILE_SIZE` field of the form; with `file_uploads` off, no file comes
  ([A9](#app-server)).
- A message from the browser may be up to 16 MB. A larger one, such as a `console.log()` of 20 MB,
  is dropped as it arrives.
- A message that would not fit in the `memory_limit` once read is dropped as well.
- A call whose response is dropped fails at once, names why and is not retried.
- A request whose event is dropped, such as a form post of 20 MB, goes on all the same. With
  `httpCredentials` or the credentials of `proxy`, which pause each request, the package keeps the
  id of the paused request and lets it continue.
- A screenshot is the largest response. The PNG of a long page full of photos or noise can be over
  16 MB: `screenshot()` then fails at once, and the message names `Limits::setMessage()`. Raise the
  limit, or take the viewport with `fullPage: false`.

The reason for the limits of 8 MB and 16 MB: to save memory. The limits of a form are those of
PHP ([A9](#app-server)).

The app of the test is not bounded, as in 4.3.1 and 5.3.0, where it runs in the test process too:

- It can still use up the memory on its own.
- A request runs until its handler returns. A stream that never ends, such as the `while (true)`
  of an `eventStream()`, holds the test without a timeout.
- A stream that closes every output buffer, including those of the test, writes its body to the
  terminal, and the browser gets an empty response.

Set the request body limit and the message limit in `tests/Pest.php`; see
[configuration](#configuration). `setRequestBody(0)` sets no limit. `setMessage()` refuses a limit
below 1 MB, and `setRequestBody()` one below 0, with an `InvalidArgumentException` that names the
value. The limits are not part of `pest()->browser()`, which has no setting that pest-plugin-browser
lacks.

### App server

These rules cover the app server, layers 3 and 4 of the [peers](#peers). Each rule names a peer: the
project whose behavior the package follows for that layer. Each row has a test that carries its ID.
The Original column links the pull request of pest-plugin-browser or the Pest issue that describes
the problem. Where a row differs from 5.3.0, the reason is that the package solves a known problem
of the original; the limit of A8 is lower to save memory, as [limits](#limits) says.

| # | What the package does | Peer | Original |
|---|---|---|---|
| A1 | A cookie that a request queues goes out with that response only. One that the test queues before the first request does not go out; a test that needs it uses `$this->withCookie()` of the Laravel test case. As in 5.1.0; 4.3.1 sends a queued cookie with each later response. | FrankenPHP | [pest-plugin-browser #257](https://github.com/pestphp/pest-plugin-browser/pull/257) |
| A2 | A scoped instance that a request resolved is gone at the next request. One that the test bound or resolved before stays. As in 5.3.0. | FrankenPHP | [pest-plugin-browser #295](https://github.com/pestphp/pest-plugin-browser/pull/295) |
| A3 | Under `withoutExceptionHandling()` an app error is thrown into the test once, as in 5.3.0 (#324); 5.2.0 throws it again at each later call. `visit()`, `navigate()` and `refresh()` drop the error that the previous document left, except `navigate()` in the callback of `withinFrame()`, and `back()` and `forward()` drop it when they reach another document, so the message of a failure does not name it. The same holds for the error at a step that reached the browser and ran out of time. A step within the document, a step that never went to the browser, or one at the start or end of the history keeps the error. | pest-plugin-browser | [Pest #2009](https://github.com/pestphp/pest/issues/2009), [pest-plugin-browser #324](https://github.com/pestphp/pest-plugin-browser/pull/324) |
| A4 | A file in `public/` goes out with its `Content-Length`, also a script whose asset URL the package rewrites. | FrankenPHP | [pest-plugin-browser #293](https://github.com/pestphp/pest-plugin-browser/pull/293) |
| A5 | A streamed body goes out byte for byte, as in 5.3.0. | FrankenPHP | [pest-plugin-browser #267](https://github.com/pestphp/pest-plugin-browser/pull/267), [pest-plugin-browser #336](https://github.com/pestphp/pest-plugin-browser/pull/336) |
| A6 | A file in `public/` over 8 KB goes out whole, as in 5.0.1; 4.3.1 cuts a script in `public/` over 8 KB at 8 KB. | FrankenPHP | [pest-plugin-browser #208](https://github.com/pestphp/pest-plugin-browser/pull/208) |
| A7 | A 204 and a 304 go out without a body, so the next response on the same connection stays intact. | FrankenPHP | [pest-plugin-browser #254](https://github.com/pestphp/pest-plugin-browser/pull/254) |
| A8 | A request from the page may have a body of up to 8 MB, PHP's default `post_max_size`; a larger one gets a 413. 5.1.0 and later take up to 64 MB, 4.3.1 up to 128 KB. | FrankenPHP | [pest-plugin-browser #260](https://github.com/pestphp/pest-plugin-browser/pull/260) |
| A9 | A form, URL-encoded or `multipart/form-data`, reaches the app with its fields and files as PHP and `Request::createFromGlobals()` of the installed Symfony read them. Names such as `tags[]` and `files[cv]` nest, an empty file input gives no file, and the type of a file ends at its first `;`. The list below the table gives the methods, the limits, the files and the differences from the original. | FrankenPHP | [pest-plugin-browser #261](https://github.com/pestphp/pest-plugin-browser/pull/261), [pest-plugin-browser #285](https://github.com/pestphp/pest-plugin-browser/pull/285), [pest-plugin-browser #286](https://github.com/pestphp/pest-plugin-browser/pull/286), [pest-plugin-browser #318](https://github.com/pestphp/pest-plugin-browser/pull/318) |
| A10 | The app sees the host of each request. For each request, `app.url` and the origin and the asset origin of the URL generator follow the `Host` of the request, as in 5.3.0. So on the host of `withHost()`, `Route::domain()` matches, and `route()`, `url()` and `asset()` name that host. A built script in `public/` names the host of the request as its asset URL, as 5.3.0 names the host of `withHost()` while the page loads. | FrankenPHP | [pest-plugin-browser #258](https://github.com/pestphp/pest-plugin-browser/pull/258) |

These are the details of A9:

- **Methods.** A POST always gets the fields and files; a PUT, PATCH, DELETE or QUERY gets them
  with Symfony 7.4 and later, and before 7.4 a PUT, PATCH or DELETE gets them only from a
  URL-encoded body.
- **Limits.** The limits of the PHP that runs Pest apply, set in its `php.ini` or with `-d`, which
  `--parallel` hands to its workers only with `--passthru-php`. A body over `post_max_size` gets a
  413 from Laravel's `ValidatePostSize`, as in production. With `file_uploads` off, no file comes.
  A file over `upload_max_filesize`, or over a `MAX_FILE_SIZE` field before it, gets an error. A
  POST leaves out what comes past `max_input_vars`, `max_file_uploads` or
  `max_multipart_body_parts`, except that a URL-encoded body keeps one field past
  `max_input_vars`, as PHP does; with Symfony 7.4 and later, the other methods get nothing from a
  multipart body past a limit.
- **Files.** The app can read, move and send each file. A file that it neither moves nor sends is
  deleted after `terminate()`, as in the original; one that the response sends is deleted after
  the send.
- **The original.** 4.3.1 and 5.0.x pass the fields of a URL-encoded form, and neither the fields
  nor the files of a multipart one. 5.1.0 and later read both. Each reads the body for every method
  except GET and applies no limit except `max_input_vars`, which `parse_str()` applies to the
  fields. 5.1.0 and later keep the whole type of a file and give an empty file for an empty file
  input, so a test with 5.3.0 can pass where production fails. 5.1.x and 5.2.0 also keep the file of
  `files[cv]` under the flat key `files[cv]` instead of nesting it, and delete, before the send, a
  file that the response sends. So a test there can pass where production fails, or fail where it
  passes. 5.3.0 nests `files[cv]` and deletes a file that the response sends after the send
  (pest-plugin-browser #318). pest-plugin-browser #286 was closed without a merge. In 5.1.x, before
  pest-plugin-browser #285 in 5.2.0, each invalid UTF-8 sequence in a file becomes `?`.

### Calls and retries

These rules cover the calls on a page, layer 1 of the [peers](#peers). As in pest-plugin-browser,
a call that fails is retried until the timeout has passed; under a timeout of 1000 ms or less, it
runs once, but the property assertions of [Livewire](#livewire) are retried there too, as in 5.3.0.
Each row has a test that carries its ID. Where a row differs from 5.3.0, the reason is that the
package solves a known problem of the original.

| # | What the package does | Peer | Original |
|---|---|---|---|
| R1 | As in 5.3.0, these calls run once: `typeSlowly()` (5.0.0), `click()`, `press()`, `keys()` and `append()` (5.1.0), `navigate()` and `refresh()` (5.2.0), and `submit()` (5.3.0, #276). An action that failed after the page took it would run again, and a navigation would start another load. Each waits on its own, up to the timeout. 4.3.1 retries each of them. `rightClick()`, `pressAndWaitFor()`, `drag()`, `withKeyDown()` (#249), `withinFrame()` (#322), `back()` and `forward()` run once as well, as in 5.3.0. The list below the table names the calls that are retried. | pest-plugin-browser | [pest-plugin-browser 3bcf496](https://github.com/pestphp/pest-plugin-browser/commit/3bcf4964067238533a45f60db95acc170e27a936), [pest-plugin-browser #269](https://github.com/pestphp/pest-plugin-browser/pull/269), [pest-plugin-browser #280](https://github.com/pestphp/pest-plugin-browser/pull/280), [pest-plugin-browser #249](https://github.com/pestphp/pest-plugin-browser/pull/249), [pest-plugin-browser #322](https://github.com/pestphp/pest-plugin-browser/pull/322), [pest-plugin-browser #276](https://github.com/pestphp/pest-plugin-browser/pull/276), [pest-plugin-browser #227](https://github.com/pestphp/pest-plugin-browser/pull/227), [pest-plugin-browser #302](https://github.com/pestphp/pest-plugin-browser/pull/302) |
| R2 | Each attempt of a retry has the time that is left, but at least 1 s and twice the time of the slowest attempt before it, so a call that takes more than 1 s still ends. 5.3.0 gives each attempt the time that is left, at least 1 ms (#276); 5.2.0 cuts each attempt at 1 s. | pest-plugin-browser | [pest-plugin-browser #276](https://github.com/pestphp/pest-plugin-browser/pull/276) |
| R3 | An attempt that fails resets the assertion count without a deprecation, as in 5.3.0. | pest-plugin-browser | [pest-plugin-browser #253](https://github.com/pestphp/pest-plugin-browser/pull/253) |
| R4 | A call that fails counts one assertion, as a PHPUnit assertion does, so Pest does not also report the test as risky, as in 5.3.0 (#298, #341). 5.2.0 counts none for a check that fails without `expect()`, such as `assertSee()`. | pest-plugin-browser | [pest-plugin-browser #298](https://github.com/pestphp/pest-plugin-browser/pull/298), [pest-plugin-browser #341](https://github.com/pestphp/pest-plugin-browser/pull/341) |
| R5 | `assertNoJavaScriptErrors()` fails on an uncaught error and on an unhandled rejection, and names each. As in 5.3.0, the page reports each error, rejection and `console.log()` to PHP through a binding (#317): an error before a navigation or a reload counts, and page code cannot empty the list; Pest #1899 reports that 5.0.1 does not fail even on an uncaught error it records. | pest-plugin-browser | [Pest #1899](https://github.com/pestphp/pest/issues/1899), [pest-plugin-browser #255](https://github.com/pestphp/pest-plugin-browser/pull/255), [pest-plugin-browser #317](https://github.com/pestphp/pest-plugin-browser/pull/317) |

On the calls that are retried:

- `fill()`, `type()`, `clear()`, `select()`, `check()`, `uncheck()`, `radio()`, `attach()` and
  `hover()` are retried, as in 4.3.1 and 5.3.0, also after the action fails, such as `check()` of
  an element that is not a checkbox. pest-plugin-browser #302 and #227 propose taking `fill()`
  and `type()` out of the retries.
- In this package, an attempt that timed out is not retried. Instead, each check in the wait of
  `fill()`, `type()`, `clear()`, `select()`, `check()`, `uncheck()`, `attach()` and `hover()`
  guesses the `id`, the `name` or the text again, as each attempt of the original does. The same
  holds for `value()`, `text()`, `attribute()` and the assertions that wait on the value, the
  state, the text, the HTML or an attribute of an element. Each attempt of `fill()` replaces the
  text.

### Parallel workers

These rules cover a run with `--parallel` and two runs in one checkout, layers 1 to 3 of the
[peers](#peers). Each row has a test that carries its ID. Where a row differs from 5.3.0, the reason
is that the package solves a known problem of the original.

| # | What the package does | Peer | Original |
|---|---|---|---|
| W1 | `--dark`, `--light` and `--browser` reach each worker of `--parallel`, as in 5.3.0 (#308). 5.2.0 gives the options only to the run, so its workers render light. | pest-plugin-browser | [pest-plugin-browser #308](https://github.com/pestphp/pest-plugin-browser/pull/308) |
| W2 | The app server of each worker listens on a port that the OS assigns at bind, like Go's `httptest.NewServer`, so workers that start at once never take the same one, as in 5.3.0 (#310). | Go | [pest-plugin-browser #226](https://github.com/pestphp/pest-plugin-browser/pull/226), [pest-plugin-browser #310](https://github.com/pestphp/pest-plugin-browser/pull/310) |
| W3 | Each run, and each worker of it, starts its own browser through a pipe and writes no state file, as each Playwright Test worker has its own browser. A run that ends closes only its own browser. 5.3.0 writes one state file in its package directory for all runs, unless `PEST_BROWSER_STATE_FILE` gives a run its own; since #334 only the run that wrote it deletes it. | Playwright | [pest-plugin-browser #245](https://github.com/pestphp/pest-plugin-browser/pull/245), [pest-plugin-browser #283](https://github.com/pestphp/pest-plugin-browser/pull/283), [pest-plugin-browser #334](https://github.com/pestphp/pest-plugin-browser/pull/334) |

### Browser process

These rules cover the browser process, layers 2 to 4 of the [peers](#peers). Each row has a test
that carries its ID. Where a row differs from its peer, the reason is that the package solves a
known problem of the original.

| # | What the package does | Peer | Original |
|---|---|---|---|
| B1 | The browser ends and its user data directory is removed in each way PHP ends: at the end of the run, by an exception, `exit()`, a fatal error, `SIGINT`, `SIGHUP`, `SIGTERM` or `SIGKILL`, also a `SIGINT` or `SIGHUP` to the whole process group, as Ctrl+C sends a `SIGINT` to it. A watchdog outside the group ends it where no shutdown function runs. | Playwright | [Playwright #26980](https://github.com/microsoft/playwright/issues/26980), [Playwright #41013](https://github.com/microsoft/playwright/issues/41013) |
| B2 | When PHP and its watchdog both end, as after `kill -9` of both or the OOM killer, their user data directory stays. Once the browser has ended too, the lock that PHP, the browser and the watchdog held in it is free, and the next browser start in the same parent directory removes it; a link, a FIFO or a directory of another user is never touched. | Playwright | [Playwright #43618](https://github.com/microsoft/playwright/issues/43618), [Playwright #36682](https://github.com/microsoft/playwright/issues/36682) |
| B3 | A child of `pcntl_fork()` that ends leaves the browser to the process that started it: only that process closes it. | pest-plugin-browser | [pest-plugin-browser #297](https://github.com/pestphp/pest-plugin-browser/pull/297) |
| B4 | A browser that does not respond to a call to the browser itself within the timeout ends at once, and the next `visit()` starts a new one. A browser that does not end within 5 s after `Browser.close` is killed. | Playwright | [Playwright #41900](https://github.com/microsoft/playwright/issues/41900), [Playwright #42068](https://github.com/microsoft/playwright/issues/42068), [Playwright #39753](https://github.com/microsoft/playwright/issues/39753) |
| B5 | While its browser runs, a test process runs no process besides the browser, the child processes of the browser and its watchdog (a `php` process); after the run, none stays. No Node server can stay after the run, as it does under pest-plugin-browser 4.3.1 and 5.2.0 on Linux where `/bin/sh` is dash; 5.3.0 starts the server with `exec` through the shell (#254), but a `SIGTERM` to the run still leaves it running (Pest #1825). The app server runs in the test process, so it cannot outlive a `SIGTERM`. The text below the table says how the installer, which runs before each browser start, ends with the run. | pest-plugin-browser | [Pest #1754](https://github.com/pestphp/pest/issues/1754), [Pest #2019](https://github.com/pestphp/pest/issues/2019), [pest-plugin-browser #169](https://github.com/pestphp/pest-plugin-browser/pull/169), [pest-plugin-browser #254](https://github.com/pestphp/pest-plugin-browser/pull/254), [pest-plugin-browser #281](https://github.com/pestphp/pest-plugin-browser/pull/281), [pest-plugin-browser #304](https://github.com/pestphp/pest-plugin-browser/pull/304), [pest-plugin-browser #211](https://github.com/pestphp/pest-plugin-browser/pull/211), [Pest #1825](https://github.com/pestphp/pest/issues/1825) |
| B6 | Browser tests run under `pest --mutate`. A mutant starts its own browser while the browser of the run before the mutants still runs, and no browser removes the user data directory of one that runs. The stream wrapper of Pest Mutate 5.0.2 makes each `flock()` a blocking shared lock, so the package opens the lock file of a user data directory without that wrapper. | pest-plugin-browser | [Pest #2072](https://github.com/pestphp/pest/issues/2072) |

Each browser start, including a restart, runs the installer in three `php` processes on
`PHP_BINARY`. They end with the install; a `curl` started in the test process itself could outlive
it. The installer's tools, such as `curl` and `unzip`, run in a process group of their own. A run
that ends during the download or the unpacking leaves none of them running, even when Ctrl+C, a
time limit or a `SIGTERM` or `SIGKILL` to the test process alone ends it. With `--parallel`, the
test process is a worker, so signal the process group, as Ctrl+C does. A watchdog sends the group
a `SIGTERM` within about 20 ms, and a `SIGKILL` when it has not ended 5 s later.

A run that ends during the download keeps the archives it has finished, and the next run downloads
the rest again. The other workers of `--parallel` wait for that download, and fail with
`Another install in …` only when it takes longer than
[`CDP_BROWSER_LOCK_TIMEOUT`](https://github.com/sorge-it/cdp-browser-installer#environment-variables).

### Browser connection

These rules cover the connection between the package and the browser, layer 2 of the
[peers](#peers). Each row has a test that carries its ID. Where a row differs from 5.3.0, the reason
is that the package speaks CDP over a pipe without Node, or solves a known problem of the original.

| # | What the package does | Peer | Original |
|---|---|---|---|
| C1 | The package speaks CDP to the browser of the version that `.chrome-version` pins, or to the system's browser that `CDP_BROWSER_CHROME` names; there is no server in between whose protocol changes between minor versions. 5.0.1 follows Playwright 1.62 for the case of Pest #1835. | Chrome | [Playwright #16129](https://github.com/microsoft/playwright/issues/16129), [Playwright #42046](https://github.com/microsoft/playwright/issues/42046), [Pest #1835](https://github.com/pestphp/pest/issues/1835), [Pest #1448](https://github.com/pestphp/pest/issues/1448) |
| C2 | A response goes to the call with its ID; a response that comes after the timeout of its call is dropped, as in 5.3.0 (#247). | Playwright | [pest-plugin-browser #247](https://github.com/pestphp/pest-plugin-browser/pull/247), [pest-plugin-browser #262](https://github.com/pestphp/pest-plugin-browser/pull/262), [pest-plugin-browser #284](https://github.com/pestphp/pest-plugin-browser/pull/284), [Pest #1910](https://github.com/pestphp/pest/issues/1910) |
| C3 | A navigation waits for the load of its own document, not for the end of one the page made before, as in 5.3.0. | Playwright | [pest-plugin-browser #266](https://github.com/pestphp/pest-plugin-browser/pull/266) |
| C4 | A wait waits for its state, such as `networkidle`, from the events of the page; `Page::waitForFunction()` and `Page::waitForURL()`, methods of the object that `page()` returns, are out of [scope](#scope). 5.3.0 makes `Page::waitForFunction()` wait (#333); its `waitForEvent()` and `waitForURL()` still return at once, as in 5.2.0. | Playwright | [pest-plugin-browser #273](https://github.com/pestphp/pest-plugin-browser/pull/273), [pest-plugin-browser #256](https://github.com/pestphp/pest-plugin-browser/pull/256), [pest-plugin-browser #333](https://github.com/pestphp/pest-plugin-browser/pull/333) |
| C5 | A call or a wait fails at once, without spinning, when the browser ends or the pipe closes. 5.3.0 fails a call when the connection to the Node server closes, and connects again for the next test (#319). | Playwright | [pest-plugin-browser #277](https://github.com/pestphp/pest-plugin-browser/pull/277), [pest-plugin-browser #282](https://github.com/pestphp/pest-plugin-browser/pull/282), [pest-plugin-browser #319](https://github.com/pestphp/pest-plugin-browser/pull/319), [Playwright #43200](https://github.com/microsoft/playwright/issues/43200) |
| C6 | A call that gets no response fails at its timeout and names the page. | Playwright | [pest-plugin-browser #301](https://github.com/pestphp/pest-plugin-browser/pull/301), [Pest #1855](https://github.com/pestphp/pest/issues/1855) |
| C7 | One browser serves the tests of a worker, with a new context for each page; the context closes after the test. The script in each page carries no axe-core; `assertNoAccessibilityIssues()` loads it, as in 5.3.0. | Playwright | [pest-plugin-browser #290](https://github.com/pestphp/pest-plugin-browser/pull/290), [Pest #1480](https://github.com/pestphp/pest/issues/1480), [Playwright #6319](https://github.com/microsoft/playwright/issues/6319) |
| C8 | The error of a browser that cannot start names its binary and its exit code. Installing on other platforms, such as Linux arm64, belongs to `sorge-it/cdp-browser-installer`; on Alpine Linux, the package runs the system's Chromium ([requirements](#requirements)). | Playwright | [Pest #1563](https://github.com/pestphp/pest/issues/1563), [Playwright #9199](https://github.com/microsoft/playwright/issues/9199), [Playwright #43998](https://github.com/microsoft/playwright/issues/43998) |

### Selectors, actions and screenshots

A selector is read as in 4.3.1 and 5.3.0: as a Playwright selector when it looks like CSS or names
an engine, such as `#save`, `role=button[name="Save"]` or `xpath=//li`, `@name` as `data-testid` or
`data-test`, then an `id` or a `name`, and otherwise the whole text of an element. The methods that
[calls and retries](#calls-and-retries) lists guess again at each check of their wait; a method that
runs once, such as `click()`, guesses once. With a value, `check()`, `uncheck()` and `radio()` take
only an element of the selector whose `value` is that value, and the call is retried until one
matches, as in the original.

Only a Playwright selector is strict: two matches fail it. These methods take several matches:

- `assertPresent()`, `assertNotPresent()`, `assertCount()` and `assertDontSeeLink()` count every
  match.
- `assertSeeIn()` and `assertDontSeeIn()` look inside every match.
- `assertFocused()` and `assertNotFocused()` look at every match, as `evaluateAll()` of the
  original does.
- `assertRadioNotSelected()` without a value reads each radio of the group.

`assertSeeIn()` passes when one element with the text is visible, as in 5.3.0; 4.3.1 fails when two
elements that are not nested in each other both have it. The text matches as in Playwright: as a
case-insensitive substring, with whitespace normalized, for `assertSee()`, `assertSeeIn()` and
`assertDontSeeIn()`, and as the whole text for a selector, such as that of `click()`. Text and a CSS
selector also match in open shadow roots, such as those of Web Components (shadow DOM), as in
[Playwright 1.65.1](https://github.com/microsoft/playwright/blob/v1.65.1/docs/src/locators.md#locate-in-shadow-dom).
A combinator goes from a host into its shadow root, also inside `:has()`, `:is()`, `:where()` and
`:not()`. So `x-card > .title` finds a `.title` that is a direct child of the shadow root of
`x-card`, and `x-card:has(> .title)` finds that `x-card`. `assertSeeIn()` finds the text in the
element of the selector, in an element inside it, or in the shadow root of the element. A Playwright
selector works as in
[Playwright 1.65.1](https://github.com/microsoft/playwright/blob/v1.65.1/docs/src/other-locators.md).
Each engine that the Node server of Playwright 1.65.1 knows works here, except `aria-template=`,
which is out of [scope](#scope), and `_react=` and `_vue=`, which fail as in Playwright 1.65.1,
whose injected script has no engine for them. CSS takes Playwright's pseudo-classes, such as
`:has-text()`, `:text-is()`, `:visible`, `:nth-match()` and `:light()`, and the layout of
`:left-of()`, `:right-of()`, `:above()`, `:below()` and `:near()`. `xpath=` also works as `//…`,
`(//…` and `..`, and `text=` as a quoted string and as `text=/regex/i`. `id=`, `data-testid=`,
`data-test-id=` and `data-test=` each also take `:light`. `role=` takes the accessible name, the
description and the states. The engines that `Support\Selector` writes work too, such as
`internal:role=`, `internal:label=`, `internal:attr=` and `internal:testid=`. `>>` chains them.
`nth=N` takes the match at that index at any place of the chain, counted from 0, or from the end
when it is negative. At the end of the chain it gives one element or none, so no strict check fails.
`visible=`, `*`, `internal:has=`, `internal:has-not=`, `internal:has-text=`,
`internal:has-not-text=`, `internal:and=`, `internal:or=` and `internal:chain=` combine selectors as
in Playwright. `aria-ref=` finds nothing, as in Playwright without an ARIA snapshot. A selector that
Playwright does not parse fails with Playwright's message, such as `Unknown engine "left-of"` for
`span >> left-of="#save"`, because the Node server of Playwright 1.65.1 knows the layout only as
pseudo-classes. A method that runs once, such as `click()`, fails at once; any other method of the
page repeats the call until the timeout, as the original does. CSS that Playwright's CSS parser does
not take, such as a combinator at the end or a pseudo-element, fails with a `SyntaxError` in the
browser's wording, such as `'a >' is not a valid selector.`; other CSS that the browser does not
parse fails with the browser's own `SyntaxError`. A method of the page reads `//…` as an `id`, a
`name` or the text of an element; a quoted string fails at the guess of an `id`, `[id=""…""]`, which
is not valid CSS, as in the original. `Support\Selector` has each public method of the releases in
the API locks and gives the same strings.

`internal:control=enter-frame` goes on in the frame of the `iframe` before it, such as
`#editor >> internal:control=enter-frame >> p`, and `internal:control=any-frame` at the start of a
selector searches the frame and each frame inside it, as in
[Playwright 1.65.1](https://github.com/microsoft/playwright/blob/v1.65.1/packages/playwright-core/src/server/frameSelectors.ts).
The part before `enter-frame` must match only an `iframe` or a `frame`, and the first of them with a
frame goes on. An element in a frame whose `iframe` is not visible is not visible, and a click, a
fill and a select wait for it with `the element is inside a hidden frame`. A wrong use fails at
once with Playwright's message, such as `Selector "#plain" resolved to <div id="plain">,
<iframe> was expected` or `frameLocator() matched elements in multiple frames`.

`withinFrame()` runs the callback with the page of a frame, as in 5.3.0. It takes the frame of the
element of the selector, or of the visible `iframe` inside that element, such as
`withinFrame('#editor', fn ($frame) => $frame->type('#title', 'Hi'))`. It does not wait for
`networkidle`: 5.3.0 asks for that wait but never runs it. The selector is a Playwright selector
as given, and the messages name it. In the callback, the calls that Playwright has on a frame go to
the frame: the locators, `script()`, `content()`, `url()`, `navigate()`, `waitForEvent()` and
`wait()`. The JavaScript errors and the console logs are those of the frame, as 5.3.0 keeps them by
frame; those of the tab are those of its main frame. The keyboard, the mouse, `screenshot()`,
`resize()`, `refresh()`, `back()` and `forward()` belong to the tab. A click and a drag reach an
element at its point on the page; the keys go to the focused element of the frame. Each `iframe` on
the way scrolls the point into view and must get it, or the call waits and names what gets it
instead, as `_checkFrameIsHitTarget()` of Playwright does. As there, an `iframe` with a transform
skips that check, and the point goes through its box on the page. A cross-site frame that
Chrome runs in a process of its own works the same, also offline; `chrome-headless-shell` runs it
in the process of the page. Under site isolation, as in Chrome by default or with
`--site-per-process`, the device scale factor goes to the page only, as in Playwright, and some
builds of Chrome then lay out such a frame at a smaller size under the factor 2 of the default
device. Pass `['deviceScaleFactor' => 1]` to `visit()` for the layout of the frame at its size.

`click()` checks what Playwright checks and names what it waited for at the timeout, such as `<span
id="cover"> receives the click instead`. As in Playwright, the first event of the click decides:
when it reaches another element, because the page moved after the check, the click is stopped and
tried again. Later events pass, such as the click a label hands to its input, as do events of the
page itself. `hover()` makes the same checks, except that the element need not be enabled, and names
what receives the hover instead. `fill()` and `type()` fill the field, or the field of its label,
once the element is visible and the field enabled and not read-only. An element with
`contenteditable` is read-only by `aria-readonly` only with a role that allows it, explicit or
implicit, such as the `columnheader` role of a `th`, as in Playwright. An input of the type `date`,
`time`, `datetime-local`, `month`, `week`, `color` or `range` gets the value at once; any other
field gets it as inserted text, without key events, and an empty value as a press of `Delete`.
`clear()` is such a fill with an empty value, and `append()` a fill with the value of the field and
the text after it.

`click()` and `press()` take Playwright's click options that 5.3.0 passes on. `button` is `left`,
`right` or `middle`. `clickCount` sets the number of clicks, and `delay` the milliseconds between
`mousedown` and `mouseup`. `modifiers` are held down for the click: `Alt`, `Control`,
`ControlOrMeta`, `Meta` and `Shift`. `position` counts from the top left corner of the padding box,
and `steps` sets the steps of the move to the point. `force` skips the checks, and `trial` makes
the checks without the click. `scroll` is `auto` or `none`, and `timeout` takes whole milliseconds,
as 5.3.0 reads it. As in Playwright, a click then waits within its timeout until a navigation of the
page that it started has committed, so a form post has reached the app when it returns;
`noWaitAfter: true` skips this wait. `selector` and `strict` replace those of the call, as 5.3.0
lays its options over the parameters of its locator. A wrong value fails before any event with the
message that Playwright's
[validator](https://github.com/microsoft/playwright/blob/v1.65.1/packages/protocol/src/validator.ts)
gives, such as `button: expected one of (left|right|middle)`; an option that Playwright does not
know is left out, as in Playwright. A value of `NAN` or `INF` fails with its own message
([differences on purpose](#differences-on-purpose)). `rightClick()` is a click with the right
button, so the page gets `contextmenu`. `pressAndWaitFor()` clicks the button, then waits the given
number of seconds while the app answers the page.

`drag()` drags the element of the first selector onto the element of the second, as `dragTo()` of
Playwright does: it moves the mouse to the center of the source, presses the left button, moves to
the center of the target and releases the button. An HTML drag, of an element with `draggable`,
gets `dragstart`, `dragenter`, `dragover`, `drop` and `dragend` from Chrome; any other element gets
mouse events. Both elements get the checks of `hover()`, and one timeout covers both; the
message names the source as `The drag of` and the target as `The drop onto`. `Escape` during an HTML
drag cancels it, as in Playwright.

`waitForKey()` prints `Press any key to continue...` and waits for a line on STDIN, such as a key
and Enter on a terminal, while the app answers the page. `wait()` without seconds does the same, as
in the original. At the end of STDIN, for example from `/dev/null`, the wait ends at once.

`select()` makes the checks of `fill()` except the one for read-only, and then needs a select, as in
Playwright. Each value picks the option of that value or label; a select with `multiple` takes
one option for each value, any other select the first option that a value picks. It waits for an
option that is missing or disabled, then fires `input` and `change`. `check()` and `uncheck()`
read the state of a checkbox, a radio, or an element with `aria-checked` and a role that allows
it, such as `switch`. When the state differs, they click with the checks of
`click()`, and fail when the click did not change it; `uncheck()` of a checked radio fails, as in
Playwright. `radio()` clicks the radio, as in the original. `attach()` reads the file of the path
in PHP, as the original does, and gives it to the file input, including a hidden one, with its name
and its MIME type; then the input fires `input` and `change`, as in Playwright. A path that is not a
readable file, such as a directory, fails before the page is asked
([differences on purpose](#differences-on-purpose)). `submit()` clicks the element that
matches `[type="submit"]`, so the app receives the name and the value of the button; two matches
fail, because the selector is CSS.

`value()`, `text()` and `attribute()` read the element as `inputValue()`, `textContent()` and
`getAttribute()` of Playwright: the value of the field or of the field of its label, the text of
each node in the element, hidden or not, with its whitespace as it stands, and the attribute, or
null without it. Each waits until an element matches, as do the assertions of a value or a state
except `assertFocused()`, `assertNotFocused()` and `assertRadioNotSelected()` without a value.
`value()` of an element that is neither an input, a textarea nor a select fails, as in Playwright.
`assertValue()` and `assertValueIsNot()` compare the value of `value()`, and `assertSelected()` and
`assertNotSelected()` the value of the select. `assertChecked()`, `assertNotChecked()`,
`assertRadioSelected()` and `assertRadioNotSelected()` read the state that `check()` reads, and
`assertIndeterminate()` also the property `indeterminate` of the input. `assertEnabled()`,
`assertDisabled()`, `assertButtonEnabled()` and `assertButtonDisabled()` read the element, or the
field of its label, as Playwright does: a form control is disabled by its attribute, by a disabled
`optgroup`, or by a disabled `fieldset` outside its legend. An element whose role, explicit or
implicit, takes `aria-disabled` is disabled by the nearest `aria-disabled` of `true` or `false`, on
it or on an ancestor, also across a shadow root; an element without such a role, such as a `span`,
is not. `assertFocused()` and `assertNotFocused()` read at once whether an element has the focus of
its document or of its shadow root. A selector without a match has no element with the focus:
`assertFocused()` fails and `assertNotFocused()` passes.

`assertDontSeeIn()` counts the elements with the text in each element of the selector, as the
original does: hidden text is found. `assertSeeAnythingIn()` and `assertSeeNothingIn()` read the
text as `text()` does, so hidden text and whitespace count as text. `assertSeeLink()` asserts that
the element of the selector, or with the whole text, is visible, and `assertDontSeeLink()` that no
such element is in the document, visible or not; as in the original, any element counts, not only a
link. `assertCount()` and `assertNotPresent()` count the elements in the document, visible or not.
`assertSourceHas()` and `assertSourceMissing()` read the HTML that `content()` gives: the document
as it is now, with its doctype, as the browser writes it, such as `<p hidden="">`.
`assertSourceInHas()` and `assertSourceInMissing()` read the HTML inside the element, without the
element itself; their message names the page source, as in the original. `assertAttributeContains()`
and `assertAttributeDoesntContain()` look for the value in the attribute, case-sensitively. Without
the attribute, `assertAttributeContains()` fails, and `assertAttributeDoesntContain()` passes and
counts no assertion, as in the original. `assertAriaAttribute()` and `assertDataAttribute()` are
`assertAttribute()` with `aria-` or `data-` before the name. `assertSeeAnythingIn()`,
`assertSeeNothingIn()`, `assertSourceInHas()`, `assertSourceInMissing()`,
`assertAttributeContains()`, `assertAttributeDoesntContain()`, `assertAriaAttribute()` and
`assertDataAttribute()` wait until an element matches; the other assertions of this paragraph read
at once.

`assertScript()` runs the expression as `script()` does and compares its value with `toBe()`, so
the types must match: `42` is not `'42'`. As in the original, an expression that contains none of
`===`, `!==`, `==`, `!=`, `>`, `<`, `>=`, `<=`, `&&` and `||`, and that starts neither with
`return ` nor with `function`, becomes the body of a function, and the message names that
function. An expression that starts with `return ` fails with the browser's syntax error, as in
the original.

`typeSlowly()` focuses the element and presses the key of each character, with the delay between its
`keydown` and `keyup`, as `type()` of Playwright does with `delay`: an input that does not have the
focus gets the caret at its start, so the text goes before the text it holds. A character without a
key of the US layout, such as `é`, is inserted as text after the delay. One timeout covers the focus
and every key, and, as in the original, it grows by the delay of each character.

`keys()` focuses the element and presses one key for each item of the array, such as
`keys('#name', ['Tab', 'Enter'])`. It knows each key of Playwright's US layout, by its
character, such as `a`, `A`, `@` or `.`, by its name, such as `Enter`, `F1` or `ArrowLeft`, or by
its code, such as `KeyA` or `ControlRight`. Each key before a `+` is held down around the last one,
such as `Shift+Tab` or `ControlOrMeta+A`, and a modifier alone, such as `Shift`, is pressed and let
go. As in Playwright, `ControlOrMeta` is `Meta` on macOS and `Control` elsewhere, and on macOS a
shortcut sends its editing command, such as `selectAll` for `Meta+A`. A held `Shift` turns the code
of a key into its shifted key, so `KeyA` gives `A`, while a key named by its character stays as
named. Each key waits, as `click()` does, for the commit of a navigation that it started, such as
a form post after `Enter`. `withKeyDown()` holds the key down while the callback runs with
the page, and lets it go also when the callback fails; each call in the callback runs once, as in
5.3.0. A name that is not a key fails and names it.

`assertUrlIs()` compares the scheme, the host, the port and the path of the URL, as in the
original: the query string and the fragment do not count, and a trailing `/` of the URL is ignored,
but not one of the value. A value that starts with `/` asserts the path alone. In
`assertUrlIs()`, `assertPathIs()`, `assertSchemeIs()`, `assertHostIs()`, `assertPortIs()` and
`assertFragmentIs()`, `*` stands for any text, such as `assertUrlIs('*/users/*')`. As in the
original, the message of `assertSchemeIs()`, `assertHostIs()` and `assertPortIs()` names the
pattern, such as `127\.0\.0\.1`, and a URL without a port has the port `80`, also with `https`.
`assertQueryStringHas()` and `assertQueryStringMissing()` read the query string with PHP's
`parse_str()`: a `.` or a space in a name becomes `_`, and `tags[]=a` is an array, which no value
matches. `assertPathBeginsWith()`, `assertPathEndsWith()` and `assertFragmentBeginsWith()` refuse an
empty value, as the original does: with an `AssertionError` when PHP runs `assert()`, otherwise with
the `EmptyStringException` of PHPUnit. `assertRoute()` asserts the path of Laravel's `route()`,
without the scheme and the host. `assertTitle()` and `assertTitleContains()` read `document.title`
and compare case-sensitively. Each of these assertions is repeated until it holds or the timeout has
passed, as in the original, so it waits for a page that changes its URL or its title later. An error
that is not a failed expectation, such as a route that Laravel does not
know, ends the call at once.

`back()` and `forward()` go to the entry before or after the current one in the history of the page,
as Playwright does. To another document, they wait for its `load` event within the timeout, and the
message names the wait and the URL, such as ``The event `load` after back() did not happen within
5000 ms on http://127.0.0.1:8000/users``. A step within the document, to another fragment or to an
entry of `pushState()`, waits only while the document has no `load` yet. The type of the step that
Chrome reports for the page tells the two apart, so an earlier `replaceState()` of the page does not
end the wait, and neither does the document of an `iframe` that comes before the `load` of the page.
A step of a frame inside the page alone, such as an `iframe` that went to another URL, ends when
that frame has navigated, without a wait for its `load`. After a step that fails, the messages name
the URL that the page last reported. At the start or the end of the history, `back()` and
`forward()` stay on the page. The first entry is the `about:blank` that the page opens with, so
`back()` on the page of `visit()` goes there, as in the original. Each step loads the page again
instead of from memory, because `Minimal` sets `--disable-back-forward-cache`; a response with
`Cache-Control: no-store` comes from the app each time. `chrome-headless-shell` never restores a
page from memory. Chrome does restore it without that flag. Then the step ends once the page is
back, because the page already had its `load` event.

`assertNoConsoleLogs()` asserts that no document of the tab has called `console.log()` since
`visit()`, including a document before a navigation or a reload. The message names each log, with
its arguments joined by a space. `assertNoJavaScriptErrors()` does the same for each error and each
unhandled rejection that reached `window`. `assertNoSmoke()` asserts no console logs first, then no
JavaScript errors, and fails with the message of the first one that fails. A log or an error of an
`iframe` counts only in the callback of `withinFrame()`, as in 5.3.0. `assertNoBrokenImages()` waits
for `load`, then asserts that no image of the document is broken. As in 5.3.0, an image is broken
when the browser is done with it and it has no width, such as an image without a file, a response
that is not an image, or an `img` without `src`; an image that is still loading does not count. The
message names the `src` of each, as the browser resolves it. `assertNoMissingImages()` is
`assertNoBrokenImages()`, as in the original. Each of these assertions is repeated until it holds
or the timeout has passed, as in the original, so an image that a script replaces later passes.

`assertNoAccessibilityIssues()` waits for `networkidle` and for a `document.readyState` of
`complete`. Then it loads axe-core 4.10.3, the version of 5.3.0, into the document and into each
frame inside it, including a cross-origin frame. A page without the assertion never gets
axe-core. A frame with its own `window.axe` keeps it, and that axe runs, as in 5.3.0. Each frame
waits for its document, as in 5.3.0; only a nested frame that the page removes in the meantime is
skipped, as axe-core skips it. `axe.run()` gets the timeout that `pest()->browser()->timeout()`
sets, but at least 5000 ms. The level counts the violations up to
an impact: 0 `critical`, 1 `serious`, the default, 2 `moderate` and 3 `minor`. Another level throws
an `InvalidArgumentException` after the waits, as in 5.3.0. A violation without an impact counts at
each level. The message is the report of 5.3.0: the number of violations, then the impact, the help
and its link of each, and for each element its selector, its HTML, the messages of its checks and
the related elements. The assertion runs once and is not retried, as in 5.3.0.

`screenshot()` takes one pixel for each CSS pixel, as Playwright does with `scale: 'css'`. Before
the capture it ends each finite animation and starts each infinite one again; after it, the infinite
ones run on. A failed assertion saves a screenshot of the whole page under the name of the test, as
in 4.3.1 and 5.3.0, and the message names it.

`screenshotElement()` takes the element of the selector as Playwright does with its defaults, which
5.3.0 sends: once the element is visible and stable, scrolled into view, without a caret, with the
animations running, and in device pixels, so 2 per CSS pixel on the desktop. An element larger
than the viewport is taken whole. The file goes under the given name, or under the name of the test,
as with `screenshot()`. A selector without a match fails at once, as in 5.3.0; the message names the
selector. Two matches fail as a strict locator does. An element with `display: contents` fails with
`Node is either not visible or not an HTMLElement`, as in Playwright. The protocol scrolls the
element into view in each box and each frame around it, at once, also on a page with
`scroll-behavior: smooth`.

`assertScreenshotMatches()` prepares the page as 5.3.0 does: it adds the style of 5.3.0, word for
word, which turns off transitions and animations and sets Arial; the style stays in the page. Then
it waits for `networkidle`, which 5.3.0 asks for but never runs, for a `document.readyState` of
`complete` and for 100 ms, and takes the whole page or the viewport as `screenshot()` does. The
screenshot goes to Pest's `toMatchSnapshot()` as a PNG in base64, as in 5.3.0, so a snapshot of
5.3.0 holds here, and one of this package holds in 5.3.0. Pest stores the first screenshot, and
`--update-snapshots` and a missing snapshot in CI behave as in Pest. When the bytes differ, the
Playwright 1.65.1 comparison follows. It takes screenshots after 0, 100, 250 and 500 ms, then every
1000 ms. The first goes against the snapshot, and each later one against the one before it, until
two in a row are equal. Then that screenshot goes against the snapshot. pixelmatch compares them
with the values of 5.3.0 that Playwright keeps: a threshold of 0.3 and at most 300 different pixels,
or 1% of the snapshot if that is fewer. The message is Playwright's, such as
`1234 pixels (ratio 0.02 of all image pixels) are different.`, and the failure saves a screenshot of
the page. A screenshot of another size always fails and names both sizes. A snapshot that is not a
PNG fails with `Could not decode expected image as PNG.`. A page that still changes after 30 s fails
with `Failed to take two consecutive stable screenshots.`. The comparison runs in PHP with
`ext-zlib`: it reads each kind of PNG as pngjs 7.0.0 does, with its messages. The same bytes need no
decode. A comparison that would not fit into the `memory_limit` fails before the decode and names
the limit; it takes about 40 bytes for each pixel of a screenshot of Chrome. The assertion runs once
and is not retried, as in 5.3.0.

A comparison that fails with a diff writes a diff view, as 5.3.0 is meant to, at
`tests/Browser/Screenshots/ImageDiffView/<snapshot>.html`, named after the snapshot, and the
message names the file:
`The diff has been saved to [Tests/Browser/Screenshots/ImageDiffView/….html].` A view that cannot
be written leaves the failure of the comparison, with the reason. The page has two tabs: `Diff`
shows the diff of pixelmatch, with each different pixel in red, and `Slider` lays the new
screenshot over the snapshot, with a slider between them. Each screenshot is inside the page, so it
opens without the snapshots. With `--diff`, `pest()->browser()->diff()` or
`assertScreenshotMatches(openDiff: true)`, the package opens the view with `open` on macOS or
`xdg-open` elsewhere, with the path as its one argument and without a shell, and the output of the
program goes nowhere; `openDiff: false` keeps it closed.
A missing program fails nothing. `--diff` or `diff()` with `--parallel` fails at the start with the
`OptionNotSupportedInParallelException` of 5.3.0.

## Security

The package runs the tests of your project. It trusts the code of the tests, your app and the pages
the tests visit. Report a vulnerability as
[SECURITY.md](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/.github/SECURITY.md)
says.

- **On Linux, the renderer runs without Chrome's sandbox.** The `Minimal` profile starts the
  browser with `--no-sandbox` there, because most containers give Chrome no user namespace for the
  sandbox. A page that exploits a renderer bug then runs with the privileges of the test process.
  Where the sandbox works, turn it on as [configuration](#configuration) shows. On macOS, the
  sandbox is on.
- **The app server has no authentication.** With Laravel, the package serves the app of the test on
  `127.0.0.1` while the test runs, as 5.3.0 does with its amphp server. Any process on the host can
  send it requests. Each request sees the app as the test sets it: its database and the user of
  `actingAs()`, without a cookie.
- **Other pages can read the app.** The package sets `cors.paths` to `['*']`, as 5.3.0 does, and
  Laravel's default allows any origin. A page of any site in a browser on the host can send requests
  to the server and read the responses. DNS rebinding does not reach it: the server answers a
  request with a 421 and without the app when its `Host` header is neither its own address, such as
  `127.0.0.1:49152`, nor a host that the running test names with `withHost()` or the option `host`,
  with the port of the server. The original accepts any `Host` header.
- **No DevTools port.** The browser speaks CDP only over its pipe to the test process, so no other
  process can drive it. Its user data directory has the mode `0700`, and the package removes it when
  the browser ends. Each browser start also removes every `cdp-browser-*` directory next to
  its own whose lock is free, but only a real directory of the same user with a real lock file.
  The browser, the installer with its tools and their watchdogs inherit no open socket of the test
  process, and no open file while the process has enough free descriptors; with too few, they
  inherit open files, but no socket.
  They run as the same user, so they can open each file that the test process can open.

## Requirements

- PHP 8.4 or later, with `ext-fileinfo`, `ext-posix`, `ext-sockets`, `ext-zlib` and `proc_open()`.
- Pest 4 from 4.4, or Pest 5. The package replaces pest-plugin-browser
  `^4.0 || >=5.0 <5.4`. A project that requires pest-plugin-browser 5.4 or later gets a conflict
  from Composer.
- macOS (tested on arm64), or Linux with glibc on x64 or arm64. Composer refuses the package on
  Windows, because PHP has no `ext-posix` there.
- On musl, as on Alpine Linux, the installer refuses the pinned browser: Chrome for Testing does
  not start there. Set `CDP_BROWSER_CHROME` and `CDP_BROWSER_CHROMEDRIVER` to the system's
  `chromium` and `chromedriver`, both together. See
  [Alpine and other musl systems](https://github.com/sorge-it/cdp-browser-installer#alpine-and-other-musl-systems).
- `curl`, and `unzip` and `zipinfo` of Info-ZIP, to install the browser. macOS has them. On
  Debian 13 and Ubuntu 24.04 or later, `deps` installs them.
- No Node and no npm.
- Laravel is optional. With Laravel, the package serves the app of the test to the browser. Without
  it, `visit()` takes a full URL. The suite runs with the lowest and the newest Laravel versions
  that `require-dev` of [`composer.json`](composer.json) allows; others are not tested.
- Start a container with an init process, such as `docker run --init` or `init: true` in
  Docker Compose. Chrome ends its helper processes, but the system reparents them to process 1. A
  process 1 that is not an init process, such as `tail -f /dev/null`, never reaps them,
  so each browser start leaves zombie processes. PHP cannot reap them, because they are not
  children of PHP.

## Support

Found a bug? Open a pull request with a failing test; a fix is welcome but not required. Issues are
turned off for this repository;
[CONTRIBUTING.md](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/.github/CONTRIBUTING.md)
says how to set up the checks and what a pull request needs. Report a vulnerability privately, as
[SECURITY.md](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/.github/SECURITY.md)
says.

## License

MIT, see [`LICENSE`](LICENSE), except for the parts that come from pest-plugin-browser (MIT), from
Playwright (Apache-2.0), from its copy of pixelmatch (ISC), from pngjs 7.0.0 (MIT) and from
axe-core 4.10.3 (MPL-2.0, with parts under MIT and ISC).
[`THIRD-PARTY-NOTICES.md`](THIRD-PARTY-NOTICES.md) lists each of these files with its origin and
copyright; [`LICENSES/`](LICENSES) holds the texts of the licenses, and [`NOTICE`](NOTICE)
Playwright's notice. Each file with code from Playwright, pixelmatch or pngjs starts with SPDX
tags.
`resources/js/axe.min.js` is the file of axe-core, unchanged, with its notice; its source code is
[dequelabs/axe-core](https://github.com/dequelabs/axe-core/tree/v4.10.3) at tag `v4.10.3`. For the
package as a whole, `composer.json` declares `(MIT AND Apache-2.0 AND MPL-2.0 AND ISC)`.

### Trademarks

Chrome™ and Chromium™ are trademarks of Google LLC. This project names them only to identify
these browsers. This project is not affiliated with, endorsed by or sponsored by Google,
Microsoft (which makes Playwright) or the Pest project.

## About the author

**Stefan Sorge** is a PHP expert, builder and agentic engineer. He has written PHP for more than 25
years and has built software for over 40 startups. His tools are made for Agentic DX: a developer
and a coding agent read the same output and act on it the same way.

PHP packages:

- [http-server](https://github.com/sorge-it/http-server): an in-process HTTP/1.1 server for Pest
  and PHPUnit browser tests; the page sees the test's `RefreshDatabase` transaction, `actingAs()`
  user and fakes
- [cdp-browser-installer](https://github.com/sorge-it/cdp-browser-installer): an installer for
  chrome-headless-shell and ChromeDriver of the same version from Chrome for Testing, pinned and
  SHA-256-checked
- [safe-unzip](https://github.com/sorge-it/safe-unzip): a ZIP extractor that checks each archive
  against a strict allow list and refuses Zip Slip, overlapping zip bombs and symbolic links
- [phpunit-pest-html-assertions](https://github.com/sorge-it/phpunit-pest-html-assertions): HTML
  assertions for PHPUnit and Pest that check rendered HTML with CSS selectors, never as a string

[GitHub](https://github.com/sorge-it) · [LinkedIn](https://www.linkedin.com/in/stefansorge/)
