<?php

namespace Argos\Tests\Laravel;

use Illuminate\Support\Facades\DB;

/** An app that already reports on its own must get traces and nothing twice. */
class AlongsideTest extends TestCase
{
    protected array $settings = [
        'argos.legacy_classes' => [\stdClass::class],
        'argos.collectors.traces.enabled' => true,
    ];

    protected function defineRoutes($router)
    {
        $router->get('/roto', function () {
            DB::select("select 'x' as a");
            throw new \RuntimeException('boom');
        });
    }

    public function test_only_traces_are_sent_next_to_a_hand_written_emitter(): void
    {
        $this->get('/roto')->assertStatus(500);

        $this->assertCount(1, $this->argos->bodies('otlp/v1/traces'));
        $this->assertSame([], $this->argos->bodies('errors'));
        $this->assertSame([], $this->argos->bodies('performance'));
    }
}
