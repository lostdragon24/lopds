<?php
// templates/admin/layout/header.php

$currentAction = $_GET['action'] ?? 'dashboard';
$scriptPath = $_SERVER['SCRIPT_NAME'];
$basePath = rtrim(dirname(dirname($scriptPath)), '/');

// Получаем информацию о языках
$detector = LanguageDetector::getInstance();
$currentLang = $detector->getCurrentLanguage();
$availableLangs = $detector->getAvailableLanguages();
?>
<!DOCTYPE html>
<html lang="<?php echo $currentLang; ?>">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title><?php echo __('admin_panel'); ?> | <?php echo Config::getSiteTitle(); ?></title>
    
    <!-- Bootstrap CSS -->
    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/css/bootstrap.min.css">
    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/css/all.min.css">
    <!-- Тема + стили админки -->
    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/theme.css?v=<?php echo @filemtime(__DIR__ . '/../../../css/theme.css'); ?>">
    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/admin.css?v=<?php echo @filemtime(__DIR__ . '/../../../css/admin.css'); ?>">

    <script>
    window.BASE_PATH = '<?php echo $basePath; ?>';
    window.ADMIN_LANG_CHANGING = '<?php echo __('changing_language'); ?>';
    </script>
    </head>
<body class="admin-page-<?php echo preg_replace('/[^a-z0-9_]/', '', strtolower($currentAction)); ?>">

<div class="wrapper">
    <!-- Боковое меню -->
    <div class="sidebar">
        <div class="p-3">
            <h5 class="text-white mb-4">
                <i class="fas fa-cogs me-2"></i>
                <?php echo __('admin_panel'); ?>
            </h5>
        </div>
        
        <nav class="nav flex-column">
            <a class="nav-link <?php echo 'dashboard' === $currentAction ? 'active' : ''; ?>" 
               href="?action=dashboard">
                <i class="fas fa-tachometer-alt"></i>
                <?php echo __('admin_dashboard'); ?>
            </a>
            
            <a class="nav-link <?php echo 'books' === $currentAction ? 'active' : ''; ?>" 
               href="?action=books">
                <i class="fas fa-book"></i>
                <?php echo __('admin_books'); ?>
            </a>
            
            <a class="nav-link <?php echo 'series' === $currentAction ? 'active' : ''; ?>"
   href="?action=series">
    <i class="fas fa-layer-group me-2"></i>
    <?php echo __('admin_series_title'); ?>
</a>

            <a class="nav-link <?php echo 'shelves' === $currentAction ? 'active' : ''; ?>"
   href="?action=shelves">
    <i class="fas fa-bookmark me-2"></i>
    <?php echo __('admin_shelves_title'); ?>
</a>

            <a class="nav-link <?php echo 'scanner' === $currentAction ? 'active' : ''; ?>" 
               href="?action=scanner">
                <i class="fas fa-robot"></i>
                <?php echo __('admin_scanner'); ?>
            </a>
            
            <a class="nav-link <?php echo 'database' === $currentAction ? 'active' : ''; ?>" 
               href="?action=database">
                <i class="fas fa-database"></i>
                <?php echo __('admin_database'); ?>
            </a>
            
            <a class="nav-link <?php echo 'settings' === $currentAction ? 'active' : ''; ?>" 
               href="?action=settings">
                <i class="fas fa-sliders-h"></i>
                <?php echo __('admin_settings'); ?>
            </a>
            
            <a class="nav-link <?php echo 'logs' === $currentAction ? 'active' : ''; ?>" 
               href="?action=logs">
                <i class="fas fa-history"></i>
                <?php echo __('admin_logs'); ?>
            </a>

         <a class="nav-link <?php echo 'library_backup' === $currentAction ? 'active' : ''; ?>" 
	    href="?action=library_backup">
	    <i class="fas fa-archive"></i>
	    <?php echo __('admin_library_backup'); ?>
    </a>


<a class="nav-link <?php echo 'author_deduplicate' === $currentAction ? 'active' : ''; ?>" 
   href="?action=author_deduplicate">
    <i class="fas fa-users-cog me-2"></i>
    <?php echo __('author_deduplicate_title'); ?>
</a>

<a class="nav-link <?php echo 'book_deduplicate' === $currentAction ? 'active' : ''; ?>"
   href="?action=book_deduplicate">
    <i class="fas fa-clone me-2"></i>
    <?php echo __('book_deduplicate_title'); ?>
</a>

<a class="nav-link <?php echo 'orphaned' === $currentAction ? 'active' : ''; ?>"
   href="?action=orphaned">
    <i class="fas fa-file-export me-2"></i>
    <?php echo __('orphaned_title'); ?>
</a>

<a class="nav-link <?php echo 'about' === $currentAction ? 'active' : ''; ?>" 
   href="?action=about_site">
    <i class="fas fa-info-circle me-2"></i>
    <?php echo __('about_title'); ?>
</a>



            <div class="border-top border-secondary my-3"></div>
            
            <a class="nav-link" href="../index.php" target="_blank">
                <i class="fas fa-external-link-alt"></i>
                <?php echo __('admin_go_to_site'); ?>
            </a>
            
            <a class="nav-link text-danger" href="?action=logout">
                <i class="fas fa-sign-out-alt"></i>
                <?php echo __('admin_logout'); ?>
            </a>
        </nav>
    </div>
    
    <!-- Основной контент -->
    <div class="content">
        <div class="navbar-top d-flex justify-content-between align-items-center">
            <h5 class="mb-0">
                <?php
                $titles = [
                    'dashboard' => __('admin_dashboard'),
                    'books' => __('admin_books'),
                    'scanner' => __('admin_scanner'),
                    'database' => __('admin_database'),
                    'settings' => __('admin_settings'),
                    'logs' => __('admin_logs'),
                ];
echo $titles[$currentAction] ?? __('admin_panel');
?>
            </h5>
            <div>
                <span class="badge bg-secondary me-2">
                    <i class="fas fa-user me-1"></i>
                    <?php echo __('admin_administrator'); ?>
                </span>
                <span class="badge bg-info">
                    <i class="fas fa-clock me-1"></i>
                    <?php echo date('d.m.Y H:i'); ?>
                </span>
                
                <!-- Переключатель языка -->
                <?php if (count($availableLangs) > 1) { ?>
                <div class="dropdown d-inline-block ms-2">
                    <button class="btn btn-sm btn-outline-secondary dropdown-toggle" type="button" 
                            data-bs-toggle="dropdown" aria-expanded="false">
                        <?php echo $detector->getLanguageFlag() . ' ' . $detector->getLanguageName(); ?>
                    </button>
                    <ul class="dropdown-menu dropdown-menu-end">
                        <?php foreach ($availableLangs as $lang) {
                            $langFlag = $detector->getLanguageFlag($lang);
                            $langName = $detector->getLanguageName($lang);
                            ?>
                        <li>
                            <a class="dropdown-item <?php echo $lang === $currentLang ? 'active' : ''; ?>" 
                               href="#" 
                               data-lang="<?php echo $lang; ?>">
                                <?php echo $langFlag . ' ' . $langName; ?>
                            </a>
                        </li>
                        <?php } ?>
                    </ul>
                </div>
                <?php } ?>
            </div>
        </div>
