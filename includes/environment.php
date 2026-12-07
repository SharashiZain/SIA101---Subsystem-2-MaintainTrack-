<?php
declare(strict_types=1);

/*
 * Single shared loader for MaintainTrack settings.
 * Order: real environment variable -> MaintainTrack.env (one folder above the project)
 *        -> .env (project root). Surrounding quotes are removed from values.
 * Guarded so that loading this file twice can never cause a "Cannot redeclare" fatal error.
 */
if (!function_exists('maintaintrack_env')) {
    function maintaintrack_env(string $name, string $default = ''): string
    {
        static $settings = null;

    static $settings = null;
    if ($settings === null) {
        $settings = [];
        $explicit = getenv('MAINTAINTRACK_ENV_FILE');
        $paths = $explicit !== false && trim($explicit) !== ''
            ? [trim($explicit)]
            // Prefer the .env beside this application. Keep the legacy
            // XAMPP-level file as a fallback for deployments not yet migrated.
            : [dirname(__DIR__) . DIRECTORY_SEPARATOR . '.env',
               dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . 'MaintainTrack.env'];
        foreach ($paths as $path) {
            if (!is_file($path) || !is_readable($path)) {
                continue;
            }
            $parsed = @parse_ini_file($path, false, INI_SCANNER_RAW);
            if (is_array($parsed)) {
                $settings = $parsed;
                break;
            }
        }

        $process = getenv($name);
        if ($process !== false && trim($process) !== '') {
            return trim($process);
        }

        $value = trim((string) ($settings[$name] ?? ''));
        $value = trim($value, " \t\n\r\0\x0B\"'");

        return $value !== '' ? $value : $default;
    }
}