<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reenvío de notificaciones.
 * - contenido_hasta: hasta cuándo se guarda el contenido cifrado del envío (storage/app/reenvios); vacío: no se puede reenviar.
 * - reenvio_de: el envío original, si este es un reenvío.
 * - reenviado_a: el reenvío que lo reemplazó; evita reenviar dos veces y que el original salga tarde.
 */
return new class extends Migration
{
    protected $connection = 'eco';

    private const TABLAS = ['envios_email', 'envios_whatsapp'];

    public function up(): void
    {
        foreach (self::TABLAS as $tabla) {
            Schema::connection('eco')->table($tabla, function (Blueprint $table) use ($tabla) {
                if (!Schema::connection('eco')->hasColumn($tabla, 'contenido_hasta')) {
                    $table->timestamp('contenido_hasta')->nullable()->index();
                }
                if (!Schema::connection('eco')->hasColumn($tabla, 'reenvio_de')) {
                    $table->unsignedBigInteger('reenvio_de')->nullable()->index();
                }
                if (!Schema::connection('eco')->hasColumn($tabla, 'reenviado_a')) {
                    $table->unsignedBigInteger('reenviado_a')->nullable();
                }
            });
        }
    }

    public function down(): void
    {
        foreach (self::TABLAS as $tabla) {
            Schema::connection('eco')->table($tabla, function (Blueprint $table) {
                $table->dropIndex(['contenido_hasta']);
                $table->dropIndex(['reenvio_de']);
                $table->dropColumn(['contenido_hasta', 'reenvio_de', 'reenviado_a']);
            });
        }
    }
};
