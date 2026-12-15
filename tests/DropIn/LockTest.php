<?php

declare(strict_types=1);

use SorgeIt\PestPluginBrowserCdp\Support\Aliases;
use SorgeIt\PestPluginBrowserCdp\Support\PestPluginBrowser;
use Symfony\Component\Process\Process;

/**
 * The classes of pest-plugin-browser with public methods that `PestPluginBrowser::METHODS` does
 * not list: the traits that `Api\Webpage` takes in, and the inner classes that this package
 * replaces with its own. A new one needs a decision.
 */
const NOT_LISTED = [
    'Api\Concerns\HasWaitCapabilities', 'Api\Concerns\InteractsWithElements', 'Api\Concerns\InteractsWithFrames',
    'Api\Concerns\InteractsWithNetwork', 'Api\Concerns\InteractsWithScreen', 'Api\Concerns\InteractsWithTab', 'Api\Concerns\InteractsWithToolbar',
    'Api\Concerns\InteractsWithViewPort', 'Api\Concerns\MakesConsoleAssertions', 'Api\Concerns\MakesElementAssertions',
    'Api\Concerns\MakesScreenshotAssertions', 'Api\Concerns\MakesUrlAssertions', 'Cleanables\Inertia',
    'Cleanables\Livewire', 'Cleanables\Ziggy', 'Contracts\Cleanable', 'Contracts\HttpServer', 'Contracts\PlaywrightServer',
    'Drivers\LaravelHttpServer', 'Drivers\NullableHttpServer', 'Enums\AccessibilityIssueLevel', 'Enums\BrowserType',
    'Enums\City', 'Enums\Device', 'Exceptions\BrowserExpectationFailedException', 'Execution',
    'Filters\UsesBrowserTestCaseMethodFilter', 'GlobalState', 'Playwright\Artifact', 'Playwright\Browser',
    'Playwright\BrowserFactory', 'Playwright\BrowserLogCollector', 'Playwright\Client', 'Playwright\Concerns\InteractsWithPlaywright', 'Playwright\Context',
    'Playwright\Element', 'Playwright\InitScript', 'Playwright\JSHandle', 'Playwright\Locator', 'Playwright\Page',
    'Playwright\Servers\AlreadyStartedPlaywrightServer', 'Playwright\Servers\PlaywrightNpmServer', 'Playwright\Tracing',
    'Plugin', 'ServerManager', 'Support\AccessibilityFormatter', 'Support\BrowserTestIdentifier', 'Support\ComputeUrl',
    'Support\GuessLocator', 'Support\ImageDiffView', 'Support\JavaScriptSerializer', 'Support\PackageJsonDirectory',
    'Support\Port', 'Support\Screenshot', 'Support\Selector', 'Support\Shell', 'Support\Step', 'Support\Str',
    'Support\Trace', 'Support\TraceReporter',
];

/**
 * The version and commit of a lock of pest-plugin-browser, its names, and the methods by class.
 *
 * @return array{string, string, list<string>, array<string, list<string>>}
 */
function apiLock(int $major): array
{
    $lines = file(__DIR__.'/../Fixtures/pest-plugin-browser-'.$major.'.lock', FILE_IGNORE_NEW_LINES) ?: [];

    if (preg_match('/^# pest-plugin-browser v(\S+) at ([0-9a-f]{40}) \(\d{4}-\d{2}-\d{2}\)$/', (string) array_shift($lines), $head) !== 1) {
        throw new UnexpectedValueException(sprintf('The lock of %d.x names no version and commit in its first line.', $major));
    }

    $names = [];
    $methods = [];

    foreach ($lines as $line) {
        if (preg_match('/^(?:class|trait|interface|enum) (\S+)$/', $line, $name) === 1) {
            $names[] = $name[1];
        } elseif (preg_match('/^method (\S+) ((?:static )?\w+)$/', $line, $method) === 1) {
            $methods[$method[1]][] = $method[2];
        } elseif (preg_match('/^uses \S+ \S+$/', $line) !== 1) {
            throw new UnexpectedValueException(sprintf('The lock of %d.x has a line that is not a name, a method or a trait of another package: "%s"', $major, $line));
        }
    }

    return [$head[1], $head[2], $names, $methods];
}

/**
 * Each list of both locks together, sorted and without duplicates.
 *
 * @param  list<list<string>>  $lists
 * @return list<string>
 */
function union(array $lists): array
{
    $all = array_values(array_unique(array_merge(...$lists)));
    sort($all);

    return $all;
}

/**
 * The output of the tool for a git checkout with the given files below `src/`, tagged `v1.0.0`.
 *
 * @param  array<string, string>  $files
 */
function apiOf(array $files): Process
{
    $checkout = sys_get_temp_dir().'/cdp-api-'.bin2hex(random_bytes(4));

    try {
        foreach ($files as $name => $code) {
            if (! is_dir(dirname($checkout.'/src/'.$name))) {
                mkdir(dirname($checkout.'/src/'.$name), 0o700, true);
            }

            $namespace = trim('Pest\\Browser\\'.str_replace('/', '\\', dirname($name)), '\\.');
            file_put_contents($checkout.'/src/'.$name, "<?php\n\nnamespace ".$namespace.";\n\n".$code);
        }

        // Without the configuration of the user, such as its hooks or a signing key.
        $git = 'git -c user.name=t -c user.email=t@t';
        $alone = ['GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1'];
        new Process(['sh', '-c', 'git init -q && '.$git.' add . && '.$git.' commit -q -m t && '.$git.' tag v1.0.0'], $checkout, $alone)->mustRun();

        $tool = new Process([PHP_BINARY, __DIR__.'/../Tools/api.php', $checkout], env: $alone);
        $tool->run();

        return $tool;
    } finally {
        new Process(['rm', '-rf', $checkout])->mustRun();
    }
}

it('knows the versions of the locks of pest-plugin-browser 4.x and 5.x', function (): void {
    expect([apiLock(4)[0], apiLock(5)[0]])->toBe(PestPluginBrowser::VERSIONS);
});

it('lists each public method of the classes of pest-plugin-browser 4.x and 5.x that it mirrors, as the locks hold them', function (): void {
    [, , , $four] = apiLock(4);
    [, , , $five] = apiLock(5);
    $listed = [];
    $locked = [];

    foreach (PestPluginBrowser::METHODS as $class => $methods) {
        sort($methods);
        $listed[$class] = $methods;
        $locked[$class] = union([$four[$class] ?? [], $five[$class] ?? []]);
    }

    expect($listed)->toBe($locked);
});

it('decides for each class of pest-plugin-browser 4.x and 5.x with public methods whether it mirrors them', function (): void {
    $classes = union([array_keys(apiLock(4)[3]), array_keys(apiLock(5)[3])]);

    expect(union([array_keys(PestPluginBrowser::METHODS), NOT_LISTED]))->toBe($classes)
        ->and(array_values(array_intersect(array_keys(PestPluginBrowser::METHODS), NOT_LISTED)))->toBe([]);
});

it('lists each name of pest-plugin-browser 4.x and 5.x in Aliases::NAMES, as the locks hold them', function (): void {
    $names = Aliases::NAMES;
    sort($names);

    expect($names)->toBe(union([apiLock(4)[2], apiLock(5)[2]]));
});

it('reads the names and public methods of a class with its traits, and the trait of another package as a line of its own', function (): void {
    $tool = apiOf([
        'Concerns/Clicks.php' => 'trait Clicks { public function click(): void {} public function hover(): void {} protected function aim(): void {} }',
        'Page.php' => "use Pest\\Browser\\Concerns\\Clicks;\nuse \\Pest\\Plugins\\Concerns\\HandleArguments as Arguments;\n\n#[\\Attribute]\nfinal class Page { use Clicks, Arguments; public static function make(): self {} function url(): string {} public function &list(): array {} private function hide(): void {} public function __call(\$name, \$arguments) {} protected function hover(): void {} public static function click(): void {} }",
        'Mode.php' => "enum Mode: string { case Dark = 'dark'; public function label(): string { return \"{\$this->value}\"; } }",
    ]);

    expect($tool->getExitCode())->toBe(0, $tool->getErrorOutput())
        ->and(array_slice(explode("\n", trim($tool->getOutput())), 1))->toBe([
            'trait Concerns\Clicks',
            'enum Mode',
            'class Page',
            'method Concerns\Clicks click',
            'method Concerns\Clicks hover',
            'method Mode label',
            'uses Page Pest\Plugins\Concerns\HandleArguments',
            'method Page list',
            'method Page static click',
            'method Page static make',
            'method Page url',
        ]);
});

it('stops with a message at a form of PHP it does not read, not with a short lock', function (string $code, string $message): void {
    $tool = apiOf(['Page.php' => $code]);

    expect($tool->getExitCode())->not->toBe(0)
        ->and($tool->getErrorOutput().$tool->getOutput())->toContain($message);
})->with([
    'a trait with `as`' => ["trait Clicks { public function click(): void {} }\nfinal class Page { use Clicks { click as public tap; } }", 'adapts a trait'],
    'two imports in one `use`' => ["use A\\B, C\\D;\nfinal class Page {}", 'imports more than one name'],
    'a group import' => ["use A\\{B, C};\nfinal class Page {}", 'imports more than one name'],
    'a parent in the package' => ["class Base { public function url(): void {} }\nfinal class Page extends Base {}", 'does not read inherited methods'],
]);
