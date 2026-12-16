<?php

// cron/optimize_tables.php

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

// Определяем константу, чтобы config.php знал, что это не прямой доступ
define('LOPDS_ROOT', __DIR__ . '/..');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/Cache.php';

$db = Database::getInstance();
$dbType = Config::getDbType();

echo "=====================================\n";
echo 'ОПТИМИЗАЦИЯ БАЗЫ ДАННЫХ (' . strtoupper($dbType) . ")\n";
echo "=====================================\n";
echo 'Старт: ' . date('Y-m-d H:i:s') . "\n\n";

// Логируем запуск
my_log('[' . date('Y-m-d H:i:s') . '] Запуск полной оптимизации БД');

try {
    // ========== 1. ОПТИМИЗАЦИЯ В ЗАВИСИМОСТИ ОТ ТИПА БД ==========
    if ('mysql' === $dbType) {
        echo "MySQL оптимизация:\n";
        echo "------------------\n";

        // 1.1-1.3 Индексы — из единого реестра (lib/DbIndexes.php), чтобы
        // список не расходился со сканером и install-скриптом.
        require_once __DIR__ . '/../lib/DbIndexes.php';

        // Удаляем устаревшие индексы (дубликаты по столбцам).
        foreach (DbIndexes::legacyIndexes('mysql') as $name => $table) {
            $exists = false;
            foreach ($db->getConnection()->query("SHOW INDEX FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($name === $row['Key_name']) {
                    $exists = true;
                    break;
                }
            }
            if ($exists) {
                try {
                    $db->getConnection()->exec("DROP INDEX `{$name}` ON `{$table}`");
                    echo "  🗑  Удалён устаревший индекс: $name ($table)\n";
                } catch (Exception $e) {
                    echo "  ❌ Ошибка удаления $name: " . $e->getMessage() . "\n";
                }
            }
        }

        $statements = DbIndexes::createStatements('mysql');

        $existingIndexes = [];
        foreach (array_unique(array_column($statements, 'table')) as $table) {
            foreach ($db->getConnection()->query("SHOW INDEX FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $existingIndexes[$table][$row['Key_name']] = true;
            }
        }

        echo "\nПроверка индексов:\n";
        foreach ($statements as $s) {
            if (isset($existingIndexes[$s['table']][$s['name']])) {
                echo "  ✓ Индекс уже существует: {$s['name']}\n";
                continue;
            }
            try {
                $db->getConnection()->exec($s['sql']);
                echo "  ✅ Создан индекс: {$s['name']} ({$s['columns']})\n";
            } catch (Exception $e) {
                echo "  ❌ Ошибка создания {$s['name']}: " . $e->getMessage() . "\n";
            }
        }

        // 1.4 Анализ и оптимизация таблиц
        echo "\nОптимизация таблиц:\n";
        $tables = ['books', 'book_ratings', 'book_favorites'];
        foreach ($tables as $table) {
            try {
                $db->getConnection()->exec("OPTIMIZE TABLE $table");
                echo "  ✅ Таблица $table оптимизирована\n";

                $db->getConnection()->exec("ANALYZE TABLE $table");
                echo "  ✅ Статистика таблицы $table обновлена\n";
            } catch (Exception $e) {
                echo "  ❌ Ошибка оптимизации $table: " . $e->getMessage() . "\n";
            }
        }
    } elseif ('sqlite' === $dbType) {
        echo "SQLite оптимизация:\n";
        echo "------------------\n";

        // 2.1 PRAGMA оптимизации
        $pragmas = [
            'PRAGMA journal_mode = WAL',
            'PRAGMA synchronous = NORMAL',
            'PRAGMA cache_size = -64000',
            'PRAGMA temp_store = memory',
            'PRAGMA mmap_size = 268435456', // 256MB для memory-mapped I/O
        ];

        foreach ($pragmas as $pragma) {
            try {
                $db->getConnection()->exec($pragma);
                echo "  ✅ $pragma\n";
            } catch (Exception $e) {
                echo '  ❌ Ошибка: ' . $e->getMessage() . "\n";
            }
        }

        // 2.2 Создание индексов для SQLite — из единого реестра.
        echo "\nСоздание индексов:\n";

        require_once __DIR__ . '/../lib/DbIndexes.php';

        foreach (DbIndexes::createStatements('sqlite') as $s) {
            try {
                $db->getConnection()->exec($s['sql']);
                echo "  ✅ {$s['name']}\n";
            } catch (Exception $e) {
                echo '  ❌ Ошибка ' . $s['name'] . ': ' . $e->getMessage() . "\n";
            }
        }

        // 2.3 VACUUM (сжатие базы)
        echo "\nСжатие базы данных (VACUUM):\n";
        try {
            $db->getConnection()->exec('VACUUM');
            echo "  ✅ База данных сжата\n";
        } catch (Exception $e) {
            echo '  ❌ Ошибка VACUUM: ' . $e->getMessage() . "\n";
        }
    }

    // ========== 3. ОБЩИЕ ОПТИМИЗАЦИИ ДЛЯ ОБЕИХ БД ==========
    echo "\n";
    echo "=====================================\n";
    echo "ОБЩИЕ ОПТИМИЗАЦИИ\n";
    echo "=====================================\n";

    // 3.1 Очистка старых данных (если нужно)
    echo "\nОчистка старых данных:\n";
    try {
        // Удаляем записи о рейтингах для несуществующих книг
        $stmt = $db->getConnection()->prepare('
            DELETE FROM book_ratings
            WHERE book_id NOT IN (SELECT id FROM books)
        ');
        $stmt->execute();
        $deleted = $stmt->rowCount();
        echo "  ✅ Удалено $deleted записей рейтингов для несуществующих книг\n";

        // Удаляем записи избранного для несуществующих книг
        $stmt = $db->getConnection()->prepare('
            DELETE FROM book_favorites
            WHERE book_id NOT IN (SELECT id FROM books)
        ');
        $stmt->execute();
        $deleted = $stmt->rowCount();
        echo "  ✅ Удалено $deleted записей избранного для несуществующих книг\n";
    } catch (Exception $e) {
        echo '  ❌ Ошибка очистки: ' . $e->getMessage() . "\n";
    }

    // 3.2 Обновление кэша
    echo "\nОбновление кэша:\n";
    try {
        // Очищаем старый кэш
        Cache::clear();
        echo "  ✅ Кэш APCu очищен\n";

        // Удаляем файловый кэш
        $cacheDir = Config::getCacheDir();
        if (is_dir($cacheDir)) {
            $files = glob($cacheDir . '/*');
            foreach ($files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            echo '  ✅ Файловый кэш очищен (' . count($files) . " файлов)\n";
        }

        // Прогреваем кэш для топ книг
        echo "\nПрогрев кэша:\n";

        // Топ книги
        $start = microtime(true);
        $topBooks = $db->getConnection()->query('
            SELECT b.id, b.title, b.author, b.series, b.series_number,
                   b.genre, b.file_type, b.added_date,
                   COALESCE(AVG(r.rating), 0) as avg_rating,
                   COUNT(r.id) as votes_count
            FROM books b
            LEFT JOIN book_ratings r ON b.id = r.book_id
            GROUP BY b.id
            HAVING votes_count >= 1
            ORDER BY avg_rating DESC, votes_count DESC, b.title
            LIMIT 100
        ')->fetchAll();

        Cache::set('top_rated_all_v3', $topBooks, 'statistics', 1800);
        $time = microtime(true) - $start;
        echo '  ✅ Кэш топ книг обновлен (' . round($time, 2) . " сек)\n";

        // Статистика
        $start = microtime(true);
        $stats = [
            'total_books' => $db->getConnection()->query('SELECT COUNT(*) FROM books')->fetchColumn(),
            'total_authors' => $db->getConnection()->query('SELECT COUNT(DISTINCT author) FROM books WHERE author IS NOT NULL')->fetchColumn(),
            'total_genres' => $db->getConnection()->query('SELECT COUNT(DISTINCT genre) FROM books WHERE genre IS NOT NULL')->fetchColumn(),
            'total_series' => $db->getConnection()->query('SELECT COUNT(DISTINCT series) FROM books WHERE series IS NOT NULL')->fetchColumn(),
        ];

        Cache::set('collection_stats', $stats, 'statistics', 3600);
        $time = microtime(true) - $start;
        echo '  ✅ Кэш статистики обновлен (' . round($time, 2) . " сек)\n";
    } catch (Exception $e) {
        echo '  ❌ Ошибка обновления кэша: ' . $e->getMessage() . "\n";
    }

    // ========== 4. ИТОГ ==========
    echo "\n";
    echo "=====================================\n";
    echo "ИТОГИ ОПТИМИЗАЦИИ\n";
    echo "=====================================\n";

    // Статистика таблиц
    if ('mysql' === $dbType) {
        $stmt = $db->getConnection()->query("
            SELECT
                table_name,
                ROUND(((data_length + index_length) / 1024 / 1024), 2) as size_mb,
                table_rows
            FROM information_schema.tables
            WHERE table_schema = DATABASE()
            AND table_name IN ('books', 'book_ratings', 'book_favorites')
        ");

        while ($row = $stmt->fetch()) {
            echo $row['table_name'] . ': ' . $row['size_mb'] . ' MB, ' . number_format($row['table_rows']) . " строк\n";
        }
    }

    $totalTime = microtime(true) - $_SERVER['REQUEST_TIME_FLOAT'];
    echo "\nВремя выполнения: " . round($totalTime, 2) . " сек\n";
    echo 'Завершено: ' . date('Y-m-d H:i:s') . "\n";

    my_log('[' . date('Y-m-d H:i:s') . '] Оптимизация завершена за ' . round($totalTime, 2) . ' сек');
} catch (Exception $e) {
    my_log('[' . date('Y-m-d H:i:s') . '] Ошибка при оптимизации: ' . $e->getMessage());
    echo "\n❌ ОШИБКА: " . $e->getMessage() . "\n";
}

echo "\n=====================================\n";
