<?php

declare(strict_types=1);

namespace SorgeIt\PestPluginBrowserCdp\Exceptions;

use LogicException;
use NunoMaduro\Collision\Contracts\RenderlessEditor;
use NunoMaduro\Collision\Contracts\RenderlessTrace;

/**
 * An option of the run that does not work with `--parallel`, as in pest-plugin-browser: Pest shows
 * the message without the code and the trace.
 *
 * @internal
 */
final class OptionNotSupportedInParallelException extends LogicException implements RenderlessEditor, RenderlessTrace {}
