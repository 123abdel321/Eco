<?php

namespace Tests\Feature;

use App\Models\CredencialEnvio;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class AccesoApiTest extends TestCase
{
    use RefreshDatabase;

    private const CLAVE = 'clave-de-prueba-con-mas-de-32-caracteres';

    private array $datos = [
        'name' => 'Empresa Nueva',
        'email' => 'nueva@empresa.test',
        'password' => 'ClaveSegura123',
        'password_confirmation' => 'ClaveSegura123',
    ];

    private User $maestra;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.registro.clave' => self::CLAVE]);

        $this->maestra = User::factory()->create(['email' => 'maestra@eco.test', 'password' => Hash::make('secreta')]);
        $this->maestra->forceFill(['id' => 1])->save();
        CredencialEnvio::create([
            'user_id' => 1, 'tipo' => 'email', 'proveedor' => 'smtp', 'activo' => true, 'es_predeterminado' => true,
            'credenciales' => ['host' => 'smtp.test', 'port' => 587, 'username' => 'u', 'password' => 'p'],
        ]);
    }

    private function usar(string $token)
    {
        $this->app['auth']->forgetGuards();
        return $this->withToken($token)->getJson('/api/credenciales');
    }

    public function test_sin_clave_no_se_crea_la_cuenta(): void
    {
        $this->postJson('/api/register', $this->datos)->assertForbidden();
        $this->postJson('/api/register', $this->datos, ['X-Eco-Registro' => 'otra'])->assertForbidden();
        $this->assertSame(1, User::count());
        $this->assertSame(1, CredencialEnvio::count());
    }

    public function test_si_falta_la_clave_en_el_servidor_queda_cerrado(): void
    {
        foreach ([null, '', 'corta'] as $clave) {
            config(['services.registro.clave' => $clave]);
            $this->postJson('/api/register', $this->datos, ['X-Eco-Registro' => (string) $clave])->assertForbidden();
        }
        $this->assertSame(1, User::count());
    }

    public function test_con_la_clave_se_crea_la_cuenta_y_puede_enviar(): void
    {
        $r = $this->postJson('/api/register', $this->datos, ['X-Eco-Registro' => self::CLAVE])
            ->assertOk()->assertJsonStructure(['access_token', 'token_type', 'user' => ['id', 'name', 'email']]);

        $this->assertSame('Bearer', $r['token_type']);
        $this->usar($r['access_token'])->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_el_registro_web_ya_no_existe(): void
    {
        $this->get('/register')->assertNotFound();
        $this->post('/register', $this->datos)->assertNotFound();
        $this->get('/')->assertOk();
        $this->get('/login')->assertOk();
    }

    public function test_el_login_entrega_token_y_no_desconecta_los_anteriores(): void
    {
        $anterior = $this->maestra->createToken('auth_token')->plainTextToken;
        $r = $this->postJson('/api/login', ['email' => 'maestra@eco.test', 'password' => 'secreta'])->assertOk();

        $this->usar($anterior)->assertOk();
        $this->usar($r['access_token'])->assertOk();
    }

    public function test_el_login_frena_la_adivinacion(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'maestra@eco.test', 'password' => 'mala'])->assertUnauthorized();
        }
        $this->postJson('/api/login', ['email' => 'maestra@eco.test', 'password' => 'secreta'])->assertTooManyRequests();
    }

    public function test_listar_y_cerrar_cuentas(): void
    {
        foreach (['envios_email', 'envios_whatsapp'] as $tabla) {
            if (!Schema::connection('eco')->hasTable($tabla)) {
                Schema::connection('eco')->create($tabla, function ($t) {
                    $t->id();
                    $t->unsignedBigInteger('user_id');
                    $t->timestamps();
                });
            }
        }
        $r = $this->postJson('/api/register', $this->datos, ['X-Eco-Registro' => self::CLAVE])->assertOk();
        $id = $r['user']['id'];

        $this->artisan('eco:cuentas')->expectsOutputToContain('nueva@empresa.test')->assertSuccessful();
        $this->artisan('eco:cuentas', ['--cerrar' => 1])->assertFailed();

        $pregunta = "¿Cerrar la cuenta {$id}: Empresa Nueva (nueva@empresa.test)? Dejará de enviar de inmediato.";
        $this->artisan('eco:cuentas', ['--cerrar' => $id])->expectsConfirmation($pregunta, 'no')->assertSuccessful();
        $this->usar($r['access_token'])->assertOk();

        $this->artisan('eco:cuentas', ['--cerrar' => $id])->expectsConfirmation($pregunta, 'yes')->assertSuccessful();
        $this->usar($r['access_token'])->assertUnauthorized();
        $this->postJson('/api/login', ['email' => 'nueva@empresa.test', 'password' => 'ClaveSegura123'])->assertUnauthorized();
        $this->assertSame(1, CredencialEnvio::count());
    }
}
