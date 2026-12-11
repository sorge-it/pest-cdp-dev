# Changelog

## 0.1.0 - 2026-12-11

The first public release. pest-plugin-browser-cdp runs Pest browser tests without Node or
Playwright: PHP drives Chrome or Chromium over the Chrome DevTools Protocol. It replaces
pest-plugin-browser 4.x and 5.x below 5.4, on PHP 8.4 or later, with Pest 4.4 or later or Pest 5.

72 of the 210 methods of pest-plugin-browser 5.3.0 are built. Every other method throws a
`NotImplementedException` that names it; [the API of
pest-plugin-browser](https://github.com/sorge-it/pest-plugin-browser-cdp#the-api-of-pest-plugin-browser)
lists each method with its state. The package stays at 0.x until it has the features of
Playwright that pest-plugin-browser uses.
