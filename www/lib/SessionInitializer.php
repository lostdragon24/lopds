<?php

// lib/SessionInitializer.php

class SessionInitializer
{
    private static $initialized = false;

    /**
     * Инициализирует сессию с правильным именем
     */
    public static function initialize()
    {
        if (self::$initialized) {
            return;
        }

        // Проверяем, не запущена ли сессия уже
        if (PHP_SESSION_ACTIVE === session_status()) {
            self::$initialized = true;

            return;
        }

        // Определяем имя сессии
        $isAdmin = self::isAdminRequest();
        $sessionName = $isAdmin ? 'ADMIN_SESSION' : 'USER_SESSION';

        // Устанавливаем имя
        session_name($sessionName);

        // Запускаем сессию
        session_start();

        self::$initialized = true;

        error_log('Session initialized with name: ' . $sessionName);
    }

    /**
     * Определяет, является ли запрос административным
     */
    private static function isAdminRequest()
    {
        // Детерминированно по пути запроса, без HTTP_REFERER
        // (его легко подделать).
        $scriptName = $_SERVER['SCRIPT_NAME'] ?? '';

        return false !== strpos($scriptName, '/admin/');
    }
}
