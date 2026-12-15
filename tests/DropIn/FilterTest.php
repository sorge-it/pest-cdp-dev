<?php

declare(strict_types=1);

use Pest\Factories\TestCaseMethodFactory;
use Pest\TestSuite;
use SorgeIt\PestPluginBrowserCdp\Filters\UsesBrowserTestCaseMethodFilter;
use SorgeIt\PestPluginBrowserCdp\Support\BrowserTestIdentifier;

it('takes a test that calls visit(), also of Livewire, as a browser test, as pest-plugin-browser does', function (): void {
    $browserTest = static fn (Closure $closure): bool => BrowserTestIdentifier::isBrowserTest(new TestCaseMethodFactory(__FILE__, $closure));

    // Each closure on a line of its own: the identifier reads the lines of the closure.
    expect($browserTest(static fn (): mixed => visit('/')))->toBeTrue()
        ->and($browserTest(static fn (): mixed => Livewire::visit('/')))->toBeTrue()
        // As in 5.3.0: `Livewire::test()` also names the test of livewire/livewire without a browser.
        ->and($browserTest(static fn (): mixed => Livewire::test('counter')))->toBeFalse()
        ->and($browserTest(fn (): mixed => $this->visit('/')))->toBeFalse()
        ->and($browserTest(static fn (): int => 1))->toBeFalse()
        // A function of PHP has no file to read.
        ->and($browserTest(strlen(...)))->toBeFalse();
});

it('takes visit() after white space, a parenthesis, a comma or a colon as a browser test, and not after any other token, as 5.3.0 does', function (): void {
    $directory = sys_get_temp_dir().'/cdp-identifier-'.bin2hex(random_bytes(6));
    mkdir($directory);
    // Each closure from a file of its own, which Pint does not format: the identifier reads it there.
    $browserTest = static function (string $code, int $index) use ($directory): bool {
        $file = $directory.'/'.$index.'.php';
        file_put_contents($file, "<?php\n\nreturn static fn (bool \$page): mixed => ".$code.";\n");
        $closure = require $file;
        assert($closure instanceof Closure);

        return BrowserTestIdentifier::isBrowserTest(new TestCaseMethodFactory($file, $closure));
    };
    $codes = [
        "visit('/')", "print_r(visit('/'), true)", "[1,visit('/')]", "\$page ? 1 :visit('/')",
        "[visit('/')]", "!visit('/')", "\$page ?visit('/') : 1", "\$page.visit('/')", "\$page=visit('/')",
    ];

    try {
        $read = array_map($browserTest, $codes, array_keys($codes));
    } finally {
        removeTree($directory);
    }

    expect($read)->toBe([true, true, true, true, false, false, false, false, false]);
});

it('runs __markAsBrowserTest() before each browser test, and removes the screenshots and traces of the run before once, not in a worker', function (): void {
    $suite = TestSuite::getInstance();
    $root = $suite->rootPath;
    $cleaned = new ReflectionProperty(UsesBrowserTestCaseMethodFilter::class, 'cleaned');
    // Under --parallel, this test runs in a worker itself.
    $paratest = array_key_exists('PARATEST', $_SERVER) ? [$_SERVER['PARATEST']] : [];
    $directory = userDataDirectories();
    $screenshots = $directory.'/'.$suite->testPath.'/Browser/Screenshots';
    $traces = $directory.'/'.$suite->testPath.'/Browser/Traces';
    mkdir($screenshots, 0o755, true);
    mkdir($traces, 0o755, true);
    touch($screenshots.'/before.png');
    touch($traces.'/before.zip');
    $browser = new TestCaseMethodFactory($directory.'/'.$suite->testPath.'/Browser/ExampleTest.php', static fn (): int => 1);
    $other = new TestCaseMethodFactory(__FILE__, static fn (): int => 1);

    try {
        $suite->rootPath = $directory;
        $cleaned->setValue(null, false);
        $filter = new UsesBrowserTestCaseMethodFilter;

        $_SERVER['PARATEST'] = '1';
        $accepted = [$filter->accept($browser)];
        $inWorker = [...entries($screenshots), ...entries($traces)];
        $ranInWorker = UsesBrowserTestCaseMethodFilter::ran();

        unset($_SERVER['PARATEST']);
        $accepted[] = $filter->accept($other);
        $accepted[] = $filter->accept($browser);
        $first = [file_exists($screenshots), file_exists($traces), UsesBrowserTestCaseMethodFilter::ran()];
        mkdir($screenshots, 0o755, true);
        touch($screenshots.'/later.png');
        $accepted[] = $filter->accept($browser);

        expect($accepted)->toBe([true, true, true, true])
            ->and($inWorker)->toBe(['before.png', 'before.zip'])
            ->and($ranInWorker)->toBeFalse()
            ->and($first)->toBe([false, false, true])
            ->and(entries($screenshots))->toBe(['later.png'])
            ->and($browser->proxies->count('__markAsBrowserTest'))->toBe(3)
            ->and($other->proxies->count('__markAsBrowserTest'))->toBe(0);
    } finally {
        unset($_SERVER['PARATEST']);

        if ($paratest !== []) {
            $_SERVER['PARATEST'] = $paratest[0];
        }

        $suite->rootPath = $root;
        $cleaned->setValue(null, true);
        removeTree($directory.'/'.$suite->testPath);
    }
});
