<?php

declare(strict_types=1);

use Pest\Browser\Api\AwaitableWebpage as OriginalAwaitableWebpage;
use Pest\Browser\Browsable;
use Pest\Browser\Playwright\Playwright as OriginalPlaywright;
use SorgeIt\PestPluginBrowserCdp\Api\AwaitableWebpage;
use SorgeIt\PestPluginBrowserCdp\Configuration;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\Support\Aliases;
use Symfony\Component\Process\Process;

it('gives each name of pest-plugin-browser that this package has to its class, before anyone asks for it', function (string $short): void {
    /** @var class-string $original the first expectation shows it, before the second reads it */
    $original = Aliases::ORIGINAL.$short;

    // Without autoload: a type check, such as the return type of Pest's visit(), loads nothing.
    expect(class_exists($original, false) || trait_exists($original, false) || enum_exists($original, false))->toBeTrue()
        ->and(new ReflectionClass($original)->getName())->toBe(Aliases::OURS.$short);
})->with(['Api\ArrayablePendingAwaitablePage', 'Api\AwaitableWebpage', 'Api\From', 'Api\On', 'Api\PendingAwaitablePage', 'Api\Webpage', 'Browsable', 'Configuration', 'Enums\City', 'Enums\ColorScheme', 'Enums\Device', 'Exceptions\BrowserAlreadyClosedException', 'Exceptions\BrowserExpectationFailedException', 'Execution', 'Playwright\Browser', 'Playwright\Client', 'Playwright\Context', 'Playwright\Element', 'Playwright\InitScript', 'Playwright\JSHandle', 'Playwright\Locator', 'Playwright\Page', 'Playwright\Playwright', 'Plugin', 'Support\GuessLocator', 'Support\JavaScriptSerializer', 'Support\Screenshot', 'Support\Selector']);

it('registers the names and Browsable for the test cases when Composer loads the package', function (): void {
    [$output] = php(<<<'CODE'
        $traits = array_map(static fn (Closure $callable): mixed => new ReflectionFunction($callable)->getClosureUsedVariables()['traits'] ?? null, Pest\Plugin::$callables);
        echo json_encode([class_exists('Pest\Browser\Playwright\Playwright', false), in_array([SorgeIt\PestPluginBrowserCdp\Browsable::class], $traits, true)]);
        CODE);

    expect($output)->toBe('[true,true]');
});

it('loads no class of the package when Composer loads the package in a mutant run of Pest Mutate on a file of the package, and registers the names in the boot of the plugin', function (): void {
    // Pest Mutate puts the mutated file in place in the boot of its plugin: a class loaded before
    // stays the original, and its mutants survive each test.
    [$output] = php(<<<'CODE'
        $ours = array_values(array_filter([...get_declared_classes(), ...get_declared_interfaces(), ...get_declared_traits()], static fn (string $name): bool => str_starts_with($name, 'SorgeIt\\PestPluginBrowserCdp\\')));
        $before = class_exists('Pest\Browser\Playwright\Playwright', false);
        Pest\TestSuite::getInstance(getcwd(), 'tests');
        new SorgeIt\PestPluginBrowserCdp\Plugin()->boot();
        echo json_encode([$ours, $before, class_exists('Pest\Browser\Playwright\Playwright', false)]);
        CODE, ['PEST_MUTATION_TESTING' => (string) realpath(__DIR__.'/../../src/Api/TestableLivewire.php')]);

    expect($output)->toBe('[[],false,true]');
});

it('registers the names when Composer loads the package in a mutant run of Pest Mutate on a file of the app, so tests/Pest.php can call pest()->browser()', function (): void {
    // Pest loads `tests/Pest.php` before any plugin boots, and the README sets the timeout there.
    [$output] = php(<<<'CODE'
        pest()->browser()->timeout(10_000);
        echo json_encode(Pest\Browser\Playwright\Playwright::timeout());
        CODE, ['PEST_MUTATION_TESTING' => __FILE__]);

    expect($output)->toBe('10000');
});

it('fails a test on a mutant of a class of the package in a mutant run of Pest Mutate, and passes it on the original', function (): void {
    // Pest Mutate starts its stream wrapper in its boot, after `tests/Pest.php`, from
    // `PEST_MUTATION_TESTING` and `PEST_MUTATION_FILE` in `getenv()`. Without them there, each
    // mutant runs as the original.
    $original = (string) realpath(__DIR__.'/../../src/Support/Url.php');
    $mutant = sys_get_temp_dir().'/cdp-url-'.bin2hex(random_bytes(6)).'.php';
    file_put_contents($mutant, str_replace("=> 'https://'.\$url", "=> 'http://'.\$url", (string) file_get_contents($original)));
    $parallel = array_filter(getenv(), static fn (string $name): bool => in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true) || str_starts_with($name, 'PEST_PARALLEL_GLOBAL_'), ARRAY_FILTER_USE_KEY);
    $run = static fn (string $file): Process => new Process(
        [PHP_BINARY, 'vendor/bin/pest', '--colors=never', 'tests/DropIn/ApiTest.php', '--filter=opens a full URL as given'],
        dirname(__DIR__, 2),
        [...array_map(static fn (): false => false, $parallel), 'PEST_MUTATION_TESTING' => $original, 'PEST_MUTATION_FILE' => $file],
        timeout: 60,
    );

    try {
        expect($run($mutant)->run())->not->toBe(0)
            ->and($run($original)->run())->toBe(0);
    } finally {
        unlink($mutant);
    }
});

it('registers the names a second time without a warning, also of an interface and a trait', function (): void {
    $warnings = [];
    set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
        $warnings[] = $message;

        return true;
    });

    try {
        Aliases::register();
    } finally {
        restore_error_handler();
    }

    expect($warnings)->toBe([])
        ->and(trait_exists(Browsable::class, false))->toBeTrue();
});

it('gives no name to a class the original does not have, and none the package lacks', function (string $name): void {
    expect(class_exists($name))->toBeFalse();
})->with([
    'an inner class of this package' => 'Pest\Browser\Cdp\Chrome',
    'a class of the original that is out of scope' => 'Pest\Browser\Exceptions\ServerNotFoundException',
    'a class of this package the original does not have' => 'Pest\Browser\Playwright\Keyboard',
]);

it('runs a test written for pest-plugin-browser unchanged', function (): void {
    // Pest's own visit() checks for Pest\Browser\Configuration and returns its own type names.
    $page = visit(site().'/index.html');
    OriginalPlaywright::setTimeout(5_000);

    expect($page->url())->toBe(site().'/index.html')
        ->and($page->waitForEvent('load'))->toBeInstanceOf(OriginalAwaitableWebpage::class)
        ->and($page->waitForEvent('load'))->toBeInstanceOf(AwaitableWebpage::class)
        ->and(OriginalPlaywright::timeout())->toBe(Playwright::timeout())
        ->and(pest()->browser())->toBeInstanceOf(Configuration::class);
});
