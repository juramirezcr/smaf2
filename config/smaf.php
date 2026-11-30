<?php

return [
    'version' => trim(file_get_contents(base_path('VERSION'))),
    'admin_email' => env('SMAF_ADMIN_EMAIL'),
    'github_repository' => env('GITHUB_REPOSITORY', 'juramirezcr/smaf2'),
    'siplog' => [
        // Token del servidor PortaOne para POST /api/sip-logs; vacío = deshabilitado.
        'token' => env('SMAF_SIPLOG_TOKEN'),
        // Zona horaria de las fechas escritas en los logs.
        'timezone' => env('SMAF_SIPLOG_TIMEZONE', 'UTC'),
        'max_kb' => (int) env('SMAF_SIPLOG_MAX_KB', 204800),
        // Horas que se conservan los logs SIP y su índice de llamadas.
        'retention_hours' => (int) env('SMAF_SIPLOG_RETENTION_HOURS', 24),
        // No se reciben más logs si queda menos espacio libre que esto.
        'min_free_gb' => (float) env('SMAF_SIPLOG_MIN_FREE_GB', 5),
    ],
];
