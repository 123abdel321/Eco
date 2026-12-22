<?php

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

//CONTROLLERS
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\EmailController;
use App\Http\Controllers\Api\SaldoController;
use App\Http\Controllers\Api\WhatsappController;
use App\Http\Controllers\Api\CredencialController;

/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
|
| Here is where you can register API routes for your application. These
| routes are loaded by the RouteServiceProvider and all of them will
| be assigned to the "api" middleware group. Make something great!
|
*/

//WEBHOOKS
Route::controller(WhatsappController::class)->group(function () {
    Route::post('whatsapp/webhook', 'webHook');
});
Route::controller(EmailController::class)->group(function () {
    Route::post('email/webhook', 'webHook');
    // SNS manda varios eventos por correo: sin el límite de 60/min (la firma de AWS ya lo protege)
    Route::post('email/webhook/ses', 'webHookSes')
        ->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class . ':api');
});
//AUTH 
Route::controller(AuthController::class)->group(function () {
    Route::post('login', 'login')->middleware('throttle:login');
    Route::post('register', 'register')->middleware('clave.registro');
});

//SALDOS: solo Portafolio ERP
Route::controller(SaldoController::class)->middleware('clave.saldos')->prefix('admin')->group(function () {
    Route::post('recargas', 'recargar');
    Route::put('cupos', 'cupos');
    Route::get('cuentas', 'cuentas');
});

//WITH TOKEN
Route::middleware('auth:sanctum')->group(function () {
    //AUTH 
    Route::controller(AuthController::class)->group(function () {
        Route::get('logout', 'logout');
    });
    //WHATSAPP
    Route::controller(WhatsappController::class)->group(function () {
        Route::post('whatsapp/list', 'list');
        Route::get('whatsapp/list', 'list');
        Route::post('whatsapp/send', 'send');
        Route::get('whatsapp/detail', 'detail');
        Route::get('whatsapp/resumen', 'resumen');
        Route::post('whatsapp/reenviar', 'reenviarVarios')->middleware('throttle:20,1');
        Route::post('whatsapp/{id}/reenviar', 'reenviar')->whereNumber('id')->middleware('throttle:60,1');
    });
    // EMAIL
    Route::controller(EmailController::class)->group(function () {
        Route::post('email/list', 'list');
        Route::get('email/list', 'list');
        Route::post('email/send', 'send');
        Route::get('email/detail', 'detail');
        Route::get('email/resumen', 'resumen');
        Route::post('email/reenviar', 'reenviarVarios')->middleware('throttle:20,1');
        Route::post('email/{id}/reenviar', 'reenviar')->whereNumber('id')->middleware('throttle:60,1');
    });
    //SALDO
    Route::get('saldo', [SaldoController::class, 'show']);
    //CREDENCIALES
    Route::controller(CredencialController::class)->prefix('credenciales')->group(function () {
        Route::get('/', 'index');
        Route::post('/', 'store');
        Route::put('/{id}', 'update');
        Route::delete('/{id}', 'destroy');
        Route::post('/{id}/predeterminada', 'setPredeterminada');
        Route::post('/{id}/verificar', 'verificar');
    });
});
