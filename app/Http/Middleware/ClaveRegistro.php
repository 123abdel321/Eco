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
    protected const VARIABLE = 'REGISTRO_CLAVE';
    protected const CONFIG = 'services.registro.clave';
    protected const MENSAJE = 'No autorizado para crear cuentas en Eco.';

    public function handle(Request $request, Closure $next): Response
    {
        $clave = trim((string) config(static::CONFIG));
        $recibida = trim((string) $request->header(static::ENCABEZADO));

        if (strlen($clave) < 32) {
            Log::error('Acceso cerrado: falta ' . static::VARIABLE . ' en el .env (mínimo 32 caracteres)');
            return $this->rechazar();
        }

        if (!hash_equals($clave, $recibida)) {
            Log::warning('Intento sin la clave correcta', ['clave' => static::VARIABLE, 'ip' => $request->ip()]);
            return $this->rechazar();
        }

        return $next($request);
    }

    private function rechazar(): Response
    {
        return response()->json(['message' => static::MENSAJE], 403);
    }
}
