<?php

namespace Argos\Tests\Laravel;

use Argos\Laravel\Http\ArgosMiddleware;
use Illuminate\Contracts\Http\Kernel;

class DisabledTest extends TestCase
{
    protected array $settings = ['argos.token' => ''];

    public function test_without_token_nothing_is_hooked(): void
    {
        $this->assertFalse($this->app->make(Kernel::class)->hasMiddleware(ArgosMiddleware::class));
        report(new \RuntimeException('x'));
        app()->terminate();
        $this->assertSame([], $this->argos->sent);
    }
}
