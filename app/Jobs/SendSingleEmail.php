<?php

namespace App\Jobs;

use Illuminate\Bus\Queueable;
use Illuminate\Bus\Batchable;
use Illuminate\Mail\Mailable;
use App\Services\SaldoService;
use App\Helpers\RateLimitingHelper;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Config;
use Illuminate\Queue\SerializesModels;
use Illuminate\Queue\InteractsWithQueue;
use Symfony\Component\Mailer\SentMessage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
//MODELS
use App\Models\CredencialEnvio;
use App\Models\Sistema\EnvioEmail;
use App\Models\Sistema\EnvioEmailDetalle;
use App\Models\Sistema\ConfiguracionEnvio;

class SendSingleEmail implements ShouldQueue
{
    use Batchable, Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    // Sin límite de intentos: los release() por rate limit NO deben matar el job.
    // El límite real lo ponen retryUntil() (tiempo) y maxExceptions (errores reales).
    public $tries = 0;
    public $timeout = 300;
    public $maxExceptions = 3;
    public $backoff = [30, 60, 120];

    // Los parámetros obligatorios van primero (los opcionales después, requerido por PHP 8+)
    public function __construct(
        public string $aplicacion,
        public string $email,
        public string $asunto,
        public string $from_name,
        public string $html,
        public int $envioEmailId,
        public ?int $userId = null,
        public array $archivos = [],
        public array $metadata = []
    ) {}

    public function retryUntil()
    {
        return now()->addHours(6);
    }

    // Se eliminó el middleware RateLimited('email'): ya existe RateLimitingHelper
    // (con límites desde BD). Dos capas hacían rebotar el job innecesariamente.

    public function handle()
    {
        // 0. Registro del envío
        $envioEmail = EnvioEmail::find($this->envioEmailId);
        if (!$envioEmail) {
            Log::error('EnvioEmail no encontrado', ['id' => $this->envioEmailId]);
            return;
        }

        // Se reemplazó por un reenvío mientras esperaba: el reenvío es el que sale
        if ($envioEmail->reenviado_a) {
            return;
        }

        // Idempotencia: si ya salió, no reenviar
        if (in_array($envioEmail->status, [
            EnvioEmail::STATUS_ENVIADO,
            EnvioEmail::STATUS_ENTREGADO,
            EnvioEmail::STATUS_LEIDO,
            EnvioEmail::STATUS_DIFERIDO,
        ])) {
            return;
        }

        // 1. Configuración de límites
        $config = ConfiguracionEnvio::porTipo(ConfiguracionEnvio::TIPO_EMAIL)
            ->activo()
            ->first();

        if (!$config) {
            Log::warning('Configuración de email no encontrada o inactiva. Reintentando en 5 min.', [
                'envio_id' => $this->envioEmailId
            ]);
            $this->release(300);
            return;
        }

        $driverTemporal = null;

        try {
            // 2. Rate limiting global
            if (!RateLimitingHelper::puedeEnviar(
                'email',
                $config->limite_por_minuto,
                $config->limite_por_hora,
                $config->limite_por_dia
            )) {
                $this->release(60);
                return;
            }

            // 3. Registrar el envío en el contador
            RateLimitingHelper::registrarEnvio('email');

            // 4. Driver (del usuario o del sistema)
            $driver = $this->configurarDriverDeEnvio();
            if (str_starts_with($driver, 'user_')) {
                $driverTemporal = $driver;
                // El worker es persistente: descartar cualquier mailer cacheado con credenciales viejas
                Mail::purge($driver);
            }

            $mailerConfig = Config::get("mail.mailers.{$driver}") ?? [];
            $fromAddress = $mailerConfig['from']['address'] ?? Config::get('mail.from.address');
            $fromName = $this->from_name ?: ($mailerConfig['from']['name'] ?? Config::get('mail.from.name'));

            // 5. Mailable
            $mailable = new class($this->asunto, $this->html, $this->archivos) extends Mailable {
                private string $emailAsunto;
                private string $emailHtml;
                private array $emailArchivos;

                public function __construct(string $asunto, string $html, array $archivos)
                {
                    $this->emailAsunto = $asunto;
                    $this->emailHtml = $html;
                    $this->emailArchivos = $archivos;
                }

                public function build()
                {
                    $this->subject($this->emailAsunto)->html($this->emailHtml);

                    foreach ($this->emailArchivos as $archivo) {
                        $this->attachData(
                            base64_decode($archivo['contenido']),
                            $archivo['nombre'],
                            ['mime' => $archivo['mime'] ?? 'application/octet-stream']
                        );
                    }

                    return $this;
                }
            };

            if ($fromAddress) {
                $mailable->from($fromAddress, $fromName);
            }

            // SES por SMTP: nombrar el conjunto de configuración para que publique los eventos (entregado, abierto, clic...)
            $conjuntoSes = Config::get('services.ses.configuration_set');
            if ($conjuntoSes && str_contains((string) ($mailerConfig['host'] ?? ''), 'amazonaws.com')) {
                $mailable->withSymfonyMessage(function ($mensaje) use ($conjuntoSes) {
                    $mensaje->getHeaders()->addTextHeader('X-SES-CONFIGURATION-SET', $conjuntoSes);
                });
            }

            // 6. Enviar
            $response = Mail::mailer($driver)->to($this->email)->send($mailable);

            // 7. Message ID real (sin inventar IDs falsos)
            $messageId = null;
            if ($response instanceof \Illuminate\Mail\SentMessage) {
                $messageId = $response->getSymfonySentMessage()?->getMessageId();
            } elseif ($response instanceof SentMessage) {
                $messageId = $response->getMessageId();
            } else {
                Log::warning('Respuesta de Mailer sin message_id', ['response_type' => gettype($response)]);
            }

        } catch (\Throwable $exception) {
            // Solo log y relanzar: el estado "fallido" se marca en failed() cuando ya no hay más reintentos
            Log::error('SendSingleEmail excepción (se reintentará si quedan intentos)', [
                'aplicacion' => $this->aplicacion,
                'email' => $this->email,
                'envio_id' => $this->envioEmailId,
                'error' => $exception->getMessage(),
            ]);
            throw $exception;
        } finally {
            // No dejar credenciales de clientes en la memoria del worker
            if ($driverTemporal) {
                Config::set("mail.mailers.{$driverTemporal}", null);
                Mail::purge($driverTemporal);
            }
        }

        // 8. El correo YA salió. Si falla guardar el estado, NO relanzar (provocaría un reenvío duplicado)
        try {
            $envioEmail->update([
                'status' => EnvioEmail::STATUS_ENVIADO,
                'message_id' => $messageId,
            ]);
        } catch (\Throwable $e) {
            Log::critical('Email enviado pero no se pudo actualizar el registro', [
                'envio_id' => $this->envioEmailId,
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Configura un mailer dinámico con las credenciales del usuario.
     * Devuelve el nombre del mailer, o el default del sistema si no hay credenciales.
     */
    private function configurarDriverDeEnvio(): string
    {
        // Lo que no sale con credenciales propias (copias de la maestra, empresas sin credencial y envíos
        // sin usuario) sale con la maestra vigente. Ver CredencialEnvio::paraEnviar
        $credencial = CredencialEnvio::paraEnviar($this->userId, CredencialEnvio::TIPO_EMAIL);

        if (!$credencial) {
            return Config::get('mail.default', 'smtp');
        }

        $creds = $credencial->credenciales_desencriptadas;

        $driver = !empty($creds['driver']) ? $creds['driver'] : 'smtp';

        // Laravel 9+ (Symfony Mailer) usa la clave 'transport'
        $creds['transport'] = $creds['transport'] ?? $driver;

        $creds['from'] = [
            'address' => $creds['address'] ?? null,
            'name' => $creds['name'] ?? null,
        ];

        unset($creds['driver']);

        $driverName = 'user_' . ($this->userId ?: 'sistema') . "_{$driver}";
        Config::set("mail.mailers.{$driverName}", $creds);

        return $driverName;
    }

    private function registrarError(\Throwable $exception): void
    {
        $envioEmail = EnvioEmail::find($this->envioEmailId);

        if (!$envioEmail) {
            return;
        }

        try {
            EnvioEmailDetalle::create([
                'id_email' => $envioEmail->id,
                'email' => $envioEmail->email,
                'event' => 'JOB_FAILURE',
                'error_message' => $exception->getMessage(),
                'response' => json_encode([
                    'file' => $exception->getFile(),
                    'line' => $exception->getLine(),
                ]),
                'timestamp' => now()->timestamp,
            ]);
        } catch (\Throwable $e) {
            Log::error('No se pudo registrar el detalle del fallo del email', ['error' => $e->getMessage()]);
        }

        // No pisar un envío que ya salió
        if (!in_array($envioEmail->status, [
            EnvioEmail::STATUS_ENVIADO,
            EnvioEmail::STATUS_ENTREGADO,
            EnvioEmail::STATUS_LEIDO,
            EnvioEmail::STATUS_DIFERIDO,
        ])) {
            $envioEmail->update(['status' => EnvioEmail::STATUS_FALLIDO]);
            app(SaldoService::class)->devolver(ConfiguracionEnvio::TIPO_EMAIL, $envioEmail->id);
        }
    }

    public function failed(\Throwable $exception)
    {
        Log::error('SendSingleEmail falló definitivamente', [
            'aplicacion' => $this->aplicacion,
            'email' => $this->email,
            'envio_id' => $this->envioEmailId,
            'error_final' => $exception->getMessage(),
        ]);

        $this->registrarError($exception);
    }
}