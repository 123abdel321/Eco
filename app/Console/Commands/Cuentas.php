<?php

namespace App\Console\Commands;

use App\Models\CredencialEnvio;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class Cuentas extends Command
{
    protected $signature = 'eco:cuentas {--cerrar= : ID de la cuenta que se quiere cerrar}';
    protected $description = 'Lista las cuentas de Eco y su uso, o cierra una que no reconozcas';

    private const MAESTRA = 1;

    public function handle(): int
    {
        return $this->option('cerrar') !== null ? $this->cerrar() : $this->listar();
    }

    private function listar(): int
    {
        $desde = now()->subDays(30);
        $envios = fn (string $tabla) => DB::connection('eco')->table($tabla)
            ->where('created_at', '>=', $desde)
            ->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) AS total')
            ->pluck('total', 'user_id');
        $correos = $envios('envios_email');
        $whatsapp = $envios('envios_whatsapp');

        $filas = User::withCount('tokens')->withMax('tokens', 'last_used_at')->orderBy('id')->get()
            ->map(fn (User $u) => [
                $u->id,
                Str::limit($u->name, 40),
                $u->email,
                $u->created_at?->format('Y-m-d'),
                $u->tokens_count,
                $u->tokens_max_last_used_at ? Str::substr($u->tokens_max_last_used_at, 0, 16) : 'nunca',
                $correos[$u->id] ?? 0,
                $whatsapp[$u->id] ?? 0,
            ]);

        $this->table(['ID', 'Nombre', 'Correo', 'Creada', 'Tokens', 'Último uso', 'Correos 30 d', 'WhatsApp 30 d'], $filas);
        $this->line('Para cerrar una que no reconozcas: php artisan eco:cuentas --cerrar=ID');

        return self::SUCCESS;
    }

    /** Le quita los tokens y las credenciales, e impide entrar o recuperar la contraseña. El historial de envíos se conserva. */
    private function cerrar(): int
    {
        $id = (int) $this->option('cerrar');
        $user = User::find($id);

        if (!$user) {
            $this->error("No existe la cuenta {$id}.");
            return self::FAILURE;
        }
        if ($id === self::MAESTRA) {
            $this->error('Esa es la cuenta maestra: de ahí salen las credenciales de las demás.');
            return self::FAILURE;
        }
        if (!$this->confirm("¿Cerrar la cuenta {$id}: {$user->name} ({$user->email})? Dejará de enviar de inmediato.")) {
            $this->line('No se cambió nada.');
            return self::SUCCESS;
        }

        $correo = $user->email;
        DB::connection('clientes')->transaction(function () use ($user, $id) {
            $user->tokens()->delete();
            CredencialEnvio::porUsuario($id)->delete();
            $user->forceFill([
                'email' => "cerrada-{$id}@cuenta.invalid",
                'password' => Str::random(40),
                'remember_token' => null,
            ])->save();
        });

        $this->info("Cuenta {$id} cerrada. Su correo era {$correo}.");

        return self::SUCCESS;
    }
}
