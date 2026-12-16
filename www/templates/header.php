<?php
// templates/header.php

require_once __DIR__ . '/../csp.php';

// Получаем базовый путь без учета админки
$scriptPath = $_SERVER['SCRIPT_NAME'];
$basePath = rtrim(dirname(dirname($scriptPath)), '/');

// Если мы не в админке, используем обычный путь
if (false === strpos($scriptPath, '/admin/')) {
    $basePath = rtrim(dirname($scriptPath), '/');
}

$csrfToken = Config::startSecureSession();

// Определяем, находимся ли мы в админке
$isAdmin = false !== strpos($scriptPath, '/admin/');

// Класс текущей страницы для адресных стилей (например, page-book_detail)
$pageClass = preg_replace('/[^a-zA-Z0-9_-]/', '_', pathinfo($scriptPath, PATHINFO_FILENAME));

// Получаем информацию о языках
$detector = LanguageDetector::getInstance();
$currentLang = $detector->getCurrentLanguage();
$availableLangs = $detector->getAvailableLanguages();
$langName = $detector->getLanguageName();
$langFlag = $detector->getLanguageFlag();
?>

<!DOCTYPE html>
<html lang="<?php echo $currentLang; ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo htmlspecialchars(Config::getSiteTitle()); ?></title>
    <link rel="shortcut icon" href="<?php echo $basePath; ?>/favicon.ico" type="image/x-icon">

    <!-- Bootstrap CSS -->
    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/css/all.min.css">
    <script src="<?php echo $basePath; ?>/css/js/bootstrap.bundle.min.js"></script>
    <script src="<?php echo $basePath; ?>/js/api-client.js?v=<?php echo @filemtime(__DIR__ . '/../js/api-client.js'); ?>"></script>

    <!-- Тема: токены + стили сайта + тёмная тема -->
    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/theme.css?v=<?php echo @filemtime(__DIR__ . '/../css/theme.css'); ?>">
    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/site.css?v=<?php echo @filemtime(__DIR__ . '/../css/site.css'); ?>">
    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/dark-theme.css?v=<?php echo @filemtime(__DIR__ . '/../css/dark-theme.css'); ?>">

    <!-- Глобальные переменные JavaScript -->
    <script>
    window.CSRF_TOKEN = '<?php echo $csrfToken; ?>';
    window.API_URL = '<?php echo $basePath; ?>/api/rating.php';
    window.BASE_PATH = '<?php echo $basePath; ?>';
    window.CURRENT_LANG = '<?php echo $currentLang; ?>';
    window.TRANSLATIONS = {
        'error': '<?php echo __('error'); ?>',
        'success': '<?php echo __('success'); ?>',
        'warning': '<?php echo __('warning'); ?>',
        'info': '<?php echo __('info'); ?>',
        'close': '<?php echo __('close'); ?>',
        'error_occurred': '<?php echo __('error_occurred'); ?>',
        'error_unknown': '<?php echo __('error_unknown'); ?>',
        'error_csrf': '<?php echo __('error_csrf'); ?>',
        'error_invalid_id': '<?php echo __('error_invalid_id'); ?>',
        'rating_click_to_rate': '<?php echo __('rating_click_to_rate'); ?>',
        'rating_saved': '<?php echo __('rating_saved'); ?>',
        'rating_error': '<?php echo __('rating_error'); ?>',
        'rating_no_votes': '<?php echo __('rating_no_votes'); ?>',
        'rating_vote_1': '<?php echo __('rating_vote_1'); ?>',
        'rating_vote_2': '<?php echo __('rating_vote_2'); ?>',
        'rating_vote_3': '<?php echo __('rating_vote_2'); ?>',
        'rating_vote_4': '<?php echo __('rating_vote_2'); ?>',
        'rating_vote_5': '<?php echo __('rating_vote_5'); ?>',
        'rating_star_1': '<?php echo __('rating_star_1'); ?>',
        'rating_star_2': '<?php echo __('rating_star_2'); ?>',
        'rating_star_3': '<?php echo __('rating_star_2'); ?>',
        'rating_star_4': '<?php echo __('rating_star_2'); ?>',
        'rating_star_5': '<?php echo __('rating_star_5'); ?>',
        'rating_your_value': '<?php echo __('rating_your_value'); ?>',
        'favorites_add': '<?php echo __('favorites_add'); ?>',
        'favorites_remove': '<?php echo __('favorites_remove'); ?>',
        'favorites_added': '<?php echo __('favorites_added'); ?>',
        'favorites_removed': '<?php echo __('favorites_removed'); ?>',
        'favorites_error_remove': '<?php echo __('favorites_error_remove'); ?>',
        'confirm_delete': '<?php echo __('confirm_delete'); ?>'
    };
    </script>

    <!-- Основная JS библиотека -->
    <script src="<?php echo $basePath; ?>/js/library.js?v=<?php echo @filemtime(__DIR__ . '/../js/library.js'); ?>"></script>
</head>
<body class="page-<?php echo htmlspecialchars($pageClass); ?>">
    <nav class="navbar navbar-expand-lg navbar-dark bg-dark">
        <div class="container">
            <a class="navbar-brand" href="<?php echo $basePath; ?>/">
                <?php echo htmlspecialchars(Config::getSiteTitle()); ?>
            </a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNav">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNav">
                <ul class="navbar-nav me-auto">
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo $basePath; ?>/"><?php echo __('home'); ?></a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo $basePath; ?>/stats.php"><?php echo __('stats'); ?></a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo $basePath; ?>/favorites.php"><?php echo __('favorites'); ?></a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo $basePath; ?>/top_rated.php"><?php echo __('top_rated'); ?></a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo $basePath; ?>/bookmarks.php"><?php echo __('book_marks'); ?></a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo $basePath; ?>/series.php"><?php echo __('series_page_title'); ?></a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo $basePath; ?>/my_shelves.php"><?php echo __('my_shelves_title'); ?></a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link <?php echo $isAdmin ? 'active' : ''; ?>" 
                           href="<?php echo $basePath; ?>/admin/index.php"><?php echo __('admin'); ?></a>
                    </li>
                    <li class="nav-item">
                        <a class="nav-link" href="<?php echo $basePath; ?>/api/opds.php" target="_blank">OPDS</a>
                    </li>
                </ul>
                
                <!-- Language switcher -->
                <?php if (count($availableLangs) > 1) { ?>
                <ul class="navbar-nav">
                    <li class="nav-item dropdown language-switcher">
                        <a class="nav-link dropdown-toggle" href="#" id="languageDropdown" 
                           role="button" data-bs-toggle="dropdown" aria-expanded="false">
                            <?php echo $langFlag . ' ' . $langName; ?>
                        </a>
                        <ul class="dropdown-menu dropdown-menu-end" aria-labelledby="languageDropdown">
                            <?php foreach ($availableLangs as $lang) {
                                $langFlag = $detector->getLanguageFlag($lang);
                                $langName = $detector->getLanguageName($lang);
                                ?>
                            <li>
                                <a class="dropdown-item <?php echo $lang === $currentLang ? 'active' : ''; ?>" 
                                   href="#" 
                                   onclick="event.preventDefault(); changeLanguage('<?php echo $lang; ?>');">
                                    <?php echo $langFlag . ' ' . $langName; ?>
                                </a>
                            </li>
                            <?php } ?>
                        </ul>
                    </li>
                </ul>
                <?php } ?>

                <!-- ПЕРЕКЛЮЧАТЕЛЬ ТЕМЫ -->
                <button class="btn theme-toggle-nav" id="themeToggleNav" title=<?php echo __('switch_theme'); ?>>
                    <i class="fas fa-moon" id="themeIconNav"></i>
                </button>
            </div>
        </div>
    </nav>

    <!-- Индикатор режима чтения -->
    <?php if (isset($inReader) && $inReader) { ?>
    <div class="reader-mode-indicator">
        <i class="fas fa-book-open"></i>
        <?php echo __('reader_mode'); ?>
    </div>
    <?php } ?>
    
    <div class="container mt-4">

