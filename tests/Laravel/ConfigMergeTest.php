<?php

namespace Argos\Tests\Laravel;

use Argos\Laravel\ArgosServiceProvider;

class ConfigMergeTest extends TestCase
{
    public function test_an_old_published_config_still_gets_new_defaults_and_lists_are_replaced(): void
    {
        config(['argos' => ['collectors' => ['performance' => ['ignore' => ['only']]]]]);
        (new ArgosServiceProvider($this->app))->register();

        $this->assertSame(['only'], config('argos.collectors.performance.ignore'));
        $this->assertNotNull(config('argos.collectors.security.class'));
        $this->assertSame(300, config('argos.collectors.performance.max_routes'));
    }
}
