<?php

// admin/OrphanedManager.php
// Операции админки над «осиротевшими» файлами (карантин) + аналитика по архивам.

require_once __DIR__ . '/../lib/BookQuarantine.php';

class OrphanedManager
{
    private BookQuarantine $quarantine;

    public function __construct(?BookQuarantine $quarantine = null)
    {
        $this->quarantine = $quarantine ?? new BookQuarantine();
    }

    public function getQuarantine(): BookQuarantine
    {
        return $this->quarantine;
    }

    public function list(): array
    {
        return $this->quarantine->all();
    }

    public function stats(): array
    {
        return $this->quarantine->stats();
    }

    public function restore(string $entryId): array
    {
        return $this->humanize($this->quarantine->restore($entryId));
    }

    public function delete(string $entryId): array
    {
        return $this->humanize($this->quarantine->deleteEntry($entryId));
    }

    public function purgeExpired(): array
    {
        $res = $this->quarantine->purgeExpired();

        return [
            'success' => true,
            'deleted' => $res['deleted'],
            'bytes' => $res['bytes'],
            'message' => sprintf(
                __('orphaned_msg_purged'),
                $res['deleted'],
                BookQuarantine::formatBytes($res['bytes']),
            ),
        ];
    }

    /**
     * Перевести ключ сообщения в текст.
     */
    private function humanize(array $res): array
    {
        $key = (string) ($res['message'] ?? '');
        if ('' !== $key && function_exists('__')) {
            $res['message'] = __($key);
        }

        return $res;
    }

    // ============================================================
    // АНАЛИТИКА ПО АРХИВАМ
    // ============================================================

    /**
     * Сопоставить число файлов в архиве (archives.file_count) и число
     * записей в БД (books.archive_path). Расхождение = файлы без записей
     * (например, после дедупликации архивных книг).
     *
     * @return array{rows:array,summary:array,total_archives:int,problem_archives:int}
     */
    public function archiveAnalytics(int $limit = 200): array
    {
        $pdo = Database::getInstance()->getConnection();

        $archives = [];
        try {
            $stmt = $pdo->query(
                "SELECT archive_path, file_count, total_size FROM archives "
                . "WHERE archive_path IS NOT NULL AND archive_path <> ''"
            );
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $archives[(string) $row['archive_path']] = [
                    'file_count' => (int) $row['file_count'],
                    'total_size' => (int) $row['total_size'],
                ];
            }
            $stmt->closeCursor();
        } catch (Throwable $e) {
            my_log('OrphanedManager: archives query failed: ' . $e->getMessage(), 'ERROR');

            return ['rows' => [], 'summary' => $this->emptySummary(), 'total_archives' => 0, 'problem_archives' => 0];
            $stmt->closeCursor();
        }

        $dbCounts = [];
        try {
            $stmt = $pdo->query(
                "SELECT archive_path, COUNT(*) AS c FROM books "
                . "WHERE archive_path IS NOT NULL AND archive_path <> '' "
                . 'GROUP BY archive_path'
            );
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $dbCounts[(string) $row['archive_path']] = (int) $row['c'];
            }
            $stmt->closeCursor();
        } catch (Throwable $e) {
            my_log('OrphanedManager: books count query failed: ' . $e->getMessage(), 'ERROR');
            $stmt->closeCursor();
        }

        $summary = $this->emptySummary();
        $rows = [];

        foreach ($archives as $path => $info) {
            $inArchive = $info['file_count'];
            $inDb = $dbCounts[$path] ?? 0;
            $diff = $inArchive - $inDb;

            $summary['in_archive'] += $inArchive;
            $summary['in_db'] += $inDb;
            $summary['diff'] += max(0, $diff);

            if (0 === $diff) {
                continue;
            }

            $rows[] = [
                'archive_path' => $path,
                'archive_name' => basename($path),
                'in_archive' => $inArchive,
                'in_db' => $inDb,
                'diff' => $diff,
                'total_size' => $info['total_size'],
            ];
        }

        usort($rows, static fn ($a, $b) => $b['diff'] <=> $a['diff']);

        return [
            'rows' => array_slice($rows, 0, $limit),
            'summary' => $summary,
            'total_archives' => count($archives),
            'problem_archives' => count($rows),
        ];
    }

    private function emptySummary(): array
    {
        return ['in_archive' => 0, 'in_db' => 0, 'diff' => 0];
    }
}
