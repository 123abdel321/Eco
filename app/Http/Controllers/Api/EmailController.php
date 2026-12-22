<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use App\Exceptions\SinSaldoException;
use App\Http\Controllers\Controller;
use App\Services\SaldoService;
use App\Services\SinSaldoService;
use App\Services\SnsService;
use App\Services\ContenidoEnvioService;
use App\Http\Controllers\Api\Concerns\GestionaReenvios;
//JOBS
use App\Jobs\SendSingleEmail;
//MODELS
use App\Models\CredencialEnvio;
use App\Models\Sistema\EnvioEmail;
use App\Models\Sistema\EnvioEmailDetalle;
use App\Models\Sistema\ConfiguracionEnvio;

class EmailController extends Controller
{
    use GestionaReenvios;

    // Columnas reales por las que se permite filtrar en list()
    private const FILTRABLES = ['contexto', 'message_id'];

    protected function tipoEnvio(): string
    {
        return ConfiguracionEnvio::TIPO_EMAIL;
    }

    protected function modeloEnvio(): string
    {
        return EnvioEmail::class;
    }

    protected function estadosResumen(): array
    {
        return [
            [EnvioEmail::STATUS_ENTREGADO, EnvioEmail::STATUS_LEIDO],
            [EnvioEmail::STATUS_EN_COLA, EnvioEmail::STATUS_ENVIADO, EnvioEmail::STATUS_DIFERIDO],
        ];
    }

    public function send(Request $request, SaldoService $saldos, ContenidoEnvioService $contenidos)
    {
        $user = Auth::user();
        $envioEmail = null;
        $cacheKeyIdempotencia = null;

        try {
            // 1. Validación PRIMERO (antes de tocar la BD)
            $validator = Validator::make($request->all(), [
                'aplicacion' => 'required|string|max:255',
                'email' => 'required|email|max:255',
                'asunto' => 'required|string|max:255',
                'html' => 'required|string|max:2000000',
                'from_name' => 'nullable|string|max:100',
                'archivos' => 'nullable|array|max:10',
                'archivos.*.contenido' => 'required|string|max:10485760', // ~7.5 MB reales en base64
                'archivos.*.nombre' => 'required|string|max:255',
                'archivos.*.mime' => 'nullable|string|max:100',
                'metadata' => 'nullable|array',
                'filter_metadata' => 'nullable|array',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()
                ], 422);
            }

            // 2. Idempotencia OPCIONAL: solo si el cliente envía el header Idempotency-Key.
            //    (No se bloquea por contenido: un mismo correo puede reenviarse legítimamente.)
            if ($idempotencyKey = $request->header('Idempotency-Key')) {
                $cacheKeyIdempotencia = "email:idem:{$user->id}:" . hash('sha256', $idempotencyKey);

                if (!Cache::add($cacheKeyIdempotencia, true, now()->addHours(24))) {
                    $cacheKeyIdempotencia = null;
                    return response()->json([
                        'success' => false,
                        'message' => 'Esta solicitud ya fue recibida (Idempotency-Key repetida).',
                        'duplicate' => true
                    ], 409);
                }
            }

            // 3. Credenciales (solo informativo para la respuesta)
            $credencialUsuario = CredencialEnvio::porUsuario($user->id)
                ->porTipo(CredencialEnvio::TIPO_EMAIL)
                ->activas()
                ->predeterminadas()
                ->first();

            // 4. Crear el registro, gastando un envío del saldo
            $envioEmail = $saldos->registrar($user->id, ConfiguracionEnvio::TIPO_EMAIL, fn (array $cupo) => EnvioEmail::create($cupo + [
                'user_id' => $user->id,
                'email' => $request->email,
                'contexto' => $request->metadata['contexto'] ?? $request->aplicacion ?? 'email.api',
                'status' => EnvioEmail::STATUS_EN_COLA,
                'filter_metadata' => $request->filter_metadata ?? [],
            ]));

            // 4b. Guardar el contenido (cifrado, 30 días) para poder reenviarlo si falla
            $contenidos->guardar(ConfiguracionEnvio::TIPO_EMAIL, $envioEmail, [
                'aplicacion' => $request->aplicacion,
                'asunto' => $request->asunto,
                'from_name' => $request->from_name ?? 'Portafolio ERP',
                'html' => $request->html,
                'archivos' => $request->archivos ?? [],
                'metadata' => $request->metadata ?? [],
            ]);

            // 5. Despachar
            SendSingleEmail::dispatch(
                $request->aplicacion,
                $request->email,
                $request->asunto,
                $request->from_name ?? 'Portafolio ERP',
                $request->html,
                $envioEmail->id,
                $user->id,
                $request->archivos ?? [],
                $request->metadata ?? []
            )->onQueue('email');

            // 6. Respuesta
            $configEmail = ConfiguracionEnvio::porTipo(ConfiguracionEnvio::TIPO_EMAIL)->first();

            return response()->json([
                'success' => true,
                'message' => 'Email encolado para envío',
                'envio_id' => $envioEmail->id,
                'status' => EnvioEmail::STATUS_EN_COLA,
                'credenciales_usadas' => $credencialUsuario?->propia ? 'propias' : 'sistema',
                'limites' => $configEmail ? [
                    'por_minuto' => $configEmail->limite_por_minuto,
                    'por_hora' => $configEmail->limite_por_hora,
                    'por_dia' => $configEmail->limite_por_dia
                ] : null
            ], 202);

        } catch (SinSaldoException $e) {
            // Queda en la lista como no enviado, con su contenido, para reenviarlo al comprar.
            // La llave se conserva: repetir la misma petición crearía otro igual
            $retenido = app(SinSaldoService::class)->retener(ConfiguracionEnvio::TIPO_EMAIL, [
                'user_id' => $user->id,
                'email' => $request->email,
                'contexto' => $request->metadata['contexto'] ?? $request->aplicacion ?? 'email.api',
                'filter_metadata' => $request->filter_metadata ?? [],
            ], [
                'aplicacion' => $request->aplicacion,
                'asunto' => $request->asunto,
                'from_name' => $request->from_name ?? 'Portafolio ERP',
                'html' => $request->html,
                'archivos' => $request->archivos ?? [],
                'metadata' => $request->metadata ?? [],
            ], $e->getMessage());

            if (!$retenido && $cacheKeyIdempotencia) {
                Cache::forget($cacheKeyIdempotencia);
            }

            return $e->respuesta($retenido?->id);

        } catch (\Throwable $e) {
            // OJO: no se loguea $request->all() (incluye HTML y adjuntos en base64)
            Log::error('EmailController@send: Error fatal', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
                'user_id' => $user->id ?? null,
            ]);

            if ($cacheKeyIdempotencia) {
                Cache::forget($cacheKeyIdempotencia);
            }

            if ($envioEmail) {
                $saldos->devolver(ConfiguracionEnvio::TIPO_EMAIL, $envioEmail->id);

                try {
                    $envioEmail->update(['status' => EnvioEmail::STATUS_FALLIDO]);

                    EnvioEmailDetalle::create([
                        'id_email' => $envioEmail->id,
                        'email' => $request->email ?? 'fatal_error',
                        'event' => 'Error API (Fatal)',
                        'response' => json_encode(['error_interno' => $e->getMessage()]),
                        'error_message' => 'Fallo interno. El envío no pudo ser procesado.',
                        'timestamp' => now(),
                    ]);
                } catch (\Throwable $inner) {
                    Log::error('No se pudo registrar el detalle del error', ['error' => $inner->getMessage()]);
                }
            }

            return response()->json([
                'success' => false,
                'message' => 'Fallo interno del servidor.'
            ], 500);
        }
    }

    public function list(Request $request)
    {
        try {
            $draw = $request->input('draw');
            $start = max((int) $request->input('start', 0), 0);
            $length = min(max((int) $request->input('length', 20), 1), 100); // tope de 100
            $searchValue = $request->input('search.value');

            $columnIndex = $request->input('order.0.column', 0);
            $columnName = $request->input("columns.$columnIndex.data", 'created_at');
            $columnSortOrder = strtolower($request->input('order.0.dir', 'desc')) === 'asc' ? 'asc' : 'desc';

            $userId = $request->user()->id;

            // Total sin filtros
            $totalRecords = EnvioEmail::where('user_id', $userId)->count();

            // Consulta base
            $query = EnvioEmail::with('detalles')
                ->select([
                    'id',
                    'user_id',
                    'message_id',
                    'email',
                    'contexto',
                    'status',
                    'filter_metadata',
                    'created_at',
                    'contenido_hasta',
                    'reenvio_de',
                    'reenviado_a',
                    DB::raw("DATE_FORMAT(created_at, '%Y-%m-%d %T') AS fecha_creacion"),
                    DB::raw("DATE_FORMAT(updated_at, '%Y-%m-%d %T') AS fecha_edicion"),
                ])
                ->where('user_id', $userId);

            // Filtros fijos
            if ($request->filled('fecha_desde')) {
                $query->where('created_at', '>=', $request->fecha_desde . ' 00:00:00');
            }
            if ($request->filled('fecha_hasta')) {
                $query->where('created_at', '<=', $request->fecha_hasta . ' 23:59:59');
            }
            if ($request->filled('email')) {
                $query->where('email', 'like', '%' . $request->email . '%');
            }
            $this->filtrarEstado($query, $request->estado);

            // Filtros dinámicos
            $ignorados = [
                'draw', 'start', 'length', 'search', 'order', 'columns', '_',
                'fecha_desde', 'fecha_hasta', 'estado', 'email',
            ];

            foreach ($request->query() as $key => $value) {
                if (in_array($key, $ignorados, true) || $value === '' || $value === null || is_array($value)) {
                    continue;
                }

                // Columna real (lista blanca fija)
                if (in_array($key, self::FILTRABLES, true)) {
                    $query->where($key, $value);
                    continue;
                }

                // Filtro JSON: solo claves alfanuméricas seguras
                if (preg_match('/^[A-Za-z0-9_]+$/', $key)) {
                    $query->where(function ($q) use ($key, $value) {
                        $q->whereJsonContains("filter_metadata->{$key}", (int) $value)
                          ->orWhereJsonContains("filter_metadata->{$key}", (string) $value);
                    });
                }
            }

            // Búsqueda global
            if (!empty($searchValue)) {
                $query->where(function ($q) use ($searchValue) {
                    $q->where('email', 'like', "%{$searchValue}%")
                      ->orWhere('status', 'like', "%{$searchValue}%")
                      ->orWhere('message_id', 'like', "%{$searchValue}%");
                });
            }

            $totalRecordwithFilter = (clone $query)->count();

            if (in_array($columnName, ['id', 'email', 'status', 'message_id', 'created_at', 'updated_at'], true)) {
                $query->orderBy($columnName, $columnSortOrder);
            } else {
                $query->orderBy('created_at', 'desc');
            }

            $records = $query->skip($start)->take($length)->get()
                ->map(fn (EnvioEmail $envio) => $envio->setAttribute('reenvio', $envio->datosReenvio()));

            return response()->json([
                'success' => true,
                'draw' => intval($draw),
                'iTotalRecords' => $totalRecords,
                'iTotalDisplayRecords' => $totalRecordwithFilter,
                'data' => $records,
                'message' => 'Envíos de Email cargados con éxito.',
            ]);
        } catch (\Throwable $e) {
            Log::error('EmailController@list', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'data' => [],
                'message' => 'Ocurrió un error al procesar la solicitud.'
            ], 500);
        }
    }

    public function detail(Request $request)
    {
        try {
            $draw = $request->get('draw');
            $start = max((int) $request->get('start', 0), 0);
            $length = min(max((int) $request->get('length', 20), 1), 100);
            $emailId = $request->get('id');

            $order = $request->get('order');
            $columns = $request->get('columns');
            $columnIndex = $order[0]['column'] ?? 0;
            $columnName = $columns[$columnIndex]['data'] ?? 'id';
            $columnSortOrder = strtolower($order[0]['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

            if (!$emailId) {
                return response()->json([
                    'success' => false,
                    'message' => 'El parámetro "id" del envío es obligatorio.',
                ], 400);
            }

            // SEGURIDAD: el envío debe pertenecer al usuario autenticado
            $envio = EnvioEmail::where('id', $emailId)
                ->where('user_id', $request->user()->id)
                ->first();

            if (!$envio) {
                return response()->json([
                    'success' => false,
                    'message' => 'Envío no encontrado.',
                ], 404);
            }

            $query = EnvioEmailDetalle::where('id_email', $envio->id);

            $totalRecordwithFilter = $query->count();
            $totalRecords = $totalRecordwithFilter;

            if (in_array($columnName, ['id', 'created_at', 'updated_at', 'event'], true)) {
                $query->orderBy($columnName, $columnSortOrder);
            } else {
                $query->orderBy('created_at', 'DESC');
            }

            $records = $query->select(
                    '*',
                    DB::raw("DATE_FORMAT(created_at, '%Y-%m-%d %T') AS fecha_creacion"),
                    DB::raw("DATE_FORMAT(updated_at, '%Y-%m-%d %T') AS fecha_edicion")
                )
                ->skip($start)
                ->take($length)
                ->get();

            return response()->json([
                'success' => true,
                'draw' => intval($draw),
                'iTotalRecords' => $totalRecords,
                'iTotalDisplayRecords' => $totalRecordwithFilter,
                'data' => $records,
                'message' => 'Emails detalle generado con éxito!'
            ]);

        } catch (\Throwable $e) {
            Log::error('EmailController@detail', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'data' => [],
                'message' => 'Ocurrió un error al procesar la solicitud.'
            ], 500);
        }
    }

    public function webHook(Request $request)
    {
        // 1. Validar firma de SendGrid (sobre el cuerpo crudo)
        $rawBody = $request->getContent();

        if (!$this->firmaSendGridValida($request, $rawBody)) {
            Log::warning('Webhook Email: firma inválida o no configurada');
            return response()->json(['status' => 'forbidden'], 403);
        }

        $events = json_decode($rawBody, true);

        if (!is_array($events)) {
            return response()->json(['status' => 'invalid payload'], 400);
        }

        foreach ($events as $event) {
            try {
                if (!is_array($event)) {
                    continue;
                }

                $sgMessageId = $event['sg_message_id'] ?? null;
                $smtpId = $event['smtp-id'] ?? null;
                $smtpId = $smtpId ? trim($smtpId, '<>') : null;
                $eventType = $event['event'] ?? null;
                $email = $event['email'] ?? null;
                $timestamp = $event['timestamp'] ?? null;

                // 2. ID de rastreo (parte corta del sg_message_id)
                $trackingId = null;
                if ($sgMessageId) {
                    $trackingId = str_contains($sgMessageId, '.') ? explode('.', $sgMessageId)[0] : $sgMessageId;
                } elseif ($smtpId && !str_contains($smtpId, '@')) {
                    $trackingId = $smtpId;
                }

                // 3. Buscar el envío (siempre acotado al email del evento cuando existe)
                $envio = null;

                // Sin firma, cualquiera puede llamar este webhook: solo se acepta un id completo de SendGrid
                // (22 caracteres, sin comodines) y, si el evento trae correo, debe coincidir con el del envío.
                if ($trackingId && !preg_match('/^[A-Za-z0-9_-]{16,}$/', $trackingId)) {
                    $trackingId = null;
                }

                if ($trackingId) {
                    $envio = EnvioEmail::where('message_id', 'LIKE', str_replace('_', '\\_', $trackingId) . '%')
                        ->when($email, fn ($q) => $q->where('email', $email))
                        ->first();
                }

                // Fallback por smtp-id. Se protege contra null: where('col', null) coincidiría con TODOS los NULL
                if (!$envio && $smtpId) {
                    $envio = EnvioEmail::where('message_id', $smtpId)
                        ->when($email, fn ($q) => $q->where('email', $email))
                        ->first();
                }

                if (!$envio) {
                    Log::warning('Webhook Email: no se encontró correo relacionado', [
                        'tracking_id' => $trackingId,
                        'event' => $eventType,
                    ]);
                    continue;
                }

                // 4. Mapeo de eventos a estados
                $newStatus = match ($eventType) {
                    'processed' => EnvioEmail::STATUS_ENVIADO,
                    'deferred' => EnvioEmail::STATUS_DIFERIDO,
                    'delivered' => EnvioEmail::STATUS_ENTREGADO,
                    'open' => EnvioEmail::STATUS_LEIDO,
                    'bounce', 'dropped', 'spamreport', 'blocked' => EnvioEmail::STATUS_FALLIDO,
                    default => null, // click, unsubscribe, etc.: solo se registra el detalle
                };

                // 5. Actualizar el padre solo si el estado avanza
                $cambios = [];
                if ($newStatus && $this->debeActualizarEstado($envio->status, $newStatus)) {
                    $cambios['status'] = $newStatus;
                }
                if ($sgMessageId && $envio->message_id !== $sgMessageId) {
                    $cambios['message_id'] = $sgMessageId;
                }
                if ($cambios) {
                    $envio->update($cambios);
                }

                // 6. Detalle del evento
                EnvioEmailDetalle::create([
                    'id_email' => $envio->id,
                    'email' => $email,
                    'event' => $eventType,
                    'message_id' => $trackingId,
                    'response' => json_encode($event),
                    'timestamp' => $timestamp,
                ]);

            } catch (\Throwable $e) {
                Log::error('Error al procesar un evento del Webhook de Email', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Siempre 200: si respondemos error, SendGrid reenvía todo el lote y duplicaría detalles
        return response()->json(['status' => 'ok']);
    }

    /**
     * Eventos de Amazon SES (por un tópico de SNS). Cada correo se encuentra por el ID que SES
     * devolvió al recibirlo, el mismo que guardó SendSingleEmail en message_id.
     */
    public function webHookSes(Request $request, SnsService $sns)
    {
        // SNS manda el JSON como text/plain: se lee el cuerpo crudo
        $mensaje = json_decode($request->getContent(), true);

        if (!is_array($mensaje) || !$sns->esValido($mensaje)) {
            Log::warning('Webhook SES: mensaje inválido o de un tópico desconocido');
            return response()->json(['status' => 'forbidden'], 403);
        }

        $tipo = $mensaje['Type'] ?? null;

        if ($tipo === 'SubscriptionConfirmation') {
            $confirmada = $sns->confirmarSuscripcion($mensaje);
            Log::info('Webhook SES: suscripción a SNS ' . ($confirmada ? 'confirmada' : 'NO confirmada'), ['topic' => $mensaje['TopicArn'] ?? null]);
            return response()->json(['status' => $confirmada ? 'ok' : 'error'], $confirmada ? 200 : 502);
        }

        if ($tipo !== 'Notification') {
            return response()->json(['status' => 'ok']);
        }

        try {
            $evento = json_decode($mensaje['Message'] ?? '', true);
            if (is_array($evento)) {
                $this->registrarEventoSes($evento);
            }
        } catch (\Throwable $e) {
            Log::error('Error al procesar un evento del Webhook SES', ['error' => $e->getMessage()]);
        }

        // Siempre 200: si respondemos error, SNS reintenta y duplicaría detalles
        return response()->json(['status' => 'ok']);
    }

    private function registrarEventoSes(array $evento): void
    {
        // Publicación de eventos (conjunto de configuración) trae eventType; las notificaciones de la identidad, notificationType
        $tipoSes = $evento['eventType'] ?? $evento['notificationType'] ?? null;
        $messageId = $evento['mail']['messageId'] ?? null;

        $envio = $messageId ? EnvioEmail::where('message_id', $messageId)->first() : null;
        if (!$envio) {
            Log::warning('Webhook SES: no se encontró correo relacionado', ['message_id' => $messageId, 'event' => $tipoSes]);
            return;
        }

        // Mismos nombres de evento que usaba SendGrid, para que el detalle y los reportes no cambien
        [$eventoEco, $nuevoEstado] = match ($tipoSes) {
            'Send' => ['processed', EnvioEmail::STATUS_ENVIADO],
            'DeliveryDelay' => ['deferred', EnvioEmail::STATUS_DIFERIDO],
            'Delivery' => ['delivered', EnvioEmail::STATUS_ENTREGADO],
            'Open' => ['open', EnvioEmail::STATUS_LEIDO],
            'Click' => ['click', null],
            'Subscription' => ['unsubscribe', null],
            'Bounce' => ['bounce', EnvioEmail::STATUS_FALLIDO], // SES solo avisa el rebote cuando ya dejó de reintentar
            'Complaint' => ['spamreport', EnvioEmail::STATUS_FALLIDO],
            'Reject', 'Rendering Failure' => ['dropped', EnvioEmail::STATUS_FALLIDO],
            default => [$tipoSes ?? 'desconocido', null],
        };

        // Cada evento trae sus datos en una clave propia: bounce, delivery, open, deliveryDelay...
        $clave = match ($tipoSes) {
            'Rendering Failure' => 'failure',
            'DeliveryDelay' => 'deliveryDelay',
            default => lcfirst((string) $tipoSes),
        };
        $datos = is_array($evento[$clave] ?? null) ? $evento[$clave] : [];

        [$codigo, $detalleError] = match ($tipoSes) {
            'Bounce' => [
                trim(($datos['bounceType'] ?? '') . ' ' . ($datos['bounceSubType'] ?? '')) ?: null,
                $datos['bouncedRecipients'][0]['diagnosticCode'] ?? null,
            ],
            'Complaint' => ['complaint', 'El destinatario marcó el correo como spam' . (isset($datos['complaintFeedbackType']) ? " ({$datos['complaintFeedbackType']})" : '')],
            'Reject' => ['reject', $datos['reason'] ?? null],
            'Rendering Failure' => ['rendering_failure', $datos['errorMessage'] ?? null],
            'DeliveryDelay' => [$datos['delayType'] ?? null, $datos['delayedRecipients'][0]['diagnosticCode'] ?? null],
            default => [null, null],
        };

        if ($nuevoEstado && $this->debeActualizarEstado($envio->status, $nuevoEstado)) {
            $envio->update(['status' => $nuevoEstado]);
        }

        $momento = $datos['timestamp'] ?? $evento['mail']['timestamp'] ?? null;

        EnvioEmailDetalle::create([
            'id_email' => $envio->id,
            'email' => $datos['bouncedRecipients'][0]['emailAddress'] ?? $evento['mail']['destination'][0] ?? $envio->email,
            'event' => $eventoEco,
            'message_id' => $messageId,
            'response' => json_encode($evento),
            'timestamp' => $momento ? (strtotime($momento) ?: null) : null,
            'error_code' => $codigo,
            'error_message' => $detalleError,
        ]);
    }

    /**
     * Los estados solo avanzan. "fallido" siempre aplica (un rebote puede llegar tras "delivered")
     * y una vez fallido no se revierte.
     */
    private function debeActualizarEstado(?string $actual, string $nuevo): bool
    {
        if ($actual === $nuevo) {
            return false;
        }

        if ($nuevo === EnvioEmail::STATUS_FALLIDO) {
            return true;
        }

        if ($actual === EnvioEmail::STATUS_FALLIDO) {
            return false;
        }

        $rangos = [
            EnvioEmail::STATUS_EN_COLA => 0,
            EnvioEmail::STATUS_ENVIADO => 1,
            EnvioEmail::STATUS_DIFERIDO => 1,
            EnvioEmail::STATUS_ENTREGADO => 2,
            EnvioEmail::STATUS_LEIDO => 3,
        ];

        return ($rangos[$nuevo] ?? -1) >= ($rangos[$actual] ?? -1);
    }

    /**
     * Valida la firma ECDSA del Signed Event Webhook de SendGrid.
     * Requiere services.sendgrid.webhook_public_key (clave pública en base64 desde SendGrid).
     * Se puede desactivar en local con services.sendgrid.validate_webhook = false.
     */
    private function firmaSendGridValida(Request $request, string $rawBody): bool
    {
        if (!config('services.sendgrid.validate_webhook', true)) {
            return true;
        }

        $publicKey = config('services.sendgrid.webhook_public_key');
        $firma = $request->header('X-Twilio-Email-Event-Webhook-Signature');
        $timestamp = $request->header('X-Twilio-Email-Event-Webhook-Timestamp');

        if (!$publicKey || !$firma || !$timestamp) {
            Log::warning('Webhook Email: falta un dato para validar la firma', [
                'clave_configurada' => (bool) $publicKey, // false: falta SENDGRID_WEBHOOK_PUBLIC_KEY o no se corrió config:cache
                'llego_firma' => (bool) $firma,           // false: en SendGrid no está activo "Signed Event Webhook"
                'llego_timestamp' => (bool) $timestamp,
                // Si el evento más viejo es de antes de activar la firma, es un reintento de SendGrid de un lote sin firmar
                'eventos' => is_array($lote = json_decode($rawBody, true)) ? count($lote) : 0,
                'evento_mas_viejo' => is_array($lote) && ($t = array_filter(array_column($lote, 'timestamp')))
                    ? date('Y-m-d H:i:s', (int) min($t)) : null,
            ]);
            return false;
        }

        // La clave se puede pegar con o sin las líneas BEGIN/END y con saltos de línea: se deja solo el base64
        $base64 = preg_replace('/-----(BEGIN|END) PUBLIC KEY-----|\s+|"/', '', (string) $publicKey);
        $pem = "-----BEGIN PUBLIC KEY-----\n" . chunk_split($base64, 64, "\n") . "-----END PUBLIC KEY-----\n";

        if (!openssl_pkey_get_public($pem)) {
            Log::warning('Webhook Email: SENDGRID_WEBHOOK_PUBLIC_KEY no es una clave válida (¿se copió completa?)');
            return false;
        }

        $resultado = openssl_verify(
            $timestamp . $rawBody,
            base64_decode($firma),
            $pem,
            OPENSSL_ALGO_SHA256
        );

        if ($resultado !== 1) {
            Log::warning('Webhook Email: la firma no coincide con la clave (¿es la Verification Key del webhook Eco?)', ['timestamp' => $timestamp]);
        }

        return $resultado === 1;
    }
}