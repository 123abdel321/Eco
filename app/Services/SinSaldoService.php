<?php

namespace App\Services;

use App\Models\Sistema\ConfiguracionEnvio;
use App\Models\Sistema\EnvioEmail;
use App\Models\Sistema\EnvioEmailDetalle;
use App\Models\Sistema\EnvioWhatsapp;
use App\Models\Sistema\EnvioWhatsappDetalle;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;

/**
 * Un envío rechazado por falta de saldo no se pierde: queda en la lista como fallido,
 * sin gastar saldo y con su contenido guardado (30 días), para reenviarlo apenas se compre un paquete.
 */
class SinSaldoService
{
    public const EVENTO = 'sin_saldo';

    public function __construct(private ContenidoEnvioService $contenidos)
    {
    }

    /**
     * $datos: columnas del envío (user_id, email o phone, contexto, filter_metadata…). Devuelve el envío o null si no se pudo guardar.
     * A WhatsApp no se le pone payload: el despachador solo toma los que lo tienen.
     */
    public function retener(string $tipo, array $datos, array $contenido, string $mensaje): ?Model
    {
        try {
            $esEmail = $tipo === ConfiguracionEnvio::TIPO_EMAIL;
            $modelo = $esEmail ? EnvioEmail::class : EnvioWhatsapp::class;

            $envio = $modelo::create($datos + ['status' => 'fallido', 'cupo_origen' => null]);
            $this->contenidos->guardar($tipo, $envio, $contenido);

            $detalle = [
                'event' => self::EVENTO,
                'response' => json_encode(['codigo' => self::EVENTO]),
                'error_code' => '402',
                'error_message' => $mensaje,
                'timestamp' => now(),
            ];
            $esEmail
                ? EnvioEmailDetalle::create($detalle + ['id_email' => $envio->id, 'email' => $envio->email])
                : EnvioWhatsappDetalle::create($detalle + ['id_whatsapp' => $envio->id, 'phone' => $envio->phone]);

            return $envio;
        } catch (\Throwable $e) {
            // Si no se puede guardar, igual se responde "sin saldo": quien envía lo sabrá
            rescue(fn () => Log::error('No se pudo guardar el envío sin saldo', ['tipo' => $tipo, 'error' => $e->getMessage()]), report: false);

            return null;
        }
    }
}
