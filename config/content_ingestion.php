<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Idiomas soportados en la API de ingesta
    |--------------------------------------------------------------------------
    |
    | Desde Chipiona soporta español (idioma principal y fallback) e inglés.
    |
    */
    'default_locale' => 'es',
    'available_locales' => ['es', 'en'],

    /*
    |--------------------------------------------------------------------------
    | Política para categorías desconocidas al ingerir contenidos
    |--------------------------------------------------------------------------
    |
    | Valores permitidos:
    | - 'create': crea automáticamente la categoría activa si no existe.
    | - 'ignore': ignora nombres/slugs que no existan previamente en BD.
    |
    */
    'unknown_categories' => env('CONTENT_INGESTION_UNKNOWN_CATEGORIES', 'create'),

    /*
    |--------------------------------------------------------------------------
    | Rate limiting por IP (pre-autenticación) y por token Sanctum (peticiones por minuto)
    |--------------------------------------------------------------------------
    */
    'ip_rate_limit' => (int) env('RATE_LIMIT_CONTENT_INGESTION_IP', 120),
    'rate_limit' => (int) env('RATE_LIMIT_CONTENT_INGESTION', 60),
    'media_rate_limit' => (int) env('RATE_LIMIT_CONTENT_INGESTION_MEDIA', 30),

    /*
    |--------------------------------------------------------------------------
    | Límites y rutas de subida multimedia (WebP obligatorio)
    |--------------------------------------------------------------------------
    */
    'media' => [
        'disk' => 'public',
        'max_file_size_kb' => (int) env('CONTENT_INGESTION_MEDIA_MAX_KB', 10240),
        'max_pixels' => (int) env('CONTENT_INGESTION_MEDIA_MAX_PIXELS', 25_000_000),
        'webp_quality' => (int) env('CONTENT_INGESTION_WEBP_QUALITY', 84),
        'allowed_directories' => [
            'pages',
            'news',
            'posts',
            'content/inline',
        ],
        'default_directory' => 'content/inline',
    ],

    /*
    |--------------------------------------------------------------------------
    | Slugs reservados que no pueden utilizarse al crear contenidos vía API
    |--------------------------------------------------------------------------
    */
    'reserved_slugs' => [
        'collections',
        'media',
        'create',
        'edit',
        'search',
        'explore',
        'explorar',
    ],
];
