<?php

declare(strict_types=1);

// The first beat of the reel: both stacks run the same tests. VHS cannot type an emoji, so the
// check prints it.

exec('diff -r original/tests cdp/tests', $output, $code);

echo $code === 0 ? "✅ The same tests in both stacks\n\n" : implode("\n", $output)."\n";

exit($code);
