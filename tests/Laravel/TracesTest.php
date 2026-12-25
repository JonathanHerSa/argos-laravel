<?php

namespace Argos\Tests\Laravel;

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
}
