<?php

namespace Tests\Feature;

use App\Models\CredencialEnvio;
use App\Models\Sistema\EnvioEmail;
use App\Models\Sistema\EnvioEmailDetalle;
use App\Models\User;
use App\Services\SnsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CorreoSesTest extends TestCase
{
    use RefreshDatabase;

    protected $connectionsToTransact = ['clientes', 'eco'];

    private const TOPICO = 'arn:aws:sns:us-east-1:123456789012:eco-eventos';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.ses.sns_topic_arn' => self::TOPICO, 'services.ses.validate_webhook' => false]);
    }

    private function maestra(): User
    {
        return User::find(CredencialEnvio::MAESTRA) ?? User::factory()->create(['id' => CredencialEnvio::MAESTRA]);
    }

    private function credencial(int $userId, string $proveedor, bool $propia, string $host): CredencialEnvio
    {
        return CredencialEnvio::create([
            'user_id' => $userId, 'tipo' => 'email', 'proveedor' => $proveedor, 'propia' => $propia,
            'activo' => true, 'es_predeterminado' => true,
            'credenciales' => ['host' => $host, 'port' => 587, 'username' => 'u', 'password' => 'p'],
        ]);
    }

    private function envio(string $messageId = '0100018f-ses-id-000000'): EnvioEmail
    {
        return EnvioEmail::create(['user_id' => $this->maestra()->id, 'email' => 'cliente@test.co', 'status' => 'enviado', 'message_id' => $messageId]);
    }

    private function sns(array $evento, array $cambios = []): array
    {
        return $cambios + [
            'Type' => 'Notification',
            'MessageId' => 'sns-1',
            'TopicArn' => self::TOPICO,
            'Message' => json_encode($evento),
            'Timestamp' => '2026-12-21T15:00:00.000Z',
            'SignatureVersion' => '1',
        ];
    }

    private function webhook(array $mensaje)
    {
        // SNS manda el JSON como text/plain
        return $this->call('POST', '/api/email/webhook/ses', [], [], [], ['CONTENT_TYPE' => 'text/plain'], json_encode($mensaje));
    }

    public function test_la_copia_de_eco_envia_con_la_maestra_vigente_y_la_propia_con_la_suya(): void
    {
        $maestra = $this->maestra();
        $this->credencial($maestra->id, 'sendgrid', true, 'smtp.sendgrid.net');
        $copia = User::factory()->create();
        $this->credencial($copia->id, 'sendgrid', false, 'smtp.sendgrid.net');
        $propia = User::factory()->create();
        $this->credencial($propia->id, 'smtp', true, 'smtp.empresa.co');

        // La maestra pasa a SES: la copia la sigue sin tocarla, la propia no cambia
        $ses = $this->credencial($maestra->id, 'ses', true, 'email-smtp.us-east-1.amazonaws.com');
        $ses->marcarComoPredeterminada();

        $this->assertSame($ses->id, CredencialEnvio::paraEnviar($copia->id, 'email')->id);
        $this->assertSame('smtp.empresa.co', CredencialEnvio::paraEnviar($propia->id, 'email')->credenciales_desencriptadas['host']);
        $this->assertNull(CredencialEnvio::paraEnviar(User::factory()->create()->id, 'email'), 'Sin credencial: usa el .env');
    }

    public function test_entregado_y_abierto_avanzan_el_estado(): void
    {
        $envio = $this->envio();

        $this->webhook($this->sns(['eventType' => 'Delivery', 'mail' => ['messageId' => $envio->message_id, 'destination' => ['cliente@test.co']], 'delivery' => ['timestamp' => '2026-12-21T15:00:01.000Z']]))->assertOk();
        $this->assertSame('entregado', $envio->fresh()->status);

        $this->webhook($this->sns(['eventType' => 'Open', 'mail' => ['messageId' => $envio->message_id], 'open' => ['timestamp' => '2026-12-21T15:05:00.000Z']]))->assertOk();
        $this->assertSame('leido', $envio->fresh()->status);

        // Un "Send" tardÃ­o no lo devuelve a enviado
        $this->webhook($this->sns(['eventType' => 'Send', 'mail' => ['messageId' => $envio->message_id]]))->assertOk();
        $this->assertSame('leido', $envio->fresh()->status);

        $this->assertSame(['delivered', 'open', 'processed'], EnvioEmailDetalle::where('id_email', $envio->id)->orderBy('id')->pluck('event')->all());
        $this->assertSame(strtotime('2026-12-21T15:00:01Z'), (int) EnvioEmailDetalle::where('event', 'delivered')->value('timestamp'));
    }

    public function test_el_rebote_marca_fallido_con_el_motivo(): void
    {
        $envio = $this->envio();
        $envio->forceFill(['status' => 'entregado'])->save();

        $this->webhook($this->sns([
            'eventType' => 'Bounce',
            'mail' => ['messageId' => $envio->message_id],
            'bounce' => [
                'bounceType' => 'Permanent', 'bounceSubType' => 'General', 'timestamp' => '2026-12-21T15:00:02.000Z',
                'bouncedRecipients' => [['emailAddress' => 'cliente@test.co', 'diagnosticCode' => 'smtp; 550 5.1.1 user unknown']],
            ],
        ]))->assertOk();

        $this->assertSame('fallido', $envio->fresh()->status);
        $detalle = EnvioEmailDetalle::where('id_email', $envio->id)->first();
        $this->assertSame('bounce', $detalle->event);
        $this->assertSame('Permanent General', $detalle->error_code);
        $this->assertSame('smtp; 550 5.1.1 user unknown', $detalle->error_message);
    }

    public function test_rechaza_otro_topico_e_ignora_correos_desconocidos(): void
    {
        $this->webhook($this->sns(['eventType' => 'Delivery', 'mail' => ['messageId' => 'x']], ['TopicArn' => 'arn:aws:sns:us-east-1:999:otro']))->assertForbidden();

        $this->webhook($this->sns(['eventType' => 'Delivery', 'mail' => ['messageId' => 'no-existe']]))->assertOk();
        $this->assertSame(0, EnvioEmailDetalle::count());
    }

    public function test_sin_topico_configurado_no_acepta_nada_si_se_valida(): void
    {
        config(['services.ses.sns_topic_arn' => null, 'services.ses.validate_webhook' => true]);

        $this->assertFalse(app(SnsService::class)->esValido($this->sns([])));
    }

    public function test_verifica_la_firma_de_sns(): void
    {
        config(['services.ses.validate_webhook' => true]);

        $llave = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        if (!$llave) {
            $this->markTestSkipped('OpenSSL de este PHP no puede generar llaves (falta openssl.cnf).');
        }
        $cert = openssl_csr_sign(openssl_csr_new(['commonName' => 'sns.amazonaws.com'], $llave), null, $llave, 1);
        openssl_x509_export($cert, $pem);

        $certUrl = 'https://sns.us-east-1.amazonaws.com/SimpleNotificationService-abc.pem';
        Http::fake([$certUrl => Http::response($pem)]);

        $mensaje = $this->sns(['eventType' => 'Delivery', 'mail' => ['messageId' => 'x']], ['SigningCertURL' => $certUrl]);
        $texto = '';
        foreach (['Message', 'MessageId', 'Timestamp', 'TopicArn', 'Type'] as $campo) {
            $texto .= "{$campo}\n{$mensaje[$campo]}\n";
        }
        openssl_sign($texto, $firma, $llave, OPENSSL_ALGO_SHA1);
        $mensaje['Signature'] = base64_encode($firma);

        $sns = app(SnsService::class);
        $this->assertTrue($sns->esValido($mensaje));
        $this->assertFalse($sns->esValido(['Message' => 'alterado'] + $mensaje), 'Mensaje modificado');
        $this->assertFalse($sns->esValido(['SigningCertURL' => 'https://atacante.com/cert.pem'] + $mensaje), 'Certificado fuera de AWS');
        $this->assertFalse($sns->esValido(['SigningCertURL' => 'https://sns.us-east-1.amazonaws.com.atacante.com/c.pem'] + $mensaje), 'Dominio parecido');
    }

    public function test_confirma_la_suscripcion_solo_en_urls_de_sns(): void
    {
        Http::fake();
        $url = 'https://sns.us-east-1.amazonaws.com/?Action=ConfirmSubscription&Token=t';

        $this->webhook(['Type' => 'SubscriptionConfirmation', 'TopicArn' => self::TOPICO, 'SubscribeURL' => $url, 'Token' => 't'])->assertOk();
        Http::assertSent(fn ($r) => $r->url() === $url);

        $this->webhook(['Type' => 'SubscriptionConfirmation', 'TopicArn' => self::TOPICO, 'SubscribeURL' => 'http://169.254.169.254/latest'])->assertStatus(502);
        Http::assertSentCount(1);
    }

    public function test_si_la_prueba_no_sale_vuelve_al_proveedor_anterior_y_con_solo_prueba(): void
    {
        $maestra = $this->maestra();
        $anterior = $this->credencial($maestra->id, 'twilio', true, 'smtp.sendgrid.net');
        // Puerto cerrado: la prueba falla de inmediato
        $ses = CredencialEnvio::create([
            'user_id' => $maestra->id, 'tipo' => 'email', 'proveedor' => 'ses', 'propia' => true, 'activo' => true, 'es_predeterminado' => false,
            'credenciales' => ['host' => '127.0.0.1', 'port' => 1, 'username' => 'u', 'password' => 'p', 'address' => 'facturas@portafolioerp.com'],
        ]);

        $this->artisan('eco:correo-maestro', ['--con' => 'ses', '--probar' => 'a@b.co'])->assertFailed();
        $this->assertTrue($anterior->fresh()->es_predeterminado, '--con no cambia nada');
        $this->assertFalse($ses->fresh()->es_predeterminado);

        $this->artisan('eco:correo-maestro', ['--usar' => 'ses', '--probar' => 'a@b.co'])
            ->expectsOutputToContain('Se volvió a twilio')
            ->assertFailed();
        $this->assertTrue($anterior->fresh()->es_predeterminado);
        $this->assertFalse($ses->fresh()->es_predeterminado);
    }

    public function test_el_webhook_no_tiene_el_limite_de_60_por_minuto(): void
    {
        for ($i = 0; $i < 65; $i++) {
            $this->webhook($this->sns(['eventType' => 'Open', 'mail' => ['messageId' => 'no-existe']]))->assertOk();
        }
    }
}
