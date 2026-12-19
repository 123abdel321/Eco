<?php

namespace App\Services;

use App\Exceptions\SinSaldoException;
use App\Models\CredencialEnvio;
use App\Models\Sistema\ConfiguracionEnvio;
use App\Models\Sistema\EnvioEmail;
use App\Models\Sistema\EnvioRecarga;
use App\Models\Sistema\EnvioSaldo;
use App\Models\Sistema\EnvioWhatsapp;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\QueryException;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Única puerta al saldo de envíos: primero se gastan los gratis del mes y después los comprados.
 */
class SaldoService
{
    public const TIPOS = [ConfiguracionEnvio::TIPO_EMAIL, ConfiguracionEnvio::TIPO_WHATSAPP];

    // El mes cambia a medianoche de Colombia, sin importar la zona del servidor
    private const ZONA = 'America/Bogota';

    /**
     * Gasta un envío y lo crea en la misma transacción. $crear recibe las columnas que debe agregar al registro.
     * @throws SinSaldoException
     */
    public function registrar(int $userId, string $tipo, callable $crear): Model
    {
        try {
            $propia = $this->usaCredencialPropia($userId, $tipo);
            if (!$propia) {
                $this->asegurar($userId, $tipo);
            }

            return DB::connection('eco')->transaction(
                fn () => $crear(['cupo_origen' => $propia ? 'propio' : $this->gastar($userId, $tipo)]),
                3
            );
        } catch (QueryException $e) {
            // Un problema con las cuentas no puede dejar a una empresa sin enviar sus facturas
            // (ni siquiera si el canal de logs, que es Discord, tampoco responde)
            rescue(fn () => Log::critical('Envío sin contar: falló el saldo', ['user_id' => $userId, 'tipo' => $tipo, 'error' => $e->getMessage()]), report: false);

            return $crear([]);
        }
    }

    /** Devuelve lo que gastó un envío que nunca salió. Llamarlo dos veces no devuelve dos veces. */
    public function devolver(string $tipo, int $envioId): void
    {
        try {
            DB::connection('eco')->transaction(function () use ($tipo, $envioId) {
                $modelo = $tipo === ConfiguracionEnvio::TIPO_EMAIL ? EnvioEmail::class : EnvioWhatsapp::class;
                $envio = $modelo::lockForUpdate()->find($envioId);
                $origen = $envio?->cupo_origen;
                if (!$origen) {
                    return;
                }

                $envio->cupo_origen = null;
                $envio->save();

                $saldo = $origen === 'propio' ? null : $this->bloquear($envio->user_id, $tipo);
                if (!$saldo) {
                    return;
                }

                if ($origen === 'comprado') {
                    $saldo->saldo_comprado++;
                } elseif ($this->periodo($envio->created_at) === $saldo->periodo) {
                    $columna = $origen === 'excedido' ? 'excedidos_mes' : 'usados_mes';
                    $saldo->$columna = max($saldo->$columna - 1, 0);
                }
                $saldo->save();
            }, 3);
        } catch (\Throwable $e) {
            Log::error('No se pudo devolver el saldo', ['tipo' => $tipo, 'envio_id' => $envioId, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Suma un paquete comprado. Devuelve false si esa referencia ya se había sumado.
     * @throws \DomainException si la referencia es de otra compra
     */
    public function recargar(int $userId, string $tipo, int $cantidad, string $referencia, ?float $valor = null): bool
    {
        $this->asegurar($userId, $tipo);

        try {
            DB::connection('eco')->transaction(function () use ($userId, $tipo, $cantidad, $referencia, $valor) {
                EnvioRecarga::create([
                    'user_id' => $userId,
                    'tipo' => $tipo,
                    'cantidad' => $cantidad,
                    'valor' => $valor,
                    'referencia' => $referencia,
                ]);
                $saldo = $this->bloquear($userId, $tipo);
                $saldo->saldo_comprado += $cantidad;
                $saldo->save();
            });

            return true;
        } catch (UniqueConstraintViolationException) {
            $anterior = EnvioRecarga::where('referencia', $referencia)->where('tipo', $tipo)->firstOrFail();
            if ($anterior->user_id !== $userId || $anterior->cantidad !== $cantidad) {
                throw new \DomainException('Esa referencia ya se usó en otra recarga.');
            }

            return false;
        }
    }

    /** Cambia solo lo que venga en $cambios: gratis_por_mes (null vuelve al general) y sin_limite. */
    public function ajustar(int $userId, string $tipo, array $cambios): void
    {
        $this->asegurar($userId, $tipo);
        EnvioSaldo::where('user_id', $userId)->where('tipo', $tipo)->firstOrFail()
            ->update(array_intersect_key($cambios, ['gratis_por_mes' => 1, 'sin_limite' => 1]));
    }

    public function resumen(int $userId, string $tipo): array
    {
        $saldo = EnvioSaldo::where('user_id', $userId)->where('tipo', $tipo)->first();
        $config = ConfiguracionEnvio::porTipo($tipo)->first();
        $delMes = $saldo?->periodo === $this->periodo();

        $usados = $delMes ? $saldo->usados_mes : 0;
        $comprado = $saldo?->saldo_comprado ?? 0;
        $gratis = $saldo?->gratis_por_mes ?? $config?->gratis_por_mes;
        $propia = $this->usaCredencialPropia($userId, $tipo);
        $sinLimite = $propia || $saldo?->sin_limite || $gratis === null;

        return [
            'sin_limite' => $sinLimite,
            'credencial_propia' => $propia,
            'gratis_por_mes' => $gratis,
            'usados_mes' => $usados,
            'excedidos_mes' => $delMes ? $saldo->excedidos_mes : 0,
            'saldo_comprado' => $comprado,
            'disponibles' => $sinLimite ? null : max($gratis - $usados, 0) + $comprado,
            'bloquea_sin_saldo' => (bool) $config?->bloquear_sin_saldo,
        ];
    }

    private function usaCredencialPropia(int $userId, string $tipo): bool
    {
        return (bool) CredencialEnvio::obtenerCredencial($userId, $tipo)?->propia;
    }

    private function gastar(int $userId, string $tipo): string
    {
        $saldo = $this->bloquear($userId, $tipo);
        $config = ConfiguracionEnvio::porTipo($tipo)->first();
        $gratis = $saldo->gratis_por_mes ?? $config?->gratis_por_mes;

        if ($saldo->sin_limite) {
            $origen = 'libre';
            $saldo->usados_mes++;
        } elseif ($gratis === null || $saldo->usados_mes < $gratis) {
            $origen = 'gratis';
            $saldo->usados_mes++;
        } elseif ($saldo->saldo_comprado > 0) {
            $origen = 'comprado';
            $saldo->saldo_comprado--;
        } elseif ($config?->bloquear_sin_saldo) {
            throw new SinSaldoException($tipo);
        } else {
            $origen = 'excedido';
            $saldo->excedidos_mes++;
        }
        $saldo->save();

        return $origen;
    }

    /** Se crea fuera de la transacción: dos primeros envíos a la vez se bloquearían entre sí. */
    private function asegurar(int $userId, string $tipo): void
    {
        if (!EnvioSaldo::where('user_id', $userId)->where('tipo', $tipo)->exists()) {
            EnvioSaldo::insertOrIgnore([
                'user_id' => $userId,
                'tipo' => $tipo,
                'periodo' => $this->periodo(),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    /** Toma la fila para que dos envíos a la vez no gasten el mismo cupo, y la pone en el mes actual. */
    private function bloquear(int $userId, string $tipo): ?EnvioSaldo
    {
        $saldo = EnvioSaldo::where('user_id', $userId)->where('tipo', $tipo)->lockForUpdate()->first();

        if ($saldo && $saldo->periodo !== $this->periodo()) {
            $saldo->fill(['periodo' => $this->periodo(), 'usados_mes' => 0, 'excedidos_mes' => 0]);
        }

        return $saldo;
    }

    private function periodo(?CarbonInterface $fecha = null): string
    {
        return ($fecha ?? now())->copy()->setTimezone(self::ZONA)->format('Y-m');
    }
}
