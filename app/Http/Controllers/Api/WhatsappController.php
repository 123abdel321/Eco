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
use App\Services\ContenidoEnvioService;
use App\Http\Controllers\Api\Concerns\GestionaReenvios;
//JOBS
use App\Jobs\SendSingleWhatsapp;
//MODELS
use App\Models\CredencialEnvio;
use App\Models\WhatsappTemplate;
use App\Models\Sistema\EnvioWhatsapp;
use App\Models\Sistema\ConfiguracionEnvio;
use App\Models\Sistema\EnvioWhatsappDetalle;

class WhatsappController extends Controller
{
    // Columnas reales por las que se permite filtrar en list()
    private const FILTRABLES = ['status', 'contexto', 'phone', 'message_id', 'plantilla_id'];

    // Orden de estados: solo se avanza, nunca se retrocede
    private const RANGO_ESTADOS = ['pendiente' => 0, 'enviado' => 1, 'entregado' => 2, 'abierto' => 3];

    use GestionaReenvios;

    protected function tipoEnvio(): string
    {
        return ConfiguracionEnvio::TIPO_WHATSAPP;
    }

    protected function modeloEnvio(): string
    {
        return EnvioWhatsapp::class;
    }

    protected function estadosResumen(): array
    {
        return [
            ['entregado', 'abierto', 'leido'],
            ['en_cola', 'pendiente', 'enviado'],
        ];
    }

    public function send(Request $request, SaldoService $saldos, ContenidoEnvioService $contenidos)
    {
        $user = Auth::user();
        $envioWhatsapp = null;
        $cacheKeyDuplicado = null;

        try {
            // 1. Validación PRIMERO (antes de tocar la BD)
            $validator = Validator::make($request->all(), [
                'phone' => 'required|string|regex:/^57\d{10}$/',
                'plantilla' => 'required|string|max:255',
                'parameters' => 'required|array',
                'mediaUrl' => 'nullable|url|max:2048',
                'contexto' => 'nullable|string|max:255',
                'filter_metadata' => 'nullable|array',
                'aplicacion' => 'nullable|string|max:255',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()
                ], 422);
            }

            // 2. Plantilla
            $template = WhatsappTemplate::where('nombre', $request->plantilla)
                ->where('activo', 1)
                ->first();

            if (!$template) {
                return response()->json([
                    'success' => false,
                    'message' => 'Plantilla no encontrada'
                ], 404);
            }

            // 3. Anti-duplicados (1 hora). Atómico con Cache::add.
            //    Si el cliente manda el header Idempotency-Key, se usa ese; si no, un hash del contenido.
            $contexto = $request->contexto ?? 'whatsapp.api_template';
            $parametros = $request->parameters;
            ksort($parametros);

            $idempotencyKey = $request->header('Idempotency-Key');
            $huella = $idempotencyKey
                ? 'key:' . $idempotencyKey
                : hash('sha256', json_encode([
                    $request->phone,
                    $request->plantilla,
                    $parametros,
                    $request->mediaUrl,
                    $contexto,
                ]));

            $cacheKeyDuplicado = "whatsapp:dup:{$user->id}:" . hash('sha256', $huella);

            if (!Cache::add($cacheKeyDuplicado, true, now()->addHour())) {
                $cacheKeyDuplicado = null; // no borrar la llave de la otra petición
                Log::warning('Envío duplicado bloqueado', [
                    'user_id' => $user->id,
                    'phone' => $request->phone,
                    'contexto' => $contexto
                ]);

                return response()->json([
                    'success' => false,
                    'message' => 'Ya existe un envío idéntico en la última hora.',
                    'duplicate' => true
                ], 409);
            }

            // 4. Credenciales (solo informativo para la respuesta)
            $credencialUsuario = CredencialEnvio::porUsuario($user->id)
                ->porTipo(CredencialEnvio::TIPO_WHATSAPP)
                ->activas()
                ->predeterminadas()
                ->first();

            // 5. Crear registro, gastando un envío del saldo
            $envioWhatsapp = $saldos->registrar($user->id, ConfiguracionEnvio::TIPO_WHATSAPP, fn (array $cupo) => EnvioWhatsapp::create($cupo + [
                'user_id' => $user->id,
                'plantilla_id' => $template->content_sid,
                'phone' => $request->phone,
                'contexto' => $contexto,
                'status' => EnvioWhatsapp::STATUS_EN_COLA,
                'filter_metadata' => $request->filter_metadata ?? [],
            ]));

            // 6. Guardar el payload. NO se despacha aquí: el comando whatsapp:despachar
            //    lo encola cuando hay cupo, repartiendo equitativamente entre empresas.
            $payload = [
                'content_sid' => $template->content_sid,
                'parameters' => $request->parameters,
                'media_url' => $request->mediaUrl ?? null,
            ];
            DB::connection('eco')->table('envios_whatsapp')->where('id', $envioWhatsapp->id)->update([
                'payload' => json_encode($payload),
            ]);

            // El despachador borra el payload al encolar: se guarda aparte (cifrado, 30 días) para poder reenviarlo
            $contenidos->guardar(ConfiguracionEnvio::TIPO_WHATSAPP, $envioWhatsapp, $payload);

            // 7. Respuesta
            $configWhatsapp = ConfiguracionEnvio::porTipo(ConfiguracionEnvio::TIPO_WHATSAPP)->first();

            return response()->json([
                'success' => true,
                'message' => 'Mensaje de WhatsApp encolado correctamente.',
                'envio_id' => $envioWhatsapp->id,
                'status' => EnvioWhatsapp::STATUS_EN_COLA,
                'credenciales_usadas' => $credencialUsuario?->propia ? 'propias' : 'sistema',
                'limites' => $configWhatsapp ? [
                    'por_minuto' => $configWhatsapp->limite_por_minuto,
                    'por_hora' => $configWhatsapp->limite_por_hora,
                    'por_dia' => $configWhatsapp->limite_por_dia
                ] : null
            ], 202);

        } catch (SinSaldoException $e) {
            // Queda en la lista como no enviado, con su contenido, para reenviarlo al comprar
            $retenido = app(SinSaldoService::class)->retener(ConfiguracionEnvio::TIPO_WHATSAPP, [
                'user_id' => $user->id,
                'plantilla_id' => $template->content_sid,
                'phone' => $request->phone,
                'contexto' => $contexto,
                'filter_metadata' => $request->filter_metadata ?? [],
            ], [
                'content_sid' => $template->content_sid,
                'parameters' => $request->parameters,
                'media_url' => $request->mediaUrl ?? null,
            ], $e->getMessage());

            // Sin guardar, debe poder reintentar el mismo mensaje; guardado, repetirlo lo duplicaría
            if (!$retenido && $cacheKeyDuplicado) {
                Cache::forget($cacheKeyDuplicado);
            }

            return $e->respuesta($retenido?->id);

        } catch (\Throwable $e) {
            Log::error('WhatsappController@send: Error fatal', [
                'error' => $e->getMessage(),
                'line' => $e->getLine(),
            ]);

            // Liberar la llave anti-duplicado para que el cliente pueda reintentar
            if ($cacheKeyDuplicado) {
                Cache::forget($cacheKeyDuplicado);
            }

            if ($envioWhatsapp) {
                $saldos->devolver(ConfiguracionEnvio::TIPO_WHATSAPP, $envioWhatsapp->id);

                try {
                    $envioWhatsapp->update(['status' => EnvioWhatsapp::STATUS_FALLIDO]);

                    EnvioWhatsappDetalle::create([
                        'id_whatsapp' => $envioWhatsapp->id,
                        'phone' => $request->phone ?? 'validation_error',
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
            // 1. Parámetros DataTables
            $draw = $request->get('draw');
            $start = max((int) $request->get('start', 0), 0);
            $length = min(max((int) $request->get('length', 20), 1), 100); // tope de 100
            $searchValue = $request->get('search')['value'] ?? null;

            $order = $request->get('order');
            $columns = $request->get('columns');
            $columnIndex = $order[0]['column'] ?? 0;
            $columnName = $columns[$columnIndex]['data'] ?? 'id';
            $columnSortOrder = strtolower($order[0]['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

            $userId = $request->user()->id;

            // 2. Total sin filtros
            $totalRecords = EnvioWhatsapp::where('user_id', $userId)->count();

            // 3. Consulta base
            $query = EnvioWhatsapp::with('detalles')
                ->select(
                    '*',
                    DB::raw("DATE_FORMAT(created_at, '%Y-%m-%d %T') AS fecha_creacion"),
                    DB::raw("DATE_FORMAT(updated_at, '%Y-%m-%d %T') AS fecha_edicion")
                )
                ->where('user_id', $userId);

            // 4. Filtros
            if ($desde = $request->query('fecha_desde')) {
                $query->where('created_at', '>=', $desde . ' 00:00:00');
            }
            if ($hasta = $request->query('fecha_hasta')) {
                $query->where('created_at', '<=', $hasta . ' 23:59:59');
            }
            $this->filtrarEstado($query, $request->query('estado'));

            $ignorados = [
                'draw', 'start', 'length', 'search', 'order', 'columns', '_',
                'fecha_desde', 'fecha_hasta', 'estado',
            ];

            foreach ($request->query() as $key => $value) {
                if (in_array($key, $ignorados, true) || $value === '' || is_null($value) || is_array($value)) {
                    continue;
                }

                // Columna real (lista blanca fija, sin consultar el esquema)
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

            // 5. Búsqueda general
            if (!empty($searchValue)) {
                $query->where(function ($q) use ($searchValue) {
                    $q->where('phone', 'like', '%' . $searchValue . '%')
                      ->orWhere('status', 'like', '%' . $searchValue . '%')
                      ->orWhere('message_id', 'like', '%' . $searchValue . '%');
                });
            }

            // 6. Total filtrado
            $totalRecordwithFilter = (clone $query)->count();

            // 7. Orden
            if (in_array($columnName, ['id', 'phone', 'status', 'created_at', 'updated_at'], true)) {
                $query->orderBy($columnName, $columnSortOrder);
            } else {
                $query->orderBy('id', 'DESC');
            }

            // 8. Datos
            $records = $query->skip($start)->take($length)->get()
                ->map(fn (EnvioWhatsapp $envio) => $envio->setAttribute('reenvio', $envio->datosReenvio()));

            return response()->json([
                'success' => true,
                'draw' => intval($draw),
                'iTotalRecords' => $totalRecords,
                'iTotalDisplayRecords' => $totalRecordwithFilter,
                'data' => $records,
                'message' => 'Envíos de WhatsApp cargados con éxito!'
            ]);
        } catch (\Throwable $e) {
            Log::error('WhatsappController@list', ['error' => $e->getMessage()]);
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
            $whatsappId = $request->get('id');

            $order = $request->get('order');
            $columns = $request->get('columns');
            $columnIndex = $order[0]['column'] ?? 0;
            $columnName = $columns[$columnIndex]['data'] ?? 'id';
            $columnSortOrder = strtolower($order[0]['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

            if (!$whatsappId) {
                return response()->json([
                    'success' => false,
                    'message' => 'El parámetro "id" del envío es obligatorio.',
                ], 400);
            }

            // SEGURIDAD: el envío debe pertenecer al usuario autenticado
            $envio = EnvioWhatsapp::where('id', $whatsappId)
                ->where('user_id', $request->user()->id)
                ->first();

            if (!$envio) {
                return response()->json([
                    'success' => false,
                    'message' => 'Envío no encontrado.',
                ], 404);
            }

            $query = EnvioWhatsappDetalle::where('id_whatsapp', $envio->id);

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
                'message' => 'Whatsapp detalle generado con éxito!'
            ]);

        } catch (\Throwable $e) {
            Log::error('WhatsappController@detail', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'data' => [],
                'message' => 'Ocurrió un error al procesar la solicitud.'
            ], 500);
        }
    }

    public function webHook(Request $request)
    {
        $messageSid = $request->input('MessageSid');
        $statusRaw = $request->input('MessageStatus') ?? $request->input('SmsStatus');

        if (!$messageSid || !$statusRaw) {
            return response()->json(['success' => false, 'message' => 'Payload inválido'], 400);
        }

        // 1. Buscar el envío. Pequeña espera por si el webhook llega antes de que el job guarde el message_id
        $envio = null;
        for ($i = 0; $i < 4; $i++) {
            $envio = EnvioWhatsapp::where('message_id', $messageSid)->first();
            if ($envio) {
                break;
            }
            usleep(500000); // 0.5 s
        }

        if (!$envio) {
            Log::error("Webhook WhatsApp: no se encontró envío con SID: $messageSid", [
                'status' => $statusRaw
            ]);
            return response()->json(['success' => false, 'message' => 'Envio no encontrado'], 404);
        }

        // 2. Validar firma de Twilio
        if (!$this->firmaTwilioValida($request, $envio)) {
            Log::warning('Webhook WhatsApp: firma inválida', ['sid' => $messageSid]);
            return response()->json(['success' => false, 'message' => 'Firma inválida'], 403);
        }

        try {
            // 3. Mapeo de estados
            switch ($statusRaw) {
                case 'queued':
                case 'accepted':
                case 'sending':
                case 'scheduled':
                    $status = 'pendiente';
                    break;
                case 'sent':
                    $status = 'enviado';
                    break;
                case 'delivered':
                    $status = 'entregado';
                    break;
                case 'read':
                    $status = 'abierto';
                    break;
                case 'failed':
                case 'undelivered':
                    $status = 'fallido';
                    break;
                default:
                    $status = null; // desconocido: se registra el detalle pero no se toca el padre
                    break;
            }

            // 4. Actualizar el padre SOLO si el estado avanza
            if ($status && $this->debeActualizarEstado($envio->status, $status)) {
                $envio->status = $status;
                $envio->save();
            }

            // 5. Detalle
            EnvioWhatsappDetalle::create([
                'id_whatsapp'   => $envio->id,
                'phone'         => $request->input('To'),
                'event'         => $status ?? $statusRaw,
                'message_id'    => $messageSid,
                'response'      => json_encode($request->all()),
                'timestamp'     => now(),
                'error_code'    => $request->input('ErrorCode'),
                'error_message' => $request->input('ErrorMessage'),
            ]);

        } catch (\Throwable $e) {
            Log::error('Error guardando detalle Whatsapp: ' . $e->getMessage(), [
                'estado' => $statusRaw,
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Fallo al guardar el estado'
            ], 500);
        }

        return response()->json([
            'success' => true,
            'message' => 'Estado y detalle guardados correctamente'
        ], 200);
    }

    /**
     * Los estados solo avanzan. "fallido" aplica salvo que ya esté entregado/abierto.
     */
    private function debeActualizarEstado(?string $actual, string $nuevo): bool
    {
        if ($nuevo === 'fallido') {
            return !in_array($actual, ['entregado', 'abierto'], true);
        }

        if ($actual === 'fallido') {
            return false;
        }

        $rangoNuevo = self::RANGO_ESTADOS[$nuevo] ?? -1;
        $rangoActual = self::RANGO_ESTADOS[$actual] ?? -1;

        return $rangoNuevo > $rangoActual;
    }

    /**
     * Valida X-Twilio-Signature (HMAC-SHA1) usando el auth token del cliente o el del sistema.
     * Se puede desactivar en local con services.twilio.validate_webhook = false.
     */
    private function firmaTwilioValida(Request $request, EnvioWhatsapp $envio): bool
    {
        if (!config('services.twilio.validate_webhook', true)) {
            return true;
        }

        $firma = $request->header('X-Twilio-Signature');
        if (!$firma) {
            return false;
        }

        $authToken = null;

        $credencial = CredencialEnvio::porUsuario($envio->user_id)
            ->porTipo(CredencialEnvio::TIPO_WHATSAPP)
            ->activas()
            ->predeterminadas()
            ->first();

        if ($credencial) {
            $authToken = $credencial->credenciales_desencriptadas['auth_token'] ?? null;
        }

        $authToken = $authToken ?: config('services.twilio.auth_token');

        if (!$authToken) {
            return false;
        }

        $data = $request->fullUrl();
        $params = $request->post();
        ksort($params);
        foreach ($params as $key => $value) {
            $data .= $key . (is_array($value) ? implode('', $value) : $value);
        }

        $esperada = base64_encode(hash_hmac('sha1', $data, $authToken, true));

        return hash_equals($esperada, $firma);
    }
}