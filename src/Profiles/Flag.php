<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Profiles;

/**
 * One argument of the command line of the browser, with its context: what it does, why the
 * profile has it, and where it comes from.
 */
final readonly class Flag
{
    /**
     * @param  string  $argument  such as `--hide-scrollbars` or `--proxy-server=http://proxy:3128`
     * @param  string  $source  a file of another project and its version, or a measurement and its date
     */
    public function __construct(
        public string $argument,
        public string $does = '',
        public string $why = '',
        public string $source = '',
    ) {}

    /**
     * The argument without its value. Chrome takes the last value of a name given twice.
     */
    public function name(): string
    {
        $equals = strpos($this->argument, '=');

        return $equals === false ? $this->argument : substr($this->argument, 0, $equals);
    }
}
