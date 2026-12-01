<?php

namespace Pablocarvalho\SqsTelemetry\Tests\Feature;

use Illuminate\Auth\GenericUser;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route;
use Pablocarvalho\SqsTelemetry\Contracts\Transport;
use Pablocarvalho\SqsTelemetry\Middleware\SqsTelemetryBufferMiddleware;
use Pablocarvalho\SqsTelemetry\Services\SqsBuffer;
use Pablocarvalho\SqsTelemetry\Services\TimelineContext;
use Pablocarvalho\SqsTelemetry\Tests\TestCase;

/**
 * Fields that let the consumer group and count: the declared route, the user
 * an event reached, the release that produced it, and structured context on
 * the timeline events a consumer aggregates (outgoing HTTP, cache keys).
 */
class RouteUserReleaseTest extends TestCase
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

            public function sendBatch(array $messages): void
            {
                foreach ($messages as $message) {
                    $this->sent[] = $message;
                }
            }
        };

        $app->instance(Transport::class, $this->transport);
        $app['config']->set('sqs-telemetry.enabled', true);
        $app['config']->set('sqs-telemetry.release', null);
    }

    protected function sentOfType(string $type): array
    {
        return array_values(array_filter($this->transport->sent, function ($message) use ($type) {
            return $message['type'] === $type;
        }));
    }

    public function test_the_request_carries_the_declared_route_and_its_name()
    {
        Route::get('/users/{user}/posts/{post}', function () {
            return 'ok';
        })->name('users.posts.show')->middleware(SqsTelemetryBufferMiddleware::class);

        Route::get('/health', function () {
            return 'ok';
        })->middleware(SqsTelemetryBufferMiddleware::class);

        $this->get('/users/42/posts/7')->assertOk();
        $this->get('/health')->assertOk();
        $this->app->make(SqsBuffer::class)->flush();

        $requests = $this->sentOfType('request');

        $this->assertCount(2, $requests);
        $this->assertSame('/users/{user}/posts/{post}', $requests[0]['route']);
        $this->assertSame('users.posts.show', $requests[0]['route_name']);
        $this->assertSame('/health', $requests[1]['route']);
        $this->assertArrayNotHasKey('route_name', $requests[1]);
    }

    public function test_a_request_without_a_matched_route_has_no_route_field()
    {
        $middleware = $this->app->make(SqsTelemetryBufferMiddleware::class);

        $middleware->handle(Request::create('http://localhost/solta', 'GET'), function () {
            return new Response('OK', 200);
        });

        $this->app->make(SqsBuffer::class)->flush();

        $request = $this->sentOfType('request')[0];

        $this->assertArrayNotHasKey('route', $request);
        $this->assertArrayNotHasKey('route_name', $request);
    }

    public function test_the_route_is_read_on_the_deferred_path_too()
    {
        config(['sqs-telemetry.capture.defer_request_to_flush' => true]);

        Route::get('/orders/{order}', function () {
            return 'ok';
        })->middleware(SqsTelemetryBufferMiddleware::class);

        $this->get('/orders/9')->assertOk();
        $this->app->make(SqsBuffer::class)->flush();

        $this->assertSame('/orders/{order}', $this->sentOfType('request')[0]['route']);
    }

    public function test_every_message_carries_the_id_of_the_authenticated_user()
    {
        $this->actingAs(new GenericUser(['id' => 7, 'name' => 'Ana', 'email' => 'ana@example.com']));

        $buffer = $this->app->make(SqsBuffer::class);
        $buffer->addException(['class' => 'X']);
        $buffer->addLog(['level' => 'warning', 'message' => 'm']);
        $buffer->flush();

        $this->assertCount(2, $this->transport->sent);

        foreach ($this->transport->sent as $message) {
            $this->assertSame('7', $message['user_id']);
            // Only the id leaves the application.
            $this->assertStringNotContainsString('ana@example.com', json_encode($message));
            $this->assertStringNotContainsString('Ana', json_encode($message));
        }
    }

    public function test_a_guest_has_no_user_id()
    {
        $buffer = $this->app->make(SqsBuffer::class);
        $buffer->addException(['class' => 'X']);
        $buffer->flush();

        $this->assertArrayNotHasKey('user_id', $this->transport->sent[0]);
    }

    public function test_user_capture_can_be_turned_off()
    {
        config(['sqs-telemetry.capture.user' => false]);
        $this->actingAs(new GenericUser(['id' => 7]));

        $buffer = $this->app->make(SqsBuffer::class);
        $buffer->addException(['class' => 'X']);
        $buffer->flush();

        $this->assertArrayNotHasKey('user_id', $this->transport->sent[0]);
    }

    public function test_every_message_carries_the_release_when_configured()
    {
        $buffer = $this->app->make(SqsBuffer::class);

        config(['sqs-telemetry.release' => 'a1b2c3d']);
        $buffer->addException(['class' => 'X']);
        $buffer->flush();

        config(['sqs-telemetry.release' => '']);
        $buffer->addException(['class' => 'Y']);
        $buffer->flush();

        $this->assertSame('a1b2c3d', $this->transport->sent[0]['release']);
        $this->assertArrayNotHasKey('release', $this->transport->sent[1]);
    }

    public function test_a_message_key_still_wins_over_the_identity()
    {
        config(['sqs-telemetry.release' => 'do-config']);

        $buffer = $this->app->make(SqsBuffer::class);
        $buffer->addException(['class' => 'X', 'release' => 'da-mensagem']);
        $buffer->flush();

        $this->assertSame('da-mensagem', $this->transport->sent[0]['release']);
    }

    public function test_outgoing_http_events_carry_method_url_and_host()
    {
        Http::fake([
            'api.example.com/*' => Http::response('ok', 201),
        ]);

        $timeline = $this->app->make(TimelineContext::class);
        $timeline->startRequest();

        Http::post('https://api.example.com/v1/charges?token=SEGREDO');

        $events = array_values(array_filter($timeline->getTimeline(), function ($event) {
            return $event['type'] === 'http_request';
        }));

        $this->assertCount(1, $events);
        $this->assertSame(201, $events[0]['context']['status']);
        $this->assertSame('POST', $events[0]['context']['method']);
        $this->assertSame('api.example.com', $events[0]['context']['host']);
        $this->assertSame($events[0]['context']['url'], substr($events[0]['description'], 5));
        $this->assertStringNotContainsString('SEGREDO', $events[0]['context']['url']);
        // The description old consumers parse is unchanged.
        $this->assertStringStartsWith('POST https://api.example.com/v1/charges', $events[0]['description']);
    }

    public function test_cache_events_carry_the_key()
    {
        $timeline = $this->app->make(TimelineContext::class);
        $timeline->startRequest();

        Cache::put('user:42:profile', 'x', 60);
        Cache::get('user:42:profile');
        Cache::get('nada:aqui');

        $events = array_values(array_filter($timeline->getTimeline(), function ($event) {
            return strpos($event['type'], 'cache_') === 0;
        }));

        $this->assertSame(['cache_write', 'cache_hit', 'cache_miss'], array_column($events, 'type'));
        $this->assertSame('user:42:profile', $events[1]['context']['key']);
        $this->assertSame('Cache hit: user:42:profile', $events[1]['description']);
        $this->assertSame('nada:aqui', $events[2]['context']['key']);
    }
}
