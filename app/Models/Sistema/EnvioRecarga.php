<?php

namespace App\Models\Sistema;

use Illuminate\Database\Eloquent\Model;

class EnvioRecarga extends Model
{
    protected $connection = 'eco';

    protected $table = 'envio_recargas';

    protected $fillable = ['user_id', 'tipo', 'cantidad', 'valor', 'referencia'];

    protected $casts = ['user_id' => 'integer', 'cantidad' => 'integer'];
}
