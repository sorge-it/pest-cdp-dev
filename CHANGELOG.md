# Changelog

## Unreleased

- `select()`, `check()`, `uncheck()`, `radio()`, `clear()`, `append()`, `typeSlowly()`,
  `attach()` and `submit()` act on a form as in pest-plugin-browser 5.3.0, with the checks and the
  messages of Playwright. [Selectors, actions and screenshots](https://github.com/sorge-it/pest-plugin-browser-cdp#selectors-actions-and-screenshots)
  describes each.
- `keys()` takes each key of the US layout of Playwright by its character or its name, such as
  `@`, `.` or `F1`, and refuses a modifier, as
  [what it does not do yet](https://github.com/sorge-it/pest-plugin-browser-cdp#what-it-does-not-do-yet)
  says. `typeSlowly()` types each character of the US layout with its key.
- The package requires `ext-fileinfo`: `attach()` reads the MIME type of the file with it.

## 0.1.1 - 2026-12-11

- The README, CONTRIBUTING and the description in `composer.json` describe the package as it is
  meant to be. [What it does not do yet](https://github.com/sorge-it/pest-plugin-browser-cdp#what-it-does-not-do-yet)
  and the column State of [the API table](https://github.com/sorge-it/pest-plugin-browser-cdp#the-api-of-pest-plugin-browser)
  name what is missing.

## 0.1.0 - 2026-12-11

The first public release. pest-plugin-browser-cdp runs Pest browser tests without Node or
Playwright: PHP drives Chrome or Chromium over the Chrome DevTools Protocol. It replaces
pest-plugin-browser 4.x and 5.x below 5.4, on PHP 8.4 or later, with Pest 4.4 or later or Pest 5.
