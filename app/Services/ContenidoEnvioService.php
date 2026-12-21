<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use App\Models\Sistema\EnvioEmail;
use App\Models\Sistema\EnvioWhatsapp;
use App\Models\Sistema\ConfiguracionEnvio;

/**
 * Guarda el contenido de cada envío (cifrado, en disco) para poder reenviarlo.
 * Los correos traen HTML y adjuntos pesados: por eso va en archivos y no en la base de datos.
 * Pasados DIAS días se borra (comando envios:purgar-contenido).
 */
class ContenidoEnvioService
{
    public const DIAS = 30;

    private const DISCO = 'local';

    /** Nunca bloquea el envío: si no se puede guardar, ese envío simplemente no se podrá reenviar. */
    public function guardar(string $tipo, Model $envio, array $contenido): void
    {
        try {
            Storage::disk(self::DISCO)->put($this->ruta($tipo, $envio->id), Crypt::encryptString(json_encode($contenido)));
            $envio->forceFill(['contenido_hasta' => now()->addDays(self::DIAS)])->save();
        } catch (\Throwable $e) {
            rescue(fn () => Log::warning('No se pudo guardar el contenido para reenvío', [
                'tipo' => $tipo, 'envio_id' => $envio->id, 'error' => $e->getMessage(),
            ]), report: false);
        }
    }

    public function leer(string $tipo, Model $envio): ?array
    {
        if (!$envio->contenidoDisponible()) {
            return null;
        }

        try {
            $cifrado = Storage::disk(self::DISCO)->get($this->ruta($tipo, $envio->id));
            return $cifrado ? json_decode(Crypt::decryptString($cifrado), true) : null;
        } catch (\Throwable $e) {
            Log::warning('No se pudo leer el contenido para reenvío', ['tipo' => $tipo, 'envio_id' => $envio->id, 'error' => $e->getMessage()]);
            return null;
        }
    }

    /** Borra el contenido vencido. Devuelve cuántos borró. */
    public function purgar(): int
    {
        $borrados = 0;
        $modelos = [ConfiguracionEnvio::TIPO_EMAIL => EnvioEmail::class, ConfiguracionEnvio::TIPO_WHATSAPP => EnvioWhatsapp::class];

        foreach ($modelos as $tipo => $modelo) {
            $modelo::whereNotNull('contenido_hasta')
                ->where('contenido_hasta', '<', now())
                ->select('id')
                ->chunkById(500, function ($envios) use ($tipo, $modelo, &$borrados) {
                    Storage::disk(self::DISCO)->delete($envios->map(fn ($e) => $this->ruta($tipo, $e->id))->all());
                    $modelo::whereIn('id', $envios->pluck('id'))->update(['contenido_hasta' => null]);
                    $borrados += $envios->count();
                });
        }

        return $borrados;
    }

    private function ruta(string $tipo, int $id): string
    {
        return "reenvios/{$tipo}/{$id}.enc";
    }
}
