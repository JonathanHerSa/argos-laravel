<?php

namespace Argos\Laravel\Console;

use Argos\Core\Client;
use Argos\Laravel\Argos;
use Illuminate\Console\Command;

final class FlushCommand extends Command
{
    protected $signature = 'argos:flush {--current : Also send the current hour (it is kept and sent again later)}';

    protected $description = 'Envía a Argos lo acumulado';

    public function handle(Argos $argos, Client $client): int
    {
        if (! $argos->enabled()) {
            $this->warn('Argos está apagado.');

            return 0;
        }
        if ($client->circuitOpen()) {
            $this->warn('El circuito hacia Argos está abierto por fallos recientes.');

            return 0;
        }
        $this->info('Elementos enviados a Argos: '.$argos->flush((bool) $this->option('current')));

        return 0;
    }
}
