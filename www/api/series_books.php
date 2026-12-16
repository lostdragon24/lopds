<?php

// api/series_books.php — AJAX-подгрузка книг серии (бесконечный скролл).
// Зеркалирует api/books.php + api/series.php.

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/SeriesManager.php';
require_once __DIR__ . '/../lib/BookCard.php';
require_once __DIR__ . '/../lib/SeriesCard.php';
require_once __DIR__ . '/../init.php';

header('Content-Type: application/json');

// Базовый путь приложения ('' для корня или '/lopds'): файл лежит в api/,
// поэтому берём dirname дважды.
$basePath = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '')), '/');

try {
    $mgr = new SeriesManager();
    $db = Database::getInstance();

    $seriesId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    $page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
    $perPage = isset($_GET['per_page'])
        ? max(1, min(100, (int) $_GET['per_page']))
        : Config::getItemsPerPage();

    if ($seriesId <= 0) {
        throw new InvalidArgumentException('series id required');
    }

    $summary = $mgr->getSeriesSummary($seriesId);
    if (!$summary) {
        throw new RuntimeException('series not found');
    }

    $total = (int) $summary['books_count'];
    $totalPages = max(1, (int) ceil($total / $perPage));

    $books = $mgr->getBooksBySeriesId($seriesId, $page, $perPage);

    // Рейтинги и избранное
    $ratings = [];
    $userFavorites = [];
    $bookIds = array_column($books, 'id');
    if (!empty($bookIds)) {
        $ratings = $db->getRatingsForBooks($bookIds);
        $fingerprint = $_COOKIE['device_fp'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');
        $userFavorites = $db->getFavoritesForBooks($bookIds, $fingerprint);
    }

    // Плейсхолдеры отсутствующих томов (п. 3 ТЗ). prev_seq берём с сервера
    // по глобальной позиции последней книги предыдущей страницы.
    $prevSeq = ($page > 1)
        ? $mgr->getSeqAtOffset($seriesId, ($page - 1) * $perPage - 1)
        : null;
    $items = $mgr->interleaveMissingVolumes($books, $summary['missing_numbers'], $prevSeq);

    $seriesName = (string) ($summary['series']['name'] ?? '');

    $html = '';
    foreach ($items as $item) {
        if ('gap' === $item['type']) {
            $html .= renderMissingVolumeCard($item['num'], $seriesName, $basePath);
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

        $html .= renderBookCard($book, $rating, $isFavorite, $readableGenre, [
            'badges' => renderSeriesVolumeBadge($book),
        ]);
    }

    echo json_encode([
        'success' => true,
        'html' => $html,
        'has_more' => $page < $totalPages,
        'page' => $page,
        'total_pages' => $totalPages,
        'total_books' => $total,
    ]);
} catch (Throwable $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ]);
}
