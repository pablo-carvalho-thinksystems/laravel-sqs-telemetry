<?php

declare(strict_types=1);

namespace Pablocarvalho\SqsTelemetry\Tests\Feature;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Pablocarvalho\SqsTelemetry\Services\TimelineContext;
use Pablocarvalho\SqsTelemetry\Tests\TestCase;

class OriginOrder extends Model
{
    protected $table = 'origin_orders';

    protected $guarded = [];

    public $timestamps = false;

    public function items()
    {
        return $this->hasMany(OriginItem::class, 'order_id');
    }
}

class OriginItem extends Model
{
    protected $table = 'origin_items';

    protected $guarded = [];

    public $timestamps = false;
}

class OriginRepository
{
    public function names(): array
    {
        return DB::table('origin_orders')->pluck('name')->all();
    }
}

class QueryOriginTest extends TestCase
{
    protected function getEnvironmentSetUp($app)
    {
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]);
    }

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('sqs-telemetry.timeline.db', true);
        config()->set('sqs-telemetry.timeline.db_source_location', true);
        config()->set('sqs-telemetry.timeline.db_source_threshold_ms', 0);
        config()->set('sqs-telemetry.timeline.db_source_repeat', 0);
        config()->set('sqs-telemetry.timeline.db_source_sample_rate', 0);
        config()->set('sqs-telemetry.timeline.db_source_frames', 5);
        config()->set('sqs-telemetry.timeline.db_source_eloquent', true);

        Schema::create('origin_orders', function ($table) {
            $table->increments('id');
            $table->string('name');
        });
        Schema::create('origin_items', function ($table) {
            $table->increments('id');
            $table->unsignedInteger('order_id');
        });

        $order = OriginOrder::create(['name' => 'first']);
        OriginItem::create(['order_id' => $order->id]);
        OriginItem::create(['order_id' => $order->id]);

        $this->timeline()->flush();
    }

    protected function timeline(): TimelineContext
    {
        return $this->app->make(TimelineContext::class);
    }

    /**
     * @return array<int, array<string, mixed>> context of each db_query event
     */
    protected function queries(): array
    {
        $contexts = [];

        foreach ($this->timeline()->getTimeline() as $event) {
            if ($event['type'] === 'db_query') {
                $contexts[] = $event['context'] + ['sql' => $event['description']];
            }
        }

        return $contexts;
    }

    public function test_it_sends_the_application_frames_with_the_method_each_one_sits_in()
    {
        (new OriginRepository())->names();

        $query = $this->queries()[0];

        $this->assertSame('Feature/QueryOriginTest.php', $query['source_file']);
        $this->assertIsInt($query['source_line']);

        $frames = $query['source_frames'];
        $this->assertSame($query['source_file'], $frames[0]['file']);
        $this->assertSame($query['source_line'], $frames[0]['line']);
        // The repository is where the query is built; the test is who called it.
        $this->assertSame(OriginRepository::class . '::names', $frames[0]['call']);
        $this->assertSame(self::class . '::' . __FUNCTION__, $frames[1]['call']);

        foreach ($frames as $frame) {
            $this->assertSame(['file', 'line', 'call'], array_keys($frame));
            $this->assertStringNotContainsString('vendor/', $frame['file']);
        }
    }

    public function test_it_limits_the_number_of_frames()
    {
        config()->set('sqs-telemetry.timeline.db_source_frames', 1);

        (new OriginRepository())->names();

        $this->assertCount(1, $this->queries()[0]['source_frames']);
    }

    public function test_a_fast_query_is_not_traced_when_a_threshold_is_set()
    {
        config()->set('sqs-telemetry.timeline.db_source_threshold_ms', 60000);

        (new OriginRepository())->names();

        $query = $this->queries()[0];
        $this->assertArrayNotHasKey('source_file', $query);
        $this->assertArrayNotHasKey('source_frames', $query);
    }

    public function test_a_query_that_keeps_repeating_is_traced_at_every_multiple_of_the_limit()
    {
        config()->set('sqs-telemetry.timeline.db_source_threshold_ms', 60000);
        config()->set('sqs-telemetry.timeline.db_source_repeat', 3);

        $repository = new OriginRepository();

        for ($i = 0; $i < 7; $i++) {
            $repository->names();
        }

        $traced = array_map(function (array $query): bool {
            return isset($query['source_frames']);
        }, $this->queries());

        $this->assertSame([false, false, true, false, false, true, false], $traced);
    }

    public function test_a_fast_query_that_is_not_repeated_is_traced_by_the_sample()
    {
        config()->set('sqs-telemetry.timeline.db_source_threshold_ms', 60000);
        config()->set('sqs-telemetry.timeline.db_source_sample_rate', 1);

        (new OriginRepository())->names();

        $this->assertSame(OriginRepository::class . '::names', $this->queries()[0]['source_frames'][0]['call']);
    }

    public function test_the_sample_takes_roughly_its_share_of_the_queries()
    {
        config()->set('sqs-telemetry.timeline.db_source_threshold_ms', 60000);
        config()->set('sqs-telemetry.timeline.db_source_sample_rate', 0.5);
        config()->set('sqs-telemetry.limits.max_timeline_events', 1000);

        $origin = $this->app->make(\Pablocarvalho\SqsTelemetry\Services\QueryOrigin::class);
        $taken = 0;

        mt_srand(7);

        for ($i = 0; $i < 400; $i++) {
            $taken += $origin->shouldCapture('select ' . $i, 1.0) ? 1 : 0;
        }

        mt_srand();

        $this->assertGreaterThan(140, $taken);
        $this->assertLessThan(260, $taken);
    }

    public function test_a_stack_without_application_code_falls_back_to_the_package_frames()
    {
        $origin = $this->app->make(\Pablocarvalho\SqsTelemetry\Services\QueryOrigin::class);
        // Fora do base_path do testbench, que fica ele mesmo dentro de vendor/.
        $base = '/srv/app';

        $trace = [
            ['file' => $base . '/vendor/laravel/framework/src/Illuminate/Database/Connection.php', 'line' => 10, 'function' => 'run', 'class' => 'Illuminate\\Database\\Connection'],
            ['file' => $base . '/vendor/acme/audit/src/Recorder.php', 'line' => 42, 'function' => 'select', 'class' => 'Illuminate\\Database\\Connection'],
            ['file' => $base . '/vendor/laravel/framework/src/Illuminate/Console/Command.php', 'line' => 99, 'function' => 'record', 'class' => 'Acme\\Audit\\Recorder'],
        ];

        $this->assertSame([], $origin->applicationFrames($trace, 5));
        $this->assertSame(
            [['file' => 'src/Recorder.php', 'line' => 42, 'call' => 'Acme\\Audit\\Recorder::record']],
            $origin->applicationFrames($trace, 5, true)
        );
    }

    public function test_the_repetition_count_starts_over_with_the_timeline()
    {
        config()->set('sqs-telemetry.timeline.db_source_threshold_ms', 60000);
        config()->set('sqs-telemetry.timeline.db_source_repeat', 2);

        $repository = new OriginRepository();
        $repository->names();

        // A new request, command or job: the previous run does not count.
        $this->timeline()->flush();
        $repository->names();

        $this->assertArrayNotHasKey('source_frames', $this->queries()[0]);
    }

    public function test_a_lazy_load_names_the_model_the_relation_and_its_parent()
    {
        $order = OriginOrder::query()->first();
        $this->timeline()->flush();

        $order->items;

        $query = $this->queries()[0];

        $this->assertSame(OriginItem::class, $query['source_model']);
        $this->assertSame('items', $query['source_relation']);
        $this->assertSame(OriginOrder::class, $query['source_parent']);
        $this->assertTrue($query['source_lazy']);
        $this->assertSame(self::class . '::' . __FUNCTION__, $query['source_frames'][0]['call']);
    }

    public function test_an_eager_load_names_the_relation_and_is_not_lazy()
    {
        OriginOrder::with('items')->get();

        $queries = $this->queries();

        $this->assertSame(OriginOrder::class, $queries[0]['source_model']);
        $this->assertArrayNotHasKey('source_relation', $queries[0]);

        $this->assertSame(OriginItem::class, $queries[1]['source_model']);
        $this->assertSame('items', $queries[1]['source_relation']);
        $this->assertSame(OriginOrder::class, $queries[1]['source_parent']);
        $this->assertFalse($queries[1]['source_lazy']);
    }

    public function test_a_query_builder_query_has_no_model()
    {
        (new OriginRepository())->names();

        $this->assertArrayNotHasKey('source_model', $this->queries()[0]);
    }

    public function test_the_eloquent_lookup_can_be_turned_off()
    {
        config()->set('sqs-telemetry.timeline.db_source_eloquent', false);

        OriginOrder::query()->first()->items;

        foreach ($this->queries() as $query) {
            $this->assertArrayHasKey('source_frames', $query);
            $this->assertArrayNotHasKey('source_model', $query);
            $this->assertArrayNotHasKey('source_relation', $query);
        }
    }

    public function test_nothing_is_sent_when_the_origin_is_turned_off()
    {
        config()->set('sqs-telemetry.timeline.db_source_location', false);

        (new OriginRepository())->names();

        $query = $this->queries()[0];
        $this->assertArrayNotHasKey('source_file', $query);
        $this->assertArrayNotHasKey('source_frames', $query);
    }

    public function test_no_argument_value_leaves_with_the_origin()
    {
        OriginOrder::query()->where('name', 'segredo-do-cliente')->first();

        $query = $this->queries()[0];
        unset($query['bindings'], $query['sql']);

        $this->assertStringNotContainsString('segredo-do-cliente', json_encode($query));
    }
}
