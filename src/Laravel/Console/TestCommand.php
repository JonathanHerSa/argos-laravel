<?php

namespace Argos\Laravel\Console;

use Argos\Core\Client;
use Argos\Core\Version;
use Argos\Laravel\Argos;
use Illuminate\Console\Command;

final class TestCommand extends Command
{
    protected $signature = 'argos:test';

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

        return 0;
    }

    private function reason(Argos $argos): string
    {
        $legacy = array_filter((array) $argos->config('legacy_classes'), 'class_exists');
        if ($legacy !== []) {
            return 'sigue presente el emisor copiado a mano ('.implode(', ', $legacy).').';
        }

        return 'faltan ARGOS_URL o ARGOS_INGEST_TOKEN, o ARGOS_ENABLED=false.';
    }
}
