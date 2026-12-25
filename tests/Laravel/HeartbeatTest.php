<?php

namespace Argos\Tests\Laravel;

use Illuminate\Support\Facades\Route;

class HeartbeatTest extends TestCase
{
    protected array $settings = [
        'argos.collectors.heartbeat.enabled' => true,
        'argos.collectors.heartbeat.ignore' => ['widgets/*'],
    ];

    protected function defineRoutes($router)
    {
        $router->get('/panel', fn () => 'ok');
        $router->get('/widgets/summary', fn () => 'ok');
    }

    private function beats(): int
    {
        return count(array_keys(array_column($this->argos->events(), 'type'), 'session_active'));
    }

    public function test_one_beat_per_person_browser_and_network_every_30_minutes(): void
    {
        $this->actingAs($this->user());
        $this->get('/widgets/summary');
        $this->get('/panel', ['X-Inertia-Partial-Data' => 'x']);
        $this->assertSame(0, $this->beats());

        $this->get('/panel');
        $this->get('/panel');
        $this->assertSame(1, $this->beats());

        $this->travel(31)->minutes();
        $this->get('/panel');
        $this->assertSame(2, $this->beats());
    }

    public function test_bearer_tokens_do_not_count_unless_listed(): void
    {
        $this->actingAs($this->user())->get('/panel', ['Authorization' => 'Bearer abc']);
        $this->assertSame(0, $this->beats());
    }
}
