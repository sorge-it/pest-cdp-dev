# Pest browser tests without Node or Playwright

[![Tests](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/tests.yml/badge.svg?branch=main)](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/tests.yml?query=branch%3Amain)
[![pest-plugin-browser API](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/pest-plugin-browser.yml/badge.svg?branch=main)](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/pest-plugin-browser.yml?query=branch%3Amain)
[![Latest Version](https://img.shields.io/packagist/v/sorge-it/pest-plugin-browser-cdp)](https://packagist.org/packages/sorge-it/pest-plugin-browser-cdp)
[![PHP Version](https://img.shields.io/packagist/dependency-v/sorge-it/pest-plugin-browser-cdp/php)](composer.json)
[![License](https://img.shields.io/packagist/l/sorge-it/pest-plugin-browser-cdp)](LICENSE)

**Pest browser tests without Node or Playwright: 35% less wall time and 48% less CPU time than
pest-plugin-browser with Playwright, for the same 100 demo tests in 4 processes.**
`sorge-it/pest-plugin-browser-cdp` replaces
[pest-plugin-browser](https://github.com/pestphp/pest-plugin-browser) 4.x and 5.x up to 5.3.x, on
PHP 8.4 or later, and drives Chrome or Chromium from PHP over the Chrome DevTools Protocol (CDP), by
default the headless Chrome `chrome-headless-shell`.

It is for projects that run end-to-end (E2E) browser tests in Chrome or Chromium, on Pest 4 (4.4 or
later) or Pest 5, on macOS or Linux, and whose CI or Docker image has Node only for Playwright. It
does not run on Windows and does not drive Firefox or Safari; see
[when to use it and when not to](#when-to-use-it-and-when-not-to). After the switch, the test image
needs no Node, no npm package `playwright` and no `npx playwright install`. Your asset build, for
example with Vite, may still need Node; run it in a separate stage or job.

![The same 100 Pest browser tests in 4 processes with pest-plugin-browser 5.3.0 and Playwright, then with pest-plugin-browser-cdp: 5.6 s of wall time instead of 8.6 s, 11.2 s of CPU time instead of 21.6 s, 600 MB of memory instead of 782 MB, and nothing left after the run with either stack; the GIF plays at twice the speed](https://raw.githubusercontent.com/sorge-it/pest-plugin-browser-cdp/main/demo/output/demo.gif)

The demo runs the same 100 tests against a small shop in 4 processes with each stack; the GIF plays
at twice the speed. In the medians of 5 runs in Docker with 4 CPUs, pest-plugin-browser 5.3.0 needs
8.6 s of wall time and 21.6 s of CPU time, this package 5.6 s and 11.2 s
([measurements](#measurements)). The
[`speed` workflow](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/speed.yml?query=branch%3Amain)
measures both stacks again on a GitHub runner and fails unless this package needs both less wall
time and less CPU time.

**Built for AI coding agents and CI.** A wait that times out, and a path in a test that no app
serves, each fail with a message that names the cause ([error messages](#error-messages)).
No process is left running after the run ([B1 and B5](#browser-process)), and the next browser
start removes a user data directory that a killed run left behind ([B2](#browser-process)).

- **Testing a Laravel app?** Replace pest-plugin-browser with this package. `visit('/')` opens one
  of your app's routes, and the page sees the test's `RefreshDatabase` transaction, its
  `actingAs()` user and its fakes; see [a test with Laravel](#a-test-with-laravel).
- **Testing another app with Pest?** `visit()` takes the full URL of your running app; see
  [a test without Laravel](#a-test-without-laravel). Or give the package a custom HTTP server of
  your own with `pest()->browser()->httpServer()`, as in pest-plugin-browser 5.3.0: `visit()` opens
  its paths, and a server in the test process sees what the test sets up, such as an in-memory
  database or a fake; see [app server](#app-server).
- **Want to record a test?** The recorder writes what you do in the browser as a Pest test; see
  [record a test](#record-a-test).
- **Using Laravel Dusk?** This package does not run Dusk tests: it has pest-plugin-browser's API,
  not Dusk's; see [comparison](#comparison-with-pest-plugin-browser-and-laravel-dusk).

The API of the tests, its names and its behavior come from pest-plugin-browser by the Pest team; the
recorder and the methods of `Playwright\Client` come from Playwright. The package reuses code of both
and of other projects, each under its own license; see [license](#license).
[`chrome-php/chrome`](https://github.com/chrome-php/chrome) is the CDP client.

## Contents

1. [Why this exists](#why-this-exists)
2. [Installation](#installation)
3. [Quick start](#quick-start)
4. [Examples](#examples): [with Laravel](#a-test-with-laravel),
   [without Laravel](#a-test-without-laravel), [a failed assertion](#a-failed-assertion),
   [record a test](#record-a-test)
5. [Rules for tests](#rules-for-tests), with [error messages](#error-messages)
6. [When to use it and when not to](#when-to-use-it-and-when-not-to), with [scope](#scope) and the
   [methods of `Playwright\Client`](#methods-of-playwrightclient)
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

Sections 1 to 8 are for users; the list of methods in section 6 is reference. Sections 9 to 13 are the
reference documentation. Sections 14 to 16 are about the project.

## Why this exists

I built this because my browser tests left Playwright's Node servers behind on Debian; 5.3.0 fixed
that case, but a `SIGTERM` still leaves one ([B5](#browser-process)).
— [Stefan Sorge](#about-the-author)

"The original" means pest-plugin-browser. It starts its Playwright server through a shell. That
server runs on Node, and this README calls it the Node server. PHP sends each call over a WebSocket
to Node, and Node sends it to Chrome over CDP. Each step costs memory and CPU, and each step can
fail. This package removes the middle step: PHP speaks CDP to Chrome. In the
[measurements](#measurements) with 4 processes, the Node server accounts for about a third of the
CPU time that this package saves, and Chrome for most of the rest.

pest-plugin-browser 5.3.0 has known problems, such as a wait that returns at once
([C4](#browser-connection)), a call without a response that waits forever
([C6](#browser-connection)) and no support for Alpine Linux ([C8](#browser-connection)). This
package solves these problems on Pest 4 and Pest 5. On Pest 4, pest-plugin-browser stays on 4.3.1,
which also lacks the fixes of 5.x. The rule tables of [how it works](#how-it-works) name each
problem with its report and the test that covers it.

## Installation

You need PHP 8.4 or later with `ext-fileinfo`, `ext-openssl`, `ext-posix`, `ext-sockets` and
`ext-zlib`, macOS (tested on arm64) or Linux with glibc (on musl, with the system's Chromium), and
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
     package names in use since the 64-bit `time_t` transition. On an older release or without
     apt, install `curl`, `unzip` and `zipinfo`, do steps 3 and 4, then install the libraries that
     `ldd` lists as `not found` for each path that `install` prints.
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
[rules for tests](#rules-for-tests) and the [differences on purpose](#differences-on-purpose). With
Laravel, save this test as `tests/Browser/HomePageTest.php`:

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
the test. Without Laravel, `visit()` takes a full URL, as
[a test without Laravel](#a-test-without-laravel) shows. With a server of your own, given to
[`httpServer()`](#app-server), a path goes to that server, even with Laravel. A URL without a
scheme, such as `example.com/shop`, gets `https://`.

## Examples

The suite of this package runs each test of this section except the one of
[record a test](#record-a-test), which needs a person at the browser. A test checks that this README
shows the others as they are.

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

Without Laravel, the package serves no app; for paths, give it a server of your own with
[`httpServer()`](#app-server). The page `public/products.html` shows three products,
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

### Record a test

Like `playwright codegen`, the recorder writes what you click, type and check in the page, here as a
Pest test. It needs a computer with a screen, and a Chrome with a window, set as
[configuration](#configuration) shows. Save this as `tests/Browser/RecorderTest.php`:

```php
<?php

use SorgeIt\PestPluginBrowserCdp\Playwright\Client;

it('records a test', function (): void {
    $page = visit('/');

    iterator_to_array(Client::instance()->execute($page->page()->context()->guid(), 'showRecorder', [
        'language' => 'pest',
        'mode' => 'recording',
        'outputFile' => 'tests/Browser/RecordedTest.php',
    ]));

    $page->debug();
});
```

Without Laravel, give `visit()` the full URL of your running app.

1. Run `vendor/bin/pest tests/Browser/RecorderTest.php` with `CDP_BROWSER_CHROME` and
   `CDP_BROWSER_CHROMEDRIVER` set, and use the page. For an assertion, press a button of the
   recorder's window, such as `Assert text`, and click the element; for a text, also press the green
   check mark in the page.
2. Press Enter in the terminal. The test is in `tests/Browser/RecordedTest.php`; the next run of the
   recorder overwrites that file at its start.
3. Give the test a name, and add what the recorder does not see, such as `RefreshDatabase`, factories
   and `actingAs()`.
4. Delete `RecorderTest.php`: because of `debug()`, a run on your computer runs only this test, and a
   run with `--parallel` waits without end.

The recorder does not follow a link into a new window or tab. During a recording, the package accepts
a `beforeunload` and dismisses each other dialog.
[Methods of `Playwright\Client`](#methods-of-playwrightclient) names the other limits.

## Rules for tests

| Rule | What happens otherwise |
|---|---|
| Leave out the settings of `pest()->browser()`, the options of `visit()` and the methods of `Playwright\Client::execute()` that [scope](#scope) marks `out` | The call throws a `NotImplementedException` that names the section Scope. |
| Let Pest run `tests/Browser`, as step 5 of [installation](#installation) says | `vendor/bin/pest` passes and runs no browser test. |
| With Laravel, let each browser test extend your `TestCase`, as step 5 says | The test fails before `visit('/dashboard')` or at the first call after it: the path needs the Laravel app of the test. |
| Give each method with a selector of the page that `visit()` returns, such as `click()`, the whole text of an element, `@name` for `data-testid` or `data-test`, an `id`, a `name`, or a Playwright selector that matches one element, such as CSS or `role=button[name="Save"]`. To take one of several matches, add `>> nth=N` to a Playwright selector, such as `role=button[name="Delete"] >> nth=1`. [Selectors, actions and screenshots](#selectors-actions-and-screenshots) names the methods that count or look inside every match, such as `assertPresent()`, `assertCount()` and `assertSeeIn()` | A Playwright selector that matches two elements fails, and a substring of an element's text matches nothing. |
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
| Between an action that calls `fetch()`, such as a `wire:click` of Livewire, and a check of the server, such as `assertDatabaseHas()`, wait on the page for the response, for example with `assertSee()` of text that only the response shows. This holds for a Laravel app, and for any app with `httpCredentials` or the credentials of `proxy` | The app server answers a request only while the test process waits for the browser. With credentials, Chrome holds each request of the page until the test process reads the browser again. So the check can run before the request reaches the server, and the test passes or fails by chance. A call that passes at once, such as `assertSee()` of text that was there before the action, does not wait for the request. With a timeout of 1000 ms or less, `assertSee()` reads once and does not wait. A form post needs no call: `click()` waits for its navigation, unless it has `noWaitAfter: true`. |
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
| `… did not happen within … ms on …` | The page did not reach the state, or answer its last check, in time. The text after the URL says what the last check found, such as `no element matches` or `no element has this id, name or whole text`. For a single word such as `main` that matches only as the tag of a visible element, it names `:root main`, or `:root main >> nth=0` for several. A navigation to a server of [`httpServer()`](#app-server) in the test process also times out when the server does not implement `SorgeIt\PestPluginBrowserCdp\Contracts\InProcessServer`. | Check the selector and the page. Raise the timeout with `pest()->browser()->timeout()` only for a slow page. Let a server in the test process implement `SorgeIt\PestPluginBrowserCdp\Contracts\InProcessServer`. |
| `Expected element […] to be present in the DOM` | No element matches the selector. A tag such as `main` is read as an `id`, a `name` or the text of an element. | Check the selector and the page. Write `:root main` for a tag. |
| `Expected to see text […] within element […]` | No visible element inside the element of the selector holds the text, or no element matches the selector, as in the row above. | Check the text and the selector. |
| `… matches … elements on …; a strict locator needs one` | A Playwright selector, such as CSS, matches more than one element, in a method other than those that [selectors, actions and screenshots](#selectors-actions-and-screenshots) names. | Narrow the selector, or add `>> nth=0`. |
| ``The selector `…` on … is not valid`` | Playwright does not parse the selector, or its engine refuses it, such as `Unknown engine "foo"` for `foo=bar` or `"level" attribute is only supported for roles` for `role=button[level=2]`. A method that runs once, such as `click()`, fails at once; any other method of `Webpage` repeats the call until the timeout, as the original does. | Fix the selector as the text after `is not valid:` says. |
| `… on … failed: …` | `fill()`, `type()`, `clear()` or `append()` got an element that takes no text, such as a select, a checkbox, a radio or a `div` without `contenteditable`, or a word for a number. `select()` got no select. `check()` or `uncheck()` got no checkbox or radio, a box whose click did not change its state, or, for `uncheck()`, a checked radio. `attach()` got no file input. A call that the original retries is retried until the timeout. For a frame: `Selector "…" resolved to …, <iframe> was expected`: the part before `internal:control=enter-frame` matched an element that is not an `iframe` or a `frame`. `frameLocator() matched elements in multiple frames`: a selector with `internal:control=any-frame` matched in more than one frame. | Give the selector of a field that takes the call, or a number for a field that takes one. For a select, use `select()`; for a checkbox, `check()` or `uncheck()`; for a radio, `radio()`; for a file input, `attach()`. For a frame: before `enter-frame`, give a selector of the `iframe` itself, such as `#editor` or `#box >> iframe`. Narrow an `any-frame` selector to one frame, or enter that frame with `enter-frame`. |
| `…: expected …` | An option of `visit()` or `navigate()` has a value that Playwright's validator refuses, such as `null` or a string for a number. The message names the path of the value, such as `viewport.width`, and what it expects, such as `colorScheme: expected one of (dark\|light\|no-preference\|no-override)`. | Give a value of the type that the message names, or leave the option out. |
| `… ended with exit code … before it responded on its DevTools pipe` | The browser did not start. A browser with a window adds the end of its error output after `Browser logs:`, as Playwright does. | On Linux, do step 2 of [installation](#installation). Without a window, start the browser by hand with `--headless --no-sandbox --dump-dom about:blank` to read its output; if you removed `--no-sandbox`, start it without that flag. |
| `… has no window: chrome-headless-shell runs only headless` | `headed()`, `--headed`, `--debug` or `debug()` asks for a window, and the pinned browser, `chrome-headless-shell`, has none. | Set `CDP_BROWSER_CHROME` to a Chrome with a window, such as `/usr/bin/google-chrome` or `/Applications/Google Chrome.app/Contents/MacOS/Google Chrome`, and `CDP_BROWSER_CHROMEDRIVER` to a ChromeDriver that responds to `--version`, such as the one whose path `install` prints, for that run. |
| `Looks like you launched a headed browser without having a XServer running` | A browser with a window started on Linux without an X server, such as in a container. The message is Playwright's. | Run Pest under `xvfb-run`, or without `headed()`, `--headed`, `--debug` and `debug()`. |
| `The specified browser type is not supported` | `--browser`, `Playwright::setDefaultBrowserType()` or `Playwright::browser()` got a browser other than Chrome, such as `firefox`. | Give `--browser chrome`, or leave the option out. |
| `… is not supported when running tests in parallel` | A run with `--parallel` has `--headed`, `--debug`, `--diff` or `--slow-mo` other than `--slow-mo 0`, or the same setting in `tests/Pest.php`. 5.3.0 refuses the same. | Run without `--parallel`, or without the option. |
| `Error setting storage state:` | The option `storageState` of `visit()`, or the one of `setStorageState` of `Playwright\Client::execute()`, has a cookie that Playwright refuses, such as one without `url` and without `domain` and `path`, a credential with a `signCount` below 0, or a database or a file that the browser does not take. It also comes when the browser does not set the state in time. The line after it names the cause, as Playwright does. | Fix the value that the second line names; after a timeout, raise the timeout. |
| `Attempted to fetch page information in multiple pages` | A call on the pages of `visit()` with a list of URLs gave something other than a page, such as the value of `url()` or `script()`. | Take the list apart and call it on one page: `[$home, $about] = visit(['/', '/about'])`. |
| `The path … needs the Laravel app of the test, and no app serves this test` | `navigate()`, or the first call after `visit()`, got a path, but neither a Laravel app nor a server of `httpServer()` serves the test. | With Laravel, let the test extend your `TestCase` and keep it below `tests/Browser/`; see step 5 of [installation](#installation). Without Laravel, give a full URL, or a server of your own with [`httpServer()`](#app-server). |
| `The HTTP server factory must be configured before the browser server is created` | `httpServer()` ran after the package made the server: in a browser test, or after the first test of the worker, such as in a later `beforeEach()`. 5.3.0 throws the same. | Call `pest()->browser()->httpServer()` once, in `tests/Pest.php`. |

## When to use it and when not to

Use it for browser tests that use pest-plugin-browser's API on Pest 4 (4.4 or later) or Pest 5,
where Chrome is enough and the CI or Docker image should not need Node.

Do not use it for:

- Laravel Dusk tests: the package has pest-plugin-browser's API, not Dusk's. Use Laravel Dusk.
- calling all of Playwright's API from PHP: the package has the API of pest-plugin-browser, such as
  `page()->getByRole()`, and [the methods of four classes](#methods-of-playwrightclient) of
  Playwright's protocol, but not the other classes, such as `APIRequestContext`. Use
  [`playwright-php/playwright`](https://github.com/playwright-php/playwright), which needs Node for
  its Playwright server ([README of
  1.6.0](https://github.com/playwright-php/playwright/blob/v1.6.0/README.md)).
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
- a server of your own for 5.3.0 that serves an app in the test process on amphp, as the
  [`LaravelHttpServer` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Drivers/LaravelHttpServer.php)
  does: the package runs no Revolt event loop, so the server answers no request. Port it to
  `sorge-it/http-server` for [`httpServer()`](#app-server), or use pest-plugin-browser.

### Scope

The package lets a pest-plugin-browser test run unchanged, with Chrome or Chromium and without
Node.

The reference is the original, pest-plugin-browser 5.3.0, with the peers of each layer in the
order that [peers](#peers) gives. On Pest 4, the package behaves as on Pest 5: where 4.3.1 differs
from 5.3.0, it follows 5.3.0. Pest's own messages and snapshots follow the installed Pest.
Where the scope and the reference disagree, the scope wins.

The table below decides each behavior it names. This question decides any other:

> Is it something that a test, with Chrome or Chromium, can call or see through the API of
> pest-plugin-browser: the methods of the classes that [its API](#pest-plugin-browser-api) names,
> `Support\Selector`, `Enums\City`, the command-line options of the original, and the environment
> variables `PEST_BROWSER_STATE_FILE` and `GITHUB_STEP_SUMMARY` of pest-plugin-browser, those by
> which Pest detects CI, and `PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES` of Playwright? Yes: in scope,
> and it behaves as the first peer of its layer that has a rule for the case ([peers](#peers)); the
> original is the last peer of each layer. No: out of scope, not replicated. In scope, the package
> differs from that peer only to save memory or CPU, to gain speed, to simplify the build, to run
> without Node, to solve a known problem of the original or a fault in its code or in that of
> Playwright, to name the cause of a failure, to improve security or, in layer 4, to let the page
> see the app of the test, with its reason in the README.

| Behavior | Scope |
|---|---|
| A pest-plugin-browser test runs here unchanged, for each method of the [pest-plugin-browser API](#pest-plugin-browser-api) that is not out of scope, within the limits that the [rules for tests](#rules-for-tests) and the [differences on purpose](#differences-on-purpose) name | in |
| With Laravel and without `httpServer()`, the page sees the app of the test: `actingAs()`, fakes and `RefreshDatabase`. The test process serves it, as the original does. A server of `httpServer()` takes the place of the app server, even with Laravel; without Laravel and without `httpServer()`, there is no app server. | in |
| `Configuration::httpServer()` with a server of your own, in a process of its own or in the test process on `sorge-it/http-server`, as [app server](#app-server) says | in |
| Each method of the objects that `AwaitableWebpage::page()` and `Playwright::browser()` return, and of the objects that their methods return, such as `page()->locator()`, as the API locks list them, except those in the row of `prelaunch()` below | in |
| Each problem of the original in the rule tables of [how it works](#how-it-works) or in [differences on purpose](#differences-on-purpose), solved with a test; `Limits`; the cleanup of processes and user data directories | in |
| `Playwright\Client::instance()->execute()`, which a test calls for what the API of the original does not have: each method of `Page`, `Frame`, `ElementHandle` and `BrowserContext` in the protocol of Playwright, and those of the objects that they give, as [the list](#methods-of-playwrightclient) below names them. Also `guid()` and `frameGuid()`, which give the ids for it, `Execution::instance()->waitForExpectation()`, which repeats a callable until it passes or the timeout ends, and the language `pest` of `showRecorder`, which writes the recording as a Pest test, and of `startRecording`, which gives the Pest code of each action | in |
| The `Minimal` profile by default; your own profile and your own flags, set in `tests/Pest.php` or in a test before its first `visit()` | in |
| The browser: the `chrome-headless-shell` that `.chrome-version` pins, or the Chrome or Chromium that `CDP_BROWSER_CHROME` names, with `CDP_BROWSER_CHROMEDRIVER` set. `sorge-it/cdp-browser-installer` installs the pinned one and checks either, also at the first call after `visit()`, with its own environment variables, such as `CDP_BROWSER_PATH` and `CDP_BROWSER_LOCK_TIMEOUT`. | in |
| A second profile in the package, such as one with Playwright's flags | out |
| A public method that pest-plugin-browser does not have, on a class of its API that the [pest-plugin-browser API](#pest-plugin-browser-api) lists. `__call()` of `Configuration` and `Api\Webpage` and `__callStatic()` of `Playwright` only throw a `BadMethodCallException` with `Call to undefined method`, to name the cause of a failure; `Configuration` throws a `NotImplementedException` for `inFirefox()` and `inSafari()`. The classes of the objects behind `page()` and `Playwright::browser()` have more public methods than the original: they serve the package itself. The exceptions are `guid()` and `frameGuid()`, which are in scope, as the row of `execute()` says. | out |
| A Laravel binding: a service provider, a config file or package discovery. `tests/Pest.php` sets everything. | out |
| A driver in the package for an app other than Laravel, such as Symfony; `httpServer()` takes a server of your own | out |
| A server of your own in the test process on amphp, such as one built like the `LaravelHttpServer` of 5.3.0: the package runs no Revolt event loop, so such a server answers no request | out |
| `BrowserFactory::prelaunch()` and `Artifact::contents()`: both need the id of an object in the Node server. Also `keyDown()` and `keyUp()` of an object other than a page, which fail in the original too. A call fails with PHP's `Call to undefined method`, or for `Artifact` with `Class … not found`, because the PHP class `Playwright\Artifact` does not exist here; [the list](#methods-of-playwrightclient) names the methods of the protocol's `Artifact`. | out |
| Any other class of the protocol of `Playwright\Client` than those in [the list](#methods-of-playwrightclient) below, such as `Browser`, `Tracing` and `APIRequestContext`: this package has no Node server. `execute()` with a method that the list does not name for the object throws a `NotImplementedException` that names this section. | out |
| The other methods of `Execution`, and `PlaywrightNotInstalledException`, `PlaywrightOutdatedException`, `PortNotFoundException` and `ServerNotFoundException` of the original: they serve its Node server and its pause loop, which this package does not have. A test that calls one of the methods fails with `Call to undefined method`, a test that loads one of the exceptions with `Class … not found`, and a `catch` of one catches nothing. | out |
| The option `clientCertificates` of `visit()`: Playwright sends the requests through a TLS proxy of its own in Node. A list with a certificate throws a `NotImplementedException` that names this section; an empty list sends nothing, as in Playwright. | out |
| A pin file other than `.chrome-version` in the working directory. Run `vendor/bin/cdp-browser pin` and `install` there, without `--pin-file`. | out |
| `Configuration::inFirefox()` and `Configuration::inSafari()` throw a `NotImplementedException` that names this section: the package drives Chrome and Chromium only. `--browser` takes `chrome` only, and `Playwright::setDefaultBrowserType()` and `Playwright::browser()` take `BrowserType::CHROME` only; these three throw the `BrowserNotSupportedException` of the original for `firefox` and `safari`, or for `BrowserType::FIREFOX` and `BrowserType::SAFARI`. Its message names `chrome` as the only supported type. | out |
| Windows: the package needs `ext-posix`, which PHP does not have there | out |
| PHP below 8.4 | out |

#### Methods of `Playwright\Client`

`Playwright\Client::instance()->execute()` runs each method that the protocol of Playwright has for
the four classes below, 191 in all. The parameters and the results are those of Playwright 1.65.1, as
[its protocol](https://github.com/microsoft/playwright/tree/v1.65.1/packages/protocol/spec) lists
them; `timeout`, in milliseconds, goes into the parameters too. A value of the type `binary`, such as
the `pdf` of a result, is a base64 string. Only the results of `goto`, `reload`, `goBack` and
`goForward` lack the `response`; the event `response` has it. The error messages are those of
Playwright, except where [differences on purpose](#differences-on-purpose) names a difference.

`execute()` takes the id of the object, the name of the method and an array with its parameters. The
method runs only when the test reads the generator that `execute()` returns, for example with
`iterator_to_array()`. An event has `guid`, `method` and `params`; the last message is the answer,
with `result`.

- `Page`, with `guid()` of a `Page`: `addInitScript`, `bringToFront`,
  `cancelPickLocator`, `clearConsoleMessages`, `clearPageErrors`, `close`, `consoleMessages`,
  `emulateMedia`, `expectScreenshot`, `exposeBinding`, `goBack`, `goForward`, `hideHighlight`,
  `keyboardDown`, `keyboardInsertText`, `keyboardPress`, `keyboardType`, `keyboardUp`, `mouseClick`,
  `mouseDown`, `mouseMove`, `mouseUp`, `mouseWheel`, `pageErrors`, `pdf`, `pickLocator`,
  `registerLocatorHandler`, `reload`, `requestGC`, `requests`, `resolveLocatorHandlerNoReply`,
  `runBeforeUnload`, `screencastChapter`, `screencastFrameAck`, `screencastHideActions`,
  `screencastRemoveOverlay`, `screencastSetOverlayVisible`, `screencastShowActions`,
  `screencastShowOverlay`, `screencastStart`, `screencastStop`, `screenshot`, `setDockTile`,
  `setExtraHTTPHeaders`, `setNetworkInterceptionPatterns`, `setViewportSize`,
  `setWebSocketInterceptionPatterns`, `startCSSCoverage`, `startJSCoverage`, `stopCSSCoverage`,
  `stopJSCoverage`, `touchscreenTap`, `unregisterLocatorHandler`, `updateSubscription`,
  `webStorageClear`, `webStorageGetItem`, `webStorageItems`, `webStorageRemoveItem` and
  `webStorageSetItem`.
- `Frame`, with `frameGuid()` of a `Page`, or the `guid` that `contentFrame` and
  `ownerFrame` give: `addScriptTag`, `addStyleTag`, `ariaSnapshot`, `ariaSnapshotJSON`, `blur`,
  `check`, `click`, `content`, `dblclick`, `dispatchEvent`, `dragAndDrop`, `drop`, `evalOnSelector`,
  `evalOnSelectorAll`, `evaluateExpression`, `evaluateExpressionHandle`, `expect`, `fill`, `focus`,
  `frameElement`, `getAttribute`, `goto`, `hideHighlight`, `highlight`, `hover`, `innerHTML`,
  `innerText`, `inputValue`, `isChecked`, `isDisabled`, `isEditable`, `isEnabled`, `isHidden`,
  `isVisible`, `press`, `queryCount`, `querySelector`, `querySelectorAll`, `resolveSelector`,
  `selectOption`, `setContent`, `setInputFiles`, `tap`, `textContent`, `title`, `type`, `uncheck`,
  `waitForFunction`, `waitForSelector`, `waitForTimeout`, `webmcpCallTool` and `webmcpTools`.
- `ElementHandle`, with `guid()` of an `Element`, or the `guid` of an element in a
  result: `boundingBox`, `check`, `click`, `contentFrame`, `dblclick`, `dispatchEvent`, `dispose`,
  `evalOnSelector`, `evalOnSelectorAll`, `evaluateExpression`, `evaluateExpressionHandle`, `fill`,
  `focus`, `getAttribute`, `getProperty`, `getPropertyList`, `hover`, `innerHTML`, `innerText`,
  `inputValue`, `isChecked`, `isDisabled`, `isEditable`, `isEnabled`, `isHidden`, `isVisible`,
  `jsonValue`, `ownerFrame`, `press`, `querySelector`, `querySelectorAll`, `screenshot`,
  `scrollIntoViewIfNeeded`, `selectOption`, `selectText`, `setInputFiles`, `tap`, `textContent`,
  `type`, `uncheck`, `waitForElementState` and `waitForSelector`. Any other value in the page, a
  `JSHandle`, takes only `dispose`, `evaluateExpression`, `evaluateExpressionHandle`,
  `getProperty`, `getPropertyList` and `jsonValue`.
- `BrowserContext`, with `guid()` of a `Context`: `addCookies`, `addInitScript`, `clearCookies`,
  `clearPermissions`, `clockFastForward`, `clockInstall`, `clockPauseAt`, `clockResume`,
  `clockRunFor`, `clockSetFixedTime`, `clockSetSystemTime`, `close`, `cookies`, `createTempFiles`,
  `credentialsCreate`, `credentialsDelete`, `credentialsGet`, `credentialsInstall`, `exposeBinding`,
  `exposeConsoleApi`, `grantPermissions`, `newCDPSession`, `newPage`, `pause`,
  `registerSelectorEngine`, `setExtraHTTPHeaders`, `setGeolocation`, `setHTTPCredentials`,
  `setNetworkInterceptionPatterns`, `setOffline`, `setStorageState`, `setTestIdAttributeName`,
  `setWebSocketInterceptionPatterns`, `showRecorder`, `startRecording`, `stopRecording`,
  `storageState` and `updateSubscription`.

The results and the events of these methods give more objects, each with a `guid` of its own:

- `addInitScript` and `exposeBinding` give one with `dispose`, `newCDPSession` one with `send` and
  `detach`, and `createTempFiles` streams with `write` and `close`, which sets `lastModifiedMs` in
  whole seconds.
- In an event, the test answers a `Dialog` with `accept` and `dismiss`, a `Route` with `abort`,
  `continue`, `fulfill` and `redirectNavigationRequest`, a `BindingCall` with `resolve` and
  `reject`, and a `WebSocketRoute` with `connect`, `ensureOpened`, `sendToPage`, `sendToServer`,
  `closePage` and `closeServer`.
- An `Artifact`, of a download or of `screencastStart` with `record`, has `cancel`, `delete`,
  `failure`, `pathAfterFinished`, `saveAs`, `saveAsStream` and `stream`, and its `Stream` has `read`
  and `close`.
- A `Worker` has `disconnect`, `evaluateExpression`, `evaluateExpressionHandle` and
  `updateSubscription`, and its values the methods of a `JSHandle`.
- A `Request`, a `Response` and a `WebSocket` have no methods here. The `initializer` in the
  `params` of the message `__create__` has the URL, the method, the headers and the body of a request,
  and the status, the headers and the timing of a response, but not its body; a `WebSocket` gives
  events.

Rules for these calls:

- Before the action, a test asks a `Page` or a `BrowserContext` with `updateSubscription` for each
  of the events `console`, `dialog`, `dialogClosed`, `request`, `response`, `requestFinished`,
  `requestFailed` and, on a page, `fileChooser`. For example, the parameters for a dialog
  are `['event' => 'dialog', 'enabled' => true]`. The test asks for a `Route` with
  `setNetworkInterceptionPatterns`. While no test asks for `dialog`, the package accepts a
  `beforeunload` and dismisses each other dialog at once.
- `execute()` gives the events before the answer of the call that runs, also those of a service
  worker's requests. It gives the events of a `WebSocket` that opens after the first call of
  `execute()`.
- An event that comes while no call of `execute()` runs is lost. So an action that opens a `Dialog`
  or sends a request that the test wants to answer must run with `execute()` too, such as `click` of
  the frame, and the test answers in the loop over its messages. If the test calls `click()` of the
  page instead, nothing answers the dialog or the request, and `click()` waits until its timeout.
- `requests` gives up to 100 of the last requests. The package keeps them from the first of these
  calls on: `requests`, `updateSubscription` for an event of a request, or
  `setNetworkInterceptionPatterns` on the context or on one of its pages.
- `pause` returns at once, as in Playwright without its debugger. `pickLocator` waits until the user
  clicks an element, or until its `timeout`.
- `startRecording` gives a `recorderEvent` with its code for each action. `showRecorder` opens a small
  window of this package with the modes and the code in each language; without the debugger, it has no
  call log and no steps. Neither records the actions in a page that another page opens.
- With the `language` `pest`, `showRecorder` writes a test for Pest, as [record a
  test](#record-a-test) shows, and `startRecording` gives the code of each action. The code names an
  element by its test id, text, `name` or `id` if that finds the element, else with a Playwright
  selector. A comment stands for what the API does not have, such as an assertion of an ARIA
  snapshot. As in Playwright, `startRecording` can name an editor without a label by the text in it,
  so the code does not find the editor in a new page; `showRecorder` does not use that text for a
  `fill()`.
- The matcher `to.match.aria` of `expect` compares the ARIA tree with a template in YAML. Anchors,
  aliases, tags and `? ` keys of YAML are no part of a template. The selector engine `aria-template=`
  takes one node of a template as JSON, such as `aria-template={"kind":"role","role":"listitem"}`.

## Comparison with pest-plugin-browser and Laravel Dusk

The table compares the three packages. The pest-plugin-browser and Dusk cells come from their
documentation and source; [measurements](#measurements) compares the time and memory of a demo.

| | pest-plugin-browser 5.3.0 with Playwright | Laravel Dusk 8.9.0 | pest-plugin-browser-cdp | Source |
|---|---|---|---|---|
| Drives the browser through | the Node server, over a WebSocket | ChromeDriver, over WebDriver | CDP over a pipe, from PHP | [composer.json of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/composer.json), [Dusk docs](https://laravel.com/docs/13.x/dusk), [How it works](#how-it-works) |
| Release | 5.3.0, by the Pest team; 4.3.1 for Pest 4 | 8.9.0, by the Laravel team | by Stefan Sorge; CHANGELOG.md lists each release | [pest-plugin-browser on Packagist](https://packagist.org/packages/pestphp/pest-plugin-browser), [laravel/dusk on Packagist](https://packagist.org/packages/laravel/dusk), [CHANGELOG.md](CHANGELOG.md) |
| PHP | 8.4 or later; 8.3 or later with 4.3.1 | 8.2 or later | 8.4 or later | [composer.json of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/composer.json), [of 4.3.1](https://github.com/pestphp/pest-plugin-browser/blob/v4.3.1/composer.json), [laravel/dusk on Packagist](https://packagist.org/packages/laravel/dusk), [Requirements](#requirements) |
| Test runner | 5.3.0 needs Pest 5.2.1 or later; 4.3.1 needs Pest 4.4.5 or later | PHPUnit or Pest, through `php artisan dusk` | Pest 4 (4.4 or later) or Pest 5 | [composer.json of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/composer.json), [of 4.3.1](https://github.com/pestphp/pest-plugin-browser/blob/v4.3.1/composer.json), [Dusk docs](https://laravel.com/docs/13.x/dusk), [Requirements](#requirements) |
| Platforms | Playwright's, as its docs list them as of 2026-11-16: Debian 12 and 13 and Ubuntu 22.04, 24.04 and 26.04 on x64 or arm64, Windows 11 or later, Windows Server 2019 or later, WSL, macOS 14 or later | those of ChromeDriver; the docs list no supported platform | macOS (tested on arm64), and Linux with glibc; Alpine Linux with the system's Chromium; no Windows | [Playwright docs](https://playwright.dev/docs/intro), [Dusk docs](https://laravel.com/docs/13.x/dusk), [Requirements](#requirements) |
| Debugging | `--headed`, `--debug`, `--slow-mo` and `--trace`; a failure saves a screenshot and adds the console logs, and with `--trace` a trace that `npx playwright show-trace` opens | a screenshot of a failed test, its page source if the test asserted on the source, and the console log of each test; `screenshot()`, `storeConsoleLog()` and `storeSource()` | `--headed`, `--debug`, `--slow-mo` and `--trace`, with a Chrome that has a window for the first two; a failure saves a screenshot and adds the console logs, and with `--trace` a trace for the Playwright trace viewer | [Pest docs](https://pestphp.com/docs/browser-testing), [Plugin.php of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Plugin.php), [BrowserExpectationFailedException.php of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Exceptions/BrowserExpectationFailedException.php), [Dusk docs](https://laravel.com/docs/13.x/dusk), [ProvidesBrowser.php of 8.9.0](https://github.com/laravel/dusk/blob/v8.9.0/src/Concerns/ProvidesBrowser.php), [Configuration](#configuration) |
| Node and npm | needed: `npm install playwright@latest` and `npx playwright install` | not needed | not needed | [Pest docs](https://pestphp.com/docs/browser-testing), [laravel/dusk on Packagist](https://packagist.org/packages/laravel/dusk), [Requirements](#requirements) |
| Serves the app of the test | from the test process, with amphp; or a server of your own, given to `httpServer()`, in a process of its own or in the test process on amphp | a server in another process, such as `php artisan serve` | from the test process, with `sorge-it/http-server`; or a server of your own, given to `httpServer()`, in a process of its own or in the test process on `sorge-it/http-server` | [LaravelHttpServer.php of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Drivers/LaravelHttpServer.php), [Configuration.php of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Configuration.php), [Dusk docs](https://laravel.com/docs/13.x/dusk), [How it works](#how-it-works) |
| The page sees `RefreshDatabase` | yes | no: "your Dusk tests should never use the `RefreshDatabase` trait" | yes | [LaravelHttpServer.php of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Drivers/LaravelHttpServer.php), [Dusk docs](https://laravel.com/docs/13.x/dusk), [A test with Laravel](#a-test-with-laravel) |
| API | pest-plugin-browser's | Dusk's | pest-plugin-browser's | [pest-plugin-browser API](#pest-plugin-browser-api), [Dusk docs](https://laravel.com/docs/13.x/dusk) |
| Browsers | Chrome, Firefox, Safari | Chrome; another one through a Selenium server | Chrome and Chromium | [Pest docs](https://pestphp.com/docs/browser-testing), [Dusk docs](https://laravel.com/docs/13.x/dusk), [Scope](#scope) |

## Measurements

**The demo.** The demo runs the same 100 browser tests in 10 test files against a small shop, with
pest-plugin-browser 5.3.0 and Playwright, and with this package. Each file opens a product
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
same samples, `run.php` splits the CPU time and the memory between Chrome, Node and PHP;
`measure.txt` holds their medians.

[VHS](https://github.com/charmbracelet/vhs), a tool that records a terminal session as a GIF, shares
these 4 CPUs with the tests while it records, so the numbers of the two runs in the GIF differ from
the table, and their CPU time is that of the samples. The GIF's last screen shows the medians of the
table in 4 processes. The table shows the median and the range of 5 runs of each stack in 1 Pest
process and in 4 (`--parallel --processes=4`), made without the recording, from
[`demo/output/measure.txt`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/demo/output/measure.txt)
(2026-12-24). That file also names the system, where `/bin/sh` is dash, and the versions of PHP,
Pest, Playwright, Node and Chrome. The
[`speed` workflow](https://github.com/sorge-it/pest-plugin-browser-cdp/actions/workflows/speed.yml?query=branch%3Amain)
runs the same measurement on x64 each week and for each change to the package or the demo, keeps its
`measure.txt` as an artifact, and fails when the median wall time or CPU time of this package is not
below that of the original, in 1 or in 4 processes.

| Stack | Pest processes | Wall time | CPU time | Memory | Left after the run |
|---|---|---|---|---|---|
| pest-plugin-browser 5.3.0, Playwright 1.65.2, Chrome for Testing 159.0.8154.6 | 1 | 23.7 s (22.9 to 24.7 s) | 20.8 s (19.4 to 22.6 s) | 456 MB (452 to 462 MB) | nothing |
| pest-plugin-browser 5.3.0, as above | 4 | 8.6 s (8.1 to 10.1 s) | 21.6 s (21.0 to 23.6 s) | 782 MB (778 to 785 MB) | nothing |
| pest-plugin-browser-cdp 1.0.0, Chrome for Testing 159.0.8154.6 | 1 | 15.8 s (15.3 to 16.3 s) | 10.2 s (9.6 to 10.8 s) | 251 MB (249 to 254 MB) | nothing |
| pest-plugin-browser-cdp, as above | 4 | 5.6 s (5.5 to 5.8 s) | 11.2 s (11.1 to 11.6 s) | 600 MB (597 to 615 MB) | nothing |

Both stacks run the same Chrome: the Chrome for Testing that Playwright installs, which
[`demo/app/cdp/.chrome-version`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/demo/app/cdp/.chrome-version)
pins for this package; `measure.php` stops when the two Chromes differ. Playwright runs on a Node
LTS release that [Playwright's docs](https://playwright.dev/docs/intro) list. After one more run of
the original in 1 process, a check watched the Node server for 30 s after Pest had ended. The Node
server ended within 1 s: 5.3.0 fixed the case of dash in [B5](#browser-process).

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

Set these in `tests/Pest.php`; each except `withHost()` and `httpServer()` also has an option for one
run:

```php
pest()->browser()->headed();                  // --headed: each browser starts with a window
pest()->browser()->slowMo();                  // --slow-mo [ms]: each action then waits 500 ms
pest()->browser()->debug();                   // --debug: a window; a failed test waits for a key
pest()->browser()->trace();                   // --trace: a failed test keeps a Playwright trace
pest()->browser()->withHost('app.localhost'); // each path of visit() opens on this host
pest()->browser()->httpServer(fn () => new OwnServer); // each path goes to your server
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
A test that calls `debug()` on its page has a window and waits there for a key; outside CI, it runs
alone. Do not run it with `--parallel`, where no key reaches it.
`dd()` prints the HTML of the page and ends the run; `shell()` and `tinker()` open Pest's shell,
which needs the Laravel app of the test. The actions that wait for `slowMo` are those that
Playwright slows down, such as `click()`, `fill()`, `hover()`, a key and `navigate()`; a read or an
assertion does not wait. `--headed`, `--debug`, `--diff` and `--slow-mo` other than `--slow-mo 0` do
not run with `--parallel`, as in 5.3.0; `--browser chrome`, `--dark`, `--light` and `--trace` reach
each worker. `withHost()` of a page and the option `host` of `visit()` win over the host of
`pest()->browser()->withHost()`, and `pest()->browser()->withHost(null)` removes that host again.

With `--trace` or `trace()`, a browser test records a Playwright trace for each URL that it
passes to `visit()`. A failed test keeps its traces in `tests/Browser/Traces`: `<test>.zip` for its
first URL, `<test>-2.zip` for its second, and so on. Its failure names the file; a passed test keeps
none, and the first browser test of a run removes the traces of the previous run. After the run, the
package opens [trace.playwright.dev](https://trace.playwright.dev), the Playwright trace viewer,
with `open` or `xdg-open`; drop the file onto the page, which reads it in the browser and uploads
nothing. `trace(false)` keeps the traces and opens nothing. In CI, the package opens nothing and
lists each trace in the GitHub Actions job summary; upload `tests/Browser/Traces` as an artifact to
keep them.

## pest-plugin-browser API

The API of pest-plugin-browser consists of the public methods of
`Api\ArrayablePendingAwaitablePage`, `Api\AwaitableWebpage`, `Api\From`, `Api\Livewire`, `Api\On`,
`Api\PendingAwaitablePage`, `Api\TestableLivewire`, `Api\Webpage`, `Browsable`, `Configuration` and
`Playwright\Playwright`, and of the objects behind `page()` and `Playwright::browser()`, whose
classes 5.3.0 marks `@internal`: `Playwright\Browser`, `Playwright\BrowserFactory`,
`Playwright\Context`, `Playwright\Element`, `Playwright\JSHandle`, `Playwright\Locator`,
`Playwright\Page` and `Playwright\Tracing`. The API
locks hold them:
[`pest-plugin-browser-4.lock`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Fixtures/pest-plugin-browser-4.lock)
for Pest 4 and
[`pest-plugin-browser-5.lock`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/Fixtures/pest-plugin-browser-5.lock)
for Pest 5, each from the release that its first line names. The package has each of these methods,
except those out of [scope](#scope): `Configuration::inFirefox()` and `inSafari()`, which throw a
`NotImplementedException` that names the section Scope; `BrowserFactory::prelaunch()`; and
`keyDown()` and `keyUp()` of an object other than a page. A test compares both locks with the
classes of the package. On Pest 4, the package has the same methods. Each method behaves as in the
original 5.3.0, also on Pest 4, and each layer below the API as the first of its [peers](#peers)
with a rule for the case. Where the package differs, this README says so and gives the reason.

`Configuration` is what `pest()->browser()` returns, and `Browsable::visit()` is `visit()`.
`visit()` returns a `PendingAwaitablePage`, or an `ArrayablePendingAwaitablePage` for a list. An
action or an assertion on the page returns an `AwaitableWebpage`, which hands the call to
`Webpage`; a read, such as `url()` or `text()`, returns its value. `press()` is `click()`, as in
the original.

`page()` gives the `Playwright\Page` behind a page. Use it for what `Webpage` does not have, such as
a double click on one of several rows:

```php
$page = visit('/orders')->page();

$page->getByRole('row')->filter(['hasText' => 'Open'])->first()->dblclick();
$page->waitForURL('/orders/*');
```

A selector of a `page()` call is always a Playwright selector: `locator('main')` finds the tag, and
`getByText()` finds an element by a part of its text unless `exact` is true. These calls run once.
An action such as `click()` waits for its element; `isVisible()` does not. As in 5.3.0, `tap()`,
`selectText()`, `scrollIntoViewIfNeeded()`, `screenshot()`, `waitForState()` and
`waitForElementState()` of a locator fail at once when no element matches; call `waitFor()` first.
`goto()` takes a full URL, or a path with the option `baseURL` of `visit()`. To open a path of the
app, call `navigate()` on what `visit()` returns, not on `page()`.

[Rules for tests](#rules-for-tests) say how `Webpage` reads a selector, [selectors, actions and
screenshots](#selectors-actions-and-screenshots) which methods take several matches, [differences on
purpose](#differences-on-purpose) where the methods differ from 5.3.0, and [page
context](#page-context) where the settings of a page differ.

### Livewire

`Pest\Browser\Api\Livewire::test()` opens a Livewire component on a page of its own and returns a
`TestableLivewire`, as in 5.3.0. `Livewire::visit()` of
[livewire/livewire 4.x](https://github.com/livewire/livewire/blob/4.x/src/LivewireManager.php) calls
`Livewire::test()` of pest-plugin-browser when that class exists, so it runs here;
[livewire/livewire 3.x](https://github.com/livewire/livewire/blob/3.x/src/LivewireManager.php)
always uses Dusk. The package does not require livewire/livewire.

## How it works

[Differences on purpose](#differences-on-purpose) lists where the package behaves differently from
the original or Playwright; [browser flags](#browser-flags) names P1 to P4, and [limits](#limits)
the limits of a page. The rule tables, from [app server](#app-server) to
[browser connection](#browser-connection), list each solved problem with its test. [Peers](#peers)
says which project decides a behavior. Where How it works compares the package with Playwright, it
means the releases whose code the package ports;
[`THIRD-PARTY-NOTICES.md`](THIRD-PARTY-NOTICES.md) names the tag for each file.

### Peers

Where the package chooses a behavior, it follows a peer. A call goes from the test through four
layers, from the outside in, and the response goes the same way back. In each row, a peer comes
before the peer it builds on: Playwright drives Chrome, FrankenPHP is built on Caddy, and Caddy on
Go. In each row, the first peer with a rule for the case decides; pest-plugin-browser comes last.
The package differs from that rule only to save memory or CPU, to gain speed, to simplify the build,
to run without Node, to solve a known problem of the original or a fault in its code or in that of
Playwright, to name the cause of a failure, to improve security or, in layer 4, to let the page
see the app of the test, and the row of the difference says so.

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
`class_alias()`. The package replaces pest-plugin-browser in Composer
(`"replace": {"pestphp/pest-plugin-browser": "^4.0 || >=5.0 <5.4"}`), so Composer never installs
both, and a project that asks for 5.4 gets a conflict from Composer, not a missing method.

The public API is each method of the [pest-plugin-browser API](#pest-plugin-browser-api) that the
package has, `Support\Selector`, `Enums\City`, `execute()` of `Playwright\Client::instance()` with
the methods that [the list](#methods-of-playwrightclient) names and with `guid()` and `frameGuid()`
for their ids, `waitForExpectation()` of `Execution::instance()`, the contracts
`Contracts\HttpServer` and `Contracts\InProcessServer` of [`httpServer()`](#app-server), and the
settings of this package: `Chromium`, `Limits`, `Profiles\Flag`, `Profiles\Minimal` and
`Profiles\Profile`. `Browsable`, `Configuration`, `Playwright` and the other enums and the
exceptions of that API carry `@internal`, as in 5.3.0. The methods of `Browsable`, `Configuration`
and `Playwright` that the API locks list are public all the same. `Playwright\Client` and
`Execution` carry `@internal` too; `instance()` of both, `execute()` and `waitForExpectation()` are
public all the same. The enums and the exceptions are public as types where that API takes, returns
or throws them; their methods are `@internal`. 5.3.0 marks the classes of the objects behind
`page()` and `Playwright::browser()` `@internal` too; here, their methods that the API locks list
are public, and so are `guid()` and `frameGuid()`; their constructors and their other methods serve
the package. Those, and everything else, can change in any release.

### Page context

Each page of `visit()` has a browser context of its own, with the settings of its chain and the
options of `visit()`. Each setting and each option behaves as in 5.3.0, takes Playwright's values
and fails with Playwright's message, such as
`cookies[0].sameSite: expected one of (Strict|Lax|None)`, except where [scope](#scope) marks it
`out` or [differences on purpose](#differences-on-purpose) names it: **`navigate()` after
`withHost()`**, **Unanswered credentials**, **Paused requests**, **Videos**, **`timeout` of a
navigation**, **Frame selector messages** for `testIdAttributeName`, and **`NAN` and `INF`**.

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
that keep the browser quiet. The package differs from Playwright on purpose. The costs come from
runs of a private Laravel app with 3 workers on 2026-10-28; each run added one part of Playwright to
this package. This repository cannot repeat them:

| Difference | Why | Cost with Playwright |
|---|---|---|
| `Network.disable` on each page (P1) | Outside a trace, `waitForURL()` and a context on which the test calls `Playwright\Client::execute()`, nothing listens to the network events, and each event of a request carries its whole body. A page that is offline, or has the option `extraHTTPHeaders`, has the network on, as in Playwright: only with the network on does Chrome fail a `fetch()` of an offline page and send the extra headers. A trace has it on while it records, because it keeps each request; `waitForURL()` has it on while it waits, to see a navigation that fails. With the network on, the package sets `maxPostDataSize` of `Network.enable` to 1, so an event carries no request body, unless the test reads the requests with `execute()`. The first call of `execute()` puts the network on until the context closes. While the page is offline, its requests end before they reach the network. | 34 s of browser CPU time and 40 s of PHP CPU time |
| The locator runs in an isolated world, with its own smaller code (P2) | Playwright puts a 300 KB script in each page; the locator of this package is less than half that size. | 9 s of browser CPU time in the runs of 2026-10-28, within the spread of the runs |
| The package sends each function to a document once (P3) | A call then sends the function's name and the arguments. | not measured; a call of this package with a CSS selector sends less than 1 KB |
| `Minimal` leaves out 13 flags of Playwright 1.60: `--disable-field-trial-config`, `--disable-client-side-phishing-detection`, `--disable-component-extensions-with-background-pages`, `--disable-edgeupdater`, `--disable-features=AvoidUnnecessaryBeforeUnloadCheckSync,BoundaryEventDispatchTracksNodeRemoval,DestroyProfileOnBrowserClose,DialMediaRouteProvider,GlobalMediaControls,HttpsUpgrades,LensOverlay,MediaRouter,PaintHolding,ThirdPartyStoragePartitioning,Translate,AutoDeElevate,RenderDocument,OptimizationHints,msForceBrowserSignIn,msEdgeUpdateLaunchServicesPreferredVersion`, `--allow-pre-commit-input`, `--no-service-autorun`, `--export-tagged-pdf`, `--disable-search-engine-choice-screen`, `--unsafely-disable-devtools-self-xss-warnings`, `--edge-skip-compat-layer-relaunch`, `--disable-infobars`, `--enable-unsafe-swiftshader` (P4) | A simpler build: `Minimal` has only the flags with a reason in its table. A page that needs one of these, such as WebGL without a GPU, or a frame of another site that shares the storage of its site, gets it with `Chromium::addArguments()`. | 3 s of browser CPU time, within the spread of the runs of about ±15 s |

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
| `--no-sandbox` | Starts the renderers without Chrome's sandbox. Most containers give Chrome no user namespace for it. | On Linux only, where most containers give Chrome no user namespace for its sandbox. Playwright sets it on every platform unless `chromiumSandbox` is true; on macOS, the package leaves it out for security, so `chrome-headless-shell` starts with its sandbox and renders. | Playwright 1.60, packages/playwright-core/src/server/chromium/chromium.ts |

With `headed()`, `--headed`, `--debug` or a test with `debug()`, the browser starts without
`--headless`, `--hide-scrollbars`, `--mute-audio` and `--blink-settings`, because Playwright sets
these four only for a browser without a window.

### Differences on purpose

The package differs from pest-plugin-browser 5.3.0 or Playwright in the points below, each with its
reason. [Browser flags](#browser-flags) names four more, P1 to P4, with their cost,
[limits](#limits) the limits of 8 MB and 16 MB, [security](#security) the 421 for a `Host`
header that is neither the server's own address nor a host of the test, and the rule tables of
[how it works](#how-it-works) each problem of the original that the package solves.

- **Window.** `headed()`, `--headed`, `--debug` and a test with `debug()` start the Chrome of
  `CDP_BROWSER_CHROME` ([configuration](#configuration)); without it, the start fails at once and
  names that variable. Playwright starts its `chromium` for a window. Reason: a simpler build, with
  one pinned browser, `chrome-headless-shell`, which has no window.
- **Browser type.** `--browser` without a value fails with a usage that names only `chrome`, where
  5.3.0 also names `firefox` and `webkit`; `firefox` fails here with
  `The specified browser type is not supported`, as `webkit` does in 5.3.0 too. Reason: to name
  the cause of a failure.
- **Trace viewer.** A failed test with `--trace` names
  [trace.playwright.dev](https://trace.playwright.dev), and a run outside CI opens it with `open` or
  `xdg-open`; drop the trace file onto it. 5.3.0 opens the trace with
  `node_modules/.bin/playwright show-trace` and names `npx playwright show-trace`. Reason: no Node.
- **Trace snapshots.** A trace takes the DOM snapshot in the isolated world of each frame, from the
  first call of the document on; Playwright takes it in the main world, from an init script. A style
  sheet that the page changes through the CSSOM keeps its text from the document, and a custom
  element keeps no state of its own. Reason: a simpler build, because the snapshot runs in the
  isolated world of the locator ([P2](#browser-flags)).
- **Trace timing.** The snapshot before a call waits at most 1 s: on a page that does not answer, a
  call can fail up to 1 s after its timeout, and a call that timed out has no snapshot after it.
  Playwright takes the time of the snapshot from the timeout of the call. Reason: to name the cause
  of a failure.
- **Trace bodies.** A trace keeps no body of a request or a response over 5 MB, or whose size it
  cannot know before it fetches it, such as a compressed body from the cache; the entry keeps the
  size that it knows. Playwright keeps each body. Reason: to save memory, as Chrome gives a body
  whole, and PHP holds it several times while it decodes it.
- **Trace steps.** Each call of the test is one step at the line of the test, also a call on the
  object that `visit()` or `Livewire::test()` returns, and each assertion of `TestableLivewire`,
  such as `assertSet()`, is one step with its reads. 5.3.0 gives such a call, such as the first call
  after `visit()`, the line in `PendingAwaitablePage.php` of `vendor`, and records each read of such
  an assertion as a step `script` of its own. Reason: to name the cause of a failure.
- **Videos.** The option `recordVideo` of `visit()` and `screencastStart` with `record` write a WebM
  file with VP9: a hidden tab of the browser encodes the pictures. Give `recordVideo` a `dir`, such
  as `['recordVideo' => ['dir' => 'videos']]`: without it, the package deletes the file when the
  browser ends. Playwright encodes the pictures with its build of ffmpeg. Reason: a simpler build,
  without a second program to install.
- **Limits of `execute()`.** `goto`, `reload`, `goBack` and `goForward` give no `response`, and a
  `Request` and a `Response` have no methods. A page that another page opens gives no event `page`,
  and the recorder does not follow it. Reason: a simpler build.
- **Frames without `screencastFrameAck`.** While a test has not acknowledged the frames of
  `screencastStart`, the package keeps the newest one and gives it later; Playwright drops it.
  Reason: no Node, so PHP answers late while the test does something else.
- **Livewire.** The page of `Livewire::test()` holds the HTML of the component as it is. 5.3.0 puts
  it into the Blade template of the page, so Blade runs it a second time: `{{ 1 + 1 }}` shows as
  `2`, and an `@php` in it runs. Reason: a fault in the code of 5.3.0.
- **Unanswered credentials.** A request for credentials that `httpCredentials` or `proxy` does not
  answer ends with the 401 of the server or the 407 of the proxy. Playwright leaves it to the
  browser: a distribution's Chromium, such as Alpine's, fails a navigation with
  `net::ERR_INVALID_AUTH_CREDENTIALS` and holds a `fetch()` for good. Reason: to name the cause of a
  failure, the same with each build.
- **Paused requests.** With `httpCredentials` or the credentials of `proxy`, each request of the
  page waits until the test process reads the browser again ([rules for tests](#rules-for-tests)).
  A call of `navigator.credentials` waits in the same way when the package answers it with the
  credentials of `storageState` or of `credentialsInstall`. Playwright answers both without this
  wait, in Node. Reason: no Node.
- **`navigate()` after `withHost()`.** A path stays on the host of `withHost()`. 5.3.0 sets the host
  only while the page opens, so its `navigate('/settings')` goes to `127.0.0.1` without the cookies
  of the host
  ([`PendingAwaitablePage` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Api/PendingAwaitablePage.php)).
  Reason: a fault in the code of 5.3.0.
- **`pest()->browser()->withHost()`** binds no server to the host: the app server stays on
  `127.0.0.1`, and the browser resolves the name, as the [rules for tests](#rules-for-tests) say.
  5.3.0 also binds its Node server to the host. Reason: no Node.
- **Sandbox.** On macOS, the browser starts with Chrome's sandbox. Playwright passes `--no-sandbox`
  on every platform unless `chromiumSandbox` is true, and 5.3.0 does not set it
  ([browser flags](#browser-flags)). Reason: security.
- **A path without an app.** The first call after `visit('/dashboard')`, and
  `navigate('/dashboard')`, fail at once when neither a Laravel app nor a server of `httpServer()`
  serves the test, and name the path and the fix. The original hands the path to the browser, which
  reports only an invalid URL. Reason: to name the cause of a failure.
- **App server per test.** The server stops after each test and listens on a new port for the next.
  A server of `httpServer()` in the test process also stops after each test. In 4.3.1 and 5.3.0 the
  app server runs for the whole worker, and in 5.3.0 so does a server of `httpServer()` in the test
  process, so a request from a page that closed gets its response from the next test, and under
  `withoutExceptionHandling()` its error fails the next test. Reason: a fault in the code of 4.3.1
  and 5.3.0.
- **Garbage collection.** PHP collects garbage cycles after each test that opened a page or served
  the app, so the next test gets the memory of a large body held in a cycle at once. A test without
  a page or a server pays nothing. Reason: to save memory.
- **Files in pieces.** The server reads a file in `public/`, `response()->file()` and `download()`
  in pieces; only a script in `public/` whose asset URL it rewrites ([A4](#app-server)) is read
  whole. A range of a video (206), `streamDownload()` and a file deleted after sending go through a
  temporary file. Reason: to save memory.
- **Slow scripts.** `script()` and `assertScript()` do not retry a script that the browser did not
  answer in time: each attempt has the time that [R2](#calls-and-retries) gives, and a script that
  throws gets one last attempt after a timeout over 1000 ms, as in 5.3.0. 5.3.0 gives each attempt
  the time that is left and runs a slow script again, so a script with a side effect, such as a
  `fetch()` that posts, runs twice for one slow response. Reason: a fault in the code of 5.3.0.
- **Failed reads.** When the last attempt of an assertion other than `assertScript()` gets no
  response, the failure reports the message of the attempt before, not the timeout. Reason: to name
  the cause of a failure.
- **`timeout(0)`.** `pest()->browser()->timeout(0)` gives each call and each wait a timeout of one
  day; in Playwright, 0 means no timeout. Reason: a known problem, a call without a response that
  waits forever ([C6](#browser-connection)).
- **`waitForEvent()`**, and `waitForLoadState()` of `page()`, return when the page has the state,
  `load`, `domcontentloaded`, `networkidle` or `commit`, or fail at the timeout. In 4.3.1 and 5.3.0 they
  return at once: `Page::waitForLoadState()` builds the generator of its call and never runs it.
  Reason: a fault in the code of 4.3.1 and 5.3.0.
- **`timeout` of a navigation.** The option `timeout` of `visit()`, `navigate()` and `goto()` must
  be a number; 5.3.0 also takes a numeric string, such as `'10000'`. Reason: to name the cause of a
  failure.
- **`net::ERR_NO_BUFFER_SPACE`.** A navigation that fails with this error fails at once; 5.3.0 sends
  it up to two more times. Reason: a simpler build.
- **`waitForURL()`** of `page()` waits until the page is at the URL or has passed it, and has
  loaded; otherwise it fails, at once when a navigation fails or the page closes, else at the
  timeout. In 5.3.0 it returns at once, for the reason above, so a test whose page never reaches the
  URL passes there. Reason: a fault in the code of 5.3.0. The URL is a Playwright glob, such as
  `/orders/*`. Without the option `baseURL`, a relative URL is resolved against the current URL of
  the page. Write a host with non-ASCII letters in its `xn--` form. Reason: a simpler build, without
  `ext-intl`.
- **Files for another field.** `attach()`, and `setInputFiles()` of a locator, fail on an input that
  is no file input. Playwright passes there and uploads nothing. Reason: to name the cause of a
  failure.
- **Combined locators.** `filter()`, `filterBySelector()`, `and()` and `or()` of a locator work
  after each kind of selector and with any text, as in Playwright. 5.3.0 appends CSS to the
  selector, except in `filter()` with a string, so they fail after `getByRole()`, and with a `"` in
  the text. After a list such as `td, th`, that CSS narrows only its last selector, except in
  `or()`. After a chained locator, such as `locator('#a')->locator('td')`, `or()` looks for its
  second selector only inside `#a`. Reason: a fault in the code of 5.3.0.
- **Arguments of `page()` calls.** In 5.3.0, an option with the name of an argument, such as `value`
  in the options of `fill()`, replaces the argument; here it does not. A function in the page, such
  as that of `evaluate()` or `evaluateAll()`, takes an array with integer keys that is not a list,
  such as `[1 => 'a']`; 5.3.0 refuses it. Reason: a fault in the code of 5.3.0.
- **Errors of `page()` calls.** A failed call on `page()`, or on an object that it gives, throws an
  exception that names the cause, such as `TimeoutException`; only `expectScreenshot()` throws the
  `ExpectationFailedException` of PHPUnit. 5.3.0 throws that one also for a call that asserts
  nothing. Reason: to name the cause of a failure.
- **`isClosed()`** of a page, a context or the browser is also true when a page closed itself, when
  its context or its browser closed, or when the browser ended. In 5.3.0 only `close()` of the
  object itself sets it. After `close()` of the browser, the next `visit()` starts another one; in
  5.3.0 a later `visit()` in the same test fails. Reason: a fault in the code of 5.3.0.
- **`JSHandle::toString()`** gives an array or an object as JSON, where 5.3.0 gives `Array` and a
  warning. Reason: a fault in the code of 5.3.0.
- **`highlight()`** of a locator names the selector and ends with the document. Playwright writes a
  JavaScript locator into the label and draws the highlight again each second, also after a
  navigation. Reason: a simpler build.
- **`boundingBox()`** of an element in a cross-site frame with a process of its own, as under site
  isolation, counts the border and the padding of the `iframe`, which Playwright leaves out. Reason:
  a fault in the code of Playwright.
- **`Playwright::forget()`** ends the browser of the worker at once, and the next `visit()` starts a
  new one. In 5.3.0 the browser belongs to the Node server, which keeps it running. Reason: a known
  problem, processes that stay ([browser process](#browser-process)).
- **Frame selector messages.** A selector that enters a frame and fails names the selector, not the
  JavaScript locator that Playwright's code generator writes for it; for the same reason, the option
  `testIdAttributeName` of `visit()` changes no message. Reason: to name the cause of a failure.
- **Page calls in a frame.** In the callback of `withinFrame()`, the keyboard, the mouse,
  `screenshot()`, `resize()`, `refresh()`, `back()` and `forward()` go to the tab, so
  `withKeyDown()` and `screenshot()` work in a frame. 5.3.0 sends them to the frame, which has no
  such method in Playwright, so they fail
  ([`InteractsWithFrames` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Api/Concerns/InteractsWithFrames.php)).
  Reason: a fault in the code of 5.3.0.
- **`attach()`** with a path that is not a readable file, such as a directory, fails before the page
  is asked; the original sends a directory as an empty file. Reason: to name the cause of a failure.
- **`NAN` and `INF`.** A click option or an option of `visit()` with such a value fails with its own
  message, such as `delay: expected a finite number, got NAN`: JSON, which carries the options to
  Playwright, has no such number. Reason: to name the cause of a failure.
- **`assertIndeterminate()`** first asserts, as `assertNotChecked()` does, that the element is not
  checked, then reads `indeterminate` of that same element: the element of the selector, or the
  field of its label, also one found by its text, such as `assertIndeterminate('Partly')`. 4.3.1 and
  5.3.0 look the selector up again with `document.querySelector()`, which throws for a text
  selector and finds a label instead of its checkbox
  ([`assertIndeterminate()` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Api/Concerns/MakesElementAssertions.php)).
  Reason: a fault in the code of 4.3.1 and 5.3.0.
- **Over 100 matches.** `assertRadioNotSelected()` without a value reads every radio of the group,
  and `assertCount()` counts every match, so `assertCount('ul > li', 150)` passes for 150 items.
  4.3.1 and 5.3.0 read the first 100, where their `Locator::count()` stops
  ([`count()` of 4.3.1](https://github.com/pestphp/pest-plugin-browser/blob/v4.3.1/src/Playwright/Locator.php),
  [`count()` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Playwright/Locator.php)),
  and fail with `found 100`. `count()`, `all()`, `allInnerTexts()` and `allTextContents()` of a
  locator also cover every match, where 5.3.0 stops there too. Reason: a fault in the code of 4.3.1
  and 5.3.0.
- **Accessibility in frames.** `assertNoAccessibilityIssues()` also finds the violations of a
  cross-origin frame: each axe-core that the package loads takes the answers of every origin, and a
  page with its own `window.axe` keeps its settings. 5.3.0 loads axe-core into such a frame too, but
  without `allowedOrigins`, so it silently skips that frame
  ([`injectAxe()` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Playwright/Page.php)).
  Reason: a fault in the code of 5.3.0.
- **Shadow roots in the report.** The accessibility report names an element in a shadow root by the
  selectors of each host and of the element, joined by a space, as it joins those of the frames on
  the way. 5.3.0 fails on that target with a `TypeError`
  ([`AccessibilityFormatter` of 5.3.0](https://github.com/pestphp/pest-plugin-browser/blob/v5.3.0/src/Support/AccessibilityFormatter.php)).
  Reason: a fault in the code of 5.3.0.
- **A failed screenshot** in `assertScreenshotMatches()`, such as during a navigation, fails the
  assertion with the browser error. Playwright's `expectScreenshot()`, which the comparison follows
  otherwise, waits for a navigation before each screenshot and takes a failed one again. Reason: to
  name the cause of a failure.
- **The first screenshot at the timeout.** When the timeout passes while the first screenshot still
  differs, the message is ``A match with the snapshot did not happen within … ms on …``, the form of
  each timeout message of the package; Playwright says `Timeout 30000ms exceeded`. Reason: to name
  the cause of a failure.
- **Undefined methods.** A method that the API does not have fails on `Configuration`,
  `Api\Webpage` and `Playwright` with a `BadMethodCallException` and `Call to undefined method`,
  where 5.3.0 throws PHP's `Error`. Reason: to name the cause of a failure.
- **Broken PNG data.** Image data that is not a whole zlib stream fails with
  `The image data of the PNG is not a whole zlib stream.`, where pngjs gives the message of zlib in
  Node. Reason: to run without Node.
- **Short PNG data.** Missing bytes of the image data read as zeros, as pngjs reads them, and so
  do missing bytes in `IHDR` or `tRNS`, where Node throws a `RangeError`. Reason: to run without
  Node.
- **Messages.** A wait that times out ends with `… did not happen within … ms on …`, a selector
  that matches more than one element with `… matches … elements on …; a strict locator needs one`,
  and a selector that Playwright does not parse with ``The selector `…` on … is not valid``, as
  [error messages](#error-messages) lists; Playwright says `Timeout …ms exceeded` or
  `strict mode violation`. At the timeout, `click()` names what stopped it, such as
  `<span id="cover"> receives the click instead`, and `hover()` what receives the hover instead.
  `drag()` names the source as `The drag of` and the target as `The drop onto`. `back()` and
  `forward()` name the wait and the URL, such as
  ``The event `load` after back() did not happen within 5000 ms on http://127.0.0.1:8000/users``.
  The message of a wait that times out names `pest()->browser()->timeout()`. Reason: to name the
  cause of a failure.
- **Load state before a check.** `assertNoBrokenImages()` waits for `load`, and
  `assertScreenshotMatches()` and `assertNoAccessibilityIssues()` for `networkidle`; 5.3.0 asks for
  each of these waits but never runs it. `waitForKey()` waits for `load` before it waits for the
  key, where 5.3.0 skips that wait as well. A page that has a request open, or starts one within
  each 500 ms, never reaches `networkidle`, so `assertScreenshotMatches()` and
  `assertNoAccessibilityIssues()` fail there at the timeout. Reason: a fault in the code of 5.3.0.
- **Diff view.** A comparison that fails with a diff writes the diff view and opens it with `--diff`
  ([selectors, actions and screenshots](#selectors-actions-and-screenshots)). 5.3.0 is meant to, but
  with Playwright 1.61 or later its client throws first, so it never writes the view and `--diff`
  does nothing. Reason: a fault in the code of 5.3.0.
- **Opening the diff view.** The package runs `open` or `xdg-open` with the path as its one
  argument, without a shell, and drops the output. 5.3.0 calls `exec()` with the path in double
  quotes: a `"` in the path breaks the call, and a shell runs a `$(…)` or a backtick in it. Reason:
  a fault in the code of 5.3.0.
- **The diff view's slider** is a range input with CSS, where 5.3.0 loads Alpine.js and
  `image-compare` of Cloud Four. Reason: a simpler build, with no third-party script to license and
  pin.
- **`screenshotElement()` without a match** fails with ``Element not found: no element matches the
  selector `…` on ….``, where 5.3.0 says `Element not found`. Reason: to name the cause of a
  failure.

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

**A server of your own.** `pest()->browser()->httpServer()` in `tests/Pest.php` takes a factory of
a custom HTTP server of your own in place of the app server, such as one for an app other than
Laravel; with Laravel, it takes the place of the app of the test too. The server implements
`Pest\Browser\Contracts\HttpServer`; the factory and the `LogicException` of a late call behave as
in 5.3.0. The package makes the server at the start of the first browser test of the worker, or
after its first test if that has no browser, so start nothing in its constructor. Each worker of
`--parallel` makes its own server, so give each its own port. The package calls the methods of the
contract:

- `bootstrap()` before each browser test, as in 5.3.0. The package never calls `start()`, so
  `bootstrap()` must start the server when it is not running.
- `rewrite()` for each path of `visit()` and `navigate()`, also in a test without `bootstrap()`,
  such as a test outside `tests/Browser/` that calls `$this->visit()`; so `rewrite()` must start
  the server too when it is not running. While a path of `visit()` or `navigate()`
  loads, `Playwright::host()` is the host of the page, as
  [differences on purpose](#differences-on-purpose) says for `withHost()`. During other loads, such
  as `refresh()` or a click, it is the host of `pest()->browser()->withHost()`, or null, as in
  5.3.0.
- `flush()` after each test, as in 5.3.0, and where rule A3 below drops an error.
- `throwLastThrowableIfNeeded()` after each call on a page, and `lastThrowable()` for the message
  of a failure and at `back()` and `forward()`.
- `stop()` when the run ends, as in 5.3.0, also on a server that never started or that the package
  stopped before.

The package drives two kinds of server:

- **In a process of its own**, such as `php -S`. The package serves nothing; it opens the URLs of
  `rewrite()`. The server runs until the run ends, as in 5.3.0.
- **In the test process**, on
  [`sorge-it/http-server`](https://github.com/sorge-it/http-server#works-with-symfony-laravel-and-psr-15),
  a dependency of this package. Its handler runs in the test process, so it sees what the test sets
  up, such as an in-memory database or a fake. The server must also implement
  `SorgeIt\PestPluginBrowserCdp\Contracts\InProcessServer`, whose `server()` returns the
  `SorgeIt\HttpServer\Server` while it runs. The package serves it while a test waits for the
  browser, as it serves the Laravel app. It also calls `stop()` after each test, as it stops the
  app server, so a page of one test gets no answer during the next; the next `bootstrap()` starts
  the server again. Give the `Server` an `onError` that keeps the error for `lastThrowable()`, and
  let `stop()` drop the server also when `close()` throws: without `onError`, `close()` throws
  `ClosedWithErrors`. A server on amphp does not run here; see
  [when to use it and when not to](#when-to-use-it-and-when-not-to).

Give your class to `httpServer()` in `tests/Pest.php`. The suite runs two such classes that you can
copy, under a namespace that `autoload-dev` of your `composer.json` maps; then run
`composer dump-autoload`:
[`OwnProcessServer`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/DropIn/OwnProcessServer.php)
and
[`TestProcessServer`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/tests/DropIn/TestProcessServer.php).

```php
use Pest\Browser\Contracts\HttpServer;
use Tests\Browser\OwnServer; // your own class

pest()->browser()->httpServer(fn (): HttpServer => new OwnServer);
```

**The app of the test.** These rules cover the app server, layers 3 and 4 of the [peers](#peers).
Each rule names a peer: the project whose behavior the package follows for that layer. Each row has
a test that carries its ID. The Original column links the pull request of pest-plugin-browser or
the Pest issue that describes the problem. Where a row differs from 5.3.0, the reason is that the
package solves a known problem of the original; the limit of A8 is lower to save memory, as
[limits](#limits) says.

| # | What the package does | Peer | Original |
|---|---|---|---|
| A1 | A cookie that a request queues goes out with that response only. One that the test queues before the first request does not go out; a test that needs it uses `$this->withCookie()` of the Laravel test case. As in 5.1.0; 4.3.1 sends a queued cookie with each later response. | FrankenPHP | [pest-plugin-browser #257](https://github.com/pestphp/pest-plugin-browser/pull/257) |
| A2 | A scoped instance that a request resolved is gone at the next request. One that the test bound or resolved before stays. As in 5.3.0. | FrankenPHP | [pest-plugin-browser #295](https://github.com/pestphp/pest-plugin-browser/pull/295) |
| A3 | Under `withoutExceptionHandling()` an app error is thrown into the test once, as in 5.3.0 (#324); 5.2.0 throws it again at each later call. `visit()`, `navigate()` and `refresh()` drop the error that the previous document left, except `navigate()` in the callback of `withinFrame()`. `back()` and `forward()` drop it when they reach another document, so the message of a failure does not name it. The same holds for the error at a step that reached the browser and ran out of time. A step within the document, a step that never went to the browser, or one at the start or end of the history keeps the error. | pest-plugin-browser | [Pest #2009](https://github.com/pestphp/pest/issues/2009), [pest-plugin-browser #324](https://github.com/pestphp/pest-plugin-browser/pull/324) |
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

These rules cover the calls on the page that `visit()` returns, layer 1 of the [peers](#peers); a
call on `page()` runs once. As in pest-plugin-browser, a call that fails is retried until the
timeout has passed; under a timeout of 1000 ms or less, it runs once, but `assertSet()`,
`assertNotSet()`, `assertSetStrict()` and `assertNotSetStrict()` of `TestableLivewire` are retried
there too, as in 5.3.0. Each row has a test that carries its ID. Where a row differs from 5.3.0, the
reason is that the package solves a known problem of the original.

| # | What the package does | Peer | Original |
|---|---|---|---|
| R1 | As in 5.3.0, these calls run once: `typeSlowly()` (5.0.0), `click()`, `press()`, `keys()` and `append()` (5.1.0), `navigate()` and `refresh()` (5.2.0), and `submit()` (5.3.0, #276). Retried, an action that failed after the page took it would run again, and a navigation would start another load. Each waits on its own, up to the timeout. 4.3.1 retries each of them. `rightClick()`, `pressAndWaitFor()`, `drag()`, `withKeyDown()` (#249), `withinFrame()` (#322), `back()` and `forward()` run once as well, as in 5.3.0. The list below the table names the calls that are retried. | pest-plugin-browser | [pest-plugin-browser 3bcf496](https://github.com/pestphp/pest-plugin-browser/commit/3bcf4964067238533a45f60db95acc170e27a936), [pest-plugin-browser #269](https://github.com/pestphp/pest-plugin-browser/pull/269), [pest-plugin-browser #280](https://github.com/pestphp/pest-plugin-browser/pull/280), [pest-plugin-browser #249](https://github.com/pestphp/pest-plugin-browser/pull/249), [pest-plugin-browser #322](https://github.com/pestphp/pest-plugin-browser/pull/322), [pest-plugin-browser #276](https://github.com/pestphp/pest-plugin-browser/pull/276), [pest-plugin-browser #227](https://github.com/pestphp/pest-plugin-browser/pull/227), [pest-plugin-browser #302](https://github.com/pestphp/pest-plugin-browser/pull/302) |
| R2 | Each attempt of a retry has the time that is left, but at least 1 s and twice the time of the slowest attempt before it, so a call that takes more than 1 s still ends. 5.3.0 gives each attempt the time that is left, at least 1 ms (#276); 5.2.0 cuts each attempt at 1 s. | pest-plugin-browser | [pest-plugin-browser #276](https://github.com/pestphp/pest-plugin-browser/pull/276) |
| R3 | An attempt that fails resets the assertion count without a deprecation, as in 5.3.0. | pest-plugin-browser | [pest-plugin-browser #253](https://github.com/pestphp/pest-plugin-browser/pull/253) |
| R4 | A call that fails counts one assertion, as a PHPUnit assertion does, so Pest does not also report the test as risky, as in 5.3.0 (#298, #341). 5.2.0 counts none for a check that fails without `expect()`, such as `assertSee()`. | pest-plugin-browser | [pest-plugin-browser #298](https://github.com/pestphp/pest-plugin-browser/pull/298), [pest-plugin-browser #341](https://github.com/pestphp/pest-plugin-browser/pull/341) |
| R5 | `assertNoJavaScriptErrors()` fails on an uncaught error and on an unhandled rejection, and names each. As in 5.3.0, the page reports each error, rejection and `console.log()` to PHP through a binding (#317): an error before a navigation or a reload counts, and page code cannot empty the list; Pest #1899 reports that 5.0.1 does not fail even on an uncaught error it records. | pest-plugin-browser | [Pest #1899](https://github.com/pestphp/pest/issues/1899), [pest-plugin-browser #255](https://github.com/pestphp/pest-plugin-browser/pull/255), [pest-plugin-browser #317](https://github.com/pestphp/pest-plugin-browser/pull/317) |

On the calls that are retried:

- `fill()`, `type()`, `clear()`, `select()`, `check()`, `uncheck()`, `radio()`, `attach()` and
  `hover()` are retried, as in 4.3.1 and 5.3.0, also after the action fails, such as `check()` of
  an element that is not a checkbox. pest-plugin-browser #302 and #227 propose taking `fill()`
  and `type()` out of the retries.
- In this package, an attempt that timed out is not retried, where 5.3.0 makes one last attempt:
  the page may have run the call, and a retry would run it twice. Instead, each check in the wait of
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
| B4 | A browser that does not respond to a call to the browser itself within the timeout ends at once, and the next `visit()` starts a new one. When a call with `Playwright\Client::execute()` reaches the timeout that the test gave it, only the call fails, and the browser goes on. A browser that does not end within 5 s after `Browser.close` is killed. | Playwright | [Playwright #41900](https://github.com/microsoft/playwright/issues/41900), [Playwright #42068](https://github.com/microsoft/playwright/issues/42068), [Playwright #39753](https://github.com/microsoft/playwright/issues/39753) |
| B5 | While its browser runs, a test process runs no process besides the browser, the child processes of the browser and its watchdog (a `php` process); after the run, none stays. No Node server runs, so none can stay after the run, as one does under pest-plugin-browser 4.3.1 and 5.2.0 on Linux where `/bin/sh` is dash; 5.3.0 starts the server with `exec` through the shell (#254), but a `SIGTERM` to the run still leaves it running (Pest #1825). The app server runs in the test process, so it cannot outlive a `SIGTERM`. The text below the table says how the installer, which runs before each browser start, ends with the run. | pest-plugin-browser | [Pest #1754](https://github.com/pestphp/pest/issues/1754), [Pest #2019](https://github.com/pestphp/pest/issues/2019), [pest-plugin-browser #169](https://github.com/pestphp/pest-plugin-browser/pull/169), [pest-plugin-browser #254](https://github.com/pestphp/pest-plugin-browser/pull/254), [pest-plugin-browser #281](https://github.com/pestphp/pest-plugin-browser/pull/281), [pest-plugin-browser #304](https://github.com/pestphp/pest-plugin-browser/pull/304), [pest-plugin-browser #211](https://github.com/pestphp/pest-plugin-browser/pull/211), [Pest #1825](https://github.com/pestphp/pest/issues/1825) |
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
| C4 | A wait waits for its state, such as `networkidle`, from the events of the page, also in `waitForURL()` of `page()`; `waitForFunction()` calls its function at each animation frame of the page. 5.3.0 makes `Page::waitForFunction()` wait (#333); its `waitForEvent()` and `waitForURL()` still return at once, as in 5.2.0. | Playwright | [pest-plugin-browser #273](https://github.com/pestphp/pest-plugin-browser/pull/273), [pest-plugin-browser #256](https://github.com/pestphp/pest-plugin-browser/pull/256), [pest-plugin-browser #333](https://github.com/pestphp/pest-plugin-browser/pull/333) |
| C5 | A call or a wait fails at once, without spinning, when the browser ends or the pipe closes. 5.3.0 fails a call when the connection to the Node server closes, and connects again for the next test (#319). | Playwright | [pest-plugin-browser #277](https://github.com/pestphp/pest-plugin-browser/pull/277), [pest-plugin-browser #282](https://github.com/pestphp/pest-plugin-browser/pull/282), [pest-plugin-browser #319](https://github.com/pestphp/pest-plugin-browser/pull/319), [Playwright #43200](https://github.com/microsoft/playwright/issues/43200) |
| C6 | A call that gets no response fails at its timeout and names the page. | Playwright | [pest-plugin-browser #301](https://github.com/pestphp/pest-plugin-browser/pull/301), [Pest #1855](https://github.com/pestphp/pest/issues/1855) |
| C7 | One browser serves the tests of a worker, with a new context for each page; the context closes after the test. The script in each page carries no axe-core; `assertNoAccessibilityIssues()` loads it, as in 5.3.0. | Playwright | [pest-plugin-browser #290](https://github.com/pestphp/pest-plugin-browser/pull/290), [Pest #1480](https://github.com/pestphp/pest/issues/1480), [Playwright #6319](https://github.com/microsoft/playwright/issues/6319) |
| C8 | The error of a browser that cannot start names its binary and its exit code. Installing on other platforms, such as Linux arm64, belongs to `sorge-it/cdp-browser-installer`; on Alpine Linux, the package runs the system's Chromium ([requirements](#requirements)). | Playwright | [Pest #1563](https://github.com/pestphp/pest/issues/1563), [Playwright #9199](https://github.com/microsoft/playwright/issues/9199), [Playwright #43998](https://github.com/microsoft/playwright/issues/43998) |

### Selectors, actions and screenshots

The [rules for tests](#rules-for-tests) say how `Webpage` reads a selector. Only a Playwright
selector is strict: two matches fail it. These methods of `Webpage` take several matches:

- `assertPresent()`, `assertNotPresent()`, `assertCount()` and `assertDontSeeLink()` count every
  match.
- `assertSeeIn()` and `assertDontSeeIn()` look inside every match.
- `assertFocused()` and `assertNotFocused()` look at every match, as `evaluateAll()` of the
  original does.
- `assertRadioNotSelected()` without a value reads each radio of the group.

Each selector engine of Playwright behaves here as in Playwright. CSS that Playwright's CSS parser
does not take, such as a combinator at the end or a pseudo-element, fails with a `SyntaxError` in the
browser's wording, such as `'a >' is not a valid selector.` `Support\Selector` has each public method
of the releases in the API locks and gives the same strings.

`chrome-headless-shell` runs a cross-site frame in the process of the page. Under site isolation,
as in Chrome by default or with `--site-per-process`, the device scale factor goes to the page
only, as in Playwright, and some builds of Chrome then lay out such a frame at a smaller size under
the factor 2 of the default device. Pass `['deviceScaleFactor' => 1]` to `visit()` for the layout
of the frame at its size.

A snapshot of 5.3.0 holds here, and one of this package holds in 5.3.0. The comparison runs in PHP
with `ext-zlib` and reads each kind of PNG as pngjs does, with its messages, except those that
[differences on purpose](#differences-on-purpose) names. A comparison that would not fit into the
`memory_limit` fails before the decode and names the limit; it takes about 40 bytes for each pixel
of a screenshot of Chrome.

A comparison that fails with a diff writes a diff view at
`tests/Browser/Screenshots/ImageDiffView/<snapshot>.html`, and the message names the file:
`The diff has been saved to [Tests/Browser/Screenshots/ImageDiffView/….html].` A view that cannot
be written leaves the failure of the comparison, with the reason. With `--diff`,
`pest()->browser()->diff()` or `assertScreenshotMatches(openDiff: true)`, the package opens the view
with `open` on macOS or `xdg-open` elsewhere; `openDiff: false` keeps it closed, and a missing
program fails nothing.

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
  with the port of the server. The original accepts any `Host` header. For a server of your own,
  given to [`httpServer()`](#app-server), the package checks no `Host` header; check it in that
  server.
- **No DevTools port.** The browser speaks CDP only over its pipe to the test process, so no other
  process can drive it. Its user data directory has the mode `0700`, and the package removes it when
  the browser ends. When Chromium with a window fails to start, such as without an X server, an empty
  directory can stay. Each browser start also removes every `cdp-browser-*` directory next to
  its own whose lock is free, but only a real directory of the same user with a real lock file.
  The browser, the installer with its tools and their watchdogs inherit no open socket of the test
  process, and no open file while the process has enough free descriptors; with too few, they
  inherit open files, but no socket.
  They run as the same user, so they can open each file that the test process can open.

## Requirements

- PHP 8.4 or later, with `ext-fileinfo`, `ext-openssl`, `ext-posix`, `ext-sockets`, `ext-zlib` and
  `proc_open()`.
- Pest 4 (4.4 or later) or Pest 5. The package replaces pest-plugin-browser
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
  it, `visit()` takes a full URL, or a path on a server of your own, given to
  [`httpServer()`](#app-server). The suite runs with the lowest and the newest Laravel versions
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
Playwright (Apache-2.0), from its copies of pixelmatch (ISC) and of the fake timers of Christian
Johansen (BSD-3-Clause), from pngjs 7.0.0 (MIT), from mime 4.1.0 (MIT) and from axe-core 4.10.3
(MPL-2.0, with parts under MIT and ISC).
[`THIRD-PARTY-NOTICES.md`](THIRD-PARTY-NOTICES.md) lists each of these files with its origin and
copyright; [`LICENSES/`](LICENSES) holds the texts of the licenses, and [`NOTICE`](NOTICE)
Playwright's notice. Each file with code from Playwright, pixelmatch, the fake timers, pngjs
or mime starts with SPDX tags.
`resources/js/axe.min.js` is the file of axe-core, unchanged, with its notice; its source code is
[dequelabs/axe-core](https://github.com/dequelabs/axe-core/tree/v4.10.3) at tag `v4.10.3`. For the
package as a whole, `composer.json` declares
`(MIT AND Apache-2.0 AND MPL-2.0 AND ISC AND BSD-3-Clause)`.

### Trademarks

Chrome™ and Chromium™ are trademarks of Google LLC. This project names them only to identify
these browsers. This project is not affiliated with, endorsed by or sponsored by Google,
Microsoft (which makes Playwright) or the Pest project.

## About the author

**Stefan Sorge** is a PHP expert, builder and agentic engineer. He has written PHP for more than 25
years and has built software for over 40 startups. His tools are made for Agentic DX: a developer
and a coding agent read the same output and act on it the same way.

PHP packages:

- [pest-plugin-browser-cdp](https://github.com/sorge-it/pest-plugin-browser-cdp): Pest browser tests
  without Node or Playwright; PHP drives Chrome over the Chrome DevTools Protocol, with the API of
  pest-plugin-browser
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
