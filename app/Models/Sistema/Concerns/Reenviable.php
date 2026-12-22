<?php

namespace App\Models\Sistema\Concerns;

use Illuminate\Database\Eloquent\Builder;

/**
 * Lo común de envios_email y envios_whatsapp para el reenvío.
 * "No enviado" = fallido que no se ha reenviado, o en cola hace más de HORAS_ATASCADO.
 */
trait Reenviable
{
    /** Horas en cola a partir de las cuales un envío se da por atascado. */
    public static function horasAtascado(): int
    {
        return 1;
    }

    public function initializeReenviable(): void
    {
        $this->mergeFillable(['contenido_hasta', 'reenvio_de', 'reenviado_a']);
        $this->mergeCasts(['contenido_hasta' => 'datetime']);
    }

    public function scopeNoEnviados(Builder $query): Builder
    {
        return $query->where(function (Builder $q) {
            $q->where(fn (Builder $f) => $f->where('status', 'fallido')->whereNull('reenviado_a'))
                ->orWhere(fn (Builder $a) => $a->where('status', 'en_cola')->where('created_at', '<', now()->subHours(static::horasAtascado())));
        });
    }

    public function estaAtascado(): bool
    {
        return $this->status === 'en_cola' && $this->created_at && $this->created_at->lt(now()->subHours(static::horasAtascado()));
    }

    public function contenidoDisponible(): bool
    {
        return $this->contenido_hasta && $this->contenido_hasta->isFuture();
    }

    /** Por qué no se puede reenviar, o null si se puede. */
    public function motivoNoReenviable(): ?string
    {
        if ($this->reenviado_a) {
            return "Ya se reenvió (envío #{$this->reenviado_a}).";
        }
        if ($this->status !== 'fallido' && !$this->estaAtascado()) {
            return 'Solo se reenvían los envíos fallidos o los que llevan más de ' . static::horasAtascado() . ' hora en cola.';
        }
        if (!$this->contenidoDisponible()) {
            return 'El contenido de este envío ya no está guardado (se guarda 30 días). Envíalo de nuevo desde el documento.';
        }
        return null;
    }

    public function esReenviable(): bool
    {
        return $this->motivoNoReenviable() === null;
    }

    /** Lo que la pantalla necesita de cada fila de la lista. */
    public function datosReenvio(): array
    {
        $ultimo = $this->relationLoaded('detalles')
            ? $this->detalles->sortByDesc('id')->first(fn ($d) => !empty($d->error_message))
            : null;

        return [
            'reenviable' => $this->esReenviable(),
            'motivo_no_reenviable' => $this->motivoNoReenviable(),
            'atascado' => $this->estaAtascado(),
            'ultimo_error' => $ultimo?->error_message,
            // No salió porque no había saldo (SinSaldoService): se reenvía al comprar
            'sin_saldo' => $this->status === 'fallido' && $ultimo?->event === 'sin_saldo',
        ];
    }
}
