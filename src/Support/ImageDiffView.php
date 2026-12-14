<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Support;

use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The page of a failed screenshot comparison, as pest-plugin-browser writes it: the tabs `Diff` and
 * `Slider` with the three pictures. The slider is a range input with CSS and one line of script.
 *
 * @internal
 */
final class ImageDiffView
{
    /**
     * The style of the tabs and of the slider: a radio button chooses the tab, and the slider
     * moves the edge between the two pictures.
     */
    private const string STYLE = <<<'CSS'
        body { margin: 0; font: 14px sans-serif; }
        body > input { position: absolute; opacity: 0; }
        .tabs { display: flex; gap: 4px; padding: 8px; }
        .tabs label { padding: 4px 12px; border: 1px solid #888; border-radius: 4px; cursor: pointer; }
        #diff:checked ~ .tabs [for=diff], #slider:checked ~ .tabs [for=slider] { background: #333; color: #fff; }
        .view { display: none; padding: 8px; }
        #diff:checked ~ .diff, #slider:checked ~ .slider { display: block; }
        .compare { position: relative; display: inline-block; --edge: 50%; }
        .compare img { display: block; }
        .compare .actual { position: absolute; top: 0; left: 0; clip-path: inset(0 0 0 var(--edge)); }
        .compare .edge { position: absolute; top: 0; bottom: 0; left: var(--edge); width: 2px; background: #f0f; pointer-events: none; }
        .compare input { position: absolute; inset: 0; width: 100%; height: 100%; margin: 0; opacity: 0; cursor: ew-resize; }
        CSS;

    /**
     * The page with the PNG files in base64, as `generate()` of pest-plugin-browser.
     */
    public static function generate(string $expected, string $actual, string $diff, string $title): string
    {
        $title = htmlspecialchars($title, ENT_QUOTES | ENT_SUBSTITUTE);
        $style = self::STYLE;

        return <<<HTML
            <!DOCTYPE html>
            <html lang="en">
            <head>
                <meta charset="UTF-8">
                <title>{$title}</title>
                <style>{$style}</style>
            </head>
            <body>
            <input type="radio" name="tab" id="diff" checked>
            <input type="radio" name="tab" id="slider">
            <div class="tabs"><label for="diff">Diff</label><label for="slider">Slider</label></div>
            <div class="view diff"><img alt="Diff" src="data:image/png;base64,{$diff}"></div>
            <div class="view slider">
                <div class="compare">
                    <img alt="Expected" src="data:image/png;base64,{$expected}">
                    <img class="actual" alt="Actual" src="data:image/png;base64,{$actual}">
                    <span class="edge"></span>
                    <input type="range" min="0" max="100" step="0.1" value="50" aria-label="Expected, then actual" oninput="this.parentNode.style.setProperty('--edge', this.value + '%')">
                </div>
            </div>
            </body>
            </html>
            HTML;
    }

    /**
     * Saves the page under the name of the snapshot, in the directory `ImageDiffView` of the
     * screenshots. A write that fails throws the warning of PHP as its reason, without the warning,
     * so that a handler that throws for one, as that of Laravel, does not replace the failure.
     *
     * @return string the path of the file
     *
     * @throws BrowserException with the reason, such as `Failed to open stream: Permission denied.`
     */
    public static function save(string $name, string $html): string
    {
        $path = Screenshot::dir().'/ImageDiffView/'.$name.'.html';
        $reason = '';
        set_error_handler(static function (int $level, string $warning) use (&$reason): bool {
            $reason = (string) preg_replace('/^\w+\(.*?\): /', '', $warning);

            return true;
        });

        try {
            // Another worker may make the directory at the same time.
            $written = (is_dir(dirname($path)) || mkdir(dirname($path), 0o755, true) || is_dir(dirname($path)))
                && file_put_contents($path, $html) !== false;
        } finally {
            restore_error_handler();
        }

        if (! $written) {
            throw new BrowserException($reason.'.');
        }

        return $path;
    }
}
