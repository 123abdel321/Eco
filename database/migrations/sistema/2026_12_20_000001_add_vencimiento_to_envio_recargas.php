<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Lo comprado pasa a llevarse por recarga, porque cada paquete vence en su fecha. */
return new class extends Migration
{
    protected $connection = 'eco';

    public function up(): void
    {
        $eco = Schema::connection('eco');

        $eco->table('envio_recargas', function (Blueprint $table) {
            $table->unsignedInteger('disponibles')->default(0)->after('cantidad');
            $table->timestamp('vence_at')->nullable()->after('disponibles')->comment('Vacío: no vence');
            $table->index(['user_id', 'tipo', 'disponibles']);
        });
        foreach (['envios_email', 'envios_whatsapp'] as $tabla) {
            $eco->table($tabla, function (Blueprint $table) {
                $table->unsignedBigInteger('recarga_id')->nullable()->comment('La recarga que gastó, para poder devolverla');
            });
        }

        // Lo que quedaba comprado se reparte en las recargas más nuevas, que son las últimas en gastarse
        $db = DB::connection('eco');
        foreach ($db->table('envio_saldos')->where('saldo_comprado', '>', 0)->get() as $saldo) {
            $queda = $saldo->saldo_comprado;
            foreach ($db->table('envio_recargas')->where('user_id', $saldo->user_id)->where('tipo', $saldo->tipo)->orderByDesc('id')->get() as $r) {
                $db->table('envio_recargas')->where('id', $r->id)->update(['disponibles' => min($queda, $r->cantidad)]);
                $queda -= min($queda, $r->cantidad);
            }
        }

        $eco->table('envio_saldos', fn (Blueprint $table) => $table->dropColumn('saldo_comprado'));
    }

    public function down(): void
    {
        $eco = Schema::connection('eco');
        $db = DB::connection('eco');

        $eco->table('envio_saldos', fn (Blueprint $table) => $table->unsignedInteger('saldo_comprado')->default(0));
        foreach ($db->table('envio_recargas')->selectRaw('user_id, tipo, SUM(disponibles) AS total')->groupBy('user_id', 'tipo')->get() as $r) {
            $db->table('envio_saldos')->where('user_id', $r->user_id)->where('tipo', $r->tipo)->update(['saldo_comprado' => $r->total]);
        }

        foreach (['envios_email', 'envios_whatsapp'] as $tabla) {
            $eco->table($tabla, fn (Blueprint $table) => $table->dropColumn('recarga_id'));
        }
        $eco->table('envio_recargas', function (Blueprint $table) {
            $table->dropIndex(['user_id', 'tipo', 'disponibles']);
            $table->dropColumn(['disponibles', 'vence_at']);
        });
    }
};
