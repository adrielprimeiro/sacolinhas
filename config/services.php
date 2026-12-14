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
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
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
	
	'twilio' => [
		'account_sid'    => env('TWILIO_ACCOUNT_SID'),
		'auth_token'     => env('TWILIO_AUTH_TOKEN'),
		'whatsapp_from'  => env('TWILIO_WHATSAPP_FROM'),
		'voice_from'     => env('TWILIO_VOICE_FROM'),
		'webhook_token'  => env('TWILIO_WEBHOOK_TOKEN'),
		'order_template' => env('TWILIO_WHATSAPP_ORDER_TEMPLATE_SID'),
		'initial_template' => env('TWILIO_WHATSAPP_TEMPLATE_INICIAL_SID'),
		'portal_template' => env('TWILIO_WHATSAPP_PORTAL_TEMPLATE_SID', 'HX683ab296fb0256860ac186db30c9462c'),
	],	

    'whatsapp_cloud' => [
        'api_version'      => env('META_WA_API_VERSION', 'v21.0'),
        'phone_number_id'  => env('META_WA_PHONE_NUMBER_ID'),
        'waba_id'          => env('META_WA_WABA_ID'),
        'access_token'     => env('META_WA_ACCESS_TOKEN'),
        'verify_token'     => env('META_WA_VERIFY_TOKEN', 'minhamania_wa_cloud_2026'),
        'app_secret'       => env('META_WA_APP_SECRET'),
        'closing_template' => env('META_WA_CLOSING_TEMPLATE', 'fechamento_live_resumo'),
        'closing_lang'     => env('META_WA_CLOSING_LANG', 'pt_BR'),
        'supervisor_phone' => env('META_WA_SUPERVISOR_PHONE', '+5548984136870'),
        'alert_template'       => env('META_WA_ALERT_TEMPLATE', 'alerta_atendimento_equipe'),
        'ntfy_topic'                => env('META_WA_NTFY_TOPIC', ''),
        'supervisor_alerts_enabled' => filter_var(env('META_WA_SUPERVISOR_ALERTS_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'samira_admin_id'           => (int) env('META_WA_SAMIRA_ADMIN_ID', 227),
        'include_portal_links'      => filter_var(env('META_WA_INCLUDE_PORTAL_LINKS', false), FILTER_VALIDATE_BOOLEAN),
        'followup_24h_enabled'      => filter_var(env('META_WA_FOLLOWUP_24H_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'reminder_template'         => env('META_WA_REMINDER_TEMPLATE', 'lembrete_resumo_live'),
        'bag_30d_reminders_enabled' => filter_var(env('META_WA_BAG_30D_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
        'bag_reminder_template'     => env('META_WA_BAG_REMINDER_TEMPLATE', 'aviso_sacolinha_prazo'),
        'order_shipped_enabled'     => filter_var(env('META_WA_ORDER_SHIPPED_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
        'order_shipped_template'    => env('META_WA_ORDER_SHIPPED_TEMPLATE', 'pedido_enviado_rastreio'),
        'sacolinha_size_upsell_enabled' => filter_var(env('META_WA_SACOLINHA_UPSELL_ENABLED', true), FILTER_VALIDATE_BOOLEAN),
    ],
	
	'gemini' => [
        'api_key' => env('GEMINI_API_KEY'),
	    'paid_api_key' => env('GEMINI_PAID_API_KEY'),
        'model' => 'gemini-3.1-flash-image-preview',
	],

    'groq' => [
        'api_key' => env('GROQ_API_KEY'),
    ],

    'openrouter' => [
        'api_key' => env('OPENROUTER_API_KEY'),
    ],

    'mercadopago' => [
        'access_token' => env('MERCADOPAGO_ACCESS_TOKEN'),
        'public_key' => env('MERCADOPAGO_PUBLIC_KEY'),
    ],

    'banco_inter' => [
        'client_id'     => env('BANCO_INTER_CLIENT_ID'),
        'client_secret' => env('BANCO_INTER_CLIENT_SECRET'),
        'cert_path'     => env('BANCO_INTER_CERT_PATH', 'certs/inter.crt'),
        'key_path'      => env('BANCO_INTER_KEY_PATH', 'certs/inter.key'),
        'sandbox'       => env('BANCO_INTER_SANDBOX', false),
        'chave_pix'     => env('BANCO_INTER_PIX_KEY', 'mania@maniademelissa.com'),
    ],

    'youtube' => [
        'client_id'     => env('YOUTUBE_CLIENT_ID'),
        'client_secret' => env('YOUTUBE_CLIENT_SECRET'),
        'redirect_uri'  => env('YOUTUBE_REDIRECT_URI', 'https://minhamania.net/admin/youtube/callback'),
    ],

    'tiktok' => [
        'client_key'    => env('TIKTOK_CLIENT_KEY'),
        'client_secret' => env('TIKTOK_CLIENT_SECRET'),
        'redirect_uri'  => env('TIKTOK_REDIRECT_URI', 'https://minhamania.net/admin/tiktok/callback'),
    ],

    'instagram' => [
        'app_id'        => env('INSTAGRAM_APP_ID'),
        'app_secret'    => env('INSTAGRAM_APP_SECRET'),
        'redirect_uri'  => env('INSTAGRAM_REDIRECT_URI', 'https://minhamania.net/admin/instagram/callback'),
    ],

    'analytics' => [
        'ga4_id'        => env('GA4_MEASUREMENT_ID'),
        'meta_pixel_id' => env('META_PIXEL_ID'),
    ],

    'store' => [
        'whatsapp_contact' => env('STORE_WHATSAPP_CONTACT', ''),
    ],
];
