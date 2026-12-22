<?php

namespace Tests\Feature;

use App\Jobs\SendSingleEmail;
use App\Models\CredencialEnvio;
use App\Models\Sistema\ConfiguracionEnvio;
use App\Models\Sistema\EnvioEmail;
use App\Models\Sistema\EnvioRecarga;
use App\Models\Sistema\EnvioSaldo;
use App\Models\Sistema\EnvioWhatsapp;
use App\Models\User;
use App\Models\WhatsappTemplate;
use App\Services\SaldoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SaldosTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['clientes', 'eco'];

    private const CLAVE = ['X-Eco-Saldos' => 'clave-de-saldos-con-mas-de-32-caracteres'];

    private User $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.saldos.clave' => self::CLAVE['X-Eco-Saldos']]);
        Queue::fake();
        $this->empresa = User::factory()->create();
        Sanctum::actingAs($this->empresa);
    }

    private function general(string $tipo, ?int $gratis, bool $bloquear): void
    {
        ConfiguracionEnvio::porTipo($tipo)->update(['gratis_por_mes' => $gratis, 'bloquear_sin_saldo' => $bloquear]);
    }

    private function correo(array $encabezados = [])
    {
        return $this->postJson('/api/email/send', [
            'aplicacion' => 'ERP', 'email' => 'cliente@test.co', 'asunto' => 'Factura', 'html' => '<p>Hola</p>',
        ], $encabezados);
    }

    private function recarga(array $cambios = [], array $encabezados = self::CLAVE)
    {
        return $this->postJson('/api/admin/recargas', $cambios + [
            'user_id' => $this->empresa->id, 'tipo' => 'email', 'cantidad' => 100, 'referencia' => 'ECO_1', 'valor' => 5000,
        ], $encabezados);
    }

    private function origenes(): array
    {
        return EnvioEmail::orderBy('id')->pluck('cupo_origen')->all();
    }

    public function test_sin_definir_los_gratis_solo_cuenta(): void
    {
        $this->general('email', null, true);
        $this->correo()->assertStatus(202);
        $this->correo()->assertStatus(202);

        $this->getJson('/api/saldo')->assertOk()
            ->assertJsonPath('data.cuenta', $this->empresa->id)
            ->assertJsonPath('data.email.usados_mes', 2)
            ->assertJsonPath('data.email.disponibles', null)
            ->assertJsonPath('data.whatsapp.usados_mes', 0);
    }

    public function test_gasta_gratis_luego_comprados_y_despues_cuenta_sin_bloquear(): void
    {
        $this->general('email', 1, false);
        $this->recarga(['cantidad' => 1])->assertCreated();
        for ($i = 0; $i < 3; $i++) {
            $this->correo()->assertStatus(202);
        }

        $this->assertSame(['gratis', 'comprado', 'excedido'], $this->origenes());
        $this->getJson('/api/saldo')->assertJsonPath('data.email.disponibles', 0)->assertJsonPath('data.email.excedidos_mes', 1);
    }

    public function test_bloquea_sin_saldo_y_al_recargar_acepta_la_misma_llave(): void
    {
        $this->general('email', 0, true);
        $llave = ['Idempotency-Key' => 'factura-1'];
        $this->correo($llave)->assertStatus(402)->assertJsonPath('codigo', 'sin_saldo');
        $this->assertSame(0, EnvioEmail::count());
        Queue::assertNothingPushed();

        $this->recarga()->assertCreated();
        $this->correo($llave)->assertStatus(202);
        Queue::assertPushed(SendSingleEmail::class, 1);
        $this->getJson('/api/saldo')->assertJsonPath('data.email.disponibles', 99);
    }

    public function test_whatsapp_lleva_su_propio_saldo_y_permite_reintentar(): void
    {
        (new WhatsappTemplate())->forceFill($this->plantilla())->save();
        $this->general('whatsapp', 0, true);
        $mensaje = ['phone' => '573001112233', 'plantilla' => 'factura', 'parameters' => ['1' => 'Ana']];

        $this->postJson('/api/whatsapp/send', $mensaje)->assertStatus(402)->assertJsonPath('tipo', 'whatsapp');
        $this->correo()->assertStatus(202);
        $this->recarga(['tipo' => 'whatsapp'])->assertCreated();
        $this->postJson('/api/whatsapp/send', $mensaje)->assertStatus(202);

        $fila = DB::connection('eco')->table('envios_whatsapp')->first();
        $this->assertSame('comprado', $fila->cupo_origen);
        $this->assertNotNull($fila->payload);

        // Payload dañado: el despachador lo marca fallido y devuelve el envío
        $metodo = new \ReflectionMethod(\App\Console\Commands\DespacharWhatsapp::class, 'despachar');
        DB::connection('eco')->table('envios_whatsapp')->update(['payload' => '{}']);
        $metodo->invoke(app(\App\Console\Commands\DespacharWhatsapp::class), $fila->id);
        $this->assertSame('fallido', EnvioWhatsapp::first()->status);
        $this->getJson('/api/saldo')->assertJsonPath('data.whatsapp.saldo_comprado', 100);
    }

    private function plantilla(): array
    {
        return ['nombre' => 'factura', 'content_sid' => 'HX123', 'variables' => '{}', 'activo' => 1];
    }

    public function test_si_el_correo_no_sale_se_devuelve_una_sola_vez(): void
    {
        $this->general('email', 1, true);
        $this->recarga()->assertCreated();
        $this->correo();
        $this->correo();

        foreach (EnvioEmail::all() as $envio) {
            $job = new SendSingleEmail('ERP', $envio->email, 'a', 'b', 'c', $envio->id, $this->empresa->id);
            $job->failed(new \Exception('smtp caído'));
            $job->failed(new \Exception('smtp caído'));
        }

        $this->getJson('/api/saldo')->assertJsonPath('data.email.usados_mes', 0)->assertJsonPath('data.email.saldo_comprado', 100);
    }

    public function test_lo_que_ya_salio_no_se_devuelve(): void
    {
        $this->general('email', 5, true);
        $this->correo();
        $envio = EnvioEmail::first();
        $envio->update(['status' => EnvioEmail::STATUS_ENTREGADO]);
        (new SendSingleEmail('ERP', $envio->email, 'a', 'b', 'c', $envio->id))->failed(new \Exception('tarde'));

        $this->getJson('/api/saldo')->assertJsonPath('data.email.usados_mes', 1);
    }

    public function test_los_gratis_vuelven_con_el_mes_de_colombia_y_lo_comprado_se_conserva(): void
    {
        $this->general('email', 1, true);
        // 31 de enero, 11 p. m. en Colombia: en UTC ya es febrero
        $this->travelTo(now()->parse('2027-02-01 04:00:00 UTC'));
        $this->recarga(['cantidad' => 5]);
        $this->correo();
        $this->correo();
        $this->assertSame('2027-01', EnvioSaldo::where('user_id', $this->empresa->id)->value('periodo'));

        $this->travelTo(now()->parse('2027-02-01 05:00:00 UTC'));
        $this->getJson('/api/saldo')->assertJsonPath('data.email.disponibles', 5);
        // Devolver un gratis de enero no regala uno en febrero
        app(SaldoService::class)->devolver('email', EnvioEmail::min('id'));
        $this->getJson('/api/saldo')->assertJsonPath('data.email.usados_mes', 0);
        $this->correo()->assertStatus(202);
        $this->assertSame('gratis', EnvioEmail::latest('id')->value('cupo_origen'));
    }

    public function test_los_paquetes_vencen_y_se_gasta_primero_el_que_vence_antes(): void
    {
        $this->general('email', 0, true);
        // 10 p. m. en Colombia: el día cuenta allá, no en UTC
        $this->travelTo(now()->parse('2027-03-02 03:00:00 UTC'));
        $this->recarga(['cantidad' => 2, 'referencia' => 'sin-vencer']);
        $this->recarga(['cantidad' => 3, 'referencia' => 'larga', 'dias' => 60]);
        $this->recarga(['cantidad' => 2, 'referencia' => 'corta', 'dias' => 30])
            ->assertJsonPath('data.email.saldo_comprado', 7)
            ->assertJsonPath('data.email.paquetes.0', ['cantidad' => 2, 'disponibles' => 2, 'vence' => '2027-03-31'])
            ->assertJsonPath('data.email.paquetes.2.vence', null);

        $this->correo()->assertStatus(202);
        $corta = EnvioRecarga::where('referencia', 'corta')->first();
        $this->assertSame(1, $corta->disponibles);
        $this->getJson('/api/saldo')->assertJsonPath('data.email.comprados_mes', 1);

        // Última hora del 31 de marzo en Colombia: todavía sirve
        $this->travelTo(now()->parse('2027-04-01 04:59:00 UTC'));
        $this->getJson('/api/saldo')->assertJsonPath('data.email.disponibles', 6);
        $this->travelTo(now()->parse('2027-04-01 05:00:00 UTC'));
        $this->getJson('/api/saldo')->assertJsonPath('data.email.disponibles', 5);

        // Devolver un envío de un paquete vencido no regala saldo en otro
        app(SaldoService::class)->devolver('email', EnvioEmail::first()->id);
        $this->assertSame(2, $corta->fresh()->disponibles);
        $this->getJson('/api/saldo')->assertJsonPath('data.email.disponibles', 5);

        for ($i = 0; $i < 5; $i++) {
            $this->correo()->assertStatus(202);
        }
        $this->correo()->assertStatus(402);
        $this->assertSame([2, 0, 0], EnvioRecarga::orderByRaw("FIELD(referencia, 'corta', 'larga', 'sin-vencer')")->pluck('disponibles')->all());
        $this->recarga(['referencia' => 'x', 'dias' => 0])->assertStatus(422);
    }

    public function test_credencial_propia_no_gasta_y_la_copia_de_eco_si(): void
    {
        $this->general('email', 0, true);
        $creds = ['host' => 'smtp.empresa.co', 'port' => 587, 'username' => 'u', 'password' => 'p'];
        CredencialEnvio::create([
            'user_id' => $this->empresa->id, 'tipo' => 'email', 'proveedor' => 'smtp',
            'activo' => true, 'es_predeterminado' => true, 'credenciales' => $creds,
        ]);
        $this->correo()->assertStatus(402);

        $this->postJson('/api/credenciales', ['tipo' => 'email', 'proveedor' => 'smtp', 'credenciales' => $creds])->assertCreated();
        $this->correo()->assertStatus(202)->assertJsonPath('credenciales_usadas', 'propias');
        $this->assertSame(['propio'], $this->origenes());
    }

    public function test_la_recarga_exige_la_clave_y_no_se_suma_dos_veces(): void
    {
        $this->recarga([], [])->assertForbidden();
        $this->recarga([], ['X-Eco-Saldos' => 'otra'])->assertForbidden();
        $this->putJson('/api/admin/cupos', ['user_id' => $this->empresa->id, 'tipo' => 'email', 'sin_limite' => true])->assertForbidden();
        config(['services.saldos.clave' => null]);
        $this->recarga()->assertForbidden();
        config(['services.saldos.clave' => self::CLAVE['X-Eco-Saldos']]);

        $this->recarga()->assertCreated()->assertJsonPath('duplicada', false);
        $this->recarga()->assertOk()->assertJsonPath('duplicada', true)->assertJsonPath('data.email.saldo_comprado', 100);
        $this->recarga(['cantidad' => 1000])->assertStatus(409);
        $this->recarga(['user_id' => 999999, 'referencia' => 'x'])->assertStatus(422);
        $this->recarga(['cantidad' => -5, 'referencia' => 'x'])->assertStatus(422);
        $this->assertSame(1, EnvioRecarga::count());
    }

    public function test_cupo_distinto_por_empresa(): void
    {
        $this->general('email', 0, true);
        $cupo = fn (array $c) => $this->putJson('/api/admin/cupos', $c + ['user_id' => $this->empresa->id, 'tipo' => 'email'], self::CLAVE);

        $cupo(['gratis_por_mes' => 1])->assertOk();
        $this->correo()->assertStatus(202);
        $this->correo()->assertStatus(402);
        $cupo(['sin_limite' => true])->assertOk()->assertJsonPath('data.email.gratis_por_mes', 1);
        $this->correo()->assertStatus(202);
        $cupo(['sin_limite' => false, 'gratis_por_mes' => null])->assertOk()->assertJsonPath('data.email.gratis_por_mes', 0);
        $this->correo()->assertStatus(402);
        $cupo([])->assertStatus(422);
    }

    public function test_busca_la_cuenta_por_correo_o_numero_con_su_saldo(): void
    {
        $this->getJson('/api/admin/cuentas?email=' . urlencode($this->empresa->email))->assertForbidden();

        $this->putJson('/api/admin/cupos', ['user_id' => $this->empresa->id, 'tipo' => 'whatsapp', 'gratis_por_mes' => 300], self::CLAVE)->assertOk();

        $this->getJson('/api/admin/cuentas?email=' . urlencode($this->empresa->email), self::CLAVE)->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.cuenta', $this->empresa->id)
            ->assertJsonPath('data.0.whatsapp.gratis_por_mes', 300)
            ->assertJsonPath('data.0.whatsapp.cupo_propio', true)
            ->assertJsonPath('data.0.email.cupo_propio', false);

        $this->getJson('/api/admin/cuentas?user_id=' . $this->empresa->id, self::CLAVE)->assertOk()->assertJsonPath('data.0.correo', $this->empresa->email);
        $this->getJson('/api/admin/cuentas?email=nadie@test.co', self::CLAVE)->assertOk()->assertJsonCount(0, 'data');
        $this->getJson('/api/admin/cuentas', self::CLAVE)->assertStatus(422);
    }

    public function test_si_falla_el_saldo_el_envio_sale_sin_contar(): void
    {
        \Illuminate\Support\Facades\Log::shouldReceive('critical')->once()->andThrow(new \Exception('Discord caído'));
        $envio = app(SaldoService::class)->registrar($this->empresa->id, 'email', function (array $cupo) {
            if ($cupo) {
                throw new \Illuminate\Database\QueryException('eco', 'insert', [], new \Exception('falta la columna'));
            }

            return EnvioEmail::create(['user_id' => $this->empresa->id, 'email' => 'a@b.co']);
        });

        $this->assertNull($envio->cupo_origen);
        $this->getJson('/api/saldo')->assertJsonPath('data.email.usados_mes', 0);
    }

    public function test_comando(): void
    {
        $this->artisan('eco:saldos', ['--tipo' => 'email', '--bloquear' => 'si'])->assertFailed();
        $this->artisan('eco:saldos', ['--tipo' => 'email', '--gratis' => '50', '--bloquear' => 'si'])->assertSuccessful();
        $this->assertTrue(ConfiguracionEnvio::porTipo('email')->first()->bloquear_sin_saldo);
        $this->artisan('eco:saldos', ['--tipo' => 'email', '--cuenta' => $this->empresa->id, '--gratis' => '7'])->assertSuccessful();
        $this->getJson('/api/saldo')->assertJsonPath('data.email.gratis_por_mes', 7);
        $this->artisan('eco:saldos', ['--tipo' => 'email', '--cuenta' => $this->empresa->id, '--gratis' => 'general'])->assertSuccessful();
        $this->getJson('/api/saldo')->assertJsonPath('data.email.gratis_por_mes', 50);
        $this->artisan('eco:saldos', ['--tipo' => 'sms'])->assertFailed();
        $this->correo();
        $this->artisan('eco:saldos')->expectsOutputToContain('1 de email')->assertSuccessful();
        $this->artisan('eco:saldos')->expectsOutputToContain('sin límite')->assertSuccessful();
    }
}
