<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\SaldoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;

class SaldoController extends Controller
{
    public function __construct(private SaldoService $saldos)
    {
    }

    /** Saldo de la cuenta que consulta. "cuenta" es el user_id que piden las rutas de administración. */
    public function show(Request $request): JsonResponse
    {
        return $this->responder($request->user()->id);
    }

    /** Solo Portafolio ERP, cuando el pago del paquete quedó aprobado. */
    public function recargar(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->reglas() + [
            'cantidad' => 'required|integer|min:1|max:1000000',
            'referencia' => 'required|string|max:100',
            'valor' => 'nullable|numeric|min:0',
            'dias' => 'nullable|integer|min:1|max:3650',
        ]);
        if ($validator->fails()) {
            return $this->invalido($validator);
        }
        $datos = $validator->validated();

        try {
            $nueva = $this->saldos->recargar(
                (int) $datos['user_id'],
                $datos['tipo'],
                (int) $datos['cantidad'],
                $datos['referencia'],
                isset($datos['valor']) ? (float) $datos['valor'] : null,
                isset($datos['dias']) ? (int) $datos['dias'] : null
            );
        } catch (\DomainException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 409);
        }

        return $this->responder((int) $datos['user_id'], ['duplicada' => !$nueva], $nueva ? 201 : 200);
    }

    /** Solo Portafolio ERP. gratis_por_mes en null devuelve la empresa al valor general. */
    public function cupos(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), $this->reglas() + [
            'gratis_por_mes' => 'nullable|integer|min:0|max:1000000',
            'sin_limite' => 'sometimes|required|boolean',
        ]);
        $validator->after(function ($v) use ($request) {
            if (!$request->exists('gratis_por_mes') && !$request->exists('sin_limite')) {
                $v->errors()->add('gratis_por_mes', 'Envía gratis_por_mes o sin_limite.');
            }
        });
        if ($validator->fails()) {
            return $this->invalido($validator);
        }
        $datos = $validator->validated();

        $this->saldos->ajustar((int) $datos['user_id'], $datos['tipo'], $datos);

        return $this->responder((int) $datos['user_id']);
    }

    /**
     * Solo Portafolio ERP: busca la cuenta de una empresa por su número o por el correo con que se registró
     * (las de Máximo PH guardan su token en otra base). Devuelve cada cuenta con su saldo.
     */
    public function cuentas(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'user_id' => 'required_without:email|nullable|integer',
            'email' => 'required_without:user_id|nullable|string|max:191',
        ]);
        if ($validator->fails()) {
            return $this->invalido($validator);
        }

        $usuarios = User::query()
            ->when($request->filled('user_id'), fn ($q) => $q->whereKey((int) $request->user_id))
            ->when(!$request->filled('user_id'), fn ($q) => $q->where('email', trim((string) $request->email)))
            ->orderBy('id')->limit(5)->get(['id', 'name', 'email']);

        return response()->json(['success' => true, 'data' => $usuarios->map(function (User $u) {
            $fila = ['cuenta' => $u->id, 'nombre' => $u->name, 'correo' => $u->email];
            foreach (SaldoService::TIPOS as $tipo) {
                $fila[$tipo] = $this->saldos->resumen($u->id, $tipo);
            }

            return $fila;
        })->values()]);
    }

    private function reglas(): array
    {
        return [
            'user_id' => ['required', 'integer', Rule::exists(User::class, 'id')],
            'tipo' => ['required', Rule::in(SaldoService::TIPOS)],
        ];
    }

    private function invalido($validator): JsonResponse
    {
        return response()->json(['success' => false, 'message' => $validator->errors()], 422);
    }

    private function responder(int $userId, array $extra = [], int $estado = 200): JsonResponse
    {
        $data = ['cuenta' => $userId];
        foreach (SaldoService::TIPOS as $tipo) {
            $data[$tipo] = $this->saldos->resumen($userId, $tipo);
        }

        return response()->json(['success' => true, 'data' => $data] + $extra, $estado);
    }
}
