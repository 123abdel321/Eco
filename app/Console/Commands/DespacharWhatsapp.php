<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Jobs\SendSingleWhatsapp;
use App\Services\SaldoService;
use App\Models\Sistema\EnvioWhatsapp;
use App\Models\Sistema\EnvioWhatsappDetalle;
use App\Models\Sistema\ConfiguracionEnvio;

/**
 * Único punto que controla el ritmo de envío de WhatsApp.
 *
 * - La BD (envios_whatsapp en estado en_cola) es la sala de espera.
 * - Cada ciclo (5 s) calcula cuánto cupo hay según los límites de ConfiguracionEnvio.
 * - Reparte el cupo en rondas: 1 mensaje por empresa (user_id), luego otra ronda, etc.
 *   Así una empresa con 500 mensajes no hace esperar a la que mandó 300 después.
 * - Los jobs se encolan solo cuando pueden enviarse: nunca rebotan ni gastan intentos.
 */
class DespacharWhatsapp extends Command
{
    protected $signature = 'whatsapp:despachar';
    protected $description = 'Despacha envíos pendientes de WhatsApp respetando límites y repartiendo entre empresas';

    private const TICK = 5;       // segundos entre ciclos
    private const DURACION = 55;  // cada ejecución vive ~55 s (el scheduler la lanza cada minuto)

    public function handle(): int
    {
        // Solo un despachador a la vez
        $lock = Cache::lock('whatsapp:despachador', self::DURACION + 10);
        if (!$lock->get()) {
            return self::SUCCESS;
        }

        try {
            $fin = microtime(true) + self::DURACION;

            while (true) {
                $inicio = microtime(true);

                try {
                    $this->ciclo();
                } catch (\Throwable $e) {
                    Log::error('whatsapp:despachar error en ciclo', ['error' => $e->getMessage()]);
                }

                $espera = max(self::TICK - (microtime(true) - $inicio), 0);
                if (microtime(true) + $espera >= $fin) {
                    break;
                }
                usleep((int) ($espera * 1000000));
            }
        } finally {
            $lock->release();
        }

        return self::SUCCESS;
    }

    private function ciclo(): void
    {
        $config = ConfiguracionEnvio::porTipo(ConfiguracionEnvio::TIPO_WHATSAPP)
            ->activo()
            ->first();

        if (!$config) {
            return; // configuración inactiva: los envíos quedan esperando en BD
        }

        $limMin = $config->limite_por_minuto ?: null;
        $limHora = $config->limite_por_hora ?: null;
        $limDia = $config->limite_por_dia ?: null;

        $ahora = now();
        $cupos = [];

        // Ritmo suave: porción del límite por minuto que corresponde a un ciclo
        $cupos[] = $limMin ? max(1, (int) ceil($limMin * self::TICK / 60)) : 50;

        // Ventanas móviles contadas en BD (fuente de verdad, sin carreras entre workers)
        if ($limMin) {
            $cupos[] = $limMin - $this->contarDespachados($ahora->copy()->subMinute());
        }
        if ($limHora) {
            $cupos[] = $limHora - $this->contarDespachados($ahora->copy()->subHour());
        }
        if ($limDia) {
            $cupos[] = $limDia - $this->contarDespachados($ahora->copy()->subDay());
        }

        $cupo = min($cupos);
        if ($cupo <= 0) {
            return;
        }

        // Rondas: en cada una, el mensaje pendiente más antiguo de cada empresa
        $despachados = 0;
        for ($ronda = 0; $ronda < 1000 && $despachados < $cupo; $ronda++) {
            $ids = DB::connection('eco')->table('envios_whatsapp')
                ->selectRaw('MIN(id) as id')
                ->where('status', EnvioWhatsapp::STATUS_EN_COLA)
                ->whereNull('despachado_at')
                ->whereNotNull('payload')
                ->groupBy('user_id')
                ->orderByRaw('MIN(id)')
                ->limit($cupo - $despachados)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            foreach ($ids as $id) {
                if ($this->despachar((int) $id)) {
                    $despachados++;
                }
            }
        }
    }

    private function contarDespachados($desde): int
    {
        return DB::connection('eco')->table('envios_whatsapp')->where('despachado_at', '>=', $desde)->count();
    }

    private function despachar(int $id): bool
    {
        $fila = DB::connection('eco')->table('envios_whatsapp')->where('id', $id)->first();
        if (!$fila) {
            return false;
        }

        // Reclamar la fila (evita doble despacho)
        $reclamado = DB::connection('eco')->table('envios_whatsapp')
            ->where('id', $id)
            ->whereNull('despachado_at')
            ->update(['despachado_at' => now()]);

        if (!$reclamado) {
            return false;
        }

        $payload = json_decode($fila->payload ?? '', true);

        if (!is_array($payload) || empty($payload['content_sid']) || !isset($payload['parameters'])) {
            $this->marcarFallido($fila, 'Payload inválido o incompleto');
            return false;
        }

        try {
            SendSingleWhatsapp::dispatch(
                $fila->phone,
                $payload['content_sid'],
                $payload['parameters'],
                $payload['media_url'] ?? null,
                $fila->id,
                $fila->user_id
            )->onQueue('whatsapp');
        } catch (\Throwable $e) {
            // Redis caído u otro fallo al encolar: devolver la fila y cortar el ciclo
            DB::connection('eco')->table('envios_whatsapp')->where('id', $id)->update(['despachado_at' => null]);
            throw $e;
        }

        // Ya está en la cola: no dejar datos personales duplicados en la tabla
        DB::connection('eco')->table('envios_whatsapp')->where('id', $id)->update(['payload' => null]);

        return true;
    }

    private function marcarFallido(object $fila, string $motivo): void
    {
        DB::connection('eco')->table('envios_whatsapp')->where('id', $fila->id)->update([
            'status' => EnvioWhatsapp::STATUS_FALLIDO,
        ]);
        app(SaldoService::class)->devolver(ConfiguracionEnvio::TIPO_WHATSAPP, $fila->id);

        try {
            EnvioWhatsappDetalle::create([
                'id_whatsapp' => $fila->id,
                'phone' => $fila->phone,
                'event' => 'Error despachador',
                'response' => json_encode(['motivo' => $motivo]),
                'error_message' => $motivo,
                'timestamp' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('No se pudo registrar el detalle del fallo del despachador', ['error' => $e->getMessage()]);
        }
    }
}