<?php

namespace Argos\Tests\Laravel;

use Illuminate\Auth\GenericUser;

class ErrorContextTest extends TestCase
{
    protected array $settings = ['argos.collectors.errors.ignore' => [\DomainException::class]];

    protected function defineRoutes($router)
    {
        $router->get('/api/cobranza/{id}', function () {
            throw new \RuntimeException('sin saldo');
        });
        $router->get('/pagos', function () {
            throw new \RuntimeException('caja cerrada');
        })->name('api.tesoreria.index');
        $router->get('/regla', function () {
            throw new \DomainException('regla de negocio');
        });
    }

    private function named(string $name): GenericUser
    {
        return new GenericUser(['id' => 7, 'name' => $name, 'password' => 'x', 'remember_token' => '']);
    }

    public function test_says_who_and_in_which_part_of_the_system(): void
    {
        $this->actingAs($this->named('Ana Pérez'))->get('/api/cobranza/3')->assertStatus(500);
        app()->terminate();

        $error = $this->argos->bodies('errors')[0];
        $this->assertSame('Ana Pérez', $error['userName']);
        $this->assertSame('cobranza', $error['context']['module']);
        $this->assertSame(['laravel', PHP_VERSION], [$error['context']['framework'], $error['context']['php_version']]);
    }

    public function test_an_email_is_never_used_as_a_name(): void
    {
        $this->actingAs($this->named('ana@example.com'))->get('/pagos')->assertStatus(500);
        app()->terminate();

        $error = $this->argos->bodies('errors')[0];
        $this->assertArrayNotHasKey('userName', $error);
        $this->assertSame(['tesoreria', 'api.tesoreria.index'], [$error['context']['module'], $error['context']['route_name']]);
    }

    public function test_business_exceptions_can_be_left_out(): void
    {
        $this->get('/regla')->assertStatus(500);
        app()->terminate();

        $this->assertSame([], $this->argos->bodies('errors'));
    }
}
