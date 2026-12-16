<?php
// /install/templates/header.php

// Значения по умолчанию.
// Шапка подключается не только из install/index.php, но и из
// diagnose_sqlite.php, где эти переменные не задаются. Без значений
// по умолчанию PHP 8 выводит Warning: Undefined variable $step/$error/...
$step = $step ?? 1;
$error = $error ?? null;
$success = $success ?? null;
$warning = $warning ?? null;

// Определяем базовый путь надежным способом
$scriptPath = $_SERVER['SCRIPT_NAME'];
$installDir = dirname($scriptPath);

// Вариант 1: Если установщик в подпапке, поднимаемся на один уровень
if ('install' === basename($installDir)) {
    $basePath = dirname($installDir); // /5
} else {
    // Альтернативный способ: ищем корень сайта
    $basePath = rtrim($installDir, '/');
}

// Убираем возможные дублирующиеся слэши
$basePath = rtrim($basePath, '/');

$stepsConfig = include __DIR__ . '/../config/steps.php';
$progress = $stepsConfig['steps'][$step]['progress'] ?? 14;

// Получаем информацию о языках для переключателя
$detector = LanguageDetector::getInstance();
$currentLang = $detector->getCurrentLanguage();
$availableLangs = $detector->getAvailableLanguages();
?>

<!DOCTYPE html>
<html lang="<?php echo $currentLang; ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo __('install_wizard'); ?></title>

    <!-- Bootstrap CSS -->
    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/css/all.min.css">

    <!-- Installer CSS -->
    <link rel="stylesheet" href="assets/css/installer.css">

    </head>
<body>
    <!-- Language selector -->
    <?php if (count($availableLangs) > 1) { ?>
    <div class="language-selector dropdown">
        <button class="btn btn-light dropdown-toggle" type="button" id="languageDropdown" 
                data-bs-toggle="dropdown" aria-expanded="false">
            <?php echo $detector->getLanguageFlag() . ' ' . $detector->getLanguageName(); ?>
        </button>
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
    </div>
    <?php } ?>

    <div class="container mt-4">
        <div class="row justify-content-center">
            <div class="col-md-10">
                <div class="card mb-4">
                    <div class="card-header bg-primary text-white">
                        <h5 class="mb-0">
                            <i class="fas fa-magic me-2"></i>
                            <?php echo __('install_wizard'); ?>
                        </h5>
                    </div>
                    <div class="card-body">
                        
                        <!-- Прогресс-бар -->
                        <div class="progress mb-4" style="height: 30px;">
                            <div class="progress-bar progress-bar-striped progress-bar-animated" 
                                 role="progressbar" 
                                 style="width: <?php echo $progress; ?>%;"
                                 aria-valuenow="<?php echo $progress; ?>" 
                                 aria-valuemin="0" 
                                 aria-valuemax="100">
                                <?php echo sprintf(__('install_step'), $step); ?>
                            </div>
                        </div>
                        
                        <!-- Сообщения -->
                        <?php if ($error) { ?>
                            <div class="alert alert-danger alert-dismissible fade show">
                                <i class="fas fa-exclamation-triangle me-2"></i>
                                <?php echo nl2br(htmlspecialchars($error)); ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                            </div>
                        <?php } ?>
                        
                        <?php if ($success) { ?>
                            <div class="alert alert-success alert-dismissible fade show">
                                <i class="fas fa-check-circle me-2"></i>
                                <?php echo nl2br(htmlspecialchars($success)); ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                            </div>
                        <?php } ?>
                        
                        <?php if ($warning) { ?>
                            <div class="alert alert-warning alert-dismissible fade show">
                                <i class="fas fa-exclamation-circle me-2"></i>
                                <?php echo nl2br(htmlspecialchars($warning)); ?>
                                <button type="button" class="btn-close" data-bs-dismiss="alert"></button>
                            </div>
                        <?php } ?>

<script src="assets/js/installer.js"></script>

<script>
// Функция для смены языка
function changeLanguage(lang) {
    const form = document.createElement('form');
    form.method = 'POST';
    // Используем абсолютный путь от корня сайта
    form.action = '<?php echo $basePath; ?>/change-language.php';
    
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = 'lang';
    input.value = lang;
    
    form.appendChild(input);
    document.body.appendChild(form);
    form.submit();
}

// Отладка (можно убрать)
console.log('Installer loaded, basePath: <?php echo $basePath; ?>');
</script>
