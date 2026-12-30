<?php

namespace Argos\Tests\Laravel;

class SuspiciousTest extends TestCase
{
    protected array $settings = ['argos.collectors.security.suspicious_per_minute' => 2];

    protected function defineRoutes($router)
    {
        $router->get('/buscar/{id}', fn () => 'ok');
        $router->get('/invalid', fn () => request()->validate(['name' => 'required']));
    }

    public function test_reports_a_probe_with_only_contract_fields(): void
    {
        $this->actingAs($this->user())->withHeaders(['User-Agent' => 'sqlmap'])
            ->call('GET', '/.env?secreto=abc', [], [], [], ['REMOTE_ADDR' => '203.0.113.57']);

        $events = $this->argos->events();
        $this->assertCount(1, $events);
        $this->assertSame(['type', 'occurredAt', 'ip', 'route', 'statusCode'], array_keys($events[0]));
        $this->assertSame(
            ['suspicious_request', '203.0.113.0', '/.env', 404],
            [$events[0]['type'], $events[0]['ip'], $events[0]['route'], $events[0]['statusCode']]
        );
    }

    public function test_an_injection_on_a_real_route_sends_the_template(): void
    {
        $this->get('/buscar/7?q=%3Cscript%3Ealert(1)')->assertOk();

        $event = $this->argos->events()[0];
        $this->assertSame(['/buscar/:id', 200], [$event['route'], $event['statusCode']]);
        $this->assertStringNotContainsString('alert', json_encode($event));
    }

    public function test_ordinary_misses_are_silent(): void
    {
        $this->get('/no-existe')->assertNotFound();
        $this->getJson('/invalid')->assertStatus(422);
        $this->get('/buscar/1?q=hola')->assertOk();

        $this->assertSame([], $this->argos->events());
    }

    public function test_a_scan_is_capped_per_minute(): void
    {
        for ($i = 0; $i < 6; $i++) {
            $this->get('/wp-login.php');
        }

        // 2 per clock minute, even if the loop crosses into the next one.
        $this->assertGreaterThanOrEqual(2, count($this->argos->events()));
        $this->assertLessThanOrEqual(4, count($this->argos->events()));
    }
}
