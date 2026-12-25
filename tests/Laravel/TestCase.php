<?php

namespace Argos\Tests\Laravel;

use Argos\Core\Transport;
use Argos\Laravel\ArgosServiceProvider;
use Argos\Tests\FakeTransport;
use Illuminate\Auth\GenericUser;
use Orchestra\Testbench\TestCase as Testbench;

abstract class TestCase extends Testbench
{
    protected FakeTransport $argos;

    /** @var array<string, mixed> */
    protected array $settings = [];

    protected function getPackageProviders($app)
    {
        return [ArgosServiceProvider::class];
    }

    protected function getEnvironmentSetUp($app)
    {
        $this->argos = new FakeTransport();
        $app->instance(Transport::class, $this->argos);
        $app['config']->set('app.key', 'base64:'.base64_encode(str_repeat('k', 32)));
        $app['config']->set('cache.default', 'array');
        $app['config']->set('logging.default', 'null');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('database.connections.testing', ['driver' => 'sqlite', 'database' => ':memory:']);
        // Leaf by leaf: depending on the Testbench version this runs before or after the provider merges.
        $defaults = [
            'argos.url' => 'https://argos.test',
            'argos.token' => 'argos_ing_test',
            'argos.collectors.performance.sample_rate' => 1.0,
        ];
        foreach ($this->settings + $defaults as $key => $value) {
            $app['config']->set($key, $value);
        }
    }

    protected function user(int $id = 4821): GenericUser
    {
        return new GenericUser(['id' => $id, 'email' => 'ana@example.com', 'password' => 'x', 'remember_token' => '']);
    }
}
