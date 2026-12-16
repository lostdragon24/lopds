<?php

// lib/PageCache.php

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Cache.php';
require_once __DIR__ . '/../init.php';

class PageCache
{
    private static $enabled;
    private static $currentKey;

    /**
     * Инициализация кэширования страниц.
     */
    public static function init()
    {
        if (null !== self::$enabled) {
            return;
        }

        self::$enabled = Config::isPageCacheEnabled() && Config::isCacheEnabled();

        if (self::$enabled && !headers_sent()) {
            ob_start();
        }

        if (!self::$enabled && Config::isDevelopment()) {
            my_log(__('page_cache_disabled'));
        }
    }

    /**
     * Начать кэширование страницы.
     */
    public static function start($key = null)
    {
        if (!self::$enabled) {
            return false;
        }

        if (null === $key) {
            $key = self::generateKey();
        }

        // Версия ассетов: при изменении шапки/CSS ключ кэша меняется,
        // чтобы не отдавать устаревший HTML со ссылками на прежние ассеты.
        $key = self::assetVersion() . '_' . $key;

        self::$currentKey = $key;

        // Проверяем AJAX запросы - для них не используем кэш
        if (isset($_SERVER['HTTP_X_REQUESTED_WITH'])
            && 'xmlhttprequest' == strtolower($_SERVER['HTTP_X_REQUESTED_WITH'])) {
            return false;
        }

        // Отдаём страницу из кэша, подставляя актуальный CSRF-токен сессии.
        $cached = Cache::get($key, Cache::TYPE_PAGE);
        if (null !== $cached) {
            if (Config::isDevelopment()) {
                header('X-Page-Cache: HIT');
            }
            echo self::injectCsrfToken($cached);
            ob_end_flush();
            exit;
        }

        if (Config::isDevelopment()) {
            header('X-Page-Cache: MISS');
        }

        return true;
    }

    /**
     * Сохранить страницу в кэш.
     */
    public static function save()
    {
        if (!self::$enabled || null === self::$currentKey) {
            return false;
        }

        $content = ob_get_contents();
        if ($content) {
            // В кэше не должно оставаться CSRF-токена конкретного пользователя:
            // заменяем его на плейсхолдер, который подставляется при выдаче.
            $content = self::replaceCsrfTokenWithPlaceholder($content);

            if (false !== strpos(self::$currentKey, 'favorites_')) {
                Cache::set(self::$currentKey, $content, Cache::TYPE_FAVORITES);
            } else {
                Cache::set(self::$currentKey, $content, Cache::TYPE_PAGE);
            }

            if (Config::isDevelopment()) {
                my_log(sprintf(__('page_cache_saved'), self::$currentKey));
            }
        }

        self::$currentKey = null;

        return true;
    }

    /**
     * Инвалидировать кэш для всех страниц пользователя.
     */
    public static function invalidateUserPages($userIp)
    {
        Cache::invalidateByType(Cache::TYPE_FAVORITES);
        Cache::invalidateByType('top_rated');
        Cache::invalidateByType(Cache::TYPE_PAGE);

        if (Config::isDevelopment()) {
            my_log(sprintf(__('page_cache_invalidated_user'), $userIp));
        }

        return true;
    }

    /**
     * Сгенерировать ключ на основе версии ассетов (шапка/подвал/CSS).
     */
    private static function assetVersion()
    {
        $files = [
            __DIR__ . '/../templates/header.php',
            __DIR__ . '/../templates/footer.php',
            __DIR__ . '/../css/theme.css',
            __DIR__ . '/../css/site.css',
            __DIR__ . '/../css/dark-theme.css',
        ];

        $sig = '';
        foreach ($files as $file) {
            $sig .= (@filemtime($file) ?: 0) . '|';
        }

        return substr(md5($sig), 0, 8);
    }

    /**
     * Плейсхолдер CSRF-токена, безопасный для хранения в общем кэше.
     */
    private const CSRF_PLACEHOLDER = '__CSRF_TOKEN__';

    /**
     * Заменить CSRF-токен текущей сессии на плейсхолдер перед сохранением.
     */
    private static function replaceCsrfTokenWithPlaceholder($content)
    {
        $token = $_SESSION['csrf_token'] ?? '';
        if ('' === $token) {
            return $content;
        }

        return str_replace($token, self::CSRF_PLACEHOLDER, $content);
    }

    /**
     * Подставить актуальный CSRF-токен сессии вместо плейсхолдера при выдаче.
     */
    private static function injectCsrfToken($content)
    {
        if (false === strpos($content, self::CSRF_PLACEHOLDER)) {
            return $content;
        }

        $token = $_SESSION['csrf_token'] ?? '';
        if ('' === $token) {
            // Генерирует токен и запускает сессию при необходимости.
            $token = Config::getCsrfToken();
        }

        return str_replace(self::CSRF_PLACEHOLDER, $token, $content);
    }

    /**
     * Сгенерировать ключ для кэша на основе URL и параметров.
     */
    private static function generateKey()
    {
        $key = $_SERVER['REQUEST_URI'];

        // Добавляем язык в ключ кэша
        $currentLang = LanguageDetector::getInstance()->getCurrentLanguage();
        $key .= '_lang_' . $currentLang;

        // Добавляем параметры GET
        if (!empty($_GET)) {
            ksort($_GET);
            $key .= '?' . http_build_query($_GET);
        }

        return 'page_' . md5($key);
    }

    /**
     * Очистить кэш страниц.
     */
    public static function clear()
    {
        $deleted = Cache::invalidateByType(Cache::TYPE_PAGE);
        $deleted += Cache::invalidateByType(Cache::TYPE_FAVORITES);

        // Очищаем файловый кэш если используется
        $cacheDir = Config::getCacheDir() . '/page_cache';
        if (file_exists($cacheDir)) {
            $files = glob($cacheDir . '/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                    ++$deleted;
                }
            }
        }

        if (Config::isDevelopment()) {
            my_log(sprintf(__('page_cache_cleared'), $deleted));
        }

        return $deleted;
    }

    /**
     * Инвалидировать кэш для определенной страницы.
     */
    public static function invalidate($key)
    {
        return Cache::delete($key);
    }

    /**
     * Очистить кэш для конкретного языка.
     */
    public static function clearLanguageCache($lang)
    {
        if (!function_exists('apcu_cache_info')) {
            return 0;
        }

        $info = apcu_cache_info(true);
        if (!isset($info['cache_list'])) {
            return 0;
        }

        $prefix = Config::getCachePrefix() . '::';
        $deleted = 0;

        foreach ($info['cache_list'] as $entry) {
            // Фильтруем только свои ключи
            if (0 !== strpos($entry['key'], $prefix)) {
                continue;
            }
            if (false !== strpos($entry['key'], '_lang_' . $lang)) {
                if (apcu_delete($entry['key'])) {
                    ++$deleted;
                }
            }
        }

        if (Config::isDevelopment() && $deleted > 0) {
            my_log(sprintf(__('page_cache_lang_cleared'), $lang, $deleted));
        }

        return $deleted;
    }

    /**
     * Получить статус кэширования страниц.
     */
    public static function getStatus()
    {
        return [
            'enabled' => self::$enabled,
            'current_key' => self::$currentKey,
            'stats' => Cache::getStats(),
        ];
    }
}

// Автоматическая инициализация
PageCache::init();
