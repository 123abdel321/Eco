<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;

/** El envío no se puede reenviar; el mensaje se muestra tal cual en la pantalla. */
class ReenvioException extends \RuntimeException
{
    public function __construct(string $mensaje, public readonly int $estado = 422)
    {
        parent::__construct($mensaje);
    }

    public function respuesta(): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $this->getMessage()], $this->estado);
    }
}
