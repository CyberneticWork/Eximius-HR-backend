<?php

$configured = array_values(array_filter(array_map(
    static fn ($origin) => rtrim(trim((string) $origin), '/'),
    explode(',', (string) env('FRONTEND_ORIGINS', ''))
)));

$defaultOrigins = [
    'https://bdchrnew.cyberneticde.site',
    'https://apibdchrnew.cyberneticde.site',
    'https://hilburn.cyberneticde.site',
    'https://apihilburn.cyberneticde.site',
    'https://apihilburn.insourceit.cc',
    'https://apiexihr.insourceit.cc',
    'https://exihr.insourceit.cc',
    'https://jcfood.cyberneticde.site',
    'https://apijcfood.cyberneticde.site',
    'https://sunfohr.cyberneticde.site',
    'https://apisunfohr.cyberneticde.site',
    'https://urbanhr.cyberneticde.site',
    'https://apiurbanhr.cyberneticde.site',
    'http://localhost:5173',
    'http://localhost:3000',
    'http://127.0.0.1:5173',
    'http://127.0.0.1:8000',
];

$patterns = [];
$patternEnv = trim((string) env('CORS_ALLOWED_ORIGIN_PATTERNS', ''));
if ($patternEnv !== '') {
    foreach (explode(',', $patternEnv) as $pattern) {
        $pattern = trim($pattern);
        if ($pattern !== '') {
            $patterns[] = $pattern;
        }
    }
} else {
    $patterns = [
        '#^https://([a-z0-9-]+\.)*cyberneticde\.site$#i',
        '#^https://([a-z0-9-]+\.)*insourceit\.cc$#i',
        '#^http://localhost(:\d+)?$#',
        '#^http://127\.0\.0\.1(:\d+)?$#',
    ];
}

return [

    'paths' => ['*', 'api/*', 'index.php/*', 'index.php', 'sanctum/csrf-cookie'],

    'allowed_methods' => ['*'],

    'allowed_origins' => $configured !== [] ? $configured : $defaultOrigins,

    'allowed_origins_patterns' => $patterns,

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 86400,

    'supports_credentials' => false,

];
