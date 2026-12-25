<?php

namespace Argos\Tests\Laravel;

use Illuminate\Support\Facades\Log;

class RetryTest extends TestCase
{
    protected function defineRoutes($router)
    {
        $router->get('/boom', function () {
            Log::warning('antes de fallar');
            throw new \RuntimeException('falla');
        });
        $router->get('/denied', fn () => response('no', 403));
    }

    public function test_what_could_not_be_delivered_goes_out_with_the_next_flush(): void
    {
        $this->argos->down = true;
        $this->get('/boom')->assertStatus(500);
        app()->terminate();
        $this->assertSame([], $this->argos->sent);

        $this->argos->down = false;
        $this->artisan('argos:flush')->assertExitCode(0);

        $this->assertCount(1, $this->argos->bodies('errors'));
        $messages = implode('|', array_map(fn (array $b) => $b['records'][0]['message'], $this->argos->bodies('logs')));
        $this->assertStringContainsString('antes de fallar', $messages);
        $this->assertStringContainsString('errors: down after', $messages);
    }

    public function test_the_next_delivery_that_works_takes_the_pending_ones_with_it(): void
    {
        $this->argos->down = true;
        $this->get('/boom')->assertStatus(500);
        app()->terminate();

        $this->argos->down = false;
        $this->get('/denied')->assertStatus(403);
        app()->terminate();

        $this->assertCount(1, $this->argos->bodies('errors'));
    }

    public function test_what_argos_rejects_is_not_retried(): void
    {
        $this->argos->status = 400;
        $this->get('/boom')->assertStatus(500);
        app()->terminate();

        $this->argos->status = 202;
        $this->argos->sent = [];
        $this->artisan('argos:flush')->assertExitCode(0);

        $this->assertSame([], $this->argos->bodies('errors'));
    }
}
