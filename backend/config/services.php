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

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    'face' => [
        'url' => env('FACE_SERVICE_URL', 'http://127.0.0.1:5000'),
        'threshold' => env('FACE_MATCH_THRESHOLD', 0.40),
        // Hanya untuk menolak foto yang jelas orang lain saat enroll. Lebih longgar dari
        // ambang pencocokan di atas — alasannya di FaceController::enroll().
        'enroll_threshold' => env('FACE_ENROLL_THRESHOLD', 0.25),
    ],

    'wa' => [
        // WA Gateway self-hosted milik user: D:\Projects\wa (https://wa.kreasikaryaarjuna.co.id)
        'gateway_url' => env('WA_GATEWAY_URL', 'https://wa.kreasikaryaarjuna.co.id'),
        // API key device yang dibuat di dashboard gateway, dipakai untuk kirim balasan + verifikasi webhook
        'device_api_key' => env('WA_DEVICE_API_KEY'),
        // Nomor device E-Manshurin sendiri: healthcheck mengirim pesan ke dirinya sendiri
        'healthcheck_target' => env('WA_HEALTHCHECK_TARGET', '6282322278296'),
        // Nomor penerima alarm lewat WA, dikirim dari device LAIN: device yang mati tidak bisa mengabari dirinya mati.
        'kabar_admin' => env('WA_KABAR_ADMIN'),
        'kabar_api_key' => env('WA_KABAR_API_KEY'),
    ],

    'telegram' => [
        // Jalur alarm yang tidak ikut mati waktu WA mati. Kosongkan untuk mematikan alarm.
        'bot_token' => env('TELEGRAM_BOT_TOKEN'),
        'chat_id' => env('TELEGRAM_CHAT_ID'),
    ],

    'ocr' => [
        // Pembaca foto halaman buku (backend/ocr/baca_halaman.py): python venv RapidOCR yang sudah ada di server
        'python' => env('OCR_PYTHON', '/opt/ocr-ktp/venv/bin/python3'),
    ],

    'monev' => [
        // Spreadsheet Monev pusat + service account Google yang punya akses tulis
        'sheet_id' => env('MONEV_SHEET_ID'),
        'sa_json' => env('GOOGLE_SA_JSON'),
    ],

];
