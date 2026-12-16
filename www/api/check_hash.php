<?php

// api/check_hash.php
// Проверка, есть ли файл с таким хешем в базе

// Никогда не отдаём HTML-предупреждения PHP в JSON-ответ.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../init.php';

header('Content-Type: application/json; charset=utf-8');

if ('POST' !== $_SERVER['REQUEST_METHOD']) {
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

$hash = $_POST['hash'] ?? '';
ini_set("pcre.jit", "0");
// Валидация: MD5 — 32 hex-символа, SHA-256 — 64
if (!preg_match('/^[a-f0-9]{32}$|^[a-f0-9]{64}$/i', $hash)) {
    echo json_encode(['success' => false, 'message' => 'Invalid hash']);
    exit;
}

try {
    $db = Database::getInstance();
    $pdo = $db->getConnection();

    $stmt = $pdo->prepare('
        SELECT id, title, author, series, series_number,
               file_type, file_size, added_date
        FROM books
        WHERE file_hash = ?
        LIMIT 1
    ');
    $stmt->execute([$hash]);
    $book = $stmt->fetch(PDO::FETCH_ASSOC);

    if ($book) {
        echo json_encode([
            'success'  => true,
            'exists'   => true,
            'book'     => [
                'id'            => (int) $book['id'],
                'title'         => $book['title'],
                'author'        => $book['author'],
                'series'        => $book['series'],
                'series_number' => $book['series_number'],
                'file_type'     => strtoupper($book['file_type']),
                'file_size'     => (int) $book['file_size'],
                'added_date'    => $book['added_date'],
                'url'           => '/book_detail.php?id=' . $book['id'],
            ],
        ]);
    } else {
        echo json_encode([
            'success' => true,
            'exists'  => false,
        ]);
    }

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => 'DB error: ' . $e->getMessage(),
    ]);
}
