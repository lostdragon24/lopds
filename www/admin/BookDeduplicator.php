<?php

/**
 * BookDeduplicator - поиск и удаление дубликатов книг.
 *
 * Особенности:
 * - Нормализация в PHP (SQLite не умеет LOWER() для кириллицы).
 * - Разделение на "точные" (title+author) и "похожие" (fuzzy) дубликаты.
 * - Защита от разных томов многотомников.
 * - Удаление только записей БД (файлы не трогаем).
 */
class BookDeduplicator
{
    private $db;
    private $config = [
        'similarity_threshold' => 0.85,
        'max_books_in_memory' => 600000, // защита от OOM
    ];

    public function __construct()
    {
        $this->db = Database::getInstance();
    }

    // ============================================
    // ПОИСК ТОЧНЫХ ДУБЛИКАТОВ
    // ============================================

    /**
     * Найти точные дубликаты по нормализованному title + author.
     * Регистр, ё/е, пунктуация, дефисы - игнорируются.
     *
     * @return array Массив групп вида:
     *               [
     *               'type' => 'exact',
     *               'count' => N,
     *               'books' => [ ... ],
     *               'suggested_keep' => id,   // какую оставить (по размеру)
     *               ]
     */
    public function findExactDuplicates(): array
    {
        //   $cacheKey = 'book_dedup_exact_v1';
        //   $cached = Cache::get($cacheKey, 'statistics');
        //   if (null !== $cached) {
        //       return $cached;
        //   }

        $books = $this->loadAllBooks();

        $groups = [];
        foreach ($books as $book) {
            $titleKey  = self::normalizeTitle($book['title'] ?? '');
            $authorKey = self::normalizeAuthor($book['author'] ?? '');

            if ('' === $titleKey) {
                continue;
            }

            $key = $titleKey . '|||' . $authorKey;
            $groups[$key][] = $book;
        }

        $result = [];
        foreach ($groups as $key => $group) {
            if (count($group) < 2) {
                continue;
            }

            $result[] = [
                'type'           => 'exact',
                'count'          => count($group),
                'books'          => $group,
                'suggested_keep' => $this->suggestKeep($group),
            ];
        }

        // Сортируем: сначала группы с наибольшим количеством дубликатов
        usort($result, fn ($a, $b) => $b['count'] <=> $a['count']);

        //  Cache::set($cacheKey, $result, 'statistics', 600);

        return $result;
    }

    // ============================================
    // ПОИСК ПОХОЖИХ (FUZZY)
    // ============================================

    /**
     * Найти похожие названия у одного автора.
     * Возвращает список пар-кандидатов (не группы), т.к. сравнение попарное.
     *
     * @param float|null $threshold Порог схожести 0..1
     *
     * @return array Массив пар:
     *               [
     *               'type' => 'similar',
     *               'similarity' => 0.92,
     *               'book_a' => [...],
     *               'book_b' => [...],
     *               ]
     */
    public function findSimilarDuplicates(?float $threshold = null): array
    {

        @set_time_limit(280); // Время выполнения
        ini_set('memory_limit', '1024M'); //Выделенная память, чем больше база, и чем больше указано (max_books_in_memory) для возможной проверки, тем больше требуется памяти
        $threshold = $threshold ?? $this->config['similarity_threshold'];
        $threshold = max(0.5, min(0.99, $threshold));

        // $cacheKey = 'book_dedup_similar_v1_' . md5((string) $threshold);
        // $cached = Cache::get($cacheKey, 'statistics');
        // if (null !== $cached) {
        //    return $cached;
        // }

        $books = $this->loadAllBooks();

        // Группируем по нормализованному автору - сравнение только внутри группы.
        // Это спасает от O(N^2) на всей базе.
        $byAuthor = [];
        foreach ($books as $book) {
            $authorKey = self::normalizeAuthor($book['author'] ?? '');
            if ('' === $authorKey) {
                continue;
            }
            $byAuthor[$authorKey][] = $book;
        }

        $result = [];

        foreach ($byAuthor as $authorKey => $authorBooks) {
            $count = count($authorBooks);
            if ($count < 2) {
                continue;
            }

            // Кэш нормализованных форм - чтобы не считать дважды в паре
            $normCache = [];
            foreach ($authorBooks as $idx => $book) {
                $normCache[$idx] = [
                    'stripped' => self::stripVolumeMarkers(
                        self::normalizeTitle($book['title'] ?? '')
                    ),
                    'volume' => self::extractVolumeNumber($book['title'] ?? ''),
                ];
            }

            for ($i = 0; $i < $count; ++$i) {
                for ($j = $i + 1; $j < $count; ++$j) {
                    $a = $authorBooks[$i];
                    $b = $authorBooks[$j];

                    $normA = $normCache[$i]['stripped'];
                    $normB = $normCache[$j]['stripped'];

                    if ('' === $normA || '' === $normB) {
                        continue;
                    }

                    // Защита: если у обоих есть номер тома и они разные - пропускаем
                    $volA = $normCache[$i]['volume'];
                    $volB = $normCache[$j]['volume'];
                    if (null !== $volA && null !== $volB && $volA !== $volB) {
                        continue;
                    }

                    // Совпадение нормализованных форм без номеров томов
                    // (например, "Война и мир" и "Война и мир. Том 1")
                    if ($normA === $normB) {
                        $similarity = 1.0;
                    } else {
                        $similarity = $this->calculateSimilarity($normA, $normB);
                    }

                    if ($similarity >= $threshold) {
                        $result[] = [
                            'type'       => 'similar',
                            'similarity' => round($similarity, 3),
                            'book_a'     => $a,
                            'book_b'     => $b,
                        ];
                    }
                }
            }
        }

        usort($result, fn ($a, $b) => $b['similarity'] <=> $a['similarity']);

        $totalFound = count($result);
        $limit = 500;
        if ($totalFound > $limit) {
            my_log('BookDeduplicator: found ' . $totalFound . " similar pairs, limiting to $limit");
            $result = array_slice($result, 0, $limit);
        }

        return [
            'pairs' => $result,
            'total_found' => $totalFound,
        ];
    }

    // ============================================
    // ЗАГРУЗКА КНИГ
    // ============================================

    private function loadAllBooks(): array
    {
        // Оставляем для fallback-методов findExactDuplicates/findSimilarDuplicates.
        // Для больших баз используем exactGroupsPage().
        $stmt = $this->db->getConnection()->query('
        SELECT id, title, author, series, series_number,
               genre, year, file_type, file_size, added_date,
               CASE WHEN archive_path IS NOT NULL AND archive_path != \'\' THEN 1 ELSE 0 END AS in_archive
        FROM books
        WHERE title IS NOT NULL AND title != \'\'
        ORDER BY id
        LIMIT ' . $this->config['max_books_in_memory'] . '
    ');

        $books = [];
        // Построчно, не fetchAll!
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $books[] = $row;
        }
        $stmt->closeCursor();

        return $books;
    }

    // ============================================
    // ВЫБОР "КАКУЮ ОСТАВИТЬ"
    // ============================================

    /**
     * Предложить книгу для сохранения:
     * 1. Самая большая по file_size (как в bash-скрипте).
     * 2. При равных размерах - самая ранняя по id.
     */
    private function suggestKeep(array $group): int
    {
        usort($group, function ($a, $b) {
            $sizeDiff = ((int) $b['file_size']) <=> ((int) $a['file_size']);
            if (0 !== $sizeDiff) {
                return $sizeDiff;
            }

            return ((int) $a['id']) <=> ((int) $b['id']);
        });

        return (int) $group[0]['id'];
    }

    // ============================================
    // УДАЛЕНИЕ
    // ============================================

    /**
     * Удалить книги по ID (только записи БД).
     *
     * @param int[] $bookIds
     * @param int   $keepId  ID книги, которую оставили (для лога)
     */
    public function deleteBooks(array $bookIds, int $keepId = 0): array
    {
        $bookIds = array_values(array_filter(array_map('intval', $bookIds), fn ($id) => $id > 0));

        if (empty($bookIds)) {
            return ['success' => false, 'message' => __('book_dedup_msg_no_books_delete')];

        }

        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        $quarantinedIds = [];

        try {
            $placeholders = implode(',', array_fill(0, count($bookIds), '?'));

            // Снимок удаляемых записей для лога
            $stmt = $pdo->prepare("
                SELECT id, title, author, file_type, file_size,
                       file_path, file_name, file_hash,
                       archive_path, archive_internal_path
                FROM books WHERE id IN ($placeholders)
            ");
            $stmt->execute($bookIds);
            $deleted = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            // В карантин — до удаления строк, с компенсацией при откате.
            $quarantinedIds = $this->quarantineBooks($deleted, 'dedup');

            // Удаляем связанные записи
            $pdo->prepare("DELETE FROM book_ratings WHERE book_id IN ($placeholders)")->execute($bookIds);
            $pdo->prepare("DELETE FROM book_favorites WHERE book_id IN ($placeholders)")->execute($bookIds);
            $pdo->prepare("DELETE FROM bookmarks WHERE book_id IN ($placeholders)")->execute($bookIds);

            // Удаляем книги
            $pdo->prepare("DELETE FROM books WHERE id IN ($placeholders)")->execute($bookIds);

            $pdo->commit();

            $this->logDeletion($deleted, $keepId);

            // Инвалидация кэша
            Cache::invalidateByType('statistics');
            Cache::invalidateByType('search_results');
            Cache::invalidateByType('book_data');
            Cache::invalidateByType('opds_feeds');

            return [
                'success'       => true,
                'deleted_count' => count($deleted),
                'message'       => sprintf(__('book_dedup_msg_del_books'), count($deleted)),
                'deleted'       => $deleted,
            ];


        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->unquarantineIds($quarantinedIds);
            my_log('BookDeduplicator::deleteBooks error: ' . $e->getMessage());

            return ['success' => false, 'message' => __('book_dedup_msg_deletion_error') . $e->getMessage()];
        }
    }

    /**
     * Поместить неархивные файлы в карантин. Возвращает список entry_id.
     *
     * @return string[]
     */
    private function quarantineBooks(array $books, string $reason): array
    {
        if (empty($books)) {
            return [];
        }

        require_once __DIR__ . '/../lib/BookQuarantine.php';

        try {
            $results = (new BookQuarantine())->quarantineMany($books, $reason);
        } catch (Throwable $e) {
            my_log('BookDeduplicator: quarantine failed: ' . $e->getMessage(), 'ERROR');

            return [];
        }

        $ids = [];
        foreach ($results as $r) {
            if ('moved' === ($r['status'] ?? '') && !empty($r['entry_id'])) {
                $ids[] = $r['entry_id'];
            }
        }

        return $ids;
    }

    /**
     * Вернуть файлы из карантина (компенсация при откате транзакции).
     */
    private function unquarantineIds(array $entryIds): void
    {
        if (empty($entryIds)) {
            return;
        }

        require_once __DIR__ . '/../lib/BookQuarantine.php';

        try {
            $q = new BookQuarantine();
            foreach ($entryIds as $id) {
                $q->restore((string) $id);
            }
        } catch (Throwable $e) {
            my_log('BookDeduplicator: unquarantine failed: ' . $e->getMessage(), 'ERROR');
        }
    }

    /**
     * Логировать удаление.
     *
     * @param int|array<int,int> $keepId  ID сохранённой книги либо карта [deleted_id => kept_id]
     */
    private function logDeletion(array $deleted, $keepId = 0): void
    {
        $logFile = Config::getCacheDir() . '/book_merge.log';
        $timestamp = date('Y-m-d H:i:s');
        $lines = [];

        foreach ($deleted as $book) {
            $kept = is_array($keepId)
                ? (int) ($keepId[(int) $book['id']] ?? 0)
                : (int) $keepId;

            $lines[] = sprintf(
                '[%s] DELETE book id=%d | title="%s" | author="%s" | type=%s | size=%d | kept_id=%d',
                $timestamp,
                $book['id'],
                str_replace('"', '\'', $book['title']),
                str_replace('"', '\'', $book['author']),
                $book['file_type'],
                (int) $book['file_size'],
                $kept
            );
        }

        if (!empty($lines)) {
            file_put_contents($logFile, implode("\n", $lines) . "\n", FILE_APPEND | LOCK_EX);
        }
    }

    /**
     * История удалений.
     */
    public function getDeletionHistory(int $limit = 50): array
    {
        $logFile = Config::getCacheDir() . '/book_merge.log';
        if (!file_exists($logFile)) {
            return [];
        }

        $lines = array_slice(
            file($logFile, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES),
            -$limit
        );

        $history = [];
        foreach ($lines as $line) {
            if (preg_match('/\[(.*?)\] DELETE book id=(\d+) \| title="(.*?)" \| author="(.*?)" \| type=(\w+) \| size=(\d+) \| kept_id=(\d+)/', $line, $m)) {
                $history[] = [
                    'date'      => $m[1],
                    'id'        => (int) $m[2],
                    'title'     => $m[3],
                    'author'    => $m[4],
                    'file_type' => $m[5],
                    'file_size' => (int) $m[6],
                    'kept_id'   => (int) $m[7],
                ];
            }
        }

        return array_reverse($history);
    }

    /**
     * Общая статистика.
     */
    public function getStats(): array
    {
        $pdo = $this->db->getConnection();

        $total = (int) $pdo->query('SELECT COUNT(*) FROM books')->fetchColumn();
        $authors = (int) $pdo->query("SELECT COUNT(DISTINCT author) FROM books WHERE author IS NOT NULL AND author != ''")->fetchColumn();
        $totalSize = (int) $pdo->query('SELECT COALESCE(SUM(file_size), 0) FROM books')->fetchColumn();

        return [
            'total_books'   => $total,
            'total_authors' => $authors,
            'total_size'    => $totalSize,
            'total_size_fmt' => $this->formatBytes($totalSize),
        ];

        $this->pdo->rollBack();
    }

    // ============================================
    // НОРМАЛИЗАЦИЯ
    // ============================================

    /**
     * Нормализовать название.
     */
    public static function normalizeTitle(string $title): string
    {
        $t = trim($title);
        if ('' === $t) {
            return '';
        }

        $t = mb_strtolower($t, 'UTF-8');
        $t = str_replace(['ё', 'Ё'], ['е', 'е'], $t);

        // Дефисы и подчёркивания (все варианты) - пробел
        $t = preg_replace('/[\-–—_]+/u', ' ', $t);

        // Всё, что не буква/цифра/пробел - пробел
        $t = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $t);

        // Множественные пробелы - один
        $t = preg_replace('/\s+/u', ' ', $t);

        return trim($t);
    }

    /**
     * Нормализовать имя автора.
     */
    public static function normalizeAuthor(string $author): string
    {
        $a = trim($author);
        if ('' === $a) {
            return '';
        }

        $a = mb_strtolower($a, 'UTF-8');
        $a = str_replace(['ё', 'Ё'], ['е', 'е'], $a);
        $a = preg_replace('/[^\p{L}\p{N}\s]+/u', ' ', $a);
        $a = preg_replace('/\s+/u', ' ', $a);

        return trim($a);
    }

    /**
     * Убрать маркеры томов из названия.
     * Применяется ТОЛЬКО для fuzzy-поиска.
     */
    public static function stripVolumeMarkers(string $title): string
    {
        $t = $title;

        $patterns = [
            '/\s+том\s*\d+\s*$/iu',
            '/\s+т\.?\s*\d+\s*$/iu',
            '/\s+часть\s*\d+\s*$/iu',
            '/\s+ч\.?\s*\d+\s*$/iu',
            '/\s+книга\s*\d+\s*$/iu',
            '/\s+кн\.?\s*\d+\s*$/iu',
            '/\s+выпуск\s*\d+\s*$/iu',
            '/\s+vol\.?\s*\d+\s*$/iu',
            '/\s+book\s*\d+\s*$/iu',
            '/\s+part\s*\d+\s*$/iu',
            '/\s+[#№]\s*\d+\s*$/iu',
            '/\s*\(\s*\d+\s*\)\s*$/u',
            '/\s*[-—–]\s*\d+\s*$/u',
        ];

        foreach ($patterns as $pattern) {
            $t = preg_replace($pattern, '', $t);
        }

        return trim($t);
    }

    /**
     * Извлечь номер тома.
     */
    public static function extractVolumeNumber(string $title): ?int
    {
        $t = mb_strtolower(trim($title), 'UTF-8');

        $patterns = [
            '/\bтом\s*(\d+)\b/u',
            '/\bт\.?\s*(\d+)\b/u',
            '/\bчасть\s*(\d+)\b/u',
            '/\bч\.?\s*(\d+)\b/u',
            '/\bкнига\s*(\d+)\b/u',
            '/\bкн\.?\s*(\d+)\b/u',
            '/\bвыпуск\s*(\d+)\b/u',
            '/\bvol\.?\s*(\d+)\b/u',
            '/\bbook\s*(\d+)\b/u',
            '/\bpart\s*(\d+)\b/u',
            '/[#№]\s*(\d+)\b/u',
            '/\(\s*(\d+)\s*\)\s*$/u',
            '/\s-\s*(\d+)\s*$/u',
        ];

        foreach ($patterns as $pattern) {
            if (preg_match($pattern, $t, $m)) {
                return (int) $m[1];
            }
        }

        return null;
    }

    // ============================================
    // МЕТРИКИ СХОЖЕСТИ
    // ============================================

    /**
     * Комбинированная оценка схожести (0..1).
     * 60% - нормализованный Левенштейн, 40% - Jaccard по словам.
     */
    private function calculateSimilarity(string $a, string $b): float
    {
        if ($a === $b) {
            return 1.0;
        }

        $wordsA = array_unique(preg_split('/\s+/u', $a));
        $wordsB = array_unique(preg_split('/\s+/u', $b));

        if (empty($wordsA) || empty($wordsB)) {
            return 0.0;
        }

        // Быстрый предварительный фильтр
        $common = array_intersect($wordsA, $wordsB);
        $union = array_unique(array_merge($wordsA, $wordsB));
        $jaccard = count($union) > 0 ? count($common) / count($union) : 0.0;

        // Если даже Jaccard ниже 0.3 - Левенштейн точно не даст >0.85
        // (потому что итоговая формула: 0.6*lev + 0.4*jaccard)
        // Даже при lev=1.0: 0.6 + 0.4*0.3 = 0.72 < 0.85
        if ($jaccard < 0.3) {
            return 0.6 + 0.4 * $jaccard; // верхняя граница, не тратим время на Левенштейн
        }

        // Полная оценка
        $lenA = mb_strlen($a, 'UTF-8');
        $lenB = mb_strlen($b, 'UTF-8');
        $maxLen = max($lenA, $lenB);

        if (abs($lenA - $lenB) > $maxLen * 0.5) {
            // Даже при большой схожести по словам, длины слишком разные
            return 0.4 * $jaccard;
        }

        $maxDistance = (int) ceil($maxLen * 0.5);
        $distance = $this->levenshteinUtf8($a, $b, $maxDistance);
        $levSimilarity = max(0.0, 1.0 - ($distance / $maxLen));

        return 0.6 * $levSimilarity + 0.4 * $jaccard;
    }

    /**
     * Расстояние Левенштейна с поддержкой UTF-8.
     */
    private function levenshteinUtf8(string $s1, string $s2, int $maxDistance = 0): int
    {
        $len1 = mb_strlen($s1, 'UTF-8');
        $len2 = mb_strlen($s2, 'UTF-8');

        if (0 === $maxDistance) {
            $maxDistance = max($len1, $len2);
        }

        if (abs($len1 - $len2) > $maxDistance) {
            return $maxDistance + 1; // нет смысла считать дальше
        }

        if ($s1 === $s2) {
            return 0;
        }
        if (0 === $len1) {
            return $len2;
        }
        if (0 === $len2) {
            return $len1;
        }

        $chars1 = preg_split('//u', $s1, -1, PREG_SPLIT_NO_EMPTY);
        $chars2 = preg_split('//u', $s2, -1, PREG_SPLIT_NO_EMPTY);

        $prev = range(0, $len2);
        $curr = array_fill(0, $len2 + 1, 0);
        $inf = $maxDistance + 1;

        for ($i = 1; $i <= $len1; ++$i) {
            $curr[0] = $i;
            $minInRow = $i;

            // Ограничиваем j окном вокруг i
            $jStart = max(1, $i - $maxDistance);
            $jEnd = min($len2, $i + $maxDistance);

            // Ячейки вне полосы — «бесконечность», чтобы не тянуть устаревшие
            // значения из предыдущих строк (banded Levenshtein).
            if ($jStart > 1) {
                $curr[$jStart - 1] = $inf;
            }
            if ($jEnd < $len2) {
                $curr[$jEnd + 1] = $inf;
            }

            for ($j = $jStart; $j <= $jEnd; ++$j) {
                $cost = ($chars1[$i - 1] === $chars2[$j - 1]) ? 0 : 1;
                $curr[$j] = min(
                    $prev[$j] + 1,
                    $curr[$j - 1] + 1,
                    $prev[$j - 1] + $cost
                );
                if ($curr[$j] < $minInRow) {
                    $minInRow = $curr[$j];
                }
            }

            // Если вся строка уже превысила лимит - выходим
            if ($minInRow > $maxDistance) {
                return $maxDistance + 1;
            }

            $tmp = $prev;
            $prev = $curr;
            $curr = $tmp;
        }

        return $prev[$len2];
    }

    private function formatBytes(int $bytes, int $precision = 2): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);
        $bytes /= pow(1024, $pow);

        return round($bytes, $precision) . ' ' . $units[$pow];
    }

    // ============================================
    // ПОСТРАНИЧНЫЙ ПОИСК (для больших баз)
    // ============================================

    /**
     * Страница групп точных дубликатов — с книгами внутри.
     * Возвращает ту же структуру, что и findExactDuplicates(), но порциями.
     *
     * @return array{groups:array, next_cursor:?string, has_more:bool, total_groups:int}
     */
    public function exactGroupsPage(?string $cursor, int $perPage = 50): array
    {
        $perPage = max(1, min(200, $perPage));

        // Группируем в PHP: LOWER() в SQLite для кириллицы не работает,
        // поэтому тянем id+title+author потоком и нормализуем в PHP.
        return $this->exactGroupsPageViaPhp($cursor, $perPage);
    }

    /**
     * Прагматичная версия: стримим книги из БД курсором, группируем в PHP,
     * но не держим весь массив — только счётчики групп и «первые» книги.
     *
     * Для 300k книг: память O(число_уникальных_групп) вместо O(всех_книг).
     * Ключ группы = нормализованные title+author (в PHP).
     */
    private function exactGroupsPageViaPhp(?string $cursor, int $perPage): array
    {
        $pdo = $this->db->getConnection();

        // ============================================================
        // ПРОХОД 1: группируем ключи, НЕ тянем полные книги
        // ============================================================
        // Память: ~40 байт на группу + 8 байт на id.
        // 300k книг - ~150k групп - ~15 MB. ОК.
        $groups = []; // key => ['count' => int, 'ids' => int[]]

        $stmt = $pdo->query("
        SELECT id, title, author
        FROM books
        WHERE title IS NOT NULL AND title <> ''
        ORDER BY id
    ");

        // Именно while + fetch — не fetchAll!
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $titleKey  = self::normalizeTitle($row['title'] ?? '');
            if ('' === $titleKey) {
                continue;
            }

            $authorKey = self::normalizeAuthor($row['author'] ?? '');
            $key = $titleKey . '|||' . $authorKey;

            if (!isset($groups[$key])) {
                $groups[$key] = ['count' => 0, 'ids' => []];
            }
            $groups[$key]['count']++;
            $groups[$key]['ids'][] = (int) $row['id'];
        }
        $stmt->closeCursor();

        // Фильтруем — только настоящие дубликаты
        $groups = array_filter($groups, fn ($g) => $g['count'] > 1);

        // Сортируем по ключу — стабильный порядок для keyset
        ksort($groups);

        // Keyset-пагинация
        $keys = array_keys($groups);
        $start = 0;
        if ($cursor !== null && $cursor !== '') {
            $lo = 0;
            $hi = count($keys);
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);
                if ($keys[$mid] <= $cursor) {
                    $lo = $mid + 1;
                } else {
                    $hi = $mid;
                }
            }
            $start = $lo;
        }

        $slice  = array_slice($keys, $start, $perPage, true);
        $hasMore = ($start + $perPage) < count($keys);
        $nextCursor = $hasMore ? end($slice) : null;
        $totalGroups = count($keys);

        // ============================================================
        // ПРОХОД 2: тянем полные книги ТОЛЬКО для страницы
        // ============================================================
        $result = [];
        foreach ($slice as $key) {
            $ids = $groups[$key]['ids'];

            // Все id одной группы — чанками (на случай, если группа большая)
            $books = [];
            foreach (array_chunk($ids, 400) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));
                $s = $pdo->prepare("
                SELECT id, title, author, file_size, file_type, series, series_number,
                       genre, year, added_date,
                       CASE WHEN archive_path IS NOT NULL AND archive_path <> '' THEN 1 ELSE 0 END AS in_archive
                FROM books WHERE id IN ($ph)
            ");
                $s->execute($chunk);
                while ($b = $s->fetch(PDO::FETCH_ASSOC)) {
                    $books[] = $b;
                }
            }

            $result[] = [
                'type'           => 'exact',
                'key'            => $key,
                'count'          => count($books),
                'books'          => $books,
                'suggested_keep' => $this->suggestKeep($books),
            ];
        }

        return [
            'groups'       => $result,
            'next_cursor'  => $nextCursor,
            'has_more'     => $hasMore,
            'total_groups' => $totalGroups,
        ];
    }

    /**
     * Пакетное удаление групп. Один запрос на всю пачку.
     * @param array<int,array{ids:int[],keepId:int}> $groups
     */
    public function deleteGroupsBatch(array $groups): array
    {
        // Собираем все id на удаление и все keepId в один запрос
        $toDelete = [];
        $keepById = [];

        foreach ($groups as $g) {
            $ids    = $g['ids']    ?? [];
            $keepId = (int) ($g['keepId'] ?? 0);
            foreach ($ids as $id) {
                $id = (int) $id;
                if ($id > 0 && $id !== $keepId) {
                    $toDelete[] = $id;
                    $keepById[$id] = $keepId;
                }
            }
        }
        $toDelete = array_values(array_unique($toDelete));

        if (empty($toDelete)) {
            return [
                'success'       => true,
                'deleted_count' => 0,
                'message'       => __('book_dedup_msg_nothing_to_delete'),
            ];
        }

        $pdo = $this->db->getConnection();
        $pdo->beginTransaction();
        $quarantinedIds = [];

        try {
            $deletedRows = [];

            foreach (array_chunk($toDelete, 400) as $chunk) {
                $ph = implode(',', array_fill(0, count($chunk), '?'));

                $stmt = $pdo->prepare("
                SELECT id, title, author, file_type, file_size,
                       file_path, file_name, file_hash,
                       archive_path, archive_internal_path
                FROM books WHERE id IN ($ph)
            ");
                $stmt->execute($chunk);
                $chunkRows = $stmt->fetchAll(PDO::FETCH_ASSOC);
                $stmt->closeCursor();
                $deletedRows = array_merge($deletedRows, $chunkRows);

                // В карантин — до удаления строк.
                $quarantinedIds = array_merge($quarantinedIds, $this->quarantineBooks($chunkRows, 'dedup_batch'));

                foreach (['book_ratings', 'book_favorites', 'bookmarks'] as $tbl) {
                    try {
                        $pdo->prepare("DELETE FROM {$tbl} WHERE book_id IN ($ph)")->execute($chunk);
                    } catch (Throwable $e) {
                        my_log("deleteGroupsBatch: skip {$tbl}: " . $e->getMessage());
                    }
                }

                $pdo->prepare("DELETE FROM books WHERE id IN ($ph)")->execute($chunk);
            }

            $pdo->commit();

            $this->logDeletion($deletedRows, $keepById); // per-book kept_id

            if (class_exists('Cache')) {
                Cache::invalidateByType('statistics');
                Cache::invalidateByType('search_results');
                Cache::invalidateByType('book_data');
                Cache::invalidateByType('opds_feeds');
            }

            return [
                'success'       => true,
                'deleted_count' => count($deletedRows),
                'message'       => sprintf(__('book_dedup_msg_del_books'), count($deletedRows)),
            ];
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $this->unquarantineIds($quarantinedIds);
            my_log('deleteGroupsBatch error: ' . $e->getMessage());
            return ['success' => false, 'message' => __('book_dedup_msg_deletion_error') . $e->getMessage()];
        }
    }

    // ============================================================
    // FUZZY: ПОСТРАНИЧНЫЙ ПОИСК ПО АВТОРАМ
    // ============================================================

    /**
     * Страница fuzzy-пар. Пагинация по нормализованному автору (keyset).
     *
     * @param string|null $cursor  Ключ последнего автора на прошлой странице
     * @param int         $perPage Сколько АВТОРОВ за страницу (не пар!)
     * @param float       $threshold Порог схожести 0..1
     * @return array{pairs:array, next_cursor:?string, has_more:bool, total_authors:int, scanned_authors:int}
     */
    public function similarPairsPage(?string $cursor, int $perPage, float $threshold = 0.85): array
    {
        $pdo = $this->db->getConnection();
        $perPage = max(1, min(100, $perPage));
        $threshold = max(0.5, min(0.99, $threshold));

        // ============================================================
        // ПРОХОД 1: получаем список авторов (только DISTINCT author)
        // ============================================================
        $rawAuthors = [];
        $stmt = $pdo->query("
        SELECT DISTINCT author
        FROM books
        WHERE author IS NOT NULL AND author <> ''
    ");
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $rawAuthors[] = (string) $row['author'];
        }
        $stmt->closeCursor();

        // Группируем сырые авторы по нормализованному ключу.
        // Разные «Иван Петров» и «Петров Иван» — разные ключи, но «ё» уже схлопнулось.
        $byNorm = [];
        foreach ($rawAuthors as $raw) {
            $norm = self::normalizeAuthor($raw);
            if ('' === $norm) {
                continue;
            }
            $byNorm[$norm][] = $raw;
        }

        // Сортируем по ключу — стабильная keyset-пагинация
        ksort($byNorm);

        $keys = array_keys($byNorm);
        $totalAuthors = count($keys);

        // Keyset: находим первую позицию > cursor
        $start = 0;
        if ($cursor !== null && $cursor !== '') {
            $lo = 0;
            $hi = count($keys);
            while ($lo < $hi) {
                $mid = intdiv($lo + $hi, 2);
                if ($keys[$mid] <= $cursor) {
                    $lo = $mid + 1;
                } else {
                    $hi = $mid;
                }
            }
            $start = $lo;
        }

        $slice = array_slice($keys, $start, $perPage, true);
        $hasMore = ($start + $perPage) < count($keys);
        $nextCursor = $hasMore ? end($slice) : null;

        // ============================================================
        // ПРОХОД 2: для каждого автора страницы тянем книги и сравниваем
        // ============================================================
        $pairs = [];
        $scanned = 0;

        foreach ($slice as $normKey) {
            $rawList = $byNorm[$normKey];
            $books = $this->loadBooksByRawAuthors($rawList);

            if (count($books) < 2) {
                $scanned++;
                continue;
            }

            // Нормализуем всех внутри группы + извлекаем том
            $normed = [];
            foreach ($books as $b) {
                $normed[] = [
                    'book'     => $b,
                    'stripped' => self::stripVolumeMarkers(
                        self::normalizeTitle($b['title'] ?? '')
                    ),
                    'volume'   => self::extractVolumeNumber($b['title'] ?? ''),
                ];
            }

            $count = count($normed);
            for ($i = 0; $i < $count; $i++) {
                for ($j = $i + 1; $j < $count; $j++) {
                    $a = $normed[$i];
                    $b = $normed[$j];

                    if ('' === $a['stripped'] || '' === $b['stripped']) {
                        continue;
                    }

                    // Защита от разных томов
                    if (null !== $a['volume'] && null !== $b['volume']
                        && $a['volume'] !== $b['volume']) {
                        continue;
                    }

                    $sim = ($a['stripped'] === $b['stripped'])
                        ? 1.0
                        : $this->calculateSimilarity($a['stripped'], $b['stripped']);

                    if ($sim < $threshold) {
                        continue;
                    }

                    // Готовим пару: обе книги + рекомендация
                    $bookA = $a['book'];
                    $bookB = $b['book'];

                    // Рекомендация: та, что больше по size; при равенстве — меньший id
                    $suggestedKeep = $this->suggestKeep([$bookA, $bookB]);

                    $pairs[] = [
                        'a_id'            => (int) $bookA['id'],
                        'b_id'            => (int) $bookB['id'],
                        'book_a'          => $bookA,
                        'book_b'          => $bookB,
                        'similarity'      => round($sim, 4),
                        'suggested_keep'  => $suggestedKeep,
                    ];
                }
            }
            $scanned++;
        }

        // Сортируем пары по убыванию схожести внутри страницы
        usort($pairs, fn ($x, $y) => $y['similarity'] <=> $x['similarity']);

        return [
            'pairs'         => $pairs,
            'next_cursor'   => $nextCursor,
            'has_more'      => $hasMore,
            'total_authors' => $totalAuthors,
            'scanned_authors' => $scanned,
        ];
    }

    /**
     * Тянет книги по списку «сырых» авторов (одного нормализованного ключа).
     * Ограничено — мы не хотим вытянуть 50k книг одного плодовитого автора.
     */
    private function loadBooksByRawAuthors(array $rawAuthors, int $limit = 5000): array
    {
        if (empty($rawAuthors)) {
            return [];
        }

        $pdo = $this->db->getConnection();
        $ph = implode(',', array_fill(0, count($rawAuthors), '?'));

        $stmt = $pdo->prepare("
        SELECT id, title, author, series, series_number,
               genre, year, file_type, file_size, added_date,
               CASE WHEN archive_path IS NOT NULL AND archive_path <> '' THEN 1 ELSE 0 END AS in_archive
        FROM books
        WHERE author IN ($ph)
        ORDER BY id
        LIMIT $limit
    ");
        $stmt->execute($rawAuthors);

        $books = [];
        while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $books[] = $row;
        }
        return $books;
    }

}
