<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

class SinSaldoException extends \RuntimeException
{
    public function __construct(public readonly string $tipo)
    {
        $nombre = $tipo === 'whatsapp' ? 'WhatsApp' : 'correos';
        parent::__construct("Sin saldo de {$nombre}. Compra un paquete en Portafolio ERP para seguir enviando.");
    }

    public function respuesta(): JsonResponse
    {
        return response()->json([
            'success' => false,
            'codigo' => 'sin_saldo',
            'tipo' => $this->tipo,
            'message' => $this->getMessage(),
        ], 402);
    }
}
