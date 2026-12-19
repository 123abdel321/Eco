<?php

namespace App\Http\Middleware;

/**
 * Solo Portafolio ERP puede sumar paquetes y cambiar cupos: con su propio token, una empresa se recargaría sola.
 * Es distinta de la de registro porque esa también la tiene Máximo PH.
 */
class ClaveSaldos extends ClaveRegistro
{
    public const ENCABEZADO = 'X-Eco-Saldos';
    protected const VARIABLE = 'SALDOS_CLAVE';
    protected const CONFIG = 'services.saldos.clave';
    protected const MENSAJE = 'No autorizado para administrar saldos en Eco.';
}
