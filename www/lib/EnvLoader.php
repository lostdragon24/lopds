<?php

class EnvLoader
{
    private static $env;
    private static $loaded = false;

    /**
     * Загрузить переменные из .env файла.
     */
    public static function load()
    {
        if (self::$loaded) {
            return;
        }

        self::$env = [];
        $envFile = __DIR__ . '/../config/.env';

        if (file_exists($envFile)) {
            $lines = file($envFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ('' === $trimmed || '#' === $trimmed[0] || false === strpos($line, '=')) {
                    continue;
                }

                list($key, $value) = explode('=', $line, 2);
                $value = trim($value);

                // Снимаем обрамляющие кавычки — так же, как это делают
                // config.php (env()) и EnvManager::load(). Без этого
                // значения с пробелами (например "127.0.0.1, 10.0.0.0/24")
                // возвращались вместе с кавычками и ломали сравнение IP
                // в AdminController::checkAuth().
                $len = strlen($value);
                if ($len >= 2) {
                    $first = $value[0];
                    $last = $value[$len - 1];
                    if (($first === '"' || $first === "'") && $first === $last) {
                        $value = substr($value, 1, -1);
                    }
                }

                self::$env[trim($key)] = $value;
            }
        }

        self::$loaded = true;
    }

    /**
     * Получить значение переменной окружения.
     */
    public static function get($key, $default = null)
    {
        self::load();

        return self::$env[$key] ?? $default;
    }

    /**
     * Получить все переменные.
     */
    public static function getAll()
    {
        self::load();

        return self::$env;
    }

    /**
     * Сбросить загрузку (для тестов).
     */
    public static function reset()
    {
        self::$env = null;
        self::$loaded = false;
    }
}
