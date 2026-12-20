<?php
/**
 * Mailjet configuration — PawAdopt
 *
 * Credentials must come from server-side environment variables.
 */

$pa_env = static function (string $key, string $default = ''): string {
    $value = getenv($key);
    if ($value === false || $value === '') {
        $value = $_ENV[$key] ?? '';
        if ($value === '') {
            $value = $_SERVER[$key] ?? '';
        }
    }
    return ($value !== '') ? $value : $default;
};

define('MJ_APIKEY_PUBLIC', trim($pa_env('MJ_APIKEY_PUBLIC')));
define('MJ_APIKEY_PRIVATE', trim($pa_env('MJ_APIKEY_PRIVATE')));
define('SENDER_EMAIL', trim($pa_env('SENDER_EMAIL')));
define('SENDER_NAME', trim($pa_env('SENDER_NAME', 'PawAdopt')));
upd