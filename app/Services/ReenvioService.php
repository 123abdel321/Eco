<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use App\Exceptions\ReenvioException;
use App\Jobs\SendSingleEmail;
use App\Models\Sistema\EnvioEmail;
use App\Models\Sistema\EnvioWhatsapp;
use App\Models\Sistema\EnvioEmailDetalle;
use App\Models\Sistema\EnvioWhatsappDetalle;
use App\Models\Sistema\ConfiguracionEnvio;

/**
 * Reenvía un envío fallido o atascado con el contenido que se guardó al enviarlo.
 * El reenvío es un envío nuevo (gasta saldo y tiene su propio rastro); el original queda marcado
 * con reenviado_a y, si seguía en cola, pasa a fallido para que no salga dos veces.
 */
class ReenvioService
{
    public function __construct(
        private SaldoService $saldos,
        private ContenidoEnvioService $contenidos
    ) {}

    /**
     * @param string|null $destino Correo o celular nuevo; vacío: el mismo del original.
     * @throws ReenvioException
     * @throws \App\Exceptions\SinSaldoException
     */
    public function reenviar(string $tipo, int $userId, int $id, ?string $destino = null)
    {
        $esEmail = $tipo === ConfiguracionEnvio::TIPO_EMAIL;
        $modelo = $esEmail ? EnvioEmail::class : EnvioWhatsapp::class;
        $campoDestino = $esEmail ? 'email' : 'phone';

        $original = $modelo::where('user_id', $userId)->find($id);
        if (!$original) {
            throw new ReenvioException('No se encontró el envío.', 404);
        }

        if ($motivo = $original->motivoNoReenviable()) {
            throw new ReenvioException($motivo, 422);
        }

        $contenido = $this->contenidos->leer($tipo, $original);
        if (!$contenido) {
            throw new ReenvioException('El contenido de este envío ya no está guardado. Envíalo de nuevo desde el documento.', 410);
        }

        $destino = $this->normalizarDestino($esEmail, $destino ?: $original->$campoDestino);

        $nuevo = DB::connection('eco')->transaction(function () use ($tipo, $modelo, $esEmail, $userId, $id, $destino, $campoDestino, $contenido) {
            // Bloquear el original: dos clics seguidos no deben crear dos reenvíos
            $original = $modelo::lockForUpdate()->find($id);
            if ($motivo = $original->motivoNoReenviable()) {
                throw new ReenvioException($motivo, 409);
            }

            $nuevo = $this->saldos->registrar($userId, $tipo, fn (array $cupo) => $modelo::create($cupo + [
                'user_id' => $userId,
                $campoDestino => $destino,
                'contexto' => $original->contexto,
                'status' => 'en_cola',
                'filter_metadata' => $original->filter_metadata ?? [],
                'reenvio_de' => $original->id,
            ] + ($esEmail ? [] : ['plantilla_id' => $original->plantilla_id])));

            if (!$esEmail) {
                // El despachador de WhatsApp toma los que tienen payload
                DB::connection('eco')->table('envios_whatsapp')->where('id', $nuevo->id)->update([
                    'payload' => json_encode($contenido),
                ]);
            }

            // Si el original seguía en cola, se retira: no debe salir después del reenvío
            $retirado = $original->status === 'en_cola';
            if ($retirado) {
                $original->status = 'fallido';
            }
            $original->reenviado_a = $nuevo->id;
            $original->save();

            if ($retirado) {
                $this->saldos->devolver($tipo, $original->id);
            }

            $this->registrarDetalle($esEmail, $original, 'reenviado', "Reemplazado por el reenvío #{$nuevo->id}" . ($retirado ? ' (llevaba demasiado tiempo en cola).' : '.'));
            $this->registrarDetalle($esEmail, $nuevo, 'reenvio', "Reenvío del envío #{$original->id}" . ($destino !== $original->$campoDestino ? " a {$destino} (antes {$original->$campoDestino})." : '.'));

            return $nuevo;
        });

        // El reenvío también se puede volver a reenviar si falla
        $this->contenidos->guardar($tipo, $nuevo, $contenido);

        if ($esEmail) {
            SendSingleEmail::dispatch(
                $contenido['aplicacion'] ?? 'reenvio',
                $destino,
                $contenido['asunto'] ?? '',
                $contenido['from_name'] ?? 'Portafolio ERP',
                $contenido['html'] ?? '',
                $nuevo->id,
                $userId,
                $contenido['archivos'] ?? [],
                $contenido['metadata'] ?? []
            )->onQueue('email');
        }

        return $nuevo;
    }

    private function normalizarDestino(bool $esEmail, string $destino): string
    {
        $destino = trim($destino);

        if ($esEmail) {
            if (!filter_var($destino, FILTER_VALIDATE_EMAIL)) {
                throw new ReenvioException('El correo no es válido.', 422);
            }
            return $destino;
        }

        $celular = preg_replace('/\D/', '', $destino);
        if (strlen($celular) === 10) {
            $celular = '57' . $celular;
        }
        if (!preg_match('/^57\d{10}$/', $celular)) {
            throw new ReenvioException('El celular debe tener 10 dígitos.', 422);
        }
        return $celular;
    }

    private function registrarDetalle(bool $esEmail, $envio, string $evento, string $mensaje): void
    {
        try {
            if ($esEmail) {
                EnvioEmailDetalle::create([
                    'id_email' => $envio->id,
                    'email' => $envio->email,
                    'event' => $evento,
                    'response' => json_encode(['mensaje' => $mensaje]),
                    'campos_adicionales' => ['mensaje' => $mensaje],
                    'timestamp' => now()->timestamp,
                ]);
            } else {
                EnvioWhatsappDetalle::create([
                    'id_whatsapp' => $envio->id,
                    'phone' => $envio->phone,
                    'event' => $evento,
                    'response' => json_encode(['mensaje' => $mensaje]),
                    'campos_adicionales' => ['mensaje' => $mensaje],
                    'timestamp' => now(),
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('No se pudo registrar el detalle del reenvío', ['envio_id' => $envio->id, 'error' => $e->getMessage()]);
        }
    }
}
