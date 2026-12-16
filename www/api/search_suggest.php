<?php

// api/search_suggest.php - подсказки для поиска

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/GenreManager.php';
require_once __DIR__ . '/../init.php';

header('Content-Type: application/json');

$query = trim($_GET['q'] ?? '');
$field = $_GET['field'] ?? 'all'; // all, title, author, series, genre
$limit = min(15, max(5, (int) ($_GET['limit'] ?? 8)));

if (mb_strlen($query, 'UTF-8') < 2) {
    echo json_encode(['success' => true, 'results' => []]);
    exit;
}

try {
    $db = Database::getInstance();
    $results = [];

    switch ($field) {
        case 'author':
            $results = $db->suggestAuthors($query, $limit);
            break;
        case 'series':
            $results = $db->suggestSeries($query, $limit);
            break;
        case 'title':
            $results = $db->suggestTitles($query, $limit);
            break;
        case 'genre':
            $results = suggestGenres($query, $limit);
            break;
        case 'all':
        default:
            // Комбинированный поиск: топ-3 из каждой категории
            $perCategory = max(2, (int) floor($limit / 3));
            $results = array_merge(
                $db->suggestAuthors($query, $perCategory),
                $db->suggestSeries($query, $perCategory),
                $db->suggestTitles($query, $perCategory),
            );
            // Сортируем по релевантности (если нужно)
            usort($results, function ($a, $b) {
                return ($b['count'] ?? 0) <=> ($a['count'] ?? 0);
            });
            $results = array_slice($results, 0, $limit);
            break;
    }

    echo json_encode([
        'success' => true,
        'results' => $results,
        'query' => $query,
        'field' => $field,
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
    ]);
}

/**
 * Подсказки по жанрам (из GenreManager).
 */
function suggestGenres($query, $limit)
{
    $allGenres = GenreManager::getAllGenres();
    $queryLower = mb_strtolower($query, 'UTF-8');
    $matches = [];

    foreach ($allGenres as $code => $name) {
        $nameLower = mb_strtolower($name, 'UTF-8');
        if (false !== mb_strpos($nameLower, $queryLower)) {
            $matches[] = [
                'type' => 'genre',
                'value' => $code,          // для URL: index.php?field=genre&q=CODE
                'label' => $name,           // для отображения
                'count' => null,
            ];
        }
    }

    return array_slice($matches, 0, $limit);
}
