<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Api\From;
use SorgeIt\PestPluginBrowserCdp\Api\PendingAwaitablePage;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Exceptions\BrowserException;

/**
 * The position that the page reads, with its accuracy.
 */
const POSITION = 'new Promise((resolve, reject) => navigator.geolocation.getCurrentPosition((p) => resolve([p.coords.latitude, p.coords.longitude, p.coords.accuracy]), (e) => reject(new Error(e.message))))';

/**
 * The state of a permission for the page.
 */
function permission(string $name): string
{
    return sprintf("navigator.permissions.query({ name: '%s' }).then((status) => status.state)", $name);
}

it('gives the page the position of geolocation(), and names a position out of range and an unknown permission', function (): void {
    $page = visit(site().'/index.html')->geolocation(52.52, 13.405);
    // The option `permissions` comes first, as in 5.3.0, so it takes the place of `geolocation`.
    $notified = visit(site().'/index.html', ['permissions' => ['notifications', 'local-network-access']])->geolocation(1, 2);
    $option = visit(site().'/index.html', ['geolocation' => ['latitude' => -33.5, 'longitude' => 151, 'accuracy' => 10], 'permissions' => ['geolocation']]);

    expect($page->script(POSITION))->toEqual([52.52, 13.405, 0])
        ->and($page->script(permission('geolocation')))->toBe('granted')
        ->and($notified->script(permission('notifications')))->toBe('granted')
        ->and($notified->script(permission('geolocation')))->not->toBe('granted')
        ->and($option->script(POSITION))->toEqual([-33.5, 151, 10]);

    foreach ([
        'geolocation.latitude: precondition -90 <= LATITUDE <= 90 failed.' => visit(site().'/index.html')->geolocation(90.5, 0),
        'geolocation.longitude: precondition -180 <= LONGITUDE <= 180 failed.' => visit(site().'/index.html')->geolocation(91, -181),
        'geolocation.accuracy: precondition 0 <= ACCURACY failed.' => visit(site().'/index.html', ['geolocation' => ['latitude' => 0, 'longitude' => 0, 'accuracy' => -1]]),
        'geolocation: expected object, got string' => visit(site().'/index.html', ['geolocation' => 'Berlin']),
        'geolocation.longitude: expected float, got undefined' => visit(site().'/index.html', ['geolocation' => ['latitude' => 0]]),
        'Unknown permission: teleport' => visit(site().'/index.html', ['permissions' => ['geolocation', 'teleport']]),
        'permissions: expected array, got string' => visit(site().'/index.html', ['permissions' => 'geolocation']),
    ] as $message => $pending) {
        expect(failure(fn (): mixed => $pending->url()))->toBe($message);
    }
});

it('gives the page the timezone, the locale and the position of each city of from()', function (): void {
    // As pest-plugin-browser 5.3.0, word for word.
    $cities = [
        'amsterdam' => ['Europe/Amsterdam', 'nl-NL', 52.3676, 4.9041],
        'berlin' => ['Europe/Berlin', 'de-DE', 52.52, 13.405],
        'chicago' => ['America/Chicago', 'en-US', 41.8781, -87.6298],
        'houston' => ['America/Chicago', 'en-US', 29.7604, -95.3698],
        'london' => ['Europe/London', 'en-GB', 51.5074, -0.1278],
        'losAngeles' => ['America/Los_Angeles', 'en-US', 34.0522, -118.2437],
        'miami' => ['America/New_York', 'en-US', 25.7617, -80.1918],
        'newYork' => ['America/New_York', 'en-US', 40.7128, -74.006],
        'paris' => ['Europe/Paris', 'fr-FR', 48.8566, 2.3522],
        'sanFrancisco' => ['America/Los_Angeles', 'en-US', 37.7749, -122.4194],
        'sydney' => ['Australia/Sydney', 'en-AU', -33.8688, 151.2093],
        'tokyo' => ['Asia/Tokyo', 'ja-JP', 35.6895, 139.6917],
        'toronto' => ['America/Toronto', 'en-CA', 43.65107, -79.347015],
    ];
    $read = '[Intl.DateTimeFormat().resolvedOptions().timeZone, navigator.language, headers.acceptLanguage, ...await ('.POSITION.')]';

    foreach ($cities as $method => [$timezone, $locale, $latitude, $longitude]) {
        $page = visit(site().'/echo.php')->from()->{$method}();

        expect($page)->toBeInstanceOf(PendingAwaitablePage::class)
            ->and($page->script('(async () => '.$read.')()'))->toEqual([$timezone, $locale, $locale, $latitude, $longitude, 0]);
    }

    // A setting before `from()` wins; `from()` passes no other call on.
    $berlin = visit(site().'/echo.php')->withLocale('ja-JP')->geolocation(1, 2)->from()->berlin();

    expect($berlin->script('(async () => '.$read.')()'))->toEqual(['Europe/Berlin', 'ja-JP', 'ja-JP', 1, 2, 0])
        // @phpstan-ignore method.notFound
        ->and(fn (): mixed => visit(site().'/echo.php')->from()->withHost('app.localhost'))->toThrow(Error::class, 'Call to undefined method '.From::class.'::withHost()');
});

it('grants the permissions again with the name of an older Chrome when the browser refuses a newer one, as Playwright does', function (): void {
    Worker::newContext([]);
    $granted = [];
    $restore = forgeMessages(workerChrome()->connection(), static function (array $message, ?array $call) use (&$granted): array {
        if (($call['method'] ?? null) !== 'Browser.grantPermissions') {
            return $message;
        }

        $granted[] = data_get($call, 'params.permissions');

        return ['id' => $message['id'], 'error' => ['code' => -32602, 'message' => 'Unknown permission type']];
    });

    try {
        expect(fn (): mixed => Worker::newContext(['permissions' => ['camera', 'local-network-access']]))->toThrow(BrowserException::class, 'Unknown permission type')
            ->and($granted)->toBe([['videoCapture', 'localNetworkAccess', 'localNetwork', 'loopbackNetwork'], ['videoCapture', 'localNetworkAccess']]);
    } finally {
        $restore();
    }
});
