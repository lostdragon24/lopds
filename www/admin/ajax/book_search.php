<?php

// admin/ajax/book_search.php

require_once __DIR__ . '/../../config/config.php';
require_once __DIR__ . '/../../lib/Database.php';
require_once __DIR__ . '/../../lib/Cache.php';
require_once __DIR__ . '/../../lib/JsonStream.php';
require_once __DIR__ . '/../BookDeduplicator.php';
require_once __DIR__ . '/../../init.php';

header('Content-Type: application/json; charset=utf-8');
header('X-Accel-Buffering: no');
@ini_set('zlib.output_compression', '0');
@ini_set('output_buffering', '0');

if (!isset($_SESSION['admin_logged_in']) || true !== $_SESSION['admin_logged_in']) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';

try {
    $dedup = new BookDeduplicator();

    switch ($action) {

        // ============================================================
        // ТОЧНЫЕ ДУБЛИКАТЫ — страница с ключом
        // ============================================================
        case 'exact_page': {
            $cursor  = isset($_GET['cursor']) && $_GET['cursor'] !== ''
                     ? (string) $_GET['cursor'] : null;
            $perPage = max(1, min(200, (int) ($_GET['per_page'] ?? 50)));

            $page = $dedup->exactGroupsPage($cursor, $perPage);

            $j = new JsonStream();
            $j->openObject();
            $j->keyValue('success', true);
            $j->streamCollection('groups', (function () use ($page) {
                foreach ($page['groups'] as $g) {
                    yield $g;
                }
            })());
            $j->keyValue('next_cursor', $page['next_cursor']);
            $j->keyValue('has_more', $page['has_more']);
            $j->keyValue('total_groups', $page['total_groups']);
            $j->closeObject();
            $j->flush();
            exit;
        }

        case 'find_exact':
            $groups = $dedup->findExactDuplicates();
            echo json_encode([
                'success'     => true,
                'groups'      => $groups,
                'count'       => count($groups),
                'total_books' => array_sum(array_column($groups, 'count')),
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'find_similar':
            $threshold = isset($_GET['threshold']) ? (float) $_GET['threshold'] : 0.85;
            $result = $dedup->findSimilarDuplicates($threshold);
            echo json_encode([
                'success'     => true,
                'pairs'       => $result['pairs'],
                'count'       => count($result['pairs']),
                'total_found' => $result['total_found'],
                'threshold'   => $threshold,
            ], JSON_UNESCAPED_UNICODE);
            break;

            // ============================================================
            // УДАЛЕНИЕ ГРУПП
            // ============================================================
        case 'delete_batch': {
            $token = $_POST['csrf_token'] ?? '';
            if (!Config::validateCsrfToken($token)) {
                throw new Exception(__('admin_error_csrf_invalid'));
            }

            $groupsJson = $_POST['groups'] ?? '[]';
            $groups = json_decode($groupsJson, true);

            if (!is_array($groups) || empty($groups)) {
                throw new Exception(__('no_groups_delete'));
            }

            $result = $dedup->deleteGroupsBatch($groups);
            echo json_encode($result, JSON_UNESCAPED_UNICODE);
            break;
        }

        case 'delete_books': {
            $token = $_POST['csrf_token'] ?? '';
            if (!Config::validateCsrfToken($token)) {
                throw new Exception(__('admin_error_csrf_invalid'));
            }

            $ids    = $_POST['ids'] ?? [];
            $keepId = (int) ($_POST['keep_id'] ?? 0);
            if (!is_array($ids)) {
                $ids = [$ids];
            }

            echo json_encode($dedup->deleteBooks($ids, $keepId), JSON_UNESCAPED_UNICODE);
            break;
        }

        case 'history':
            echo json_encode([
                'success' => true,
                'history' => $dedup->getDeletionHistory(50),
            ], JSON_UNESCAPED_UNICODE);
            break;

        case 'stats':
            echo json_encode([
                'success' => true,
                'stats'   => $dedup->getStats(),
            ], JSON_UNESCAPED_UNICODE);
            break;
        case 'similar_page': {
            $cursor    = isset($_GET['cursor']) && $_GET['cursor'] !== ''
                       ? (string) $_GET['cursor'] : null;
            $perPage   = max(1, min(100, (int) ($_GET['per_page'] ?? 20)));
            $threshold = isset($_GET['threshold']) ? (float) $_GET['threshold'] : 0.85;
            $threshold = max(0.5, min(0.99, $threshold));

            $page = $dedup->similarPairsPage($cursor, $perPage, $threshold);

            $j = new JsonStream();
            $j->openObject();
            $j->keyValue('success', true);
            $j->streamCollection('pairs', (function () use ($page) {
                foreach ($page['pairs'] as $p) {
                    yield $p;
                }
            })());
            $j->keyValue('next_cursor', $page['next_cursor']);
            $j->keyValue('has_more', $page['has_more']);
            $j->keyValue('total_authors', $page['total_authors']);
            $j->keyValue('scanned_authors', $page['scanned_authors']);
            $j->keyValue('threshold', $threshold);
            $j->closeObject();
            $j->flush();
            exit;
        }

        default:
            throw new Exception('Unknown action: ' . $action);
    }
} catch (Throwable $e) {
    if (!headers_sent()) {
        http_response_code(500);
    }
    my_log('book_search.php error: ' . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'file'    => basename($e->getFile()),
        'line'    => $e->getLine(),
    ], JSON_UNESCAPED_UNICODE);
}
