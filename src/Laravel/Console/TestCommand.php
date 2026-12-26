<?php

namespace Argos\Laravel\Console;

use Argos\Core\Client;
use Argos\Core\Version;
use Argos\Laravel\Argos;
use Illuminate\Console\Command;

final class TestCommand extends Command
{
    protected $signature = 'argos:test {--report : Lanza además un error por el manejador de la app, como uno real}';

    protected $description = 'Comprueba la conexión con Argos enviando un aviso de prueba';

    public function handle(Argos $argos, Client $client): int
    {
        $this->line('SDK '.Version::current());
        if (! $argos->enabled()) {
            $this->warn('Argos está apagado: '.$this->reason($argos));

            return 1;
        }

        $result = $client->post('errors', [
            'level' => 'warning',
            'message' => 'Argos integration test',
            'platform' => 'laravel',
            'environment' => (string) $argos->config('environment'),
        ]);
        if ($result !== Client::OK) {
            $this->error('Argos no aceptó el aviso ('.$result.', HTTP '.$client->lastStatus().').');

            return 1;
        }
        $this->info('Argos aceptó el aviso.');
        if ($this->option('report')) {
            report(new \RuntimeException('Argos: error de prueba del manejador'));
            $this->info('Error de prueba reportado.');
        }

        return 0;
    }

    private function reason(Argos $argos): string
    {
        return 'faltan ARGOS_URL o ARGOS_INGEST_TOKEN, o ARGOS_ENABLED=false.';
    }
}
