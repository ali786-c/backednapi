<?php
// 60Score / STUMPS Backend Configuration

return [
    'app_name' => '60Score API',
    'app_version' => '1.1.0',
    'jwt_secret' => getenv('JWT_SECRET') ?: '60Score_Stumps_Secret_Key_Change_In_Production_2026',
    'token_expiry_days' => 365,
    'allowed_origins' => ['*'], // In production, restrict to your domain if needed
    'google_client_ids' => [
        // Web OAuth Client ID (60Score-Prod)
        '425277341454-5vkvjag46pj9cu3q8e48t155fpm45bp1.apps.googleusercontent.com',
        // Android OAuth Client ID (60Score-Prod)
        '425277341454-7nuotfrd29e0hh8nconci4ln3a3s9aad.apps.googleusercontent.com',
    ],
    'debug' => true,
];
