<?php

declare(strict_types=1);

namespace Pablocarvalho\SqsTelemetry;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\ServiceProvider;
use Pablocarvalho\SqsTelemetry\Console\DrainSpoolCommand;
use Pablocarvalho\SqsTelemetry\Contracts\Transport;
use Pablocarvalho\SqsTelemetry\Handlers\SqsExceptionHandler;
use Pablocarvalho\SqsTelemetry\Listeners\SqsCommandListener;
use Pablocarvalho\SqsTelemetry\Listeners\SqsJobListener;
use Pablocarvalho\SqsTelemetry\Services\ExceptionOrigin;
use Pablocarvalho\SqsTelemetry\Services\QueryBindingSanitizer;
use Pablocarvalho\SqsTelemetry\Services\RedisSpoolTransport;
use Pablocarvalho\SqsTelemetry\Services\ReportedExceptions;
use Pablocarvalho\SqsTelemetry\Services\RequestIdentity;
use Pablocarvalho\SqsTelemetry\Services\RequestSanitizer;
use Pablocarvalho\SqsTelemetry\Services\Sampler;
use Pablocarvalho\SqsTelemetry\Services\ServerRequestSnapshot;
use Pablocarvalho\SqsTelemetry\Services\SqsBuffer;
use Pablocarvalho\SqsTelemetry\Services\SqsClientService;
use Pablocarvalho\SqsTelemetry\Services\TelemetryLog;
use Pablocarvalho\SqsTelemetry\Services\TimelineContext;
use Throwable;

class SqsTelemetryServiceProvider extends ServiceProvider
{
    /**
     * Register services.
     *
     * @return void
     */
    public function register()
    {
        // Merge configuration
        $this->mergeConfigFrom(
            __DIR__ . '/../config/sqs-telemetry.php', 'sqs-telemetry'
        );

        // Bind the SQS Client Wrapper
        $this->app->singleton(SqsClientService::class, function ($app) {
            return new SqsClientService();
        });

        // Where a flush goes. `redis` keeps AWS out of the request entirely:
        // the request pays a sub-millisecond local push and
        // `sqs-telemetry:drain` ships to SQS out of band.
        $this->app->singleton(Transport::class, function ($app) {
            if (config('sqs-telemetry.transport', 'sqs') === 'redis') {
                return $app->make(RedisSpoolTransport::class);
            }

            return $app->make(SqsClientService::class);
        });

        // Bind the Memory Buffer as a Singleton so the Middleware and ExceptionHandler share the same instance
        $this->app->singleton(SqsBuffer::class, function ($app) {
            return new SqsBuffer($app->make(Transport::class));
        });

        // Bind TimelineContext as a Singleton
        $this->app->singleton(TimelineContext::class, function ($app) {
            return new TimelineContext();
        });

        // Built once: the patterns are compiled from config, not per query.
        $this->app->singleton(QueryBindingSanitizer::class, function ($app) {
            $redact = (array) config('sqs-telemetry.redact', []);
            $tableColumns = (array) ($redact['table_columns'] ?? ['sessions' => ['id', 'payload']]);

            $sessionTable = config('session.table');
            if (is_string($sessionTable) && $sessionTable !== '' && ! isset($tableColumns[$sessionTable])) {
                $tableColumns[$sessionTable] = ['id', 'payload'];
            }

            return new QueryBindingSanitizer(
                (array) ($redact['columns'] ?? ['password', 'secret', 'token', 'api_key', 'cpf', 'cnpj']),
                $tableColumns
            );
        });

        // One sampling decision per request, shared by every listener
        $this->app->singleton(Sampler::class, function ($app) {
            return new Sampler();
        });

        // Shared by the reporting hook and the MessageLogged listener, which
        // both see the same uncaught exception
        $this->app->singleton(ReportedExceptions::class, function ($app) {
            return new ReportedExceptions();
        });

        // One set of redaction rules for every capture path
        $this->app->singleton(RequestSanitizer::class, function ($app) {
            return new RequestSanitizer();
        });

        // Correlates every message a single request produced
        $this->app->singleton(RequestIdentity::class, function ($app) {
            return new RequestIdentity();
        });

        $this->app->singleton(ServerRequestSnapshot::class, function ($app) {
            return new ServerRequestSnapshot(
                $app->make(RequestSanitizer::class),
                $app->make(TimelineContext::class)
            );
        });
    }

    /**
     * Bootstrap services.
     *
     * @return void
     */
    public function boot()
    {
        // Publish configuration for the host application
        if ($this->app->runningInConsole()) {
            $this->publishes([
                __DIR__ . '/../config/sqs-telemetry.php' => config_path('sqs-telemetry.php'),
            ], 'sqs-telemetry-config');

            $this->commands([DrainSpoolCommand::class]);
        }

        // Register Timeline Listeners
        $this->registerTimelineListeners();

        // Register Command Listeners
        $this->registerCommandListeners();

        // Per-job flush on queue workers
        $this->registerQueueListeners();

        // The Magic Happens Here:
        // By hooking into the terminating event, we ensure that the buffer flush
        // only happens AFTER the HTTP response has already been sent to the user's browser.
        // This makes the I/O to AWS completely non-blocking for the application's response time.
        $this->app->terminating(function (): void {
            $this->flushBuffers();
        });

        // Safety net for hosts that never terminate the Laravel application.
        //
        // `terminating()` is fired by Laravel's HTTP/Console kernels. In embedded
        // setups the kernel may never own the request lifecycle — the canonical
        // case being Acorn inside WordPress, where the container is booted from a
        // mu-plugin and WordPress, not Laravel, ends the request. There the
        // callback above never runs and the buffer is silently discarded.
        //
        // Registering a PHP shutdown function guarantees a flush in those hosts.
        // `flushBuffers()` is idempotent (the buffer empties itself on flush), so
        // when `terminating()` does fire this is a no-op.
        if (config('sqs-telemetry.flush_on_shutdown', true)) {
            register_shutdown_function(function (): void {
                $this->finishRequest();
            });
        }
    }

    /**
     * Last thing this process does: account for the request, then ship.
     *
     * @return void
     */
    protected function finishRequest()
    {
        if ($this->captureUnroutedRequest()) {
            $this->releaseResponse();
        }

        $this->flushBuffers();

        try {
            if ($this->app->bound(SqsBuffer::class)) {
                $this->app->make(SqsBuffer::class)->resetRequestState();
            }
        } catch (Throwable $e) {
            // Nothing useful to do at this point in the request.
        }
    }

    /**
     * Record a request that the HTTP kernel never handled.
     *
     * Hosts that bootstrap the framework without routing through it leave the
     * middleware unused, and the request would go unrecorded even though every
     * listener was active and collecting. Acorn hands back the paths matching
     * `admin_url()`, `rest_url()`, the login URLs or ending in `.php`, which on
     * a busy WordPress site is a large share of the traffic.
     *
     * Entries produced here are marked `capture_source: shutdown`, since which
     * paths land here rather than in the middleware depends on how the server
     * builds `SCRIPT_NAME`/`PATH_INFO`.
     *
     * @return bool Whether an entry was recorded.
     */
    protected function captureUnroutedRequest()
    {
        try {
            if (! config('sqs-telemetry.capture.fallback_to_shutdown', false)) {
                return false;
            }

            if (! $this->app->bound(SqsBuffer::class)) {
                return false;
            }

            $buffer = $this->app->make(SqsBuffer::class);

            // The middleware already accounted for this request.
            if ($buffer->hasRecordedRequest()) {
                return false;
            }

            $snapshot = $this->app->make(ServerRequestSnapshot::class);

            if (! $snapshot->isHttpRequest()) {
                return false;
            }

            // Reuses the draw the listeners already made, so an unsampled
            // request stays unsampled all the way through. Never shouldRecord()
            // aqui: o terminating() já passou por flushBuffers() e resetou o
            // Sampler, então shouldRecord() faria um SEGUNDO sorteio — e uma
            // request que perdeu o primeiro poderia ganhar o segundo, inflando
            // a taxa efetiva de p para p + (1-p)·p.
            if (! $this->app->make(Sampler::class)->shouldRecordAtShutdown()) {
                return false;
            }

            // Same story for the request id: terminating() already dropped
            // it, and the entry recorded here belongs with the exception and
            // logs that went out under it.
            $this->app->make(RequestIdentity::class)->resume();

            $buffer->addRequest(
                $snapshot->capture((string) config('sqs-telemetry.project', 'laravel-app'))
            );

            return true;
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Hand the response to the client before spending time on network I/O.
     *
     * Only used on the unrouted path. When the kernel does handle the request
     * the host has already released the response by the time this runs, and
     * calling it twice would be an error.
     *
     * Anything written to the output buffer after this point is discarded, so
     * it stays opt-in.
     *
     * @return void
     */
    protected function releaseResponse()
    {
        if (! config('sqs-telemetry.capture.finish_request_before_flush', false)) {
            return;
        }

        try {
            if (function_exists('fastcgi_finish_request')) {
                fastcgi_finish_request();
            } elseif (function_exists('litespeed_finish_request')) {
                litespeed_finish_request();
            }
        } catch (Throwable $e) {
            // Shipping telemetry is not worth a fatal after the response.
        }
    }

    /**
     * Drain every buffer that has been resolved during this request.
     *
     * Safe to call more than once: each buffer clears itself before sending.
     *
     * @return void
     */
    protected function flushBuffers()
    {
        try {
            if ($this->app->bound(SqsBuffer::class)) {
                $this->app->make(SqsBuffer::class)->flush();
            }

            if ($this->app->bound(TimelineContext::class)) {
                $this->app->make(TimelineContext::class)->flush();
            }

            if ($this->app->bound(Sampler::class)) {
                $this->app->make(Sampler::class)->reset();
            }

            if ($this->app->bound(ReportedExceptions::class)) {
                $this->app->make(ReportedExceptions::class)->flush();
            }

            if ($this->app->bound(RequestIdentity::class)) {
                $this->app->make(RequestIdentity::class)->reset();
            }
        } catch (Throwable $e) {
            // Telemetry must never take the host application down with it —
            // least of all from a shutdown handler, where an exception would
            // surface as a fatal error after the response was already sent.
            TelemetryLog::step('flush.error', [
                'exception' => $e->getMessage(),
                'hint' => 'excecao durante o flush do buffer — antes de tudo era engolida em silencio',
            ], 'error');
        }
    }

    /**
     * Register listeners for timeline events if enabled in config.
     *
     * @return void
     */
    protected function registerTimelineListeners(): void
    {
        $timelineContext = $this->app->make(TimelineContext::class);
        $sampler = $this->app->make(Sampler::class);
        $sanitizer = $this->app->make(RequestSanitizer::class);

        // Database Queries
        if (config('sqs-telemetry.timeline.db', true)) {
            $this->app['events']->listen(QueryExecuted::class, function (QueryExecuted $event) use ($timelineContext, $sampler) {
                if (! $sampler->shouldRecord()) {
                    return;
                }

                // Determine connection name and database if available
                $connectionName = $event->connectionName ?? 'default';
                $database = $event->connection->getDatabaseName();

                $metadata = [
                    'connection' => $connectionName,
                    'database'   => $database,
                ];

                if (config('sqs-telemetry.timeline.db_bindings', true)) {
                    $metadata['bindings'] = $this->sanitizeBindings((string) $event->sql, (array) $event->bindings);
                }

                if (config('sqs-telemetry.timeline.db_source_location', true)) {
                    try {
                        $source = $this->resolveQuerySource();
                        if ($source) {
                            $metadata['source_file'] = $source['file'];
                            $metadata['source_line'] = $source['line'];
                        }
                    } catch (\Throwable $e) {
                        // Silently fail to avoid breaking query capture
                    }
                }

                $timelineContext->addEvent('db_query', $event->sql, $event->time, $metadata);
            });
        }

        // HTTP Client Requests
        if (config('sqs-telemetry.timeline.http', true)) {
            if (class_exists(ResponseReceived::class)) {
                $this->app['events']->listen(ResponseReceived::class, function (ResponseReceived $event) use ($timelineContext, $sampler, $sanitizer) {
                    if (! $sampler->shouldRecord()) {
                        return;
                    }

                    // Third-party APIs are fond of credentials in the query
                    // string (`?key=`, `?access_token=`).
                    $url = $sanitizer->url((string) $event->request->url());
                    $method = $event->request->method();
                    $status = $event->response->status();
                    
                    $durationMs = 0.0;
                    if (method_exists($event->response, 'handlerStats') && $event->response->handlerStats() && isset($event->response->handlerStats()['total_time'])) {
                        $durationMs = $event->response->handlerStats()['total_time'] * 1000;
                    }

                    $timelineContext->addEvent('http_request', "$method $url", $durationMs, [
                        'status' => $status,
                        'method' => $method,
                        'url'    => $url,
                        'host'   => (string) parse_url($url, PHP_URL_HOST),
                    ]);
                });
            }

            if (class_exists(ConnectionFailed::class)) {
                $this->app['events']->listen(ConnectionFailed::class, function (ConnectionFailed $event) use ($timelineContext, $sampler, $sanitizer) {
                    if (! $sampler->shouldRecord()) {
                        return;
                    }

                    $url = $sanitizer->url((string) $event->request->url());
                    $method = $event->request->method();
                    
                    $timelineContext->addEvent('http_request_failed', "$method $url", 0.0, [
                        'error'  => 'Connection Failed',
                        'method' => $method,
                        'url'    => $url,
                        'host'   => (string) parse_url($url, PHP_URL_HOST),
                    ]);
                });
            }
        }

        // Cache Operations (Basic Listeners)
        if (config('sqs-telemetry.timeline.cache', true)) {
            $cacheEvents = [
                \Illuminate\Cache\Events\CacheHit::class     => ['cache_hit', 'Cache hit'],
                \Illuminate\Cache\Events\CacheMissed::class  => ['cache_miss', 'Cache miss'],
                \Illuminate\Cache\Events\KeyWritten::class   => ['cache_write', 'Cache write'],
                \Illuminate\Cache\Events\KeyForgotten::class => ['cache_forget', 'Cache forget'],
            ];

            foreach ($cacheEvents as $eventClass => $descriptor) {
                list($type, $label) = $descriptor;

                $this->app['events']->listen($eventClass, function ($event) use ($timelineContext, $sampler, $sanitizer, $type, $label) {
                    if (! $sampler->shouldRecord()) {
                        return;
                    }

                    $key = $sanitizer->cacheKey($event->key ?? '');

                    $timelineContext->addEvent($type, "{$label}: " . $key, 0.0, [
                        'key' => $key,
                    ]);
                });
            }
        }

        // Jobs dispatched to a queue, where they are dispatched
        if (config('sqs-telemetry.timeline.jobs', true) && class_exists('Illuminate\Queue\Events\JobQueued')) {
            $this->app['events']->listen('Illuminate\Queue\Events\JobQueued', function ($event) use ($timelineContext, $sampler) {
                try {
                    if (! $sampler->shouldRecord()) {
                        return;
                    }

                    $name = SqsJobListener::jobName($event->job ?? null);
                    $context = [
                        'job'        => $name,
                        'connection' => isset($event->connectionName) ? (string) $event->connectionName : null,
                    ];

                    // `queue` is on the event from Laravel 10.x on.
                    if (isset($event->queue)) {
                        $context['queue'] = (string) $event->queue;
                    }

                    $timelineContext->addEvent('job_queued', "Job queued: {$name}", 0.0, $context);
                } catch (Throwable $e) {
                    // Dispatching must never fail because of telemetry.
                }
            });
        }

        // Logs & Exceptions (captured from MessageLogged event)
        $captureExceptions = config('sqs-telemetry.timeline.exceptions', true);
        $captureLogs = config('sqs-telemetry.timeline.logs', true);

        if ($captureExceptions || $captureLogs) {
            $buffer = $this->app->make(SqsBuffer::class);
            $reportedExceptions = $this->app->make(ReportedExceptions::class);

            $this->app['events']->listen(MessageLogged::class, function (MessageLogged $event) use ($timelineContext, $buffer, $sampler, $sanitizer, $reportedExceptions, $captureExceptions, $captureLogs) {
                // Skip internal SQS telemetry logs to avoid infinite loops
                if (isset($event->context['__sqs_telemetry'])) {
                    return;
                }

                $hasException = isset($event->context['exception']) && ($event->context['exception'] instanceof Throwable);

                // Handle exception logs
                if ($hasException && $captureExceptions && $sampler->shouldRecordExceptions()) {
                    $exception = $event->context['exception'];

                    if ($reportedExceptions->claim($exception)) {
                        // An unsampled request that turns out to have thrown is
                        // worth recording in full from here on.
                        $sampler->forceRecord();

                        try {
                            $message = $sanitizer->exceptionMessage($exception);
                            $handled = ExceptionOrigin::wasHandled();

                            $timelineContext->addEvent('exception', get_class($exception) . ': ' . $message, 0.0, [
                                'class'   => get_class($exception),
                                'message' => $message,
                                'file'    => $exception->getFile(),
                                'line'    => $exception->getLine(),
                                'handled' => $handled,
                            ]);

                            $request = request();

                            $buffer->addException([
                                'project'     => config('sqs-telemetry.project', 'laravel-app'),
                                'class'       => get_class($exception),
                                'message'     => $message,
                                'file'        => $exception->getFile(),
                                'line'        => $exception->getLine(),
                                'url'         => $request ? $sanitizer->url((string) $request->fullUrl()) : 'Console/Cli',
                                'method'      => $request ? $request->method() : null,
                                'timestamp'   => now()->toIso8601String(),
                                'handled'     => $handled,
                                'log_level'   => $event->level,
                                'stack_trace' => implode("\n", array_slice(explode("\n", $exception->getTraceAsString()), 0, 10)),
                            ]);
                        } catch (Throwable $e) {
                            // Silently fail to avoid infinite loops
                        }
                    }

                    return; // Exception already handled, skip general log capture
                }

                // Handle general logs (non-exception)
                if ($captureLogs && !$hasException && $this->meetsMinimumLogLevel($event->level) && $sampler->shouldRecord()) {
                    try {
                        $context = $sanitizer->context((array) $event->context);

                        // Add to timeline
                        $timelineContext->addEvent('log', "[{$event->level}] {$event->message}", 0.0, [
                            'level'   => $event->level,
                            'context' => $context,
                        ]);

                        // Send as standalone log entry
                        $request = request();

                        $buffer->addLog([
                            'project'   => config('sqs-telemetry.project', 'laravel-app'),
                            'level'     => $event->level,
                            'message'   => $event->message,
                            'context'   => $context,
                            'url'       => $request ? $sanitizer->url((string) $request->fullUrl()) : 'Console/Cli',
                            'method'    => $request ? $request->method() : null,
                            'timestamp' => now()->toIso8601String(),
                        ]);
                    } catch (Throwable $e) {
                        // Silently fail to avoid infinite loops
                    }
                }
            });
        }
    }

    /**
     * Mask credential bindings, keep the rest (see QueryBindingSanitizer).
     *
     * @param string $sql
     * @param array $bindings
     * @return array
     */
    protected function sanitizeBindings(string $sql, array $bindings): array
    {
        return $this->app->make(QueryBindingSanitizer::class)->sanitize($sql, $bindings);
    }

    /**
     * Whether a log line is severe enough to be shipped.
     *
     * Every recorded line becomes its own SQS message, so on a chatty
     * application `debug` and `info` are most of the bill.
     *
     * @param mixed $level
     * @return bool
     */
    protected function meetsMinimumLogLevel($level): bool
    {
        static $order = [
            'debug' => 0, 'info' => 1, 'notice' => 2, 'warning' => 3,
            'error' => 4, 'critical' => 5, 'alert' => 6, 'emergency' => 7,
        ];

        $minimum = strtolower((string) config('sqs-telemetry.limits.min_log_level', 'debug'));
        $level = strtolower((string) $level);

        if (! isset($order[$minimum], $order[$level])) {
            return true;
        }

        return $order[$level] >= $order[$minimum];
    }

    /**
     * Ship what a queued job produced when the job ends.
     *
     * A worker is one long process, and `terminating()` fires once, when it
     * exits. Without a per-job boundary everything a worker records sits in
     * memory until then: exceptions pile up unshipped for hours, the per-flush
     * log cap is reached once and silences logs for the rest of the worker's
     * life, and a SIGKILL takes all of it.
     *
     * @return void
     */
    protected function registerQueueListeners(): void
    {
        $flushAfterJob = (bool) config('sqs-telemetry.flush_after_job', true);
        $jobs = $this->jobListener();

        if (! $flushAfterJob && $jobs === null) {
            return;
        }

        $events = $this->app['events'];

        // Start each job clean: whatever the previous one left behind (its
        // exception is reported after its own events fire) goes out first,
        // and the job gets its own timeline and request_id.
        $events->listen('Illuminate\Queue\Events\JobProcessing', function ($event) use ($flushAfterJob, $jobs): void {
            if (! $this->ownsJobLifecycle($event)) {
                return;
            }

            if ($jobs !== null) {
                // A job left open by the previous one ships in this flush.
                $jobs->closeOpenFrame();
            }

            if ($flushAfterJob) {
                $this->flushBuffers();
            }

            if ($jobs !== null) {
                $jobs->starting($event);
            }
        });

        if ($jobs !== null) {
            $events->listen('Illuminate\Queue\Events\JobExceptionOccurred', function ($event) use ($jobs): void {
                if ($this->ownsJobLifecycle($event)) {
                    $jobs->exceptionOccurred($event);
                }
            });
        }

        $ends = [
            'Illuminate\Queue\Events\JobProcessed' => 'processed',
            'Illuminate\Queue\Events\JobFailed' => 'failed',
        ];

        // Laravel 10.x+: a job that threw and goes back to the queue. Older
        // versions say nothing, and the next job or loop closes the frame.
        if (class_exists('Illuminate\Queue\Events\JobReleasedAfterException')) {
            $ends['Illuminate\Queue\Events\JobReleasedAfterException'] = 'released';
        }

        foreach ($ends as $eventClass => $status) {
            $events->listen($eventClass, function ($event) use ($flushAfterJob, $jobs, $status): void {
                if (! $this->ownsJobLifecycle($event)) {
                    return;
                }

                // The job message goes into the buffer before it ships, so it
                // leaves in the same flush as everything the job produced.
                if ($jobs !== null) {
                    $jobs->finished($event, $this->jobStatus($event, $status));
                }

                if ($flushAfterJob) {
                    $this->flushBuffers();
                }
            });
        }

        // Fires between jobs, including while idle: catches the exception a
        // failed job reported after its last event, without waiting for the
        // next job to arrive.
        $events->listen('Illuminate\Queue\Events\Looping', function () use ($flushAfterJob, $jobs): void {
            try {
                if ($jobs !== null) {
                    $jobs->closeOpenFrame();
                }

                if ($flushAfterJob && $this->app->runningInConsole() && ! $this->app->make(SqsBuffer::class)->isEmpty()) {
                    $this->flushBuffers();
                }
            } catch (Throwable $e) {
                // Never a reason to stop the worker.
            }
        });
    }

    /**
     * The listener that turns each worker-run job into a `job` message, or
     * null when job capture is off.
     *
     * @return SqsJobListener|null
     */
    protected function jobListener(): ?SqsJobListener
    {
        if (! config('sqs-telemetry.timeline.jobs', true)) {
            return null;
        }

        return new SqsJobListener(
            $this->app->make(SqsBuffer::class),
            $this->app->make(TimelineContext::class)
        );
    }

    /**
     * A job that called `$this->release()` fires JobProcessed, not a release
     * event: the job knows it was released.
     *
     * @param mixed $event
     * @param string $status
     * @return string
     */
    protected function jobStatus($event, string $status): string
    {
        if ($status !== 'processed') {
            return $status;
        }

        try {
            return isset($event->job) && method_exists($event->job, 'isReleased') && $event->job->isReleased() === true
                ? 'released'
                : 'processed';
        } catch (Throwable $e) {
            return 'processed';
        }
    }

    /**
     * Whether a job event marks a lifecycle this package may flush on.
     *
     * A `sync` job runs inside whatever dispatched it — a web request, a
     * command — and that owner flushes. Flushing here would ship in the
     * middle of the request and wipe its timeline.
     *
     * @param mixed $event
     * @return bool
     */
    protected function ownsJobLifecycle($event): bool
    {
        try {
            return $this->app->runningInConsole() && ($event->connectionName ?? null) !== 'sync';
        } catch (Throwable $e) {
            return false;
        }
    }

    /**
     * Resolve the application-level source file and line that triggered a database query.
     * Uses debug_backtrace to find the first frame within the application code.
     *
     * @return array|null Returns ['file' => relative_path, 'line' => int] or null.
     */
    protected function resolveQuerySource(): ?array
    {
        $basePath = base_path();
        $vendorPath = base_path('vendor') . DIRECTORY_SEPARATOR;

        // Patterns to skip: vendor dir, Laravel framework internals, and this package
        $skipPatterns = [
            $vendorPath,
            DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR,
            // This package itself. Installed through a path repository it is
            // a symlink, PHP reports the real path, and that path is not
            // under vendor/ — every query would be attributed to this file.
            __DIR__ . DIRECTORY_SEPARATOR,
        ];

        $frames = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 50);

        foreach ($frames as $frame) {
            if (!isset($frame['file']) || !isset($frame['line'])) {
                continue;
            }

            $file = $frame['file'];

            // Skip files matching any skip pattern
            $skip = false;
            foreach ($skipPatterns as $pattern) {
                if (strpos($file, $pattern) !== false) {
                    $skip = true;
                    break;
                }
            }

            if ($skip) {
                continue;
            }

            // Skip PHP internal files (eval'd code, etc.)
            if (strpos($file, 'eval()') !== false || strpos($file, 'php://') !== false) {
                continue;
            }

            // Try to make the path relative to base_path
            if (strpos($file, $basePath) === 0) {
                $relativePath = ltrim(str_replace($basePath, '', $file), DIRECTORY_SEPARATOR);
            } else {
                // If not inside base_path, use the basename with parent dir for context
                $relativePath = basename(dirname($file)) . DIRECTORY_SEPARATOR . basename($file);
            }

            return [
                'file' => $relativePath,
                'line' => $frame['line'],
            ];
        }

        return null;
    }

    /**
     * Register listeners for Artisan command events if enabled in config.
     *
     * @return void
     */
    protected function registerCommandListeners(): void
    {
        if (!config('sqs-telemetry.timeline.commands', true)) {
            return;
        }

        $listener = new SqsCommandListener(
            $this->app->make(SqsBuffer::class),
            $this->app->make(TimelineContext::class),
            $this->app->make(Sampler::class)
        );

        $this->app['events']->listen(CommandStarting::class, [$listener, 'handleStarting']);
        $this->app['events']->listen(CommandFinished::class, [$listener, 'handleFinished']);
    }
}
