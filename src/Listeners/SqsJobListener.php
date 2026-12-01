<?php

declare(strict_types=1);

namespace Pablocarvalho\SqsTelemetry\Listeners;

use Pablocarvalho\SqsTelemetry\Services\SqsBuffer;
use Pablocarvalho\SqsTelemetry\Services\TimelineContext;
use Throwable;

/**
 * Records each queued job a worker runs, as one `job` message.
 *
 * A worker runs one job at a time, so a single open frame is enough. The
 * frame opens on `JobProcessing` and closes on whichever of `JobProcessed`,
 * `JobFailed` or `JobReleasedAfterException` comes first; once closed it
 * cannot be emitted again. Laravel versions without `JobReleasedAfterException`
 * leave a frame open after a job that threw and was released: the next job,
 * or the worker's next loop, closes it as `released`.
 *
 * Which jobs belong here (worker-run, not `sync`) is decided by the caller.
 * This class never flushes: the caller owns the lifecycle.
 */
class SqsJobListener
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
     * The job currently running, if any.
     *
     * @var array|null
     */
    protected $frame;

    public function __construct(SqsBuffer $buffer, TimelineContext $timelineContext)
    {
        $this->buffer = $buffer;
        $this->timelineContext = $timelineContext;
    }

    /**
     * A worker picked a job up.
     *
     * @param mixed $event JobProcessing
     * @return void
     */
    public function starting($event): void
    {
        try {
            // Whatever the previous job left open is settled first.
            $this->closeOpenFrame();

            if (! config('sqs-telemetry.enabled', true)) {
                return;
            }

            $job = $event->job;
            $name = self::jobName($job);

            // Not startRequest(): its first event is stamped with the
            // process start, which on a worker is hours ago.
            $this->timelineContext->flush();
            $this->timelineContext->addEvent('job_start', "Job started: {$name}", 0.0, [
                'job' => $name,
            ]);

            $this->frame = [
                'id'         => self::jobId($job),
                'job'        => $name,
                'queue'      => self::call($job, 'getQueue'),
                'connection' => isset($event->connectionName) ? (string) $event->connectionName : null,
                'start'      => microtime(true),
                'exception_class'   => null,
                'exception_message' => null,
            ];
        } catch (Throwable $e) {
            $this->frame = null;
        }
    }

    /**
     * The running job threw. Kept for the message that closes the frame.
     *
     * @param mixed $event JobExceptionOccurred
     * @return void
     */
    public function exceptionOccurred($event): void
    {
        if ($this->frame === null || ! $this->isCurrent($event->job ?? null)) {
            return;
        }

        try {
            $exception = $event->exception ?? null;

            if ($exception instanceof Throwable) {
                $this->frame['exception_class'] = get_class($exception);
                $this->frame['exception_message'] = mb_substr((string) $exception->getMessage(), 0, 1000);
            }
        } catch (Throwable $e) {
            // The message ships without the exception.
        }
    }

    /**
     * The running job ended: `processed`, `failed` or `released`.
     *
     * @param mixed $event
     * @param string $status
     * @return void
     */
    public function finished($event, string $status): void
    {
        if ($this->frame === null || ! $this->isCurrent($event->job ?? null)) {
            return;
        }

        // JobFailed, and JobReleasedAfterException on recent versions, carry
        // the exception themselves.
        if ($this->frame['exception_class'] === null) {
            $this->exceptionOccurred($event);
        }

        $this->emit($status, $event->job ?? null);
    }

    /**
     * Settle a frame that no end event closed.
     *
     * A job that threw and was released on a Laravel without
     * `JobReleasedAfterException` is reported as `released`; a frame with no
     * exception is a job whose end this process never saw, and is dropped
     * rather than guessed at.
     *
     * @return void
     */
    public function closeOpenFrame(): void
    {
        if ($this->frame === null) {
            return;
        }

        if ($this->frame['exception_class'] !== null) {
            $this->emit('released', null);

            return;
        }

        $this->frame = null;
    }

    /**
     * Whether a job is still being tracked. For tests and the provider.
     *
     * @return bool
     */
    public function hasOpenFrame(): bool
    {
        return $this->frame !== null;
    }

    /**
     * Buffer the message for the open frame, and close it.
     *
     * @param string $status
     * @param mixed $job
     * @return void
     */
    protected function emit(string $status, $job): void
    {
        $frame = $this->frame;

        // Closed before anything can throw: one message per frame, always.
        $this->frame = null;

        try {
            $executionTime = round((microtime(true) - $frame['start']) * 1000, 2);

            $this->timelineContext->addEvent('job_finished', "Job {$status}: {$frame['job']}", $executionTime, [
                'job'    => $frame['job'],
                'status' => $status,
            ]);

            $attempts = $job !== null ? self::call($job, 'attempts') : null;

            $data = [
                'project'        => config('sqs-telemetry.project', 'laravel-app'),
                'job'            => $frame['job'],
                'queue'          => $frame['queue'],
                'connection'     => $frame['connection'],
                'status'         => $status,
                'attempts'       => is_numeric($attempts) ? (int) $attempts : null,
                'execution_time' => $executionTime,
                'timestamp'      => now()->toIso8601String(),
                'timeline'       => $this->timelineContext->getTimeline(),
            ];

            if ($frame['exception_class'] !== null) {
                $data['exception_class'] = $frame['exception_class'];
                $data['exception_message'] = $frame['exception_message'];
            }

            $this->buffer->addJob($data);
        } catch (Throwable $e) {
            // Telemetry must not be the reason a worker stops.
        }
    }

    /**
     * Whether an event is about the job of the open frame.
     *
     * Ids are compared only when both sides have one: some drivers (and test
     * doubles) have none, and with one job at a time per worker the open frame
     * is then the right one anyway.
     *
     * @param mixed $job
     * @return bool
     */
    protected function isCurrent($job): bool
    {
        $id = self::jobId($job);

        return $id === null || $this->frame['id'] === null || $id === $this->frame['id'];
    }

    /**
     * The name people know the job by: the class, or what it declares.
     *
     * @param mixed $job A queue Job, or the job object/closure/string being dispatched.
     * @return string
     */
    public static function jobName($job): string
    {
        try {
            if ($job instanceof \Closure) {
                return 'Closure';
            }

            if (is_string($job) && $job !== '') {
                return $job;
            }

            if (! is_object($job)) {
                return 'desconhecido';
            }

            // A queue Job wraps the payload: resolveName() unwraps the class
            // and the name of a queued listener or notification.
            if ($job instanceof \Illuminate\Contracts\Queue\Job) {
                $name = self::call($job, 'resolveName') ?: self::call($job, 'getName');

                if (! is_string($name) || $name === '') {
                    $payload = self::call($job, 'payload');
                    $name = is_array($payload) ? ($payload['displayName'] ?? null) : null;
                }

                return is_string($name) && $name !== '' ? $name : 'desconhecido';
            }

            if (method_exists($job, 'displayName')) {
                $name = $job->displayName();

                if (is_string($name) && $name !== '') {
                    return $name;
                }
            }

            return get_class($job);
        } catch (Throwable $e) {
            return 'desconhecido';
        }
    }

    /**
     * @param mixed $job
     * @return string|null
     */
    protected static function jobId($job): ?string
    {
        $id = is_object($job) ? self::call($job, 'getJobId') : null;

        return is_scalar($id) && (string) $id !== '' ? (string) $id : null;
    }

    /**
     * Call a method that a driver may not implement, without letting it throw.
     *
     * @param object $target
     * @param string $method
     * @return mixed
     */
    protected static function call($target, string $method)
    {
        try {
            return method_exists($target, $method) || method_exists($target, '__call') ? $target->{$method}() : null;
        } catch (Throwable $e) {
            return null;
        }
    }
}
