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
        // Intentos sin autorización contra una cuenta existente que generan un aviso
        // por Telegram a administración; 0 = sin avisos.
        'notify_failures' => (int) env('SMAF_SIPLOG_NOTIFY_FAILURES', 10),
        // Token con el que el PortaSIP consulta la lista de IP bloqueadas; vacío = deshabilitada.
        'blocklist_token' => env('SMAF_BLOCKLIST_TOKEN'),
        // IP o redes (CIDR) propias que nunca se pueden bloquear, separadas por coma.
        'allowlist' => env('SMAF_SIPLOG_ALLOWLIST', ''),
        // Bloqueo automático: tantas solicitudes sin autorización en tantos minutos,
        // desde una IP desconocida. 0 = desactivado.
        'auto_block_failures' => (int) env('SMAF_SIPLOG_AUTOBLOCK_FAILURES', 10),
        'auto_block_minutes' => (int) env('SMAF_SIPLOG_AUTOBLOCK_MINUTES', 60),
        'auto_block_hours' => (int) env('SMAF_SIPLOG_AUTOBLOCK_HOURS', 24),
        // Duración al reincidir; a la tercera vez el bloqueo es permanente.
        'auto_block_repeat_hours' => (int) env('SMAF_SIPLOG_AUTOBLOCK_REPEAT_HOURS', 168),
    ],
];
