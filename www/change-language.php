<?php

// change-language.php

// Сначала определяем, из админки ли запрос.
// Сам change-language.php лежит в корне, поэтому SCRIPT_NAME никогда не
// содержит /admin/. Админку определяем по:
//   1) явному scope=admin (его шлёт js/admin-common.js),
//   2) same-origin referer'у, ведущему в /admin/.
// Referer используется только для выбора имени сессии, поэтому подделка
// чужого хоста отсекается проверкой origin.
$referer = $_SERVER['HTTP_REFERER'] ?? '';
$scriptName = $_SERVER['SCRIPT_NAME'] ?? '';
$isFromAdmin = false !== strpos($scriptName, '/admin/');

if (!$isFromAdmin && '' !== $referer) {
    $refHost = parse_url($referer, PHP_URL_HOST);
    $refPath = parse_url($referer, PHP_URL_PATH) ?: '';
    $curHost = $_SERVER['HTTP_HOST'] ?? '';
    $sameHost = ('' === $refHost || '' === $curHost
        || 0 === strcasecmp($refHost, $curHost));
    if ($sameHost && false !== strpos($refPath, '/admin/')) {
        $isFromAdmin = true;
    }
}

if ('admin' === ($_POST['scope'] ?? '')) {
    $isFromAdmin = true;
}

// Устанавливаем имя сессии ДО её запуска
session_name($isFromAdmin ? 'ADMIN_SESSION' : 'USER_SESSION');

// Теперь запускаем сессию. SessionManager::start() стартует с уже
// установленным именем (SessionInitializer здесь не используется —
// он определяет имя только по SCRIPT_NAME и перезаписал бы выбор).
require_once __DIR__ . '/lib/SessionManager.php';
SessionManager::start();

error_log('=== change-language.php called ===');
error_log('Referer: ' . $referer);
error_log('Is from admin: ' . ($isFromAdmin ? 'yes' : 'no'));
error_log('Session name: ' . session_name());
error_log('POST data: ' . print_r($_POST, true));
error_log('Session before: ' . print_r($_SESSION, true));

if (isset($_POST['lang'])) {
    $lang = $_POST['lang'];
    error_log('Attempting to change language to: ' . $lang);

    // Сохраняем язык в сессию
    $_SESSION['user_lang'] = $lang;

    // Сохраняем в cookie на 30 дней (для всех страниц)
    setcookie('user_lang', $lang, time() + 86400 * 30, '/');

    // ============================================
    // ВАЖНО: ОЧИЩАЕМ КЭШ СТРАНИЦ ПРИ СМЕНЕ ЯЗЫКА
    // ============================================

    // Подключаем классы для работы с кэшем
    require_once __DIR__ . '/lib/Cache.php';
    require_once __DIR__ . '/lib/PageCache.php';


    // Очищаем кэш страниц
    PageCache::clear();

    // Также очищаем кэш по типам, которые могут зависеть от языка
    Cache::invalidateByType('page_cache');
    Cache::invalidateByType('statistics');
    Cache::invalidateByType('search_results');
    Cache::invalidateByType('book_data');
    Cache::invalidateByType('opds_feeds');

    my_log('Cache cleared after language change to: ' . $lang);

    // Принудительно сохраняем сессию
    session_write_close();

    my_log('Session after save: ' . print_r($_SESSION, true));

    // Возвращаемся обратно
    $redirect = $referer ?: '/';
    my_log('Redirecting to: ' . $redirect);

    header('Location: ' . $redirect);
    exit;
}

my_log('No lang in POST, redirecting to /');
header('Location: /');
exit;
