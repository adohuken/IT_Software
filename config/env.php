<?php
/**
 * Cargador ligero de variables de entorno desde .env (compatible con XAMPP e InfinityFree).
 * Busca /.env en la raíz del proyecto y como respaldo config/.env.
 */

if (!function_exists('load_project_env')) {
    function load_project_env(?string $envPath = null): void
    {
        static $loaded = false;
        if ($loaded) {
            return;
        }
        $loaded = true;

        $candidates = $envPath !== null
            ? [$envPath]
            : [
                dirname(__DIR__) . '/.env',
                __DIR__ . '/.env',
                __DIR__ . '/env.ini',
            ];

        $canPutenv = function_exists('putenv');

        foreach ($candidates as $candidate) {
            if (!is_readable($candidate) || (int) @filesize($candidate) === 0) {
                continue;
            }

            $lines = @file($candidate, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            if (!is_array($lines)) {
                continue;
            }

            $loadedKeys = 0;
            foreach ($lines as $line) {
                // Eliminar BOM UTF-8 si el archivo fue guardado desde Windows/Notepad
                $trimmed = trim(preg_replace('/^\xEF\xBB\xBF/', '', $line));
                if ($trimmed === '' || str_starts_with($trimmed, '#') || strpos($trimmed, '=') === false) {
                    continue;
                }
                [$key, $val] = explode('=', $trimmed, 2);
                $key = trim($key);
                $val = trim($val);

                // Quitar comillas envolventes simples o dobles
                if (
                    strlen($val) >= 2 &&
                    (($val[0] === '"' && $val[strlen($val) - 1] === '"') ||
                     ($val[0] === "'" && $val[strlen($val) - 1] === "'"))
                ) {
                    $val = substr($val, 1, -1);
                }

                if ($key !== '') {
                    if (!array_key_exists($key, $_ENV)) {
                        $_ENV[$key] = $val;
                    }
                    if (!array_key_exists($key, $_SERVER)) {
                        $_SERVER[$key] = $val;
                    }
                    if ($canPutenv && getenv($key) === false) {
                        @putenv("{$key}={$val}");
                    }
                    $loadedKeys++;
                }
            }

            if ($loadedKeys > 0) {
                break;
            }
        }
    }
}

if (!function_exists('env_get')) {
    function env_get(string $key, ?string $default = null): ?string
    {
        if (array_key_exists($key, $_ENV) && $_ENV[$key] !== null) {
            return (string) $_ENV[$key];
        }
        if (array_key_exists($key, $_SERVER) && $_SERVER[$key] !== null) {
            return (string) $_SERVER[$key];
        }
        $val = getenv($key);
        if ($val !== false) {
            return (string) $val;
        }
        return $default;
    }
}

load_project_env();
