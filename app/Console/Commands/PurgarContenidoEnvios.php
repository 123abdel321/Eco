<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use App\Services\ContenidoEnvioService;

/** Borra el contenido guardado para reenvío cuando cumple 30 días: Eco no guarda mensajes más de lo necesario. */
class PurgarContenidoEnvios extends Command
{
    protected $signature = 'envios:purgar-contenido';
    protected $description = 'Borra el contenido vencido de los envíos guardado para reenvío';

    public function handle(ContenidoEnvioService $contenidos): int
    {
        $borrados = $contenidos->purgar();
        $this->info("Contenido borrado de {$borrados} envíos.");

        return self::SUCCESS;
    }
}
