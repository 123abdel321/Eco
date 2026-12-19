<?php

namespace Tests;

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;

trait CreatesApplication
{
    /**
     * Creates the application.
     */
    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';

        $app->make(Kernel::class)->bootstrap();

        // Las pruebas borran las tablas: si la configuración apunta a otra base (p. ej. producción), no se ejecutan
        foreach (['clientes', 'eco'] as $conexion) {
            $bd = $app['config']["database.connections.{$conexion}"];
            if (!empty($bd['url']) || $bd['host'] !== '127.0.0.1' || $bd['database'] !== 'eco_pruebas') {
                throw new \RuntimeException("Pruebas detenidas: la conexión {$conexion} no apunta a la base local eco_pruebas.");
            }
        }

        // En producción se corren con --path; en las pruebas, junto con las demás
        $app['migrator']->path(database_path('migrations/sistema'));

        return $app;
    }
}
