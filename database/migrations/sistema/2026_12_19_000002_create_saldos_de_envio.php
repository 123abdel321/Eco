<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    protected $connection = 'eco';

    public function up(): void
    {
        $eco = Schema::connection('eco');

        $eco->table('configuracion_envios', function (Blueprint $table) {
            $table->unsignedInteger('gratis_por_mes')->nullable()->comment('Para todas las empresas. Vacío: sin definir, no hay límite');
            $table->boolean('bloquear_sin_saldo')->default(false)->comment('0: solo cuenta; 1: rechaza con 402');
        });

        foreach (['envios_email', 'envios_whatsapp'] as $tabla) {
            $eco->table($tabla, function (Blueprint $table) {
                $table->string('cupo_origen', 10)->nullable()->comment('gratis, comprado, excedido, libre o propio. Vacío: no gastó o se devolvió');
            });
        }

        $eco->create('envio_saldos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->string('tipo', 20);
            $table->unsignedInteger('gratis_por_mes')->nullable()->comment('Vacío: usa el de configuracion_envios');
            $table->boolean('sin_limite')->default(false);
            $table->char('periodo', 7)->comment('Mes al que corresponden usados y excedidos, ej: 2026-12');
            $table->unsignedInteger('usados_mes')->default(0);
            $table->unsignedInteger('excedidos_mes')->default(0)->comment('Enviados sin saldo mientras no se bloquea');
            $table->unsignedInteger('saldo_comprado')->default(0)->comment('No vence');
            $table->timestamps();
            $table->unique(['user_id', 'tipo']);
        });

        $eco->create('envio_recargas', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->index();
            $table->string('tipo', 20);
            $table->unsignedInteger('cantidad');
            $table->decimal('valor', 15, 2)->nullable();
            $table->string('referencia', 100)->comment('Del pago: el mismo aviso repetido no suma dos veces');
            $table->timestamps();
            $table->unique(['referencia', 'tipo']);
        });

        // La cuenta maestra envía los cobros y las verificaciones: nunca se limita
        foreach (['email', 'whatsapp'] as $tipo) {
            DB::connection('eco')->table('envio_saldos')->insert([
                'user_id' => 1, 'tipo' => $tipo, 'sin_limite' => true, 'periodo' => now('America/Bogota')->format('Y-m'),
                'created_at' => now(), 'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        $eco = Schema::connection('eco');
        $eco->dropIfExists('envio_recargas');
        $eco->dropIfExists('envio_saldos');
        foreach (['envios_email', 'envios_whatsapp'] as $tabla) {
            $eco->table($tabla, fn (Blueprint $table) => $table->dropColumn('cupo_origen'));
        }
        $eco->table('configuracion_envios', fn (Blueprint $table) => $table->dropColumn(['gratis_por_mes', 'bloquear_sin_saldo']));
    }
};
