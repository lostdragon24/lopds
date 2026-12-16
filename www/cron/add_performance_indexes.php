<?php

// cron/add_performance_indexes.php
//
// Безопасно (идемпотентно) добавляет индексы, необходимые для быстрой работы
// index.php и stats.php на больших базах (400k+ книг).
//
// Запуск из консоли, обязательно от пользователя веб-сервера (www-data),
// иначе скрипт не сможет прочитать config/.env и записать журнал SQLite:
//
//   sudo -u www-data php /var/www/html/lopds/cron/add_performance_indexes.php
//
// Можно явно указать путь к БД (если .env недоступен текущему пользователю):
//
//   sudo php cron/add_performance_indexes.php --db=/var/www/html/lopds/data/mybooks.db
//
// Скрипт НЕ делает VACUUM и не удаляет данные — только создаёт недостающие
// индексы и обновляет статистику планировщика.

if ('cli' !== PHP_SAPI) {
    http_response_code(403);
    exit("This script must be run from CLI\n");
}

define('LOPDS_ROOT', dirname(__DIR__));

// ============================================
// РАЗБОР АРГУМЕНТОВ
// ============================================
$cliDbPath = null;
foreach (array_slice($argv, 1) as $i => $arg) {
    if (0 === strpos($arg, '--db=')) {
        $cliDbPath = substr($arg, 5);
    } elseif ('--db' === $arg && isset($argv[$i + 2])) {
        $cliDbPath = $argv[$i + 2];
    } elseif ('--help' === $arg || '-h' === $arg) {
        echo "Использование:\n";
        echo "  php cron/add_performance_indexes.php [--db=/путь/к/базе.db]\n";
        exit(0);
    }
}

$envFile = LOPDS_ROOT . '/config/.env';
if (!is_readable($envFile)) {
    fwrite(STDERR, "⚠️  Файл {$envFile} недоступен для чтения текущему пользователю.\n");
    fwrite(STDERR, "   Запустите скрипт от www-data: sudo -u www-data php " . __FILE__ . "\n");
    fwrite(STDERR, "   либо укажите путь явно: --db=/path/to/mybooks.db\n\n");
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/DbIndexes.php';

$dbType = Config::getDbType();
$dbConfig = Config::getDbConfig();

// Явный путь из CLI имеет приоритет (актуально для SQLite).
if (null !== $cliDbPath && 'sqlite' === $dbType) {
    $dbConfig['path'] = $cliDbPath;
}

echo "=====================================\n";
echo 'ИНДЕКСЫ ДЛЯ ПРОИЗВОДИТЕЛЬНОСТИ (' . strtoupper($dbType) . ")\n";
echo "=====================================\n";
echo 'Старт:          ' . date('Y-m-d H:i:s') . "\n";
echo 'Пользователь:   ' . (function_exists('posix_getpwuid') ? (posix_getpwuid(posix_geteuid())['name'] ?? '?') : get_current_user()) . "\n";
if ('sqlite' === $dbType) {
    echo 'Файл БД:        ' . $dbConfig['path'] . "\n";
}
echo "\n";

try {
    if ('sqlite' === $dbType) {
        $path = $dbConfig['path'];

        if (!file_exists($path)) {
            throw new Exception(
                "Файл БД не найден: {$path}\n" .
                "Похоже, config/.env не прочитан (у него права 600 www-data) и взят путь по умолчанию.\n" .
                "Запустите: sudo -u www-data php " . __FILE__ . "\n" .
                "или укажите путь: php " . __FILE__ . " --db=/var/www/html/lopds/data/mybooks.db"
            );
        }

        $dbDir = dirname($path);
        if (!is_writable($path)) {
            throw new Exception("Нет прав на запись в файл БД: {$path}");
        }
        // SQLite для rollback-журнала нужен каталог с правом записи.
        if (!is_writable($dbDir)) {
            throw new Exception(
                "Нет прав на запись в каталог БД: {$dbDir}\n" .
                "Именно поэтому индекс не создался. Запустите скрипт от www-data:\n" .
                "  sudo -u www-data php " . __FILE__ . "\n" .
                "Если нужно от root: sudo php " . __FILE__ . " --db={$path}"
            );
        }

        $pdo = new PDO('sqlite:' . $path);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdo->exec('PRAGMA busy_timeout = 60000');

        // Полный канонический набор индексов берём из единого реестра
        // (lib/DbIndexes.php), а не из локального списка — так он не
        // расходится со сканером и install-скриптом.
        $statements = DbIndexes::createStatements('sqlite');

        $existing = [];
        foreach (array_unique(array_column($statements, 'table')) as $table) {
            foreach ($pdo->query("PRAGMA index_list('{$table}')")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $existing[$table][$row['name']] = true;
            }
        }

        foreach ($statements as $s) {
            if (isset($existing[$s['table']][$s['name']])) {
                echo "  ✓ Индекс уже существует: {$s['name']}\n";
                continue;
            }

            $start = microtime(true);
            $pdo->exec($s['sql']);
            printf("  ✅ Создан индекс %s (%s) (%.2f сек)\n", $s['name'], $s['columns'], microtime(true) - $start);
        }

        echo "\nОбновление статистики планировщика (ANALYZE)...\n";
        $start = microtime(true);
        $pdo->exec('ANALYZE');
        printf("  ✅ ANALYZE выполнен (%.2f сек)\n", microtime(true) - $start);

        // Проверяем, что индексы реально на месте.
        $missing = [];
        foreach ($statements as $s) {
            $now = [];
            foreach ($pdo->query("PRAGMA index_list('{$s['table']}')")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $now[$row['name']] = true;
            }
            if (!isset($now[$s['name']])) {
                $missing[] = $s['name'];
            }
        }
        if (!empty($missing)) {
            throw new Exception('Индексы отсутствуют после создания: ' . implode(', ', $missing));
        }
        echo "\n  ✅ Проверка: все индексы реестра присутствуют в БД\n";

        $pdo = null;
    } elseif ('mysql' === $dbType) {
        $dsn = 'mysql:host=' . $dbConfig['host']
             . (isset($dbConfig['port']) ? ';port=' . $dbConfig['port'] : '')
             . ';dbname=' . $dbConfig['name']
             . ';charset=utf8mb4';
        $pdo = new PDO($dsn, $dbConfig['user'], $dbConfig['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);

        // 1. Удаляем устаревшие индексы (прежние имена install-скрипта),
        //    чтобы рядом с каноническими не оставалось дубликатов.
        foreach (DbIndexes::legacyIndexes('mysql') as $name => $table) {
            $exists = false;
            foreach ($pdo->query("SHOW INDEX FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if ($name === $row['Key_name']) {
                    $exists = true;
                    break;
                }
            }
            if ($exists) {
                $pdo->exec("DROP INDEX `{$name}` ON `{$table}`");
                echo "  🗑  Удалён устаревший индекс: {$name} ({$table})\n";
            }
        }

        // 2. Создаём недостающие канонические индексы.
        $statements = DbIndexes::createStatements('mysql');

        $existing = [];
        foreach (array_unique(array_column($statements, 'table')) as $table) {
            foreach ($pdo->query("SHOW INDEX FROM `{$table}`")->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $existing[$table][$row['Key_name']] = true;
            }
        }

        foreach ($statements as $s) {
            if (isset($existing[$s['table']][$s['name']])) {
                echo "  ✓ Индекс уже существует: {$s['name']}\n";
                continue;
            }

            $start = microtime(true);
            $pdo->exec($s['sql']);
            printf("  ✅ Создан индекс %s (%s) (%.2f сек)\n", $s['name'], $s['columns'], microtime(true) - $start);
        }

        echo "\nОбновление статистики таблицы (ANALYZE TABLE)...\n";
        $pdo->query('ANALYZE TABLE books')->fetchAll();
        echo "  ✅ ANALYZE TABLE выполнен\n";

        $pdo = null;
    } else {
        throw new Exception('Неподдерживаемый тип БД: ' . $dbType);
    }
} catch (Exception $e) {
    fwrite(STDERR, "\n❌ ОШИБКА: " . $e->getMessage() . "\n");
    exit(1);
}

echo "\nЗавершено: " . date('Y-m-d H:i:s') . "\n";
echo "-------------------------------------\n";
echo "Готово. Для проверки плана запроса:\n";
echo "  EXPLAIN QUERY PLAN SELECT * FROM books ORDER BY added_date DESC, id DESC LIMIT 20;\n";
