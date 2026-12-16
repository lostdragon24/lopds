<?php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

define('LOPDS_ROOT', __DIR__ . '/..');
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';

$db = Database::getInstance();
$pdo = $db->getConnection();
$dbType = Config::getDbType();

echo "=== Миграция таблицы read_books ===\n";

if ('sqlite' === $dbType) {
    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS read_books (
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            user_fingerprint VARCHAR(64) NOT NULL,
            book_id INTEGER NOT NULL,
            finished_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE(user_fingerprint, book_id),
            FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE CASCADE
        )'
    );
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_read_books_user ON read_books(user_fingerprint)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_read_books_book ON read_books(book_id)');
    $pdo->exec('CREATE INDEX IF NOT EXISTS idx_read_books_finished ON read_books(finished_at DESC)');
} else {
    $pdo->exec(
        "CREATE TABLE IF NOT EXISTS read_books (
            id INT AUTO_INCREMENT PRIMARY KEY,
            user_fingerprint VARCHAR(64) NOT NULL,
            book_id INT NOT NULL,
            finished_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
            UNIQUE KEY unique_user_read (user_fingerprint, book_id),
            INDEX idx_read_books_user (user_fingerprint),
            INDEX idx_read_books_book (book_id),
            INDEX idx_read_books_finished (finished_at),
            FOREIGN KEY (book_id) REFERENCES books(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci"
    );
}

// Проверяем результат
$tableExists = false;
if ('sqlite' === $dbType) {
    $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='read_books'");
    $tableExists = false !== $stmt->fetchColumn();
} else {
    $stmt = $pdo->query("SHOW TABLES LIKE 'read_books'");
    $tableExists = false !== $stmt->fetchColumn();
}

echo $tableExists
    ? "  ✅ Таблица read_books готова\n"
    : "  ❌ Не удалось создать таблицу read_books\n";

echo "=== Миграция завершена ===\n";
