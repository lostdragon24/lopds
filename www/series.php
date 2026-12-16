<?php

// series.php

require_once 'config/config.php';
require_once 'lib/Database.php';
require_once 'lib/BookHelper.php';
require_once 'lib/SeriesManager.php';
require_once 'lib/BookCard.php';
require_once 'lib/SeriesCard.php';
require_once 'init.php';

$db = Database::getInstance();

$seriesMgr = new SeriesManager();

$seriesId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

require 'templates/header.php';

$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
$perPage = Config::getItemsPerPage();

if ($seriesId > 0) {
    // ============================ Страница серии ============================
    $summary = $seriesMgr->getSeriesSummary($seriesId);

    if (!$summary) {
        echo '<div class="alert alert-warning mt-3"><i class="fas fa-exclamation-triangle me-2"></i>'
            . htmlspecialchars(__('series_not_found')) . '</div>';
        echo '<a href="' . $basePath . '/series.php" class="btn btn-secondary">'
            . '<i class="fas fa-arrow-left me-2"></i>' . htmlspecialchars(__('series_page_title')) . '</a>';
        require 'templates/footer.php';
        exit;
    }

    $series = $summary['series'];
    $total = (int) $summary['books_count'];
    $totalPages = max(1, (int) ceil($total / $perPage));
    if ($page > $totalPages) {
        $page = $totalPages;
    }
    $books = $seriesMgr->getBooksBySeriesId($seriesId, $page, $perPage);

    // Рейтинги и избранное для карточек
    $ratings = [];
    $userFavorites = [];
    $bookIds = array_column($books, 'id');
    if (!empty($bookIds)) {
        $ratings = $db->getRatingsForBooks($bookIds);
        $fingerprint = $_COOKIE['device_fp'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
        $userFavorites = $db->getFavoritesForBooks($bookIds, $fingerprint);
    }

    // Заглушки отсутствующих томов на своих местах.
    // prev_seq — seq последней книги предыдущей страницы, чтобы не
    // дублировать заглушки при бесконечном скролле.
    $prevSeq = ($page > 1)
        ? $seriesMgr->getSeqAtOffset($seriesId, ($page - 1) * $perPage - 1)
        : null;
    $items = $seriesMgr->interleaveMissingVolumes($books, $summary['missing_numbers'], $prevSeq);

    // Авторы серии
    $seriesAuthors = $seriesMgr->getAuthorsForSeries($seriesId);

    $seriesName = htmlspecialchars($series['name'], ENT_QUOTES, 'UTF-8');
    ?>
    <nav aria-label="breadcrumb" class="mt-2">
        <ol class="breadcrumb">
            <li class="breadcrumb-item"><a href="<?php echo $basePath; ?>/"><?php echo __('home'); ?></a></li>
            <li class="breadcrumb-item"><a href="<?php echo $basePath; ?>/series.php"><?php echo htmlspecialchars(__('series_page_title')); ?></a></li>
            <li class="breadcrumb-item active" aria-current="page"><?php echo $seriesName; ?></li>
        </ol>
    </nav>

    <div class="d-flex flex-wrap gap-3 align-items-start mb-3">
        <a href="<?php echo $basePath; ?>/api/cover.php?series_id=<?php echo $seriesId; ?>" class="flex-shrink-0" target="_blank">
            <img src="<?php echo $basePath; ?>/api/cover.php?series_id=<?php echo $seriesId; ?>&thumb=1"
                 alt="<?php echo $seriesName; ?>" class="rounded shadow-sm"
                 style="width:150px;height:225px;object-fit:cover;"
                 onerror="this.style.display='none'">
        </a>
        <div class="flex-grow-1">
            <h1 class="h3 mb-2">
                <i class="fas fa-layer-group me-2"></i><?php echo $seriesName; ?>
                <span class="badge bg-secondary ms-2"><?php echo sprintf(__('series_books_count'), $total); ?></span>
            </h1>
            <small class="text-muted" id="booksCount">(<?php echo number_format($total, 0, '', ' '); ?>)</small>
        </div>
    </div>

    <?php if (!empty($seriesAuthors)) { ?>
    <div class="series-authors mb-3 d-flex flex-wrap align-items-center gap-1">
        <span class="text-muted me-2">
            <i class="fas fa-user-edit me-1"></i><?php echo __('series_authors'); ?>:
        </span>
        <?php foreach ($seriesAuthors as $a) {
            $an = (string) $a['author'];
            $ac = (int) $a['books_count'];
            ?>
        <a href="<?php echo $basePath; ?>/index.php?author=<?php echo urlencode($an); ?>"
           class="badge bg-light text-dark text-decoration-none border"
           title="<?php echo htmlspecialchars($an, ENT_QUOTES, 'UTF-8'); ?> &mdash; <?php echo sprintf(__('series_books_count'), $ac); ?>">
            <i class="fas fa-user-edit me-1"></i><?php echo htmlspecialchars($an, ENT_QUOTES, 'UTF-8'); ?>
            <span class="text-muted">(<?php echo $ac; ?>)</span>
        </a>
        <?php } ?>
    </div>
    <?php } ?>

    <?php if (!empty($summary['missing_numbers'])) {
        $shown = array_slice($summary['missing_numbers'], 0, 30);
        $tmp = implode(', ', $shown);
        if (count($summary['missing_numbers']) > count($shown)) {
            $tmp .= '…';
        }
        ?>
    <div class="alert alert-info d-flex align-items-center">
        <i class="fas fa-info-circle me-2"></i>
        <div>
            <?php echo htmlspecialchars(sprintf(
                __('series_in_library'),
                $summary['numbered_count'],
                $summary['max_number']
            )); ?>
            &middot;
            <?php echo htmlspecialchars(sprintf(__('series_missing_volumes'), $tmp)); ?>
        </div>
    </div>
    <?php } ?>

    <?php if (empty($books)) { ?>
        <div class="text-center py-5">
            <i class="fas fa-book-open fa-4x text-muted mb-3"></i>
            <h4 class="text-muted"><?php echo __('catalog_empty'); ?></h4>
        </div>
    <?php } else { ?>
        <div class="row g-3" id="booksGrid">
            <?php foreach ($items as $item) {
                if ('gap' === $item['type']) {
                    echo renderMissingVolumeCard($item['num'], $series['name'], $basePath);
                    continue;
                }
                $book = $item['book'];
                $bookId = (int) $book['id'];
                $rating = $ratings[$bookId] ?? ['votes' => 0, 'average' => 0, 'average_rounded' => 0];
                $isFavorite = isset($userFavorites[$bookId]);

                $readableGenre = '';
                if (!empty($book['genre'])) {
                    $readableGenre = $db->getReadableGenre($book['genre']);
                    if (empty($readableGenre)) {
                        $readableGenre = $book['genre'];
                    }
                }

                echo renderBookCard($book, $rating, $isFavorite, $readableGenre, [
                    'badges' => renderSeriesVolumeBadge($book),
                ]);
            } ?>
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

        <div id="scrollData"
             data-endpoint="./api/series_books.php"
             data-param="id=<?php echo $seriesId; ?>"
             data-page="<?php echo $page; ?>"
             data-total-pages="<?php echo $totalPages; ?>"
             data-per-page="<?php echo $perPage; ?>"
             style="display: none;">
        </div>
    <?php } ?>

    <?php
} else {
    // ============================ Список серий ============================
    $q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';

    if ('' !== $q) {
        $all = $seriesMgr->searchSeries($q, 200);
        $total = count($all);
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $items = array_slice($all, ($page - 1) * $perPage, $perPage);
        $scrollParam = 'q=' . rawurlencode($q);
    } else {
        $total = $seriesMgr->getSeriesCount();
        $totalPages = max(1, (int) ceil($total / $perPage));
        if ($page > $totalPages) {
            $page = $totalPages;
        }
        $items = $seriesMgr->listSeries($page, $perPage, 'books');
        $scrollParam = '';
    }
    ?>
    <h1 class="h3 mb-3 mt-2">
        <i class="fas fa-layer-group me-2"></i><?php echo htmlspecialchars(__('series_page_title')); ?>
        <small class="text-muted ms-2" id="booksCount">(<?php echo number_format($total, 0, '', ' '); ?>)</small>
    </h1>

    <form class="row g-2 mb-4" method="get" action="<?php echo $basePath; ?>/series.php">
        <div class="col-auto flex-grow-1">
            <input type="text" name="q" class="form-control"
                   value="<?php echo htmlspecialchars($q, ENT_QUOTES, 'UTF-8'); ?>"
                   placeholder="<?php echo htmlspecialchars(__('series_search_placeholder')); ?>">
        </div>
        <div class="col-auto">
            <button type="submit" class="btn btn-primary"><i class="fas fa-search"></i></button>
        </div>
    </form>

    <?php if (empty($items)) { ?>
        <div class="text-center py-5">
            <i class="fas fa-layer-group fa-4x text-muted mb-3"></i>
            <h4 class="text-muted"><?php echo __('series_empty'); ?></h4>
        </div>
    <?php } else { ?>
        <div class="row g-3" id="booksGrid">
            <?php foreach ($items as $s) {
                echo renderSeriesCard($s, $basePath);
            } ?>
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

        <div id="scrollData"
             data-endpoint="./api/series.php"
             data-param="<?php echo htmlspecialchars($scrollParam, ENT_QUOTES, 'UTF-8'); ?>"
             data-page="<?php echo $page; ?>"
             data-total-pages="<?php echo $totalPages; ?>"
             data-per-page="<?php echo $perPage; ?>"
             style="display: none;">
        </div>
    <?php } ?>

<?php } ?>

<!-- ============================================
     БЕСКОНЕЧНЫЙ СКРОЛЛ
     ============================================ -->
<script>
document.addEventListener('DOMContentLoaded', function () {
    var scrollData = document.getElementById('scrollData');
    if (!scrollData) return;

    var grid = document.getElementById('booksGrid');
    var endpoint = scrollData.dataset.endpoint;
    var param = scrollData.dataset.param || '';
    var perPage = parseInt(scrollData.dataset.perPage, 10) || 20;
    var currentPage = parseInt(scrollData.dataset.page, 10) || 1;
    var totalPages = parseInt(scrollData.dataset.totalPages, 10) || 1;
    var hasMore = currentPage < totalPages;
    var isLoading = false;

    var loadingIndicator = document.getElementById('loadingIndicator');
    var loadMoreBtn = document.getElementById('loadMoreBtn');
    var endMessage = document.getElementById('endMessage');
    var booksCount = document.getElementById('booksCount');

    function fmtNum(n) {
        try { return parseInt(n, 10).toLocaleString('ru-RU'); } catch (e) { return String(n); }
    }

    if (!grid) return;

    if (hasMore && totalPages > 1 && loadMoreBtn) {
        loadMoreBtn.style.display = 'inline-block';
    }

    async function loadMore() {
        if (isLoading || !hasMore) return;
        isLoading = true;
        var nextPage = currentPage + 1;

        if (loadingIndicator) loadingIndicator.style.display = 'block';
        if (loadMoreBtn) {
            loadMoreBtn.disabled = true;
            loadMoreBtn.innerHTML = '<i class="fas fa-spinner fa-spin me-2"></i><?php echo __('reader_loading'); ?>';
        }

        try {
            var url = endpoint + '?page=' + nextPage + '&per_page=' + perPage
                + (param ? '&' + param : '');
            var resp = await fetch(url);
            var data = await resp.json();

            if (data.success && data.html) {
                var temp = document.createElement('div');
                temp.innerHTML = data.html;
                while (temp.firstChild) grid.appendChild(temp.firstChild);

                currentPage = data.page;
                hasMore = data.has_more;

                var totalItems = data.total_items || data.total_books;
                if (booksCount && totalItems) {
                    booksCount.textContent = '(' + fmtNum(totalItems) + ')';
                }

                if (hasMore) {
                    if (loadMoreBtn) {
                        loadMoreBtn.style.display = 'inline-block';
                        loadMoreBtn.disabled = false;
                        loadMoreBtn.innerHTML = '<i class="fas fa-chevron-down me-2"></i><?php echo __('show_more'); ?>';
                    }
                } else {
                    if (loadMoreBtn) loadMoreBtn.style.display = 'none';
                    if (endMessage) endMessage.style.display = 'block';
                }
            }
        } catch (err) {
            console.error('Load more error:', err);
            if (loadMoreBtn) {
                loadMoreBtn.innerHTML = '<i class="fas fa-exclamation-triangle me-2"></i><?php echo __('error_loading'); ?>';
            }
        } finally {
            isLoading = false;
            if (loadingIndicator) loadingIndicator.style.display = 'none';
        }
    }

    if (loadMoreBtn) loadMoreBtn.addEventListener('click', loadMore);

    if ('IntersectionObserver' in window) {
        var observer = new IntersectionObserver(function (entries) {
            entries.forEach(function (entry) {
                if (entry.isIntersecting && hasMore && !isLoading) loadMore();
            });
        }, { rootMargin: '300px', threshold: 0.1 });

        var observeLast = function () {
            var items = grid.querySelectorAll('.book-item');
            if (items.length > 0) observer.observe(items[items.length - 1]);
        };
        new MutationObserver(observeLast).observe(grid, { childList: true });
        observeLast();
    }
});
</script>

<?php require 'templates/footer.php'; ?>
