<?php

declare(strict_types=1);

/*
 * The API of a checkout of pest-plugin-browser in the format of its lock in tests/Fixtures.
 * Read from the source, not loaded: the classes of the original need Pest.
 *
 * php tests/Tools/api.php <checkout of pest-plugin-browser at a tag>
 */

const PREFIX = 'Pest\\Browser\\';

/**
 * The declarations of one file: each class-like by name with its kind, parent, traits, public
 * methods, and the names of all its own methods.
 *
 * @return array<string, array{kind: string, parent: ?string, traits: list<string>, methods: list<string>, own: list<string>}>
 */
function declarations(string $code): array
{
    $tokens = array_values(array_filter(
        PhpToken::tokenize($code),
        static fn (PhpToken $token): bool => ! $token->is([T_WHITESPACE, T_COMMENT, T_DOC_COMMENT]),
    ));
    $namespace = '';
    /** @var array<string, string> $imports each imported name by its alias */
    $imports = [];
    $found = [];
    // The lists of each class apart: PHPStan loses the shape of `$found` in a write two keys deep.
    /** @var array<string, list<string>> $traits */
    $traits = [];
    /** @var array<string, list<string>> $methods */
    $methods = [];
    /** @var array<string, list<string>> $own */
    $own = [];
    $depth = 0;
    $current = null;
    $modifiers = [];

    $resolve = static function (PhpToken $name) use (&$namespace, &$imports): string {
        if ($name->is(T_NAME_FULLY_QUALIFIED)) {
            return ltrim($name->text, '\\');
        }

        $first = explode('\\', $name->text, 2);

        if (isset($imports[$first[0]])) {
            return $imports[$first[0]].(isset($first[1]) ? '\\'.$first[1] : '');
        }

        return ltrim($namespace.'\\'.$name->text, '\\');
    };

    for ($i = 0, $count = count($tokens); $i < $count; $i++) {
        $token = $tokens[$i];

        if ($token->text === '{' || $token->is([T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES])) {
            $depth++;
            $modifiers = [];

            continue;
        }

        if ($token->text === '}') {
            $depth--;
            $modifiers = [];

            if ($depth === 0) {
                $current = null;
            }

            continue;
        }

        if ($depth === 0 && $token->is(T_NAMESPACE)) {
            $namespace = $tokens[$i + 1]->text;
        } elseif ($depth === 0 && $token->is(T_USE) && $tokens[$i + 1]->is([T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_STRING])) {
            // `use function` and `use const` import no class.
            $as = $tokens[$i + 2]->is(T_AS);

            if ($tokens[$i + ($as ? 4 : 2)]->text !== ';') {
                throw new RuntimeException(sprintf('Line %d imports more than one name in one `use`; the tool reads one.', $token->line));
            }

            $imported = ltrim($tokens[$i + 1]->text, '\\');
            $alias = $as ? $tokens[$i + 3]->text : substr((string) strrchr('\\'.$imported, '\\'), 1);
            $imports[$alias] = $imported;
        } elseif ($depth === 0 && $token->is([T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM])
            && ! ($tokens[$i - 1] ?? null)?->is([T_DOUBLE_COLON, T_NEW]) && $tokens[$i + 1]->is(T_STRING)) {
            $current = ltrim($namespace.'\\'.$tokens[$i + 1]->text, '\\');
            $parent = $token->is(T_CLASS) && $tokens[$i + 2]->is(T_EXTENDS) ? $resolve($tokens[$i + 3]) : null;
            $found[$current] = ['kind' => $token->text, 'parent' => $parent];
        } elseif ($depth === 1 && $current !== null && $token->is(T_USE)) {
            for ($i++; $tokens[$i]->text !== ';'; $i++) {
                if ($tokens[$i]->text === '{') {
                    throw new RuntimeException(sprintf('Line %d adapts a trait, with `as` or `insteadof`; the tool does not read that.', $tokens[$i]->line));
                }

                if ($tokens[$i]->is([T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED])) {
                    $traits[$current][] = $resolve($tokens[$i]);
                }
            }
        } elseif ($depth === 1 && $current !== null && $token->is([T_PUBLIC, T_PROTECTED, T_PRIVATE, T_STATIC, T_ABSTRACT, T_FINAL])) {
            $modifiers[] = $token->id;
        } elseif ($depth === 1 && $current !== null && $token->is(T_FUNCTION)) {
            $name = $tokens[$i + 1]->text === '&' ? $tokens[$i + 2]->text : $tokens[$i + 1]->text;

            // Without a visibility a method is public; a magic method is not a method of the API. Each
            // method of the class replaces the one of the same name from a trait.
            $own[$current][] = $name;

            if (! in_array(T_PROTECTED, $modifiers, true) && ! in_array(T_PRIVATE, $modifiers, true) && ! str_starts_with($name, '__')) {
                $methods[$current][] = (in_array(T_STATIC, $modifiers, true) ? 'static ' : '').$name;
            }

            $modifiers = [];
        } elseif ($token->text === ';') {
            $modifiers = [];
        }
    }

    $declarations = [];

    foreach ($found as $class => $declaration) {
        $declarations[$class] = [...$declaration, 'traits' => $traits[$class] ?? [], 'methods' => $methods[$class] ?? [], 'own' => $own[$class] ?? []];
    }

    return $declarations;
}

/**
 * The public methods of a class, with those of its traits.
 *
 * @param  array<string, array{kind: string, parent: ?string, traits: list<string>, methods: list<string>, own: list<string>}>  $all
 * @return list<string>
 */
function methods(array $all, string $name): array
{
    $class = $all[$name] ?? throw new RuntimeException(sprintf('The checkout has no class %s.', $name));

    // No class of 4.3.1 to 5.3.0 extends a class of the package.
    if ($class['parent'] !== null && isset($all[$class['parent']])) {
        throw new RuntimeException(sprintf('%s extends %s; the tool does not read inherited methods.', $name, $class['parent']));
    }

    $methods = $class['methods'];

    // Traits of another package, such as those of Pest, have their own line `uses` in the lock.
    foreach (array_filter($class['traits'], static fn (string $trait): bool => isset($all[$trait])) as $other) {
        $inherited = array_filter(methods($all, $other), static fn (string $method): bool => ! in_array(preg_replace('/^static /', '', $method), $class['own'], true));
        $methods = [...$methods, ...$inherited];
    }

    $methods = array_values(array_unique($methods));
    sort($methods);

    return $methods;
}

/**
 * The output of a git command in the checkout.
 *
 * @param  list<string>  $arguments
 */
function git(string $checkout, array $arguments): string
{
    exec('git -C '.escapeshellarg($checkout).' '.implode(' ', array_map(escapeshellarg(...), $arguments)).' 2>/dev/null', $output, $status);

    return $status === 0 ? implode("\n", $output) : throw new RuntimeException(sprintf('git %s failed in %s.', implode(' ', $arguments), $checkout));
}

$checkout = $argv[1] ?? '';

if (! is_dir($checkout.'/src')) {
    fwrite(STDERR, "Usage: php tests/Tools/api.php <checkout of pest-plugin-browser at a tag>\n");
    exit(2);
}

$all = [];

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($checkout.'/src', FilesystemIterator::SKIP_DOTS)) as $file) {
    assert($file instanceof SplFileInfo);

    if (str_ends_with((string) $file, '.php')) {
        $all = [...$all, ...declarations((string) file_get_contents((string) $file))];
    }
}

ksort($all);

$lines = [sprintf(
    '# pest-plugin-browser %s at %s (%s)',
    git($checkout, ['describe', '--tags', '--exact-match']),
    git($checkout, ['rev-parse', 'HEAD']),
    git($checkout, ['log', '-1', '--format=%cs']),
)];

$ours = array_filter(array_keys($all), static fn (string $name): bool => str_starts_with($name, PREFIX));

foreach ($ours as $name) {
    $lines[] = $all[$name]['kind'].' '.substr($name, strlen(PREFIX));
}

foreach ($ours as $name) {
    foreach (array_diff($all[$name]['traits'], array_keys($all)) as $trait) {
        $lines[] = 'uses '.substr($name, strlen(PREFIX)).' '.$trait;
    }

    foreach (methods($all, $name) as $method) {
        $lines[] = 'method '.substr($name, strlen(PREFIX)).' '.$method;
    }
}

echo implode("\n", $lines)."\n";
