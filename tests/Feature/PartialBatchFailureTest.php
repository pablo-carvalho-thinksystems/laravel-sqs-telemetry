<?php

namespace Pablocarvalho\SqsTelemetry\Tests\Feature;

use Mockery;
use Pablocarvalho\SqsTelemetry\Services\SqsClientService;
use Pablocarvalho\SqsTelemetry\Tests\TestCase;
use ReflectionProperty;

/**
 * `SendMessageBatch` answers 200 while refusing individual entries.
 *
 * Nothing throws, so a caller that ignores the response loses those messages
 * with no trace at all — the failure mode this covers.
 */
class PartialBatchFailureTest extends TestCase
{
    protected function service($client): SqsClientService
    {
        config([
            'sqs-telemetry.enabled' => true,
            'sqs-telemetry.queue.url' => 'https://sqs.us-east-1.amazonaws.com/1/q',
        ]);

        $service = new SqsClientService();

        // Skip client construction: the point here is how the response is read.
        foreach (['client' => $client, 'clientResolved' => true] as $name => $value) {
            $property = new ReflectionProperty(SqsClientService::class, $name);
            $property->setAccessible(true);
            $property->setValue($service, $value);
        }

        return $service;
    }

    public function test_it_reports_the_entries_sqs_refused()
    {
        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->once()->andReturnUsing(function ($args) {
            // Refuse the second of three entries.
            return ['Failed' => [['Id' => $args['Entries'][1]['Id'], 'Code' => 'Throttling']]];
        });

        $rejected = $this->service($client)->send([
            ['message_id' => 'a'],
            ['message_id' => 'b'],
            ['message_id' => 'c'],
        ]);

        $this->assertCount(1, $rejected);
        $this->assertSame('b', $rejected[0]['message_id']);
    }

    public function test_a_fully_accepted_batch_reports_nothing()
    {
        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->once()->andReturn(['Failed' => []]);

        $rejected = $this->service($client)->send([['message_id' => 'a'], ['message_id' => 'b']]);

        $this->assertSame([], $rejected);
    }

    public function test_a_call_that_throws_reports_every_message_as_unsent()
    {
        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->once()->andThrow(new \RuntimeException('rede caiu'));

        $messages = [['message_id' => 'a'], ['message_id' => 'b']];

        // Nothing arrived, so the drainer must be able to put all of it back.
        $this->assertCount(2, $this->service($client)->send($messages));
    }

    public function test_a_message_that_cannot_be_encoded_is_reported_not_dropped()
    {
        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->andReturn(['Failed' => []]);

        // NAN cannot be represented in JSON at all, with or without shedding.
        $rejected = $this->service($client)->send([
            ['message_id' => 'ok'],
            ['message_id' => 'bad', 'value' => NAN],
        ]);

        $this->assertCount(1, $rejected);
    }

    public function test_invalid_utf8_is_substituted_instead_of_costing_the_message()
    {
        $bodies = [];
        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->once()->andReturnUsing(function ($args) use (&$bodies) {
            $bodies = array_column($args['Entries'], 'MessageBody');

            return ['Failed' => []];
        });

        $rejected = $this->service($client)->send([['message_id' => 'a', 'url' => "/caf\xE9"]]);

        $this->assertSame([], $rejected);
        $this->assertCount(1, $bodies);
        $this->assertSame('a', json_decode($bodies[0], true)['message_id']);
    }

    public function test_a_message_too_large_to_shed_is_truncated_and_still_sent()
    {
        $bodies = [];
        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->once()->andReturnUsing(function ($args) use (&$bodies) {
            $bodies = array_column($args['Entries'], 'MessageBody');

            return ['Failed' => []];
        });

        // A log line has no timeline or payload to drop: its weight is the
        // message itself. It used to be refused forever.
        $report = $this->service($client)->sendReport([
            ['type' => 'log', 'message_id' => 'big', 'message' => str_repeat('x', 300000), 'context' => ['a' => 1]],
        ]);

        $this->assertSame(['retryable' => [], 'permanent' => []], $report);

        $sent = json_decode($bodies[0], true);

        $this->assertLessThan(240000, strlen($bodies[0]));
        $this->assertSame('big', $sent['message_id']);
        $this->assertStringContainsString('message', $sent['truncated_fields']);
    }

    /**
     * @param array $message
     * @return array The message as it reached SQS.
     */
    protected function sent(array $message): array
    {
        $bodies = [];
        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->once()->andReturnUsing(function ($args) use (&$bodies) {
            $bodies = array_column($args['Entries'], 'MessageBody');

            return ['Failed' => []];
        });

        $this->assertSame(['retryable' => [], 'permanent' => []], $this->service($client)->sendReport([$message]));
        $this->assertLessThanOrEqual((int) config('sqs-telemetry.limits.max_message_bytes'), strlen($bodies[0]));

        return json_decode($bodies[0], true);
    }

    protected function queryEvent(string $sql, int $line): array
    {
        $frames = [];

        for ($i = 0; $i < 5; $i++) {
            $frames[] = ['file' => 'app/Services/Reports/Level' . $i . '.php', 'line' => $line + $i, 'call' => 'App\\Services\\Reports\\Level' . $i . '::run'];
        }

        return [
            'type' => 'db_query',
            'description' => $sql,
            'duration_ms' => 1.5,
            'context' => [
                'connection' => 'pgsql',
                'bindings' => [1],
                'source_file' => $frames[0]['file'],
                'source_line' => $line,
                'source_frames' => $frames,
                'source_model' => 'App\\Models\\Item',
            ],
            'timestamp' => '2026-01-01T00:00:00.000000Z',
        ];
    }

    public function test_an_oversized_timeline_keeps_every_event_and_one_origin_per_call_site()
    {
        config(['sqs-telemetry.limits.max_message_bytes' => 60000]);

        $timeline = [['type' => 'request_start', 'description' => 'GET /', 'duration_ms' => 0, 'context' => [], 'timestamp' => 't']];

        // The N+1 shape: one query, one call site, two hundred times.
        for ($i = 0; $i < 200; $i++) {
            $timeline[] = $this->queryEvent('select * from items where order_id = ?', 42);
        }

        $timeline[] = $this->queryEvent('select * from orders', 10);

        $sent = $this->sent(['type' => 'request', 'message_id' => 'n1', 'timeline' => $timeline, 'payload' => ['a' => 1]]);

        $this->assertCount(202, $sent['timeline']);
        $this->assertSame('timeline.origins', $sent['truncated_fields']);
        $this->assertSame(['a' => 1], $sent['payload']);

        $withOrigin = array_values(array_filter($sent['timeline'], function ($event) {
            return isset($event['context']['source_frames']);
        }));

        $this->assertCount(2, $withOrigin);
        $this->assertSame(42, $withOrigin[0]['context']['source_line']);
        $this->assertSame(10, $withOrigin[1]['context']['source_line']);

        // The repeated ones keep what is theirs alone.
        $this->assertSame(['connection' => 'pgsql', 'bindings' => [1]], $sent['timeline'][2]['context']);
    }

    public function test_a_timeline_that_still_does_not_fit_is_cut_short_and_says_so()
    {
        config(['sqs-telemetry.limits.max_message_bytes' => 60000]);

        $timeline = [['type' => 'request_start', 'description' => 'GET /', 'duration_ms' => 0, 'context' => [], 'timestamp' => 't']];

        // Every query from a different line: no origin is a repeat of another.
        for ($i = 0; $i < 300; $i++) {
            $timeline[] = $this->queryEvent('select * from items where id = ' . $i, $i);
        }

        $timeline[] = ['type' => 'exception', 'description' => 'Boom', 'duration_ms' => 0, 'context' => [], 'timestamp' => 't'];
        $timeline[] = ['type' => 'response_sent', 'description' => '500', 'duration_ms' => 0, 'context' => [], 'timestamp' => 't'];
        // The cap on the number of events had already left 7 behind.
        $timeline[] = ['type' => 'timeline_truncated', 'description' => 'Timeline truncated: 7 event(s) dropped', 'duration_ms' => 0, 'context' => ['dropped' => 7], 'timestamp' => 't'];

        $sent = $this->sent(['type' => 'request', 'message_id' => 'cut', 'timeline' => $timeline]);

        $types = array_column($sent['timeline'], 'type');
        $queries = array_values(array_filter($sent['timeline'], function ($event) {
            return $event['type'] === 'db_query';
        }));

        $this->assertSame('request_start', $types[0]);
        $this->assertSame(['exception', 'response_sent', 'timeline_truncated'], array_slice($types, -3));
        $this->assertSame(1, count(array_keys($types, 'timeline_truncated', true)));

        // What stayed is the run from its start, with no holes.
        $this->assertGreaterThan(30, count($queries));
        $this->assertLessThan(300, count($queries));
        foreach ($queries as $index => $query) {
            $this->assertSame('select * from items where id = ' . $index, $query['description']);
            $this->assertArrayHasKey('source_frames', $query['context']);
        }

        $marker = end($sent['timeline']);
        $this->assertSame(300 - count($queries) + 7, $marker['context']['dropped']);
        $this->assertSame('message_size', $marker['context']['reason']);
        $this->assertSame('timeline.events', $sent['truncated_fields']);
    }

    public function test_the_timeline_is_dropped_whole_only_when_the_weight_is_elsewhere()
    {
        config(['sqs-telemetry.limits.max_message_bytes' => 60000]);

        $sent = $this->sent([
            'type' => 'request',
            'message_id' => 'payload',
            'timeline' => [$this->queryEvent('select 1', 1), $this->queryEvent('select 2', 2)],
            'payload' => ['blob' => str_repeat('x', 100000)],
        ]);

        $this->assertNull($sent['timeline']);
        $this->assertNull($sent['payload']);
        $this->assertSame('timeline,payload', $sent['truncated_fields']);
    }

    public function test_a_sender_fault_is_permanent_and_throttling_is_retryable()
    {
        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->once()->andReturnUsing(function ($args) {
            return ['Failed' => [
                ['Id' => $args['Entries'][0]['Id'], 'Code' => 'InvalidMessageContents', 'SenderFault' => true],
                ['Id' => $args['Entries'][1]['Id'], 'Code' => 'ServiceUnavailable', 'SenderFault' => false],
            ]];
        });

        $report = $this->service($client)->sendReport([
            ['message_id' => 'bad'],
            ['message_id' => 'busy'],
            ['message_id' => 'fine'],
        ]);

        $this->assertSame(['bad'], array_column($report['permanent'], 'message_id'));
        $this->assertSame(['busy'], array_column($report['retryable'], 'message_id'));
    }

    public function test_a_failure_midway_does_not_report_what_already_arrived()
    {
        config(['sqs-telemetry.limits.max_message_bytes' => 1000]);

        $calls = 0;
        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->twice()->andReturnUsing(function () use (&$calls) {
            if (++$calls === 2) {
                throw new \RuntimeException('rede caiu');
            }

            return ['Failed' => []];
        });

        // Two messages that cannot share a 1000-byte call: two calls.
        $report = $this->service($client)->sendReport([
            ['message_id' => 'first', 'pad' => str_repeat('a', 600)],
            ['message_id' => 'second', 'pad' => str_repeat('b', 600)],
        ]);

        // Requeueing "first" would deliver it twice.
        $this->assertSame(['second'], array_column($report['retryable'], 'message_id'));
    }

    public function test_the_client_is_built_with_timeouts()
    {
        config([
            'sqs-telemetry.enabled' => true,
            'sqs-telemetry.queue.url' => 'https://sqs.us-east-1.amazonaws.com/1/q',
            'sqs-telemetry.aws.key' => 'k',
            'sqs-telemetry.aws.secret' => 's',
            'sqs-telemetry.aws.connect_timeout' => 1.5,
            'sqs-telemetry.aws.timeout' => 4,
        ]);

        $service = new SqsClientService();
        $method = new \ReflectionMethod(SqsClientService::class, 'clientConfig');
        $method->setAccessible(true);
        $config = $method->invoke($service);

        // Without these the SDK waits forever, with a PHP worker held.
        $http = $config['http'];

        $this->assertSame(1, $config['retries']);
        $this->assertSame(1.5, $http['connect_timeout']);
        $this->assertSame(4.0, $http['timeout']);
    }
}
