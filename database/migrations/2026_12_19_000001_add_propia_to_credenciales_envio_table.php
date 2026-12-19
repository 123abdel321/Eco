<?php

use App\Models\CredencialEnvio;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'clientes';

    private const MAESTRA = 1;

    public function up(): void
    {
        if (!Schema::connection('clientes')->hasColumn('credenciales_envio', 'propia')) {
            Schema::connection('clientes')->table('credenciales_envio', function (Blueprint $table) {
                $table->boolean('propia')->default(false)
                    ->comment('1: la puso la empresa y no gasta saldo; 0: copia de las maestras');
            });
        }

        // Las que ya existen: propia solo si es claramente otra cuenta que la maestra.
        // SendGrid usa siempre el usuario "apikey", así que una llave distinta se deja en 0 y se revisa a mano.
        $maestras = CredencialEnvio::where('user_id', self::MAESTRA)->where('es_predeterminado', true)->get()
            ->mapWithKeys(fn ($c) => [$c->tipo => $this->cuenta($c)]);

        CredencialEnvio::where('user_id', '!=', self::MAESTRA)->get()->each(function ($c) use ($maestras) {
            $cuenta = $this->cuenta($c);
            $maestra = $maestras[$c->tipo] ?? null;
            if ($cuenta && $maestra && $cuenta !== $maestra) {
                CredencialEnvio::whereKey($c->id)->toBase()->update(['propia' => true]);
            }
        });
    }

    public function down(): void
    {
        Schema::connection('clientes')->table('credenciales_envio', fn (Blueprint $table) => $table->dropColumn('propia'));
    }

    private function cuenta(CredencialEnvio $c): ?string
    {
        $d = $c->credenciales_desencriptadas;
        if ($c->tipo !== CredencialEnvio::TIPO_EMAIL) {
            return $d['account_sid'] ?? null;
        }

        return empty($d['host']) ? null : strtolower($d['host'] . '|' . ($d['username'] ?? ''));
    }
};
