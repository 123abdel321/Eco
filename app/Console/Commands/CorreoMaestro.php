<?php

namespace App\Console\Commands;

use App\Models\CredencialEnvio;
use App\Services\CredencialService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Transport\Smtp\EsmtpTransport;

/**
 * Cambia el proveedor de correo de la cuenta maestra. Las empresas sin credenciales propias
 * envían con la maestra vigente, así que el cambio les aplica a todas en el siguiente correo.
 */
class CorreoMaestro extends Command
{
    protected $signature = 'eco:correo-maestro
        {--usuario= : Usuario SMTP de SES (Configuración de SMTP > Crear credenciales SMTP)}
        {--region= : Región de SES, p. ej. us-east-1 (por defecto AWS_DEFAULT_REGION)}
        {--remitente= : Correo remitente, de un dominio verificado en SES}
        {--nombre= : Nombre del remitente cuando la empresa no envía uno}
        {--usar= : Volver a una credencial maestra que ya existe, p. ej. --usar=sendgrid}
        {--probar= : Después de guardar, enviar un correo de prueba a esta dirección}';

    protected $description = 'Configura Amazon SES (o vuelve a otro proveedor) como correo maestro de Eco';

    public function handle(): int
    {
        $actual = CredencialEnvio::obtenerCredencial(CredencialEnvio::MAESTRA, CredencialEnvio::TIPO_EMAIL);
        $this->line('Proveedor actual de la cuenta maestra: ' . ($actual?->proveedor ?? 'ninguno (se usa el .env)'));

        $resultado = $this->option('usar') ? $this->usar($this->option('usar')) : $this->configurarSes();
        if ($resultado !== self::SUCCESS) {
            return $resultado;
        }

        return $this->option('probar') ? $this->probar($this->option('probar')) : self::SUCCESS;
    }

    private function configurarSes(): int
    {
        $region = $this->option('region') ?: config('services.ses.region', 'us-east-1');
        $usuario = $this->option('usuario') ?: $this->ask('Usuario SMTP de SES');
        $clave = $this->secret('Contraseña SMTP de SES (no se muestra)');
        $remitente = $this->option('remitente') ?: $this->ask('Correo remitente (de un dominio verificado en SES)');
        $nombre = $this->option('nombre') ?: $this->ask('Nombre del remitente', config('mail.from.name'));

        if (!$usuario || !$clave || !filter_var($remitente, FILTER_VALIDATE_EMAIL)) {
            $this->error('Faltan el usuario, la contraseña o un remitente válido.');
            return self::FAILURE;
        }

        $host = "email-smtp.{$region}.amazonaws.com";

        $this->line("Probando la conexión con {$host}...");
        try {
            $transporte = new EsmtpTransport($host, 587);
            $transporte->setUsername($usuario);
            $transporte->setPassword($clave);
            $transporte->start();
            $transporte->stop();
        } catch (\Throwable $e) {
            $this->error('SES rechazó la conexión: ' . $e->getMessage());
            $this->line('No se cambió nada. Revise la región y que la contraseña sea la SMTP (no la clave secreta de IAM).');
            return self::FAILURE;
        }

        CredencialService::guardarCredenciales(CredencialEnvio::MAESTRA, CredencialEnvio::TIPO_EMAIL, CredencialEnvio::PROVEEDOR_SES, [
            'driver' => 'smtp',
            'host' => $host,
            'port' => 587,
            'encryption' => 'tls',
            'username' => $usuario,
            'password' => $clave,
            'address' => $remitente,
            'name' => $nombre,
        ])->verificarCredenciales();

        $this->info('Listo: SES es el correo maestro. Las empresas sin credenciales propias ya envían por SES.');
        $this->line('Para volver atrás: php artisan eco:correo-maestro --usar=sendgrid');

        return self::SUCCESS;
    }

    private function usar(string $proveedor): int
    {
        $credencial = CredencialEnvio::porUsuario(CredencialEnvio::MAESTRA)
            ->porTipo(CredencialEnvio::TIPO_EMAIL)
            ->where('proveedor', $proveedor)
            ->first();

        if (!$credencial) {
            $this->error("La cuenta maestra no tiene credenciales de correo de {$proveedor}.");
            return self::FAILURE;
        }

        $credencial->update(['activo' => true]);
        $credencial->marcarComoPredeterminada();
        $this->info("Listo: {$proveedor} volvió a ser el correo maestro.");

        return self::SUCCESS;
    }

    private function probar(string $correo): int
    {
        $credencial = CredencialEnvio::obtenerCredencial(CredencialEnvio::MAESTRA, CredencialEnvio::TIPO_EMAIL);
        $datos = $credencial->credenciales_desencriptadas;
        $mailer = 'prueba_maestro';

        Config::set("mail.mailers.{$mailer}", array_merge($datos, ['transport' => 'smtp']));
        Mail::purge($mailer);

        try {
            $enviado = Mail::mailer($mailer)->html(
                '<p>Correo de prueba de Eco enviado con la cuenta maestra (' . e($credencial->proveedor) . ').</p>',
                fn ($m) => $m->to($correo)->from($datos['address'], $datos['name'] ?? null)->subject('Prueba de envío de Eco')
            );
            $this->info("Prueba enviada a {$correo}. ID del proveedor: " . ($enviado?->getMessageId() ?? 'sin ID'));
        } catch (\Throwable $e) {
            $this->error('No salió la prueba: ' . $e->getMessage());
            $this->line('Si SES está en sandbox, la dirección de destino también debe estar verificada.');
            return self::FAILURE;
        } finally {
            Config::set("mail.mailers.{$mailer}", null);
            Mail::purge($mailer);
        }

        return self::SUCCESS;
    }
}
