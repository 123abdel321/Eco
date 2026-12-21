<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Mensajes de Amazon SNS (por ahí llegan los eventos de SES): verifica que de verdad los mandó AWS
 * y confirma la suscripción del tópico.
 */
class SnsService
{
    /** Solo certificados y confirmaciones servidos por SNS (evita que alguien nos haga llamar a otra URL) */
    private const HOST_SNS = '/^sns\.[a-z0-9-]+\.amazonaws\.com(\.cn)?$/';

    private const CAMPOS_NOTIFICACION = ['Message', 'MessageId', 'Subject', 'Timestamp', 'TopicArn', 'Type'];
    private const CAMPOS_SUSCRIPCION = ['Message', 'MessageId', 'SubscribeURL', 'Timestamp', 'Token', 'TopicArn', 'Type'];

    public function esValido(array $mensaje): bool
    {
        $topico = config('services.ses.sns_topic_arn');
        if ($topico && ($mensaje['TopicArn'] ?? null) !== $topico) {
            return false;
        }

        if (!config('services.ses.validate_webhook', true)) {
            return true;
        }

        // Sin tópico configurado cualquiera con una cuenta de AWS podría mandar eventos firmados por SNS
        if (!$topico) {
            return false;
        }

        $algoritmo = match ((string) ($mensaje['SignatureVersion'] ?? '')) {
            '1' => OPENSSL_ALGO_SHA1,
            '2' => OPENSSL_ALGO_SHA256,
            default => null,
        };
        $certUrl = $mensaje['SigningCertURL'] ?? '';
        $firma = base64_decode($mensaje['Signature'] ?? '', true);

        if (!$algoritmo || !$firma || !$this->urlDeSns($certUrl) || !str_ends_with(parse_url($certUrl, PHP_URL_PATH) ?? '', '.pem')) {
            return false;
        }

        $certificado = $this->certificado($certUrl);

        return $certificado && openssl_verify($this->textoFirmado($mensaje), $firma, $certificado, $algoritmo) === 1;
    }

    /** Visita la URL de confirmación que manda SNS al crear la suscripción */
    public function confirmarSuscripcion(array $mensaje): bool
    {
        $url = $mensaje['SubscribeURL'] ?? '';

        return $this->urlDeSns($url) && Http::timeout(10)->get($url)->successful();
    }

    private function textoFirmado(array $mensaje): string
    {
        $campos = ($mensaje['Type'] ?? '') === 'Notification' ? self::CAMPOS_NOTIFICACION : self::CAMPOS_SUSCRIPCION;
        $texto = '';
        foreach ($campos as $campo) {
            if (isset($mensaje[$campo])) {
                $texto .= "{$campo}\n{$mensaje[$campo]}\n";
            }
        }

        return $texto;
    }

    private function urlDeSns(string $url): bool
    {
        $partes = parse_url($url);

        return ($partes['scheme'] ?? '') === 'https' && preg_match(self::HOST_SNS, $partes['host'] ?? '') === 1;
    }

    private function certificado(string $url): ?string
    {
        $clave = 'sns_cert:' . sha1($url);
        if ($pem = Cache::get($clave)) {
            return $pem;
        }

        $respuesta = Http::timeout(10)->get($url);
        $pem = $respuesta->successful() ? $respuesta->body() : '';
        if (!str_contains($pem, 'BEGIN CERTIFICATE')) {
            return null; // No se guarda: el siguiente evento lo vuelve a intentar
        }

        Cache::put($clave, $pem, now()->addDay());

        return $pem;
    }
}
