<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Bus\Batchable;
use Illuminate\Support\Facades\Log;
use App\Services\SaldoService;
use App\Helpers\RateLimitingHelper;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use App\Helpers\WhatsApp\SendTwilioWhatsApp;
//MODELS
use App\Models\CredencialEnvio;
use App\Models\Sistema\EnvioWhatsapp;
use App\Models\Sistema\ConfiguracionEnvio;
use App\Models\Sistema\EnvioWhatsappDetalle;

class SendSingleWhatsapp implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Sin límite de intentos: los release() por rate limit NO deben matar el job.
    // El límite real lo ponen retryUntil() (tiempo) y maxExceptions (errores reales).
    public $tries = 0;
    public $timeout = 300;
    public $maxExceptions = 3;
    public $backoff = [30, 60, 120];

    public function __construct(
        public string $to,
        public string $contentSid,
        public array $parameters,
        public ?string $mediaUrl,
        public int $envioWhatsappId,
        public ?int $userId = null
    ) {}

    public function retryUntil()
    {
        return now()->addHours(6);
    }

    // Se eliminó el middleware RateLimited('whatsapp'): ya existe RateLimitingHelper
    // (con límites desde BD). Dos capas hacían rebotar el job innecesariamente.

    public function handle()
    {
        // 0. Registro del envío
        $envioWhatsapp = EnvioWhatsapp::find($this->envioWhatsappId);
        if (!$envioWhatsapp) {
            Log::error('EnvioWhatsapp no encontrado', ['id' => $this->envioWhatsappId]);
            return;
        }

        // Se reemplazó por un reenvío mientras esperaba: el reenvío es el que sale
        if ($envioWhatsapp->reenviado_a) {
            return;
        }

        // Idempotencia: si ya se envió, no reenviar (protege contra reintentos duplicados)
        if (in_array($envioWhatsapp->status, ['enviado', 'entregado', 'abierto'])) {
            return;
        }

        // 1. Configuración de límites
        $config = ConfiguracionEnvio::porTipo(ConfiguracionEnvio::TIPO_WHATSAPP)
            ->activo()
            ->first();

        if (!$config) {
            Log::warning('Configuración de WhatsApp no encontrada o inactiva. Reintentando en 5 min.', [
                'envio_id' => $this->envioWhatsappId
            ]);
            $this->release(300);
            return;
        }

        try {
            // 2. Rate limiting global
            if (!RateLimitingHelper::puedeEnviar(
                'whatsapp',
                $config->limite_por_minuto,
                $config->limite_por_hora,
                $config->limite_por_dia
            )) {
                $this->release(60);
                return;
            }

            // 3. Registrar el envío en el contador
            RateLimitingHelper::registrarEnvio('whatsapp');

            // 4. Enviar
            $whatsapp = new SendTwilioWhatsApp(
                $this->contentSid,
                $this->to,
                $this->parameters,
                $this->mediaUrl,
                $this->obtenerCredenciales()
            );

            $result = $whatsapp->send();

            $httpStatus = (int) ($result->status ?? 0);
            $sid = $result->response->sid ?? null;

            // 5a. Éxito (Twilio devuelve 201 al crear; se acepta 200 y 201)
            if (in_array($httpStatus, [200, 201]) && $sid) {
                // Guardar message_id YA, para que el webhook pueda encontrarlo
                $envioWhatsapp->message_id = $sid;
                $envioWhatsapp->plantilla_id = $this->contentSid;
                $envioWhatsapp->status = 'enviado';
                $envioWhatsapp->save();

                EnvioWhatsappDetalle::create([
                    'id_whatsapp' => $envioWhatsapp->id,
                    'phone' => $envioWhatsapp->phone,
                    'event' => 'enviado',
                    'message_id' => $sid,
                    'response' => json_encode($result->response),
                    'timestamp' => now()->timestamp,
                ]);
                return;
            }

            // 5b. Error temporal (sin respuesta, 429 o 5xx): lanzar excepción para reintentar con backoff
            if ($httpStatus === 0 || $httpStatus === 429 || $httpStatus >= 500) {
                throw new \RuntimeException("Error temporal del proveedor (HTTP {$httpStatus})");
            }

            // 5c. Error definitivo (4xx: número inválido, plantilla mala, etc.): no reintentar
            $envioWhatsapp->status = 'fallido';
            $envioWhatsapp->plantilla_id = $this->contentSid;
            $envioWhatsapp->message_id = $sid;
            $envioWhatsapp->save();
            app(SaldoService::class)->devolver(ConfiguracionEnvio::TIPO_WHATSAPP, $envioWhatsapp->id);

            EnvioWhatsappDetalle::create([
                'id_whatsapp' => $envioWhatsapp->id,
                'phone' => $envioWhatsapp->phone,
                'event' => 'fallido',
                'message_id' => $sid,
                'response' => json_encode($result),
                'timestamp' => now()->timestamp,
            ]);

        } catch (\Throwable $exception) {
            // Solo log y relanzar: el estado "fallido" se marca en failed() cuando ya no hay más reintentos
            Log::error('SendSingleWhatsapp excepción (se reintentará si quedan intentos)', [
                'whatsapp' => $this->to,
                'envio_id' => $this->envioWhatsappId,
                'error' => $exception->getMessage(),
            ]);
            throw $exception;
        }
    }

    /**
     * Credenciales del usuario o null para usar las del sistema
     */
    private function obtenerCredenciales(): ?array
    {
        if (!$this->userId) {
            return null;
        }

        $credencial = CredencialEnvio::porUsuario($this->userId)
            ->porTipo(CredencialEnvio::TIPO_WHATSAPP)
            ->activas()
            ->predeterminadas()
            ->first();

        if (!$credencial) {
            return null;
        }

        $creds = $credencial->credenciales_desencriptadas;

        return [
            'account_sid' => $creds['account_sid'] ?? null,
            'auth_token' => $creds['auth_token'] ?? null,
            'from' => $creds['from'] ?? null,
        ];
    }

    private function registrarError(\Throwable $exception): void
    {
        $envioWhatsapp = EnvioWhatsapp::find($this->envioWhatsappId);

        if (!$envioWhatsapp) {
            return;
        }

        EnvioWhatsappDetalle::create([
            'id_whatsapp' => $envioWhatsapp->id,
            'phone' => $envioWhatsapp->phone,
            'event' => 'JOB_FAILURE',
            'error_code' => $exception->getCode(),
            'error_message' => $exception->getMessage(),
            'response' => json_encode([
                'file' => $exception->getFile(),
                'line' => $exception->getLine(),
                'trace' => $exception->getTraceAsString(),
            ]),
            'timestamp' => now()->timestamp,
        ]);

        // No pisar un envío que ya salió
        if (!in_array($envioWhatsapp->status, ['enviado', 'entregado', 'abierto'])) {
            $envioWhatsapp->status = EnvioWhatsapp::STATUS_FALLIDO;
            $envioWhatsapp->save();
            app(SaldoService::class)->devolver(ConfiguracionEnvio::TIPO_WHATSAPP, $envioWhatsapp->id);
        }
    }

    public function failed(\Throwable $exception)
    {
        Log::error('SendSingleWhatsapp falló definitivamente', [
            'whatsapp' => $this->to,
            'envio_id' => $this->envioWhatsappId,
            'error' => $exception->getMessage(),
        ]);

        $this->registrarError($exception);
    }
}