<?php

namespace Argos\Tests\Laravel;

use Argos\Core\TraceContext;
use Argos\Laravel\Argos;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class PropagationTest extends TestCase
{
    private const TRACE = '0af7651916cd43dd8448eb211c80319c';

    private const PARENT = 'b7ad6b7169203331';

    private const HEADER = '00-'.self::TRACE.'-'.self::PARENT.'-01';

    protected array $settings = [
        'argos.collectors.traces.enabled' => true,
        'argos.collectors.traces.slow_ms' => 0,
    ];

    /** @var list<?string> */
    private array $sentHeaders = [];

    protected function defineRoutes($router)
    {
        $router->get('/llama', function () {
            Http::get('https://uno.test');
            app(Factory::class)->get('https://dos.test');
            Log::warning('algo');
            report(new \RuntimeException('boom'));

            return 'ok';
        });
        $router->get('/propia', function () {
            Http::withHeaders(['traceparent' => 'mia'])->get('https://uno.test');

            return 'ok';
        });
    }

    protected function setUp(): void
    {
        parent::setUp();
        Http::fake(function ($request) {
            $this->sentHeaders[] = $request->header('traceparent')[0] ?? null;

            return Http::response('ok');
        });
    }

    /** @return list<array<string, mixed>> */
    private function spans(): array
    {
        return $this->argos->bodies('otlp/v1/traces')[0]['resourceSpans'][0]['scopeSpans'][0]['spans'];
    }

    public function test_an_incoming_trace_continues_in_spans_calls_errors_and_logs(): void
    {
        $this->get('/llama', ['traceparent' => self::HEADER])->assertOk();
        app()->terminate();

        $spans = $this->spans();
        $root = $spans[0];
        $this->assertSame([self::TRACE, self::PARENT], [$root['traceId'], $root['parentSpanId']]);
        $first = TraceContext::parse($this->sentHeaders[0]);
        $this->assertSame(self::TRACE, $first[0]);
        $this->assertSame($first[1], $spans[1]['spanId']);
        $this->assertSame(self::TRACE, TraceContext::parse($this->sentHeaders[1])[0]);
        $this->assertSame(self::TRACE, $this->argos->bodies('errors')[0]['traceId']);
        $record = $this->argos->bodies('logs')[0]['records'][0];
        $this->assertSame([self::TRACE, $root['spanId']], [$record['traceId'], $record['spanId']]);
    }

    public function test_an_invalid_header_is_replaced(): void
    {
        $this->get('/llama', ['traceparent' => '00-'.str_repeat('0', 32).'-'.self::PARENT.'-01'])->assertOk();

        $root = $this->spans()[0];
        $this->assertNotSame(str_repeat('0', 32), $root['traceId']);
        $this->assertArrayNotHasKey('parentSpanId', $root);
        $this->assertSame($root['traceId'], TraceContext::parse($this->sentHeaders[0])[0]);
    }

    public function test_a_header_set_by_the_caller_is_kept(): void
    {
        $this->get('/propia')->assertOk();

        $this->assertSame(['mia'], $this->sentHeaders);
    }

    public function test_ids_and_propagation_work_with_traces_off(): void
    {
        // The collector is already registered: what matters is that the ids do not come from it.
        config(['argos.collectors.traces.slow_ms' => 60000, 'argos.collectors.traces.sample_rate' => 0]);
        $this->get('/llama', ['traceparent' => self::HEADER])->assertOk();
        app()->terminate();

        $this->assertSame([], $this->argos->bodies('otlp/v1/traces'));
        $this->assertStringEndsWith('-00', $this->sentHeaders[0]);
        $this->assertSame(self::TRACE, $this->argos->bodies('errors')[0]['traceId']);
    }

    public function test_nothing_is_added_outside_a_request_or_job(): void
    {
        Http::get('https://uno.test');

        $this->assertSame([null], $this->sentHeaders);
    }

    public function test_each_queued_job_has_its_own_trace_and_keeps_it_for_the_report(): void
    {
        config(['queue.default' => 'sync']);
        TraceJob::dispatch();
        $first = TraceJob::$traceId;
        $this->assertNull(app(Argos::class)->trace()->traceId());
        TraceJob::dispatch();
        $this->assertNotSame($first, TraceJob::$traceId);
        $this->assertSame(TraceJob::$traceId, TraceContext::parse($this->sentHeaders[1])[0]);

        try {
            TraceJob::dispatch(true);
        } catch (\RuntimeException $e) {
            app(ExceptionHandler::class)->report($e);
        }
        app()->terminate();

        $this->assertSame(TraceJob::$traceId, $this->argos->bodies('errors')[0]['traceId']);
    }

    public function test_sampling_depends_only_on_the_trace_id(): void
    {
        $id = str_repeat('a', 24).'00000068'; // 104 % 100 = 4

        $this->assertTrue(TraceContext::sampled($id, 0.05));
        $this->assertFalse(TraceContext::sampled($id, 0.04));
        $this->assertFalse(TraceContext::sampled($id, 0));
        $this->assertTrue(TraceContext::sampled(str_repeat('f', 32), 1));
    }
}

class TraceJob implements \Illuminate\Contracts\Queue\ShouldQueue
{
    use \Illuminate\Bus\Queueable;
    use \Illuminate\Foundation\Bus\Dispatchable;
    use \Illuminate\Queue\InteractsWithQueue;

    public static ?string $traceId = null;

    private bool $fail;

    public function __construct(bool $fail = false)
    {
        $this->fail = $fail;
    }

    public function handle(): void
    {
        self::$traceId = app(Argos::class)->trace()->traceId();
        Http::get('https://uno.test');
        if ($this->fail) {
            throw new \RuntimeException('job');
        }
    }
}
