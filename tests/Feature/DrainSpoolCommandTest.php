<?php

namespace Pablocarvalho\SqsTelemetry\Tests\Feature;

use Illuminate\Support\Facades\Redis;
use Mockery;
use Pablocarvalho\SqsTelemetry\Services\SqsClientService;
use Pablocarvalho\SqsTelemetry\Tests\TestCase;
use ReflectionProperty;

/**
 * The drainer is the only thing standing between the spool and the queue, and
 * every way it can go wrong is silent: it runs from cron, nobody reads its
 * output, and a spool that is empty looks the same whether it was shipped or
 * thrown away.
 */
class DrainSpoolCommandTest extends TestCase
{
    /**
     * @var object
     */
    protected $redis;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'sqs-telemetry.enabled' => true,
            'sqs-telemetry.queue.url' => 'https://sqs.us-east-1.amazonaws.com/1/q',
            'sqs-telemetry.spool.key' => 'spool',
        ]);

        $this->redis = new class
        {
            /** @var array<string, array<int, string>> */
            public $lists = [];

            public function llen($key)
            {
                return count($this->lists[$key] ?? []);
            }

            public function lpop($key)
            {
                return empty($this->lists[$key]) ? null : array_shift($this->lists[$key]);
            }

            public function lpush($key, ...$values)
            {
                foreach ($values as $value) {
                    array_unshift($this->lists[$key], $value);
                }

                return $this->llen($key);
            }

            public function rpush($key, ...$values)
            {
                foreach ($values as $value) {
                    $this->lists[$key][] = $value;
                }

                return $this->llen($key);
            }

            public function ltrim($key, $start, $stop)
            {
                $this->lists[$key] = array_slice($this->lists[$key] ?? [], $start);

                return true;
            }
        };

        $this->redis->lists['spool'] = [];

        Redis::shouldReceive('connection')->andReturn($this->redis);
    }

    protected function spool(array $messages): void
    {
        foreach ($messages as $message) {
            $this->redis->lists['spool'][] = json_encode($message);
        }
    }

    protected function ids(string $key): array
    {
        return array_map(function ($raw) {
            return json_decode($raw, true)['message_id'];
        }, $this->redis->lists[$key] ?? []);
    }

    protected function bindSqs($client): void
    {
        $service = new SqsClientService();

        foreach (['client' => $client, 'clientResolved' => true] as $name => $value) {
            $property = new ReflectionProperty(SqsClientService::class, $name);
            $property->setAccessible(true);
            $property->setValue($service, $value);
        }

        $this->app->instance(SqsClientService::class, $service);
    }

    public function test_it_ships_the_spool()
    {
        $this->spool([['message_id' => 'a'], ['message_id' => 'b']]);

        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->once()->andReturn(['Failed' => []]);
        $this->bindSqs($client);

        $this->artisan('sqs-telemetry:drain')->assertExitCode(0);

        $this->assertSame([], $this->redis->lists['spool']);
    }

    public function test_it_refuses_to_run_without_a_queue_and_leaves_the_spool_alone()
    {
        config(['sqs-telemetry.queue.url' => '']);

        $this->spool([['message_id' => 'a'], ['message_id' => 'b']]);

        // A send with no queue URL is a no-op that rejects nothing. Draining
        // on top of that popped every message and delivered none.
        $this->artisan('sqs-telemetry:drain')->assertExitCode(1);

        $this->assertSame(['a', 'b'], $this->ids('spool'));
    }

    public function test_it_refuses_to_run_when_telemetry_is_disabled_on_this_host()
    {
        config(['sqs-telemetry.enabled' => false]);

        $this->spool([['message_id' => 'a']]);

        $this->artisan('sqs-telemetry:drain')->assertExitCode(1);

        $this->assertSame(['a'], $this->ids('spool'));
    }

    public function test_a_message_sqs_will_never_take_does_not_block_the_spool()
    {
        $this->spool([['message_id' => 'poison'], ['message_id' => 'b'], ['message_id' => 'c']]);

        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->once()->andReturnUsing(function ($args) {
            return ['Failed' => [['Id' => $args['Entries'][0]['Id'], 'Code' => 'InvalidMessageContents', 'SenderFault' => true]]];
        });
        $this->bindSqs($client);

        // It used to go back to the head of the list and fail every run after.
        $this->artisan('sqs-telemetry:drain')->assertExitCode(0);

        $this->assertSame([], $this->redis->lists['spool']);
        $this->assertSame(['poison'], $this->ids('spool:dead'));
    }

    public function test_a_transient_refusal_goes_back_on_the_spool_in_order()
    {
        $this->spool([['message_id' => 'a'], ['message_id' => 'b'], ['message_id' => 'c']]);

        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->once()->andReturnUsing(function ($args) {
            return ['Failed' => [
                ['Id' => $args['Entries'][0]['Id'], 'Code' => 'ServiceUnavailable', 'SenderFault' => false],
                ['Id' => $args['Entries'][2]['Id'], 'Code' => 'ServiceUnavailable', 'SenderFault' => false],
            ]];
        });
        $this->bindSqs($client);

        $this->artisan('sqs-telemetry:drain')->assertExitCode(1);

        // "b" arrived and must not be sent twice.
        $this->assertSame(['a', 'c'], $this->ids('spool'));
        $this->assertArrayNotHasKey('spool:dead', $this->redis->lists);
    }

    public function test_a_failed_call_puts_the_whole_batch_back()
    {
        $this->spool([['message_id' => 'a'], ['message_id' => 'b']]);

        $client = Mockery::mock();
        $client->shouldReceive('sendMessageBatch')->once()->andThrow(new \RuntimeException('rede caiu'));
        $this->bindSqs($client);

        $this->artisan('sqs-telemetry:drain')->assertExitCode(1);

        $this->assertSame(['a', 'b'], $this->ids('spool'));
    }
}
