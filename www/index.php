<?php
// index.php - с автодополнением в HERO и сайдбаре

define('LOPDS_ROOT', __DIR__);

require_once __DIR__ . '/init.php';
require_once 'config/config.php';
require_once 'lib/Database.php';
require_once 'lib/BookHelper.php';
require_once 'lib/PageCache.php';
require_once 'lib/DatabaseChecker.php';
require_once 'lib/Translator.php';

// ============================================
// ПРОВЕРКА БАЗЫ ДАННЫХ
// ============================================
$cacheKey = 'db_status_check_v2';
$status = Cache::get($cacheKey, 'statistics');

if (null === $status) {
    $checker = DatabaseChecker::getInstance();
    $status = $checker->getDetailedStatus();
    Cache::set($cacheKey, $status, 'statistics', 600);
}

if (!$status['database_available']) {
    $error = $status['error'] ?? __('error_database');
    require 'templates/maintenance.php';
    exit;
}

if (!$status['tables_exist']) {
    if (false === strpos($_SERVER['SCRIPT_NAME'], '/admin/')) {
        $error = __('error_init');
        require 'templates/maintenance.php';
        exit;
    }
    header('Location: install/index.php');
    exit;

}

// ============================================
// ИНИЦИАЛИЗАЦИЯ
// ============================================
$db = Database::getInstance();
if (!$db->isAvailable()) {
    $error = 'Database instance not available';
    require 'templates/maintenance.php';
    exit;
}

$fingerprint = $_COOKIE['device_fp'] ?? '';
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$searchQuery = $_GET['q'] ?? '';
$searchField = $_GET['field'] ?? 'all';
$itemsPerPage = Config::getItemsPerPage();

// ============================================
// ФИЛЬТРЫ
// ============================================
$filters = [
    'lang'   => $_GET['lang'] ?? null,
    'format' => $_GET['format'] ?? null,
    'sort'   => $_GET['sort'] ?? 'new',
    'genre'  => $_GET['genre'] ?? null,
    'author' => $_GET['author'] ?? null,
    'series' => $_GET['series'] ?? null,
    'year'   => $_GET['year'] ?? null,
];

$currentGenre  = $filters['genre'] ?? '';
$currentAuthor = $filters['author'] ?? '';
$currentSeries = $filters['series'] ?? '';

// ============================================
// ВЫБОР ЛОГИКИ
// ============================================
$hasActiveFilters = !empty($currentGenre)
                 || !empty($currentAuthor)
                 || !empty($currentSeries)
                 || !empty($filters['lang'])
                 || !empty($filters['format'])
                 || !empty($filters['year']);

if (!empty($searchQuery)) {
    // ПЕРВЫМ — поиск (с фильтрами внутри)
    $books = $db->searchBooks($searchQuery, $searchField, $page, $itemsPerPage, $filters);
    $totalBooks = $db->getSearchCount($searchQuery, $searchField, $filters);
    $isSearch = true;
} elseif ($hasActiveFilters) {
    $books = $db->getFilteredBooks($filters, $page, $itemsPerPage);
    $totalBooks = $db->getFilteredBooksCount($filters);
    $isSearch = true;
} else {
    $books = $db->getRecentBooks($itemsPerPage, ($page - 1) * $itemsPerPage, $filters);
    $totalBooks = $db->getTotalBooksCount();
    $isSearch = false;
}

// ============================================
// ГРУППИРОВКА ПО СЕРИЯМ (Этап 1: сущность series)
// ============================================
$groupSeries = ('series' === ($_GET['group'] ?? ''));
$seriesIdMap = [];
$seriesNormalizer = null;
if ($groupSeries && !empty($books)) {
    // Сортируем книги так, чтобы книги одной серии шли подряд
    // (без серии — в конце), затем по номеру и названию.
    usort($books, static function ($a, $b) {
        $sa = trim((string) ($a['series'] ?? ''));
        $sb = trim((string) ($b['series'] ?? ''));
        if (('' === $sa) !== ('' === $sb)) {
            return '' === $sa ? 1 : -1;
        }
        $c = strcasecmp($sa, $sb);
        if (0 !== $c) {
            return $c;
        }
        $na = (int) ($a['series_number'] ?? 0);
        $nb = (int) ($b['series_number'] ?? 0);
        if ($na !== $nb) {
            return $na <=> $nb;
        }

        return strcasecmp((string) ($a['title'] ?? ''), (string) ($b['title'] ?? ''));
    });

    // Карта нормализованных имён в id серий — для ссылок в заголовках групп.
    try {
        require_once 'lib/SeriesManager.php';
        $sm = new SeriesManager();
        $norms = [];
        foreach ($books as $b) {
            $n = trim((string) ($b['series'] ?? ''));
            if ('' !== $n) {
                $norms[$sm->normalizeName($n)] = true;
            }
        }
        $seriesIdMap = $sm->getSeriesIdMap(array_keys($norms));
        $seriesNormalizer = $sm;
    } catch (Throwable $e) {
        $seriesIdMap = [];
    }
}
$totalPages = ceil($totalBooks / $itemsPerPage);

// ============================================
// СЕРИИ АВТОРА (Этап 4: m:n автор ↔ серия)
// ============================================
// Показываем на странице автора — как при фильтре ?author=, так и при
// поиске ?field=author&q=.
$authorSeries = [];
$authorSeriesTotal = 0;
$authorForSeries = '';
if ('' !== $currentAuthor) {
    $authorForSeries = $currentAuthor;
} elseif ('author' === $searchField && '' !== trim($searchQuery)) {
    $authorForSeries = $searchQuery;
}
if ('' !== $authorForSeries) {
    try {
        require_once 'lib/SeriesManager.php';
        require_once 'lib/SeriesCard.php';
        $sm = new SeriesManager();
        $authorSeries = $sm->getSeriesForAuthor($authorForSeries, 12);
        $authorSeriesTotal = count($authorSeries) < 12
            ? count($authorSeries)
            : $sm->getSeriesCountForAuthor($authorForSeries);
    } catch (Throwable $e) {
        $authorSeries = [];
        $authorSeriesTotal = 0;
    }
}

// ============================================
// ДОПОЛНИТЕЛЬНЫЕ ДАННЫЕ
// ============================================
$bookIds = array_column($books, 'id');
$ratings = [];
$userFavorites = [];
$readBooks = [];

if (!empty($bookIds)) {
    $ratings = $db->getRatingsForBooks($bookIds);
    $userFavorites = $db->getFavoritesForBooks($bookIds, $fingerprint ?: $_SERVER['REMOTE_ADDR']);
    $readBooks = $fingerprint ? $db->getReadBooksForBooks($bookIds, $fingerprint) : [];
}

// Статистика
$stats = Cache::get('collection_stats_sidebar', 'statistics');
if (null === $stats) {
    $stats = $db->getSidebarStats();
    Cache::set('collection_stats_sidebar', $stats, 'statistics', 3600);
}

// Продолжить чтение
$continueBooks = [];
if ($fingerprint) {
    $continueBooks = $db->getContinueReading($fingerprint, 4);
    if (!empty($continueBooks)) {
        // Дополняем карту прочитанных книг данными из блока «Продолжить чтение»
        $readBooks += $db->getReadBooksForBooks(array_column($continueBooks, 'id'), $fingerprint);
    }
}

// ============================================
// УМНЫЕ ПОЛКИ (Smart Shelves) — карусели на главной
// ============================================
$homeShelves = [];
if (!$isSearch && !$hasActiveFilters) {
    try {
        require_once 'lib/SmartShelves.php';
        require_once 'lib/ShelfCard.php';
        $smartShelves = new SmartShelves();
        $smartShelves->ensureSchema();
        $shelfFp = SmartShelves::currentFingerprint();
        foreach ($smartShelves->listHomeShelves($shelfFp) as $sh) {
            $shBooks = $smartShelves->getShelfBooksCached($sh, SmartShelves::HOME_LIMIT, 0, $shelfFp);
            if (empty($shBooks)) {
                continue;
            }
            $homeShelves[] = ['shelf' => $sh, 'books' => $shBooks];
        }
    } catch (Throwable $e) {
        $homeShelves = [];
    }
}

// Случайные книги для HERO
$randomKey = 'random_books_v2';
$randomBooks = Cache::get($randomKey, 'statistics');
if (null === $randomBooks || count($randomBooks) < 5) {
    try {
        $randomBooks = $db->getRandomBooks(6);
        if (!empty($randomBooks)) {
            Cache::set($randomKey, $randomBooks, 'statistics', 3600);
        }
    } catch (Exception $e) {
        $randomBooks = [];
    }
}

// Список жанров
$genresList = Cache::get('genres_list_sidebar', 'statistics');
if (null === $genresList) {
    try {
        $stmt = $db->getConnection()->query("
            SELECT genre, COUNT(*) as count
            FROM books
            WHERE genre IS NOT NULL AND genre != ''
            GROUP BY genre
            ORDER BY count DESC
            LIMIT 40
        ");
        $genresList = $stmt->fetchAll();
        Cache::set('genres_list_sidebar', $genresList, 'statistics', 3600);
    } catch (Exception $e) {
        $genresList = [];
    }
}

// Список авторов
$authorsList = Cache::get('authors_list_sidebar', 'statistics');
if (null === $authorsList) {
    try {
        $stmt = $db->getConnection()->query("
            SELECT author, COUNT(*) as count
            FROM books
            WHERE author IS NOT NULL AND author != ''
            GROUP BY author
            ORDER BY count DESC, author ASC
            LIMIT 30
        ");
        $authorsList = $stmt->fetchAll();
        Cache::set('authors_list_sidebar', $authorsList, 'statistics', 3600);
    } catch (Exception $e) {
        $authorsList = [];
    }
}

require 'templates/header.php';
?>

<!-- ============================================
     HERO-СЕКЦИЯ
     ============================================ -->
<div class="hero-section text-center">
    <div class="container">
        <div class="row align-items-center">
            <div class="col-lg-7">
                <h1 class="display-4 mb-2">
                    <i class="fas fa-book-open me-3"></i>
                    <?php echo htmlspecialchars(Config::getSiteTitle()); ?>
                </h1>
                <p class="lead mb-3"><?php echo __('footer_tagline'); ?></p>

                <!-- Поиск в HERO -->
                <div class="search-box mx-auto">
                    <form method="get" action="index.php" id="heroSearchForm" autocomplete="off">
                        <div class="input-group">
                            <input type="text"
                                   class="form-control"
                                   name="q"
                                   id="heroSearchInput"
                                   value="<?php echo htmlspecialchars($searchQuery); ?>"
                                   placeholder="<?php echo __('search_placeholder'); ?>"
                                   aria-label="Поиск книг"
                                   autocomplete="off">
                            <button class="btn" type="submit">
                                <i class="fas fa-search"></i>
                            </button>
                        </div>
                    </form>
                </div>
            </div>
            <div class="col-lg-5 d-none d-lg-block">
                <?php if (!empty($randomBooks)) { ?>
                <div class="random-covers">
                    <?php foreach (array_slice($randomBooks, 0, 5) as $book) { ?>
                    <a href="book_detail.php?id=<?php echo $book['id']; ?>"
                       class="random-cover-link"
                       title="<?php echo htmlspecialchars($book['title']); ?>">
                        <img src="./api/cover.php?id=<?php echo $book['id']; ?>&thumb=1"
                             alt="<?php echo htmlspecialchars($book['title']); ?>"
                             class="random-cover-img"
                             loading="lazy"
                             onerror="this.style.display='none'">
                    </a>
                    <?php } ?>
                </div>
                <?php } ?>
            </div>
        </div>
    </div>
</div>

<!-- ВЫПАДАЮЩИЙ СПИСОК HERO — ВНЕ HERO-СЕКЦИИ, чтобы overflow:hidden не обрезал -->
<div id="heroSearchSuggestions" class="hero-suggestions" style="display: none;"></div>

<!-- ============================================
     ОСНОВНАЯ ОБЛАСТЬ
     ============================================ -->
<div class="row">

    <!-- ============================================
         БОКОВАЯ ПАНЕЛЬ
         ============================================ -->
    <div class="col-lg-3 order-lg-1 mb-4">

        <!-- БЛОК ПОИСКА (только при активном поиске/фильтре) -->
        <?php if ($isSearch) { ?>
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <h5 class="card-title">
                    <i class="fas fa-search me-2 text-primary"></i>
                    <?php echo __('search'); ?>
                </h5>

                <form method="get" action="index.php" id="sidebarSearchForm" autocomplete="off">
    <!-- Скрытые поля: сохраняем активные фильтры -->
    <?php if (!empty($currentGenre)) { ?>
        <input type="hidden" name="genre" value="<?php echo htmlspecialchars($currentGenre); ?>">
    <?php } ?>
    <?php if (!empty($currentAuthor)) { ?>
        <input type="hidden" name="author" value="<?php echo htmlspecialchars($currentAuthor); ?>">
    <?php } ?>
    <?php if (!empty($currentSeries)) { ?>
        <input type="hidden" name="series" value="<?php echo htmlspecialchars($currentSeries); ?>">
    <?php } ?>
    <?php if (!empty($filters['lang'])) { ?>
        <input type="hidden" name="lang" value="<?php echo htmlspecialchars($filters['lang']); ?>">
    <?php } ?>
    <?php if (!empty($filters['format'])) { ?>
        <input type="hidden" name="format" value="<?php echo htmlspecialchars($filters['format']); ?>">
    <?php } ?>
    <?php if (!empty($filters['sort']) && 'new' !== $filters['sort']) { ?>
        <input type="hidden" name="sort" value="<?php echo htmlspecialchars($filters['sort']); ?>">
    <?php } ?>

    <div class="mb-2">
        <input type="text" class="form-control" name="q"
               id="sidebarSearchInput"
               value="<?php echo htmlspecialchars($searchQuery); ?>"
               placeholder="<?php echo __('search_placeholder'); ?>"
               autocomplete="off">
    </div>
    <div class="mb-2">
        <select class="form-select form-select-sm" name="field" id="sidebarSearchField">
            <option value="all"    <?php echo 'all' === $searchField ? 'selected' : ''; ?>><?php echo __('search_all'); ?></option>
            <option value="title"  <?php echo 'title' === $searchField ? 'selected' : ''; ?>><?php echo __('search_title'); ?></option>
            <option value="author" <?php echo 'author' === $searchField ? 'selected' : ''; ?>><?php echo __('search_author'); ?></option>
            <option value="genre"  <?php echo 'genre' === $searchField ? 'selected' : ''; ?>><?php echo __('search_genre'); ?></option>
            <option value="series" <?php echo 'series' === $searchField ? 'selected' : ''; ?>><?php echo __('search_series'); ?></option>
        </select>
    </div>
    <button type="submit" class="btn btn-primary btn-sm w-100">
        <i class="fas fa-search me-1"></i><?php echo __('search_button'); ?>
    </button>
</form>

            </div>
        </div>
        <?php } ?>

        <!-- СТАТИСТИКА -->
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <h5 class="card-title">
                    <i class="fas fa-chart-bar me-2 text-success"></i>
                    <?php echo __('stats'); ?>
                </h5>
                <div class="d-flex justify-content-between py-1 border-bottom">
                    <span class="text-muted small"><?php echo __('stats_total_books'); ?></span>
                    <span class="text-muted"><?php echo number_format($stats['total_books'] ?? 0, 0, '', ' '); ?></span>
                </div>
                <div class="d-flex justify-content-between py-1 border-bottom">
                    <span class="text-muted small"><?php echo __('stats_total_authors'); ?></span>
                    <span class="text-muted"><?php echo number_format($stats['total_authors'] ?? 0, 0, '', ' '); ?></span>
                </div>
                <div class="d-flex justify-content-between py-1 border-bottom">
                    <span class="text-muted small"><?php echo __('stats_total_genres'); ?></span>
                    <span class="text-muted"><?php echo number_format($stats['total_genres'] ?? 0, 0, '', ' '); ?></span>
                </div>
                <div class="d-flex justify-content-between py-1 border-bottom">
                    <span class="text-muted small"><?php echo __('stats_total_ratings'); ?></span>
                    <span class="text-muted"><?php echo number_format($stats['total_ratings'] ?? 0, 0, '', ' '); ?></span>
                </div>
                <hr class="my-2">
                <div class="text-center">
                    <small class="text-muted">
                        <i class="far fa-calendar-alt me-1"></i>
                        <?php echo __('last_update'); ?>
                        <?php echo date('d.m.Y', strtotime($stats['last_update'] ?? date('Y-m-d'))); ?>
                    </small>
                </div>
            </div>
        </div>

        <!-- ФИЛЬТР ПО ЖАНРАМ -->
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <h5 class="card-title d-flex justify-content-between align-items-center">
                    <span>
                        <i class="fas fa-tags me-2 text-primary"></i>
                        <?php echo __('book_genre'); ?>
                    </span>
                    <?php if ($currentGenre) { ?>
                    <a href="?<?php echo http_build_query(array_merge($_GET, ['genre' => null, 'page' => null])); ?>"
                       class="btn btn-sm btn-outline-secondary" title="Сбросить">
                        <i class="fas fa-times"></i>
                    </a>
                    <?php } ?>
                </h5>
                <div class="genre-cloud">
                    <?php if (empty($genresList)) { ?>
                        <span class="text-muted small">Нет жанров</span>
                    <?php } else { ?>
                        <?php foreach ($genresList as $genre) {
                            $genreCode = $genre['genre'];
                            $genreName = $db->getReadableGenre($genreCode) ?: $genreCode;
                            $count = $genre['count'];
                            $isActive = ($currentGenre === $genreCode);

                            $maxCount = $genresList[0]['count'] ?? 1;
                            $size = 0.7 + ($count / $maxCount) * 0.2;
                            $size = min(1.2, max(0.7, $size));
                            ?>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['genre' => $genreCode, 'page' => null])); ?>"
                           class="genre-tag <?php echo $isActive ? 'active' : ''; ?>"
                           style="font-size: <?php echo $size; ?>rem;"
                           title="<?php echo htmlspecialchars($genreName); ?> (<?php echo $count; ?>)">
                            <?php echo htmlspecialchars(mb_substr($genreName, 0, 20)); ?>
                            <span class="genre-count"><?php echo $count; ?></span>
                        </a>
                        <?php } ?>
                    <?php } ?>
                </div>
            </div>
        </div>

        <!-- ФИЛЬТР ПО АВТОРАМ -->
        <div class="card shadow-sm mb-4">
            <div class="card-body">
                <h5 class="card-title d-flex justify-content-between align-items-center">
                    <span>
                        <i class="fas fa-user-edit me-2 text-success"></i>
                        <?php echo __('book_author'); ?>
                    </span>
                    <?php if ($currentAuthor) { ?>
                    <a href="?<?php echo http_build_query(array_merge($_GET, ['author' => null, 'page' => null])); ?>"
                       class="btn btn-sm btn-outline-secondary" title="Сбросить">
                        <i class="fas fa-times"></i>
                    </a>
                    <?php } ?>
                </h5>
                <div class="author-cloud">
                    <?php if (empty($authorsList)) { ?>
                        <span class="text-muted small">Нет авторов</span>
                    <?php } else { ?>
                        <?php foreach ($authorsList as $author) {
                            $authorName = $author['author'];
                            $count = $author['count'];
                            $isActive = ($currentAuthor === $authorName);

                            $maxCount = $authorsList[0]['count'] ?? 1;
                            $size = 0.7 + ($count / $maxCount) * 0.2;
                            $size = min(1.2, max(0.7, $size));
                            ?>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['author' => $authorName, 'page' => null])); ?>"
                           class="author-tag <?php echo $isActive ? 'active' : ''; ?>"
                           style="font-size: <?php echo $size; ?>rem;"
                           title="<?php echo htmlspecialchars($authorName); ?> (<?php echo $count; ?>)">
                            <?php echo htmlspecialchars(mb_substr($authorName, 0, 20)); ?>
                            <span class="author-count"><?php echo $count; ?></span>
                        </a>
                        <?php } ?>
                    <?php } ?>
                </div>
            </div>
        </div>
    </div>

    <!-- ============================================
         ОСНОВНАЯ ОБЛАСТЬ
         ============================================ -->
    <div class="col-lg-9 order-lg-2">

        <!-- ПРОДОЛЖИТЬ ЧТЕНИЕ -->
        <?php if (!empty($continueBooks) && !$isSearch) { ?>
        <div class="continue-reading">
            <div class="d-flex align-items-center mb-3">
                <i class="fas fa-clock text-primary me-2 fa-lg"></i>
                <h5 class="section-title mb-0">📖 <?php echo __('continue_reading'); ?></h5>
                <span class="badge bg-primary ms-2"><?php echo count($continueBooks); ?></span>
                <div class="ms-auto">
                    <a href="bookmarks.php" class="btn btn-sm btn-outline-secondary">
                        <?php echo __('bookmarks'); ?> <i class="fas fa-arrow-right ms-1"></i>
                    </a>
                </div>
            </div>
            <div class="row g-2">
                <?php foreach ($continueBooks as $book) { ?>
                <div class="col-6 col-md-4 col-lg-3">
                    <a href="reader.php?id=<?php echo $book['id']; ?>&page=<?php echo max(1, $book['page_number'] ?? 1); ?>"
                       class="continue-card">
                        <img src="./api/cover.php?id=<?php echo $book['id']; ?>&thumb=1"
                             class="card-img-top"
                             alt="<?php echo htmlspecialchars($book['title']); ?>"
                             loading="lazy"
                             onerror="this.src='data:image/svg+xml,%3Csvg xmlns=%22http://www.w3.org/2000/svg%22 width=%22200%22 height=%22140%22%3E%3Crect width=%22200%22 height=%22140%22 fill=%22%23f0f0f0%22/%3E%3C/svg%3E'">
                        <div class="p-2">
                            <div class="small text-truncate">
                                <strong><?php echo htmlspecialchars(mb_substr($book['title'] ?: __('book_untitled'), 0, 25)); ?></strong>
                            </div>
                            <div class="d-flex justify-content-between align-items-center">
                                <small class="text-muted text-truncate">
                                    <?php echo htmlspecialchars(mb_substr($book['author'] ?: '', 0, 20)); ?>
                                </small>
                                <?php if (isset($readBooks[$book['id']]) || ($book['percentage'] ?? 0) >= 100) { ?>
                                    <span class="badge bg-success small"><i class="fas fa-check me-1"></i><?php echo __('read_finished'); ?></span>
                                <?php } else { ?>
                                    <span class="badge bg-primary small"><?php echo round($book['percentage'] ?? 0); ?>%</span>
                                <?php } ?>
                            </div>
                            <div class="progress mt-1">
                                <div class="progress-bar" style="width: <?php echo min(100, $book['percentage'] ?? 0); ?>%"></div>
                            </div>
                        </div>
                    </a>
                </div>
                <?php } ?>
            </div>
        </div>
        <?php } ?>

        <!-- УМНЫЕ ПОЛКИ (Smart Shelves) -->
        <?php foreach ($homeShelves as $hs) {
            echo renderShelfCarousel($hs['shelf'], $hs['books'], $basePath);
        } ?>

        <!-- ЗАГОЛОВОК -->
        <div class="d-flex flex-wrap justify-content-between align-items-center mb-3">
            <div>
                <?php if (!empty($currentGenre) && !empty($currentAuthor)) {
                    $genreName = $db->getReadableGenre($currentGenre) ?: $currentGenre; ?>
                    <h4 class="mb-0">
                        <i class="fas fa-filter text-primary me-2"></i>
                        <?php echo htmlspecialchars($genreName); ?> — <?php echo htmlspecialchars(mb_substr($currentAuthor, 0, 30)); ?>
                        <small class="text-muted ms-2" id="booksCount">
                            (<?php echo number_format($totalBooks, 0, '', ' '); ?> <?php echo __('books'); ?>)
                        </small>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['genre' => null, 'author' => null, 'series' => null, 'page' => null])); ?>"
                           class="btn btn-sm btn-outline-secondary ms-2">
                            <i class="fas fa-times me-1"></i><?php echo __('filter_reset'); ?>
                        </a>
                    </h4>
                <?php } elseif (!empty($currentGenre)) {
                    $genreName = $db->getReadableGenre($currentGenre) ?: $currentGenre; ?>
                    <h4 class="mb-0">
                        <i class="fas fa-tag text-primary me-2"></i>
                        <?php echo htmlspecialchars($genreName); ?>
                        <small class="text-muted ms-2" id="booksCount">
                            (<?php echo number_format($totalBooks, 0, '', ' '); ?> <?php echo __('books'); ?>)
                        </small>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['genre' => null, 'page' => null])); ?>"
                           class="btn btn-sm btn-outline-secondary ms-2">
                            <i class="fas fa-times me-1"></i><?php echo __('filter_reset'); ?>
                        </a>
                    </h4>
                <?php } elseif (!empty($currentAuthor)) { ?>
                    <h4 class="mb-0">
                        <i class="fas fa-user-edit text-success me-2"></i>
                        <?php echo htmlspecialchars(mb_substr($currentAuthor, 0, 40)); ?>
                        <small class="text-muted ms-2" id="booksCount">
                            (<?php echo number_format($totalBooks, 0, '', ' '); ?> <?php echo __('books'); ?>)
                        </small>
                        <a href="?<?php echo http_build_query(array_merge($_GET, ['author' => null, 'page' => null])); ?>"
                           class="btn btn-sm btn-outline-secondary ms-2">
                            <i class="fas fa-times me-1"></i><?php echo __('filter_reset'); ?>
                        </a>
                    </h4>
                <?php } elseif ($isSearch && !empty($searchQuery)) { ?>
                    <h4 class="mb-0">
                        <i class="fas fa-search text-primary me-2"></i>
                        <?php echo sprintf(__('search_results_for'), htmlspecialchars($searchQuery)); ?>
                        <small class="text-muted ms-2" id="booksCount">
                            (<?php echo number_format($totalBooks, 0, '', ' '); ?>)
                        </small>
                    </h4>
                <?php } else { ?>
                    <h4 class="mb-0">
                        <i class="fas fa-clock text-primary me-2"></i>
                        <?php echo __('recent_books'); ?>
                        <small class="text-muted ms-2" id="booksCount">
                            (<?php echo number_format($totalBooks, 0, '', ' '); ?>)
                        </small>
                    </h4>
                <?php } ?>
            </div>

            <div class="d-flex gap-2 align-items-center">
                <div class="btn-group btn-group-sm" role="group">
                    <button type="button" class="btn btn-outline-secondary active" id="gridViewBtn" title="<?php echo __('grid_view'); ?>">
                        <i class="fas fa-th"></i>
                    </button>
                    <button type="button" class="btn btn-outline-secondary" id="listViewBtn" title="<?php echo __('list_view'); ?>">
                        <i class="fas fa-list"></i>
                    </button>
                </div>
                <a href="?<?php echo htmlspecialchars(http_build_query(array_merge($_GET, ['group' => $groupSeries ? null : 'series', 'page' => null]))); ?>"
                   class="btn btn-sm <?php echo $groupSeries ? 'btn-primary' : 'btn-outline-secondary'; ?>"
                   title="<?php echo __('catalog_group_by_series'); ?>">
                    <i class="fas fa-layer-group"></i>
                </a>
                <select class="form-select form-select-sm" id="sortSelect" style="width: auto;">
                    <option value="new"    <?php echo ($filters['sort'] ?? 'new') === 'new' ? 'selected' : ''; ?>><?php echo __('sort_newest'); ?></option>
                    <option value="title"  <?php echo ($filters['sort'] ?? 'new') === 'title' ? 'selected' : ''; ?>><?php echo __('sort_by_title'); ?></option>
                    <option value="author" <?php echo ($filters['sort'] ?? 'new') === 'author' ? 'selected' : ''; ?>><?php echo __('sort_by_author'); ?></option>
                </select>
            </div>
        </div>

        <!-- СЕРИИ АВТОРА (m:n) -->
        <?php if (!empty($authorSeries)) {
            $seriesBasePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
            ?>
        <div class="author-series mb-4">
            <div class="d-flex align-items-center mb-3">
                <i class="fas fa-layer-group text-primary me-2 fa-lg"></i>
                <h5 class="section-title mb-0"><?php echo __('author_series'); ?></h5>
                <span class="badge bg-primary ms-2"><?php echo (int) $authorSeriesTotal; ?></span>
                <?php if ($authorSeriesTotal > count($authorSeries)) { ?>
                <small class="text-muted ms-2">
                    <?php echo htmlspecialchars(sprintf(__('author_series_shown'), count($authorSeries), $authorSeriesTotal)); ?>
                </small>
                <?php } ?>
            </div>
            <div class="row g-3">
                <?php foreach ($authorSeries as $s) {
                    $abc = (int) ($s['author_books_count'] ?? 0);
                    $extra = $abc > 0
                        ? '<span class="badge bg-info text-dark ms-1">' . sprintf(__('series_author_books'), $abc) . '</span>'
                        : '';
                    echo renderSeriesCard($s, $seriesBasePath, $extra);
                } ?>
            </div>
        </div>
        <?php } ?>

        <!-- СЕТКА КНИГ -->
        <?php if (empty($books)) { ?>
            <div class="text-center py-5">
                <i class="fas fa-book-open fa-4x text-muted mb-3"></i>
                <h4 class="text-muted">
                    <?php if ($isSearch) { ?>
                        <?php echo sprintf(__('search_no_results'), htmlspecialchars($searchQuery)); ?>
                    <?php } else { ?>
                        <?php echo __('catalog_empty'); ?>
                    <?php } ?>
                </h4>
                <?php if ($isSearch) { ?>
                    <a href="index.php" class="btn btn-primary mt-3">
                        <i class="fas fa-arrow-left me-2"></i><?php echo __('back_to_list'); ?>
                    </a>
                <?php } ?>
            </div>
        <?php } else { ?>
            <div class="row g-3" id="booksGrid">
                <?php $groupCurrent = null;
            foreach ($books as $book) {
                $bookId = $book['id'];
                $rating = $ratings[$bookId] ?? ['votes' => 0, 'average' => 0, 'average_rounded' => 0];
                $isFavorite = isset($userFavorites[$bookId]);

                // Заголовок группы при группировке по сериям (Этап 1).
                if ($groupSeries) {
                    $gName = trim((string) ($book['series'] ?? ''));
                    $gKey = '' === $gName ? '__none__' : $gName;
                    if ($gKey !== $groupCurrent) {
                        $groupCurrent = $gKey;
                        $gNorm = ($seriesNormalizer && '' !== $gName) ? $seriesNormalizer->normalizeName($gName) : '';
                        $gId = ($gNorm && isset($seriesIdMap[$gNorm])) ? (int) $seriesIdMap[$gNorm] : 0;
                        echo '<div class="col-12 mt-4 mb-1 group-header">';
                        echo '<h5 class="d-flex align-items-center mb-0">';
                        echo '<i class="fas fa-layer-group text-primary me-2"></i>';
                        if ('' === $gName) {
                            echo '<span class="text-muted">' . htmlspecialchars(__('catalog_group_no_series'), ENT_QUOTES, 'UTF-8') . '</span>';
                        } elseif ($gId > 0) {
                            echo '<a href="series.php?id=' . $gId . '" class="text-decoration-none">'
                                . htmlspecialchars($gName, ENT_QUOTES, 'UTF-8') . '</a>';
                        } else {
                            echo '<span>' . htmlspecialchars($gName, ENT_QUOTES, 'UTF-8') . '</span>';
                        }
                        echo '</h5></div>';
                    }
                }

                $readableGenre = '';
                if (!empty($book['genre'])) {
                    $readableGenre = $db->getReadableGenre($book['genre']);
                    if (empty($readableGenre)) {
                        $readableGenre = $book['genre'];
                    }
                }

                $title = htmlspecialchars($book['title'] ?: __('book_untitled'), ENT_QUOTES, 'UTF-8');
                $author = htmlspecialchars($book['author'] ?: '', ENT_QUOTES, 'UTF-8');
                $genre = htmlspecialchars($readableGenre ?: '', ENT_QUOTES, 'UTF-8');
                $authorUrl = urlencode($book['author'] ?? '');
                $fileType = strtoupper(htmlspecialchars($book['file_type'] ?: '?', ENT_QUOTES, 'UTF-8'));
                $addedDate = date('d.m.Y', strtotime($book['added_date']));
                $series = htmlspecialchars(mb_substr($book['series'] ?? '', 0, 20), ENT_QUOTES, 'UTF-8');
                $hasArchive = !empty($book['archive_path']);

                $ratingHtml = '';
                if ($rating['votes'] > 0) {
                    $avgRounded = (float) $rating['average_rounded'];
                    for ($i = 1; $i <= 5; ++$i) {
                        if ($i <= floor($avgRounded)) {
                            $ratingHtml .= '<i class="fas fa-star text-warning" style="font-size: 0.65em;"></i>';
                        } elseif ($i - 0.5 <= $avgRounded) {
                            $ratingHtml .= '<i class="fas fa-star-half-alt text-warning" style="font-size: 0.65em;"></i>';
                        } else {
                            $ratingHtml .= '<i class="far fa-star text-warning" style="font-size: 0.65em;"></i>';
                        }
                    }
                    $ratingHtml .= ' <small class="text-muted ms-1">' . number_format((float)$rating['average'], 1) . '</small>';
                } else {
                    $ratingHtml = '<small class="text-muted">—</small>';
                }

                $favBtnClass = $isFavorite ? 'btn-danger' : 'btn-outline-danger';
                $favIconClass = $isFavorite ? 'fas' : 'far';
                $favTitle = $isFavorite ? __('favorites_remove') : __('favorites_add');
                $listFavClass = $isFavorite ? 'active' : '';
                ?>
                    <div class="col-6 col-md-4 col-lg-3 book-item" data-id="<?php echo $bookId; ?>">
                        <div class="card book-card shadow-sm">
                            <div class="book-cover-wrapper">
                                <a href="book_detail.php?id=<?php echo $bookId; ?>" class="text-decoration-none">
                                    <img src="./api/cover.php?id=<?php echo $bookId; ?>&thumb=1"
                                         class="book-cover-img"
                                         alt="<?php echo $title; ?>"
                                         loading="lazy"
                                         onerror="this.style.display='none'; this.parentElement.querySelector('.book-cover-placeholder').style.display='flex'">
                                    <div class="book-cover-placeholder" style="display: none;">
                                        <div class="text-center text-muted">
                                            <i class="fas fa-book fa-3x"></i>
                                            <p class="small mb-0">No Cover</p>
                                        </div>
                                    </div>
                                </a>

                                <div class="cover-actions">
                                    <?php if (Config::isDownloadEnabled()) { ?>
                                    <a href="./api/download.php?id=<?php echo $bookId; ?>" class="btn btn-sm btn-success cover-btn" title="Скачать">
                                        <i class="fas fa-download"></i>
                                    </a>
                                    <?php } ?>
                                    <a href="reader.php?id=<?php echo $bookId; ?>" class="btn btn-sm btn-primary cover-btn" title="Читать">
                                        <i class="fas fa-book-open"></i>
                                    </a>
                                    <button class="btn btn-sm <?php echo $favBtnClass; ?> cover-btn favorite-btn"
                                            data-book-id="<?php echo $bookId; ?>"
                                            title="<?php echo $favTitle; ?>">
                                        <i class="<?php echo $favIconClass; ?> fa-heart"></i>
                                    </button>
                                </div>

                                <span class="format-badge badge bg-dark"><?php echo $fileType; ?></span>
                                <?php if ($hasArchive) { ?>
                                <span class="archive-badge badge bg-secondary"><i class="fas fa-archive"></i></span>
                                <?php } ?>
                                <?php if (isset($readBooks[$bookId])) { ?>
                                <span class="read-badge" title="<?php echo __('read_finished'); ?>"><i class="fas fa-check"></i> <?php echo __('read_finished'); ?></span>
                                <?php } ?>
                            </div>

                            <div class="card-body p-2">
                                <div class="book-info">
                                    <h6 class="card-title mb-1 text-truncate">
                                        <a href="book_detail.php?id=<?php echo $bookId; ?>" class="text-decoration-none"><?php echo $title; ?></a>
                                    </h6>
                                    <p class="card-text small text-muted text-truncate mb-1">
                                        <?php if ($author) { ?>
                                            <a href="index.php?author=<?php echo $authorUrl; ?>" class="text-decoration-none"><?php echo $author; ?></a>
                                        <?php } else { ?>
                                            <span class="text-muted"><?php echo __('book_unknown_author'); ?></span>
                                        <?php } ?>
                                    </p>
                                    <?php if ($genre) { ?>
                                    <p class="card-text small text-muted text-truncate mb-1">
                                        <i class="fas fa-tag me-1" style="font-size: 0.65em;"></i><?php echo $genre; ?>
                                    </p>
                                    <?php } ?>
                                    <div class="book-rating-mini" id="rating-<?php echo $bookId; ?>" data-book-id="<?php echo $bookId; ?>">
                                        <?php echo $ratingHtml; ?>
                                    </div>
                                </div>

                                <div class="list-meta d-none">
                                    <span class="badge bg-light text-dark border"><?php echo $fileType; ?></span>
                                    <span><i class="far fa-calendar-alt me-1"></i><?php echo $addedDate; ?></span>
                                    <?php if ($series) { ?>
                                    <span class="text-truncate" style="max-width:120px;"><i class="fas fa-bookmark me-1"></i><?php echo $series; ?></span>
                                    <?php } ?>
                                </div>

                                <div class="list-actions">
                                    <?php if (Config::isDownloadEnabled()) { ?>
                                    <a href="./api/download.php?id=<?php echo $bookId; ?>" class="btn btn-download" title="Скачать">
                                        <i class="fas fa-download"></i>
                                    </a>
                                    <?php } ?>
                                    <a href="reader.php?id=<?php echo $bookId; ?>" class="btn btn-read" title="Читать">
                                        <i class="fas fa-book-open"></i>
                                    </a>
                                    <button class="btn btn-favorite <?php echo $listFavClass; ?> favorite-btn"
                                            data-book-id="<?php echo $bookId; ?>"
                                            title="<?php echo $favTitle; ?>">
                                        <i class="<?php echo $favIconClass; ?> fa-heart"></i>
                                    </button>
                                </div>
                            </div>
                        </div>
                    </div>
                <?php } ?>
            </div>

            <!-- ЗАГРУЗКА -->
            <div id="loadingIndicator" class="text-center py-4" style="display: none;">
                <div class="spinner-border text-primary" role="status">
                    <span class="visually-hidden"><?php echo __('reader_loading'); ?></span>
                </div>
                <p class="text-muted mt-2"><?php echo __('reader_loading'); ?></p>
            </div>

            <div class="text-center mt-3" id="loadMoreContainer">
                <button class="btn btn-outline-primary" id="loadMoreBtn" style="display: none;">
                    <i class="fas fa-chevron-down me-2"></i><?php echo __('show_more'); ?>
                </button>
            </div>

            <div id="endMessage" class="text-center text-muted py-3" style="display: none;">
                <i class="fas fa-check-circle me-2"></i><?php echo __('all_books_loaded'); ?>
            </div>

            <!-- Данные для JS -->
            <?php if (!$groupSeries) { ?>
            <div id="scrollData"
                 data-page="1"
                 data-total-pages="<?php echo $totalPages; ?>"
                 data-total-books="<?php echo $totalBooks; ?>"
                 data-per-page="<?php echo $itemsPerPage; ?>"
                 data-search="<?php echo htmlspecialchars($searchQuery); ?>"
                 data-field="<?php echo $searchField; ?>"
                 data-sort="<?php echo $filters['sort'] ?? 'new'; ?>"
                 data-lang="<?php echo $filters['lang'] ?? ''; ?>"
                 data-format="<?php echo $filters['format'] ?? ''; ?>"
                 data-genre="<?php echo htmlspecialchars($currentGenre); ?>"
                 data-author="<?php echo htmlspecialchars($currentAuthor); ?>"
                 data-series="<?php echo htmlspecialchars($currentSeries); ?>"
                 data-year="<?php echo $filters['year'] ?? ''; ?>"
                 style="display: none;">
            </div>
            <?php } else { ?>
            <div class="alert alert-light border small mt-3 mb-0">
                <i class="fas fa-info-circle me-1"></i><?php echo __('catalog_group_hint'); ?>
            </div>
            <?php } ?>
        <?php } ?>
    </div>
</div>

<!-- ============================================
     JAVASCRIPT
     ============================================ -->
<script>
document.addEventListener('DOMContentLoaded', function() {

    // ============================================
    // ПЕРЕКЛЮЧЕНИЕ ВИДА
    // ============================================
    const gridViewBtn = document.getElementById('gridViewBtn');
    const listViewBtn = document.getElementById('listViewBtn');
    const booksGrid = document.getElementById('booksGrid');

    if (gridViewBtn && listViewBtn && booksGrid) {
        const savedView = localStorage.getItem('booksView') || 'grid';
        function setView(view) {
            booksGrid.classList.remove('grid-view', 'list-view');
            if (view === 'list') {
                booksGrid.classList.add('list-view');
                gridViewBtn.classList.remove('active');
                listViewBtn.classList.add('active');
                document.querySelectorAll('.book-item').forEach(item => {
                    item.style.flex = '0 0 100%';
                    item.style.maxWidth = '100%';
                });
            } else {
                booksGrid.classList.add('grid-view');
                gridViewBtn.classList.add('active');
                listViewBtn.classList.remove('active');
                document.querySelectorAll('.book-item').forEach(item => {
                    item.style.flex = '';
                    item.style.maxWidth = '';
                });
            }
            localStorage.setItem('booksView', view);
        }
        setView(savedView);
        gridViewBtn.addEventListener('click', e => { e.preventDefault(); setView('grid'); });
        listViewBtn.addEventListener('click',  e => { e.preventDefault(); setView('list'); });
    }

    // ============================================
    // СОРТИРОВКА
    // ============================================
    const sortSelect = document.getElementById('sortSelect');
    if (sortSelect) {
        sortSelect.addEventListener('change', function() {
            const url = new URL(window.location.href);
            url.searchParams.set('sort', this.value);
            url.searchParams.delete('page');
            window.location.href = url.toString();
        });
    }

    // ============================================
    // БЕСКОНЕЧНЫЙ СКРОЛЛ
    // ============================================
    const scrollData = document.getElementById('scrollData');
    if (scrollData) {
        let currentPage = parseInt(scrollData.dataset.page);
        const totalPages = parseInt(scrollData.dataset.totalPages);
        const perPage = parseInt(scrollData.dataset.perPage);
        const searchQuery = scrollData.dataset.search;
        const searchField = scrollData.dataset.field;
        const sort = scrollData.dataset.sort;
        const lang = scrollData.dataset.lang;
        const format = scrollData.dataset.format;
        const genre = scrollData.dataset.genre;
        const author = scrollData.dataset.author;
        const series = scrollData.dataset.series;
        const year = scrollData.dataset.year;

        let isLoading = false;
        let hasMore = currentPage < totalPages;

        const loadingIndicator = document.getElementById('loadingIndicator');
        const loadMoreBtn = document.getElementById('loadMoreBtn');
        const endMessage = document.getElementById('endMessage');
        const booksCount = document.getElementById('booksCount');

        if (hasMore && totalPages > 1) {
            loadMoreBtn.style.display = 'inline-block';
        }

        async function loadMoreBooks() {
            if (isLoading || !hasMore) return;
            isLoading = true;
            const nextPage = currentPage + 1;

            loadingIndicator.style.display = 'block';
            loadMoreBtn.disabled = true;
            loadMoreBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i><?php echo __('reader_loading'); ?>';

            try {
                let url = `./api/books.php?page=${nextPage}&per_page=${perPage}&sort=${sort}`;
                if (searchQuery) url += `&q=${encodeURIComponent(searchQuery)}&field=${searchField}`;
                if (lang)   url += `&lang=${lang}`;
                if (format) url += `&format=${format}`;
                if (genre)  url += `&genre=${encodeURIComponent(genre)}`;
                if (author) url += `&author=${encodeURIComponent(author)}`;
                if (series) url += `&series=${encodeURIComponent(series)}`;
                if (year)   url += `&year=${year}`;

                const response = await fetch(url);
                const data = await response.json();

                if (data.success && data.html) {
                    const tempDiv = document.createElement('div');
                    tempDiv.innerHTML = data.html;
                    while (tempDiv.firstChild) booksGrid.appendChild(tempDiv.firstChild);

                    currentPage = data.page;
                    hasMore = data.has_more;

                    if (booksCount && data.total_books) {
                        booksCount.textContent = `(${parseInt(data.total_books).toLocaleString()})`;
                    }

                    if (hasMore) {
                        loadMoreBtn.style.display = 'inline-block';
                        loadMoreBtn.innerHTML = '<i class="fas fa-chevron-down me-2"></i><?php echo __('show_more'); ?>';
                        loadMoreBtn.disabled = false;
                    } else {
                        loadMoreBtn.style.display = 'none';
                        endMessage.style.display = 'block';
                    }

                    // Переинициализация кнопок/рейтингов
                   // if (window.libraryReinit) window.libraryReinit();
                }
            } catch (err) {
                console.error('Load more error:', err);
                loadMoreBtn.innerHTML = '<i class="fas fa-exclamation-triangle me-2"></i><?php echo __('error_loading'); ?>';
            } finally {
                isLoading = false;
                loadingIndicator.style.display = 'none';
            }
        }

        loadMoreBtn.addEventListener('click', loadMoreBooks);

        if ('IntersectionObserver' in window) {
            const observer = new IntersectionObserver((entries) => {
                entries.forEach(entry => {
                    if (entry.isIntersecting && hasMore && !isLoading) {
                        loadMoreBooks();
                    }
                });
            }, { rootMargin: '200px', threshold: 0.1 });

            const observeLast = () => {
                const items = booksGrid.querySelectorAll('.book-item');
                if (items.length > 0) observer.observe(items[items.length - 1]);
            };
            new MutationObserver(observeLast).observe(booksGrid, { childList: true });
            observeLast();
        }
    }

    // ============================================
    // АВТОДОПОЛНЕНИЕ ДЛЯ HERO-ПОИСКА
    // ============================================
    (function() {
        const heroInput = document.getElementById('heroSearchInput');
        const heroSuggestions = document.getElementById('heroSearchSuggestions');
        const heroForm = document.getElementById('heroSearchForm');

        if (!heroInput || !heroSuggestions || !heroForm) return;

        let debounceTimer, currentRequest = null;
        let activeIndex = -1;
        let currentResults = [];

        const typeIcons = {
            'author': 'fa-user-edit',
            'series': 'fa-layer-group',
            'title':  'fa-book',
            'genre':  'fa-tag'
        };

        function positionSuggestions() {
            const rect = heroInput.getBoundingClientRect();
            const spaceBelow = window.innerHeight - rect.bottom - 20;

            heroSuggestions.style.left = rect.left + 'px';
            heroSuggestions.style.width = rect.width + 'px';

            if (spaceBelow < 300 && rect.top > 400) {
                heroSuggestions.style.top = 'auto';
                heroSuggestions.style.bottom = (window.innerHeight - rect.top + 8) + 'px';
                heroSuggestions.style.maxHeight = Math.min(rect.top - 30, 400) + 'px';
            } else {
                heroSuggestions.style.top = (rect.bottom + 8) + 'px';
                heroSuggestions.style.bottom = 'auto';
                heroSuggestions.style.maxHeight = Math.min(spaceBelow - 10, 480) + 'px';
            }
        }

        let repositionTimer;
        function scheduleReposition() {
            clearTimeout(repositionTimer);
            repositionTimer = setTimeout(positionSuggestions, 30);
        }
        window.addEventListener('resize', scheduleReposition);
        window.addEventListener('scroll', scheduleReposition, { passive: true });

        heroInput.addEventListener('input', function() {
            clearTimeout(debounceTimer);
            const q = this.value.trim();
            if (q.length < 2) { hideSuggestions(); return; }
            debounceTimer = setTimeout(() => fetchSuggestions(q), 200);
        });

        async function fetchSuggestions(query) {
            if (currentRequest) currentRequest.abort();
            const controller = new AbortController();
            currentRequest = controller;

            try {
                const url = `./api/search_suggest.php?q=${encodeURIComponent(query)}&field=all&limit=12`;
                const response = await fetch(url, { signal: controller.signal });
                const data = await response.json();

                if (data.success && data.results.length > 0) {
                    currentResults = data.results;
                    renderHeroSuggestions(data.results, query);
                    positionSuggestions();
                    heroSuggestions.style.display = 'block';
                } else {
                    hideSuggestions();
                }
            } catch (err) {
                if (err.name !== 'AbortError') console.error('HERO suggest error:', err);
            } finally {
                currentRequest = null;
            }
        }

        function renderHeroSuggestions(results, query) {
            const grouped = { title: [], author: [], series: [], genre: [] };
            results.forEach(item => {
                if (grouped[item.type]) grouped[item.type].push(item);
            });

            let html = '';

            // Точное совпадение по названию
            const exactTitle = grouped.title.find(t => t.label.toLowerCase() === query.toLowerCase());
            if (exactTitle) {
                html += renderItem(exactTitle, true);
                grouped.title = grouped.title.filter(t => t !== exactTitle);
            }

            if (grouped.title.length > 0) {
                html += `<div class="hero-suggestion-group">📚 <?php echo __('book_title'); ?></div>`;
                grouped.title.slice(0, 4).forEach(item => html += renderItem(item));
            }
            if (grouped.author.length > 0) {
                html += `<div class="hero-suggestion-group">✍️ <?php echo __('book_author'); ?></div>`;
                grouped.author.slice(0, 3).forEach(item => html += renderItem(item));
            }
            if (grouped.series.length > 0) {
                html += `<div class="hero-suggestion-group">📖 <?php echo __('book_series'); ?></div>`;
                grouped.series.slice(0, 3).forEach(item => html += renderItem(item));
            }
            if (grouped.genre.length > 0) {
                html += `<div class="hero-suggestion-group">🏷 <?php echo __('book_genre'); ?></div>`;
                grouped.genre.slice(0, 3).forEach(item => html += renderItem(item));
            }

            html += `
                <div class="hero-suggestion-all" onclick="document.getElementById('heroSearchForm').submit()">
                    <i class="fas fa-search me-1"></i>
                    <?php echo __('show_all_results'); ?> "${escapeHtml(query)}"
                </div>
            `;

            heroSuggestions.innerHTML = html;
            activeIndex = -1;
        }

        function renderItem(item, isExact = false) {
            const icon = typeIcons[item.type] || 'fa-search';
            const count = item.count ? `<span class="hero-suggestion-badge ${isExact ? 'highlight' : ''}">${item.count}</span>` : '';
            const url = buildItemUrl(item);

            let meta = '';
            if (item.type === 'title' && item.author) meta = escapeHtml(item.author);
            else if (item.type === 'author') meta = '<?php echo __('book_author'); ?>';
            else if (item.type === 'series') meta = '<?php echo __('book_series'); ?>';
            else if (item.type === 'genre')  meta = '<?php echo __('book_genre'); ?>';

            return `
                <a href="${url}" class="hero-suggestion-item" data-type="${item.type}">
                    <div class="hero-suggestion-icon ${item.type}">
                        <i class="fas ${icon}"></i>
                    </div>
                    <div class="hero-suggestion-content">
                        <div class="hero-suggestion-label">${escapeHtml(item.label)}</div>
                        ${meta ? `<div class="hero-suggestion-meta">${meta}</div>` : ''}
                    </div>
                    ${count}
                </a>
            `;
        }

        function buildItemUrl(item) {
            if (item.type === 'title' && item.book_id) {
                return `book_detail.php?id=${item.book_id}`;
            }
            const params = new URLSearchParams();
            if (item.type === 'genre') {
                params.set('genre', item.value);
            } else {
                params.set('q', item.value);
                params.set('field', item.type);
            }
            return 'index.php?' + params.toString();
        }

        function hideSuggestions() {
            heroSuggestions.style.display = 'none';
            activeIndex = -1;
            currentResults = [];
        }

        heroInput.addEventListener('keydown', function(e) {
            const items = heroSuggestions.querySelectorAll('.hero-suggestion-item');
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (!items.length) return;
                activeIndex = Math.min(activeIndex + 1, items.length - 1);
                updateActive(items);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (!items.length) return;
                activeIndex = Math.max(activeIndex - 1, -1);
                updateActive(items);
            } else if (e.key === 'Enter') {
                if (activeIndex >= 0 && items[activeIndex]) {
                    e.preventDefault();
                    items[activeIndex].click();
                }
            } else if (e.key === 'Escape') {
                hideSuggestions();
            }
        });

        function updateActive(items) {
            items.forEach((item, i) => item.classList.toggle('active', i === activeIndex));
            if (activeIndex >= 0 && items[activeIndex]) {
                items[activeIndex].scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            }
        }

        document.addEventListener('click', function(e) {
            if (!heroInput.contains(e.target) && !heroSuggestions.contains(e.target)) {
                hideSuggestions();
            }
        });

        heroInput.addEventListener('focus', function() {
            if (this.value.trim().length >= 2 && currentResults.length > 0) {
                positionSuggestions();
                heroSuggestions.style.display = 'block';
            }
        });

        function escapeHtml(str) {
            const div = document.createElement('div');
            div.textContent = str || '';
            return div.innerHTML;
        }
    })();

    // ============================================
    // АВТОДОПОЛНЕНИЕ ДЛЯ САЙДБАРА
    // ============================================
    (function() {
        const sidebarInput = document.getElementById('sidebarSearchInput');
        const sidebarField = document.getElementById('sidebarSearchField');
        const sidebarForm = document.getElementById('sidebarSearchForm');

        if (!sidebarInput || !sidebarField || !sidebarForm) return;

        // Создаём выпадающий контейнер — вне формы, fixed
        let suggestionsBox = document.getElementById('sidebarSearchSuggestions');
        if (!suggestionsBox) {
            suggestionsBox = document.createElement('div');
            suggestionsBox.id = 'sidebarSearchSuggestions';
            suggestionsBox.className = 'search-suggestions-dropdown';
            suggestionsBox.style.display = 'none';
            document.body.appendChild(suggestionsBox);
        }

        let debounceTimer, currentRequest = null;
        let activeIndex = -1;

        const typeIcons = {
            'author': 'fa-user-edit',
            'series': 'fa-layer-group',
            'title':  'fa-book',
            'genre':  'fa-tag'
        };

        function positionSuggestions() {
            const rect = sidebarInput.getBoundingClientRect();
            suggestionsBox.style.left = rect.left + 'px';
            suggestionsBox.style.width = rect.width + 'px';
            suggestionsBox.style.top = (rect.bottom + 6) + 'px';
        }

        let repositionTimer;
        function scheduleReposition() {
            clearTimeout(repositionTimer);
            repositionTimer = setTimeout(positionSuggestions, 30);
        }
        window.addEventListener('resize', scheduleReposition);
        window.addEventListener('scroll', scheduleReposition, { passive: true });

        sidebarInput.addEventListener('input', function() {
            clearTimeout(debounceTimer);
            const q = this.value.trim();
            const field = sidebarField.value;

            if (q.length < 2) { hideSuggestions(); return; }
            debounceTimer = setTimeout(() => fetchSuggestions(q, field), 200);
        });

        async function fetchSuggestions(query, field) {
            if (currentRequest) currentRequest.abort();
            const controller = new AbortController();
            currentRequest = controller;

            try {
                const url = `./api/search_suggest.php?q=${encodeURIComponent(query)}&field=${field}&limit=8`;
                const response = await fetch(url, { signal: controller.signal });
                const data = await response.json();

                if (data.success && data.results.length > 0) {
                    renderSuggestions(data.results);
                    positionSuggestions();
                    suggestionsBox.style.display = 'block';
                    activeIndex = -1;
                } else {
                    hideSuggestions();
                }
            } catch (err) {
                if (err.name !== 'AbortError') console.error('Sidebar suggest error:', err);
            } finally {
                currentRequest = null;
            }
        }

        function renderSuggestions(results) {
            suggestionsBox.innerHTML = results.map(item => {
                const icon = typeIcons[item.type] || 'fa-search';
                const count = item.count ? `<span class="hero-suggestion-badge ms-2">${item.count}</span>` : '';
                const url = buildItemUrl(item);

                let meta = '';
                if (item.type === 'title' && item.author) meta = escapeHtml(item.author);
                else if (item.type === 'author') meta = '<?php echo __('book_author'); ?>';
                else if (item.type === 'series') meta = '<?php echo __('book_series'); ?>';
                else if (item.type === 'genre')  meta = '<?php echo __('book_genre'); ?>';

                return `
                    <a href="${url}" class="hero-suggestion-item">
                        <div class="hero-suggestion-icon ${item.type}">
                            <i class="fas ${icon}"></i>
                        </div>
                        <div class="hero-suggestion-content">
                            <div class="hero-suggestion-label">${escapeHtml(item.label)}</div>
                            ${meta ? `<div class="hero-suggestion-meta">${meta}</div>` : ''}
                        </div>
                        ${count}
                    </a>
                `;
            }).join('');
        }

        function buildItemUrl(item) {
            if (item.type === 'title' && item.book_id) {
                return `book_detail.php?id=${item.book_id}`;
            }
            const params = new URLSearchParams();
            if (item.type === 'genre') {
                params.set('genre', item.value);
            } else {
                params.set('q', item.value);
                params.set('field', item.type);
            }
            return 'index.php?' + params.toString();
        }

        function hideSuggestions() {
            suggestionsBox.style.display = 'none';
            activeIndex = -1;
        }

        sidebarInput.addEventListener('keydown', function(e) {
            const items = suggestionsBox.querySelectorAll('.hero-suggestion-item');
            if (e.key === 'ArrowDown') {
                e.preventDefault();
                if (!items.length) return;
                activeIndex = Math.min(activeIndex + 1, items.length - 1);
                updateActive(items);
            } else if (e.key === 'ArrowUp') {
                e.preventDefault();
                if (!items.length) return;
                activeIndex = Math.max(activeIndex - 1, -1);
                updateActive(items);
            } else if (e.key === 'Enter') {
                if (activeIndex >= 0 && items[activeIndex]) {
                    e.preventDefault();
                    items[activeIndex].click();
                }
            } else if (e.key === 'Escape') {
                hideSuggestions();
            }
        });

        function updateActive(items) {
            items.forEach((item, i) => item.classList.toggle('active', i === activeIndex));
            if (activeIndex >= 0 && items[activeIndex]) {
                items[activeIndex].scrollIntoView({ block: 'nearest', behavior: 'smooth' });
            }
        }

        document.addEventListener('click', function(e) {
            if (!sidebarInput.contains(e.target) && !suggestionsBox.contains(e.target)) {
                hideSuggestions();
            }
        });

        sidebarField.addEventListener('change', hideSuggestions);

        sidebarInput.addEventListener('focus', function() {
            if (this.value.trim().length >= 2) {
                positionSuggestions();
            }
        });

        function escapeHtml(str) {
            const div = document.createElement('div');
            div.textContent = str || '';
            return div.innerHTML;
        }
    })();

});
</script>

<?php
require 'templates/footer.php';
?>
