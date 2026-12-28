<?php

namespace Argos\Tests\Laravel;

use Argos\Laravel\Facades\Argos;
use Illuminate\Support\Facades\Route;

class MetricsTest extends TestCase
{
    protected function defineRoutes($router)
    {
        $router->get('/pedido', function () {
            Argos::count('pedidos');
            Argos::count('pedidos', 2);
            Argos::timing('pdf', 12.5);
            Argos::gauge('mal', 'no soy un número');

            return 'ok';
        });
    }

    public function test_sends_what_the_request_counted_once_it_ends(): void
    {
        $this->get('/pedido')->assertOk();
        app()->terminate();
        app()->terminate();

        $bodies = $this->argos->bodies('metrics');
        $this->assertCount(1, $bodies);
        $this->assertSame(['points'], array_keys($bodies[0]));
        $this->assertSame(['pedidos', 'pdf.count', 'pdf.p50', 'pdf.p95'], array_column($bodies[0]['points'], 'name'));
        $this->assertSame([3, 1, 12.5, 12.5], array_column($bodies[0]['points'], 'value'));
    }

    public function test_a_command_that_does_not_finish_sends_every_minute(): void
    {
        Argos::count('vueltas');
        $this->assertSame([], $this->argos->bodies('metrics'));
        $this->travel(61)->seconds();
        Argos::count('vueltas');

        $this->assertSame(2, $this->argos->bodies('metrics')[0]['points'][0]['value']);
    }

    public function test_what_could_not_be_delivered_is_retried(): void
    {
        $this->argos->down = true;
        $this->get('/pedido')->assertOk();
        app()->terminate();

        $this->argos->down = false;
        $this->artisan('argos:flush')->assertExitCode(0);

        $this->assertCount(1, $this->argos->bodies('metrics'));
    }
}
