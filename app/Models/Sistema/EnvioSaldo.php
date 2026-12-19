<?php

namespace App\Models\Sistema;

use Illuminate\Database\Eloquent\Model;

class EnvioSaldo extends Model
{
    protected $connection = 'eco';

    protected $table = 'envio_saldos';

    protected $fillable = [
        'user_id',
        'tipo',
        'gratis_por_mes',
        'sin_limite',
        'periodo',
        'usados_mes',
        'excedidos_mes',
        'saldo_comprado',
    ];

    protected $casts = [
        'gratis_por_mes' => 'integer',
        'sin_limite' => 'boolean',
        'usados_mes' => 'integer',
        'excedidos_mes' => 'integer',
        'saldo_comprado' => 'integer',
    ];
}
