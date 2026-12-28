<?php

declare(strict_types=1);

use HeadlessChromium\Communication\Connection;
use HeadlessChromium\Communication\Socket\SocketInterface;
use HeadlessChromium\Communication\Socket\WaitForDataInterface;
use Pest\Browser\Api\PendingAwaitablePage;
use Pest\Browser\Playwright\Client;
use Pest\Mutate\Support\StreamWrapper;
use Pest\Plugins\Snapshot as SnapshotPlugin;
use Pest\TestSuite;
use PHPUnit\Framework\ExpectationFailedException;
use PHPUnit\Framework\TestCase as PHPUnitTestCase;
use PHPUnit\Runner\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\RawCodeCoverageData;
use SorgeIt\HttpServer\Server;
use SorgeIt\PestPluginBrowserCdp\Cdp\Chrome;
use SorgeIt\PestPluginBrowserCdp\Cdp\Quietly;
use SorgeIt\PestPluginBrowserCdp\Cdp\Worker;
use SorgeIt\PestPluginBrowserCdp\Chromium;
use SorgeIt\PestPluginBrowserCdp\Filters\UsesBrowserTestCaseMethodFilter;
use SorgeIt\PestPluginBrowserCdp\Playwright\Context;
use SorgeIt\PestPluginBrowserCdp\Playwright\Page;
use SorgeIt\PestPluginBrowserCdp\Playwright\Playwright;
use SorgeIt\PestPluginBrowserCdp\ServerManager;
use SorgeIt\PestPluginBrowserCdp\Support\Screenshot;
use SorgeIt\PestPluginBrowserCdp\Support\Trace;
use SorgeIt\PestPluginBrowserCdp\Support\TraceReporter;
use SorgeIt\PestPluginBrowserCdp\Tests\App\TestCase as AppTestCase;
use SorgeIt\PestPluginBrowserCdp\Tests\Example\TestCase as ExampleTestCase;
use SorgeIt\PestPluginBrowserCdp\Tests\TestCase;
use Symfony\Component\Process\Process;

// Symfony Process passes `$_ENV` and `$_SERVER` to a child. The variables of a mutant run leave
// both, so each child runs as outside a mutant run; `getenv()` keeps them for Pest Mutate.
if (getenv('PEST_MUTATION_TESTING') !== false) {
    foreach (['PEST_MUTATION_TESTING', 'PEST_MUTATION_FILE'] as $name) {
        unset($_ENV[$name], $_SERVER[$name]);
    }
}

// The timeout and the flags are settings of the whole run; a test that changes one must not
// change the next one.
pest()->beforeEach(function (): void {
    Playwright::setTimeout(5_000);
    Chromium::reset();
})->afterEach(function (): void {
    // Many tests fail an assertion on purpose, and a failure saves a screenshot as in
    // pest-plugin-browser; the suite leaves none behind, nor a snapshot or a diff view.
    failureScreenshot();
    removeSnapshots();
    Trace::cleanup();
})->in('DropIn', 'Browser', 'Page', 'Resilience', 'App', 'Example');

uses(AppTestCase::class)->in('App');
uses(ExampleTestCase::class)->in('Example/Laravel');
pest()->extend(TestCase::class)->in('DropIn', 'Browser', 'Page', 'Resilience', 'License', 'Scope', 'Example/WithoutLaravel');

// The example without Laravel reads the URL of its app from APP_URL, as the README says.
pest()->beforeEach(function (): void {
    putenv('APP_URL='.site());
})->afterEach(function (): void {
    putenv('APP_URL');
})->in('Example/WithoutLaravel');

// A run of the fixtures has the root of this checkout. It leaves the screenshots alone: the run
// that started it writes there.
if (getenv('CDP_WORKER_FIXTURES') === '1') {
    new ReflectionProperty(UsesBrowserTestCaseMethodFilter::class, 'cleaned')->setValue(null, true);
}

// A run that `tests/DropIn/OptionsTest.php` starts with `diff()` in this file, which Pest loads
// before it hands the arguments to its plugins.
if (getenv('CDP_WORKER_FIXTURES') === '1' && getenv('CDP_DIFF') === '1') {
    pest()->browser()->diff();
}

// A run that `tests/Page/TraceTest.php` starts with `trace()` or `trace(false)` in this file.
if (getenv('CDP_WORKER_FIXTURES') === '1' && in_array(getenv('CDP_TRACE'), ['open', 'closed'], true)) {
    pest()->browser()->trace(getenv('CDP_TRACE') === 'open');
}

// A run that `tests/DropIn/DebugTest.php` starts with `debug()` in this file.
if (getenv('CDP_WORKER_FIXTURES') === '1' && getenv('CDP_DEBUG') === '1') {
    pest()->browser()->debug();
}

// The fixtures need the options, signals and input of the run that starts them.
pest()->beforeEach(function (): void {
    if (getenv('CDP_WORKER_FIXTURES') !== '1') {
        $this->markTestSkipped('Runs only from a test that starts its own run of Pest.');
    }
})->in('Fixtures');

/**
 * The message of the failed expectation of the call. A call that does not fail is a failure of
 * the test itself, not an empty message.
 */
function failure(callable $call): string
{
    try {
        $call();
    } catch (ExpectationFailedException $expectationFailedException) {
        return $expectationFailedException->getMessage();
    }

    throw new RuntimeException('The call did not fail.');
}

/**
 * The page of `visit()`, open and loaded: it opens at its first call, so a short timeout that the
 * test sets after it applies only to the call that the test checks.
 *
 * @param  array<string, mixed>  $options  the options of `visit()`
 */
function opened(string $url, array $options = []): PendingAwaitablePage
{
    $page = visit($url, $options);
    $page->url();

    return $page;
}

/**
 * The messages of the deprecations that the call reports.
 *
 * @return list<string>
 */
function deprecations(Closure $call): array
{
    $messages = [];
    set_error_handler(static function (int $level, string $message) use (&$messages): bool {
        $messages[] = $message;

        return true;
    }, E_DEPRECATED | E_USER_DEPRECATED);

    try {
        $call();
    } finally {
        restore_error_handler();
    }

    return $messages;
}

/**
 * `frames.html`, open, with the frame of another site in its own process, as under site isolation.
 * The scale factor is 1: Chrome lays out such a frame at half its size under a factor of 2.
 */
function framesPage(): PendingAwaitablePage
{
    Chromium::addArguments('--site-per-process');
    $page = visit(site().'/frames.html', ['deviceScaleFactor' => 1]);
    $page->url();

    return $page;
}

/**
 * The message up to the picture of the page. The picture has the timeout of the page, so on a
 * loaded host it can miss it, and the message then ends before it.
 */
function withoutPicture(string $message): string
{
    return (string) preg_replace('/ A screenshot of the page has been saved to \[[^\]]+\]\..*$/s', '', $message);
}

/**
 * The rows of the README table with this head, each as its cells.
 *
 * @return list<list<string>>
 */
function readmeTable(string $head, ?string $text = null): array
{
    $text ??= (string) file_get_contents(__DIR__.'/../README.md');
    $rule = '|'.str_repeat('---|', substr_count($head, '|') - 1);
    preg_match('/^'.preg_quote($head, '/').'\n'.preg_quote($rule, '/').'\n((?:\|.*\|\n)+)/m', $text, $table);

    if (! isset($table[1])) {
        throw new RuntimeException('The README has no table with the head '.$head);
    }

    return array_map(static fn (string $row): array => array_map(trim(...), explode(' | ', trim($row, '| '))), explode("\n", trim($table[1])));
}

/**
 * The first code block of this language after the line of the README, such as a heading, without
 * its fences.
 */
function readmeBlock(string $line, string $language = 'php'): string
{
    $readme = (string) file_get_contents(__DIR__.'/../README.md');
    $section = strpos($readme, "\n".$line."\n");

    if ($section === false) {
        throw new RuntimeException('The README has no line '.$line);
    }

    $start = (int) strpos($readme, '```'.$language."\n", $section) + mb_strlen($language) + 4;

    return substr($readme, $start, (int) strpos($readme, "```\n", $start) - $start);
}

/**
 * The anchors of the headings of a Markdown text, as GitHub makes them: lower case, no punctuation
 * but `-` and `_`, each space a `-`, and `-1`, `-2` for the second and third heading of one name.
 * A line in a code block is not a heading.
 *
 * @return list<string>
 */
function headingAnchors(string $markdown): array
{
    $text = (string) preg_replace('/^ *```.*?^ *```/ms', '', $markdown);
    preg_match_all('/^#+ (.+)$/m', $text, $headings);
    $anchors = [];
    $seen = [];

    foreach ($headings[1] as $heading) {
        $anchor = str_replace(' ', '-', (string) preg_replace('/[^\p{L}\p{N}\p{M}_\- ]/u', '', mb_strtolower(trim($heading))));
        $seen[$anchor] = ($seen[$anchor] ?? -1) + 1;
        $anchors[] = $seen[$anchor] === 0 ? $anchor : $anchor.'-'.$seen[$anchor];
    }

    return $anchors;
}

/**
 * Checks the README table of rules under the heading: ids of the letter from 1, each with one test;
 * a peer of the layers; an original that links PRs or commits of pest-plugin-browser, issues of Pest or Playwright.
 *
 * @param  list<int>  $layers  the numbers of the layers of the table of peers
 */
function expectRules(string $heading, string $letter, array $layers): void
{
    $readme = (string) file_get_contents(__DIR__.'/../README.md');
    preg_match('/^### '.preg_quote($heading, '/').'\n(.*?)(?=^##)/ms', $readme, $section);
    $rows = readmeTable('| # | What the package does | Peer | Original |', $section[1] ?? '');
    $peers = [];

    foreach (readmeTable('| # | Layer | Who calls whom | Peers, from the outside in |', $readme) as $layer) {
        if (in_array((int) $layer[0], $layers, true)) {
            array_push($peers, ...array_map(static fn (string $peer): string => (string) preg_replace('/ \(.*\)$/', '', $peer), explode(', ', $layer[3])));
        }
    }

    $link = '(?:\[pest-plugin-browser #(\d+)\]\(https:\/\/github\.com\/pestphp\/pest-plugin-browser\/pull\/\1\)|\[Pest #(\d+)\]\(https:\/\/github\.com\/pestphp\/pest\/issues\/\2\)|\[Playwright #(\d+)\]\(https:\/\/github\.com\/microsoft\/playwright\/issues\/\3\)|\[pest-plugin-browser ([0-9a-f]{7})\]\(https:\/\/github\.com\/pestphp\/pest-plugin-browser\/commit\/\4[0-9a-f]{33}\))';

    expect($rows)->each->toHaveCount(4)
        ->and(array_merge(...$rows))->each->not->toBe('')
        ->and(array_column($rows, 0))->toBe(array_map(static fn (int $n): string => $letter.$n, range(1, count($rows))))
        ->and(testIds($letter))->toBe(array_column($rows, 0))
        ->and(array_column($rows, 2))->each->toBeIn($peers);

    foreach (array_column($rows, 3) as $original) {
        expect(explode(', ', $original))->each->toMatch('/\A'.$link.'\z/');
    }
}

/**
 * The ids with this letter that the names of the tests carry, such as `(A3)`, in the order of
 * their numbers.
 *
 * @return list<string>
 */
function testIds(string $letter): array
{
    $ids = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__, FilesystemIterator::SKIP_DOTS)) as $file) {
        assert($file instanceof SplFileInfo);

        if (str_ends_with($file->getPathname(), 'Test.php')) {
            preg_match_all("/^it\\('[^']*\\((".$letter."\\d+)\\)'/m", (string) file_get_contents($file->getPathname()), $named);
            array_push($ids, ...$named[1]);
        }
    }

    sort($ids, SORT_NATURAL);

    return $ids;
}

/**
 * The version and commit of a lock of pest-plugin-browser, its names, and the methods by class.
 *
 * @return array{string, string, list<string>, array<string, list<string>>}
 */
function apiLock(int $major): array
{
    $lines = file(__DIR__.'/Fixtures/pest-plugin-browser-'.$major.'.lock', FILE_IGNORE_NEW_LINES) ?: [];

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
 * @return array<string, mixed>
 */
function composerJson(): array
{
    /** @var array<string, mixed> $json the manifest is an object */
    $json = json_decode((string) file_get_contents(__DIR__.'/../composer.json'), true, flags: JSON_THROW_ON_ERROR);

    return $json;
}

/**
 * Each PHP file below the directory, as its path. Not below `Screenshots`: another worker of the
 * run writes and removes directories there.
 *
 * @return list<string>
 */
function phpFilesBelow(string $directory): array
{
    $files = [];
    $tree = new RecursiveCallbackFilterIterator(
        new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
        static fn (SplFileInfo $file): bool => $file->getFilename() !== 'Screenshots',
    );

    foreach (new RecursiveIteratorIterator($tree) as $file) {
        assert($file instanceof SplFileInfo);

        if (str_ends_with($file->getPathname(), '.php')) {
            $files[] = $file->getPathname();
        }
    }

    return $files;
}

/**
 * Each class-like (class, interface, enum, trait) that a file of src/ declares, by its full name.
 * Read from the tokens, not loaded: a script such as `watchdog.php` would run in the test process.
 *
 * @return list<string>
 */
function sourceClasses(): array
{
    $classes = [];

    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(__DIR__.'/../src', FilesystemIterator::SKIP_DOTS)) as $file) {
        assert($file instanceof SplFileInfo);

        if (! str_ends_with($file->getPathname(), '.php')) {
            continue;
        }

        $tokens = PhpToken::tokenize((string) file_get_contents($file->getPathname()));
        $code = array_values(array_filter($tokens, static fn (PhpToken $token): bool => ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT])));
        $namespace = '';

        foreach ($code as $n => $token) {
            if ($token->is(T_NAMESPACE)) {
                $namespace = $code[$n + 1]->is([T_STRING, T_NAME_QUALIFIED]) ? $code[$n + 1]->text.'\\' : '';
            } elseif ($token->is([T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM]) && ! ($code[$n - 1] ?? null)?->is([T_DOUBLE_COLON, T_NEW]) && ($code[$n + 1] ?? null)?->is(T_STRING)) {
                $classes[] = $namespace.$code[$n + 1]->text;
            }
        }
    }

    // A class that the autoloader cannot find stays unseen by a check through `is_subclass_of()`.
    foreach ($classes as $class) {
        if (! class_exists($class) && ! interface_exists($class) && ! trait_exists($class)) {
            throw new RuntimeException($class.' is declared in src/, but not in the file of its name.');
        }
    }

    sort($classes);

    return $classes;
}

/**
 * The colour of a pixel of a picture as `#rrggbb`.
 */
function pixel(GdImage $image, int $x, int $y): string
{
    return sprintf('#%06x', imagecolorat($image, $x, $y) & 0xFFFFFF);
}

/**
 * The name of the picture that a failure of the running test saved, and the picture removed;
 * null when there is none.
 */
function failureScreenshot(): ?string
{
    $name = Screenshot::name();
    $path = Screenshot::path($name);

    if (! is_file($path)) {
        return null;
    }

    unlink($path);

    return $name;
}

/**
 * The snapshot file of Pest for the call of `toMatchSnapshot()` with this number in the test.
 */
function snapshotFile(int $call): string
{
    $suite = TestSuite::getInstance();
    $tests = $suite->rootPath.'/'.$suite->testPath;
    $file = substr($suite->getFilename(), strlen($tests) + 1, -strlen('.php'));

    return sprintf('%s/.pest/snapshots/%s/%s%s.snap', $tests, $file, $suite->getDescription(), $call > 1 ? '__'.$call : '');
}

/**
 * Writes the snapshot of the call with this number.
 */
function writeSnapshot(int $call, string $content): void
{
    if (! is_dir(dirname(snapshotFile($call)))) {
        mkdir(dirname(snapshotFile($call)), 0o755, true);
    }

    file_put_contents(snapshotFile($call), $content);
}

/**
 * Runs the call as `--update-snapshots` does on Pest 5, so that a missing snapshot is created also
 * under CI; Pest 4 always creates it.
 *
 * @return list<string> the changes that Pest noted, which go
 */
function creatingSnapshots(Closure $call): array
{
    $plugin = new ReflectionClass(SnapshotPlugin::class);
    $update = $plugin->hasProperty('updateSnapshots') ? $plugin->getProperty('updateSnapshots') : null;
    $before = $update?->getValue();
    $update?->setValue(null, true);

    try {
        $call();
    } finally {
        $update?->setValue(null, $before);
    }

    return snapshotChanges();
}

/**
 * The changes of snapshots that the test noted, removed: Pest marks a test with changes incomplete.
 *
 * @return list<string>
 */
function snapshotChanges(): array
{
    $test = TestSuite::getInstance()->test;
    assert($test instanceof PHPUnitTestCase);
    $changes = new ReflectionProperty($test, '__snapshotChanges');
    /** @var list<string> $noted */
    $noted = $changes->getValue($test);
    $changes->setValue($test, []);

    return $noted;
}

/**
 * Removes the snapshots and the diff views of the running test, by their exact names: workers of
 * a parallel run share the directories. The empty snapshot directories go up to `tests`.
 */
function removeSnapshots(): void
{
    $own = '/^'.preg_quote(TestSuite::getInstance()->getDescription(), '/').'(?:__\d+)?\.(?:snap|html)$/';
    $snapshots = dirname(snapshotFile(1));
    $views = Screenshot::dir().'/ImageDiffView';

    foreach ([$snapshots, $views] as $directory) {
        foreach (is_dir($directory) ? entries($directory) : [] as $entry) {
            if (preg_match($own, $entry) === 1) {
                Quietly::run(static fn (): bool => unlink($directory.'/'.$entry));
            }
        }
    }

    // The directory of the diff views stays for another worker; the run after removes it. A
    // snapshot directory that another test fills or removes meanwhile stays, or is gone.
    for ($level = 0, $directory = $snapshots; $level < 4 && Quietly::run(static fn (): bool => rmdir($directory)); $level++) {
        $directory = dirname($directory);
    }
}

/**
 * Runs the call under the stream wrapper of Pest Mutate. In a mutant run, with the file of the
 * mutant, so that a class that loads in the call still loads from the mutant; the wrapper stays.
 *
 * @template T
 *
 * @param  Closure(): T  $call
 * @return T
 */
function underMutateWrapper(Closure $call): mixed
{
    $mutant = getenv('PEST_MUTATION_TESTING');
    StreamWrapper::start($mutant === false ? __FILE__ : $mutant, $mutant === false ? __FILE__ : (string) getenv('PEST_MUTATION_FILE'));

    try {
        return $call();
    } finally {
        if ($mutant === false) {
            StreamWrapper::disable();
        }
    }
}

/**
 * Runs the call without a stream wrapper on `file`, also in a mutant run.
 *
 * @template T
 *
 * @param  Closure(): T  $call
 * @return T
 */
function withoutMutateWrapper(Closure $call): mixed
{
    if (getenv('PEST_MUTATION_TESTING') === false) {
        return $call();
    }

    StreamWrapper::disable();

    try {
        return $call();
    } finally {
        StreamWrapper::enable();
    }
}

/**
 * A new empty directory for the user data directories of one test; another worker never writes
 * into it.
 */
function userDataDirectories(): string
{
    $directory = __DIR__.'/../.tmp/profiles/'.bin2hex(random_bytes(6));
    mkdir($directory, 0o755, true);
    // Only when empty: a profile left inside is a failure the test reports.
    register_shutdown_function(static fn (): bool => is_dir($directory) && entries($directory) === [] && rmdir($directory));

    return $directory;
}

/**
 * @return list<string>
 */
function entries(string $directory): array
{
    return array_values(array_diff(scandir($directory) ?: [], ['.', '..']));
}

/**
 * The entries of a ZIP archive by their names, read as the trace viewer reads them: through the
 * central directory, also of ZIP64, each entry stored or compressed with deflate, its CRC-32
 * checked.
 *
 * @return array<string, string>
 */
function zipEntries(string $file): array
{
    $bytes = (string) file_get_contents($file);
    $end = strrpos($bytes, "PK\x05\x06");
    assert($end !== false, 'The file '.$file.' has no end of a central directory.');
    /** @var array{count: int, offset: int} $directory */
    $directory = unpack('x10/vcount/x4/Voffset', $bytes, $end);

    // ZIP64: the locator before the end names the record with the count and the offset.
    if ($directory['count'] === 0xFFFF || $directory['offset'] === 0xFFFFFFFF) {
        /** @var array{signature: int, record: int} $locator */
        $locator = unpack('Vsignature/x4/Precord', $bytes, $end - 20);
        assert($locator['signature'] === 0x07064B50);
        /** @var array{signature: int, count: int, offset: int} $directory */
        $directory = unpack('Vsignature/x28/Pcount/x8/Poffset', $bytes, $locator['record']);
        assert($directory['signature'] === 0x06064B50);
    }

    $entries = [];
    $at = $directory['offset'];

    for ($index = 0; $index < $directory['count']; $index++) {
        /** @var array{signature: int, method: int, crc: int, compressed: int, size: int, name: int, extra: int, comment: int, local: int} $entry */
        $entry = unpack('Vsignature/x6/vmethod/x4/Vcrc/Vcompressed/Vsize/vname/vextra/vcomment/x8/Vlocal', $bytes, $at);
        assert($entry['signature'] === 0x02014B50);
        $name = substr($bytes, $at + 46, $entry['name']);
        $entry = [...$entry, ...zip64Fields($entry, substr($bytes, $at + 46 + $entry['name'], $entry['extra']))];
        /** @var array{signature: int, name: int, extra: int} $local */
        $local = unpack('Vsignature/x22/vname/vextra', $bytes, $entry['local']);
        assert($local['signature'] === 0x04034B50);
        $data = substr($bytes, $entry['local'] + 30 + $local['name'] + $local['extra'], $entry['compressed']);
        $content = $entry['method'] === 8 ? gzinflate($data) : $data;
        assert(is_string($content) && strlen($content) === $entry['size'] && crc32($content) === $entry['crc'], 'The entry '.$name.' is broken.');
        $entries[$name] = $content;
        $at += 46 + $entry['name'] + $entry['extra'] + $entry['comment'];
    }

    return $entries;
}

/**
 * The size, the compressed size and the offset of an entry of a central directory that its extra
 * field of ZIP64 holds: each field of four bytes that is 0xFFFFFFFF, in that order.
 *
 * @param  array{size: int, compressed: int, local: int}  $entry
 * @return array<string, int>
 */
function zip64Fields(array $entry, string $extra): array
{
    $fields = [];

    for ($at = 0; $at + 4 <= strlen($extra); $at += 4 + $length) {
        /** @var array{id: int, length: int} $block */
        $block = unpack('vid/vlength', $extra, $at);
        $length = $block['length'];

        if ($block['id'] !== 1) {
            continue;
        }

        $values = array_values((array) unpack('P*', substr($extra, $at + 4, $length)));

        foreach (['size', 'compressed', 'local'] as $key) {
            if ($entry[$key] === 0xFFFFFFFF) {
                $value = array_shift($values);
                assert(is_int($value));
                $fields[$key] = $value;
            }
        }
    }

    return $fields;
}

/**
 * Removes a directory that a test made, with all it holds. It removes a link, never what the link
 * points to: the tree of `phpCopy()` holds links to the entries of `/`.
 */
function removeTree(string $directory): void
{
    $entries = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);

    foreach ($entries as $entry) {
        assert($entry instanceof SplFileInfo);
        $entry->isDir() && ! $entry->isLink() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }

    rmdir($directory);
}

/**
 * A copy of PHP that a test may remove, at the path of PHP below a new root. dyld stops a plain
 * copy of Homebrew PHP: it finds its libraries relative to its own path (`@loader_path`). Links
 * to the original entries fill each directory above the copy. A root whose process has ended goes
 * first: its links lead back to it, also for a tool that follows links.
 *
 * @return array{string, string} the copy, and the root, which only `removeTree()` removes
 */
function phpCopy(): array
{
    foreach (glob(__DIR__.'/../.tmp/php/*', GLOB_ONLYDIR) ?: [] as $left) {
        if (! posix_kill((int) basename($left), 0)) {
            removeTree($left);
        }
    }

    $root = __DIR__.'/../.tmp/php/'.posix_getpid().'-'.bin2hex(random_bytes(6));
    $original = '';
    $copy = $root;
    mkdir($copy, 0o755, true);

    foreach (explode('/', mb_ltrim(PHP_BINARY, '/')) as $name) {
        $entries = scandir($original.'/');
        assert(is_array($entries));

        foreach (array_diff($entries, ['.', '..', $name]) as $entry) {
            symlink($original.'/'.$entry, $copy.'/'.$entry);
        }

        $original .= '/'.$name;
        $copy .= '/'.$name;

        if ($original !== PHP_BINARY) {
            mkdir($copy);
        }
    }

    copy(PHP_BINARY, $copy);
    chmod($copy, 0o755);

    return [$copy, $root];
}

/**
 * The browsers that this process started, found by their argument: the Chromium of Alpine
 * starts through a script that runs another binary.
 *
 * @return list<int>
 */
function browsers(): array
{
    return array_values(array_filter(children(posix_getpid()), static fn (int $pid): bool => str_contains((string) shell_exec('ps -ww -o args= -p '.$pid), '--remote-debugging-pipe')));
}

/**
 * The POSIX numbers of SIGSTOP and SIGCONT, which differ between macOS and Linux; the constants
 * exist only with ext-pcntl.
 *
 * @return array{int, int}
 */
function stopAndContinue(): array
{
    return PHP_OS_FAMILY === 'Darwin' ? [17, 19] : [19, 18];
}

/**
 * An address on 127.0.0.1 where nothing listens: a port the system gave out and took back.
 */
function closedAddress(): string
{
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    assert(is_resource($socket));
    $address = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return $address;
}

/**
 * The process ids whose parent is the given one.
 *
 * @return list<int>
 */
function children(int $parent): array
{
    $ps = new Process(['ps', '-A', '-o', 'pid=,ppid=']);
    $ps->run();

    $children = [];

    foreach (explode("\n", trim($ps->getOutput())) as $line) {
        [$pid, $ppid] = array_map(intval(...), preg_split('/\s+/', trim($line)) ?: []) + [0, 0];

        if ($ppid === $parent) {
            $children[] = $pid;
        }
    }

    return $children;
}

/**
 * Runs PHP code in a new process with the autoloader, only for a line that runs in a child process
 * alone. Under pcov, the lines of the process and of each child of `pcntl_fork()` count for the
 * test; under Xdebug they do not.
 *
 * @param  array<string, string|false>  $environment  added to the environment of the process; `false` removes a variable
 * @param  (Closure(): void)|null  $meanwhile  runs while the process runs
 * @param  list<string>  $settings  more options of PHP, such as `-d sys_temp_dir=…`
 * @param  string|null  $binary  the PHP binary of the process; PHP_BINARY if null
 * @param  string|null  $input  what the process reads on STDIN; nothing if null
 * @return array{string, int} what the process printed, and its exit code
 */
function php(string $code, array $environment = [], ?Closure $meanwhile = null, array $settings = [], ?string $binary = null, ?string $input = null): array
{
    $root = dirname(__DIR__);
    $coverage = childCoverage();
    $collect = $coverage === null ? '' : coverageCollector($coverage);
    $process = new Process([$binary ?? PHP_BINARY, ...$settings, '-r', $collect.'require '.var_export($root.'/vendor/autoload.php', true).'; '.$code], $root, $environment, $input);
    $process->start();

    if ($meanwhile instanceof Closure) {
        $meanwhile();
    }

    $exitCode = $process->wait();
    $output = $process->getOutput().$process->getErrorOutput();

    if ($coverage !== null) {
        appendChildCoverage($coverage, $output);
    }

    return [$output, $exitCode];
}

/**
 * The start of the names of the coverage files of a child process, or null when the run collects
 * no coverage with pcov.
 */
function childCoverage(): ?string
{
    if (! extension_loaded('pcov') || ini_get('pcov.enabled') !== '1' || ! CodeCoverage::instance()->isActive()) {
        return null;
    }

    $coverage = __DIR__.'/../.tmp/coverage/'.bin2hex(random_bytes(6)).'-';

    if (! is_dir(dirname($coverage))) {
        mkdir(dirname($coverage), 0o755, true);
    }

    return $coverage;
}

/**
 * The code a child process runs first, so its lines count. Each process writes its own files: a
 * child of pcntl_fork() runs the shutdown function too. The first collection runs before each
 * shutdown function of the code, as one of them may exit, such as the one of PHPUnit after `dd()`;
 * the second, registered at the shutdown, runs after them. Each writes a file of its own.
 */
function coverageCollector(string $coverage): string
{
    return sprintf('\pcov\start(); register_shutdown_function(static function (): void { $write = static fn (int $part) => file_put_contents(%s.posix_getpid().\'-\'.$part, serialize(\pcov\collect())); $write(1); register_shutdown_function(static function () use ($write): void { \pcov\stop(); $write(2); }); });', var_export($coverage, true));
}

/**
 * Adds the lines of each process of `childCoverage()` to the coverage of the test.
 *
 * @param  string  $output  what the processes printed, for the message when none wrote its lines
 */
function appendChildCoverage(string $coverage, string $output): void
{
    // The name of a file starts with the id of its process.
    $files = glob($coverage.'[0-9]*') ?: [];

    if (is_file($coverage.'.php')) {
        unlink($coverage.'.php');
    }

    if ($files === []) {
        throw new LogicException('The PHP process of the test wrote no coverage, such as after a crash. It printed: '.$output);
    }

    foreach ($files as $file) {
        $lines = unserialize((string) file_get_contents($file));
        unlink($file);
        assert(is_array($lines));
        // Both classes are internal to PHPUnit and php-code-coverage; only a coverage run uses them.
        // The factory is the one of the driver of pcov: php-code-coverage 14 renamed the one of 12.
        /** @var callable(array<non-empty-string, array<positive-int, int>>): RawCodeCoverageData $factory */
        $factory = [RawCodeCoverageData::class, new ReflectionClass(RawCodeCoverageData::class)->hasMethod('fromLineCoverage') ? 'fromLineCoverage' : 'fromXdebugWithoutPathCoverage'];
        /** @var array<non-empty-string, array<positive-int, int>> $lines */
        CodeCoverage::instance()->codeCoverage()->append($factory($lines));
    }
}

/**
 * Pest on fixtures under `tests/Fixtures`, as its own run: not a worker of this run, if this one is
 * parallel. With the start of `childCoverage()`, its lines count for the test, once
 * `appendChildCoverage()` takes them.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string|false>  $env  false removes a variable
 */
function pestRun(array $arguments, array $env = [], ?string $coverage = null): Process
{
    $inherited = array_filter(
        getenv(),
        static fn (string $name): bool => in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true) || str_starts_with($name, 'PEST_PARALLEL_GLOBAL_'),
        ARRAY_FILTER_USE_KEY,
    );
    $settings = [];

    if ($coverage !== null) {
        file_put_contents($coverage.'.php', '<?php '.coverageCollector($coverage));
        $settings = ['-d', 'auto_prepend_file='.$coverage.'.php'];
    }

    return new Process(
        [PHP_BINARY, ...$settings, 'vendor/bin/pest', '--colors=never', ...$arguments],
        dirname(__DIR__),
        [...array_map(static fn (): false => false, $inherited), 'CDP_WORKER_FIXTURES' => '1', ...$env],
        timeout: 120,
    );
}

/**
 * A run of `tests/Fixtures/trace`, whose second test fails, with an `open` and an `xdg-open` that
 * note the address they get, and with a summary of GitHub Actions of its own. It runs outside CI
 * unless `$env` names a variable of CI.
 *
 * @param  list<string>  $arguments
 * @param  array<string, string>  $env
 * @return array{output: string, exit: int, opened: list<string>, summary: string, traces: list<string>}
 */
function traceRun(array $arguments, array $env = []): array
{
    $bin = sys_get_temp_dir().'/cdp-trace-'.bin2hex(random_bytes(6));
    mkdir($bin);
    touch($bin.'/summary');

    foreach (['open', 'xdg-open'] as $program) {
        file_put_contents($bin.'/'.$program, "#!/bin/sh\nprintf '%s\\n' \"\$1\" >> '".$bin."/opened'\n");
        chmod($bin.'/'.$program, 0o755);
    }

    /** @var list<string> $ci */
    $ci = new ReflectionClassConstant(TraceReporter::class, 'CI')->getValue();
    $coverage = childCoverage();
    Trace::cleanup();

    try {
        $run = pestRun([...$arguments, 'tests/Fixtures/trace'], [...array_fill_keys($ci, false), 'PATH' => $bin.':'.getenv('PATH'), 'GITHUB_STEP_SUMMARY' => $bin.'/summary', ...$env], $coverage);
        // A run of two tests takes seconds, more under coverage; a run that hangs fails the test,
        // not the job.
        $run->setTimeout($coverage === null ? 60 : 120);
        $run->run();

        if ($coverage !== null) {
            appendChildCoverage($coverage, plainOutput($run));
        }

        return [
            'output' => plainOutput($run),
            'exit' => (int) $run->getExitCode(),
            'opened' => is_file($bin.'/opened') ? (file($bin.'/opened', FILE_IGNORE_NEW_LINES) ?: []) : [],
            'summary' => (string) file_get_contents($bin.'/summary'),
            'traces' => array_map(Trace::relative(...), Trace::saved()),
        ];
    } finally {
        removeTree($bin);
        // The failed test of the run saved a screenshot too.
        Quietly::run(static fn (): bool => unlink(Screenshot::path('it_fails_with_a_trace')));
    }
}

/**
 * The output and the error output of a run without their colours: Pest 4.4 colours the summary
 * of `--parallel` also under `--colors=never`.
 */
function plainOutput(Process $run): string
{
    return (string) preg_replace('/\e\[[0-9;]*[A-Za-z]/', '', $run->getOutput().$run->getErrorOutput());
}

/**
 * Puts a socket between chrome-php and the pipe of the connection, until the returned function is
 * called. `$sent` gets each message to the browser; `$received` gets the messages of the browser
 * and gives those that chrome-php reads.
 *
 * @param  Closure(string): void  $sent
 * @param  Closure(list<string>): list<string>  $received
 * @return Closure(): void
 */
function interceptSocket(Connection $connection, Closure $sent, Closure $received): Closure
{
    $client = new ReflectionProperty(Connection::class, 'wsClient');
    $pipe = $client->getValue($connection);
    assert($pipe instanceof SocketInterface && $pipe instanceof WaitForDataInterface);

    $client->setValue($connection, new readonly class($pipe, $sent, $received) implements SocketInterface, WaitForDataInterface
    {
        /**
         * @param  Closure(string): void  $sent
         * @param  Closure(list<string>): list<string>  $received
         */
        public function __construct(private SocketInterface&WaitForDataInterface $pipe, private Closure $sent, private Closure $received) {}

        public function sendData(mixed $data): bool
        {
            ($this->sent)(is_string($data) ? $data : '');

            return (bool) $this->pipe->sendData($data);
        }

        /** @return list<string> */
        public function receiveData(): array
        {
            /** @var list<string> $messages */
            $messages = $this->pipe->receiveData();

            return ($this->received)($messages);
        }

        public function connect(): bool
        {
            return (bool) $this->pipe->connect();
        }

        public function isConnected(): bool
        {
            return (bool) $this->pipe->isConnected();
        }

        public function disconnect($reason = 1000): bool
        {
            return (bool) $this->pipe->disconnect($reason);
        }

        public function waitForData(float $maxSeconds): bool
        {
            return $this->pipe->waitForData($maxSeconds);
        }
    });

    return static function () use ($client, $connection, $pipe): void {
        $client->setValue($connection, $pipe);
    };
}

/**
 * Gives each message of the browser to `$forge` before chrome-php reads it, as from a browser that
 * answers in another way, until the returned function is called.
 *
 * @param  Closure(array<array-key, mixed>, array<array-key, mixed>|null): (array<array-key, mixed>|string|null)  $forge  gets the message and the call it answers, null for an event; gives the message, a text in its place, or null to drop it
 * @return Closure(): void
 */
function forgeMessages(Connection $connection, Closure $forge): Closure
{
    /** @var ArrayObject<int, array<array-key, mixed>> $calls each call by its id */
    $calls = new ArrayObject;

    return interceptSocket($connection, static function (string $data) use ($calls): void {
        $call = json_decode($data, true);

        if (is_array($call) && is_int($call['id'] ?? null)) {
            $calls[$call['id']] = $call;
        }
    }, static function (array $received) use ($calls, $forge): array {
        $messages = [];

        foreach ($received as $raw) {
            $message = json_decode($raw, true);

            if (! is_array($message)) {
                $messages[] = $raw;

                continue;
            }

            $forged = $forge($message, is_int($message['id'] ?? null) ? ($calls[$message['id']] ?? null) : null);

            // A message as it was keeps its bytes: JSON gives `{}` back as an array.
            if ($forged === $message) {
                $messages[] = $raw;
            } elseif ($forged !== null) {
                $messages[] = is_string($forged) ? $forged : json_encode($forged, JSON_THROW_ON_ERROR);
            }
        }

        return $messages;
    });
}

/**
 * Runs the method on the page or the context as a test written for pest-plugin-browser does: with
 * the private `$guid` of the object.
 *
 * @param  Page|Context|string  $target  a string is the id itself, such as one of a result
 * @param  array<array-key, mixed>  $params
 * @return mixed the `result` of the answer
 */
function execute(Page|Context|string $target, string $method, array $params = []): mixed
{
    $messages = messages($target, $method, $params);

    return $messages[count($messages) - 1]['result'] ?? null;
}

/**
 * As `execute()`, but gives each message of the call.
 *
 * @param  array<array-key, mixed>  $params
 * @param  (Closure(array<string, mixed>): void)|null  $on  gets each event when it comes, to answer it
 * @return list<array<string, mixed>> the events, then the answer
 */
function messages(Page|Context|string $target, string $method, array $params = [], ?Closure $on = null): array
{
    $guid = is_string($target) ? $target : (fn (): string => $this->guid)->call($target);
    $messages = [];

    /** @var array<string, mixed> $values */
    $values = $params;

    foreach (Client::instance()->execute($guid, $method, $values) as $message) {
        $messages[] = $message;

        if ($on instanceof Closure && isset($message['method'])) {
            $on($message);
        }
    }

    return $messages;
}

/**
 * The parameters of each event of the name.
 *
 * @param  list<array<array-key, mixed>>  $messages  of `messages()`
 * @return list<mixed>
 */
function told(array $messages, string $event): array
{
    return array_column(array_values(array_filter($messages, static fn (array $message): bool => ($message['method'] ?? null) === $event)), 'params');
}

/**
 * The browser of this worker, which a page or a context of the test started.
 */
function workerChrome(): Chrome
{
    $chrome = new ReflectionProperty(Worker::class, 'chrome')->getValue();
    assert($chrome instanceof Chrome);

    return $chrome;
}

/**
 * The answers that the connection of this worker holds and nobody has read.
 */
function bufferedAnswers(): int
{
    $buffer = new ReflectionProperty(Connection::class, 'responseBuffer')->getValue(workerChrome()->connection());
    assert(is_array($buffer));

    return count($buffer);
}

/**
 * The ids of the calls whose answer the connection of this worker gives up. A test compares the
 * ids, not their count: an answer to a call that an earlier test gave up may come in meanwhile
 * and take its id out.
 *
 * @return list<int>
 */
function abandonedIds(): array
{
    return workerChrome()->connection()->abandoned();
}

/**
 * The base URL of a server for the pages in `tests/Fixtures/site`, one for the whole run. Its
 * output goes nowhere, so no pipe fills up; four workers serve a page while another one hangs.
 */
function site(): string
{
    static $process = null;
    static $url = null;

    if ($process instanceof Process && $process->isRunning() && is_string($url)) {
        return $url;
    }

    $address = closedAddress();

    $process = new Process([PHP_BINARY, '-S', $address, '-t', __DIR__.'/Fixtures/site'], env: ['PHP_CLI_SERVER_WORKERS' => '4'], timeout: null);
    $process->disableOutput();
    $process->start();

    $server = $process;
    // The workers outlive a stopped server: they end first.
    register_shutdown_function(static function () use ($server): void {
        foreach (children((int) $server->getPid()) as $worker) {
            posix_kill($worker, 15);
        }

        $server->stop(1);
    });

    $deadline = microtime(true) + 10;
    // Pest reports a warning even under `@`; a refused connection is the expected answer here.
    set_error_handler(static fn (): bool => true);

    try {
        while (stream_socket_client('tcp://'.$address) === false) {
            if (microtime(true) > $deadline || ! $process->isRunning()) {
                throw new RuntimeException('The fixture server did not start on '.$address);
            }

            usleep(20_000);
        }
    } finally {
        restore_error_handler();
    }

    return $url = 'http://'.$address;
}

/**
 * Runs the test with the URL of a page over HTTPS whose certificate signs itself, so the browser
 * does not trust it. The server stops when the test returns.
 *
 * @param  Closure(string): void  $test
 */
function untrustedSite(Closure $test): void
{
    fixtureServer('https.php', static function (string $address) use ($test): void {
        $test('https://'.$address);
    });
}

/**
 * Runs the test with the address of a server of `tests/Fixtures`, which gets it and the arguments.
 * The server stops when the test returns.
 *
 * @param  Closure(string): void  $test
 */
function fixtureServer(string $script, Closure $test, string ...$arguments): void
{
    $address = closedAddress();
    $process = new Process([PHP_BINARY, __DIR__.'/Fixtures/'.$script, $address, ...$arguments], timeout: null);
    $process->disableOutput();
    $process->start();

    try {
        $deadline = microtime(true) + 10;
        set_error_handler(static fn (): bool => true);

        try {
            while (stream_socket_client('tcp://'.$address) === false) {
                if (microtime(true) > $deadline || ! $process->isRunning()) {
                    throw new RuntimeException(sprintf('The fixture server %s did not start on %s', $script, $address));
                }

                usleep(20_000);
            }
        } finally {
            restore_error_handler();
        }

        $test($address);
    } finally {
        $process->stop(1);
    }
}

/**
 * The answers of the running server to a GET of each target, sent past the browser, one after
 * the other on one connection.
 */
function askServer(string ...$targets): string
{
    $server = ServerManager::instance()->served();
    assert($server instanceof Server);

    return askServerAs($server->address(), ...$targets);
}

/**
 * The raw answer of the app server to a GET of each target on one connection, with this `Host`.
 */
function askServerAs(string $host, string ...$targets): string
{
    $server = ServerManager::instance()->served();
    assert($server instanceof Server);
    $client = stream_socket_client('tcp://'.$server->address());
    assert(is_resource($client));
    $last = array_key_last($targets);

    foreach ($targets as $i => $target) {
        fwrite($client, 'GET '.$target." HTTP/1.1\r\nHost: ".$host."\r\n".($i === $last ? "Connection: close\r\n" : '')."\r\n");
    }

    stream_set_blocking($client, false);
    $answer = '';

    for ($i = 0; $i < 200 && ! feof($client); $i++) {
        $server->tick(0.01);
        $answer .= (string) fread($client, 1 << 16);
    }

    fclose($client);

    return $answer;
}

/**
 * Waits up to `$seconds` seconds for the condition, and returns its last result.
 *
 * @param  Closure(): bool  $condition
 */
function within(int $seconds, Closure $condition): bool
{
    $deadline = microtime(true) + $seconds;

    while (! $condition() && microtime(true) < $deadline) {
        usleep(50_000);
    }

    return $condition();
}
