<?php

namespace Argos\Tests\Laravel;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;

class ClientIpTest extends TestCase
{
    protected function defineRoutes($router)
    {
        $router->get('/denied', fn () => response('no', 403));
    }

    protected function tearDown(): void
    {
        putenv('K_SERVICE');
        Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        parent::tearDown();
    }

    /** @return list<string> the addresses reported for one denied request and one probe */
    private function reported(?string $forwarded, string $remote = '169.254.1.1'): array
    {
        $server = ['REMOTE_ADDR' => $remote] + ($forwarded === null ? [] : ['HTTP_X_FORWARDED_FOR' => $forwarded]);
        $this->argos->sent = [];
        $this->call('GET', '/denied', [], [], [], $server);
        $this->call('GET', '/.env', [], [], [], $server);

        return array_column($this->argos->events(), 'ip');
    }

    public function test_on_cloud_run_takes_the_entry_google_appended(): void
    {
        putenv('K_SERVICE=app');

        $this->assertSame(['203.0.113.0', '203.0.113.0'], $this->reported('198.51.100.9, 203.0.113.57'));
        $this->assertSame(['2001:db8:1::', '2001:db8:1::'], $this->reported('2001:db8:1:2::5'));
    }

    public function test_an_app_that_already_trusts_the_proxy_reports_the_same(): void
    {
        putenv('K_SERVICE=app');
        Request::setTrustedProxies(['169.254.1.1'], Request::HEADER_X_FORWARDED_FOR);

        $this->assertSame(['203.0.113.0', '203.0.113.0'], $this->reported('198.51.100.9, 203.0.113.57'));
    }

    public function test_without_a_public_address_nothing_is_sent(): void
    {
        putenv('K_SERVICE=app');

        foreach ([null, '', 'unknown', '203.0.113.57, 10.0.0.8', '203.0.113.57, 169.254.8.1'] as $forwarded) {
            $this->assertSame([], $this->reported($forwarded), (string) $forwarded);
        }
    }

    public function test_when_dropped_it_says_so_in_the_debug_log(): void
    {
        putenv('K_SERVICE=app');

        $messages = [];
        Log::listen(function ($event) use (&$messages) { $messages[] = $event->message; });

        $this->reported('203.0.113.57, 10.0.0.8');

        $this->assertContains(
            "argos-laravel dropped a 'forbidden' event: no public ip at hop 1 of X-Forwarded-For.",
            $messages
        );
        $this->assertContains(
            "argos-laravel dropped a 'suspicious_request' event: no public ip at hop 1 of X-Forwarded-For.",
            $messages
        );
    }

    public function test_hops_skip_a_load_balancer_and_zero_turns_it_off(): void
    {
        putenv('K_SERVICE=app');
        config(['argos.client_ip_hops' => 2]);
        $this->assertSame(['203.0.113.0', '203.0.113.0'], $this->reported('198.51.100.9, 203.0.113.57, 34.120.0.1'));
        $this->assertSame([], $this->reported('203.0.113.57'));

        config(['argos.client_ip_hops' => 0]);
        $this->assertSame(['169.254.1.0', '169.254.1.0'], $this->reported('203.0.113.57'));
    }

    public function test_outside_cloud_run_nothing_changes(): void
    {
        $this->assertSame(['192.0.2.0', '192.0.2.0'], $this->reported('203.0.113.57', '192.0.2.10'));
    }
}
