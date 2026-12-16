<?php

// api/opds.php

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/OpdsGenerator.php';
require_once __DIR__ . '/../lib/Cache.php';
require_once __DIR__ . '/../init.php';

// ============================================
// ВАЖНО: Устанавливаем язык ДО инициализации Translator
// ============================================

// Получаем язык из настроек
$opdsLang = Config::getOpdsDefaultLang();

// Если указан конкретный язык (не 'auto')
if ('auto' !== $opdsLang && in_array($opdsLang, ['ru', 'en', 'ua', 'by', 'kz'])) {
    // ВАЖНО: Устанавливаем язык в сессию ДО того, как Translator прочитает его
    if (PHP_SESSION_NONE === session_status()) {
        session_name('USER_SESSION');
        session_start();
    }
    $_SESSION['user_lang'] = $opdsLang;

    // Также устанавливаем в Translator (который уже инициализирован в init.php)
    $translator = Translator::getInstance();
    $translator->setLanguage($opdsLang);

    // Перезагружаем жанры
    if (class_exists('GenreManager')) {
        GenreManager::reload();
    }

    if (Config::isDevelopment()) {
        error_log("OPDS: Language set to {$opdsLang} from config");
    }
} else {
    if (Config::isDevelopment()) {
        error_log('OPDS: Using auto language detection');
    }
}

// Базовый URL
$protocol = 'http';
if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
    // За прокси
    $protocol = $_SERVER['HTTP_X_FORWARDED_PROTO'];
} elseif (!empty($_SERVER['HTTPS']) && 'off' !== $_SERVER['HTTPS']) {
    $protocol = 'https';
} elseif (isset($_SERVER['SERVER_PORT']) && 443 == $_SERVER['SERVER_PORT']) {
    $protocol = 'https';
}

$host = $_SERVER['HTTP_HOST'] ?? '';
// Валидируем Host (защита от host-header injection): допускаем только
// имя хоста/IPv6 и опциональный порт. Сырой заголовок не отражаем.
if (!preg_match('/^(?:[A-Za-z0-9.\-]+|\[[0-9A-Fa-f:]+\])(?::\d{1,5})?$/', $host)) {
    $host = $_SERVER['SERVER_NAME'] ?? 'localhost';
    if (!preg_match('/^[A-Za-z0-9.\-]+$/', (string) $host)) {
        $host = 'localhost';
    }
}
$baseUrl = $protocol . '://' . $host . dirname(dirname($_SERVER['SCRIPT_NAME']));

$generator = new OpdsGenerator($baseUrl);

// Создаем ключ кэша с учетом языка
$cacheLang = 'auto' !== $opdsLang ? $opdsLang : 'auto';
$cacheKey = 'opds_' . md5($_SERVER['REQUEST_URI'] . '_lang_' . $cacheLang);

// Пробуем получить из кэша
if (Config::isCacheEnabled()) {
    $cached = Cache::get($cacheKey, 'opds_feeds');
    if (null !== $cached) {
        header('Content-Type: application/atom+xml; charset=utf-8');
        header('X-Cache: HIT');
        header('X-Language: ' . $opdsLang);
        echo $cached;
        exit;
    }
}

try {
    $page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;

    ob_start();

    if (isset($_GET['search']) && !empty($_GET['search'])) {
        echo $generator->generateSearchResults($_GET['search'], $page);
    } elseif (isset($_GET['by']) && 'authors' === $_GET['by']) {
        echo $generator->generateByAuthors($page);
    } elseif (isset($_GET['by']) && 'genres' === $_GET['by']) {
        echo $generator->generateByGenres($page);
    } elseif (isset($_GET['by']) && 'author_series' === $_GET['by'] && !empty($_GET['author'])) {
        echo $generator->generateAuthorSeries($_GET['author'], $page);
    } elseif (isset($_GET['author']) && !empty($_GET['author'])) {
        echo $generator->generateByAuthor($_GET['author'], $page);
    } elseif (isset($_GET['genre']) && !empty($_GET['genre'])) {
        echo $generator->generateByGenre($_GET['genre'], $page);
    } elseif (isset($_GET['by']) && 'series' === $_GET['by']) {
        echo $generator->generateSeriesNavigation($page);
    } elseif (isset($_GET['by']) && 'shelves' === $_GET['by']) {
        echo $generator->generateShelvesNavigation();
    } elseif (isset($_GET['by']) && 'shelf' === $_GET['by'] && isset($_GET['id'])) {
        echo $generator->generateShelf($_GET['id'], $page);
    } elseif (isset($_GET['series_id']) && '' !== $_GET['series_id']) {
        echo $generator->generateSeriesById($_GET['series_id'], $page);
    } elseif (isset($_GET['series']) && !empty($_GET['series'])) {
        if (method_exists($generator, 'generateBySeries')) {
            echo $generator->generateBySeries($_GET['series'], $page);
        } else {
            header('Content-Type: application/atom+xml; charset=utf-8');
            echo '<?xml version="1.0" encoding="UTF-8"?>';
            echo '<error><message>' . __('opds_series_not_available') . '</message></error>';
        }
    } else {
        echo $generator->generateCatalog($page);
    }

    $content = ob_get_clean();

    // Сохраняем в кэш
    if (Config::isCacheEnabled()) {
        Cache::set($cacheKey, $content, 'opds_feeds', 3600);
        header('X-Cache: MISS');
    }

    header('X-Language: ' . $opdsLang);
    header('Content-Type: application/atom+xml; charset=utf-8');
    echo $content;

} catch (Exception $e) {
    header('Content-Type: text/xml; charset=utf-8');
    echo '<?xml version="1.0" encoding="UTF-8"?>';
    echo '<error><message>' . __('opds_error') . ': ' . htmlspecialchars($e->getMessage()) . '</message></error>';
    error_log('OPDS Error: ' . $e->getMessage());
}
