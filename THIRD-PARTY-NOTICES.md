# Third-party notices

This package is MIT ([`LICENSE`](LICENSE)). Parts of it come from seven other projects. A file with
code from Playwright starts with SPDX tags: its copyright holders, `MIT AND Apache-2.0`, and what
changed. A file with code from pixelmatch, the fake timers, pngjs or mime starts with the same tags
and the license of its source. The file of axe-core is unchanged, with its own notice at the top. The texts of the
licenses are in [`LICENSES/`](LICENSES).

## pest-plugin-browser

- Origin: [pestphp/pest-plugin-browser](https://github.com/pestphp/pest-plugin-browser) at tag
  `v4.3.1` (commit `b6e76d3e4a2f81da9f050ec54be2a29b402287c4`), tag `v5.1.2` (commit
  `3425026b6563ca936cbdfabb9ac979355fab74c1`), tag `v5.2.0` (commit
  `2b5c7b51bceba3a04a5ca1c5e3f0bb236f544357`) and tag `v5.3.0` (commit
  `af81ac37a6b5fc8abc7985b2ffc7425715bcaf47`).
- License: MIT, see [`LICENSES/MIT.txt`](LICENSES/MIT.txt).
- Copyright notice, word for word: Copyright (c) Pest and contributors

| File | Part | Source |
|---|---|---|
| `src/Drivers/LaravelHttpServer.php` | The request to the app, its answer and its last error; from `v5.1.2`, the flush of the queued cookies before a request; from `v5.2.0`, the flush of the scoped instances after it; from `v5.3.0`, `app.url` and the origins of the URL generator at the host of each request, and the URL of a path on the host of `withHost()`, and `syncGeneratedUrls()` with the host of `Playwright::host()` | `src/Drivers/LaravelHttpServer.php` |
| `src/Drivers/FormBody.php` | From `v5.1.2`, the fields and files of a multipart body | `src/Drivers/LaravelHttpServer.php` |
| `src/Support/BrowserTestIdentifier.php` | Which test is a browser test; from `v5.3.0`, which test calls `debug()` | `src/Support/BrowserTestIdentifier.php` |
| `src/Filters/UsesBrowserTestCaseMethodFilter.php` | The mark of a browser test; from `v5.3.0`, the window and `only()` of a test that calls `debug()`, the window of `--debug`, and the cleanup of the traces | `src/Filters/UsesBrowserTestCaseMethodFilter.php` |
| `src/GlobalState.php` | The list of cleanables and their call | `src/GlobalState.php` |
| `src/Cleanables/Inertia.php` | All | `src/Cleanables/Inertia.php` |
| `src/Cleanables/Livewire.php` | All | `src/Cleanables/Livewire.php` |
| `src/Cleanables/Ziggy.php` | All | `src/Cleanables/Ziggy.php` |
| `src/Support/Selector.php` | The selectors and their strings | `src/Support/Selector.php` |
| `src/Enums/Device.php` | The context settings of each device | `src/Enums/Device.php` |
| `src/Enums/City.php` | From `v5.3.0`, all | `src/Enums/City.php` |
| `src/Enums/AccessibilityIssueLevel.php` | All | `src/Enums/AccessibilityIssueLevel.php` |
| `src/Support/AccessibilityFormatter.php` | The report of the violations and its lines | `src/Support/AccessibilityFormatter.php` |
| `src/Playwright/InitScript.php` | The script, without axe; from `v5.2.0`, the listener of rejected promises; from `v5.3.0`, the report of errors and logs through a binding | `src/Playwright/InitScript.php` |
| `src/Support/JavaScriptSerializer.php` | `parse()`; from `v5.3.0`, the types of `serializeValue()` | `src/Support/JavaScriptSerializer.php` |
| `src/Support/GuessLocator.php` | The order in which a selector is guessed, and its message | `src/Support/GuessLocator.php` |
| `src/Support/Url.php` | The URL of `visit()`; from `v5.3.0`, the host of the page in `Playwright::host()` while it opens, as `withTemporaryHost()` sets it | `src/Support/ComputeUrl.php`, `src/Api/PendingAwaitablePage.php` |
| `src/Support/Screenshot.php` | The directory and the names of the screenshots, and their cleanup | `src/Support/Screenshot.php` |
| `src/Exceptions/BrowserExpectationFailedException.php` | The texts of the message; from `v5.3.0`, no screenshot with `--debug`, and the path of the trace | `src/Exceptions/BrowserExpectationFailedException.php` |
| `src/Api/Webpage.php` | The assertions and their messages, also `assertNoSmoke()`, `assertNoConsoleLogs()`, `assertNoBrokenImages()` with its wait for `load`, `assertNoMissingImages()`, and `assertNoAccessibilityIssues()` with its waits, its levels, its filter and its message; the reads `value()`, `text()` and `attribute()`; the actions `click()`, `press()`, `fill()`, `type()`, `typeSlowly()` and the growth of its timeout, `append()`, `clear()`, `select()`, `radio()`, `check()`, `uncheck()`, `attach()`, `submit()`, `hover()` and `keys()`; `back()` and `forward()`; from `v5.3.0`, `offline()` and `online()`, the options of `click()` and `press()`, `rightClick()`, `pressAndWaitFor()`, `drag()`, `withKeyDown()`, `waitForKey()`, `wait()` without seconds, `withinFrame()` with its message, `screenshotElement()`, and `assertScreenshotMatches()` with its style, word for word, its waits before the picture, the name of its snapshot and `openDiff`, and `dd()`, `debug()`, `shell()` and `tinker()` | `src/Api/Concerns/InteractsWithFrames.php`, `src/Api/Concerns/InteractsWithScreen.php`, `src/Api/Concerns/MakesScreenshotAssertions.php`, `src/Api/Concerns/MakesElementAssertions.php`, `src/Api/Concerns/MakesConsoleAssertions.php`, `src/Api/Concerns/MakesUrlAssertions.php`, `src/Api/Concerns/InteractsWithElements.php`, `src/Api/Concerns/InteractsWithToolbar.php`, `src/Api/Concerns/InteractsWithTab.php`, `src/Api/Concerns/InteractsWithNetwork.php`, `src/Api/Webpage.php` |
| `src/Api/AwaitableWebpage.php` | The calls that are repeated; from `v5.3.0`, the group of each call in the trace | `src/Api/AwaitableWebpage.php` |
| `src/Support/Repeat.php` | The repetition of a failing call until the timeout | `src/Api/AwaitableWebpage.php`, `src/Execution.php` |
| `src/Api/Livewire.php` | From `v5.3.0`, `test()`: the name of an anonymous class, the route and the page of the component | `src/Api/Livewire.php` |
| `src/Api/TestableLivewire.php` | From `v5.3.0`, all: the calls that give the page back, and the assertions of a property with their script and their expectations | `src/Api/TestableLivewire.php`, `src/Execution.php` |
| `src/Support/PestPluginBrowser.php` | From `v5.3.0`, the calls that `AwaitableWebpage` makes once | `src/Api/AwaitableWebpage.php` |
| `src/Playwright/Locator.php` | From `v5.3.0`, each option of `selectOption()` as a value or a label, and the file of `setInputFiles()` as its content, name and MIME type, with the message of a file it cannot read; `isAnyChecked()`, which reads the radios of a group as `assertRadioNotSelected()` does; `frameLocator()`, which gives the `iframe` of the selector or the one in its element; the signatures of the reads, the actions and the waits of a locator, and the message for an element that is not there | `src/Playwright/Locator.php`, `src/Api/Concerns/MakesElementAssertions.php` |
| `src/Playwright/locator.js` | From `v5.3.0`, `anyChecked()`, which asks each match in turn as `assertRadioNotSelected()` does, and the expression of `assertFocused()` in the operation `focused` | `src/Api/Concerns/MakesElementAssertions.php` |
| `src/Api/PendingAwaitablePage.php` | The settings of a new page; from `v5.3.0`, `withCookie()`, `withCookies()` and the URL of a cookie without `url` and `domain`, `withHost()`, `geolocation()` and `from()`, and the host of `Playwright::host()` for a path, and the start of the trace | `src/Api/PendingAwaitablePage.php` |
| `src/Api/From.php` | From `v5.3.0`, the cities and the settings of each | `src/Api/From.php` |
| `src/Api/ArrayablePendingAwaitablePage.php` | From `v5.3.0`, all, with its message | `src/Api/ArrayablePendingAwaitablePage.php` |
| `src/Browsable.php` | From `v5.3.0`, `visit()` with a list of URLs | `src/Browsable.php` |
| `src/Playwright/Page.php` | `unstrict()` and the expression of `brokenImages()`; from `v5.3.0`, the prompt of `waitForKey()` and its read of STDIN, `injectAxe()`, the run of axe with the timeout, but at least 5000 ms, `screenshotElement()` with its message for no match, and `expectScreenshot()` after `toMatchSnapshot()` with the options of the comparison and its timeout of 30000 ms, and `createImageDiffView()`: the diff view named after the snapshot, and its opening; the text of the deprecation of `querySelector()` | `src/Playwright/Page.php`, `src/Execution.php`, `src/Api/Concerns/MakesConsoleAssertions.php` |
| `src/Playwright/ClickOptions.php` | From `v5.3.0`, the timeout of a click as a whole number of milliseconds, and the selector and the strictness of the options in place of those of the locator | `src/Playwright/Client.php`, `src/Playwright/Locator.php` |
| `src/Playwright/Browser.php` | From `v5.3.0`, the methods and the message of a closed browser | `src/Playwright/Browser.php` |
| `src/Playwright/Element.php` | From `v5.3.0`, the methods and their results | `src/Playwright/Element.php` |
| `src/Playwright/JSHandle.php` | From `v5.3.0`, the methods and their results | `src/Playwright/JSHandle.php` |
| `src/Support/ImageDiffView.php` | From `v5.3.0`, the page of `generate()`: its title, the tabs `Diff` and `Slider`, and the pictures in base64 | `src/Support/ImageDiffView.php` |
| `src/Support/Shell.php` | From `v5.3.0`, `open()` with `open` on macOS and `xdg-open` elsewhere | `src/Support/Shell.php` |
| `src/Exceptions/BrowserAlreadyClosedException.php` | From `v5.3.0`, all | `src/Exceptions/BrowserAlreadyClosedException.php` |
| `src/Exceptions/OptionNotSupportedInParallelException.php` | From `v5.3.0`, all | `src/Exceptions/OptionNotSupportedInParallelException.php` |
| `src/Plugin.php` | From `v5.3.0`, the options `--headed`, `--diff`, `--debug`, `--trace`, `--browser` and `--slow-mo` in their order, with their messages, their checks with `--parallel` and their messages, the options for the workers, the lines of a failed test with `--debug`, the stop of the traces after each test and their report at the end of the run | `src/Plugin.php`, `src/Execution.php` |
| `src/Configuration.php` | From `v5.3.0`, `diff()`, `headed()`, `slowMo()` with its default, `debug()`, `withHost()`, `trace()` and `httpServer()` | `src/Configuration.php` |
| `src/ServerManager.php` | From `v5.3.0`, `setHttpServerFactory()` with its message, `hasHttp()`, and the server of the factory in place of the default one | `src/ServerManager.php` |
| `src/Contracts/HttpServer.php` | From `v5.3.0`, the methods and their signatures; the contract without `@internal` | `src/Contracts/HttpServer.php` |
| `src/Playwright/Playwright.php` | From `v5.3.0`, `setShouldDiffOnScreenshotAssertions()` and `shouldShowDiffOnScreenshotAssertions()`, and `browser()`, `forget()`, `headed()`, `isHeadless()`, `setSlowMo()`, `slowMo()`, `setHost()`, `host()`, `setShouldDebugAssertions()`, `shouldDebugAssertions()`, `hasContexts()`, `setDefaultBrowserType()`, `defaultBrowserType()`, `setShouldTrace()`, `shouldTrace()` and `shouldOpenTraces()` with their defaults | `src/Playwright/Playwright.php` |
| `src/Playwright/BrowserFactory.php` | From `v5.3.0`, `close()`, `hasContexts()` and `reset()` of the browser | `src/Playwright/BrowserFactory.php` |
| `src/Enums/BrowserType.php` | From `v5.3.0`, all | `src/Enums/BrowserType.php` |
| `src/Exceptions/BrowserNotSupportedException.php` | From `v5.3.0`, all, with the message of a browser that is not supported | `src/Exceptions/BrowserNotSupportedException.php`, `src/Plugin.php` |
| `src/Support/Step.php` | From `v5.3.0`, all: the title of a step with its arguments | `src/Support/Step.php` |
| `src/Support/Trace.php` | From `v5.3.0`, the directory and the names of the traces, their order, the stacks of PHP with their sources in the archive, and their cleanup | `src/Support/Trace.php` |
| `src/Support/TraceReporter.php` | From `v5.3.0`, the report at the end of the run: the summary of GitHub Actions with its heading and its list, and the lines of the traces that open | `src/Support/TraceReporter.php` |
| `src/Playwright/Tracing.php` | From `v5.3.0`, the start of a trace named after the test, `stopAll()`, which saves the trace of a failed test, the groups of the steps with the file and the line of the test, and the stacks of PHP of each call | `src/Playwright/Tracing.php` |

## Playwright

- Origin: [microsoft/playwright](https://github.com/microsoft/playwright) at tag `v1.60.0` (commit
  `87bb9ddbd78f329df18c2b24847bc9409240cd07`) and tag `v1.65.1` (commit
  `bbd948344ea9a60bf1e6f125c02ca99b2b51593b`).
- License: Apache-2.0, see [`LICENSES/Apache-2.0.txt`](LICENSES/Apache-2.0.txt), and the notice of
  Playwright in [`NOTICE`](NOTICE).

| File | Part | Source |
|---|---|---|
| `src/Playwright/locator.js` | The text of an element, the text matcher, the search inside a scope and its shadow root, the CSS engine across open shadow roots, the visibility check, the checks before a click or a hover, the hit target interceptor, the field of a label, the checks, the selection and the messages of `fill()`, the checks, the choice and the messages of `selectOption()`, the state `checked`, the state `disabled`, from `v1.65.1` with `aria-checked` and `aria-readonly` in lower case, `textContent()`, `innerHTML()`, from `v1.65.1`, `innerText()`, `selectText()`, the states of `waitForElementState()` and the check that a handle is still in the page, the focus before a press or the keys of a text, the checks of `setInputFiles()` and the files it sets with their events, `inputValue()`, and, from `v1.65.1`, the point of a click with its position and the scroll of that point into view, `force`, `trial` and the rounding, and the hit check of a drop, and, from `v1.65.1`, the parser of a selector and its chain with `>>`, `nth=`, `*` and the nested selectors, the names of the engines that the server knows, each engine and its messages, the pseudo-classes of Playwright in CSS, the scores of the layout, the XPath engine, the text engine, the attribute selector and its matcher, the labels of an element, and the role engine with the explicit and implicit roles, the states, the elements hidden for ARIA and the accessible name and description, translated from TypeScript to JavaScript; from `v1.65.1`, the split of a selector at its frames with its messages, the check that the part before a frame matches an `iframe`, and an element in a hidden frame as not visible; from `v1.65.1`, the engines of the option `selectorEngines` with the check of what they find, and the world of an engine without `contentScript`; from `v1.65.1`, the checks before the picture of an element, the message for an element without a box, and the masks and the highlight with their styles; from `v1.65.1`, the check of the options of a file field, the events of a drop from outside the page, the highlight of a selector with its style, the blur of an element, the frame of a reference `aria-ref=`, the element around a text node, the search inside the element of a handle, and the wait for a function with an element | `packages/playwright-core/src/server/frameSelectors.ts`, `packages/injected/src/selectorUtils.ts`, `packages/injected/src/injectedScript.ts`, `packages/injected/src/highlight.ts`, `packages/injected/src/highlight.css`, `packages/injected/src/selectorEvaluator.ts`, `packages/injected/src/domUtils.ts`, `packages/injected/src/roleUtils.ts`, `packages/isomorphic/stringUtils.ts`, `packages/isomorphic/cssParser.ts`, `packages/playwright-core/src/server/dom.ts`, `packages/playwright-core/src/server/frames.ts`, `packages/playwright-core/src/server/chromium/crPage.ts`, `packages/isomorphic/selectorParser.ts`, `packages/injected/src/xpathSelectorEngine.ts`, `packages/injected/src/roleSelectorEngine.ts`, `packages/injected/src/layoutSelectorUtils.ts`, `packages/playwright-core/src/server/selectors.ts` |
| `src/Playwright/inspect.js` | From `v1.65.1`, the ARIA snapshot of a document with its references, its steps of `ariaSnapshotDistiller.ts` and its YAML, the matchers of `expect()` with the values that they read, the match of a node with an ARIA template, the regular expressions of its mode `codegen`, the element that is new in a snapshot, the selector generator with its scores, the tools of WebMCP with their call, and the events of `dispatchEvent()` by their class, translated from TypeScript to JavaScript | `packages/injected/src/ariaSnapshot.ts`, `packages/injected/src/ariaSnapshotDistiller.ts`, `packages/isomorphic/ariaSnapshotRenderer.ts`, `packages/isomorphic/yaml.ts`, `packages/injected/src/injectedScript.ts`, `packages/injected/src/roleUtils.ts`, `packages/injected/src/selectorGenerator.ts`, `packages/injected/src/webMCP.ts`, `packages/isomorphic/stringUtils.ts` |
| `src/Playwright/ariaTemplate.js` | From `v1.65.1`, the parser of an ARIA template with its roles, its attributes and its messages, translated from TypeScript to JavaScript | `packages/isomorphic/ariaSnapshot.ts` |
| `src/Playwright/preview.js` | From `v1.65.1`, `previewNode()`, translated from TypeScript to JavaScript | `packages/injected/src/injectedScript.ts` |
| `src/Playwright/AriaSnapshot.php` | From `v1.65.1`, the snapshot of each `iframe` inside that of its page, as `ariaSnapshotJSONForFrame()`, with its messages, translated from TypeScript | `packages/playwright-core/src/server/page.ts` |
| `src/Playwright/Calls.php` | From `v1.65.1`, the parameters in the order of the scheme and the results that each object has in common, and the parameters that a trace keeps, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/dispatchers/dispatcher.ts` |
| `src/Playwright/ElementCalls.php` | From `v1.65.1`, the parameters in the order of the scheme and the results of the methods that a frame and an element share, and the message of `evalOnSelector` without an element, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/dispatchers/frameDispatcher.ts`, `packages/playwright-core/src/server/dispatchers/elementHandlerDispatcher.ts`, `packages/playwright-core/src/server/dispatchers/jsHandleDispatcher.ts`, `packages/playwright-core/src/server/frames.ts` |
| `src/Playwright/locators.js` | From `v1.65.1`, `asLocator()` with the calls of each language, translated from TypeScript to JavaScript | `packages/isomorphic/locatorGenerators.ts`, `packages/isomorphic/stringUtils.ts` |
| `src/Playwright/console.js` | From `v1.65.1`, the object `playwright` of the console with its locators and its messages, translated from TypeScript to JavaScript | `packages/injected/src/consoleApi.ts`, `packages/injected/src/injectedScript.ts`, `packages/isomorphic/locatorUtils.ts`, `packages/isomorphic/stringUtils.ts` |
| `src/Playwright/recorder.js` | From `v1.65.1`, the recorder and the picker of a document with their toolbar, their highlight and their icons, which have the MIT license, and the check for a document that lost its listeners, without types and without the parts for tests | `packages/injected/src/recorder/recorder.ts`, `packages/injected/src/recorder/pollingRecorder.ts`, `packages/injected/src/recorder/clipPaths.ts`, `packages/injected/src/highlight.ts`, `packages/injected/src/highlight.css`, `packages/injected/src/injectedScript.ts` |
| `src/Playwright/recorderApp.js` | From `v1.65.1`, the buffer of a click and of a navigation, the merge of two actions, the events of a recording and the modes of the window, translated from TypeScript to JavaScript | `packages/playwright-core/src/server/recorder/recorderSignalProcessor.ts`, `packages/playwright-core/src/server/recorder/recorderApp.ts`, `packages/playwright-core/src/server/recorder/recorderUtils.ts`, `packages/recorder/src/recorder.tsx` |
| `src/Playwright/codegen.js` | From `v1.65.1`, the code of each language for the actions, without types | `packages/isomorphic/codegen/language.ts`, `packages/isomorphic/codegen/languages.ts`, `packages/isomorphic/codegen/javascript.ts`, `packages/isomorphic/codegen/python.ts`, `packages/isomorphic/codegen/java.ts`, `packages/isomorphic/codegen/csharp.ts`, `packages/isomorphic/codegen/jsonl.ts`, `packages/isomorphic/stringUtils.ts` |
| `src/Playwright/Recorder.php` | From `v1.65.1`, the modes of the recorder, the state of each document, the signals of a page, the click that it makes for the user, and the messages of `startRecording`, `showRecorder` and `pickLocator`, translated from TypeScript | `packages/playwright-core/src/server/recorder.ts`, `packages/playwright-core/src/server/recorder/recorderApp.ts`, `packages/playwright-core/src/server/recorder/recorderRunner.ts`, `packages/isomorphic/codegen/language.ts` |
| `src/Playwright/PageCalls.php` | From `v1.65.1`, the parameters of the methods of a page in the order of the scheme, their results, the methods with `slowMo`, the calls for the garbage, the front and the end of a page, the message of a tap without touch, the storage of a page, and the messages of the console, as `serializeConsoleMessage()` with the text of an element, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/dispatchers/pageDispatcher.ts`, `packages/playwright-core/src/server/dispatchers/browserContextDispatcher.ts`, `packages/playwright-core/src/server/page.ts`, `packages/playwright-core/src/server/chromium/crPage.ts`, `packages/playwright-core/src/server/input.ts`, `packages/isomorphic/protocolMetainfo.ts` |
| `src/Playwright/ContextCalls.php` | From `v1.65.1`, the parameters of the methods of a context in the order of the scheme, their results, the filters of `parseClearCookiesParams()`, the target of `newCDPSession`, the files of `createTempFiles`, and the times of `parseTime()` and `parseTicks()` with their messages, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/dispatchers/browserContextDispatcher.ts`, `packages/playwright-core/src/server/clock.ts` |
| `src/Playwright/CookieUrl.php` | From `v1.65.1`, `cookieMatchesURL()` with the hosts that take a secure cookie without TLS, translated from TypeScript | `packages/playwright-core/src/server/network.ts` |
| `src/Playwright/PageScript.php` | From `v1.65.1`, the source of an init script, its calls in each session of a page, and its end, translated from TypeScript | `packages/playwright-core/src/server/page.ts`, `packages/playwright-core/src/server/chromium/crPage.ts`, `packages/playwright-core/src/server/dispatchers/disposableDispatcher.ts` |
| `src/Playwright/ScreenshotExpectation.php` | From `v1.65.1`, the loop of `expectScreenshot()` with its waits, its comparisons and its messages, translated from TypeScript | `packages/playwright-core/src/server/page.ts` |
| `src/Playwright/pictures.js` | From `v1.65.1`, the comparator `ssim-cie94` with its colours, its channels and its variance, translated from TypeScript to JavaScript | `packages/utils/image_tools/compare.ts`, `packages/utils/image_tools/colorUtils.ts`, `packages/utils/image_tools/imageChannel.ts`, `packages/utils/image_tools/stats.ts` |
| `src/Playwright/Pdf.php` | From `v1.65.1`, the options of `pdf()` with their defaults, the paper formats, the units and the messages, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/chromium/crPdf.ts` |
| `src/Playwright/Coverage.php` | From `v1.65.1`, the start, the end and the messages of the coverage, and its reset at a navigation, translated from TypeScript | `packages/playwright-core/src/server/chromium/crCoverage.ts` |
| `src/Playwright/JsCoverage.php` | From `v1.65.1`, the calls and the entries of `JSCoverage`, translated from TypeScript | `packages/playwright-core/src/server/chromium/crCoverage.ts` |
| `src/Playwright/CssCoverage.php` | From `v1.65.1`, the calls and the entries of `CSSCoverage`, and `convertToDisjointRanges()`, translated from TypeScript | `packages/playwright-core/src/server/chromium/crCoverage.ts` |
| `src/Playwright/FrameCalls.php` | From `v1.65.1`, the parameters of the methods that only a frame has in the order of the scheme, their results, the methods of a frame with `slowMo`, `addScriptTag()` and `addStyleTag()` with their messages and the error of the content security policy, the message of a drop without files, and the messages of WebMCP with the check of its feature, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/dispatchers/frameDispatcher.ts`, `packages/playwright-core/src/server/frames.ts`, `packages/playwright-core/src/server/webmcp.ts`, `packages/isomorphic/protocolMetainfo.ts` |
| `src/Playwright/HandleCalls.php` | From `v1.65.1`, the parameters of the methods that only a handle has in the order of the scheme, their results, the methods of an element with `slowMo`, and the properties of a value, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/dispatchers/elementHandlerDispatcher.ts`, `packages/playwright-core/src/server/dispatchers/jsHandleDispatcher.ts`, `packages/playwright-core/src/server/javascript.ts`, `packages/playwright-core/src/server/chromium/crExecutionContext.ts`, `packages/isomorphic/protocolMetainfo.ts` |
| `src/Playwright/Evaluation.php` | From `v1.65.1`, the code with its argument and its handles, the value of a handle, and the message of a wait with an interval that is not positive, translated from TypeScript | `packages/playwright-core/src/server/javascript.ts`, `packages/playwright-core/src/server/frames.ts` |
| `src/Playwright/evaluation.js` | From `v1.65.1`, `UtilityScript.evaluate()`, `normalizeEvaluationExpression()` with its message, and the repeated run of `waitForFunctionExpression()`, translated from TypeScript to JavaScript | `packages/injected/src/utilityScript.ts`, `packages/playwright-core/src/server/javascript.ts`, `packages/playwright-core/src/server/frames.ts`, `packages/injected/src/injectedScript.ts` |
| `src/Playwright/FileUpload.php` | From `v1.65.1`, the sources of the files of an upload, their checks and their messages, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/fileUploadUtils.ts` |
| `src/Playwright/SerializedValue.php` | From `v1.65.1`, the schema of a value and of an argument of the protocol, translated from TypeScript | `packages/protocol/src/validator.ts` |
| `src/Support/JavaScriptSerializer.php` | `SERIALIZE`, and, from `v1.65.1`, `REVIVE`, translated from TypeScript to JavaScript and shortened | `packages/isomorphic/utilityScriptSerializers.ts` |
| `src/Playwright/Locator.php` | The value of `fill()` as one input, or a press of `Delete` when it is empty; `clear()` as an empty fill; the click of `check()` and `uncheck()` and the check of the state after it; the focus before the keys of `type()`; from `v1.65.1`, the click with its options and the modifiers held around it, the wait of a click without `noWaitAfter` and of a press for the navigation that it starts, and `dragTo()` with one timeout for the drag and the drop, the frames of `internal:control=enter-frame` and `internal:control=any-frame`, the content frame of an element, the check that each `iframe` gets the point of an action, and the world where the page runs for an engine without `contentScript`, with the `requestAnimationFrame` of the page at its first use in the document, the box of an element for its picture, and the selectors of `filter()`, `and()` and `or()`, the states of `waitFor()`, the double click, and the call of a function with each element; from `v1.65.1`, the upload of files and of a directory, the drop of files and data, the touch of an element, the waits of `expect()` and of the ARIA snapshot, the choice of options by each key, `isEditable()` with its message, the event of `dispatchEvent()`, and the wait for a function with an element, translated from TypeScript, and the selector of an element through the frames around it | `packages/playwright-core/src/server/dom.ts`, `packages/playwright-core/src/server/frames.ts`, `packages/playwright-core/src/server/frameSelectors.ts`, `packages/injected/src/utilityScript.ts`, `packages/playwright-core/src/client/locator.ts`, `packages/injected/src/injectedScript.ts`, `packages/playwright-core/src/server/recorder/recorderUtils.ts` |
| `src/Playwright/Context.php` | The media features of a page: `no-preference` for reduced motion unless set, and `no-override` for either feature; the emulated focus of each page; from `v1.65.1`, the checks of a cookie and its fields for Chrome, the table of the permissions and its names for an older Chrome, the checks of a position and its override for each page, and the network conditions of `setOffline()`, the attach of each frame of another site and the emulation of its session, the behavior of downloads, the media features `forced-colors` and `prefers-contrast`, and the order of the emulation of a session with the CSP, the certificate errors and the scripts of the page; from `v1.65.1`, the proxy of a new context with `shouldProxyLoopback()`, the steps of `setStorageState()` with its message; from `v1.65.1`, `grantPermissions()` for each origin, `setGeolocation()`, the media of `emulatedMedia()`, the check of the frame of `newCDPSession()`, and the state of the context in the session of each frame of another site and of each service worker; from `v1.65.1`, the message of `exposeBinding()` and the order of the scripts of `allInitScripts()`; from `v1.65.1`, the fields and the filters of `cookies()` and `clearCookies()`, `clearPermissions()`, `setExtraHTTPHeaders()` and `setHTTPCredentials()` for each session, the steps of `storageState()` with the origins that the frames have shown, and the reset of the context before a new storage state, translated from TypeScript | `packages/playwright-core/src/server/page.ts`, `packages/playwright-core/src/server/chromium/crPage.ts`, `packages/playwright-core/src/server/network.ts`, `packages/playwright-core/src/server/browserContext.ts`, `packages/playwright-core/src/server/chromium/crBrowser.ts`, `packages/playwright-core/src/server/chromium/crNetworkManager.ts`, `packages/playwright-core/src/server/chromium/crServiceWorker.ts`, `packages/protocol/src/validator.ts` |
| `src/Playwright/NetworkManager.php` | From `v1.65.1`, the network of a session: the extra headers merged as `mergeHeaders()`, also those of a page as `updateExtraHTTPHeaders()`, the credentials of HTTP authentication with their origin and their second attempt, the credentials of the proxy, the cache off while requests pause, the network conditions offline, the domain `Network` on while a trace records, and the calls of `authenticate()` and `clearCache()`, translated from TypeScript | `packages/playwright-core/src/server/chromium/crPage.ts`, `packages/playwright-core/src/server/chromium/crNetworkManager.ts`, `packages/playwright-core/src/server/network.ts`, `packages/playwright-core/src/server/browserContext.ts` |
| `src/Playwright/ServiceWorkers.php` | From `v1.65.1`, the attach of each service worker of the browser and of each window that a page opens, its event, its wait after the start and after a restart, and the user agent and the network of its context before it runs, translated from TypeScript | `packages/playwright-core/src/server/chromium/crBrowser.ts`, `packages/playwright-core/src/server/chromium/crServiceWorker.ts` |
| `src/Playwright/collectStorage.js` | From `v1.65.1`, `collect()` of the storage of an origin: `localStorage`, IndexedDB with its stores and indexes, and OPFS, with the messages of a failure, and the encoding of a value that JSON does not carry, translated from TypeScript to JavaScript; an object that PHP reads as another array is encoded too | `packages/injected/src/storageScript.ts`, `packages/isomorphic/utilityScriptSerializers.ts` |
| `src/Playwright/storage.js` | From `v1.65.1`, `restore()` of the storage of an origin: the service workers, IndexedDB with its stores, indexes and encoded values, `localStorage` and OPFS, with the messages of a failure, and the parse of an encoded value, translated from TypeScript to JavaScript | `packages/injected/src/storageScript.ts`, `packages/isomorphic/utilityScriptSerializers.ts` |
| `src/Playwright/Page.php` | From `v1.65.1`, `CONTENT`, as `documentContent()` with its open shadow roots, and `title()` in the isolated world, the calls of a frame apart from those of its page, the screen of the viewport, and the check of `waitForReadyState()` at once and then at each frame, as `waitForFunctionExpression()`, and the handle of a value; from `v1.65.1`, the wait of `rafrafTimeout()`, `addStyleContent()`, the headers of `setExtraHTTPHeaders()` with the check of the header `referer`, the init scripts, and the touch at a point; from `v1.65.1`, the media of `emulateMedia()`; from `v1.65.1`, the wait of `slowMo` after each action whose method has `slowMo` in the meta info of the protocol, also after a failure, as `_doSlowMo()`, translated from TypeScript | `packages/playwright-core/src/server/chromium/crPage.ts`, `packages/playwright-core/src/server/frames.ts`, `packages/playwright-core/src/server/page.ts`, `packages/playwright-core/src/server/dispatchers/dispatcher.ts`, `packages/isomorphic/protocolMetainfo.ts`, `packages/injected/src/injectedScript.ts`, `packages/playwright-core/src/server/chromium/crInput.ts` |
| `src/Playwright/Frame.php` | From `v1.65.1`, the steps of `back()` and `forward()` through the history, and their wait for the first navigation and then for `load`; each frame inside the page with its own worlds; the content frame of an element; the point of an element on the page with the check that each `iframe` on the way gets it, and the check for a transform of `describeIFrameStyle()`; from `v1.65.1`, the scroll of an element into view with `DOM.scrollIntoViewIfNeeded` before its picture, a call in each frame at once, the script of `setContent()` and its wait, and the wait of `waitForURL()`; from `v1.65.1`, the handle of an element in another world, its box, its content frame and its owner frame, and the errors of a handle whose object is gone or in another world, the element around a frame, and the files of a field by their paths, translated from TypeScript | `packages/playwright-core/src/server/page.ts`, `packages/playwright-core/src/server/frames.ts`, `packages/playwright-core/src/server/chromium/crExecutionContext.ts`, `packages/playwright-core/src/server/chromium/crPage.ts`, `packages/playwright-core/src/server/dom.ts`, `packages/injected/src/injectedScript.ts`, `packages/playwright-core/src/client/frame.ts` |
| `src/Playwright/UrlGlob.php` | From `v1.65.1`, the URL of `constructURLBasedOnBaseURL()` and `completeUserURL()`, and the match of a URL with a glob: `resolveGlobBase()`, shortened, and `globToRegexPattern()` with its messages, translated from TypeScript | `packages/isomorphic/urlMatch.ts`, `packages/playwright-core/src/server/helper.ts` |
| `src/Playwright/FrameManager.php` | From `v1.65.1`, the tree of the frames of a page, their lifecycle, URLs and worlds, the attach of each frame of another site with its session, the attach of each dedicated worker with the network of its page, its console and its errors, and the wait of an action for the commit of a navigation of the main frame that it requested, as `waitForSignalsCreatedBy()` with its epilogue, and the number of each frame, translated from TypeScript | `packages/playwright-core/src/server/frames.ts`, `packages/playwright-core/src/server/chromium/crPage.ts` |
| `src/Playwright/Screenshotter.php` | The preparation of a screenshot and its clip; from `v1.65.1`, `trimClipToSize()` with its message, the preparation in each frame with the animations of each open shadow root, the wait for the fonts of the frame of the picture, the picture of an element with its options and masks, with `enclosingIntRect()` and beyond the viewport when it is larger, and the emulation of touch after such a picture, translated from TypeScript | `packages/playwright-core/src/server/screenshotter.ts`, `packages/playwright-core/src/server/chromium/crPage.ts`, `packages/playwright-core/src/server/helper.ts` |
| `src/Support/ImageComparator.php` | From `v1.65.1`, `compareImages()` with pixelmatch or a count of its own, its limits and its messages, and `padImageToSize()`, translated from TypeScript | `packages/utils/comparators.ts`, `packages/isomorphic/imageUtils.ts` |
| `src/Support/Selector.php` | The strings of the selectors, through pest-plugin-browser | `packages/isomorphic/locatorUtils.ts`, `packages/isomorphic/stringUtils.ts` |
| `src/Playwright/Keyboard.php` | The US layout, the names of its keys and the modifiers among them, and the events of `press()`, of `type()` with its delay and of `insertText()`; from `v1.65.1`, `down()` and `up()` with the modifiers that are down, the keys before a `+`, `ensureModifiers()`, `ControlOrMeta` and the editing commands of macOS, and the one wait of slowMo for each call, translated from TypeScript | `packages/playwright-core/src/server/usKeyboardLayout.ts`, `packages/playwright-core/src/server/input.ts`, `packages/playwright-core/src/server/chromium/crInput.ts`, `packages/isomorphic/protocolMetainfo.ts` |
| `src/Playwright/Clock.php` | From `v1.65.1`, `install()`, `setSystemTime()`, `setFixedTime()`, `pauseAt()`, `resume()`, `fastForward()` and `runFor()` with their init scripts, translated from TypeScript | `packages/playwright-core/src/server/clock.ts` |
| `src/Playwright/PageLog.php` | From `v1.65.1`, the messages and the errors that a page keeps, their limit and those since the last navigation; the message of the console with the preview of `renderPreview()` and `sparseArrayToString()`, that of the log of the browser, their location, and the error of `exceptionToError()` with `getExceptionMessage()`, translated from TypeScript | `packages/playwright-core/src/server/page.ts`, `packages/playwright-core/src/server/console.ts`, `packages/playwright-core/src/server/javascript.ts`, `packages/playwright-core/src/server/chromium/crPage.ts`, `packages/playwright-core/src/server/chromium/crExecutionContext.ts`, `packages/playwright-core/src/server/chromium/crProtocolHelper.ts` |
| `src/Playwright/Client.php` | From `v1.65.1`, the checks of an object in a parameter, and the message for an object that is gone, translated from TypeScript | `packages/playwright-core/src/server/dispatchers/dispatcher.ts` |
| `src/Playwright/CdpSession.php` | From `v1.65.1`, the attach, `send()`, `detach()` and the end of a session, translated from TypeScript | `packages/playwright-core/src/server/chromium/crConnection.ts` |
| `src/Playwright/Credentials.php` | From `v1.65.1`, the registry of the credentials, the answers to `create()` and `get()` of a page with their keys, their data, their signature and their messages, the delete of a credential, and the install and the end of the script, translated from TypeScript | `packages/playwright-core/src/server/credentials.ts` |
| `src/Playwright/webAuthn.js` | From `v1.65.1`, `inject()` with `navigator.credentials` and its objects, translated from TypeScript to JavaScript, with a binding that PHP answers | `packages/injected/src/webAuthn.ts` |
| `src/Playwright/MacEditingCommands.php` | From `v1.65.1`, the editing commands of macOS for each shortcut, as a PHP table | `packages/playwright-core/src/server/macEditingCommands.ts` |
| `src/Playwright/Mouse.php` | From `v1.65.1`, the moves, the buttons, the clicks and the wheel of the mouse with the modifiers of the keyboard, and the drag of HTML that Chrome takes over, and the one wait of slowMo for each call, translated from TypeScript | `packages/playwright-core/src/server/input.ts`, `packages/playwright-core/src/server/chromium/crInput.ts`, `packages/playwright-core/src/server/chromium/crDragDrop.ts`, `packages/isomorphic/protocolMetainfo.ts` |
| `src/Playwright/ClickOptions.php` | From `v1.65.1`, the schema of the options of a click and of the other actions, translated from TypeScript | `packages/protocol/src/validator.ts` |
| `src/Playwright/ScreenshotOptions.php` | From `v1.65.1`, the schema of the options of the picture of a page and of an element, `validateScreenshotOptions()` and the defaults, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/screenshotter.ts` |
| `src/Playwright/Script.php` | The call of `evaluate()`, translated from TypeScript | `packages/playwright-core/src/server/javascript.ts`, `packages/injected/src/utilityScript.ts` |
| `src/Playwright/Element.php` | From `v1.65.1`, the actions, the waits and the reads of an element handle, and the events of a tap, translated from TypeScript | `packages/playwright-core/src/server/dom.ts`, `packages/playwright-core/src/server/chromium/crInput.ts` |
| `src/Playwright/JSHandle.php` | From `v1.65.1`, the calls of a handle and its end, and the worlds that take it, translated from TypeScript | `packages/playwright-core/src/server/javascript.ts` |
| `src/Playwright/Validator.php` | From `v1.65.1`, the checks of the validator and their messages, translated from TypeScript | `packages/protocol/src/validatorPrimitives.ts` |
| `src/Playwright/ContextOptions.php` | From `v1.65.1`, the schemas of the options of a new context, of a navigation and of `emulateMedia`, the checks of `validateBrowserContextOptions()` and `verifyGeolocation()` with their messages, the checks of the names of the selector engines, the script that blocks service workers, and `normalizeProxySettings()` with its messages, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/browserContext.ts`, `packages/playwright-core/src/server/selectors.ts` |
| `src/Profiles/Switches.php` | The value of `--blink-settings`; from `v1.65.1`, the flags that `_innerDefaultArgs()` sets only without a window | `packages/playwright-core/src/server/chromium/chromium.ts` |
| `src/Playwright/Tracing.php` | From `v1.65.1`, the message of a second start, and the events of the format 10: the options of the context, `before` and `after` of each call and each group, the log of a call, the console, the event `page`, the error of a page, and the frames of the screencast with their size, quality and throttle; from `v1.65.1`, the snapshot of each frame before, at and after a call as the flags of its method say, the event `input` with the point, the history of a frame whose snapshot failed, the link from an `iframe` to the snapshot of its frame, and the style sheets of a snapshot in `resources/`, translated from TypeScript | `packages/playwright-core/src/server/trace/recorder/tracing.ts`, `packages/playwright-core/src/server/trace/recorder/snapshotter.ts`, `packages/isomorphic/protocolMetainfo.ts`, `packages/playwright-core/src/server/screencast.ts`, `packages/playwright-core/src/server/chromium/crPage.ts`, `packages/isomorphic/trace/versions/traceV10.ts` |
| `src/Playwright/HarTracer.php` | From `v1.65.1`, the entry of HAR of each request of a trace with its response, its body and the body of its request in `resources/`, its redirect, its failure, its cookies, its query, its timings, its sizes and its server, the headers on the wire of each step, and the requests of frames of another site, of dedicated workers and of service workers, translated from TypeScript | `packages/playwright-core/src/server/har/harTracer.ts`, `packages/playwright-core/src/server/chromium/crNetworkManager.ts`, `packages/playwright-core/src/server/network.ts`, `packages/playwright-core/src/server/helper.ts` |
| `src/Playwright/snapshotter.js` | From `v1.65.1`, `frameSnapshotStreamer()`: the snapshot of the DOM of a frame with the references to the last snapshot, translated from TypeScript to JavaScript | `packages/playwright-core/src/server/trace/recorder/snapshotterInjected.ts` |
| `src/Cdp/StartupLog.php` | From `v1.65.1`, the rewrite of the output of a browser with a window that ended at its start, for a missing X server, with `kNoXServerRunningError` word for word and `wrapInASCIIBox()`, translated from TypeScript | `packages/playwright-core/src/server/chromium/chromium.ts`, `packages/playwright-core/src/server/browserType.ts`, `packages/utils/ascii.ts` |
| `src/Playwright/EventCalls.php` | From `v1.65.1`, the parameters in the order of the scheme and the results of the methods of a page and of a context that ask for events, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/dispatchers/pageDispatcher.ts`, `packages/playwright-core/src/server/dispatchers/browserContextDispatcher.ts` |
| `src/Playwright/ContextEvents.php` | From `v1.65.1`, the events that a test asked for on a context and on its pages, and the objects that they gave with their end, translated from TypeScript | `packages/playwright-core/src/server/dispatchers/browserContextDispatcher.ts`, `packages/playwright-core/src/server/dispatchers/pageDispatcher.ts`, `packages/playwright-core/src/server/dispatchers/dispatcher.ts` |
| `src/Playwright/PageEvents.php` | From `v1.65.1`, the events of a page, of its frames and of its context with their parameters, and the file chooser, translated from TypeScript | `packages/playwright-core/src/server/dispatchers/pageDispatcher.ts`, `packages/playwright-core/src/server/dispatchers/frameDispatcher.ts`, `packages/playwright-core/src/server/dispatchers/browserContextDispatcher.ts`, `packages/playwright-core/src/server/page.ts`, `packages/playwright-core/src/server/chromium/crPage.ts` |
| `src/Playwright/Dialog.php` | From `v1.65.1`, the parameters of a dialog, `accept()` and `dismiss()` with their messages, translated from TypeScript | `packages/playwright-core/src/server/dialog.ts`, `packages/playwright-core/src/server/dispatchers/dialogDispatcher.ts` |
| `src/Playwright/UrlMatch.php` | From `v1.65.1`, `deserializeURLMatch()` and `urlMatches()`, also for the URL of a WebSocket, translated from TypeScript | `packages/isomorphic/urlMatch.ts` |
| `src/Playwright/Request.php` | From `v1.65.1`, the parameters of a request and of its end, and the headers and the body that a route changed, translated from TypeScript | `packages/playwright-core/src/server/network.ts`, `packages/playwright-core/src/server/dispatchers/networkDispatchers.ts` |
| `src/Playwright/Response.php` | From `v1.65.1`, the parameters of a response, translated from TypeScript | `packages/playwright-core/src/server/network.ts`, `packages/playwright-core/src/server/dispatchers/networkDispatchers.ts` |
| `src/Playwright/Route.php` | From `v1.65.1`, the answers to a request, their checks with the messages, and the texts of the status codes, translated from TypeScript | `packages/playwright-core/src/server/network.ts`, `packages/playwright-core/src/server/chromium/crNetworkManager.ts`, `packages/playwright-core/src/server/dispatchers/networkDispatchers.ts` |
| `src/Playwright/Requests.php` | From `v1.65.1`, the requests of a page and of a service worker with their redirects, their responses, their failures and the answer to a preflight, translated from TypeScript | `packages/playwright-core/src/server/chromium/crNetworkManager.ts`, `packages/playwright-core/src/server/network.ts`, `packages/playwright-core/src/server/frames.ts` |
| `src/Playwright/Bindings.php` | From `v1.65.1`, the exposed functions of a page and of a context, their messages, and their end, translated from TypeScript | `packages/playwright-core/src/server/page.ts`, `packages/playwright-core/src/server/browserContext.ts`, `packages/playwright-core/src/server/chromium/crPage.ts` |
| `src/Playwright/bindings.js` | From `v1.65.1`, the functions of a document that the test answers, translated from TypeScript to JavaScript | `packages/injected/src/bindingsController.ts` |
| `src/Playwright/WritableStream.php` | From `v1.65.1`, the calls and the messages of a stream, and the path of its file, translated from TypeScript | `packages/protocol/src/validator.ts`, `packages/playwright-core/src/server/dispatchers/writableStreamDispatcher.ts`, `packages/utils/fileUtils.ts` |
| `src/Playwright/BindingCall.php` | From `v1.65.1`, `resolve()` and `reject()` of a call, translated from TypeScript | `packages/playwright-core/src/server/dispatchers/pageDispatcher.ts` |
| `src/Playwright/LocatorHandlers.php` | From `v1.65.1`, `performActionPreChecks()` with the handlers of a page, their message and their end, translated from TypeScript | `packages/playwright-core/src/server/page.ts`, `packages/playwright-core/src/server/frames.ts` |
| `src/Playwright/WebSocketRoutes.php` | From `v1.65.1`, the install of the script and the choice of the WebSockets that a test takes, translated from TypeScript | `packages/playwright-core/src/server/dispatchers/webSocketRouteDispatcher.ts` |
| `src/Playwright/WebSocketRoute.php` | From `v1.65.1`, the calls of a WebSocket that a test takes, and its events, translated from TypeScript | `packages/playwright-core/src/server/dispatchers/webSocketRouteDispatcher.ts` |
| `src/Playwright/webSocketMock.js` | From `v1.65.1`, `inject()` with its `WebSocket`, translated from TypeScript to JavaScript | `packages/injected/src/webSocketMock.ts` |
| `src/Playwright/overlay.js` | From `v1.65.1`, the HTML of a test over the page, the title, the box, the point and the cursor of an action, translated from TypeScript to JavaScript and shortened | `packages/injected/src/highlight.ts`, `packages/injected/src/highlight.css` |
| `src/Playwright/Overlay.php` | From `v1.65.1`, the overlays with their ids, the chapter, and the shown actions with their titles, translated from TypeScript | `packages/playwright-core/src/server/overlay.ts`, `packages/playwright-core/src/server/screencast.ts`, `packages/isomorphic/protocolMetainfo.ts`, `packages/isomorphic/protocolFormatter.ts` |
| `src/Playwright/Screencast.php` | From `v1.65.1`, the pictures of a page for a trace, for a video and for a test, their size and their acknowledgement, translated from TypeScript | `packages/playwright-core/src/server/screencast.ts`, `packages/playwright-core/src/server/chromium/crPage.ts`, `packages/playwright-core/src/server/page.ts` |
| `src/Playwright/Videos.php` | From `v1.65.1`, the videos of a context: the start for the option `recordVideo`, the end of a page and of the context, translated from TypeScript | `packages/playwright-core/src/server/videoRecorder.ts`, `packages/playwright-core/src/server/screencast.ts` |
| `src/Playwright/VideoRecorder.php` | From `v1.65.1`, the start and the end of a video, the time of its last picture and its number of pictures in a second, translated from TypeScript | `packages/playwright-core/src/server/videoRecorder.ts` |
| `src/Playwright/videoRecorder.js` | From `v1.65.1`, the pictures at a constant rate, their size, their background and the bitrate, translated from TypeScript to JavaScript; the elements of a WebM file | `packages/playwright-core/src/server/videoRecorder.ts`, `packages/playwright-core/src/server/ebml.ts` |
| `src/Playwright/FileArtifact.php` | From `v1.65.1`, the calls of a file that the browser writes, with their messages, translated from TypeScript | `packages/playwright-core/src/server/artifact.ts`, `packages/playwright-core/src/server/dispatchers/artifactDispatcher.ts` |
| `src/Playwright/Stream.php` | From `v1.65.1`, `read()` and `close()` of the stream of a file, translated from TypeScript | `packages/playwright-core/src/server/dispatchers/streamDispatcher.ts` |
| `src/Playwright/Downloads.php` | From `v1.65.1`, the page of a download, its event, its end and its cancel, translated from TypeScript | `packages/playwright-core/src/server/download.ts`, `packages/playwright-core/src/server/browser.ts`, `packages/playwright-core/src/server/chromium/crBrowser.ts` |
| `src/Playwright/WorkerThread.php` | From `v1.65.1`, the calls of a dedicated worker and of a service worker, their console and their end, translated from TypeScript | `packages/playwright-core/src/server/page.ts`, `packages/playwright-core/src/server/dispatchers/pageDispatcher.ts`, `packages/playwright-core/src/server/chromium/crServiceWorker.ts` |
| `src/Playwright/WorkerHandle.php` | From `v1.65.1`, the calls of a value in a worker, translated from TypeScript | `packages/playwright-core/src/server/dispatchers/jsHandleDispatcher.ts`, `packages/playwright-core/src/server/chromium/crExecutionContext.ts` |
| `src/Playwright/WebSockets.php` | From `v1.65.1`, the WebSockets of a page with their events, translated from TypeScript | `packages/playwright-core/src/server/frames.ts`, `packages/playwright-core/src/server/chromium/crNetworkManager.ts` |
| `src/Playwright/WebSocketObject.php` | From `v1.65.1`, the type of a WebSocket, translated from TypeScript | `packages/playwright-core/src/server/dispatchers/networkDispatchers.ts` |

The copyright notices of the sources, word for word:

| Source | Copyright notice |
|---|---|
| `packages/playwright-core/src/server/clock.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/selectorUtils.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/injectedScript.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/highlight.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/highlight.css` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/selectorEvaluator.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/domUtils.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/roleUtils.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/utilityScript.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/stringUtils.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/cssParser.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/utilityScriptSerializers.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/locatorUtils.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/locatorGenerators.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/consoleApi.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/recorder/recorder.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/recorder/pollingRecorder.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/recorder/clipPaths.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/recorder.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/recorder/recorderSignalProcessor.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/recorder/recorderApp.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/recorder/recorderUtils.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/recorder/recorderRunner.ts` | Copyright (c) Microsoft Corporation. |
| `packages/recorder/src/recorder.tsx` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/codegen/language.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/codegen/languages.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/codegen/javascript.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/codegen/python.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/codegen/java.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/codegen/csharp.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/codegen/jsonl.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/writableStreamDispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/utils/fileUtils.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/selectorParser.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/xpathSelectorEngine.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/roleSelectorEngine.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/layoutSelectorUtils.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/selectors.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dom.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/javascript.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/frames.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/page.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/crPage.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/crInput.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/input.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/network.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/browserContext.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/crBrowser.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/crNetworkManager.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/macEditingCommands.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/crDragDrop.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/frameSelectors.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/client/locator.ts` | Copyright (c) Microsoft Corporation. |
| `packages/protocol/src/validator.ts` | Copyright (c) Microsoft Corporation. |
| `packages/protocol/src/validatorPrimitives.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/usKeyboardLayout.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/chromium.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/screenshotter.ts` | Copyright 2019 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/crServiceWorker.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/credentials.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/webAuthn.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/browserContextDispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/console.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/crConnection.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/injected/src/storageScript.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/helper.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/utils/comparators.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/isomorphic/imageUtils.ts` | Copyright (c) Microsoft Corporation. |
| `packages/utils/image_tools/compare.ts` | Copyright (c) Microsoft Corporation. |
| `packages/utils/image_tools/colorUtils.ts` | Copyright (c) Microsoft Corporation. |
| `packages/utils/image_tools/imageChannel.ts` | Copyright (c) Microsoft Corporation. |
| `packages/utils/image_tools/stats.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/browserType.ts` | Copyright (c) Microsoft Corporation. |
| `packages/utils/ascii.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/dispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/protocolMetainfo.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/ariaSnapshot.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/ariaSnapshotDistiller.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/ariaSnapshotRenderer.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/ariaSnapshot.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/yaml.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/webMCP.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/selectorGenerator.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/frameDispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/elementHandlerDispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/jsHandleDispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/pageDispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/disposableDispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/crPdf.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/crCoverage.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/webmcp.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/fileUploadUtils.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/trace/recorder/tracing.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/screencast.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/crExecutionContext.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/chromium/crProtocolHelper.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/isomorphic/trace/versions/traceV10.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/trace/recorder/snapshotter.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/trace/recorder/snapshotterInjected.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/har/harTracer.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/client/frame.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/isomorphic/urlMatch.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dialog.ts` | Copyright 2017 Google Inc. All rights reserved. Modifications copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/dialogDispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/networkDispatchers.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/bindingsController.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/webSocketRouteDispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/injected/src/webSocketMock.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/overlay.ts` | Copyright (c) Microsoft Corporation. |
| `packages/isomorphic/protocolFormatter.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/videoRecorder.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/ebml.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/artifact.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/artifactDispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/dispatchers/streamDispatcher.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/download.ts` | Copyright (c) Microsoft Corporation. |
| `packages/playwright-core/src/server/browser.ts` | Copyright (c) Microsoft Corporation. |

## pixelmatch

- Origin: `packages/utils/third_party/pixelmatch.js` of
  [microsoft/playwright](https://github.com/microsoft/playwright) at tag `v1.65.1` (commit
  `bbd948344ea9a60bf1e6f125c02ca99b2b51593b`), the copy of
  [mapbox/pixelmatch](https://github.com/mapbox/pixelmatch) that Playwright compares pictures with.
- License: ISC, see [`LICENSES/ISC.txt`](LICENSES/ISC.txt).
- Copyright notice, word for word: Copyright (c) 2019, Mapbox

| File | Part | Source |
|---|---|---|
| `src/Support/Pixelmatch.php` | `pixelmatch()` with `antialiased()`, `hasManySiblings()`, `colorDelta()` and the grey output, translated from JavaScript | `packages/utils/third_party/pixelmatch.js` |

## Fake timers

- Origin: `packages/injected/src/clock.ts` of
  [microsoft/playwright](https://github.com/microsoft/playwright) at tag `v1.65.1` (commit
  `bbd948344ea9a60bf1e6f125c02ca99b2b51593b`), which Playwright made from the fake timers of
  Christian Johansen.
- License: BSD-3-Clause, see [`LICENSES/BSD-3-Clause.txt`](LICENSES/BSD-3-Clause.txt).
- Copyright notice, word for word: Copyright (c) 2010-2014, Christian Johansen,
  christian@cjohansen.no. All rights reserved. Modifications copyright (c) Microsoft Corporation.

| File | Part | Source |
|---|---|---|
| `src/Playwright/clock.js` | `inject()` with all that it calls, translated from TypeScript to JavaScript, without `uninstall()`, `toFake`, the returned `builtins` and the parts for browsers other than Chromium | `packages/injected/src/clock.ts` |

## pngjs

- Origin: the npm package [`pngjs@7.0.0`](https://www.npmjs.com/package/pngjs/v/7.0.0), integrity
  `sha512-LKWqWJRhstyYo9pGvgor/ivk2w94eSjE3RGVuzLGlr3NmD8bf7RcYGze1mNdEHRP6TRP6rMuDHk5t44hnTRyow==`,
  which Playwright 1.65.1 reads PNG files with.
- Source code: [pngjs/pngjs](https://github.com/pngjs/pngjs).
- License: MIT, see [`LICENSES/MIT.txt`](LICENSES/MIT.txt).
- Copyright notice, word for word: pngjs original work Copyright (c) 2015 Luke Page & Original
  Contributors; pngjs derived work Copyright (c) 2012 Kuba Niegowski

| File | Part | Source |
|---|---|---|
| `src/Support/Png.php` | `PNG.sync.read()`: the chunks with their checks and messages, the inflate, the filters, Adam7, the bit depths, the palette, the transparent colour and the scale to 8 bits; `PNG.sync.write()` with its defaults, but the filter None in each row; translated from JavaScript | `lib/png-sync.js`, `lib/packer-sync.js`, `lib/packer.js`, `lib/parser-sync.js`, `lib/parser.js`, `lib/sync-reader.js`, `lib/filter-parse-sync.js`, `lib/filter-parse.js`, `lib/paeth-predictor.js`, `lib/interlace.js`, `lib/bitmapper.js`, `lib/format-normaliser.js`, `lib/constants.js` |

## mime

- Origin: the npm package [`mime@4.1.0`](https://www.npmjs.com/package/mime/v/4.1.0), integrity
  `sha512-X5ju04+cAzsojXKes0B/S4tcYtFAJ6tTMuSPBEn9CPGlrWr8Fiw7qYeLT0XyH80HSoAoqWCaz+MWKh22P7G1cw==`,
  which gives Playwright 1.65.1 the type of a file.
- Source code: [broofa/mime](https://github.com/broofa/mime).
- License: MIT, see [`LICENSES/MIT.txt`](LICENSES/MIT.txt).
- Copyright notice, word for word: Copyright (c) 2023 Robert Kieffer

| File | Part | Source |
|---|---|---|
| `src/Support/MimeType.php` | The types with their extensions but those with a star, and `getType()` for a name without a path, translated from TypeScript | `types/standard.ts`, `types/other.ts`, `src/Mime.ts` |

## axe-core

- Origin: `axe.min.js` of the npm package
  [`axe-core@4.10.3`](https://www.npmjs.com/package/axe-core/v/4.10.3), integrity
  `sha512-Xm7bpRXnDSX2YE2YFfBk2FnF0ep6tmG7xPh8iHee8MIcrgq762Nkce856dYtJYLkuIoYZvGfTs/PbZhideTcEg==`.
  The file has the SHA-256 `sha256-iAlwwIFwc2DmTzTOol/5GJL1vJVnWwd2kluXCd2KaLs=`, as
  `sri-history.json` of axe-core gives it for this version.
- Source code: [dequelabs/axe-core](https://github.com/dequelabs/axe-core) at tag `v4.10.3` (commit
  `f49c1c49b5eafe1f8065e07c314f75968dd91333`).
- License: MPL-2.0, see [`LICENSES/MPL-2.0.txt`](LICENSES/MPL-2.0.txt).
- Copyright notice, word for word: Copyright (c) 2015 - 2025 Deque Systems, Inc.

| File | Part | Source |
|---|---|---|
| `resources/js/axe.min.js` | All, unchanged | `axe.min.js` |

The file holds these packages, as `LICENSE-3RD-PARTY.txt` of the npm package lists them, under MIT
([`LICENSES/MIT.txt`](LICENSES/MIT.txt)) or ISC ([`LICENSES/ISC.txt`](LICENSES/ISC.txt)). Their
copyright notices, word for word:

| Package | License | Copyright notice |
|---|---|---|
| `colorjs.io` | MIT | Copyright (c) 2021 Lea Verou, Chris Lilley |
| `core-js-pure` | MIT | Copyright (c) 2014-2023 Denis Pushkarev |
| `css-selector-parser` | MIT | Copyright (c) 2013 Dulin Marat |
| `doT.js` | MIT | Copyright (c) 2011 Laura Doktorova; Software includes portions from jQote2 Copyright (c) 2010 aefxx, http://aefxx.com/ licensed under the MIT license. |
| `emoji-regex` | MIT | Copyright (c) Mathias Bynens <https://mathiasbynens.be/> |
| `es6-iterator` | MIT | Copyright (c) 2013-2017 Mariusz Nowak (www.medikoo.com) |
| `es6-promise` | MIT | Copyright (c) 2014 Yehuda Katz, Tom Dale, Stefan Penner and contributors |
| `event-emitter` | MIT | Copyright (C) 2012-2015 Mariusz Nowak (www.medikoo.com) |
| `is-promise` | MIT | Copyright (c) 2014 Forbes Lindesay |
| `lru-queue` | MIT | Copyright (C) 2014 Mariusz Nowak (www.medikoo.com) |
| `typedarray` | MIT | Copyright (c) 2010, Linden Research, Inc.; Copyright (c) 2012, Joshua Bell |
| `weakmap-polyfill` | MIT | Copyright (c) 2015-2021 polygonplanet |
| `d` | ISC | Copyright (c) 2013-2019, Mariusz Nowak, @medikoo, medikoo.com |
| `es5-ext` | ISC | Copyright (c) 2011-2022, Mariusz Nowak, @medikoo, medikoo.com |
| `es6-symbol` | ISC | Copyright (c) 2013-2019, Mariusz Nowak, @medikoo, medikoo.com |
| `es6-weak-map` | ISC | Copyright (c) 2013-2018, Mariusz Nowak, @medikoo, medikoo.com |
| `ext` | ISC | Copyright (c) 2011-2022, Mariusz Nowak, @medikoo, medikoo.com |
| `memoizee` | ISC | Copyright (c) 2012-2018, Mariusz Nowak, @medikoo, medikoo.com |
| `next-tick` | ISC | Copyright (c) 2012-2020, Mariusz Nowak, @medikoo, medikoo.com |
| `timers-ext` | ISC | Copyright (c) 2013-2018, Mariusz Nowak, @medikoo, medikoo.com |
| `type` | ISC | Copyright (c) 2019, Mariusz Nowak, @medikoo, medikoo.com |
