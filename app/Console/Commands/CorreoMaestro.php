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
        {--probar= : Enviar un correo de prueba a esta dirección; si no sale, se vuelve al proveedor anterior}
        {--con= : Con --probar: solo prueba esa credencial maestra (p. ej. --con=ses), sin activarla}
        {--puerto= : Puerto SMTP de SES (por defecto prueba 587 y luego 2587)}';

    protected $description = 'Configura Amazon SES (o vuelve a otro proveedor) como correo maestro de Eco';

    public function handle(): int
    {
        $actual = CredencialEnvio::obtenerCredencial(CredencialEnvio::MAESTRA, CredencialEnvio::TIPO_EMAIL);
        $this->line('Proveedor actual de la cuenta maestra: ' . ($actual?->proveedor ?? 'ninguno (se usa el .env)'));

        $correo = $this->option('probar');

        // Solo probar: no cambia el proveedor de nadie
        if ($this->option('con')) {
            if (!$correo) {
                $this->error('Use --con junto con --probar=correo.');
                return self::FAILURE;
            }
            $credencial = $this->maestraDe($this->option('con'));
            if (!$credencial) {
                $this->error("La cuenta maestra no tiene credenciales de correo de {$this->option('con')}.");
                return self::FAILURE;
            }

            return $this->probar($correo, $credencial);
        }

        $resultado = $this->option('usar') ? $this->usar($this->option('usar')) : $this->configurarSes($actual?->proveedor);
        if ($resultado !== self::SUCCESS || !$correo) {
            return $resultado;
        }

        $nueva = CredencialEnvio::obtenerCredencial(CredencialEnvio::MAESTRA, CredencialEnvio::TIPO_EMAIL);
        if ($this->probar($correo, $nueva) === self::SUCCESS) {
            return self::SUCCESS;
        }

        // Si la prueba no sale, tampoco saldrían los correos de las empresas: se deja como estaba
        if ($actual && $actual->id !== $nueva->id) {
            $actual->marcarComoPredeterminada();
            $this->warn("Se volvió a {$actual->proveedor}: las empresas siguen enviando como antes.");
        }

        return self::FAILURE;
    }

    private function maestraDe(string $proveedor): ?CredencialEnvio
    {
        return CredencialEnvio::porUsuario(CredencialEnvio::MAESTRA)
            ->porTipo(CredencialEnvio::TIPO_EMAIL)
            ->where('proveedor', $proveedor)
            ->first();
    }

    private function configurarSes(?string $anterior): int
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

        if (!preg_match('/^AKIA[A-Z0-9]{16}$/', $usuario)) {
            $this->warn('Ese usuario no parece el "Nombre de usuario de SMTP" de SES (empieza por AKIA y tiene 20 caracteres).');
            $this->warn('No use el nombre de usuario de IAM (ses-smtp-user...) ni credenciales de Mail Manager (inp-...).');
        }

        if (str_ends_with(strtolower($remitente), '@tudominio.com')) {
            $this->error('El remitente es el ejemplo (tudominio.com). Use uno de su dominio verificado, p. ej. facturas@portafolioerp.com.');
            return self::FAILURE;
        }

        $host = "email-smtp.{$region}.amazonaws.com";
        $puerto = null;

        // DigitalOcean y otros bloquean 587: SES también atiende STARTTLS en 2587
        $puertos = $this->option('puerto') ? [(int) $this->option('puerto')] : [587, 2587];
        foreach ($puertos as $intento) {
            $this->line("Probando la conexión con {$host}:{$intento}...");
            try {
                $transporte = new EsmtpTransport($host, $intento);
                $transporte->getStream()->setTimeout(15);
                $transporte->setUsername($usuario);
                $transporte->setPassword($clave);
                $transporte->start();
                $transporte->stop();
                $puerto = $intento;
                break;
            } catch (\Throwable $e) {
                $sinConexion = str_contains($e->getMessage(), 'Connection could not be established');
                $this->warn(($sinConexion ? 'El servidor no logra conectarse a ese puerto' : 'SES rechazó el acceso') . ': ' . $e->getMessage());
                if (!$sinConexion) {
                    break; // Conectó pero no autenticó: otro puerto no lo arregla
                }
            }
        }

        if (!$puerto) {
            $this->error('No se cambió nada.');
            $this->line('Si el servidor no conecta: el proveedor bloquea el puerto (pruebe --puerto=2465 o pida a su hosting abrirlo).');
            $this->line('Si SES rechaza el acceso: revise la región y que sean las credenciales SMTP de SES, no la clave secreta de IAM.');
            return self::FAILURE;
        }

        CredencialService::guardarCredenciales(CredencialEnvio::MAESTRA, CredencialEnvio::TIPO_EMAIL, CredencialEnvio::PROVEEDOR_SES, [
            'driver' => 'smtp',
            'host' => $host,
            'port' => $puerto,
            'encryption' => 'tls',
            'username' => $usuario,
            'password' => $clave,
            'address' => $remitente,
            'name' => $nombre,
        ])->verificarCredenciales();

        $this->info('Listo: SES es el correo maestro. Las empresas sin credenciales propias ya envían por SES.');
        if ($anterior && $anterior !== CredencialEnvio::PROVEEDOR_SES) {
            $this->line("Para volver atrás: php artisan eco:correo-maestro --usar={$anterior}");
        }

        return self::SUCCESS;
    }

    private function usar(string $proveedor): int
    {
        $credencial = $this->maestraDe($proveedor);

        if (!$credencial) {
            $this->error("La cuenta maestra no tiene credenciales de correo de {$proveedor}.");
            return self::FAILURE;
        }

        $credencial->update(['activo' => true]);
        $credencial->marcarComoPredeterminada();
        $this->info("Listo: {$proveedor} volvió a ser el correo maestro.");

        return self::SUCCESS;
    }

    private function probar(string $correo, CredencialEnvio $credencial): int
    {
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
