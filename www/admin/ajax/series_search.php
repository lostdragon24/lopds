<?php

// admin/ajax/series_search.php
//
// AJAX-эндпоинт дедупликации серий: подбор похожих групп и слияние
// без перезагрузки страницы (по аналогии с book_search.php/author_search.php).

// ===== Не допускаем попадания предупреждений/ошибок в тело JSON =====
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');
error_reporting(E_ALL);
ini_set('log_errors', '1');

set_error_handler(function ($severity, $message, $file, $line) {
    if (!(error_reporting() & $severity)) {
        return false;
    }
    error_log("PHP: $message in " . basename($file) . ":$line");

    return true; // не даём PHP печатать ошибку в ответ
});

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
require_once __DIR__ . '/../SeriesDeduplicator.php';
require_once __DIR__ . '/../../init.php';

header('Content-Type: application/json; charset=utf-8');

if (!isset($_SESSION['admin_logged_in']) || true !== $_SESSION['admin_logged_in']) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Unauthorized']);
    exit;
}

$action = $_GET['action'] ?? $_POST['action'] ?? '';
$dedup = new SeriesDeduplicator();

try {
    // Единая проверка CSRF для мутирующих действий.
    if (in_array($action, ['merge'], true)) {
        $token = $_POST['csrf_token'] ?? '';
        if (!Config::validateCsrfToken($token)) {
            throw new Exception(__('admin_error_csrf_invalid'));
        }
    }

    switch ($action) {
        // Похожие серии (с ограничением по времени — отдаёт wasTruncated()).
        case 'suggest': {
            $threshold = isset($_GET['threshold']) ? (float) $_GET['threshold'] : 0.8;
            $threshold = max(0.5, min(0.99, $threshold));

            $max = (int) ($_GET['max'] ?? 100);
            $max = max(1, min(200, $max));

            $t0 = microtime(true);
            $groups = $dedup->findSimilarGroups($threshold, $max, 300, 25);

            echo json_encode([
                'success' => true,
                'groups' => $groups,
                'count' => count($groups),
                'truncated' => $dedup->wasTruncated(),
                'threshold' => $threshold,
                'elapsed' => round(microtime(true) - $t0, 2),
            ], JSON_UNESCAPED_UNICODE);
            break;
        }

            // Слияние одной группы: книги источников переходят в основную серию.
        case 'merge': {
            $target = (int) ($_POST['target_id'] ?? 0);

            $sources = $_POST['source_ids'] ?? [];
            if (is_string($sources)) {
                $sources = preg_split('/[\s,]+/', $sources, -1, PREG_SPLIT_NO_EMPTY);
            }
            $sources = array_values(array_filter(array_map('intval', (array) $sources), static function ($v) {
                return $v > 0;
            }));

            if ($target <= 0 || empty($sources)) {
                throw new Exception(__('admin_error_missing_params'));
            }

            $r = $dedup->mergeGroup($target, $sources);

            echo json_encode([
                'success' => true,
                'moved' => $r['moved'],
                'merged' => $r['merged'],
                'message' => sprintf(__('admin_series_merge_done'), $r['moved'], $r['merged']),
            ], JSON_UNESCAPED_UNICODE);
            break;
        }

        case 'stats': {
            echo json_encode([
                'success' => true,
                'stats' => $dedup->getStats(),
            ], JSON_UNESCAPED_UNICODE);
            break;
        }

        default:
            throw new Exception('Unknown action: ' . $action);
    }
} catch (Throwable $e) {
    if (!headers_sent()) {
        http_response_code(400);
    }
    error_log('series_search.php error: ' . $e->getMessage());
    echo json_encode([
        'success' => false,
        'message' => $e->getMessage(),
        'file' => basename($e->getFile()),
        'line' => $e->getLine(),
    ], JSON_UNESCAPED_UNICODE);
}
