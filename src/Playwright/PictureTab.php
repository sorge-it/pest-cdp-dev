<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Playwright;

use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use UnexpectedValueException;

/**
 * The browser as a tool for pictures: PHP can be built without WebP, and the comparator `ssim-cie94`
 * is too slow in PHP. The tab opens with the first picture.
 *
 * @internal
 */
final class PictureTab
{
    private ?HelperTab $tab = null;

    public function __construct(private readonly Chrome $chrome) {}

    /** The WebP file as a PNG file. */
    public function png(string $webp): string
    {
        $png = $this->ask('png', ['data' => base64_encode($webp)]);

        return is_string($png) ? (string) base64_decode($png, true) : throw $this->closed();
    }

    /** The different pixels of two PNG files, after the comparator `ssim-cie94` of Playwright. */
    public function count(string $actual, string $expected): int
    {
        $count = $this->ask('count', ['actual' => base64_encode($actual), 'expected' => base64_encode($expected)]);

        return is_int($count) ? $count : throw $this->closed();
    }

    public function close(): void
    {
        $this->tab?->close();
        $this->tab = null;
    }

    /** @param  array<string, string>  $argument */
    private function ask(string $function, array $argument): mixed
    {
        $this->tab ??= new HelperTab($this->chrome, sprintf('(%s)()', rtrim((string) file_get_contents(__DIR__.'/pictures.js'))));

        return $this->tab->ask($function, $argument);
    }

    private function closed(): UnexpectedValueException
    {
        return new UnexpectedValueException('The tab that compares the pictures has closed.');
    }
}
