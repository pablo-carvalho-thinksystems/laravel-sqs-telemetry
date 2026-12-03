<?php

declare(strict_types=1);

namespace Pablocarvalho\SqsTelemetry\Services;

use Throwable;

/**
 * Where in the application a query came from.
 *
 * A raw SQL string does not say which controller, job or relation built it.
 * The call stack does: this class reads it and returns the first application
 * frames (file, line and the method each one sits in), plus the Eloquent
 * model and relation when the query went through Eloquent.
 *
 * Reading the stack costs something on every call, so `shouldCapture()`
 * decides per query: the slow ones, the ones that keep repeating inside one
 * request (the N+1 shape), and a random sample of the rest — a 12 ms query
 * that runs on every request is neither slow nor repeated, and can still be
 * half of the time spent in the database. Arguments on the stack are read
 * only to name a relation; none of them is ever shipped.
 */
class QueryOrigin
{
    /**
     * Frames walked looking for application code.
     */
    const MAX_DEPTH = 60;

    /**
     * Holds the per-request repetition counts: it is already reset at every
     * request, command and job boundary.
     *
     * @var TimelineContext
     */
    protected $timeline;

    /**
     * @param TimelineContext $timeline
     */
    public function __construct(TimelineContext $timeline)
    {
        $this->timeline = $timeline;
    }

    /**
     * Whether this query earns a stack walk.
     *
     * `threshold_ms` of 0 means every query (debugging). Otherwise a query
     * qualifies when it took at least that long, when the same SQL has just
     * run for the `repeat`-th time in this request (and again at every
     * multiple of it, so a second call site that repeats is seen too), or
     * when it falls in the random sample (`sample_rate`, 0 to 1).
     *
     * @param string $sql
     * @param float $timeMs
     * @return bool
     */
    public function shouldCapture(string $sql, float $timeMs): bool
    {
        $threshold = (float) config('sqs-telemetry.timeline.db_source_threshold_ms', 50);
        $repeat = (int) config('sqs-telemetry.timeline.db_source_repeat', 5);

        $count = $repeat > 0 ? $this->timeline->countQuery($sql) : 0;

        if ($threshold <= 0 || $timeMs >= $threshold) {
            return true;
        }

        if ($repeat > 0 && $count > 0 && $count % $repeat === 0) {
            return true;
        }

        $rate = (float) config('sqs-telemetry.timeline.db_source_sample_rate', 0.05);

        return $rate > 0 && ($rate >= 1 || $this->roll() < $rate);
    }

    /**
     * A number in [0, 1), for the sample.
     *
     * @return float
     */
    protected function roll(): float
    {
        return mt_rand() / (mt_getrandmax() + 1);
    }

    /**
     * The origin of the query being reported right now, as context keys for
     * the `db_query` timeline event. Empty when no application frame is found.
     *
     * Keys: `source_file` and `source_line` (the first application frame, as
     * before), `source_frames` (that frame and its callers, each with `file`,
     * `line` and `call`), and for Eloquent queries `source_model`,
     * `source_relation`, `source_parent` and `source_lazy`.
     *
     * @return array<string, mixed>
     */
    public function resolve(): array
    {
        $eloquent = (bool) config('sqs-telemetry.timeline.db_source_eloquent', true);
        $limit = max(1, (int) config('sqs-telemetry.timeline.db_source_frames', 5));

        // Objects and arguments are needed only to name the model and the
        // relation; without that the cheaper walk is enough.
        $trace = $eloquent
            ? debug_backtrace(DEBUG_BACKTRACE_PROVIDE_OBJECT, self::MAX_DEPTH)
            : debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, self::MAX_DEPTH);

        $frames = $this->applicationFrames($trace, $limit);
        $vendor = false;

        // A query issued by a package, with no application code on the stack
        // (a scheduled command of a vendor package, a middleware it registers):
        // naming the package still says where to look.
        if ($frames === []) {
            $frames = $this->applicationFrames($trace, $limit, true);
            $vendor = true;
        }

        if ($frames === []) {
            return [];
        }

        $origin = [
            'source_file' => $frames[0]['file'],
            'source_line' => $frames[0]['line'],
            'source_frames' => $frames,
        ];

        if ($vendor) {
            $origin['source_vendor'] = true;
        }

        if ($eloquent) {
            try {
                $origin += $this->eloquent($trace);
            } catch (Throwable $e) {
                // The frames alone are still an answer.
            }
        }

        return $origin;
    }

    /**
     * The first application frames of a stack, innermost first.
     *
     * In a PHP backtrace a frame's file and line say where a call was made,
     * and the *next* frame names the function that line belongs to — so the
     * `call` of each frame is read from the one after it.
     *
     * With `$vendor`, packages count too — everything but the framework and
     * this package — for stacks with no application code at all.
     *
     * @param array<int, array<string, mixed>> $trace
     * @param int $limit
     * @param bool $vendor
     * @return array<int, array{file: string, line: int, call: string|null}>
     */
    public function applicationFrames(array $trace, int $limit, bool $vendor = false): array
    {
        $basePath = rtrim((string) base_path(), '\\/');
        $frames = [];

        foreach ($trace as $index => $frame) {
            if (! isset($frame['file'], $frame['line']) || $this->isSkipped((string) $frame['file'], $vendor)) {
                continue;
            }

            $frames[] = [
                'file' => $this->relativePath((string) $frame['file'], $basePath),
                'line' => (int) $frame['line'],
                'call' => $this->enclosingCall($trace[$index + 1] ?? null),
            ];

            if (count($frames) >= $limit) {
                break;
            }
        }

        return $frames;
    }

    /**
     * Vendor code, this package and code without a file are not the application.
     *
     * @param string $file
     * @param bool $vendor Accept packages, but never the framework itself.
     * @return bool
     */
    protected function isSkipped(string $file, bool $vendor = false): bool
    {
        if (strpos($file, 'eval()') !== false || strpos($file, 'php://') !== false) {
            return true;
        }

        $normalized = str_replace('\\', '/', $file);

        if (strpos($normalized, '/vendor/') !== false) {
            if (! $vendor) {
                return true;
            }

            foreach (['/vendor/laravel/framework/', '/vendor/illuminate/', '/vendor/symfony/', '/vendor/phpunit/', '/vendor/orchestra/'] as $framework) {
                if (strpos($normalized, $framework) !== false) {
                    return true;
                }
            }
        }

        // Installed through a path repository this package is a symlink: PHP
        // reports the real path, which is not under vendor/.
        $package = str_replace('\\', '/', dirname(__DIR__)) . '/';

        return strpos($normalized, $package) === 0;
    }

    /**
     * @param string $file
     * @param string $basePath
     * @return string
     */
    protected function relativePath(string $file, string $basePath): string
    {
        if ($basePath !== '' && strpos($file, $basePath) === 0) {
            $file = ltrim(substr($file, strlen($basePath)), '\\/');
        } else {
            $file = basename(dirname($file)) . '/' . basename($file);
        }

        return str_replace('\\', '/', $file);
    }

    /**
     * `Class::method` (or the function name) a frame names, without arguments.
     *
     * @param array<string, mixed>|null $frame
     * @return string|null
     */
    protected function enclosingCall(?array $frame): ?string
    {
        if ($frame === null || ! isset($frame['function'])) {
            return null;
        }

        $function = (string) $frame['function'];

        // Closures are reported as "{closure}" or, from PHP 8.4, with the
        // file and line they were declared at: keep the readable part.
        if (strpos($function, '{closure') !== false) {
            $function = '{closure}';
        }

        if (isset($frame['class'])) {
            return $frame['class'] . '::' . $function;
        }

        return in_array($function, ['include', 'include_once', 'require', 'require_once'], true) ? null : $function;
    }

    /**
     * The Eloquent model behind the query, and the relation when it was
     * loaded through one.
     *
     * A lazy load passes through `Model::getRelationshipFromMethod($name)`;
     * an eager load through `Builder::eagerLoadRelation($models, $name, ...)`.
     * The relation name is the only argument read from the stack.
     *
     * @param array<int, array<string, mixed>> $trace
     * @return array<string, mixed>
     */
    protected function eloquent(array $trace): array
    {
        $builderClass = 'Illuminate\Database\Eloquent\Builder';
        $modelClass = 'Illuminate\Database\Eloquent\Model';

        if (! class_exists($builderClass) || ! class_exists($modelClass)) {
            return [];
        }

        $found = [];

        foreach ($trace as $frame) {
            $object = $frame['object'] ?? null;

            if (! is_object($object)) {
                continue;
            }

            $function = (string) ($frame['function'] ?? '');

            if (! isset($found['source_model']) && $object instanceof $builderClass) {
                $found['source_model'] = get_class($object->getModel());
            }

            if (isset($found['source_relation'])) {
                continue;
            }

            if ($object instanceof $modelClass && $function === 'getRelationshipFromMethod') {
                $name = $frame['args'][0] ?? null;

                if (is_string($name) && $name !== '') {
                    $found['source_relation'] = $name;
                    $found['source_parent'] = get_class($object);
                    $found['source_lazy'] = true;
                }
            } elseif ($object instanceof $builderClass && $function === 'eagerLoadRelation') {
                $name = $frame['args'][1] ?? null;

                if (is_string($name) && $name !== '') {
                    $found['source_relation'] = $name;
                    $found['source_parent'] = get_class($object->getModel());
                    $found['source_lazy'] = false;
                }
            }
        }

        return $found;
    }
}
