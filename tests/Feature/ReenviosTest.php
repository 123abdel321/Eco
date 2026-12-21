<?php

namespace Tests\Feature;

use App\Jobs\SendSingleEmail;
use App\Jobs\SendSingleWhatsapp;
use App\Models\Sistema\ConfiguracionEnvio;
use App\Models\Sistema\EnvioEmail;
use App\Models\Sistema\EnvioWhatsapp;
use App\Models\User;
use App\Models\WhatsappTemplate;
use App\Services\ContenidoEnvioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ReenviosTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['clientes', 'eco'];

    private User $empresa;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake();
        Storage::fake('local');
        $this->empresa = User::factory()->create();
        Sanctum::actingAs($this->empresa);
        ConfiguracionEnvio::query()->update(['gratis_por_mes' => null, 'bloquear_sin_saldo' => false]);
    }

    private function correo(string $email = 'cliente@test.co'): EnvioEmail
    {
        $this->postJson('/api/email/send', [
            'aplicacion' => 'ERP', 'email' => $email, 'asunto' => 'Factura FV-1', 'html' => '<p>Hola</p>',
            'archivos' => [['contenido' => base64_encode('pdf'), 'nombre' => 'fv-1.pdf']],
            'filter_metadata' => ['id_nit' => 7, 'nombre_completo' => 'Ana'],
        ])->assertStatus(202);

        return EnvioEmail::latest('id')->first();
    }

    private function fallar(EnvioEmail|EnvioWhatsapp $envio): void
    {
        $envio->forceFill(['status' => 'fallido'])->save();
    }

    public function test_guarda_el_contenido_cifrado_al_enviar(): void
    {
        $envio = $this->correo();

        $this->assertNotNull($envio->contenido_hasta);
        $this->assertTrue($envio->contenido_hasta->between(now()->addDays(29), now()->addDays(31)));

        $guardado = Storage::disk('local')->get("reenvios/email/{$envio->id}.enc");
        $this->assertStringNotContainsString('Factura FV-1', $guardado, 'El contenido debe quedar cifrado');
        $this->assertSame('Factura FV-1', app(ContenidoEnvioService::class)->leer('email', $envio)['asunto']);
    }

    public function test_reenvia_un_correo_fallido_con_el_mismo_contenido(): void
    {
        $original = $this->correo();
        $this->fallar($original);
        Queue::fake();

        $this->postJson("/api/email/{$original->id}/reenviar")->assertStatus(202);

        $nuevo = EnvioEmail::latest('id')->first();
        $this->assertSame($original->id, $nuevo->reenvio_de);
        $this->assertSame('cliente@test.co', $nuevo->email);
        $this->assertSame(['id_nit' => 7, 'nombre_completo' => 'Ana'], $nuevo->filter_metadata);
        $this->assertSame($nuevo->id, $original->fresh()->reenviado_a);
        $this->assertNotNull($nuevo->contenido_hasta, 'El reenvío también se puede reenviar');

        Queue::assertPushed(SendSingleEmail::class, fn ($job) => $job->envioEmailId === $nuevo->id
            && $job->asunto === 'Factura FV-1'
            && $job->archivos[0]['nombre'] === 'fv-1.pdf');
    }

    public function test_reenvia_a_otro_correo_y_no_permite_reenviar_dos_veces(): void
    {
        $original = $this->correo('malo@test');
        $this->fallar($original);

        $this->postJson("/api/email/{$original->id}/reenviar", ['destino' => 'no-es-correo'])->assertStatus(422);
        $this->postJson("/api/email/{$original->id}/reenviar", ['destino' => 'bueno@test.co'])->assertStatus(202);
        $this->assertSame('bueno@test.co', EnvioEmail::latest('id')->first()->email);

        $this->postJson("/api/email/{$original->id}/reenviar")->assertStatus(422)->assertJsonPath('message', fn ($m) => str_contains($m, 'Ya se reenvió'));
        $this->assertSame(2, EnvioEmail::count());
    }

    public function test_no_reenvia_lo_que_salio_bien_ni_lo_de_otra_empresa(): void
    {
        $envio = $this->correo();
        $envio->forceFill(['status' => 'entregado'])->save();
        $this->postJson("/api/email/{$envio->id}/reenviar")->assertStatus(422);

        $ajeno = $this->correo();
        $this->fallar($ajeno);
        $ajeno->forceFill(['user_id' => $this->empresa->id + 999])->save();
        $this->postJson("/api/email/{$ajeno->id}/reenviar")->assertStatus(404);
    }

    public function test_sin_contenido_guardado_explica_que_se_envie_desde_el_documento(): void
    {
        $envio = $this->correo();
        $this->fallar($envio);
        $envio->forceFill(['contenido_hasta' => now()->subDay()])->save();

        $this->postJson("/api/email/{$envio->id}/reenviar")->assertStatus(422)
            ->assertJsonPath('message', fn ($m) => str_contains($m, 'ya no está guardado'));
    }

    public function test_el_atascado_se_retira_y_su_job_ya_no_sale(): void
    {
        $original = $this->correo();
        DB::connection('eco')->table('envios_email')->where('id', $original->id)->update(['created_at' => now()->subHours(2)]);

        $this->postJson("/api/email/{$original->id}/reenviar")->assertStatus(202);

        $original->refresh();
        $this->assertSame('fallido', $original->status);
        $this->assertNull($original->cupo_origen, 'Se devuelve el saldo del que no salió');

        // El job del original, si aún estaba en la cola, termina sin enviar
        $job = new SendSingleEmail('ERP', $original->email, 'Factura', 'Portafolio ERP', '<p>Hola</p>', $original->id, $this->empresa->id);
        $job->handle();
        $this->assertSame('fallido', $original->fresh()->status);
    }

    public function test_filtro_no_enviados_y_resumen(): void
    {
        $fallido = $this->correo();
        $this->fallar($fallido);
        $atascado = $this->correo();
        DB::connection('eco')->table('envios_email')->where('id', $atascado->id)->update(['created_at' => now()->subHours(2)]);
        $reciente = $this->correo();
        $entregado = $this->correo();
        $entregado->forceFill(['status' => 'entregado'])->save();

        $hoy = ['fecha_desde' => now()->subDay()->toDateString(), 'fecha_hasta' => now()->toDateString()];

        $lista = $this->getJson('/api/email/list?' . http_build_query($hoy + ['estado' => 'no_enviados']))->assertOk();
        $this->assertEqualsCanonicalizing([$fallido->id, $atascado->id], collect($lista->json('data'))->pluck('id')->all());
        $this->assertTrue(collect($lista->json('data'))->every(fn ($fila) => $fila['reenvio']['reenviable']));

        $this->getJson('/api/email/resumen?' . http_build_query($hoy))->assertOk()
            ->assertJsonPath('data.total', 4)
            ->assertJsonPath('data.entregados', 1)
            ->assertJsonPath('data.en_camino', 1)
            ->assertJsonPath('data.no_enviados', 2);

        // Cada cifra del resumen filtra la lista
        $ids = fn (string $estado) => collect($this->getJson('/api/email/list?' . http_build_query($hoy + ['estado' => $estado]))->json('data'))->pluck('id')->all();
        $this->assertSame([$entregado->id], $ids('entregados'));
        $this->assertSame([$reciente->id], $ids('en_camino'));

        // Al reenviar el fallido sale de "no enviados"
        $this->postJson("/api/email/{$fallido->id}/reenviar")->assertStatus(202);
        $this->getJson('/api/email/resumen?' . http_build_query($hoy))->assertJsonPath('data.no_enviados', 1);
        $this->assertNotContains($reciente->id, collect($this->getJson('/api/email/list?' . http_build_query($hoy + ['estado' => 'no_enviados']))->json('data'))->pluck('id'));
    }

    public function test_reenviar_varios_se_detiene_sin_saldo(): void
    {
        $a = $this->correo();
        $b = $this->correo();
        $this->fallar($a);
        $this->fallar($b);
        ConfiguracionEnvio::porTipo('email')->update(['gratis_por_mes' => 2, 'bloquear_sin_saldo' => true]);

        $respuesta = $this->postJson('/api/email/reenviar', ['ids' => [$a->id, $b->id]])->assertStatus(422);
        $respuesta->assertJsonPath('sin_saldo', true)->assertJsonPath('reenviados', 0);
        $this->assertNull($a->fresh()->reenviado_a, 'Sin saldo no se toca el original');
    }

    public function test_reenvia_whatsapp_aunque_el_despachador_haya_borrado_el_payload(): void
    {
        (new WhatsappTemplate())->forceFill(['nombre' => 'factura', 'content_sid' => 'HX123', 'variables' => '{}', 'activo' => 1])->save();
        $this->postJson('/api/whatsapp/send', ['phone' => '573001112233', 'plantilla' => 'factura', 'parameters' => ['1' => 'Ana']])->assertStatus(202);

        $original = EnvioWhatsapp::latest('id')->first();
        DB::connection('eco')->table('envios_whatsapp')->where('id', $original->id)->update(['payload' => null, 'status' => 'fallido']);

        $this->postJson("/api/whatsapp/{$original->id}/reenviar", ['destino' => '300 999 8877'])->assertStatus(202);

        $nuevo = DB::connection('eco')->table('envios_whatsapp')->latest('id')->first();
        $this->assertSame('573009998877', $nuevo->phone);
        $this->assertSame('en_cola', $nuevo->status);
        $this->assertSame(['1' => 'Ana'], json_decode($nuevo->payload, true)['parameters'], 'El despachador lo toma con el payload');
    }

    public function test_el_job_de_whatsapp_reemplazado_no_sale(): void
    {
        $envio = EnvioWhatsapp::create(['user_id' => $this->empresa->id, 'phone' => '573001112233', 'status' => 'fallido', 'reenviado_a' => 99]);

        (new SendSingleWhatsapp('573001112233', 'HX123', [], null, $envio->id, $this->empresa->id))->handle();

        $this->assertNull($envio->fresh()->message_id);
    }

    public function test_purga_el_contenido_vencido(): void
    {
        $viejo = $this->correo();
        $nuevo = $this->correo();
        $viejo->forceFill(['contenido_hasta' => now()->subMinute()])->save();

        $this->artisan('envios:purgar-contenido')->assertSuccessful();

        Storage::disk('local')->assertMissing("reenvios/email/{$viejo->id}.enc");
        Storage::disk('local')->assertExists("reenvios/email/{$nuevo->id}.enc");
        $this->assertNull($viejo->fresh()->contenido_hasta);
    }
}
