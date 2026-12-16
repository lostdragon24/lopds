<?php

// api/series.php — AJAX-подгрузка карточек серий (бесконечный скролл).
// Зеркалирует api/books.php.

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/SeriesManager.php';
require_once __DIR__ . '/../lib/SeriesCard.php';
require_once __DIR__ . '/../init.php';

header('Content-Type: application/json');

try {
    $mgr = new SeriesManager();

    $page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
    $perPage = isset($_GET['per_page'])
        ? max(1, min(100, (int) $_GET['per_page']))
        : Config::getItemsPerPage();
    $q = isset($_GET['q']) ? trim((string) $_GET['q']) : '';

    // Базовый путь: .../api/series.php -> .../ (нужен для ссылок и обложек).
    $basePath = rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'])), '/');

    if ('' !== $q) {
        $all = $mgr->searchSeries($q, 200);
        $total = count($all);
        $offset = ($page - 1) * $perPage;
        $items = array_slice($all, $offset, $perPage);
    } else {
        $total = $mgr->getSeriesCount();
        $items = $mgr->listSeries($page, $perPage, 'books');
    }

    $totalPages = max(1, (int) ceil($total / $perPage));

    $html = '';
    foreach ($items as $s) {
        $html .= renderSeriesCard($s, $basePath);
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
