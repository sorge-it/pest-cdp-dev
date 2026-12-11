# Security policy

## Supported versions

The latest release of 0.x. Fixes come only as a new release; an older release gets no fix.

## Reporting a vulnerability

Do not report a vulnerability in a pull request: pull requests are public. Report it privately
through a GitHub Security Advisory:
[Report a vulnerability](https://github.com/sorge-it/pest-plugin-browser-cdp/security/advisories/new).

Include a test that shows the problem, the platform, the output of `php -v` and
`composer show pestphp/pest`, and the browser: the version of `.chrome-version`, or the binary of
`CDP_BROWSER_CHROME`. If you have a fix, say so in the report; I will then open a private fork in
the advisory for it. There is no fixed response time.

The package starts a browser and, with Laravel, serves the app of the test to it. The README
states what it trusts: [Security](../README.md#security).
