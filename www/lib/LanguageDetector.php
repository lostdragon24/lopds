<?php

// lib/LanguageDetector.php

class LanguageDetector
{
    private static $instance;
    private $availableLangs = ['ru', 'en', 'ua', 'by', 'kz'];
    private $defaultLang = 'ru';
    private $currentLang;
    private $sessionName;

    private function __construct()
    {
        // Определяем имя сессии в зависимости от того, где мы находимся
        $isAdmin = false !== strpos($_SERVER['SCRIPT_NAME'], '/admin/');
        $this->sessionName = $isAdmin ? 'ADMIN_SESSION' : 'USER_SESSION';

        // Запускаем сессию с правильным именем
        if (PHP_SESSION_NONE === session_status()) {
            session_name($this->sessionName);
            session_start();
        }

        $this->detectLanguage();
    }

    public static function getInstance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    private function detectLanguage()
    {
        $isDebug = Config::isDevelopment();

        if ($isDebug) {
            my_log('=== LanguageDetector::detectLanguage() START ===');
            my_log('Session name: ' . $this->sessionName);
            my_log('Is admin: ' . (false !== strpos($_SERVER['SCRIPT_NAME'], '/admin/') ? 'yes' : 'no'));
            my_log('POST data: ' . print_r($_POST, true));
            my_log('SESSION before: ' . print_r($_SESSION, true));
        }


        // 1. Сначала проверяем POST запрос (смена языка)
        if (isset($_POST['lang']) && in_array($_POST['lang'], $this->availableLangs)) {
            $this->currentLang = $_POST['lang'];
            $_SESSION['user_lang'] = $this->currentLang;
            setcookie('user_lang', $this->currentLang, time() + 86400 * 30, '/');
            if ($isDebug) {
                my_log('Language set from POST: ' . $this->currentLang);
                my_log('SESSION after POST: ' . print_r($_SESSION, true));
            }

            return;
        }

        // 2. Проверяем сессию
        if (isset($_SESSION['user_lang']) && in_array($_SESSION['user_lang'], $this->availableLangs)) {
            $this->currentLang = $_SESSION['user_lang'];
            if ($isDebug) {
                my_log('Language from session: ' . $this->currentLang);
            }

            return;
        }

        // 3. Проверяем cookie (общий для всех)
        if (isset($_COOKIE['user_lang']) && in_array($_COOKIE['user_lang'], $this->availableLangs)) {
            $this->currentLang = $_COOKIE['user_lang'];
            $_SESSION['user_lang'] = $this->currentLang;
            if ($isDebug) {
                my_log('Language from cookie: ' . $this->currentLang);
            }

            return;
        }

        // 4. Определяем из браузера
        if (isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
            $browserLangs = explode(',', $_SERVER['HTTP_ACCEPT_LANGUAGE']);
            foreach ($browserLangs as $langWithPriority) {
                $langCode = substr(trim($langWithPriority), 0, 2);
                if (in_array($langCode, $this->availableLangs)) {
                    $this->currentLang = $langCode;
                    $_SESSION['user_lang'] = $this->currentLang;
                    setcookie('user_lang', $this->currentLang, time() + 86400 * 30, '/');
                    if ($isDebug) {
                        my_log('Language from browser: ' . $this->currentLang);
                    }

                    return;
                }
            }
        }

        // 5. Язык по умолчанию
        $this->currentLang = $this->defaultLang;
        $_SESSION['user_lang'] = $this->defaultLang;
        if ($isDebug) {
            my_log('Language default: ' . $this->currentLang);
        }
    }

    public function setLanguage($lang)
    {
        my_log('LanguageDetector::setLanguage() called with: ' . $lang);

        if (in_array($lang, $this->availableLangs)) {
            $this->currentLang = $lang;
            $_SESSION['user_lang'] = $lang;
            setcookie('user_lang', $lang, time() + 86400 * 30, '/');

            // ============================================
            // ОЧИЩАЕМ КЭШ ПРИ СМЕНЕ ЯЗЫКА
            // ============================================
            if (class_exists('PageCache')) {
                // Очищаем весь кэш страниц
                PageCache::clear();

                // Также очищаем кэш для старого языка
                $oldLang = $_SESSION['user_lang'] ?? $this->defaultLang;
                if ($oldLang !== $lang && method_exists('PageCache', 'clearLanguageCache')) {
                    PageCache::clearLanguageCache($oldLang);
                }
            }

            // Принудительно сохраняем сессию
            session_write_close();

            // Перезапускаем сессию для текущего запроса
            if (PHP_SESSION_NONE === session_status()) {
                session_name($this->sessionName);
                session_start();
            }

            my_log('LanguageDetector::setLanguage() - New language: ' . $lang);
            my_log('SESSION after set: ' . print_r($_SESSION, true));

            return true;
        }
        my_log('LanguageDetector::setLanguage() - Invalid language: ' . $lang);

        return false;
    }

    public function getCurrentLanguage()
    {
        return $this->currentLang;
    }

    public function getAvailableLanguages()
    {
        return $this->availableLangs;
    }

    public function getLanguageFlag($lang = null)
    {
        if (null === $lang) {
            $lang = $this->currentLang;
        }

        $flags = [
            'ru' => '🇷🇺',
            'en' => '🇬🇧',
            'ua' => '🇺🇦',
            'by' => '🇧🇾',
            'kz' => '🇰🇿',
        ];

        return $flags[$lang] ?? '🌐';
    }

    public function getLanguageName($lang = null)
    {
        if (null === $lang) {
            $lang = $this->currentLang;
        }

        $names = [
            'ru' => 'Русский',
            'en' => 'English',
            'ua' => 'Українська',
            'by' => 'Беларускі',
            'kz' => 'Қазақ',
        ];

        return $names[$lang] ?? $lang;
    }
}
