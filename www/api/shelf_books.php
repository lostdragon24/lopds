<?php

// api/shelf_books.php — AJAX-подгрузка книг «умной полки» (бесконечный скролл).
// Зеркалирует api/series_books.php.

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/BookCard.php';
require_once __DIR__ . '/../lib/SmartShelves.php';
require_once __DIR__ . '/../init.php';

header('Content-Type: application/json');

try {
    $db = Database::getInstance();
    $shelves = new SmartShelves();
    $shelves->ensureSchema();

    $shelfId = isset($_GET['id']) ? (int) $_GET['id'] : 0;
    $page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
    $perPage = isset($_GET['per_page'])
        ? max(1, min(100, (int) $_GET['per_page']))
        : Config::getItemsPerPage();

    if ($shelfId <= 0) {
        throw new InvalidArgumentException('shelf id required');
    }

    $fingerprint = SmartShelves::currentFingerprint();

    $shelf = $shelves->getShelf($shelfId);
    // Личные полки доступны только владельцу (иначе — «не найдено»).
    if (!$shelf || !$shelves->canView($shelf, $fingerprint)) {
        throw new RuntimeException('shelf not found');
    }

    $total = $shelves->countShelfBooksCached($shelf, $fingerprint);
    $totalPages = max(1, (int) ceil($total / $perPage));

    $books = $shelves->getShelfBooksCached($shelf, $perPage, ($page - 1) * $perPage, $fingerprint);

    $ratings = [];
    $userFavorites = [];
    $bookIds = array_column($books, 'id');
    if (!empty($bookIds)) {
        $ratings = $db->getRatingsForBooks($bookIds);
        $userFavorites = $db->getFavoritesForBooks($bookIds, $fingerprint ?: ($_SERVER['REMOTE_ADDR'] ?? ''));
    }

    $html = '';
    foreach ($books as $book) {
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

        $html .= renderBookCard($book, $rating, $isFavorite, $readableGenre);
    }

    echo json_encode([
        'success' => true,
        'html' => $html,
        'has_more' => $page < $totalPages,
        'page' => $page,
        'total_pages' => $totalPages,
        'total_items' => $total,
    ]);
} catch (Throwable $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ]);
}
