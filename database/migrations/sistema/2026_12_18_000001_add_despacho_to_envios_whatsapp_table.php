<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    // Necesario para que `migrate --pretend` simule también sobre esta conexión.
    protected $connection = 'eco';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // Las columnas pueden existir ya en producción sin que la migración esté registrada.
        if (!Schema::connection('eco')->hasColumn('envios_whatsapp', 'payload')) {
            Schema::connection('eco')->table('envios_whatsapp', function (Blueprint $table) {
                $table->json('payload')->nullable()->comment('Datos del mensaje mientras espera ser despachado');
            });
        }

        if (!Schema::connection('eco')->hasColumn('envios_whatsapp', 'despachado_at')) {
            Schema::connection('eco')->table('envios_whatsapp', function (Blueprint $table) {
                $table->timestamp('despachado_at')->nullable()->index();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::connection('eco')->table('envios_whatsapp', function (Blueprint $table) {
            $table->dropIndex(['despachado_at']);
            $table->dropColumn(['payload', 'despachado_at']);
        });
    }
};
