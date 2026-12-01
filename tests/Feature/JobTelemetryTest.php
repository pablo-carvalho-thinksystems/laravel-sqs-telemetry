<?php

namespace Pablocarvalho\SqsTelemetry\Tests\Feature;

use Illuminate\Queue\Events\JobExceptionOccurred;
use Illuminate\Queue\Events\JobFailed;
use Illuminate\Queue\Events\JobProcessed;
use Illuminate\Queue\Events\JobProcessing;
use Illuminate\Queue\Events\JobQueued;
use Illuminate\Queue\Events\Looping;
use Mockery;
use Pablocarvalho\SqsTelemetry\Contracts\Transport;
use Pablocarvalho\SqsTelemetry\Services\SqsBuffer;
use Pablocarvalho\SqsTelemetry\Services\TimelineContext;
use Pablocarvalho\SqsTelemetry\SqsTelemetryServiceProvider;
use Pablocarvalho\SqsTelemetry\Tests\TestCase;
use ReflectionMethod;
use RuntimeException;

/**
 * One `job` message per job a worker runs, shipped together with everything
 * the job produced.
 */
class JobTelemetryTest extends TestCase
{
    /**
     * @var object
     */
    protected $transport;

    protected function getEnvironmentSetUp($app)
    {
        $this->transport = new class implements Transport
        {
            /** @var array<int, array<string, mixed>> */
            public $sent = [];

            /** @var int */
            public $batches = 0;

            public function sendBatch(array $messages): void
            {
                $this->batches++;

                foreach ($messages as $message) {
                    $this->sent[] = $message;
                }
            }
        };

        $app->instance(Transport::class, $this->transport);
        $app['config']->set('sqs-telemetry.enabled', true);
        $app['config']->set('sqs-telemetry.project', 'app-teste');
    }

    protected function job(array $overrides = [])
    {
        $values = array_merge([
            'resolveName' => 'App\\Jobs\\SendInvoice',
            'getQueue' => 'emails',
            'attempts' => 2,
            'getJobId' => '1',
            'isReleased' => false,
        ], $overrides);

        $job = Mockery::mock(\Illuminate\Contracts\Queue\Job::class)->shouldIgnoreMissing();
        $job->shouldReceive('payload')->andReturn([]);

        foreach ($values as $method => $value) {
            $job->shouldReceive($method)->andReturn($value);
        }

        return $job;
    }

    protected function jobs(): array
    {
        return array_values(array_filter($this->transport->sent, function ($message) {
            return $message['type'] === 'job';
        }));
    }

    /**
     * Rebuild the queue listeners under the current config, as a fresh boot
     * would.
     */
    protected function reregisterQueueListeners(): void
    {
        $events = $this->app['events'];

        foreach ([JobProcessing::class, JobProcessed::class, JobFailed::class, JobExceptionOccurred::class, Looping::class,
            'Illuminate\Queue\Events\JobReleasedAfterException'] as $event) {
            $events->forget($event);
        }

        $provider = new SqsTelemetryServiceProvider($this->app);
        $method = new ReflectionMethod($provider, 'registerQueueListeners');
        // Needed before PHP 8.1; deprecated (and logged) from PHP 8.5 on.
        if (PHP_VERSION_ID < 80100) {
            $method->setAccessible(true);
        }

        $method->invoke($provider);
    }

    public function test_a_processed_job_ships_one_message_with_its_timeline_and_what_it_produced()
    {
        $job = $this->job();

        event(new JobProcessing('redis', $job));
        $this->app->make(TimelineContext::class)->addEvent('db_query', 'select 1', 1.5);
        $this->app->make(SqsBuffer::class)->addLog(['level' => 'info', 'message' => 'enviada']);
        event(new JobProcessed('redis', $job));

        $jobs = $this->jobs();

        $this->assertCount(1, $jobs);
        $this->assertSame('App\\Jobs\\SendInvoice', $jobs[0]['job']);
        $this->assertSame('emails', $jobs[0]['queue']);
        $this->assertSame('redis', $jobs[0]['connection']);
        $this->assertSame('processed', $jobs[0]['status']);
        $this->assertSame(2, $jobs[0]['attempts']);
        $this->assertSame('app-teste', $jobs[0]['project']);
        $this->assertIsFloat($jobs[0]['execution_time']);
        $this->assertArrayHasKey('timestamp', $jobs[0]);
        $this->assertArrayNotHasKey('exception_class', $jobs[0]);
        $this->assertSame(['job_start', 'db_query', 'job_finished'], array_column($jobs[0]['timeline'], 'type'));

        // Same flush: the log the job wrote and the job itself share a request_id.
        $this->assertSame(1, $this->transport->batches);
        $log = array_values(array_filter($this->transport->sent, function ($message) {
            return $message['type'] === 'log';
        }))[0];
        $this->assertSame($log['request_id'], $jobs[0]['request_id']);
        $this->assertSame(1.0, $jobs[0]['sampling_rate']);
    }

    public function test_a_failed_job_carries_its_exception()
    {
        $job = $this->job();
        $exception = new RuntimeException('gateway fora do ar');

        event(new JobProcessing('redis', $job));
        event(new JobExceptionOccurred('redis', $job, $exception));
        event(new JobFailed('redis', $job, $exception));

        $jobs = $this->jobs();

        $this->assertCount(1, $jobs);
        $this->assertSame('failed', $jobs[0]['status']);
        $this->assertSame(RuntimeException::class, $jobs[0]['exception_class']);
        $this->assertSame('gateway fora do ar', $jobs[0]['exception_message']);
    }

    public function test_a_job_that_released_itself_is_reported_as_released()
    {
        $job = $this->job(['isReleased' => true]);

        event(new JobProcessing('redis', $job));
        event(new JobProcessed('redis', $job));

        $this->assertSame(['released'], array_column($this->jobs(), 'status'));
    }

    public function test_a_job_released_after_an_exception_is_reported_as_released()
    {
        if (! class_exists('Illuminate\Queue\Events\JobReleasedAfterException')) {
            $this->markTestSkipped('Evento existe a partir do Laravel 10.');
        }

        $job = $this->job();
        $exception = new RuntimeException('tente de novo');

        event(new JobProcessing('redis', $job));
        event(new JobExceptionOccurred('redis', $job, $exception));
        event(new \Illuminate\Queue\Events\JobReleasedAfterException('redis', $job));

        $jobs = $this->jobs();

        $this->assertCount(1, $jobs);
        $this->assertSame('released', $jobs[0]['status']);
        $this->assertSame('tente de novo', $jobs[0]['exception_message']);
    }

    public function test_a_frame_left_open_after_an_exception_is_closed_as_released_on_the_next_loop()
    {
        // A Laravel without JobReleasedAfterException: nothing closes the frame.
        $job = $this->job();

        event(new JobProcessing('redis', $job));
        event(new JobExceptionOccurred('redis', $job, new RuntimeException('falhou')));
        $this->assertSame([], $this->jobs());

        event(new Looping('redis', 'default'));

        $jobs = $this->jobs();
        $this->assertCount(1, $jobs);
        $this->assertSame('released', $jobs[0]['status']);
        $this->assertSame(RuntimeException::class, $jobs[0]['exception_class']);
    }

    public function test_a_frame_left_open_after_an_exception_is_closed_by_the_next_job()
    {
        event(new JobProcessing('redis', $this->job(['getJobId' => '1'])));
        event(new JobExceptionOccurred('redis', $this->job(['getJobId' => '1']), new RuntimeException('falhou')));

        $next = $this->job(['getJobId' => '2', 'resolveName' => 'App\\Jobs\\Next']);
        event(new JobProcessing('redis', $next));
        event(new JobProcessed('redis', $next));

        $this->assertSame(
            [['App\\Jobs\\SendInvoice', 'released'], ['App\\Jobs\\Next', 'processed']],
            array_map(function ($job) {
                return [$job['job'], $job['status']];
            }, $this->jobs())
        );
    }

    public function test_a_frame_without_an_exception_and_without_an_end_is_dropped()
    {
        event(new JobProcessing('redis', $this->job()));
        event(new Looping('redis', 'default'));

        $this->assertSame([], $this->jobs());
    }

    public function test_one_message_per_job_even_when_several_end_events_arrive()
    {
        $job = $this->job();
        $exception = new RuntimeException('x');

        event(new JobProcessing('redis', $job));
        event(new JobExceptionOccurred('redis', $job, $exception));
        event(new JobFailed('redis', $job, $exception));
        event(new Looping('redis', 'default'));
        event(new JobProcessed('redis', $job));

        $this->assertSame(['failed'], array_column($this->jobs(), 'status'));
    }

    public function test_an_end_event_for_another_job_does_not_close_the_frame()
    {
        event(new JobProcessing('redis', $this->job(['getJobId' => '1'])));
        event(new JobProcessed('redis', $this->job(['getJobId' => '99'])));

        $this->assertSame([], $this->jobs());

        event(new JobProcessed('redis', $this->job(['getJobId' => '1'])));

        $this->assertCount(1, $this->jobs());
    }

    public function test_sync_jobs_are_part_of_their_host_and_not_recorded()
    {
        $job = $this->job();

        event(new JobProcessing('sync', $job));
        event(new JobProcessed('sync', $job));

        $this->assertSame([], $this->jobs());
    }

    public function test_jobs_are_recorded_without_flushing_when_flush_after_job_is_off()
    {
        config(['sqs-telemetry.flush_after_job' => false]);
        $this->reregisterQueueListeners();

        $job = $this->job();

        event(new JobProcessing('redis', $job));
        event(new JobProcessed('redis', $job));

        $this->assertSame([], $this->transport->sent);

        $this->app->make(SqsBuffer::class)->flush();

        $this->assertSame(['processed'], array_column($this->jobs(), 'status'));
    }

    public function test_job_capture_can_be_turned_off()
    {
        config(['sqs-telemetry.timeline.jobs' => false]);
        $this->reregisterQueueListeners();

        $job = $this->job();
        $this->app->make(SqsBuffer::class)->addException(['class' => 'X']);

        event(new JobProcessing('redis', $job));
        event(new JobProcessed('redis', $job));

        // The per-job flush still happens; only the job message is gone.
        $this->assertSame(['exception'], array_column($this->transport->sent, 'type'));
    }

    public function test_dispatching_a_job_adds_a_job_queued_event_to_the_timeline()
    {
        $timeline = $this->app->make(TimelineContext::class);
        $timeline->startRequest();

        $job = new class
        {
            public function displayName()
            {
                return 'App\\Jobs\\GenerateReport';
            }
        };

        if ((new ReflectionMethod(JobQueued::class, '__construct'))->getNumberOfParameters() >= 6) {
            event(new JobQueued('sqs', 'relatorios', '10', $job, '{}', null));
            event(new JobQueued('sqs', 'default', '11', function () {
            }, '{}', null));
        } else {
            event(new JobQueued('sqs', '10', $job));
            event(new JobQueued('sqs', '11', function () {
            }));
        }

        $queued = array_values(array_filter($timeline->getTimeline(), function ($event) {
            return $event['type'] === 'job_queued';
        }));

        $this->assertCount(2, $queued);
        $this->assertSame('Job queued: App\\Jobs\\GenerateReport', $queued[0]['description']);
        $this->assertSame('App\\Jobs\\GenerateReport', $queued[0]['context']['job']);
        $this->assertSame('sqs', $queued[0]['context']['connection']);
        $this->assertSame('Closure', $queued[1]['context']['job']);

        if (property_exists(JobQueued::class, 'queue')) {
            $this->assertSame('relatorios', $queued[0]['context']['queue']);
        }
    }
}
