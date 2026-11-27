<?php

declare(strict_types=1);

namespace Pablocarvalho\SqsTelemetry\Services;

use Throwable;

/**
 * Tells an exception the application caught from one it did not.
 *
 * Both reach telemetry the same way — through the exception handler's
 * `report()` — so the difference has to be read from who called it. The
 * framework calls it for an exception nobody caught (the routing pipeline,
 * the kernels, the queue worker, the PHP error handler); application code
 * calls it, usually through the `report()` helper, from inside a `catch`.
 *
 * Only consulted while an exception is being recorded, so the backtrace it
 * walks is paid for on the error path alone.
 */
class ExceptionOrigin
{
    /**
     * Whether the exception being reported right now was caught by the
     * application rather than by the framework.
     *
     * @return bool
     */
    public static function wasHandled(): bool
    {
        try {
            $caller = self::reportCaller(debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS));
        } catch (Throwable $e) {
            return true;
        }

        // Nobody asked the handler to report: the exception only showed up as
        // log context (`Log::error('...', ['exception' => $e])`), which is
        // something done in a catch block.
        if ($caller === null) {
            return true;
        }

        $caller = str_replace('\\', '/', $caller);

        // The `report()` / `rescue()` helpers: application code reporting an
        // exception it caught.
        if (substr($caller, -strlen('/Foundation/helpers.php')) === '/Foundation/helpers.php') {
            return true;
        }

        return strpos($caller, '/Illuminate/') === false && strpos($caller, '/vendor/') === false;
    }

    /**
     * File that called the outermost `ExceptionHandler::report()` on the
     * stack, or null when the handler is not involved.
     *
     * Outermost, because a host's own handler calling `parent::report()` puts
     * a second, inner call on the stack whose caller is always the app.
     *
     * @param array<int, array<string, mixed>> $frames
     * @return string|null
     */
    protected static function reportCaller(array $frames): ?string
    {
        $caller = null;

        foreach ($frames as $frame) {
            if (($frame['function'] ?? null) !== 'report' || ! isset($frame['class'], $frame['file'])) {
                continue;
            }

            if (is_a($frame['class'], 'Illuminate\Contracts\Debug\ExceptionHandler', true)) {
                $caller = (string) $frame['file'];
            }
        }

        return $caller;
    }
}
