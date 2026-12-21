<?php

namespace App\Console;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Console\Kernel as ConsoleKernel;

class Kernel extends ConsoleKernel
{
    /**
     * Define the application's command schedule.
     */
    protected function schedule(Schedule $schedule): void
    {
        // Vive ~55 s por ejecución; en segundo plano para no bloquear otras tareas.
        // El propio comando usa un lock para que solo haya un despachador a la vez.
        $schedule->command('whatsapp:despachar')->everyMinute()->runInBackground();

        // El contenido para reenvío se guarda 30 días
        $schedule->command('envios:purgar-contenido')->dailyAt('03:30')->withoutOverlapping();
    }

    /**
     * Register the commands for the application.
     */
    protected function commands(): void
    {
        $this->load(__DIR__.'/Commands');

        require base_path('routes/console.php');
    }
}
