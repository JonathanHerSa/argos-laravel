<?php

namespace Argos\Tests\Laravel;

use Argos\Laravel\Argos;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class TracesTest extends TestCase
{
    protected array $settings = [
        'argos.collectors.traces.enabled' => true,
        'argos.collectors.traces.slow_ms' => 60000,
        'argos.collectors.traces.sample_rate' => 0,
    ];

    protected function defineRoutes($router)
    {
        $router->get('/muchas', function () {
            for ($i = 0; $i < 150; $i++) {
                DB::select('select ? + ? as total', [$i, 1]);
            }

            return 'ok';
        });
        $router->get('/avisos', function () {
            PingJob::dispatch();
            app(Argos::class)->measure('sdk.publish', fn () => usleep(25000));

            return 'ok';
        });
        $router->get('/facturas/{id}', function () {
            DB::select('select ? as secret', ['Juan Perez']);
            Http::get('https://pagos.test/cobros/9?token=abc');

            return 'ok';
        });
        $router->get('/roto/{id}', function () {
            DB::select("select 'ana@example.com' as correo");

            return response('no', 500);
        });
    }

    /** @return list<array<string, mixed>> */
    private function spans(): array
    {
        $bodies = $this->argos->bodies('otlp/v1/traces');

        return $bodies === [] ? [] : $bodies[0]['resourceSpans'][0]['scopeSpans'][0]['spans'];
    }

    /** @param  array<string, mixed>  $span */
    private function attributes(array $span): array
    {
        $result = [];
        foreach ($span['attributes'] as $attribute) {
            $result[$attribute['key']] = $attribute['value']['stringValue'];
        }

        return $result;
    }

    public function test_a_failed_request_sends_its_steps_without_values(): void
    {
        $this->get('/roto/5');

        [$root, $query] = $this->spans();
        $this->assertSame(['GET /roto/:id', 2], [$root['name'], $root['status']['code']]);
        $this->assertSame($root['spanId'], $query['parentSpanId']);
        $this->assertSame($root['traceId'], $query['traceId']);
        $this->assertSame(32, strlen($root['traceId']));
        $this->assertSame('/roto/:id', $this->attributes($root)['http.route']);
        $this->assertStringNotContainsString('ana@example.com', json_encode($this->spans()));
    }

    public function test_a_fast_healthy_request_is_not_sent(): void
    {
        Http::fake();
        $this->get('/facturas/5')->assertOk();

        $this->assertSame([], $this->spans());
    }

    public function test_slow_requests_include_queries_and_outgoing_calls(): void
    {
        Http::fake();
        config(['argos.collectors.traces.slow_ms' => 0]);
        $this->get('/facturas/5')->assertOk();

        $names = array_column($this->spans(), 'name');
        $this->assertContains('GET pagos.test', $names);
        $this->assertStringNotContainsString('token=abc', json_encode($this->spans()));
        $this->assertStringNotContainsString('Juan Perez', json_encode($this->spans()));
    }

    /** @return array<string, mixed> */
    private function summary(): array
    {
        return json_decode($this->attributes($this->spans()[0])['argos.steps'], true);
    }

    public function test_every_step_is_summarized_even_past_the_detail_limit(): void
    {
        config(['argos.collectors.traces.slow_ms' => 0]);
        $this->get('/muchas')->assertOk();

        $this->assertLessThanOrEqual(101, count($this->spans()));
        $group = $this->summary()['groups'][0];
        $this->assertSame(['db', 'select ? + ? as total', 150], [$group['kind'], $group['name'], $group['count']]);
    }

    public function test_jobs_and_measured_calls_are_steps_and_are_not_counted_twice(): void
    {
        config(['argos.collectors.traces.slow_ms' => 0, 'queue.default' => 'sync']);
        $this->get('/avisos')->assertOk();

        $groups = [];
        foreach ($this->summary()['groups'] as $group) {
            $groups[$group['kind'].' '.$group['name']] = $group;
        }
        $this->assertSame(1, $groups['job '.PingJob::class]['count']);
        $this->assertSame(1, $groups['custom sdk.publish']['count']);
        $this->assertGreaterThanOrEqual(20, $groups['custom sdk.publish']['totalMs']);
        $this->assertContains('sdk.publish', array_column($this->spans(), 'name'));
        $root = $this->spans()[0];
        $this->assertLessThanOrEqual(
            ($root['endTimeUnixNano'] - $root['startTimeUnixNano']) / 1e6,
            $this->summary()['coveredMs']
        );
    }

    public function test_measure_returns_the_value_and_lets_exceptions_through(): void
    {
        $this->assertSame(7, app(Argos::class)->measure('sdk.sum', fn () => 7));
        $this->expectException(\LogicException::class);
        app(Argos::class)->measure('sdk.boom', function (): void {
            throw new \LogicException('no');
        });
    }

    public function test_a_scheduler_request_is_marked(): void
    {
        config(['argos.collectors.traces.slow_ms' => 0]);
        $this->get('/avisos', ['User-Agent' => 'Google-Cloud-Scheduler'])->assertOk();

        $this->assertSame('scheduler', $this->attributes($this->spans()[0])['argos.trigger']);
    }
}

class PingJob implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Bus\Queueable;
    use \Illuminate\Foundation\Bus\Dispatchable;
    use \Illuminate\Queue\InteractsWithQueue;

    public function handle(): void
    {
        DB::select('select 1');
    }
}
