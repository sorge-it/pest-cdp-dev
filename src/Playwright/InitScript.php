<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

/**
 * The script that pest-plugin-browser runs in each document before its own scripts: it reports
 * each error that reaches `window` and each `console.log()` to PHP through the binding, which
 * `Context::newPage()` adds. Without axe, which no method here uses.
 *
 * @internal
 */
final class InitScript
{
    public const string BINDING_NAME = '__pestBrowserReport';

    // A constant: php-code-coverage 14.6 counts the lines of a returned heredoc, which pcov never
    // reports as run.
    private const string SCRIPT = <<<'JS_WRAP'
    (() => {
        // As 5.3.0, which keeps the reports of each frame apart and reads those of the main
        // frame: an iframe reports nothing.
        if (window !== window.top) {
            return;
        }

        // Kept from the start: page code that replaces them later does not stop the reports.
        const binding = window.__pestBrowserReport;
        const stringify = JSON.stringify;
        const report = (entry) => {
            try {
                binding(stringify(entry));
            } catch (_) {
                // As 5.3.0: a report that fails does not throw into the page.
            }
        };

        const originalConsoleLog = console.log;
        console.log = function(...args) {
            report({
                kind: 'log',
                timestamp: new Date().getTime(),
                message: args.map(arg => String(arg)).join(' ')
            });
            originalConsoleLog.apply(console, args);
        };

        window.addEventListener('error', (e) => {
            report({
                kind: 'error',
                message: e.message,
                filename: e.filename,
                lineno: e.lineno,
                colno: e.colno
            });
        });

        window.addEventListener('unhandledrejection', (e) => {
            report({
                kind: 'error',
                message: e.reason instanceof Error ? e.reason.message : String(e.reason),
                filename: '',
                lineno: 0,
                colno: 0
            });
        });
    })();
    JS_WRAP;

    public static function get(): string
    {
        return self::SCRIPT;
    }
}
