<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\Response;

/**
 * Solo Portafolio ERP y Máximo PH pueden crear cuentas: cada cuenta nueva recibe una copia
 * de las credenciales maestras de correo y WhatsApp.
 * Sin REGISTRO_CLAVE en el .env el registro queda cerrado para todos.
 */
class ClaveRegistro
{
    public const ENCABEZADO = 'X-Eco-Registro';

    public function handle(Request $request, Closure $next): Response
    {
        $clave = trim((string) config('services.registro.clave'));
        $recibida = trim((string) $request->header(self::ENCABEZADO));

        if (strlen($clave) < 32) {
            Log::error('Registro cerrado: falta REGISTRO_CLAVE en el .env (mínimo 32 caracteres)');
            return $this->rechazar();
        }

        if (!hash_equals($clave, $recibida)) {
            Log::warning('Intento de registro sin la clave correcta', ['ip' => $request->ip()]);
            return $this->rechazar();
        }

        return $next($request);
    }

    private function rechazar(): Response
    {
        return response()->json(['message' => 'No autorizado para crear cuentas en Eco.'], 403);
    }
}
