<?php

// cron/orphaned_cleanup.php
// Удаляет из карантина файлы, у которых истёк срок хранения.
// Запуск: php cron/orphaned_cleanup.php [--dry-run]

if (PHP_SAPI !== 'cli') {
    http_response_code(403);
    exit("CLI only\n");
}

define('LOPDS_ROOT', __DIR__ . '/..');

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/BookQuarantine.php';

$dryRun = in_array('--dry-run', $argv ?? [], true) || in_array('-n', $argv ?? [], true);

$quarantine = new BookQuarantine();

echo "=====================================\n";
echo "ОЧИСТКА КАРАНТИНА ОСИРОТЕВШИХ ФАЙЛОВ\n";
echo "=====================================\n";
echo 'Каталог: ' . $quarantine->getDir() . "\n";
echo 'Хранение: ' . BookQuarantine::retentionDays() . " дней\n";
echo 'Старт: ' . date('Y-m-d H:i:s') . "\n\n";

if ($dryRun) {
    echo "[dry-run] Файлы не удаляются.\n\n";
    $expired = 0;
    $bytes = 0;
    foreach ($quarantine->all() as $entry) {
        if (empty($entry['is_expired'])) {
            continue;
        }
        ++$expired;
        $bytes += (int) ($entry['file_size'] ?? 0);
        echo '  - ' . ($entry['orphaned_name'] ?? '') . "\n";
    }
    echo "\nПросрочено: $expired (" . BookQuarantine::formatBytes($bytes) . ")\n";
    exit(0);
}

$result = $quarantine->purgeExpired();

echo 'Удалено файлов: ' . $result['deleted'] . "\n";
echo 'Освобождено: ' . BookQuarantine::formatBytes($result['bytes']) . "\n";
echo 'Завершено: ' . date('Y-m-d H:i:s') . "\n";

my_log(sprintf(
    'orphaned_cleanup: удалено %d файлов, освобождено %s',
    $result['deleted'],
    BookQuarantine::formatBytes($result['bytes']),
));
