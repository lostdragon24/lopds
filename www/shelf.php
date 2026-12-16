<?php

// shelf.php — страница «умной полки» (Smart Shelves): книги по динамическому
// фильтру, с бесконечным скроллом (api/shelf_books.php).

require_once 'config/config.php';
require_once 'lib/Database.php';
require_once 'lib/BookHelper.php';
require_once 'lib/BookCard.php';
require_once 'lib/SmartShelves.php';
require_once 'init.php';

$db = Database::getInstance();

$shelfId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
$page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;

$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');

$shelf = null;
$shelves = null;
$fingerprint = '';
$isShelfOwner = false;

try {
    $shelves = new SmartShelves();
    $shelves->ensureSchema();
    $fingerprint = SmartShelves::currentFingerprint();
    if ($shelfId > 0) {
        $candidate = $shelves->getShelf($shelfId);
        // Личные полки видны только владельцу.
        if ($candidate && $shelves->canView($candidate, $fingerprint)) {
            $shelf = $candidate;
            $isShelfOwner = $shelves->isOwner($candidate, $fingerprint);
        }
    }
} catch (Throwable $e) {
    $shelf = null;
}

require 'templates/header.php';

if (!$shelf) {
    echo '<div class="alert alert-warning mt-3"><i class="fas fa-exclamation-triangle me-2"></i>'
        . htmlspecialchars(__('shelf_not_found')) . '</div>';
    echo '<a href="' . $basePath . '/index.php" class="btn btn-secondary">'
        . '<i class="fas fa-arrow-left me-2"></i>' . htmlspecialchars(__('home')) . '</a>';
    require 'templates/footer.php';
    exit;
}

$perPage = Config::getItemsPerPage();

try {
    $total = $shelves->countShelfBooksCached($shelf, $fingerprint);
} catch (Throwable $e) {
    $total = 0;
}
$totalPages = max(1, (int) ceil($total / $perPage));
if ($page > $totalPages) {
    $page = $totalPages;
}

$books = [];
try {
    $books = $shelves->getShelfBooksCached($shelf, $perPage, ($page - 1) * $perPage, $fingerprint);
} catch (Throwable $e) {
    $books = [];
}

$ratings = [];
$userFavorites = [];
$bookIds = array_column($books, 'id');
if (!empty($bookIds)) {
    $ratings = $db->getRatingsForBooks($bookIds);
    $userFavorites = $db->getFavoritesForBooks($bookIds, $fingerprint ?: ($_SERVER['REMOTE_ADDR'] ?? ''));
}

$shelfTitle = htmlspecialchars($shelf['title'], ENT_QUOTES, 'UTF-8');
?>
<nav aria-label="breadcrumb" class="mt-2">
    <ol class="breadcrumb">
        <li class="breadcrumb-item"><a href="<?php echo $basePath; ?>/"><?php echo __('home'); ?></a></li>
        <li class="breadcrumb-item active" aria-current="page"><?php echo $shelfTitle; ?></li>
    </ol>
</nav>

<h1 class="h3 mb-3 d-flex flex-wrap align-items-center">
    <span><i class="fas fa-bookmark me-2"></i><?php echo $shelfTitle; ?>
    <small class="text-muted ms-2" id="booksCount">(<?php echo number_format($total, 0, '', ' '); ?>)</small></span>
    <?php if ($isShelfOwner) { ?>
        <a href="<?php echo $basePath; ?>/my_shelves.php?edit=<?php echo (int) $shelf['id']; ?>"
           class="btn btn-sm btn-outline-primary ms-auto">
            <i class="fas fa-edit me-1"></i><?php echo __('admin_shelves_edit'); ?>
        </a>
    <?php } ?>
</h1>

<?php if (empty($books)) { ?>
    <div class="text-center py-5">
        <i class="fas fa-book-open fa-4x text-muted mb-3"></i>
        <h4 class="text-muted"><?php echo __('catalog_empty'); ?></h4>
    </div>
<?php } else { ?>
    <div class="row g-3" id="booksGrid">
        <?php foreach ($books as $book) {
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

            echo renderBookCard($book, $rating, $isFavorite, $readableGenre);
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
         data-endpoint="./api/shelf_books.php"
         data-param="id=<?php echo (int) $shelf['id']; ?>"
         data-page="<?php echo $page; ?>"
         data-total-pages="<?php echo $totalPages; ?>"
         data-per-page="<?php echo $perPage; ?>"
         style="display: none;">
    </div>
<?php } ?>

<!-- ============================================
     БЕСКОНЕЧНЫЙ СКРОЛЛ
     ============================================ -->
<script>
document.addEventListener('DOMContentLoaded', function () {
    var scrollData = document.getElementById('scrollData');
    if (!scrollData) return;

    var grid = document.getElementById('booksGrid');
    if (!grid) return;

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
