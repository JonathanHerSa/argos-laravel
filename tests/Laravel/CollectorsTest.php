<?php

namespace Argos\Tests\Laravel;

use Argos\Laravel\Facades\Argos;
use Illuminate\Auth\Events\Failed;
use Illuminate\Auth\Events\Login;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;

class CollectorsTest extends TestCase
{
    protected function defineRoutes($router)
    {
        $router->get('/facturas/{id}', function () {
            DB::select('select ? as secret', ['Juan Perez']);

            return 'ok';
        });
        $router->get('/boom/{id}', function () {
            throw new \RuntimeException('Failed for ana@example.com');
        });
        $router->get('/denied', fn () => response('no', 403));
        $router->get('/invalid', fn () => request()->validate(['name' => 'required']));
    }

    public function test_reports_exceptions_after_the_response_with_only_contract_fields(): void
    {
        $this->actingAs($this->user())->get('/boom/9?token=abc')->assertStatus(500);

        $errors = $this->argos->bodies('errors');
        $this->assertCount(1, $errors);
        $e = $errors[0];
        $this->assertSame([], array_diff(array_keys($e), [
            'level', 'message', 'platform', 'exceptionClass', 'file', 'line', 'stack', 'statusCode',
            'environment', 'release', 'occurredAt', 'route', 'method', 'userId', 'context', 'traceId',
        ]));
        $this->assertSame(['error', 'laravel', '/boom/:id', 'GET', '4821'], [$e['level'], $e['platform'], $e['route'], $e['method'], $e['userId']]);
        $this->assertStringNotContainsString('ana@example.com', json_encode($e));
        $this->assertStringNotContainsString('token=abc', json_encode($e));
    }

    public function test_validation_errors_are_not_errors(): void
    {
        $this->getJson('/invalid')->assertStatus(422);
        $this->assertSame([], $this->argos->bodies('errors'));
    }

    public function test_measures_routes_and_flushes_with_the_command(): void
    {
        $this->get('/facturas/5')->assertOk();
        $this->artisan('argos:flush', ['--current' => true])->assertExitCode(0);

        $item = $this->argos->bodies('performance')[0]['items'][0];
        $this->assertSame(['/facturas/:id', 'GET', 1], [$item['route'], $item['method'], $item['count']]);
    }

    public function test_slow_queries_send_sql_without_bindings(): void
    {
        config(['argos.collectors.slow_queries.threshold_ms' => 0.000001]);
        $this->get('/facturas/5')->assertOk();

        $q = $this->argos->bodies('slow-queries')[0];
        $this->assertSame('select ? as secret', $q['fingerprint']);
        $this->assertSame('/facturas/:id', $q['route']);
        $this->assertStringNotContainsString('Juan', json_encode($this->argos->sent));
    }

    public function test_an_idle_queue_worker_reports_no_slow_queries(): void
    {
        config(['argos.collectors.slow_queries.threshold_ms' => 0.000001]);

        event(new \Illuminate\Queue\Events\Looping('database', 'default'));
        DB::select('select 1 as polling');
        config(['queue.default' => 'sync']);
        dispatch(function (): void {
            DB::select('select 2 as inside_a_job');
        });
        DB::select('select 3 as polling_again');
        $this->app->terminate();

        $this->assertCount(1, $this->argos->bodies('slow-queries'));
    }

    public function test_the_test_command_can_report_an_error_like_a_real_one(): void
    {
        $this->artisan('argos:test', ['--report' => true])->assertExitCode(0);
        $this->app->terminate();

        $messages = array_column($this->argos->bodies('errors'), 'message');
        $this->assertContains('Argos: error de prueba del manejador', $messages);
    }

    public function test_auth_events_send_id_and_truncated_ip_only(): void
    {
        Event::dispatch(new Failed('web', null, ['email' => 'ana@example.com', 'password' => 'hunter2']));
        Event::dispatch(new Login('web', $this->user(), false));
        app()->terminate();

        [$failed, $login] = $this->argos->events();
        $this->assertSame(['login_failed', 401, '127.0.0.0'], [$failed['type'], $failed['statusCode'], $failed['ip']]);
        $this->assertArrayNotHasKey('userId', $failed);
        $this->assertSame(['login_success', '4821'], [$login['type'], $login['userId']]);
        $this->assertStringNotContainsString('hunter2', json_encode($this->argos->sent));
    }

    public function test_forbidden_responses_are_events(): void
    {
        $this->get('/denied')->assertStatus(403);
        $this->assertSame(['forbidden'], array_column($this->argos->events(), 'type'));
    }

    public function test_permission_changes_can_be_reported_by_hand(): void
    {
        Argos::permissionChanged(7, 'role: a -> b');
        app()->terminate();
        $this->assertSame(['permission_changed', '7'], [$this->argos->events()[0]['type'], $this->argos->events()[0]['userId']]);
    }

    public function test_schedules_the_flush_by_itself(): void
    {
        $commands = array_map(fn ($e) => (string) $e->command, app(Schedule::class)->events());
        $this->assertCount(1, array_filter($commands, fn (string $c) => strpos($c, 'argos:flush') !== false));
    }

    public function test_heartbeat_is_off_by_default(): void
    {
        $this->actingAs($this->user())->get('/facturas/5')->assertOk();
        $this->assertSame([], $this->argos->events());
    }

    public function test_argos_down_never_breaks_the_app(): void
    {
        $this->argos->down = true;
        $this->get('/facturas/5')->assertOk();
        $this->get('/denied')->assertStatus(403);
        $this->get('/boom/1')->assertStatus(500);
    }

    public function test_a_broken_cache_never_breaks_the_app(): void
    {
        config(['argos.cache_store' => 'does-not-exist']);
        $this->app->forgetInstance(\Argos\Core\Store::class);
        $this->get('/facturas/5')->assertOk();
    }

    public function test_test_command_reports_the_result(): void
    {
        $this->artisan('argos:test')->assertExitCode(0);
        $this->assertSame('warning', $this->argos->bodies('errors')[0]['level']);
    }
}
