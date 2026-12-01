<?php

namespace Pablocarvalho\SqsTelemetry\Tests\Feature;

use Illuminate\Console\Events\CommandFinished;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Pablocarvalho\SqsTelemetry\Contracts\Transport;
use Pablocarvalho\SqsTelemetry\Listeners\SqsCommandListener;
use Pablocarvalho\SqsTelemetry\Services\RequestSanitizer;
use Pablocarvalho\SqsTelemetry\Services\Sampler;
use Pablocarvalho\SqsTelemetry\Services\ServerRequestSnapshot;
use Pablocarvalho\SqsTelemetry\Services\SqsBuffer;
use Pablocarvalho\SqsTelemetry\Services\TimelineContext;
use Pablocarvalho\SqsTelemetry\SqsTelemetryServiceProvider;
use Pablocarvalho\SqsTelemetry\Tests\TestCase;
use ReflectionMethod;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;

/**
 * Who owns the flush.
 *
 * A request, a console run and a queued job each have one boundary where the
 * buffer ships. These cover the places where something inside one of those
 * lifecycles used to behave as if it owned it.
 */
class LifecycleTest extends TestCase
{
    /**
     * @var object
     */
    protected $transport;

    protected function getEnvironmentSetUp($app)
    {
        // Bound before the provider boots, so the listeners it registers and
        // the tests share one buffer on top of this transport.
        $this->transport = new class implements Transport
        {
            /** @var array<int, array<string, mixed>> */
            public $sent = [];

            public function sendBatch(array $messages): void
            {
                foreach ($messages as $message) {
                    $this->sent[] = $message;
                }
            }
        };

        $app->instance(Transport::class, $this->transport);
        $app['config']->set('sqs-telemetry.enabled', true);
    }

    protected function starting(string $command): CommandStarting
    {
        return new CommandStarting($command, new ArrayInput([]), new NullOutput());
    }

    protected function finished(string $command, int $exit = 0): CommandFinished
    {
        return new CommandFinished($command, new ArrayInput([]), new NullOutput(), $exit);
    }

    protected function job()
    {
        $job = \Mockery::mock(\Illuminate\Contracts\Queue\Job::class)->shouldIgnoreMissing();
        $job->shouldReceive('payload')->andReturn([]);

        return $job;
    }

    protected function providerMethod(string $name): \Closure
    {
        $provider = new SqsTelemetryServiceProvider($this->app);
        $method = new ReflectionMethod($provider, $name);

        // Needed before PHP 8.1; deprecated (and logged) from PHP 8.5 on.
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        return function () use ($provider, $method) {
            return $method->invoke($provider);
        };
    }

    public function test_a_command_that_runs_another_is_still_recorded()
    {
        $buffer = $this->app->make(SqsBuffer::class);
        $timeline = $this->app->make(TimelineContext::class);
        $listener = new SqsCommandListener($buffer, $timeline);

        $listener->handleStarting($this->starting('app:outer'));
        $timeline->addEvent('db_query', 'outer query', 1.0);
        $listener->handleStarting($this->starting('app:inner'));
        $timeline->addEvent('db_query', 'inner query', 1.0);
        $listener->handleFinished($this->finished('app:inner'));
        $listener->handleFinished($this->finished('app:outer', 3));

        $byCommand = [];

        foreach ($this->transport->sent as $message) {
            $byCommand[$message['command']] = $message;
        }

        // The inner command used to clear the single start time, and the
        // outer one was dropped on the way out.
        $this->assertSame(['app:inner', 'app:outer'], array_keys($byCommand));
        $this->assertSame(3, $byCommand['app:outer']['exit_code']);

        // The inner entry carries only what happened while it ran.
        $this->assertSame(
            ['command_start', 'db_query', 'command_finished'],
            array_column($byCommand['app:inner']['timeline'], 'type')
        );
        $this->assertContains('outer query', array_column($byCommand['app:outer']['timeline'], 'description'));
        $this->assertContains('inner query', array_column($byCommand['app:outer']['timeline'], 'description'));
    }

    public function test_a_command_called_inside_a_request_leaves_the_request_alone()
    {
        $buffer = $this->app->make(SqsBuffer::class);
        $timeline = $this->app->make(TimelineContext::class);

        // Artisan::call() from a controller: the process is not a console run.
        $listener = new class($buffer, $timeline) extends SqsCommandListener
        {
            protected function runningInConsole(): bool
            {
                return false;
            }
        };

        $timeline->startRequest();
        $timeline->addEvent('db_query', 'select 1', 1.0);

        $listener->handleStarting($this->starting('app:inner'));
        $listener->handleFinished($this->finished('app:inner'));

        // Nothing shipped mid-request, and the request's timeline is intact.
        $this->assertSame([], $this->transport->sent);
        $this->assertSame(
            ['request_start', 'db_query', 'command_start', 'command_finished'],
            array_column($timeline->getTimeline(), 'type')
        );

        $buffer->flush();

        $this->assertSame(['app:inner'], array_column($this->transport->sent, 'command'));
    }

    public function test_a_command_run_by_a_queued_job_does_not_flush_for_the_worker()
    {
        $buffer = $this->app->make(SqsBuffer::class);
        $listener = new SqsCommandListener($buffer, $this->app->make(TimelineContext::class));

        $listener->handleStarting($this->starting('queue:work'));
        $listener->handleStarting($this->starting('app:inner'));
        $listener->handleFinished($this->finished('app:inner'));

        $this->assertSame([], $this->transport->sent);
        $this->assertFalse($buffer->isEmpty());
    }

    public function test_a_finished_job_ships_what_it_produced()
    {
        $buffer = $this->app->make(SqsBuffer::class);
        $buffer->addException(['class' => 'JobBlewUp']);

        event(new \Illuminate\Queue\Events\JobProcessed('redis', $this->job()));

        // It used to wait for the worker to exit.
        $this->assertSame(['JobBlewUp'], array_column($this->transport->sent, 'class'));
    }

    public function test_the_log_cap_resets_between_jobs()
    {
        config(['sqs-telemetry.limits.max_logs_per_request' => 2]);

        $job = $this->job();

        foreach (['first', 'second'] as $name) {
            event(new \Illuminate\Queue\Events\JobProcessing('redis', $job));

            Log::info("{$name} a");
            Log::info("{$name} b");
            Log::info("{$name} c (over the cap)");

            event(new \Illuminate\Queue\Events\JobProcessed('redis', $job));
        }

        $logs = array_values(array_filter($this->transport->sent, function ($message) {
            return $message['type'] === 'log';
        }));

        // The cap used to be reached once and silence the worker for good.
        $this->assertSame(['first a', 'first b', 'second a', 'second b'], array_column($logs, 'message'));
        $this->assertNotSame($logs[0]['request_id'], $logs[2]['request_id'], 'cada job tem seu request_id');
    }

    public function test_a_sync_job_does_not_flush_in_the_middle_of_its_host()
    {
        $buffer = $this->app->make(SqsBuffer::class);
        $buffer->addException(['class' => 'X']);

        event(new \Illuminate\Queue\Events\JobProcessed('sync', $this->job()));

        $this->assertSame([], $this->transport->sent);
    }

    public function test_the_shutdown_entry_keeps_the_request_id_and_weight_of_its_request()
    {
        $originalServer = $_SERVER;

        try {
            $_SERVER['REQUEST_METHOD'] = 'GET';
            $_SERVER['HTTP_HOST'] = 'x.test';
            $_SERVER['REQUEST_URI'] = '/';

            config([
                'sqs-telemetry.capture.fallback_to_shutdown' => true,
                'sqs-telemetry.sampling.rate' => 0.05,
            ]);

            $this->app->instance(ServerRequestSnapshot::class, new class(new RequestSanitizer(), new TimelineContext()) extends ServerRequestSnapshot
            {
                protected function sapi(): string
                {
                    return 'fpm-fcgi';
                }
            });

            $sampler = new class extends Sampler
            {
                protected function runningInConsole(): bool
                {
                    return false;
                }
            };
            $this->app->instance(Sampler::class, $sampler);

            // An exception promoted this request, and terminating() shipped it.
            $sampler->forceRecord();
            $this->app->make(SqsBuffer::class)->addException(['class' => 'X']);

            $this->providerMethod('flushBuffers')();
            $this->providerMethod('finishRequest')();
        } finally {
            $_SERVER = $originalServer;
        }

        $this->assertSame(['exception', 'request'], array_column($this->transport->sent, 'type'));

        list($exception, $request) = $this->transport->sent;

        $this->assertSame($exception['request_id'], $request['request_id']);
        // Captured with certainty, not by the 5% draw.
        $this->assertSame(1.0, $request['sampling_rate']);
    }

    public function test_an_uncaught_exception_is_not_reported_as_handled()
    {
        Route::get('/boom', function () {
            throw new \RuntimeException('ninguém pegou');
        });

        Route::get('/caught', function () {
            try {
                throw new \RuntimeException('peguei e reportei');
            } catch (\Throwable $e) {
                report($e);
            }

            return 'ok';
        });

        Route::get('/logged', function () {
            try {
                throw new \RuntimeException('peguei e loguei');
            } catch (\Throwable $e) {
                Log::error('falhou', ['exception' => $e]);
            }

            return 'ok';
        });

        $this->get('/boom')->assertStatus(500);
        $this->get('/caught')->assertOk();
        $this->get('/logged')->assertOk();

        $this->app->make(SqsBuffer::class)->flush();

        $handled = [];

        foreach ($this->transport->sent as $message) {
            if ($message['type'] === 'exception') {
                $handled[$message['message']] = $message['handled'];
            }
        }

        $this->assertSame([
            'ninguém pegou' => false,
            'peguei e reportei' => true,
            'peguei e loguei' => true,
        ], $handled);
    }

    public function test_logs_below_the_minimum_level_are_not_shipped()
    {
        config(['sqs-telemetry.limits.min_log_level' => 'warning']);

        Log::info('barulho');
        Log::warning('importa');

        $this->app->make(SqsBuffer::class)->flush();

        $this->assertSame(['importa'], array_column($this->transport->sent, 'message'));
    }

    public function test_urls_reach_the_queue_without_their_credentials()
    {
        Route::get('/reset', function () {
            Log::warning('pedido de reset');

            return 'ok';
        })->middleware(\Pablocarvalho\SqsTelemetry\Middleware\SqsTelemetryBufferMiddleware::class);

        $this->get('/reset?email=ana@example.com&token=SEGREDO')->assertOk();

        $this->app->make(SqsBuffer::class)->flush();

        $this->assertNotEmpty($this->transport->sent);

        foreach ($this->transport->sent as $message) {
            $this->assertStringNotContainsString('SEGREDO', json_encode($message), $message['type']);
            $this->assertStringContainsString('token=[REDACTED]', $message['url']);
        }
    }
}
