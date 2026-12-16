<?php

/**
 * BookQuarantine — единая точка «карантина» физических файлов книг.
 *
 * Зачем: при удалении книги из БД физический файл остаётся в books/, и
 * следующий проход сканера снова добавляет его в базу — дубликат «оживает».
 *
 * Решение: перед удалением строки БД неархивный файл переносится в
 * orphaned/ и фиксируется в orphaned/manifest.json. Сканер books/ его
 * больше не видит, а восстановить файл можно со страницы «Осиротевшие файлы».
 *
 * Архивы НЕ трогаются: архив неизменен, archive_hash тот же — сканер не
 * пересканирует архив, поэтому удалённые из БД записи не восстановятся.
 * Лишние файлы внутри архивов остаются осознанным компромиссом.
 */
class BookQuarantine
{
    public const DEFAULT_RETENTION_DAYS = 30;
    public const MANIFEST_VERSION = 1;

    private string $dir;
    private string $manifestPath;
    private string $lockPath;
    private int $retentionDays;

    public function __construct(?string $dir = null, ?int $retentionDays = null)
    {
        $this->dir = rtrim($dir ?? self::resolveDir(), '/');
        $this->manifestPath = $this->dir . '/manifest.json';
        $this->lockPath = $this->dir . '/.manifest.lock';
        $this->retentionDays = $retentionDays ?? self::retentionDays();
    }

    /**
     * Каталог карантина из конфига (Config/PathManager), иначе basepath/orphaned.
     */
    public static function resolveDir(): string
    {
        if (class_exists('Config') && method_exists('Config', 'getOrphanedDir')) {
            return rtrim(Config::getOrphanedDir(), '/');
        }
        if (class_exists('PathManager') && method_exists('PathManager', 'getOrphanedDir')) {
            return rtrim(PathManager::getOrphanedDir(), '/');
        }
        if (class_exists('Config') && method_exists('Config', 'getBasePath')) {
            return rtrim(Config::getBasePath() . '/orphaned', '/');
        }

        return rtrim(dirname(__DIR__) . '/orphaned', '/');
    }

    public static function retentionDays(): int
    {
        $days = 0;
        if (function_exists('env')) {
            $days = (int) env('ORPHANED_RETENTION_DAYS', self::DEFAULT_RETENTION_DAYS);
        }
        if ($days <= 0) {
            $days = self::DEFAULT_RETENTION_DAYS;
        }

        return $days;
    }

    public function getDir(): string
    {
        return $this->dir;
    }

    public function getManifestPath(): string
    {
        return $this->manifestPath;
    }

    // ============================================================
    // ПЕРЕНОС В КАРАНТИН
    // ============================================================

    /**
     * Поместить один файл в карантин.
     *
     * @return array{status:string,book_id:int,entry_id:?string,orphaned_path:?string,message:string}
     *               status: moved | skipped_archive | missing | error
     */
    public function quarantineFile(array $book, string $reason = 'delete'): array
    {
        $results = $this->quarantineMany([$book], $reason);

        return $results[0];
    }

    /**
     * Пакетный перенос. Двигает файлы и одной операцией пишет манифест.
     *
     * @param array<int,array> $books
     *
     * @return array<int,array> по элементу на книгу (см. quarantineFile)
     */
    public function quarantineMany(array $books, string $reason = 'delete'): array
    {
        $results = [];
        $entries = [];

        foreach ($books as $book) {
            $moved = $this->moveOne($book, $reason);
            $results[] = $moved['result'];
            if (null !== $moved['entry']) {
                $entries[] = $moved['entry'];
            }
        }

        if (!empty($entries)) {
            try {
                $this->appendEntries($entries);
            } catch (Throwable $e) {
                my_log('BookQuarantine: manifest append failed: ' . $e->getMessage(), 'ERROR');
            }
        }

        return $results;
    }

    /**
     * Переместить файл и вернуть результат + запись манифеста (без записи на диск).
     *
     * @return array{result:array,entry:?array}
     */
    private function moveOne(array $book, string $reason): array
    {
        $id = (int) ($book['id'] ?? 0);

        // Архивы не трогаем — они не пересканируются, файл общий для многих записей.
        if ('' !== trim((string) ($book['archive_path'] ?? ''))) {
            return [
                'result' => $this->result('skipped_archive', $id, null, null),
                'entry' => null,
            ];
        }

        $source = (string) ($book['file_path'] ?? '');
        if ('' === $source) {
            return [
                'result' => $this->result('missing', $id, null, $source),
                'entry' => null,
            ];
        }

        $realSource = realpath($source);
        if (false === $realSource || !is_file($realSource)) {
            return [
                'result' => $this->result('missing', $id, null, $source),
                'entry' => null,
            ];
        }

        // Не переносим то, что уже лежит в карантине (защита от циклов).
        $realDir = realpath($this->dir);
        if (false !== $realDir && 0 === strpos($realSource, $realDir . '/')) {
            return [
                'result' => $this->result('missing', $id, null, $source),
                'entry' => null,
            ];
        }

        try {
            $this->ensureDir();

            $targetName = $this->uniqueTargetName($id, (string) ($book['file_name'] ?? ''), $source);
            $target = $this->dir . '/' . $targetName;

            $this->moveFile($realSource, $target);
            @chmod($target, 0644);

            $size = @filesize($target);
            $entry = [
                'entry_id' => self::generateEntryId(),
                'book_id' => $id,
                'title' => (string) ($book['title'] ?? ''),
                'author' => (string) ($book['author'] ?? ''),
                'file_name' => (string) ($book['file_name'] ?? basename($source)),
                'original_path' => $realSource,
                'orphaned_name' => $targetName,
                'file_size' => false === $size ? 0 : (int) $size,
                'file_hash' => (string) ($book['file_hash'] ?? ''),
                'file_type' => (string) ($book['file_type'] ?? ''),
                'archive_path' => '',
                'reason' => $reason,
                'quarantined_at' => date('c'),
                'expires_at' => date('c', time() + $this->retentionDays * 86400),
            ];

            return [
                'result' => $this->result('moved', $id, $entry['entry_id'], $targetName),
                'entry' => $entry,
            ];
        } catch (Throwable $e) {
            my_log('BookQuarantine: cannot quarantine book #' . $id . ': ' . $e->getMessage(), 'ERROR');

            return [
                'result' => $this->result('error', $id, null, null, $e->getMessage()),
                'entry' => null,
            ];
        }
    }

    private function moveFile(string $source, string $target): void
    {
        if (@rename($source, $target)) {
            return;
        }

        // Разные файловые системы — копируем и удаляем.
        if (!@copy($source, $target)) {
            throw new RuntimeException('copy failed: ' . $source . ' -> ' . $target);
        }
        if (!@unlink($source)) {
            @unlink($target);
            throw new RuntimeException('unlink source failed: ' . $source);
        }
    }

    private function uniqueTargetName(int $id, string $fileName, string $source): string
    {
        $base = '' !== $fileName ? $fileName : basename($source);
        $base = preg_replace('/[\/\\\\]+/', '_', $base);
        $base = preg_replace('/[^А-Яа-яЁё\w.\- ]+/u', '_', $base);
        $base = trim($base);
        if ('' === $base || '.' === $base) {
            $base = 'book';
        }
        $base = mb_substr($base, 0, 120, 'UTF-8');

        $prefix = $id > 0 ? $id . '_' : '';
        $candidate = $prefix . $base;
        if (false === strpos($candidate, '.')) {
            $candidate .= '.' . pathinfo($source, PATHINFO_EXTENSION);
        }

        $name = $candidate;
        $i = 1;
        while (file_exists($this->dir . '/' . $name)) {
            $name = $candidate . '.' . $i;
            ++$i;
        }

        return $name;
    }

    // ============================================================
    // ЧТЕНИЕ / СПИСОК
    // ============================================================

    /**
     * @return array<int,array> записи манифеста, дополненные exists/size
     */
    public function all(): array
    {
        $entries = $this->loadEntries();
        usort($entries, static fn ($a, $b) => strcmp((string) ($b['quarantined_at'] ?? ''), (string) ($a['quarantined_at'] ?? '')));

        foreach ($entries as &$entry) {
            $path = $this->dir . '/' . ($entry['orphaned_name'] ?? '');
            $entry['exists'] = is_file($path);
            $entry['size_fmt'] = self::formatBytes((int) ($entry['file_size'] ?? 0));
            $entry['is_expired'] = $this->isExpired($entry);
        }
        unset($entry);

        return $entries;
    }

    public function get(string $entryId): ?array
    {
        foreach ($this->loadEntries() as $entry) {
            if (($entry['entry_id'] ?? '') === $entryId) {
                return $entry;
            }
        }

        return null;
    }

    public function stats(): array
    {
        $entries = $this->all();
        $totalSize = 0;
        $expired = 0;
        $missing = 0;

        foreach ($entries as $entry) {
            if (!empty($entry['exists'])) {
                $totalSize += (int) ($entry['file_size'] ?? 0);
            } else {
                ++$missing;
            }
            if (!empty($entry['is_expired'])) {
                ++$expired;
            }
        }

        $count = count($entries);

        return [
            'count' => $count,
            'total_size' => $totalSize,
            'total_size_fmt' => self::formatBytes($totalSize),
            'expired' => $expired,
            'missing' => $missing,
            'retention_days' => $this->retentionDays,
            'dir' => $this->dir,
        ];
    }

    // ============================================================
    // ВОССТАНОВЛЕНИЕ / УДАЛЕНИЕ / ОЧИСТКА
    // ============================================================

    /**
     * Восстановить файл на исходный путь и убрать запись из манифеста.
     *
     * @return array{success:bool,message:string,path:?string}
     */
    public function restore(string $entryId): array
    {
        try {
            return $this->withLock(function () use ($entryId) {
                $entries = $this->loadEntriesUnlocked();
                $index = $this->indexOf($entries, $entryId);
                if (null === $index) {
                    return $this->opResult(false, null, 'orphaned_err_not_found');
                }

                $entry = $entries[$index];
                $source = $this->dir . '/' . ($entry['orphaned_name'] ?? '');

                if (!is_file($source)) {
                    // «Фантом»: файла нет — чистим запись, чтобы не залипала
                    array_splice($entries, $index, 1);
                    $this->writeEntries($entries);
                    return $this->opResult(false, null, 'orphaned_err_file_missing');
                }

                $dest = (string) ($entry['original_path'] ?? '');
                if ('' === $dest) {
                    return $this->opResult(false, null, 'orphaned_err_no_path');
                }

                $destDir = dirname($dest);
                if (!is_dir($destDir) && !@mkdir($destDir, 0755, true) && !is_dir($destDir)) {
                    return $this->opResult(false, null, 'orphaned_err_mkdir');
                }
                if (!is_writable($destDir)) {
                    return $this->opResult(false, null, 'orphaned_err_mkdir');
                }

                $dest = $this->uniqueRestorePath($dest);

                // -------- ШАГ 1: попытаться переместить --------
                $moved = false;
                $method = '';

                if (@rename($source, $dest)) {
                    $moved = true;
                    $method = 'rename';
                } else {
                    // rename упал (EXDEV или permission) — копируем
                    if (@copy($source, $dest)) {
                        // ВАЖНО: unlink должен сработать ДО того, как мы что-то спишем
                        if (@unlink($source)) {
                            $moved = true;
                            $method = 'copy+unlink';
                        } else {
                            // Копия есть, оригинал остался. Удаляем копию,
                            // чтобы не было двух файлов и не «оживлялась» БД сканером.
                            @unlink($dest);
                            self::log(
                                "BookQuarantine::restore: copy OK, but unlink($source) FAILED — rolled back copy",
                                'ERROR'
                            );
                            return $this->opResult(false, null, 'orphaned_err_move_back');
                        }
                    } else {
                        self::log(
                            "BookQuarantine::restore: rename + copy both FAILED. err=" . (error_get_last()['message'] ?? '?'),
                            'ERROR'
                        );
                        return $this->opResult(false, null, 'orphaned_err_move_back');
                    }
                }

                if (!$moved) {
                    return $this->opResult(false, null, 'orphaned_err_move_back');
                }

                // -------- ШАГ 2: файл на месте, обновляем манифест --------
                array_splice($entries, $index, 1);

                try {
                    $this->writeEntries($entries);
                } catch (Throwable $e) {
                    // Манифест не записался — откатываем файл обратно в карантин
                    self::log(
                        "BookQuarantine::restore: writeEntries failed ({$e->getMessage()}), rolling back file",
                        'ERROR'
                    );

                    $rolledBack = false;
                    if (@rename($dest, $source)) {
                        $rolledBack = true;
                    } elseif (@copy($dest, $source) && @unlink($dest)) {
                        $rolledBack = true;
                    }

                    if (!$rolledBack) {
                        self::log(
                            "BookQuarantine::restore: CRITICAL — file moved to $dest, manifest NOT updated, entry_id=$entryId",
                            'ERROR'
                        );
                    }

                    return $this->opResult(false, null, 'orphaned_err_generic');
                }

                self::log(
                    "BookQuarantine::restore: OK ($method) $source -> $dest",
                    'INFO'
                );

                return $this->opResult(true, $dest, 'orphaned_msg_restored');
            });
        } catch (Throwable $e) {
            self::log('BookQuarantine::restore error: ' . $e->getMessage(), 'ERROR');
            return $this->opResult(false, null, 'orphaned_err_generic');
        }
    }

    /**
     * Удалить файл из карантина безвозвратно.
     *
     * @return array{success:bool,message:string,path:?string}
     */
    public function deleteEntry(string $entryId): array
    {
        try {
            return $this->withLock(function () use ($entryId) {
                $entries = $this->loadEntriesUnlocked();
                $index = $this->indexOf($entries, $entryId);
                if (null === $index) {
                    return $this->opResult(false, null, 'orphaned_err_not_found');
                }

                $entry = $entries[$index];
                $path = $this->dir . '/' . ($entry['orphaned_name'] ?? '');
                if (is_file($path) && !@unlink($path)) {
                    return $this->opResult(false, null, 'orphaned_err_delete');
                }

                array_splice($entries, $index, 1);
                $this->writeEntries($entries);

                return $this->opResult(true, null, 'orphaned_msg_deleted');
            });
        } catch (Throwable $e) {
            my_log('BookQuarantine::deleteEntry error: ' . $e->getMessage(), 'ERROR');

            return $this->opResult(false, null, 'orphaned_err_generic');
        }
    }

    /**
     * Удалить записи, у которых истёк срок хранения.
     *
     * @return array{deleted:int,bytes:int}
     */
    public function purgeExpired(): array
    {
        try {
            return $this->withLock(function () {
                $entries = $this->loadEntriesUnlocked();
                $kept = [];
                $deleted = 0;
                $bytes = 0;

                foreach ($entries as $entry) {
                    if (!$this->isExpired($entry)) {
                        $kept[] = $entry;
                        continue;
                    }

                    $path = $this->dir . '/' . ($entry['orphaned_name'] ?? '');
                    if (is_file($path)) {
                        if (@unlink($path)) {
                            $bytes += (int) ($entry['file_size'] ?? 0);
                            ++$deleted;
                        } else {
                            $kept[] = $entry; // не смогли удалить — оставляем запись
                            continue;
                        }
                    } else {
                        ++$deleted; // файла уже нет — просто чистим запись
                    }
                }

                if ($deleted > 0) {
                    $this->writeEntries($kept);
                }

                return ['deleted' => $deleted, 'bytes' => $bytes];
            });
        } catch (Throwable $e) {
            my_log('BookQuarantine::purgeExpired error: ' . $e->getMessage(), 'ERROR');

            return ['deleted' => 0, 'bytes' => 0];
        }
    }

    private function isExpired(array $entry): bool
    {
        $expires = (string) ($entry['expires_at'] ?? '');
        if ('' !== $expires) {
            $ts = strtotime($expires);

            return false !== $ts && $ts <= time();
        }

        $at = strtotime((string) ($entry['quarantined_at'] ?? ''));

        return false !== $at && ($at + $this->retentionDays * 86400) <= time();
    }

    private function uniqueRestorePath(string $dest): string
    {
        if (!file_exists($dest)) {
            return $dest;
        }

        $info = pathinfo($dest);
        $dir = $info['dirname'] ?? '.';
        $name = $info['filename'] ?? 'book';
        $ext = isset($info['extension']) && '' !== $info['extension'] ? '.' . $info['extension'] : '';

        $i = 1;
        do {
            $candidate = $dir . '/' . $name . '_restored_' . $i . $ext;
            ++$i;
        } while (file_exists($candidate));

        return $candidate;
    }

    // ============================================================
    // МАНИФЕСТ
    // ============================================================

    private function appendEntries(array $newEntries): void
    {
        $this->withLock(function () use ($newEntries) {
            $entries = $this->loadEntriesUnlocked();
            foreach ($newEntries as $entry) {
                $entries[] = $entry;
            }
            $this->writeEntries($entries);

            return true;
        });
    }

    /** @return array<int,array> */
    private function loadEntries(): array
    {
        try {
            return $this->withLock(fn () => $this->loadEntriesUnlocked());
        } catch (Throwable $e) {
            my_log('BookQuarantine::loadEntries error: ' . $e->getMessage(), 'ERROR');

            return [];
        }
    }

    /** @return array<int,array> */
    private function loadEntriesUnlocked(): array
    {
        if (!is_file($this->manifestPath)) {
            return [];
        }

        $raw = @file_get_contents($this->manifestPath);
        if (false === $raw || '' === trim($raw)) {
            return [];
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            my_log('BookQuarantine: manifest is corrupted', 'ERROR');

            return [];
        }

        // Поддерживаем и {version, entries}, и «голый» список.
        if (isset($data['entries']) && is_array($data['entries'])) {
            return $data['entries'];
        }

        return array_values(array_filter($data, 'is_array'));
    }

    private function writeEntries(array $entries): void
    {
        $payload = json_encode(
            ['version' => self::MANIFEST_VERSION, 'entries' => array_values($entries)],
            JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT | JSON_INVALID_UTF8_SUBSTITUTE,
        );

        $tmp = $this->manifestPath . '.tmp';
        if (false === @file_put_contents($tmp, $payload)) {
            throw new RuntimeException('cannot write manifest temp file');
        }
        if (!@rename($tmp, $this->manifestPath)) {
            @unlink($tmp);
            throw new RuntimeException('cannot replace manifest');
        }
        @chmod($this->manifestPath, 0640);
    }

    private function indexOf(array $entries, string $entryId): ?int
    {
        foreach ($entries as $i => $entry) {
            if (($entry['entry_id'] ?? '') === $entryId) {
                return $i;
            }
        }

        return null;
    }

    // ============================================================
    // ИНФРАСТРУКТУРА
    // ============================================================

    public function ensureDir(): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0755, true) && !is_dir($this->dir)) {
            throw new RuntimeException('cannot create orphaned dir: ' . $this->dir);
        }

        $htaccess = $this->dir . '/.htaccess';
        if (!file_exists($htaccess)) {
            @file_put_contents(
                $htaccess,
                "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
                . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n"
            );
        }
    }

    private function withLock(callable $fn)
    {
        $this->ensureDir();

        $fp = @fopen($this->lockPath, 'c');
        if (false === $fp) {
            throw new RuntimeException('cannot open lock file: ' . $this->lockPath);
        }

        try {
            if (@flock($fp, LOCK_EX)) {
                try {
                    return $fn();
                } finally {
                    @flock($fp, LOCK_UN);
                }
            }

            // Без блокировки всё равно работаем, чтобы не терять функциональность.
            return $fn();
        } finally {
            @fclose($fp);
        }
    }

    /**
     * @return array{status:string,book_id:int,entry_id:?string,orphaned_path:?string,message:string}
     */
    private function result(string $status, int $bookId, ?string $entryId, ?string $orphanedPath, string $message = ''): array
    {
        return [
            'status' => $status,
            'book_id' => $bookId,
            'entry_id' => $entryId,
            'orphaned_path' => $orphanedPath,
            'message' => $message,
        ];
    }

    /**
     * @return array{success:bool,message:string,path:?string}
     */
    private function opResult(bool $success, ?string $path, string $messageKey): array
    {
        return [
            'success' => $success,
            'message' => $messageKey,
            'path' => $path,
        ];
    }

    private static function generateEntryId(): string
    {
        try {
            return bin2hex(random_bytes(8));
        } catch (Throwable $e) {
            return uniqid('q', true);
        }
    }

    public static function formatBytes(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = $bytes > 0 ? (int) floor(log($bytes) / log(1024)) : 0;
        $pow = min($pow, count($units) - 1);
        $value = $bytes / (1024 ** $pow);

        return round($value, 2) . ' ' . $units[$pow];
    }

    private static function log(string $message, string $level = 'INFO'): void
    {
        if (function_exists('my_log')) {
            my_log($message, $level);
        } else {
            error_log($message);
        }
    }
}
