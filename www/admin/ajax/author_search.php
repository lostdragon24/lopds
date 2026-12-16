<?php

// admin/ajax/author_search.php

// ===== Отключаем вывод ошибок в body =====
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);
ini_set('log_errors', '1');

// Перехватываем всё, что могло бы попасть в output
set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    error_log("PHP: $message in " . basename($file) . ":$line");
    return true;   // не даём PHP печатать ошибку
});

// Фатальные ошибки — тоже отдаём как JSON
register_shutdown_function(function () {
    $err = error_get_last();
    if ($err && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
        if (!headers_sent()) {
            http_response_code(500);
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode([
                'success' => false,
                'message' => 'Fatal: ' . $err['message'] . ' @ ' . basename($err['file']) . ':' . $err['line'],
            ], JSON_UNESCAPED_UNICODE);
        }
    }
});

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../lib/Database.php';
require_once __DIR__ . '/../../lib/Cache.php';
require_once __DIR__ . '/../AuthorDeduplicator.php';
require_once __DIR__ . '/../../init.php';

header('Content-Type: application/json');

if (!isset($_SESSION['admin_logged_in']) || true !== $_SESSION['admin_logged_in']) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$deduplicator = new AuthorDeduplicator();

try {
    // Единая проверка CSRF для всех мутирующих действий
    $mutatingActions = ['merge', 'merge_batch', 'delete_author'];
    if (in_array($action, $mutatingActions, true)) {
        $token = $_POST['csrf_token'] ?? '';
        if (!Config::validateCsrfToken($token)) {
            throw new Exception(__('admin_error_csrf_invalid'));
        }
    }

    switch ($action) {
        case 'get_authors':
            $page = (int) ($_GET['page'] ?? 1);
            $perPage = (int) ($_GET['perPage'] ?? 50);
            $search = trim($_GET['search'] ?? '');

            $result = $deduplicator->getAllAuthorsList($page, $perPage, $search);

            echo json_encode([
                'success' => true,
                'data' => $result,
            ]);
            break;

        case 'find_similar':
            $author = trim($_GET['author'] ?? '');
            $threshold = (float) ($_GET['threshold'] ?? 0.5);
            $limit = (int) ($_GET['limit'] ?? 20);

            if (empty($author)) {
                throw new Exception('Author name required');
            }

            $similar = $deduplicator->findSimilarForAuthor($author, $threshold, $limit);

            if (empty($similar) && $threshold > 0.3) {
                $similar = $deduplicator->findSimilarForAuthor($author, 0.3, $limit);
            }

            echo json_encode([
                'success' => true,
                'author' => $author,
                'similar' => $similar,
                'count' => count($similar),
                'threshold' => $threshold,
            ]);
            break;

        case 'merge':
            $main = trim($_POST['main'] ?? '');
            $duplicate = trim($_POST['duplicate'] ?? '');

            if (empty($main) || empty($duplicate)) {
                throw new Exception('Both author names required');
            }

            $result = $deduplicator->mergeAuthors($main, $duplicate);

            if (!$result['success'] && isset($result['suggestion'])) {
                $result2 = $deduplicator->mergeAuthors($result['suggestion'], $duplicate);
                echo json_encode($result2);
                exit;
            }

            echo json_encode($result);
            break;

        case 'merge_batch': {
            $main = trim((string) ($_POST['main'] ?? ''));
            $duplicatesJson = $_POST['duplicates'] ?? '[]';
            $duplicates = json_decode($duplicatesJson, true);

            if (!is_array($duplicates) || empty($duplicates)) {
                throw new Exception('Нечего объединять');
            }

            $result = $deduplicator->mergeAuthorsBatch($main, $duplicates);
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
            break;
        }

        case 'delete_author': {
            $author = trim((string) ($_POST['author'] ?? ''));

            if (empty($author)) {
                throw new Exception(__('author_deduplicate_msg_auth_not_specified'));
            }

            $result = $deduplicator->deleteAuthor($author);
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
            break;
        }

        default:
            throw new Exception('Unknown action: ' . $action);
    }
} catch (Throwable $e) {
    error_log('author_search.php error: ' . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'file'    => basename($e->getFile()),
        'line'    => $e->getLine(),
    ], JSON_UNESCAPED_UNICODE);
}
