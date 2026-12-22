<?php

namespace App\Http\Controllers\Api\Concerns;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Database\Eloquent\Builder;
use App\Exceptions\ReenvioException;
use App\Exceptions\SinSaldoException;
use App\Services\ReenvioService;
use App\Services\SinSaldoService;

/**
 * Reenvío, resumen y filtro "no enviados" de un canal. El controlador define tipoEnvio() y modeloEnvio().
 */
trait GestionaReenvios
{
    abstract protected function tipoEnvio(): string;

    abstract protected function modeloEnvio(): string;

    /** Estados que cuentan como entregados y como "en camino" en el resumen. */
    abstract protected function estadosResumen(): array;

    /**
     * El filtro de estado acepta un estado real o un grupo del resumen:
     * no_enviados, sin_saldo, entregados, en_camino (en cola sin atascarse o enviado sin confirmar) y reenvios.
     */
    protected function filtrarEstado(Builder $query, ?string $estado): void
    {
        if (!$estado) {
            return;
        }

        [$entregados, $enCamino] = $this->estadosResumen();

        match ($estado) {
            'no_enviados' => $query->noEnviados(),
            'sin_saldo' => $this->filtrarSinSaldo($query),
            'entregados' => $query->whereIn('status', $entregados),
            'en_camino' => $this->filtrarEnCamino($query, $enCamino),
            'reenvios' => $query->whereNotNull('reenvio_de'),
            default => $query->where('status', $estado),
        };
    }

    /** Los que no salieron por falta de saldo y siguen sin reenviar. */
    private function filtrarSinSaldo(Builder $query): Builder
    {
        return $query->where('status', 'fallido')->whereNull('reenviado_a')
            ->whereHas('detalles', fn ($d) => $d->where('event', SinSaldoService::EVENTO));
    }

    private function filtrarEnCamino(Builder $query, array $estados): Builder
    {
        $horas = $this->modeloEnvio()::horasAtascado();

        return $query->whereIn('status', $estados)
            ->where(fn ($q) => $q->where('status', '!=', 'en_cola')->orWhere('created_at', '>=', now()->subHours($horas)));
    }

    protected function filtrarFechas(Builder $query, Request $request): void
    {
        if ($request->filled('fecha_desde')) {
            $query->where('created_at', '>=', $request->fecha_desde . ' 00:00:00');
        }
        if ($request->filled('fecha_hasta')) {
            $query->where('created_at', '<=', $request->fecha_hasta . ' 23:59:59');
        }
    }

    /** Filtro por un dato de filter_metadata (por ejemplo id_nit). */
    protected function filtrarMetadata(Builder $query, string $clave, $valor): void
    {
        $query->where(function ($q) use ($clave, $valor) {
            $q->whereJsonContains("filter_metadata->{$clave}", (int) $valor)
                ->orWhereJsonContains("filter_metadata->{$clave}", (string) $valor);
        });
    }

    /** Cuántos envíos hay en cada grupo para el rango de fechas (y el tercero, si viene). */
    public function resumen(Request $request)
    {
        try {
            $modelo = $this->modeloEnvio();
            $base = $modelo::where('user_id', $request->user()->id);
            $this->filtrarFechas($base, $request);
            if ($request->filled('id_nit')) {
                $this->filtrarMetadata($base, 'id_nit', $request->id_nit);
            }

            [$entregados, $enCamino] = $this->estadosResumen();

            $porEstado = (clone $base)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status');
            $suma = fn (array $estados) => (int) collect($estados)->sum(fn ($e) => $porEstado[$e] ?? 0);

            return response()->json([
                'success' => true,
                'data' => [
                    'total' => (int) $porEstado->sum(),
                    'entregados' => $suma($entregados),
                    'en_camino' => $this->filtrarEnCamino(clone $base, $enCamino)->count(),
                    'no_enviados' => (clone $base)->noEnviados()->count(),
                    'reenviados' => (clone $base)->whereNotNull('reenvio_de')->count(),
                    'sin_saldo' => $this->filtrarSinSaldo(clone $base)->count(),
                ],
            ]);
        } catch (\Throwable $e) {
            Log::error(static::class . '@resumen', ['error' => $e->getMessage()]);
            return response()->json(['success' => false, 'message' => 'No se pudo calcular el resumen.'], 500);
        }
    }

    /** Reenvía un envío. Acepta un destino nuevo (email o phone) para corregir el que falló. */
    public function reenviar(Request $request, ReenvioService $reenvios, int $id)
    {
        try {
            $nuevo = $reenvios->reenviar($this->tipoEnvio(), $request->user()->id, $id, $request->input('destino'));

            return response()->json([
                'success' => true,
                'envio_id' => $nuevo->id,
                'message' => "Reenvío #{$nuevo->id} en cola.",
            ], 202);
        } catch (ReenvioException $e) {
            return $e->respuesta();
        } catch (SinSaldoException $e) {
            return $e->respuesta();
        } catch (\Throwable $e) {
            Log::error(static::class . '@reenviar', ['id' => $id, 'error' => $e->getMessage(), 'line' => $e->getLine()]);
            return response()->json(['success' => false, 'message' => 'No se pudo reenviar. Intenta de nuevo.'], 500);
        }
    }

    /** Reenvía varios a su mismo destino. Se detiene si se acaba el saldo. */
    public function reenviarVarios(Request $request, ReenvioService $reenvios)
    {
        $ids = collect($request->input('ids', []))->filter(fn ($id) => is_numeric($id))->map(fn ($id) => (int) $id)->unique()->values();

        if ($ids->isEmpty() || $ids->count() > 100) {
            return response()->json(['success' => false, 'message' => 'Selecciona entre 1 y 100 envíos.'], 422);
        }

        $resultados = [];
        $sinSaldo = null;

        foreach ($ids as $id) {
            if ($sinSaldo) {
                $resultados[] = ['id' => $id, 'ok' => false, 'message' => $sinSaldo];
                continue;
            }

            try {
                $nuevo = $reenvios->reenviar($this->tipoEnvio(), $request->user()->id, $id);
                $resultados[] = ['id' => $id, 'ok' => true, 'envio_id' => $nuevo->id];
            } catch (ReenvioException $e) {
                $resultados[] = ['id' => $id, 'ok' => false, 'message' => $e->getMessage()];
            } catch (SinSaldoException $e) {
                $sinSaldo = $e->getMessage();
                $resultados[] = ['id' => $id, 'ok' => false, 'message' => $sinSaldo];
            } catch (\Throwable $e) {
                Log::error(static::class . '@reenviarVarios', ['id' => $id, 'error' => $e->getMessage()]);
                $resultados[] = ['id' => $id, 'ok' => false, 'message' => 'No se pudo reenviar.'];
            }
        }

        $reenviados = collect($resultados)->where('ok', true)->count();

        return response()->json([
            'success' => $reenviados > 0,
            'reenviados' => $reenviados,
            'fallidos' => count($resultados) - $reenviados,
            'sin_saldo' => (bool) $sinSaldo,
            'data' => $resultados,
            'message' => "{$reenviados} de " . count($resultados) . ' reenviados.',
        ], $reenviados > 0 ? 202 : 422);
    }
}
