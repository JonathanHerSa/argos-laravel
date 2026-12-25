<?php

namespace Argos\Tests\Laravel;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;

class LogsTest extends TestCase
{
    protected function defineRoutes($router)
    {
        $router->get('/avisa', function () {
            Log::info('no interesa');
            Log::warning('Cobro lento de ana@example.com', ['pedido' => 7, 'token' => 'abc123', 'lista' => [1], 'causa' => new \RuntimeException('x')]);
            Log::error('Argos: status 500 from errors');

            return 'ok';
        });
    }

    public function test_sends_warnings_and_errors_after_the_response(): void
    {
        config(['logging.default' => 'null', 'argos.release' => 'v9']);
        $this->actingAs($this->user())->get('/avisa')->assertOk();
        app()->terminate();

        $bodies = $this->argos->bodies('logs');
        $this->assertCount(1, $bodies);
        $this->assertSame('v9', $bodies[0]['release']);
        $this->assertCount(1, $bodies[0]['records']);
        $record = $bodies[0]['records'][0];
        $this->assertSame(['warn', '4821'], [$record['level'], $record['userId']]);
        $this->assertSame('Cobro lento de [email]', $record['message']);
        $this->assertSame(7, $record['attributes']['pedido']);
        $this->assertSame('[hidden]', $record['attributes']['token']);
        $this->assertArrayNotHasKey('lista', $record['attributes']);
        $this->assertStringStartsWith('RuntimeException', $record['attributes']['causa']);
    }

    public function test_long_runs_send_in_batches_that_fit(): void
    {
        for ($i = 0; $i < 90; $i++) {
            Log::warning(str_repeat('a', 1000), ['extra' => str_repeat('b', 300)]);
        }
        app()->terminate();

        $sizes = array_map(fn (array $b) => count($b['records']), $this->argos->bodies('logs'));
        $this->assertSame(90, array_sum($sizes));
        $this->assertLessThanOrEqual(40, max($sizes));
    }
}
