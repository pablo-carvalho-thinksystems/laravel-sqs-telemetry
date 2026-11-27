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
