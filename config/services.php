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

    // 대화 실행 서비스(botstudio-runtime) — 릴리스(공개 스냅샷)를 내부 API 로 보낸다. 주소가 비어 있으면 저장만 하고 보내지 않는다.
    'runtime' => [
        'url' => env('RUNTIME_URL'),
        'secret' => env('INTERNAL_SECRET'),
    ],

    // 언어 모델 — 말로 만들기(관리자 도구)에 쓴다. 키가 없으면 그 기능은 503 으로 쓸 수 없다고 알린다
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'model' => env('LLM_MODEL', 'claude-opus-5-5'),
        'timeout' => (float) env('LLM_DRAFT_TIMEOUT', 90),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
