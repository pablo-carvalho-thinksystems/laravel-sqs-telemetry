<?php

declare(strict_types=1);

namespace Pablocarvalho\SqsTelemetry\Listeners;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Log;
use Pablocarvalho\SqsTelemetry\Services\Sampler;
use Pablocarvalho\SqsTelemetry\Services\SqsBuffer;
use Pablocarvalho\SqsTelemetry\Services\TimelineContext;
use Throwable;

/**
 * Records Artisan commands.
 *
 * Commands nest: `migrate:fresh --seed` runs three others, a controller can
 * `Artisan::call()` in the middle of a request, and a queued job can do the
 * same inside `queue:work`. So running commands are kept on a stack, and only
 * the command that owns the process — the outermost one of a console run —
 * resets the timeline on the way in and flushes on the way out. Any other
 * command is an episode inside someone else's lifecycle: it adds its events
 * and its entry, and leaves the timeline and the flush to the owner.
 */
class SqsCommandListener
{
    /**
     * @var SqsBuffer
     */
    protected $buffer;

    /**
     * @var TimelineContext
     */
    protected $timelineContext;

    /**
     * @var Sampler|null
     */
    protected $sampler;

    /**
     * Commands currently running, outermost first.
     *
     * @var array<int, array{command: string, tracked: bool, owner: bool, start: float, offset: int}>
     */
    protected $stack = [];

    /**
     * Commands that should be excluded from telemetry to avoid noise.
     *
     * @var array
     */
    protected $excludedCommands = [
        'schedule:run',
        'schedule:finish',
        'schedule:work',
        'queue:work',
        'queue:listen',
        'queue:restart',
        'horizon',
        'horizon:work',
        'horizon:supervisor',
        'package:discover',
        'vendor:publish',
        'cache:clear',
        'config:cache',
        'config:clear',
        'route:cache',
        'route:clear',
        'view:cache',
        'view:clear',
        'event:cache',
        'event:clear',
        'optimize',
        'optimize:clear',
        // Would feed itself: every drain run would spool a command entry for
        // the drain, which the next run ships and replaces.
        'sqs-telemetry:drain',
    ];

    public function __construct(SqsBuffer $buffer, TimelineContext $timelineContext, ?Sampler $sampler = null)
    {
        $this->buffer = $buffer;
        $this->timelineContext = $timelineContext;
        $this->sampler = $sampler;
    }

    /**
     * Handle the CommandStarting event.
     *
     * @param CommandStarting $event
     * @return void
     */
    public function handleStarting(CommandStarting $event): void
    {
        if (!config('sqs-telemetry.enabled', true)) {
            return;
        }

        $command = $event->command;

        if ($command === null) {
            return;
        }

        try {
            // Excluded commands still take a slot: `queue:work` is not
            // recorded, but whatever a job runs inside it must know it is not
            // the outermost command.
            $owner = $this->stack === [] && $this->runningInConsole();
            $tracked = ! $this->isExcluded($command) && $this->shouldRecord();

            if ($tracked && $owner) {
                // Reset timeline for this command execution
                $this->timelineContext->startRequest();
            }

            $this->stack[] = [
                'command' => $command,
                'tracked' => $tracked,
                'owner'   => $owner,
                'start'   => microtime(true),
                'offset'  => $this->timelineContext->count(),
            ];

            if ($tracked) {
                $this->timelineContext->addEvent('command_start', "Command: {$command}", 0.0, [
                    'command' => $command,
                ]);
            }
        } catch (Throwable $e) {
            // Telemetry must not be the reason a command fails to start.
        }
    }

    /**
     * Handle the CommandFinished event.
     *
     * @param CommandFinished $event
     * @return void
     */
    public function handleFinished(CommandFinished $event): void
    {
        if (!config('sqs-telemetry.enabled', true)) {
            return;
        }

        $frame = $this->popFrame($event->command);

        // Not on the stack (started while disabled) or deliberately untracked.
        if ($frame === null || ! $frame['tracked']) {
            return;
        }

        try {
            $executionTime = round((microtime(true) - $frame['start']) * 1000, 2); // ms

            $this->timelineContext->addEvent('command_finished', "Command finished: {$event->command}", $executionTime, [
                'command'   => $event->command,
                'exit_code' => $event->exitCode,
            ]);

            $timeline = $this->timelineContext->getTimeline();

            $this->buffer->addCommand([
                'project'        => config('sqs-telemetry.project', 'laravel-app'),
                'command'        => $event->command,
                'exit_code'      => $event->exitCode,
                'execution_time' => $executionTime,
                'timestamp'      => now()->toIso8601String(),
                // A nested command reports only what happened while it ran.
                'timeline'       => $frame['owner'] ? $timeline : array_values(array_slice($timeline, $frame['offset'])),
            ]);

            if ($frame['owner']) {
                // Flush immediately — in older Laravel versions (e.g., 6.x),
                // app()->terminating() may not reliably fire in console context.
                $this->buffer->flush();
                $this->timelineContext->flush();
            }
        } catch (Throwable $e) {
            Log::error('SqsTelemetry: Failed to report command telemetry.', [
                'error'   => $e->getMessage(),
                'command' => $event->command,
                '__sqs_telemetry' => true,
            ]);
        }
    }

    /**
     * Take the innermost frame for a command off the stack.
     *
     * Anything stacked above it never reported finishing (it threw, or the
     * process was torn down around it) and is discarded along the way.
     *
     * @param string|null $command
     * @return array|null
     */
    protected function popFrame(?string $command): ?array
    {
        if ($command === null) {
            return null;
        }

        for ($i = count($this->stack) - 1; $i >= 0; $i--) {
            if ($this->stack[$i]['command'] === $command) {
                $frame = $this->stack[$i];
                $this->stack = array_slice($this->stack, 0, $i);

                return $frame;
            }
        }

        return null;
    }

    /**
     * Console runs are always recorded; a command called from inside a web
     * request follows that request's sampling decision.
     *
     * @return bool
     */
    protected function shouldRecord(): bool
    {
        return $this->sampler === null || $this->sampler->shouldRecord();
    }

    /**
     * @return bool
     */
    protected function runningInConsole(): bool
    {
        try {
            return (bool) app()->runningInConsole();
        } catch (Throwable $e) {
            return in_array(PHP_SAPI, ['cli', 'phpdbg'], true);
        }
    }

    /**
     * Check if a command should be excluded from telemetry.
     *
     * @param string|null $command
     * @return bool
     */
    protected function isExcluded(?string $command): bool
    {
        if ($command === null) {
            return true;
        }

        return in_array($command, $this->excludedCommands, true);
    }
}
