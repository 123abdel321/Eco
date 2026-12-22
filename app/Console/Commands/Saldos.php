<?php

namespace App\Console\Commands;

use App\Models\Sistema\ConfiguracionEnvio;
use App\Models\Sistema\EnvioSaldo;
use App\Models\Sistema\EnvioEmail;
use App\Models\Sistema\EnvioWhatsapp;
use App\Models\User;
use App\Services\SaldoService;
use Illuminate\Console\Command;
use Illuminate\Support\Str;

class Saldos extends Command
{
    protected $signature = 'eco:saldos
                            {--tipo= : email o whatsapp}
                            {--cuenta= : ID de la cuenta; sin ella, el cambio es para todas}
                            {--gratis= : Envíos gratis por mes; "general" devuelve la cuenta al valor de todas}
                            {--sin-limite= : si o no, para una cuenta}
                            {--bloquear= : si o no, para todas: rechazar los envíos sin saldo}
                            {--reiniciar-mes : Pone en cero lo usado este mes (gratis y sin saldo); no toca los paquetes comprados}';

    protected $description = 'Muestra el consumo del mes de cada cuenta, o cambia los envíos gratis y el bloqueo';

    public function handle(SaldoService $saldos): int
    {
        $tipo = $this->option('tipo');
        $cuenta = $this->option('cuenta');
        $gratis = $this->option('gratis');
        $sinLimite = $this->option('sin-limite');
        $bloquear = $this->option('bloquear');
        $reiniciar = (bool) $this->option('reiniciar-mes');

        if ($tipo !== null && !in_array($tipo, SaldoService::TIPOS, true)) {
            return $this->fallar('El tipo debe ser email o whatsapp.');
        }
        if ($gratis === null && $sinLimite === null && $bloquear === null && !$reiniciar) {
            return $this->listar($saldos, $tipo, $cuenta);
        }

        if ($tipo === null) {
            return $this->fallar('Indica --tipo=email o --tipo=whatsapp.');
        }
        if ($gratis !== null && !ctype_digit($gratis) && !($gratis === 'general' && $cuenta !== null)) {
            return $this->fallar('--gratis debe ser un número (o "general", con --cuenta).');
        }
        foreach ([$sinLimite, $bloquear] as $opcion) {
            if ($opcion !== null && !in_array($opcion, ['si', 'no'], true)) {
                return $this->fallar('--sin-limite y --bloquear solo aceptan si o no.');
            }
        }

        if ($cuenta !== null && (!ctype_digit($cuenta) || !User::whereKey($cuenta)->exists())) {
            return $this->fallar("No existe la cuenta {$cuenta}.");
        }
        if ($cuenta !== null && $bloquear !== null) {
            return $this->fallar('--bloquear es para todas: quita --cuenta.');
        }
        if ($cuenta === null && $sinLimite !== null) {
            return $this->fallar('--sin-limite necesita --cuenta.');
        }

        // Primero el contador en cero y después el límite: así nadie queda bloqueado entre un paso y otro
        if ($reiniciar) {
            $this->reiniciarMes($tipo, $cuenta);
        }
        if ($gratis === null && $sinLimite === null && $bloquear === null) {
            return $this->listar($saldos, $tipo, $cuenta);
        }

        return $cuenta !== null
            ? $this->cambiarCuenta($saldos, $tipo, $cuenta, $gratis, $sinLimite, $bloquear)
            : $this->cambiarTodas($tipo, $gratis, $sinLimite, $bloquear);
    }

    /** Lo usado este mes vuelve a cero: los envíos ya hechos no cambian y los paquetes comprados tampoco. */
    private function reiniciarMes(string $tipo, ?string $cuenta): void
    {
        $periodo = now('America/Bogota')->format('Y-m');
        $filas = EnvioSaldo::where('tipo', $tipo)
            ->when($cuenta !== null, fn ($q) => $q->where('user_id', $cuenta))
            ->update(['periodo' => $periodo, 'usados_mes' => 0, 'excedidos_mes' => 0, 'updated_at' => now()]);

        $this->info("{$tipo}: lo usado en {$periodo} quedó en cero para " . ($cuenta !== null ? "la cuenta {$cuenta}" : "{$filas} cuentas") . '.');
    }

    private function cambiarCuenta(SaldoService $saldos, string $tipo, string $cuenta, ?string $gratis, ?string $sinLimite, ?string $bloquear): int
    {
        if ($bloquear !== null) {
            return $this->fallar('--bloquear es para todas: quita --cuenta.');
        }
        $cambios = [];
        if ($gratis !== null) {
            $cambios['gratis_por_mes'] = $gratis === 'general' ? null : (int) $gratis;
        }
        if ($sinLimite !== null) {
            $cambios['sin_limite'] = $sinLimite === 'si';
        }
        $saldos->ajustar((int) $cuenta, $tipo, $cambios);

        return $this->listar($saldos, $tipo, $cuenta);
    }

    private function cambiarTodas(string $tipo, ?string $gratis, ?string $sinLimite, ?string $bloquear): int
    {
        if ($sinLimite !== null) {
            return $this->fallar('--sin-limite necesita --cuenta.');
        }

        $config = ConfiguracionEnvio::porTipo($tipo)->firstOrFail();
        if ($gratis !== null) {
            $config->gratis_por_mes = (int) $gratis;
        }
        if ($bloquear === 'si' && $config->gratis_por_mes === null) {
            return $this->fallar('Primero define los gratis: sin ese número no hay límite que aplicar.');
        }
        if ($bloquear !== null) {
            $config->bloquear_sin_saldo = $bloquear === 'si';
        }
        $config->save();

        $this->info("{$tipo}: " . ($config->gratis_por_mes ?? 'sin definir los') . ' gratis por mes, '
            . ($config->bloquear_sin_saldo ? 'rechaza sin saldo.' : 'solo cuenta.'));

        return self::SUCCESS;
    }

    private function listar(SaldoService $saldos, ?string $tipo, ?string $cuenta): int
    {
        $filas = EnvioSaldo::query()
            ->when($tipo, fn ($q) => $q->where('tipo', $tipo))
            ->when($cuenta, fn ($q) => $q->where('user_id', $cuenta))
            ->orderBy('tipo')->orderBy('user_id')->get();
        $nombres = User::whereIn('id', $filas->pluck('user_id'))->pluck('name', 'id');

        $this->table(
            ['ID', 'Nombre', 'Tipo', 'Gratis/mes', 'Usados', 'Sin saldo', 'Comprados', 'Vence primero', 'Credencial'],
            $filas->map(function ($f) use ($saldos, $nombres) {
                $r = $saldos->resumen($f->user_id, $f->tipo);

                return [
                    $f->user_id,
                    Str::limit($nombres[$f->user_id] ?? '?', 40),
                    $f->tipo,
                    $r['sin_limite'] ? 'sin límite' : $r['gratis_por_mes'],
                    $r['usados_mes'],
                    $r['excedidos_mes'],
                    $r['saldo_comprado'],
                    $r['paquetes'][0]['vence'] ?? '',
                    $r['credencial_propia'] ? 'propia' : 'de Eco',
                ];
            })
        );

        // Lo que de verdad se le paga al proveedor, para no pasarse del plan
        foreach ($tipo ? [$tipo] : SaldoService::TIPOS as $t) {
            $modelo = $t === ConfiguracionEnvio::TIPO_EMAIL ? EnvioEmail::class : EnvioWhatsapp::class;
            $total = $modelo::where('created_at', '>=', now('America/Bogota')->startOfMonth()->setTimezone(config('app.timezone')))
                ->where(fn ($q) => $q->whereNull('cupo_origen')->orWhere('cupo_origen', '<>', 'propio'))->count();
            $this->line("Este mes, todas las cuentas con la credencial de Eco: {$total} de {$t}");
        }

        return self::SUCCESS;
    }

    private function fallar(string $mensaje): int
    {
        $this->error($mensaje);

        return self::FAILURE;
    }
}
