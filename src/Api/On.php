<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use SorgeIt\PestPluginBrowserCdp\Enums\Device;

/**
 * The device of a page that `visit()` opens, as in pest-plugin-browser: the last device of the
 * chain wins, and each call that is not a device goes to one pending page, as in 5.2.0 (#272).
 *
 * @mixin PendingAwaitablePage
 */
final class On
{
    private ?PendingAwaitablePage $pending = null;

    /**
     * @param  array<string, mixed>  $options
     * @param  array<array-key, array<string, mixed>>  $cookies  of `withCookie()` and `withCookies()`
     */
    public function __construct(
        private readonly string $url,
        private readonly array $options,
        private readonly Device $device,
        private readonly array $cookies,
    ) {}

    /**
     * @param  array<array-key, mixed>  $arguments
     */
    public function __call(string $name, array $arguments): mixed
    {
        $this->pending ??= new PendingAwaitablePage($this->url, $this->options, $this->device, $this->cookies);

        return $this->pending->{$name}(...$arguments);
    }

    public function desktop(): self
    {
        return $this->device(Device::DESKTOP);
    }

    public function mobile(): self
    {
        return $this->device(Device::MOBILE);
    }

    public function macbook16(): self
    {
        return $this->device(Device::MACBOOK_16);
    }

    public function macbook14(): self
    {
        return $this->device(Device::MACBOOK_14);
    }

    public function macbookAir(): self
    {
        return $this->device(Device::MACBOOK_AIR);
    }

    public function iPhone15Pro(): self
    {
        return $this->device(Device::IPHONE_15_PRO);
    }

    public function iPhone15(): self
    {
        return $this->device(Device::IPHONE_15);
    }

    public function iPhone14Pro(): self
    {
        return $this->device(Device::IPHONE_14_PRO);
    }

    public function iPhoneSE(): self
    {
        return $this->device(Device::IPHONE_SE);
    }

    public function iPadPro(): self
    {
        return $this->device(Device::IPAD_PRO);
    }

    public function iPadMini(): self
    {
        return $this->device(Device::IPAD_MINI);
    }

    public function pixel8(): self
    {
        return $this->device(Device::PIXEL_8);
    }

    public function pixel7(): self
    {
        return $this->device(Device::PIXEL_7);
    }

    public function pixel6a(): self
    {
        return $this->device(Device::PIXEL_6A);
    }

    public function galaxyS24Ultra(): self
    {
        return $this->device(Device::GALAXY_S24_ULTRA);
    }

    public function galaxyS23(): self
    {
        return $this->device(Device::GALAXY_S23);
    }

    public function galaxyS22(): self
    {
        return $this->device(Device::GALAXY_S22);
    }

    public function galaxyNote20(): self
    {
        return $this->device(Device::GALAXY_NOTE_20);
    }

    public function galaxyTabS8(): self
    {
        return $this->device(Device::GALAXY_TAB_S8);
    }

    public function surfacePro9(): self
    {
        return $this->device(Device::SURFACE_PRO_9);
    }

    public function surfaceLaptop5(): self
    {
        return $this->device(Device::SURFACE_LAPTOP_5);
    }

    public function oneplus11(): self
    {
        return $this->device(Device::ONEPLUS_11);
    }

    public function xiaomi13(): self
    {
        return $this->device(Device::XIAOMI_13);
    }

    public function huaweiP50(): self
    {
        return $this->device(Device::HUAWEI_P50);
    }

    private function device(Device $device): self
    {
        return new self($this->url, $this->options, $device, $this->cookies);
    }
}
