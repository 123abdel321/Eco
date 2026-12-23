<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'mailgun' => [
        'domain' => env('MAILGUN_DOMAIN'),
        'secret' => env('MAILGUN_SECRET'),
        'endpoint' => env('MAILGUN_ENDPOINT', 'api.mailgun.net'),
        'scheme' => 'https',
    ],

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
        // Eventos de los correos (entregado, abierto, rebote...): llegan por SNS a /api/email/webhook/ses
        'sns_topic_arn' => env('SES_SNS_TOPIC_ARN'),
        'validate_webhook' => env('SES_VALIDATE_WEBHOOK', true),
        // Conjunto de configuración con destino SNS (Delivery, Open, Click, Bounce...). Por SMTP, SES solo
        // publica eventos y rastrea aperturas/clics si el correo lo nombra o la identidad lo tiene por defecto
        'configuration_set' => env('SES_CONFIGURATION_SET'),
    ],

    'twilio' => [
        'account_sid' => env('TWILIO_ACCOUNT_SID'),
        'auth_token' => env('TWILIO_AUTH_TOKEN'),
        'whatsapp_from' => env('TWILIO_WHATSAPP_FROM'),
        'sms_from' => env('TWILIO_SMS_FROM'),
    ],

    // Clave que deben enviar Portafolio ERP y Máximo PH para crear cuentas
    'registro' => [
        'clave' => env('REGISTRO_CLAVE'),
    ],

    // Clave que debe enviar Portafolio ERP para sumar paquetes y cambiar cupos
    'saldos' => [
        'clave' => env('SALDOS_CLAVE'),
    ],

    // Webhook de eventos de SendGrid (entregado, abierto, rebotado...). Sin la clave pública,
    // Eco rechaza todos los eventos y los correos se quedan en "enviado".
    // SendGrid > Settings > Mail Settings > Event Webhook > Signature Verification
    'sendgrid' => [
        'webhook_public_key' => env('SENDGRID_WEBHOOK_PUBLIC_KEY'),
        // Apagada: SendGrid reintenta lotes sin firma y se perdían los estados. El webhook solo actualiza
        // envíos cuyo id completo y correo coinciden. Para exigir la firma: SENDGRID_VALIDATE_WEBHOOK=true
        'validate_webhook' => env('SENDGRID_VALIDATE_WEBHOOK', false),
    ],

];
