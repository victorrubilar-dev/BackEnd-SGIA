<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'ocr' => [
        // "textract" (AWS, con respaldo local si falla) o "local" (pdftotext + Tesseract).
        'driver' => env('OCR_DRIVER', 'textract'),
    ],

    'textract' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        // Solo con credenciales temporales (STS / AWS Academy); vencen y hay que renovarlas.
        'token' => env('AWS_SESSION_TOKEN'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
        // En EC2 (deploy-aws/) las credenciales vienen del rol de la instancia y se renuevan solas.
        'instance_role' => (bool) env('TEXTRACT_INSTANCE_ROLE', false),
    ],

    'tesseract' => [
        // Idiomas de Tesseract (paquete tesseract-ocr-spa); "spa+eng" suma inglés.
        'lang' => env('TESSERACT_LANG', 'spa'),
        // Segmentación y umbralizado (docs/plan-pruebas-ocr.md). El parser arma los renglones por
        // posición, así que el modo «texto disperso» (11) sirve y lee más en fotos de teléfono.
        'psm' => env('TESSERACT_PSM', '11'),
        'thresholding' => env('TESSERACT_THRESHOLDING', '2'),
        // Segunda lectura ampliada (GD) de fotos chicas cuando la primera no saca ítems.
        'enlarge' => (bool) env('TESSERACT_ENLARGE', true),
    ],

    'expo' => [
        'url' => env('EXPO_PUSH_URL', 'https://exp.host/--/api/v2/push/send'),
        // Opcional: solo si la cuenta de Expo exige Enhanced Push Security.
        'access_token' => env('EXPO_ACCESS_TOKEN'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
