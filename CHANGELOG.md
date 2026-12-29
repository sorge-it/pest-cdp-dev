# Changelog

## 1.2.0 - 2026-12-29

### Added

- A recorder that writes what you do in the page as a Pest test; see
  [record a test](https://github.com/sorge-it/pest-plugin-browser-cdp#record-a-test).
- `Playwright\Client::instance()->execute()` runs each method that the protocol of Playwright has for
  `Page`, `Frame`, `ElementHandle` and `BrowserContext`, such as `pdf`, `startJSCoverage`,
  `ariaSnapshot`, `cookies` and `newCDPSession`; the
  [README](https://github.com/sorge-it/pest-plugin-browser-cdp#methods-of-playwrightclient) lists
  them. With them come:
  - the events that a test asks for with a method such as `updateSubscription`,
    `setNetworkInterceptionPatterns` or `exposeBinding`, so that it can answer a dialog, a request, a
    WebSocket or a call of its own function
  - the methods of the objects in the events and the results, such as `saveAs` of a download and
    `evaluateExpression` of a worker
  - the matcher `to.match.aria` of `expect`, and the type `webp` and the comparator `ssim-cie94` of
    `expectScreenshot`
  - `guid()` of an `Element` and `frameGuid()` of a `Page`, which give ids for `execute()`, as `guid()`
    of a `Page`, a `Context` and a `JSHandle` does; these methods, `execute()` and
    `Execution::instance()->waitForExpectation()` are now public API
- The selector engine `aria-template=`, in each method that takes a selector.
- The option `recordVideo` of `visit()`, such as `['recordVideo' => ['dir' => 'videos']]`, and `record`
  of `screencastStart`: a video of the page.
- A `urlPattern` in the patterns of `setNetworkInterceptionPatterns` and of
  `setWebSocketInterceptionPatterns`: the components of a `URLPattern`.

### Changed

- `Playwright\Client::instance()->execute()` gives the events of the page before the answer, so the
  answer is the last message. The first call turns on the network events of the browser until the
  context closes, which costs CPU time.
- The package requires `ext-openssl`. The WebAuthn credentials of `storageState` answer as in
  Playwright: PHP signs, so they also work in an iframe without
  `allow="publickey-credentials-get"` and with any `rpId`.
- A trace also has the messages of the browser itself, such as a request that failed, and the console
  and the errors of a dedicated worker.

### Fixed

- A page that opens a window, such as with `window.open()`, and that window no longer hang until the
  timeout.
- A click, a hover and a drag scroll to an element only once it has stopped moving, as in Playwright.
  Before, they scrolled the page again and again during an animation, so a page that reacts to a
  scroll could undo the action before.
- A click, a hover, a tap or a drag in an iframe of another site that has just come into view reaches
  the iframe. Chrome sometimes gave its events to the page around it, so the click was lost.
- A script of `Context::addInitScript()` runs in a function of its own, as in Playwright, so a
  variable that it declares is not a global of the page. If the page reads one, set it on `window`.
- A trace shows an array in the console with its items, such as `[1, 2]`, a number as JavaScript
  writes it, such as `1e+21`, and the error of a class with a `name` of its own under that name.
- A `setOffline()` that fails puts the network of each page back as it was.
- `consoleLogs()` and `javaScriptErrors()` also have what a new page reports before its first
  navigation.

## 1.1.1 - 2026-12-27

### Fixed

- Actions of a locator, and of the methods of `visit()` that use one:
  - An action or a wait goes on when the page navigates during its check, or removes the iframe of the
    element. It failed at once with an error of the browser.
  - A click on a button in a shadow root also counts when it hits an element that a `<slot>` shows
    there. It failed with `… receives the click instead`.
  - `check()` and `uncheck()` read the state of the box that they clicked, also when the selector
    matches another one after the click, such as `input:checked`, and have one timeout for all steps.
  - `click()`, `check()`, `fill()` and `selectOption()` wait while the element is `inert`. A fill could
    type into the field that had the focus.
  - `selectOption()` also takes a label whose white space differs, such as a non-breaking space.
  - `fill()` leaves a value that a date or a range does not take to the browser, as Playwright does. It
    failed with `Malformed value`.
  - A picture of an element in a scaled or rotated iframe of the same site has the size that the page
    shows.
- `page()`, its contexts and its handles:
  - `evaluate()` and `script()` give an array or an object on a page with a global such as
    `var URL`, and a date, a regular expression or a typed array of an iframe as one of the page.
  - An init script and a binding also run in the empty document that a page opens with, so
    `setContent()` after `newPage()` has them.
  - The option `referer` arrives whole, also at another site.
  - `goto()` to an anchor of the same page waits for `waitUntil` when the page has not reached it.
  - `goto()` to a download names it: `Download is starting at …`.
  - `waitForLoadState()` takes `commit` and `networkidle0`.
  - A context with a user agent sends the client hints that fit it, such as `Sec-CH-UA-Platform`, and a
    phone has a `screen.orientation` that fits its screen.
  - The options of a context, and `addCookies()`, take an object, a `JsonSerializable` and a backed
    enum, as `json_encode()` of 5.3.0 does.
  - A timeout below 0 runs out at once; it was one day, as 0 is.
  - A call with a timeout of a few milliseconds does not end the browser when it is busy.
  - `newPage()` and `addCookies()` of a closed context fail with the message of Playwright.
  - A picture of a page with `noDefaultViewport` has the size of the window.
  - `dispose()` of a handle does not wait for the page, and `waitForElementState('stable')` passes for
    an element that the page removed.

## 1.1.0 - 2026-12-26

### Added

- Tests that call the internal classes of pest-plugin-browser for what its API does not have run here
  too, within the [scope](https://github.com/sorge-it/pest-plugin-browser-cdp#scope):
  - `Playwright\Client::instance()->execute()` with `mouseMove`, `mouseDown` and `mouseUp` on a page,
    and with `clockInstall` and `clockSetSystemTime` on a context, which set the time of its pages.
    Any other method throws a `NotImplementedException` that names it.
  - `Execution::instance()->waitForExpectation()`, which repeats an expectation of the test, such as
    one on `Http::fake()`, while the app answers the page.

### Fixed

- With site isolation, for an iframe of another site that is already open:
  - When it opens another document, the iframes of its document before are gone, as in Playwright. A
    call that runs in each frame waited for them until its timeout.
  - A script of `addInitScript()` also runs in its next document.

## 1.0.1 - 2026-12-26

### Fixed

- An action with the mouse or a tap finds its element where pest-plugin-browser finds it:
  - When a fixed bar covers the element, each new attempt scrolls the element to another place: the
    bottom, the centre and the top of the viewport. An element that was already in the viewport did
    not scroll, and the action failed with `… receives the click instead`.
  - An element that is in the viewport, but outside the visible part of a box that scrolls, such as
    a long list, scrolls into view in its box.
  - A click on an element in a button or a link also counts when another child of that button or
    link, such as an icon, gets it.

## 1.0.0 - 2026-12-23

The package has the API of pest-plugin-browser 5.3.0 within its
[scope](https://github.com/sorge-it/pest-plugin-browser-cdp#scope). The objects behind `page()` and
`Playwright::browser()` were internal in 0.2, as their classes are in 5.3.0; now each of their
methods that 5.3.0 also has is public API, so a test can call
`visit('/orders')->page()->getByRole('row')->first()->dblclick()`. Only these methods of the objects
are out of scope: `BrowserFactory::prelaunch()`, `Artifact::contents()`, and `keyDown()` and
`keyUp()` of an object other than a page.

To update from 0.2, run `composer require --dev sorge-it/pest-plugin-browser-cdp:^1.0`: the
constraint `^0.2` does not allow this release.

### Added

- The methods and classes behind `page()` and `Playwright::browser()`, as in pest-plugin-browser
  5.3.0, such as:
  - `Page`: `getByRole()` and the other `getBy…()` methods, `querySelector()`, `querySelectorAll()`,
    `setContent()`, `textContent()`, `viewportSize()`, `keyDown()`, `keyUp()`, `evaluateHandle()`,
    `waitForSelector()`, `waitForFunction()`, `waitForURL()`, `close()` and `isClosed()`.
  - `Locator`: `locator()`, the `getBy…()` methods, `filter()`, `and()`, `or()`, `first()`, `last()`,
    `nth()`, `all()` and `frameLocator()`, the reads such as `allInnerTexts()`, `boundingBox()` and
    `isEditable()`, the actions such as `dblclick()`, `tap()`, `focus()` and `highlight()`,
    `screenshot()`, and the waits `waitFor()`, `waitForState()` and `waitForElementState()`.
  - The new classes `Element` and `JSHandle`.
  - `BrowserFactory::launch()` and the new class `Playwright\Browser` that it returns,
    `Context::browser()`, `exposeBinding()` and `isClosed()`, and `Tracing::isRecording()`.
- `BrowserAlreadyClosedException`, which `Browser::newContext()` throws after the end of its browser.
- [Differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  names where these methods differ from 5.3.0. For example, `waitForURL()` waits until the page is
  at the URL and has loaded, or fails, at the latest at the timeout; in 5.3.0 it returns at once.

### Changed

- The existing methods of `Page`, `Locator`, `Context` and `Tracing` now have the parameters and
  return types of 5.3.0, such as the `$options` of `Locator::click()` and `fill()`, the `$arg` of
  `Page::evaluate()`, and the object with the `guid` that `Locator::contentFrame()` returns.
- `withinFrame()` enters only an `iframe` or a `frame`, as in 5.3.0: the one of its selector, or the
  one `iframe` in that element. It fails for an element with several, such as `body`, where 0.2
  could take the first one, and for an `object`, an `embed` or `html`.
- `waitForText()` of a page and `querySelector()` of `page()` are deprecated, as in 5.3.0: a call
  reports a deprecation of PHP. Use `assertSee()` and `locator()`.
- `goto()` of `page()` resolves a relative URL against the option `baseURL` of `visit()`. Without
  that option, it adds `http://` to a URL that starts with `localhost` or `127.0.0.1`. Both are as in
  Playwright.
- `screenshot()` and `assertScreenshotMatches()` also stop the animations in open shadow roots and
  those that start while the screenshot is taken, as in Playwright. A snapshot of a page with such an
  animation can differ.
- The message of `keys()` for a name that is not a key also names `press()` of a locator.

### Fixed

- An action such as `click()` on an endlessly spinning icon inside a button no longer waits until the
  timeout: the button must be stable, not the icon.
- For an `option` or an `optgroup` inside a `label`, `assertEnabled()`, `assertDisabled()` and the
  other state checks read the element itself, not the field of the label, as in Playwright.
- `screenshot()` and `assertScreenshotMatches()` no longer fail on a page with an animation whose
  `playbackRate` is 0.
- A screenshot beyond the viewport no longer turns off touch emulation.

## 0.2.2 - 2026-12-21

### Added

- `pest()->browser()->httpServer()`, as in pest-plugin-browser 5.3.0: a server of your own in
  place of the app server, so a test of an app other than Laravel opens its paths with `visit()`.
  The server runs in a process of its own, or in the test process on `sorge-it/http-server` with
  the new contract `SorgeIt\PestPluginBrowserCdp\Contracts\InProcessServer`. A server in the test
  process stops after each test, as the app server does; 5.3.0 keeps it until the run ends. See
  [app server](https://github.com/sorge-it/pest-plugin-browser-cdp#app-server), which names when
  the package calls each method of `HttpServer`.
- The table of [error messages](https://github.com/sorge-it/pest-plugin-browser-cdp#error-messages)
  names the `LogicException` of a late call of `httpServer()`, and the timeout of a server in the
  test process without `InProcessServer`.

### Changed

- `Pest\Browser\Contracts\HttpServer` has the methods and signatures of 5.3.0 and is public, as in
  that release, so a server written for 5.3.0 loads: `rewrite()` takes no host, and the contract
  has no `allowHost()`.

## 0.2.1 - 2026-12-20

### Changed

- The README is shorter, still in one file. It describes the behavior of the API where it differs
  from pest-plugin-browser 5.3.0 or Playwright, and the settings that a test needs. No heading
  changes its name or its anchor; these parts are removed, shortened or moved:
  - [Page context](https://github.com/sorge-it/pest-plugin-browser-cdp#page-context) no longer
    describes each setting and option of a page; it names those that differ.
  - [Livewire](https://github.com/sorge-it/pest-plugin-browser-cdp#livewire) keeps which versions
    of livewire/livewire run here.
  - [Configuration](https://github.com/sorge-it/pest-plugin-browser-cdp#configuration) no longer
    lists what a trace holds.
  - [pest-plugin-browser API](https://github.com/sorge-it/pest-plugin-browser-cdp#pest-plugin-browser-api)
    has no table of methods. It names the classes of the API and the API locks, and the three
    methods out of [scope](https://github.com/sorge-it/pest-plugin-browser-cdp#scope).
  - [Selectors, actions and screenshots](https://github.com/sorge-it/pest-plugin-browser-cdp#selectors-actions-and-screenshots)
    no longer describes each method; it keeps the selector engines, which methods take several
    matches, the frames and the screenshot comparison.
  - [Differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
    takes the messages and the load state before a check from
    [Selectors, actions and screenshots](https://github.com/sorge-it/pest-plugin-browser-cdp#selectors-actions-and-screenshots),
    and names the `BadMethodCallException` for a method that the API does not have.
  - [Why this exists](https://github.com/sorge-it/pest-plugin-browser-cdp#why-this-exists) explains
    the known problems in a few sentences; the rule tables name each.
  - [Classes and aliases](https://github.com/sorge-it/pest-plugin-browser-cdp#classes-and-aliases)
    has no table of the internal classes and no longer names the filter of browser tests.
  - [Measurements](https://github.com/sorge-it/pest-plugin-browser-cdp#measurements) drops the
    runs of a private app, and the split of the medians between Chrome, Node and PHP, which
    `demo/output/measure.txt` holds.
  - The
    [comparison](https://github.com/sorge-it/pest-plugin-browser-cdp#comparison-with-pest-plugin-browser-and-laravel-dusk)
    drops the rows of the demo, which the measurements show.
  - The running text of the README drops the versions of Playwright, Node and Chrome that change
    with an update, and the system of the measurements. Measurements points
    to `demo/output/measure.txt` for them, and [How it works](https://github.com/sorge-it/pest-plugin-browser-cdp#how-it-works)
    to `THIRD-PARTY-NOTICES.md` for the releases of Playwright that the package ports.
- The description in `composer.json` is shorter than 300 characters, so Packagist shows it whole.
- `Enums\City` no longer carries `@internal`, as in pest-plugin-browser 5.3.0.

### Fixed

- The README gives the reason why an attempt that timed out is not retried. It names that 5.3.0
  never runs the wait for the load state of `assertNoAccessibilityIssues()` and `waitForKey()`, and
  where the steps of a trace differ from 5.3.0.

## 0.2.0 - 2026-12-20

### Changed

- Every method of the
  [pest-plugin-browser API](https://github.com/sorge-it/pest-plugin-browser-cdp#pest-plugin-browser-api)
  is built, or out of [scope](https://github.com/sorge-it/pest-plugin-browser-cdp#scope).
- A click, such as `click()`, `press()` or `submit()`, and each key of `keys()` wait within their
  timeout until a navigation of the page that they started has committed, as in Playwright
  1.65.1. So `assertDatabaseHas()` right after a form post finds its row.
  `noWaitAfter: true` skips the wait of a click.
- Each option of `visit()` is built or out of
  [scope](https://github.com/sorge-it/pest-plugin-browser-cdp#scope). An option out of scope, such
  as `recordVideo`, throws a `NotImplementedException` that names it and links
  [scope](https://github.com/sorge-it/pest-plugin-browser-cdp#scope).
- The options of `visit()` go to the context and to the navigation as in pest-plugin-browser
  5.3.0, through the Playwright 1.65.1 validator: a key that it does not know is dropped, also
  in `navigate()`, and a wrong value fails with its message, such as
  `colorScheme: expected one of (dark|light|no-preference|no-override)`. The message
  ``The option `…` of `visit()` takes …`` is gone.
- The title and six headings of the README have new names, and a link to an old name opens the
  top of the README: the title is now "Pest browser tests without Node or Playwright", "The flags
  of the browser" is now
  [Browser flags](https://github.com/sorge-it/pest-plugin-browser-cdp#browser-flags),
  "The app server" is [App server](https://github.com/sorge-it/pest-plugin-browser-cdp#app-server),
  "The browser process" is
  [Browser process](https://github.com/sorge-it/pest-plugin-browser-cdp#browser-process), "The
  connection to the browser" is
  [Browser connection](https://github.com/sorge-it/pest-plugin-browser-cdp#browser-connection),
  "The API of pest-plugin-browser" is
  [pest-plugin-browser API](https://github.com/sorge-it/pest-plugin-browser-cdp#pest-plugin-browser-api),
  and "`Minimal`" is
  [`Minimal` profile flags](https://github.com/sorge-it/pest-plugin-browser-cdp#minimal-profile-flags).
  [Page context](https://github.com/sorge-it/pest-plugin-browser-cdp#page-context),
  [Livewire](https://github.com/sorge-it/pest-plugin-browser-cdp#livewire) and
  [Limits](https://github.com/sorge-it/pest-plugin-browser-cdp#limits) are new.
- Three messages are reworded: "The installer of the browser did not start." is now "The browser
  installer did not start.", "The installer of the browser ended …" is now "The browser installer
  ended …", in each of its three forms, and "The watchdog of the browser could not be started." is
  now "The browser watchdog could not be started."
- `Execution` and the exceptions of the Node server of pest-plugin-browser are out of
  [scope](https://github.com/sorge-it/pest-plugin-browser-cdp#scope): a test that loads one fails
  with `Class … not found`.

### Added

- `select()`, `check()`, `uncheck()`, `radio()`, `clear()`, `append()`, `typeSlowly()`,
  `attach()` and `submit()` act on a form as in pest-plugin-browser 5.3.0, with Playwright's checks
  and messages.
- `keys()` takes each key of Playwright's US layout by its character, its name or its code,
  such as `@`, `F1` or `KeyA`, with the modifiers before a `+`, such as `Shift+Tab` or
  `ControlOrMeta+A`, as in Playwright. `typeSlowly()` types each character of the US layout with
  its key.
- The package requires `ext-fileinfo`: `attach()` reads the MIME type of the file with it.
- `value()`, `text()` and `attribute()` read an element, and `assertValue()`,
  `assertValueIsNot()`, `assertChecked()`, `assertNotChecked()`, `assertIndeterminate()`,
  `assertSelected()`, `assertNotSelected()`, `assertRadioSelected()`, `assertRadioNotSelected()`,
  `assertEnabled()`, `assertDisabled()`, `assertButtonEnabled()`, `assertButtonDisabled()`,
  `assertFocused()` and `assertNotFocused()` assert its value or its state, as in
  pest-plugin-browser 5.3.0, with its messages and Playwright's semantics.
  [Differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  names where `assertIndeterminate()` and `assertRadioNotSelected()` differ from 5.3.0.
- An element is disabled as in Playwright: `aria-disabled` counts for an element whose role takes
  it, and the nearest one of `true` or `false` decides, also across a shadow root. Each action
  that waits for an enabled element uses this state, and a click waits until the field of a label,
  or the button around an element, is enabled.
- `assertAttribute()` and `assertAttributeMissing()` guess the `id`, the `name` or the text again
  at each check of their wait, as `value()` does.
- `assertDontSeeIn()`, `assertSeeAnythingIn()`, `assertSeeNothingIn()`, `assertSeeLink()`,
  `assertDontSeeLink()`, `assertCount()`, `assertNotPresent()`, `assertSourceHas()`,
  `assertSourceMissing()`, `assertSourceInHas()`, `assertSourceInMissing()`,
  `assertAttributeContains()`, `assertAttributeDoesntContain()`, `assertAriaAttribute()`,
  `assertDataAttribute()` and `assertScript()` assert the content of the page or of an element, as
  in pest-plugin-browser 5.3.0, with its messages and Playwright's semantics.
  [Differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  names where `assertCount()` and `assertScript()` differ from 5.3.0.
- Each Playwright 1.65.1 selector engine finds elements as in Playwright: Playwright's
  pseudo-classes in CSS, such as `:has-text()`, `:visible` and `:near()`, `xpath=`, `text=`, `id=`,
  `data-testid=`, `role=` with the accessible name and the states, and the engines that
  `Support\Selector` writes, such as `internal:label=` and `internal:role=`, with `>>`, `nth=`,
  `visible=` and `*` at any place of a chain. A selector that Playwright does not parse fails with
  its message: a method that runs once, such as `click()`, at once, and any other method of the
  page after the timeout, as the original does. `aria-template=` is out of
  [scope](https://github.com/sorge-it/pest-plugin-browser-cdp#scope).
- `fill()` and the read of a checked state take the implicit role of an element, such as the
  `columnheader` role of a `th`, for `aria-readonly` and `aria-checked`, as Playwright does.
- `assertUrlIs()`, `assertPathBeginsWith()`, `assertPathContains()`, `assertPathEndsWith()`,
  `assertPathIsNot()`, `assertSchemeIs()`, `assertSchemeIsNot()`, `assertHostIs()`,
  `assertHostIsNot()`, `assertPortIs()`, `assertPortIsNot()`, `assertFragmentIs()`,
  `assertFragmentIsNot()`, `assertFragmentBeginsWith()`, `assertQueryStringHas()`,
  `assertQueryStringMissing()`, `assertRoute()`, `assertTitle()` and `assertTitleContains()` assert
  the URL and the title of the page, as in pest-plugin-browser 5.3.0, with its messages, and each
  is repeated until it holds.
- `back()` and `forward()` go through the history of the page as `goBack()` and `goForward()` of
  Playwright do: to another document, they wait for its `load` event, also when an `iframe` in it
  has its document first, and at the start or the end of the history they stay on the page. After a
  step to another document, or a step that reached the browser and ran out of time, the error of the
  app that the previous document left is dropped, as
  [A3](https://github.com/sorge-it/pest-plugin-browser-cdp#app-server) says.
- `click()` and `press()` take Playwright's click options that 5.3.0 passes on, such as
  `['button' => 'right']`, and a wrong value fails with the message that Playwright's validator
  gives.
  `rightClick()`, `drag()`, `withKeyDown()`, `pressAndWaitFor()`, `waitForKey()` and `wait()`
  without seconds work as in pest-plugin-browser 5.3.0, with the mouse and the keyboard of
  Playwright: `drag()` gets HTML drag events from Chrome, and the waits for a key let the app
  answer the page.
- `withinFrame()` runs its callback in the frame of an `iframe`, same-site or cross-site, as in
  pest-plugin-browser 5.3.0. A click and a drag reach an element at its point on the page; the
  keys go to the focused element of the frame. Each frame keeps its own JavaScript errors
  and console logs, as in 5.3.0. A cross-site frame goes offline with the page. The calls of
  the tab, such as `screenshot()` and `withKeyDown()`, work in the callback, as
  [differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  says. A selector takes `internal:control=enter-frame` and `internal:control=any-frame`, as in
  Playwright 1.65.1.
- `withCookie()` and `withCookies()` set cookies before the page opens, so the first request sends
  them, with Playwright's cookie fields, checks and messages.
- `withHost()` and the option `host` of `visit()` open a path on another host with the port of the
  app server. The app sees that host in the request, in `Route::domain()` and in the URLs of
  `route()`, `url()` and `asset()`, as [A10](https://github.com/sorge-it/pest-plugin-browser-cdp#app-server)
  says. The server answers that host only in the test that names it, and each other host with a
  421, as [security](https://github.com/sorge-it/pest-plugin-browser-cdp#security) says. A path of
  `navigate()` stays on the host, as
  [differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  says.
- `geolocation()` gives the page a position, and `from()` with its 13 cities, such as
  `from()->berlin()`, also its timezone and its locale, as in pest-plugin-browser 5.3.0. The
  options `geolocation` and `permissions` of `visit()` take Playwright's values and fail with
  its messages.
- `offline()` and `online()` take the pages of the context off the network and back, and the
  option `offline` of `visit()` opens a page without the network, as `setOffline()` of Playwright
  does.
- `visit()` takes a list of URLs, as in pest-plugin-browser 5.3.0: a call goes to each page, and
  `[$first, $second] = visit([...])`, `foreach` and `$pages[1]` give one page, and `count()` their
  number.
- `screen`, `forcedColors`, `contrast`, `javaScriptEnabled`, `bypassCSP`, `ignoreHTTPSErrors`,
  `serviceWorkers`, `acceptDownloads`, `selectorEngines`, `strictSelectors`,
  `testIdAttributeName`, `baseURL` and `noDefaultViewport` act as in Playwright 1.65.1;
  `bypassCSP` and `ignoreHTTPSErrors` also hold in a cross-site frame.
  `clientCertificates` and `recordVideo` are out of
  [scope](https://github.com/sorge-it/pest-plugin-browser-cdp#scope).
- `extraHTTPHeaders`, `httpCredentials`, `proxy` and `storageState` act as in Playwright 1.65.1,
  with their checks and messages. The proxy also takes the loopback, unless `bypass` names one of
  its hosts, as `shouldProxyLoopback()` of Playwright decides. `storageState` sets the cookies,
  `localStorage`, IndexedDB, OPFS and the WebAuthn credentials.
  [Differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  names how the WebAuthn credentials and the requests with credentials differ from Playwright. With
  `httpCredentials` or the credentials of `proxy`, a request of the page reaches the server when the
  test calls the browser again;
  [rules for tests](https://github.com/sorge-it/pest-plugin-browser-cdp#rules-for-tests)
  names the call to make before a check of the server.
- A cross-site frame, a dedicated worker and a service worker get the state of the context, as in
  Playwright 1.65.1: offline, the extra headers and the HTTP authentication credentials, and a
  frame also the position, the emulation and the WebAuthn credentials of its page.
- A request for credentials that `httpCredentials` or `proxy` does not answer ends with the 401
  of the server or the 407 of the proxy with each build of Chrome.
  [Differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  names why.
- `assertNoConsoleLogs()`, `assertNoSmoke()`, `assertNoBrokenImages()` and
  `assertNoMissingImages()` check the page, as in pest-plugin-browser 5.3.0, with its
  messages: the console logs of the tab since `visit()`, also before a navigation, then its
  JavaScript errors, and each image that is broken after `load`. Each is repeated until it holds
  or the timeout has passed.
- `assertNoAccessibilityIssues()` checks the page and each frame inside it with axe-core 4.10.3, as
  in pest-plugin-browser 5.3.0, with its levels and its report. axe-core comes into the page with
  the assertion only. The package has `Pest\Browser\Enums\AccessibilityIssueLevel` and
  `Pest\Browser\Support\AccessibilityFormatter`, as 5.3.0 does. Unlike in 5.3.0, a cross-origin
  frame counts, and the report names an element in a shadow root;
  [differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  names why.
- The package holds `resources/js/axe.min.js` of axe-core 4.10.3, unchanged, under MPL-2.0, with
  parts under MIT and ISC; `composer.json` declares `(MIT AND Apache-2.0 AND MPL-2.0 AND ISC)`.
  [License](https://github.com/sorge-it/pest-plugin-browser-cdp#license) and
  [`THIRD-PARTY-NOTICES.md`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/THIRD-PARTY-NOTICES.md)
  name each.
- `screenshotElement()` saves a screenshot of one element as Playwright does with its defaults,
  which pest-plugin-browser 5.3.0 sends: once it is visible and stable, in device pixels, with the
  animations running. A selector without a match fails at once, as in 5.3.0, and the message names
  the selector.
- `assertScreenshotMatches()` prepares the page as pest-plugin-browser 5.3.0 does and stores the
  screenshot as a Pest snapshot. A screenshot whose bytes differ goes through the comparison of
  Playwright 1.65.1, with pixelmatch and the values of 5.3.0, and fails with Playwright's
  message. The comparison runs in PHP and reads each kind of PNG as pngjs 7.0.0 does.
- The package requires `ext-zlib`: the screenshot comparison inflates PNG files with it.
- Parts of the package come from pixelmatch (ISC), in the Playwright 1.65.1 copy, and from
  pngjs 7.0.0 (MIT).
  [`THIRD-PARTY-NOTICES.md`](https://github.com/sorge-it/pest-plugin-browser-cdp/blob/main/THIRD-PARTY-NOTICES.md)
  names each.
- An `assertScreenshotMatches()` that fails with a diff writes a diff view under
  `tests/Browser/Screenshots/ImageDiffView`, with the tabs `Diff` and `Slider`, and the message
  names it. 5.3.0 never writes it with Playwright 1.61 or later;
  [differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  names why it is written here.
- `--diff`, `pest()->browser()->diff()` and `assertScreenshotMatches(openDiff: true)` open the
  diff view with `open` or `xdg-open`, without a shell. As in pest-plugin-browser 5.3.0,
  `Playwright::setShouldDiffOnScreenshotAssertions()` and
  `Playwright::shouldShowDiffOnScreenshotAssertions()` set and read this.
  `--diff` or `diff()` with `--parallel` fails at the start with the
  `OptionNotSupportedInParallelException` of 5.3.0.
- `headed()`, `--headed` and `Playwright::headed()` start the browser with a window and the flags
  Playwright sets for `headless: false`; `Playwright::isHeadless()` follows. A window needs a Chrome
  that has one, set in `CDP_BROWSER_CHROME`: a start with `chrome-headless-shell` fails and names
  the variable, and a start on Linux without an X server fails with Playwright's message.
  Another failed start shows the end of the browser's error output after `Browser logs:`.
  [Configuration](https://github.com/sorge-it/pest-plugin-browser-cdp#configuration) shows how.
- `slowMo()`, `--slow-mo [ms]`, `Playwright::setSlowMo()` and `Playwright::slowMo()` let each
  action that Playwright slows down wait, also after a failure, as in pest-plugin-browser 5.3.0.
- `--debug`, `debug()` of `pest()->browser()`, `Playwright::setShouldDebugAssertions()` and
  `Playwright::shouldDebugAssertions()` give each browser test a window; a failed test with an
  open page names its failure and waits for a key, as 5.3.0 does. A test that calls `debug()` on
  its page runs alone and waits for a key; `dd()` prints the page, and `shell()` and `tinker()`
  open Pest's shell.
- `pest()->browser()->withHost()`, `Playwright::setHost()` and `Playwright::host()` open each path
  of the run on a host, unless the page names its own, and the app server answers it.
- `--browser chrome`, `Playwright::browser()`, `Playwright::setDefaultBrowserType()` and
  `Playwright::defaultBrowserType()` take Chrome with `Enums\BrowserType`, and refuse another
  browser with the `BrowserNotSupportedException` of 5.3.0. `--browser` reaches each worker of
  `--parallel`; `--headed`, `--debug` and `--slow-mo` other than `--slow-mo 0` fail with
  `--parallel` at the start with an `OptionNotSupportedInParallelException`, as in 5.3.0.
- `Playwright::hasContexts()` tells whether the test opened a page, and `Playwright::forget()` ends
  the browser of the worker;
  [differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  names why it ends here.
- `--trace`, `trace()` of `pest()->browser()`, `Playwright::setShouldTrace()`,
  `Playwright::shouldTrace()` and `Playwright::shouldOpenTraces()` record a Playwright 1.65.1 trace
  of each browser test, with the steps of the test, the calls to the browser, a screencast, the
  console and the PHP stacks. A failed test keeps its trace in `tests/Browser/Traces`, and its
  failure names the file and
  [trace.playwright.dev](https://trace.playwright.dev).
  After the run, the package opens that page, except in CI or with `trace(false)`; in CI, the GitHub
  Actions job summary lists each trace. When a trace fails to stop, the package still lists or opens
  the saved traces, and then fails with the error of the stop. `--trace` reaches each worker of
  `--parallel`. A trace keeps a DOM snapshot of each frame before and after each call and at the
  input of an action, as the flags of its method in Playwright 1.65.1 say, also of a cross-site
  frame. The snapshot at the input marks the element of the action, so the trace viewer
  highlights it. `trace.network` keeps each request of the page with its response and its body, and
  each WebSocket of the page with its sent and received frames. With
  `PLAYWRIGHT_TRACING_NO_WEBSOCKET_FRAMES` set, it keeps no frames, but still the time and the size
  of each WebSocket, as Playwright does. While a trace records, the `Network` domain is on in each
  session of its context.
  [Configuration](https://github.com/sorge-it/pest-plugin-browser-cdp#configuration)
  shows how, and
  [differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  names why the run opens no Node-based trace viewer and where the snapshots differ from
  Playwright's.
- `Livewire::test()` opens a Livewire component on a page of its own, and `assertSet()`,
  `assertNotSet()`, `assertSetStrict()` and `assertNotSetStrict()` of `TestableLivewire` assert a
  property of the component until the timeout, or until an app error under
  `withoutExceptionHandling()`, as in pest-plugin-browser 5.3.0. So `Livewire::visit()` of
  livewire/livewire 4.x runs here.
  [Differences on purpose](https://github.com/sorge-it/pest-plugin-browser-cdp#differences-on-purpose)
  names where the page of the component differs from 5.3.0.
- A test is a browser test when its first call of `visit(` follows whitespace, `(`, `,` or `:`, as
  in pest-plugin-browser 5.3.0, so a test with `expect(visit('/'))` is a browser test too.
- [Rules for tests](https://github.com/sorge-it/pest-plugin-browser-cdp#rules-for-tests) warns
  about reading, right after an action, a state that the page sets in a later frame or task, and
  shows an assertion that waits for it.

## 0.1.1 - 2026-12-11

- The README, CONTRIBUTING and the description in `composer.json` are reworded.

## 0.1.0 - 2026-12-11 (withdrawn)

The first public release, withdrawn the same day; 0.1.1 replaces it. pest-plugin-browser-cdp runs
Pest browser tests without Node or Playwright: PHP drives Chrome or Chromium over the Chrome
DevTools Protocol. It replaces pest-plugin-browser 4.x and 5.x below 5.4, on PHP 8.4 or later, with
Pest 4.4 or later, or Pest 5.
