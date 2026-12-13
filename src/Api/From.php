<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Api;

use SorgeIt\PestPluginBrowserCdp\Enums\City;
use SorgeIt\PestPluginBrowserCdp\Enums\Device;

/**
 * The city a page opens from, as in pest-plugin-browser: the position, the timezone and the
 * locale of the city. A setting before it in the chain wins. Another call is undefined, as in
 * 5.3.0, whose `From` passes no call on.
 */
final readonly class From
{
    /**
     * @param  array<string, mixed>  $options
     * @param  array<array-key, array<string, mixed>>  $cookies  of `withCookie()` and `withCookies()`
     */
    public function __construct(
        private string $url,
        private array $options,
        private Device $device,
        private array $cookies,
    ) {}

    public function amsterdam(): PendingAwaitablePage
    {
        return $this->city(City::AMSTERDAM);
    }

    public function berlin(): PendingAwaitablePage
    {
        return $this->city(City::BERLIN);
    }

    public function chicago(): PendingAwaitablePage
    {
        return $this->city(City::CHICAGO);
    }

    public function houston(): PendingAwaitablePage
    {
        return $this->city(City::HOUSTON);
    }

    public function london(): PendingAwaitablePage
    {
        return $this->city(City::LONDON);
    }

    public function losAngeles(): PendingAwaitablePage
    {
        return $this->city(City::LOS_ANGELES);
    }

    public function miami(): PendingAwaitablePage
    {
        return $this->city(City::MIAMI);
    }

    public function newYork(): PendingAwaitablePage
    {
        return $this->city(City::NEW_YORK);
    }

    public function paris(): PendingAwaitablePage
    {
        return $this->city(City::PARIS);
    }

    public function tokyo(): PendingAwaitablePage
    {
        return $this->city(City::TOKYO);
    }

    public function toronto(): PendingAwaitablePage
    {
        return $this->city(City::TORONTO);
    }

    public function sanFrancisco(): PendingAwaitablePage
    {
        return $this->city(City::SAN_FRANCISCO);
    }

    public function sydney(): PendingAwaitablePage
    {
        return $this->city(City::SYDNEY);
    }

    private function city(City $city): PendingAwaitablePage
    {
        $position = $city->geolocation();

        return new PendingAwaitablePage($this->url, $this->options, $this->device, $this->cookies)
            ->geolocation($position['latitude'], $position['longitude'])
            ->withTimezone($city->timezone())
            ->withLocale($city->locale());
    }
}
