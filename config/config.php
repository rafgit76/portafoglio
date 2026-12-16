<?php
$localConfigPath = __DIR__ . '/config.local.php';
$localConfig = is_file($localConfigPath) ? require $localConfigPath : [];

$env = static function (string $key, mixed $default = null): mixed {
    $value = getenv($key);
    return $value === false || $value === '' ? $default : $value;
};

$config = [
    'db' => [
        'host' => $env('PORTFOLIO_DB_HOST', 'localhost'),
        'port' => (int) $env('PORTFOLIO_DB_PORT', 3306),
        'database' => $env('PORTFOLIO_DB_NAME', ''),
        'username' => $env('PORTFOLIO_DB_USER', ''),
        'password' => $env('PORTFOLIO_DB_PASSWORD', ''),
        'charset' => $env('PORTFOLIO_DB_CHARSET', 'utf8mb4'),
    ],
    'app' => [
        'base_path' => $env('PORTFOLIO_BASE_PATH', '/apps/portafoglio'),
        'default_currency' => 'EUR',
        'target_php_version' => '8.4',
        'app_version' => '2.11.5',
        'public_app_name' => 'Portfolio Investimenti',
        'timezone' => 'Europe/Rome',
        'upload_max_size_mb' => 10,
        'show_runtime_summary' => false,
        'show_runtime_details' => false,
        'enable_fx' => true,
        'enable_news' => false,
        'external_fetch_timeout_seconds' => 3,
        // Null disables the warning: the app never imposes an arbitrary reconciliation threshold.
        'account_reconciliation_warn_pct' => null,
    ],
    'gemini' => [
        'api_key' => $env('PORTFOLIO_GEMINI_API_KEY', ''),
        'model' => $env('PORTFOLIO_GEMINI_MODEL', 'gemini-3.8-flash'),
        'thinking_level' => $env('PORTFOLIO_GEMINI_THINKING_LEVEL', 'medium'),
        // Applies only to the general portfolio report with Gemini 3.8 Flash.
        'general_thinking_level' => $env('PORTFOLIO_GEMINI_GENERAL_THINKING_LEVEL', 'low'),
        'max_output_tokens' => (int) $env('PORTFOLIO_GEMINI_MAX_OUTPUT_TOKENS', 20000),
        'timeout_seconds' => (int) $env('PORTFOLIO_GEMINI_TIMEOUT_SECONDS', 90),
    ],
    'fineco_import' => [
        'key_sha256' => $env('PORTFOLIO_FINECO_IMPORT_KEY_SHA256', ''),
    ],
    'privacy' => [
        'pin_hash' => $env('PORTFOLIO_PRIVACY_PIN_HASH', ''),
        'unlock_seconds' => (int) $env('PORTFOLIO_PRIVACY_UNLOCK_SECONDS', 1800),
        'max_attempts' => (int) $env('PORTFOLIO_PRIVACY_MAX_ATTEMPTS', 10),
        'lockout_seconds' => (int) $env('PORTFOLIO_PRIVACY_LOCKOUT_SECONDS', 900),
    ],
];

return array_replace_recursive($config, is_array($localConfig) ? $localConfig : []);
