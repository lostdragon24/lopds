<?php

// api/books.php

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/BookHelper.php';
require_once __DIR__ . '/../lib/Cache.php';
require_once __DIR__ . '/../lib/BookCard.php';
require_once __DIR__ . '/../init.php';

header('Content-Type: application/json');

try {
    $db = Database::getInstance();

    $page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
    $searchQuery = $_GET['q'] ?? '';
    $searchField = $_GET['field'] ?? 'all';
    $perPage = isset($_GET['per_page'])
        ? max(1, min(50, intval($_GET['per_page'])))
        : Config::getItemsPerPage();

    // Фильтры
    $filters = [
        'lang' => $_GET['lang'] ?? null,
        'format' => $_GET['format'] ?? null,
        'sort' => $_GET['sort'] ?? 'new',
        'genre' => $_GET['genre'] ?? null,
        'author' => $_GET['author'] ?? null,
        'series' => $_GET['series'] ?? null,
        'year' => $_GET['year'] ?? null,
    ];

    // Текущие фильтры (для логики)
    $currentGenre = $filters['genre'] ?? '';
    $currentAuthor = $filters['author'] ?? '';
    $currentSeries = $filters['series'] ?? '';

    // Логируем для отладки
    if (Config::isDevelopment()) {
        error_log("API Request - Page: $page, Genre: " . ($currentGenre ?: 'none') . ', Author: ' . ($currentAuthor ?: 'none') . ', Search: ' . ($searchQuery ?: 'none'));
    }

    // ============================================
    // ВЫБОР ЛОГИКИ ФИЛЬТРАЦИИ
    // ============================================

    // 1. Если есть и жанр, и автор — используем совместный фильтр
    if (!empty($searchQuery)) {
        $books = $db->searchBooks($searchQuery, $searchField, $page, $perPage, $filters);
        $totalBooks = $db->getSearchCount($searchQuery, $searchField, $filters);
    } elseif (!empty($currentGenre) && !empty($currentAuthor)) {
        // getFilteredBooks()/getFilteredBooksCount() принимают массив фильтров,
        // а не отдельные genre/author. Раньше здесь был неверный вызов.
        $books = $db->getFilteredBooks($filters, $page, $perPage);
        $totalBooks = $db->getFilteredBooksCount($filters);
    } elseif (!empty($currentGenre)) {
        $books = $db->getBooksByGenre($currentGenre, $page, $perPage, $filters);
        $totalBooks = $db->getBooksCountByGenre($currentGenre, $filters);
    } elseif (!empty($currentAuthor)) {
        $books = $db->getBooksByAuthor($currentAuthor, $page, $perPage, $filters);
        $totalBooks = $db->getBooksCountByAuthor($currentAuthor, $filters);
    } elseif (!empty($currentSeries)) {
        $books = $db->getBooksBySeries($currentSeries, $page, $perPage, $filters);
        $totalBooks = $db->getBooksCountBySeries($currentSeries, $filters);
    } elseif (!empty($filters['year'])) {
        // getRecentBooks() не умеет фильтровать по году, поэтому для
        // year-only (и year+lang/format) используем общий фильтр.
        $books = $db->getFilteredBooks($filters, $page, $perPage);
        $totalBooks = $db->getFilteredBooksCount($filters);
    } else {
        $books = $db->getRecentBooks($perPage, ($page - 1) * $perPage, $filters);
        $totalBooks = $db->getTotalBooksCount();
    }

    // Загружаем рейтинги и избранное
    $bookIds = array_column($books, 'id');
    $ratings = [];
    $userFavorites = [];

    if (!empty($bookIds)) {
        $ratings = $db->getRatingsForBooks($bookIds);

        $fingerprint = $_COOKIE['device_fp'] ?? $_SERVER['REMOTE_ADDR'];
        $userFavorites = $db->getFavoritesForBooks($bookIds, $fingerprint);
    }

    // Формируем HTML для карточек
    $html = '';
    foreach ($books as $book) {
        $bookId = $book['id'];
        $rating = $ratings[$bookId] ?? ['votes' => 0, 'average' => 0, 'average_rounded' => 0];
        $isFavorite = isset($userFavorites[$bookId]);

        // Получаем читаемое название жанра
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
        'has_more' => $page < ceil($totalBooks / $perPage),
        'page' => $page,
        'total_pages' => ceil($totalBooks / $perPage),
        'total_books' => $totalBooks,
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ]);
}
