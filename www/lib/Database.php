<?php

require_once __DIR__ . '/GenreManager.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Cache.php';
require_once __DIR__ . '/SecurityHelper.php';
require_once __DIR__ . '/DatabaseChecker.php';
require_once __DIR__ . '/../init.php';

class Database
{
    private $pdo;
    private static $instance;
    private $queryCount = 0;
    private $cacheHits = 0;
    private $cacheMisses = 0;
    private $security;
    private $isAvailable = true;
    private $lastError;

    private function __construct()
    {
        $this->security = SecurityHelper::getInstance();

        $checker = DatabaseChecker::getInstance();
        if (!$checker->checkDatabase()) {
            $this->isAvailable = false;
            $this->lastError = $checker->getErrorMessage();
            my_log('Database unavailable: ' . $this->lastError);

            return;
        }

        $dbConfig = Config::getDbConfig();

        try {
            switch ($dbConfig['type']) {
                case 'sqlite':
                    $dbDir = dirname($dbConfig['path']);
                    if (!file_exists($dbDir)) {
                        mkdir($dbDir, 0755, true);
                    }

                    $dsn = 'sqlite:' . $dbConfig['path'];
                    $this->pdo = new PDO($dsn);
                    $this->pdo->exec('PRAGMA journal_mode = WAL');
                    $this->pdo->exec('PRAGMA synchronous = NORMAL');
                    //$this->pdo->exec('PRAGMA cache = shared');
                    $this->pdo->exec('PRAGMA cache_size = -64000');
                    $this->pdo->exec('PRAGMA temp_store = memory');
                    // Memory-mapped I/O заметно ускоряет чтение больших БД (400k+ книг)
                    $this->pdo->exec('PRAGMA mmap_size = 268435456');
                    $this->pdo->exec('PRAGMA busy_timeout = 60000');
                    break;

                case 'mysql':
                    $dsn = 'mysql:host=' . $dbConfig['host']
                           . ';dbname=' . $dbConfig['name']
                           . ';charset=utf8mb4';
                    $this->pdo = new PDO($dsn, $dbConfig['user'], $dbConfig['pass'], [
                        PDO::ATTR_PERSISTENT => true, // Включаем persistent connection
                        PDO::ATTR_TIMEOUT => 30,
                        PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
                        PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false,
                    ]);

                    // Оптимизации MySQL
                    $this->pdo->exec("SET SESSION sql_mode = 'TRADITIONAL'");
                    $this->pdo->exec('SET SESSION optimizer_search_depth = 0');
                    break;

                default:
                    throw new Exception(__('error_unsupported_db_type'));
            }

            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
            $this->pdo->setAttribute(PDO::ATTR_EMULATE_PREPARES, false);

        } catch (PDOException $e) {
            $this->isAvailable = false;
            $this->lastError = __('error_db_connection') . ': ' . $e->getMessage();
            my_log($this->lastError);
        } catch (Exception $e) {
            $this->isAvailable = false;
            $this->lastError = $e->getMessage();
            my_log($this->lastError);
        }
    }

    public function disconnect(): void
    {
        if ($this->pdo instanceof PDO) {
            try {
                if ('sqlite' === Config::getDbType()) {
                    // PASSIVE: не ждёт EXCLUSIVE, не блокирует, не висит 60с
                    $this->pdo->exec('PRAGMA wal_checkpoint(PASSIVE)');
                }
            } catch (Throwable $e) {
                my_log('Database::disconnect wal_checkpoint: ' . $e->getMessage(), 'WARNING');
            }
        }

        // Уничтожаем PDO -> sqlite3_close -> flock снимается
        $this->pdo = null;
    }


    /**
     * Получить тип базы данных.
     */
    public function getDbType()
    {
        return Config::getDbType();
    }

    /**
     * Получить общее количество книг (с кэшированием).
     */
    public function getTotalBooksCount()
    {
        $cacheKey = 'total_books_count_v2';

        $cached = Cache::get($cacheKey, 'statistics');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        try {
            // Используем приблизительное значение для MySQL для скорости
            //    if (Config::isMysql() === 'mysql') {
            //            $stmt = $this->executeQuery("SELECT TABLE_ROWS FROM information_schema.TABLES
            //                                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'books'");
            //            $result = $stmt->fetch();
            //            $count = $result['TABLE_ROWS'] ?? 0;
            //        } else {
            $stmt = $this->executeQuery('SELECT COUNT(*) as count FROM books');
            $result = $stmt->fetch();
            $stmt->closeCursor();
            $count = $result['count'] ?? 0;
            //    }
        } catch (Exception $e) {
            my_log('Error getting total books count: ' . $e->getMessage());
            $count = 0;
        }

        Cache::set($cacheKey, $count, 'statistics', 3600); // Кэш на час

        return $count;
    }

    /**
     * Лёгкая статистика для сайдбара главной страницы.
     *
     * В отличие от getCollectionStats() не выполняет GROUP BY по file_type
     * (это самый дорогой запрос на больших БД) и не считает series,
     * которые в сайдбаре не отображаются.
     */
    public function getSidebarStats()
    {
        $cacheKey = 'sidebar_stats_v1';

        $cached = Cache::get($cacheKey, 'statistics');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        try {
            $stmt = $this->executeQuery("SELECT
                    (SELECT COUNT(*) FROM books) AS total_books,
                    (SELECT COUNT(DISTINCT author) FROM books WHERE author IS NOT NULL AND author != '') AS total_authors,
                    (SELECT COUNT(DISTINCT genre) FROM books WHERE genre IS NOT NULL AND genre != '') AS total_genres,
                    (SELECT MAX(added_date) FROM books) AS last_update");
            $row = $stmt ? $stmt->fetch() : [];
            if ($stmt) {
                $stmt->closeCursor();
            }

            // Рейтинги считаем отдельно, чтобы отсутствие таблицы не обнуляло
            // остальную статистику.
            try {
                $ratingStmt = $this->executeQuery('SELECT COUNT(*) AS total_ratings FROM book_ratings');
                $totalRatings = $ratingStmt ? (int) $ratingStmt->fetchColumn() : 0;
                if ($ratingStmt) {
                    $ratingStmt->closeCursor();
                }
            } catch (Exception $e) {
                $totalRatings = 0;
            }

            $stats = [
                'total_books'   => (int) ($row['total_books'] ?? 0),
                'total_authors' => (int) ($row['total_authors'] ?? 0),
                'total_genres'  => (int) ($row['total_genres'] ?? 0),
                'total_ratings' => $totalRatings,
                'last_update'   => $row['last_update'] ?? null,
            ];
        } catch (Exception $e) {
            my_log('Error getting sidebar stats: ' . $e->getMessage());
            $stats = [
                'total_books' => 0, 'total_authors' => 0,
                'total_genres' => 0, 'total_ratings' => 0, 'last_update' => null,
            ];
        }

        Cache::set($cacheKey, $stats, 'statistics', 3600);

        return $stats;
    }

    /**
     * Случайные книги для HERO-блока.
     *
     * Вместо ORDER BY RANDOM() (полный скан + сортировка 400k+ строк)
     * выбираем несколько случайных точек по первичному ключу.
     */
    public function getRandomBooks($limit = 6)
    {
        $limit = max(1, min((int) $limit, 50));

        if (!$this->isAvailable()) {
            return [];
        }

        $range = Cache::get('books_id_range_v1', 'statistics');
        if (!is_array($range) || !isset($range['max_id'])) {
            try {
                $stmt = $this->executeQuery('SELECT MIN(id) AS min_id, MAX(id) AS max_id FROM books');
                $range = $stmt ? $stmt->fetch() : [];
                if ($stmt) {
                    $stmt->closeCursor();
                }
                if (is_array($range) && isset($range['max_id'])) {
                    Cache::set('books_id_range_v1', $range, 'statistics', 86400);
                }
            } catch (Exception $e) {
                return [];
            }
        }

        $minId = (int) ($range['min_id'] ?? 0);
        $maxId = (int) ($range['max_id'] ?? 0);
        if ($maxId <= 0) {
            return [];
        }

        $books = [];
        $seen = [];

        // Несколько попыток на случай «дыр» в id и хвоста таблицы.
        for ($attempt = 0; $attempt < 4 && count($books) < $limit; ++$attempt) {
            try {
                $start = random_int($minId, $maxId);
                $stmt = $this->executeQuery(
                    'SELECT id, title, author, file_type
                     FROM books
                     WHERE id >= ?
                     ORDER BY id ASC
                     LIMIT ?',
                    [$start, $limit],
                );
                if (!$stmt) {
                    continue;
                }
                foreach ($stmt->fetchAll() as $row) {
                    if (!isset($seen[$row['id']])) {
                        $seen[$row['id']] = true;
                        $books[] = $row;
                    }
                }
                $stmt->closeCursor();
            } catch (Exception $e) {
                break;
            }
        }

        // Страховка: если случайные точки не дали результата — берём последние.
        if (empty($books)) {
            try {
                $stmt = $this->executeQuery(
                    'SELECT id, title, author, file_type
                     FROM books
                     ORDER BY id DESC
                     LIMIT ?',
                    [$limit],
                );
                if ($stmt) {
                    $books = $stmt->fetchAll();
                    $stmt->closeCursor();
                }
            } catch (Exception $e) {
                $books = [];
            }
        }

        return array_slice($books, 0, $limit);
    }

    public static function getInstance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Безопасное выполнение запроса с параметрами.
     */
    private function executeQuery($sql, $params = [])
    {
        if (!$this->isAvailable()) {
            my_log('Query skipped - database unavailable: ' . $sql);

            return false;
        }

        ++$this->queryCount;

        if (Config::isQuerylogging() && Config::isDevelopment()) {
            my_log('DB Query: ' . $sql);
            my_log('Params: ' . json_encode($params));
        }

        $startTime = microtime(true);

        try {
            $stmt = $this->pdo->prepare($sql);

            // ===== ВАЖНО: правильная передача параметров =====
            foreach ($params as $index => $value) {
                $paramType = PDO::PARAM_STR;
                if (is_int($value)) {
                    $paramType = PDO::PARAM_INT;
                } elseif (is_bool($value)) {
                    $paramType = PDO::PARAM_BOOL;
                } elseif (is_null($value)) {
                    $paramType = PDO::PARAM_NULL;
                }

                // PDO использует 1-индексацию для позиционных параметров
                $stmt->bindValue($index + 1, $value, $paramType);
            }

            $stmt->execute();

            $queryTime = microtime(true) - $startTime;
            if ($queryTime > 0.5 && Config::isQuerylogging()) {
                my_log('Slow query (' . round($queryTime, 3) . 's): ' . $sql);
            }

            return $stmt;

        } catch (PDOException $e) {
            my_log('Query failed: ' . $sql);
            my_log('Error: ' . $e->getMessage());
            throw new Exception(__('error_db_query') . ': ' . $e->getMessage());
        }
    }

    /**
     * Поиск книг с использованием FULLTEXT индекса.
     */
    public function searchBooks($query, $field = 'all', $page = 1, $perPage = null, $filters = [])
    {
        if (null === $perPage) {
            $perPage = Config::getItemsPerPage();
        }

        $query = $this->security->sanitizeSearchQuery($query);
        $field = $this->security->sanitizeSearchField($field);

        $cacheKey = $this->getCacheKey('search_books_v2', [
            'query' => $query,
            'field' => $field,
            'page' => $page,
            'perPage' => $perPage,
            'filters' => $filters,
        ]);

        $cached = Cache::get($cacheKey, 'search_results');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        $page = max(1, (int) $page);
        $perPage = max(1, min((int) $perPage, 100));
        $offset = ($page - 1) * $perPage;

        if (Config::isDevelopment()) {
            my_log(sprintf('searchBooks: query="%s", field=%s, filters=%s, branch=%s', $query, $field, json_encode($filters), Config::isSqlite() ? 'sqlite' : 'mysql'));
        }

        // MySQL FULLTEXT
        if (Config::isMysql() && strlen($query) >= 3 && Config::SEARCH_OPTIMIZATION['enable_fulltext']) {
            return $this->searchBooksFulltext($query, $field, $offset, $perPage, $filters);
        }

        // SQLite FTS — только если таблица реально существует

        if (Config::isSqlite()
            && strlen($query) >= 2
            && Config::isFulltextEnabled()
            && $this->isFtsAvailable()
        ) {
            try {
                if (Config::isDevelopment()) {
                    my_log('  - using FTS (sqlite)');
                }
                $result = $this->searchBooksSqliteFts($query, $field, $offset, $perPage, $filters);
                if ($cacheKey) {
                    Cache::set($cacheKey, $result, 'search_results');
                }

                return $result;
            } catch (Exception $e) {
                // падаем в LIKE ниже
            }
        }

        // Fallback на LIKE поиск
        if (Config::isDevelopment()) {
            my_log('  - using LIKE (fallback)');
        }

        return $this->searchBooksLike($query, $field, $offset, $perPage, $cacheKey, $filters);
    }

    private function searchBooksSqliteFts($query, $field, $offset, $perPage, $filters = [])
    {
        // 0. Убираем скобки если они есть в строке
        $query = str_replace(['(', ')'], '', $query);

        // 1. Очистка запроса
        $cleanQuery = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $query);
        $cleanQuery = trim(preg_replace('/\s+/', ' ', $cleanQuery));
        if ('' === $cleanQuery) {
            return [];
        }

        // 2. Префиксный поиск
        $words = explode(' ', $cleanQuery);
        $ftsQuery = implode(' ', array_map(fn ($w) => $w . '*', $words));

        // 3. MATCH-выражение
        $allowedFields = ['title', 'author', 'genre', 'series', 'publisher', 'description'];
        if ('all' !== $field && in_array($field, $allowedFields, true)) {
            $matchExpr = "{$field} : ({$ftsQuery})";
        } else {
            $matchExpr = $ftsQuery;
        }

        // 4. Условия WHERE
        $conditions = ['books_fts MATCH :search'];
        $params = ['search' => $matchExpr];

        // ============================================
        // ★★★ ЗДЕСЬ ГЛАВНОЕ: ФИЛЬТРЫ ПОЛЯ ★★★
        // ============================================
        if (!empty($filters['genre'])) {
            $conditions[] = 'b.genre = :genre';
            $params['genre'] = $filters['genre'];
        }
        if (!empty($filters['author'])) {
            $conditions[] = 'b.author = :author';
            $params['author'] = $filters['author'];
        }
        if (!empty($filters['series'])) {
            $conditions[] = 'b.series = :series';
            $params['series'] = $filters['series'];
        }
        if (!empty($filters['lang'])) {
            $conditions[] = 'b.language = :lang';
            $params['lang'] = $filters['lang'];
        }
        if (!empty($filters['format'])) {
            $conditions[] = 'b.file_type = :format';
            $params['format'] = $filters['format'];
        }
        if (!empty($filters['year'])) {
            $conditions[] = 'b.year = :year';
            $params['year'] = $filters['year'];
        }

        $whereClause = implode(' AND ', $conditions);

        // 5. Сортировка
        $orderBy = 'ORDER BY rank ASC';

        // 6. Запрос
        $sql = "
        SELECT b.*
        FROM books_fts
        JOIN books b ON b.id = books_fts.rowid
        WHERE {$whereClause}
        {$orderBy}
        LIMIT :limit OFFSET :offset
    ";

        $stmt = $this->pdo->prepare($sql);

        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue('limit', (int) $perPage, PDO::PARAM_INT);
        $stmt->bindValue('offset', (int) $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
    }

    /**
     * Найти коды жанров по читаемому названию.
     */
    private function findGenreCodesByName($name)
    {
        $codes = [];
        $name = mb_strtolower(trim($name), 'UTF-8');

        // Получаем все жанры
        $allGenres = GenreManager::getAllGenres();

        foreach ($allGenres as $code => $readable) {
            $readableLower = mb_strtolower($readable, 'UTF-8');
            $codeLower = mb_strtolower($code, 'UTF-8');

            // Точное совпадение по названию
            if ($readableLower === $name) {
                $codes[] = $code;
            }
            // Частичное совпадение по названию (если не нашли точное)
            elseif (empty($codes) && false !== strpos($readableLower, $name)) {
                $codes[] = $code;
            }
            // Совпадение по коду (если пользователь ввёл код)
            elseif ($codeLower === $name) {
                $codes[] = $code;
            }
        }

        return array_unique($codes);
    }

    /**
     * Получить количество результатов поиска.
     */
    public function getSearchCount($query, $field = 'all', $filters = [])
    {
        if (empty($query)) {
            return $this->getTotalBooksCount();
        }

        $cacheKey = $this->getCacheKey('search_count_v2', [
            'query' => $query,
            'field' => $field,
            'filters' => $filters,
        ]);

        $cached = Cache::get($cacheKey, 'statistics');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        $query = $this->security->sanitizeSearchQuery($query);
        $field = $this->security->sanitizeSearchField($field);

        if (Config::isSqlite()
    && Config::isFulltextEnabled()
    && $this->isFtsAvailable()
        ) {
            try {
                $count = $this->countBooksSqliteFts($query, $field, $filters);
                Cache::set($cacheKey, $count, 'statistics');

                return $count;
            } catch (Exception $e) {

                // падаем в LIKE-ветку ниже
            }
        }

        // Используем приблизительный подсчет для больших таблиц
        if (Config::isMysql() && $this->getTotalBooksCount() > 10000) {
            try {
                $searchTerms = $this->prepareFulltextTerms($query);
                $sql = 'SELECT COUNT(*) as count FROM books
                    WHERE MATCH(title, author, genre, series) AGAINST(? IN BOOLEAN MODE)';
                $params = [$searchTerms];

                // Фильтры
                if (!empty($filters['lang'])) {
                    $sql .= ' AND language = ?';
                    $params[] = $filters['lang'];
                }

                if (!empty($filters['format'])) {
                    $sql .= ' AND file_type = ?';
                    $params[] = $filters['format'];
                }

                if (!empty($filters['genre'])) {
                    $sql .= ' AND genre = ?';
                    $params[] = $filters['genre'];
                }
                if (!empty($filters['author'])) {
                    $sql .= ' AND author = ?';
                    $params[] = $filters['author'];
                }
                if (!empty($filters['series'])) {
                    $sql .= ' AND series = ?';
                    $params[] = $filters['series'];
                }

                $stmt = $this->executeQuery($sql, $params);
                $result = $stmt->fetch();
                $stmt->closeCursor();
                $count = $result['count'] ?? 0;

                Cache::set($cacheKey, $count, 'statistics');

                return $count;

            } catch (Exception $e) {
                // Fallback на LIKE
            }
        }

        // LIKE подсчет
        $sql = 'SELECT COUNT(*) as count FROM books WHERE 1=1';
        $params = [];

        if (!empty($query)) {
            $searchTerm = "%{$query}%";

            switch ($field) {
                case 'author':
                    $sql .= ' AND author LIKE ?';
                    $params[] = $searchTerm;
                    break;
                case 'title':
                    $sql .= ' AND title LIKE ?';
                    $params[] = $searchTerm;
                    break;
                case 'genre':
                    $sql .= ' AND genre LIKE ?';
                    $params[] = $searchTerm;
                    break;
                case 'series':
                    $sql .= ' AND series LIKE ?';
                    $params[] = $searchTerm;
                    break;
                default:
                    $sql .= ' AND (author LIKE ? OR title LIKE ? OR genre LIKE ? OR series LIKE ?)';
                    $params = array_fill(0, 4, $searchTerm);
                    break;
            }
        }

        // Фильтры
        if (!empty($filters['lang'])) {
            $sql .= ' AND language = ?';
            $params[] = $filters['lang'];
        }

        if (!empty($filters['format'])) {
            $sql .= ' AND file_type = ?';
            $params[] = $filters['format'];
        }

        if (!empty($filters['year'])) {
            $sql .= ' AND year = ?';
            $params[] = $filters['year'];
        }
        if (!empty($filters['genre'])) {
            $sql .= ' AND genre = ?';
            $params[] = $filters['genre'];
        }
        if (!empty($filters['author'])) {
            $sql .= ' AND author = ?';
            $params[] = $filters['author'];
        }
        if (!empty($filters['series'])) {
            $sql .= ' AND series = ?';
            $params[] = $filters['series'];
        }

        $stmt = $this->executeQuery($sql, $params);
        $result = $stmt->fetch();
        $stmt->closeCursor();
        $count = $result['count'] ?? 0;

        Cache::set($cacheKey, $count, 'statistics');

        return $count;
    }

    private function countBooksSqliteFts($query, $field, $filters = [])
    {
        $cleanQuery = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $query);
        $cleanQuery = trim(preg_replace('/\s+/', ' ', $cleanQuery));
        if ('' === $cleanQuery) {
            return 0;
        }

        $words = explode(' ', $cleanQuery);
        $ftsQuery = implode(' ', array_map(fn ($w) => $w . '*', $words));

        $allowedFields = ['title', 'author', 'genre', 'series', 'publisher', 'description'];
        if ('all' !== $field && in_array($field, $allowedFields, true)) {
            $matchExpr = "{$field} : ({$ftsQuery})";
        } else {
            $matchExpr = $ftsQuery;
        }

        $params = ['search' => $matchExpr];
        $conditions = ['books_fts MATCH :search'];

        // ============================================
        // ★★★ ФИЛЬТРЫ — КЛЮЧЕВОЙ МОМЕНТ ★★★
        // ============================================
        if (!empty($filters['genre'])) {
            $conditions[] = 'b.genre = :genre';
            $params['genre'] = $filters['genre'];
        }
        if (!empty($filters['author'])) {
            $conditions[] = 'b.author = :author';
            $params['author'] = $filters['author'];
        }
        if (!empty($filters['series'])) {
            $conditions[] = 'b.series = :series';
            $params['series'] = $filters['series'];
        }
        if (!empty($filters['lang'])) {
            $conditions[] = 'b.language = :lang';
            $params['lang'] = $filters['lang'];
        }
        if (!empty($filters['format'])) {
            $conditions[] = 'b.file_type = :format';
            $params['format'] = $filters['format'];
        }
        if (!empty($filters['year'])) {
            $conditions[] = 'b.year = :year';
            $params['year'] = $filters['year'];
        }

        $whereClause = implode(' AND ', $conditions);

        $sql = "
        SELECT COUNT(*)
        FROM books_fts
        JOIN books b ON b.id = books_fts.rowid
        WHERE {$whereClause}
    ";

        $stmt = $this->pdo->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
        $stmt->closeCursor();
    }

    private function isFtsAvailable(): bool
    {
        static $available = null;
        if (null !== $available) {
            return $available;
        }

        try {
            $stmt = $this->pdo->query(
                "SELECT 1 FROM sqlite_master WHERE type='table' AND name='books_fts' LIMIT 1",
            );
            $available = (bool) $stmt->fetchColumn();
        } catch (Exception $e) {
            $available = false;
        }

        return $available;
    }

    /**
     * FULLTEXT поиск (быстрый).
     */
    private function searchBooksFulltext($query, $field, $offset, $perPage, $filters = [])
    {
        try {
            $searchTerms = $this->prepareFulltextTerms($query);

            $sql = 'SELECT *, MATCH(title, author, genre, series) AGAINST(? IN BOOLEAN MODE) as relevance
                FROM books
                WHERE MATCH(title, author, genre, series) AGAINST(? IN BOOLEAN MODE)';

            $params = [$searchTerms, $searchTerms];

            // Фильтры
            if (!empty($filters['genre'])) {
                $sql .= ' AND genre = ?';
                $params[] = $filters['genre'];
            }
            if (!empty($filters['author'])) {
                $sql .= ' AND author = ?';
                $params[] = $filters['author'];
            }
            if (!empty($filters['series'])) {
                $sql .= ' AND series = ?';
                $params[] = $filters['series'];
            }
            if (!empty($filters['lang'])) {
                $sql .= ' AND language = ?';
                $params[] = $filters['lang'];
            }
            if (!empty($filters['format'])) {
                $sql .= ' AND file_type = ?';
                $params[] = $filters['format'];
            }

            if ('all' !== $field) {
                $sql .= " AND $field LIKE ?";
                $params[] = "%{$query}%";
            }

            $orderBy = $this->buildOrderBy($filters['sort'] ?? 'new');
            $sql .= " {$orderBy} LIMIT ? OFFSET ?";
            $params[] = $perPage;
            $params[] = $offset;

            $stmt = $this->executeQuery($sql, $params);

            return $stmt->fetchAll();
            $stmt->closeCursor();

        } catch (Exception $e) {

            return $this->searchBooksLike($query, $field, $offset, $perPage, null, $filters);
        }
    }

    /**
     * LIKE поиск (медленный, но надежный).
     */
    private function searchBooksLike($query, $field, $offset, $perPage, $cacheKey = null, $filters = [])
    {
        $sql = 'SELECT * FROM books WHERE 1=1';
        $params = [];

        if (!empty($query)) {
            $searchTerm = "%{$query}%";
            switch ($field) {
                case 'author':
                    $sql .= ' AND author LIKE ?';
                    $params[] = $searchTerm;
                    break;
                case 'title':
                    $sql .= ' AND title LIKE ?';
                    $params[] = $searchTerm;
                    break;
                case 'genre':
                    $sql .= ' AND genre LIKE ?';
                    $params[] = $searchTerm;
                    break;
                case 'series':
                    $sql .= ' AND series LIKE ?';
                    $params[] = $searchTerm;
                    break;
                default:
                    $sql .= ' AND (author LIKE ? OR title LIKE ? OR genre LIKE ? OR series LIKE ?)';
                    $params = array_fill(0, 4, $searchTerm);
                    break;
            }
        }

        // ===== фильтры =====
        if (!empty($filters['genre'])) {
            $sql .= ' AND genre = ?';
            $params[] = $filters['genre'];
        }
        if (!empty($filters['author'])) {
            $sql .= ' AND author = ?';
            $params[] = $filters['author'];
        }
        if (!empty($filters['series'])) {
            $sql .= ' AND series = ?';
            $params[] = $filters['series'];
        }
        if (!empty($filters['lang'])) {
            $sql .= ' AND language = ?';
            $params[] = $filters['lang'];
        }
        if (!empty($filters['format'])) {
            $sql .= ' AND file_type = ?';
            $params[] = $filters['format'];
        }

        if (!empty($filters['year'])) {
            $sql .= ' AND year = ?';
            $params[] = $filters['year'];
        }

        $orderBy = $this->buildOrderBy($filters['sort'] ?? 'new');
        $sql .= " {$orderBy} LIMIT ? OFFSET ?";
        $params[] = $perPage;
        $params[] = $offset;

        $stmt = $this->executeQuery($sql, $params);
        $result = $stmt->fetchAll();
        $stmt->closeCursor();

        if ($cacheKey) {
            Cache::set($cacheKey, $result, 'search_results');
        }

        return $result;
    }

    /**
     * Подготовка терминов для FULLTEXT поиска.
     */
    private function prepareFulltextTerms($query)
    {
        $words = preg_split('/\s+/', trim($query));
        $terms = [];

        foreach ($words as $word) {
            if (strlen($word) >= 3) {
                $terms[] = '+' . $word . '*';
            }
        }

        return implode(' ', $terms);
    }

    /**
     * Получить книгу по ID (с кэшированием).
     */
    public function getBook($id)
    {
        $id = (int) $id;

        $cacheKey = $this->getCacheKey('book_v2', ['id' => $id]);

        $cached = Cache::get($cacheKey, 'book_data');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        $stmt = $this->executeQuery('SELECT * FROM books WHERE id = ?', [$id]);
        $result = $stmt->fetch();
        $stmt->closeCursor();

        if ($result) {
            Cache::set($cacheKey, $result, 'book_data', 3600);
        }

        return $result;
    }

    /**
     * Получить последние добавленные книги (оптимизировано).
     */
    public function getRecentBooks($limit = 10, $offset = 0, $filters = [])
    {
        $limit = max(1, min((int) $limit, 100));
        $offset = max(0, (int) $offset);

        $cacheKey = $this->getCacheKey('recent_books_v2', [
            'limit' => $limit,
            'offset' => $offset,
            'filters' => $filters,
        ]);

        $cached = Cache::get($cacheKey, 'search_results');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        $sql = 'SELECT * FROM books WHERE 1=1';
        $params = [];

        // Фильтры
        if (!empty($filters['lang'])) {
            $sql .= ' AND language = ?';
            $params[] = $filters['lang'];
        }

        if (!empty($filters['format'])) {
            $sql .= ' AND file_type = ?';
            $params[] = $filters['format'];
        }

        if (!empty($filters['year'])) {
            $sql .= ' AND year = ?';
            $params[] = $filters['year'];
        }

        $orderBy = $this->buildOrderBy($filters['sort'] ?? 'new');
        $sql .= " {$orderBy} LIMIT ? OFFSET ?";
        $params[] = $limit;
        $params[] = $offset;

        $stmt = $this->executeQuery($sql, $params);
        $result = $stmt->fetchAll();
        $stmt->closeCursor();

        Cache::set($cacheKey, $result, 'search_results', 300);

        return $result;
    }

    /**
     * Получить рейтинги для нескольких книг одним запросом
     */
    public function getRatingsForBooks($bookIds)
    {
        if (empty($bookIds)) {
            return [];
        }

        // Сортируем ID для консистентности ключа
        sort($bookIds);
        $cacheKey = 'ratings_batch_' . md5(implode(',', $bookIds));

        // Тип 'ratings', а не 'statistics': иначе любая оценка вынуждена
        // сбрасывать весь дорогой кэш статистики (сайдбар, топы, stats.php).
        $cached = Cache::get($cacheKey, 'ratings');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        $placeholders = implode(',', array_fill(0, count($bookIds), '?'));

        $sql = "SELECT
                book_id,
                COUNT(*) as votes,
                AVG(rating) as average
            FROM book_ratings
            WHERE book_id IN ($placeholders)
            GROUP BY book_id";

        $stmt = $this->executeQuery($sql, $bookIds);
        $results = $stmt->fetchAll();
        $stmt->closeCursor();

        $ratings = [];
        foreach ($results as $row) {
            $ratings[$row['book_id']] = [
                'votes' => (int) $row['votes'],
                'average' => (float) $row['average'],
                'average_rounded' => round((float) $row['average'] * 2) / 2,
            ];
        }

        // Добавляем пустые рейтинги для книг без оценок
        foreach ($bookIds as $id) {
            if (!isset($ratings[$id])) {
                $ratings[$id] = [
                    'votes' => 0,
                    'average' => 0,
                    'average_rounded' => 0,
                ];
            }
        }

        Cache::set($cacheKey, $ratings, 'ratings', 300); // Кэш на 5 минут

        // Индексируем ключ для последующей инвалидации
        $this->indexRatingBatchKey($cacheKey);

        return $ratings;
    }

    /**
     * Получить статус избранного для нескольких книг одним запросом
     */
    public function getFavoritesForBooks($bookIds, $userIp)
    {
        if (empty($bookIds)) {
            return [];
        }

        $cacheKey = 'favorites_batch_' . md5(implode(',', $bookIds) . '_' . $userIp);

        // Тип 'favorites': его сбрасывает и toggleFavorite(), и
        // PageCache::invalidateUserPages(), поэтому избранное не «залипает».
        $cached = Cache::get($cacheKey, 'favorites');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        $placeholders = implode(',', array_fill(0, count($bookIds), '?'));
        $params = array_merge($bookIds, [$userIp]);

        $sql = "SELECT book_id 
                FROM book_favorites 
                WHERE book_id IN ($placeholders) AND user_ip = ?";

        $stmt = $this->executeQuery($sql, $params);
        $results = $stmt->fetchAll();
        $stmt->closeCursor();

        $favorites = [];
        foreach ($results as $row) {
            $favorites[$row['book_id']] = true;
        }

        Cache::set($cacheKey, $favorites, 'favorites', 300); // Кэш на 5 минут

        return $favorites;
    }

    /**
     * Получить статистику коллекции (оптимизированная версия).
     */
    public function getCollectionStats()
    {
        $cacheKey = 'collection_stats_v4'; // Обновляем версию

        $cached = Cache::get($cacheKey, 'statistics');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        $dbType = Config::getDbType();

        if ('mysql' === $dbType) {
            // Для MySQL используем более быстрые запросы
            $stats = $this->getMySQLStatsOptimized();
        } else {
            // Для SQLite
            $stats = $this->getSQLiteStats();
        }

        // Статистика по форматам (общая для обоих типов БД)
        $stmt = $this->executeQuery('
        SELECT file_type, COUNT(*) as count
        FROM books
        WHERE file_type IS NOT NULL
        GROUP BY file_type
        ORDER BY count DESC
    ');
        $stats['file_types'] = $stmt->fetchAll();
        $stmt->closeCursor();

        Cache::set($cacheKey, $stats, 'statistics', 7200); // Увеличиваем до 2 часов

        return $stats;
    }

    /**
     * Оптимизированная статистика для MySQL.
     */
    private function getMySQLStatsOptimized()
    {
        // Используем один запрос для всей статистики
        $sql = "SELECT
                (SELECT COUNT(*) FROM books) as total_books,
                (SELECT COUNT(DISTINCT author) FROM books WHERE author IS NOT NULL AND author != '') as total_authors,
                (SELECT COUNT(DISTINCT genre) FROM books WHERE genre IS NOT NULL AND genre != '') as total_genres,
                (SELECT COUNT(DISTINCT series) FROM books WHERE series IS NOT NULL AND series != '') as total_series,
                (SELECT MAX(added_date) FROM books) as last_update,
                (SELECT COUNT(*) FROM books WHERE archive_path IS NOT NULL) as books_in_archives,
                (SELECT COUNT(*) FROM book_ratings) as total_ratings,
                (SELECT COUNT(DISTINCT book_id) FROM book_ratings) as rated_books,
                (SELECT COUNT(DISTINCT user_ip) FROM book_ratings) as unique_voters,
                (SELECT COUNT(*) FROM book_favorites) as total_favorites,
                (SELECT COUNT(DISTINCT book_id) FROM book_favorites) as favorited_books,
                (SELECT COUNT(DISTINCT user_ip) FROM book_favorites) as users_with_favorites";

        $stmt = $this->executeQuery($sql);
        $stats = $stmt->fetch();
        $stmt->closeCursor();

        // Преобразуем в нужный формат
        return [
            'total_books' => (int) $stats['total_books'],
            'total_authors' => (int) $stats['total_authors'],
            'total_genres' => (int) $stats['total_genres'],
            'total_series' => (int) $stats['total_series'],
            'last_update' => $stats['last_update'],
            'books_in_archives' => (int) $stats['books_in_archives'],
            'total_ratings' => (int) $stats['total_ratings'],
            'rated_books' => (int) $stats['rated_books'],
            'unique_voters' => (int) $stats['unique_voters'],
            'total_favorites' => (int) $stats['total_favorites'],
            'favorited_books' => (int) $stats['favorited_books'],
            'users_with_favorites' => (int) $stats['users_with_favorites'],
        ];
    }

    /**
     * Статистика для SQLite.
     */
    private function getSQLiteStats()
    {
        $sql = "SELECT
                (SELECT COUNT(*) FROM books) as total_books,
                (SELECT COUNT(DISTINCT author) FROM books WHERE author IS NOT NULL AND author != '') as total_authors,
                (SELECT COUNT(DISTINCT genre) FROM books WHERE genre IS NOT NULL AND genre != '') as total_genres,
                (SELECT COUNT(DISTINCT series) FROM books WHERE series IS NOT NULL AND series != '') as total_series,
                (SELECT MAX(added_date) FROM books) as last_update,
                (SELECT COUNT(*) FROM books WHERE archive_path IS NOT NULL) as books_in_archives,
                (SELECT COUNT(*) FROM book_ratings) as total_ratings,
                (SELECT COUNT(DISTINCT book_id) FROM book_ratings) as rated_books,
                (SELECT COUNT(DISTINCT user_ip) FROM book_ratings) as unique_voters,
                (SELECT COUNT(*) FROM book_favorites) as total_favorites,
                (SELECT COUNT(DISTINCT book_id) FROM book_favorites) as favorited_books,
                (SELECT COUNT(DISTINCT user_ip) FROM book_favorites) as users_with_favorites";

        $stmt = $this->executeQuery($sql);
        $stats = $stmt->fetch();
        $stmt->closeCursor();

        return [
            'total_books' => (int) $stats['total_books'],
            'total_authors' => (int) $stats['total_authors'],
            'total_genres' => (int) $stats['total_genres'],
            'total_series' => (int) $stats['total_series'],
            'last_update' => $stats['last_update'],
            'books_in_archives' => (int) $stats['books_in_archives'],
            'total_ratings' => (int) $stats['total_ratings'],
            'rated_books' => (int) $stats['rated_books'],
            'unique_voters' => (int) $stats['unique_voters'],
            'total_favorites' => (int) $stats['total_favorites'],
            'favorited_books' => (int) $stats['favorited_books'],
            'users_with_favorites' => (int) $stats['users_with_favorites'],
        ];
    }

    /**
     * Принудительно обновить статистику (игнорируя кэш).
     */
    public function refreshCollectionStats()
    {
        $cacheKey = 'collection_stats_v4';
        Cache::delete($cacheKey, 'statistics');

        // Также удаляем связанные кэши
        Cache::delete('collection_stats_sidebar', 'statistics');
        Cache::delete('total_books_count_v2', 'statistics');

        return $this->getCollectionStats();
    }

    /**
     * Получить рейтинг книги.
     */
    public function getBookRating($bookId)
    {
        $cacheKey = 'book_rating_' . $bookId;

        $cached = Cache::get($cacheKey, 'ratings');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        try {
            $stmt = $this->executeQuery(
                'SELECT
                    COUNT(*) as votes,
                    AVG(rating) as average_rating
                 FROM book_ratings
                 WHERE book_id = ?',
                [$bookId],
            );

            $result = $stmt->fetch();
            $stmt->closeCursor();
            if (!$result || 0 == $result['votes']) {
                $rating = [
                    'votes' => 0,
                    'average' => 0,
                    'average_rounded' => 0,
                    'distribution' => [0, 0, 0, 0, 0],
                ];
            } else {
                $average = (float) $result['average_rating'];

                $rating = [
                    'votes' => (int) $result['votes'],
                    'average' => $average,
                    'average_rounded' => round($average * 2) / 2,
                    'distribution' => $this->getRatingDistribution($bookId),
                ];
            }

            Cache::set($cacheKey, $rating, 'ratings', 300); // Кэш на 5 минут

            return $rating;
        } catch (Exception $e) {
            my_log('Error getting book rating: ' . $e->getMessage());

            return ['votes' => 0, 'average' => 0, 'average_rounded' => 0, 'distribution' => [0, 0, 0, 0, 0]];
        }
    }

    /**
     * Получить распределение оценок.
     */
    private function getRatingDistribution($bookId)
    {
        try {
            $stmt = $this->executeQuery(
                'SELECT rating, COUNT(*) as count 
                 FROM book_ratings 
                 WHERE book_id = ? 
                 GROUP BY rating 
                 ORDER BY rating DESC',
                [$bookId],
            );

            $distribution = [0, 0, 0, 0, 0];
            $results = $stmt->fetchAll();
            $stmt->closeCursor();

            foreach ($results as $row) {
                $index = 5 - $row['rating'];
                $distribution[$index] = (int) $row['count'];
            }

            return $distribution;
        } catch (Exception $e) {
            return [0, 0, 0, 0, 0];
        }
    }

    /**
     * Получить рейтинг пользователя.
     */
    public function getUserRating($bookId, $userIp)
    {
        $cacheKey = 'user_rating_' . $bookId . '_' . md5($userIp);

        $cached = Cache::get($cacheKey, 'ratings');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        try {
            $stmt = $this->executeQuery(
                'SELECT rating FROM book_ratings WHERE book_id = ? AND user_ip = ?',
                [$bookId, $userIp],
            );
            $result = $stmt->fetch();
            $stmt->closeCursor();
            $rating = $result ? (int) $result['rating'] : 0;

            Cache::set($cacheKey, $rating, 'ratings', 300);

            return $rating;
        } catch (Exception $e) {
            return 0;
        }
    }

    /**
     * Проверить, в избранном ли книга.
     */
    public function isBookInFavorites($bookId, $userIp)
    {
        $cacheKey = 'fav_check_' . $bookId . '_' . md5($userIp);

        $cached = Cache::get($cacheKey, 'favorites');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        try {
            $stmt = $this->executeQuery(
                'SELECT id FROM book_favorites WHERE book_id = ? AND user_ip = ?',
                [$bookId, $userIp],
            );
            $result = false !== $stmt->fetch();
            $stmt->closeCursor();

            Cache::set($cacheKey, $result, 'favorites', 300);

            return $result;
        } catch (Exception $e) {
            return false;
        }
    }

    /**
     * Оценить книгу (с инвалидацией кэша).
     */
    public function rateBook($bookId, $rating, $userIp, $csrfToken = null)
    {
        if (!Config::validateCsrfToken($csrfToken)) {
            my_log('CSRF validation failed in rateBook. Token: ' . ($csrfToken ?? 'null'));
            throw new Exception('Invalid CSRF token');
        }

        $rating = max(1, min(5, (int) $rating));
        // $userIp = $this->sanitizeIp($userIp);
        $bookId = (int) $bookId;

        try {
            $stmt = $this->getConnection()->prepare(
                'SELECT id FROM book_ratings WHERE book_id = ? AND user_ip = ?',
            );
            $stmt->execute([$bookId, $userIp]);

            if ($stmt->fetch()) {
                $stmt = $this->getConnection()->prepare(
                    'UPDATE book_ratings SET rating = ?, created_at = CURRENT_TIMESTAMP
                 WHERE book_id = ? AND user_ip = ?',
                );
                $stmt->execute([$rating, $bookId, $userIp]);
                $result = 'updated';
            } else {
                $stmt = $this->getConnection()->prepare(
                    'INSERT INTO book_ratings (book_id, user_ip, rating) VALUES (?, ?, ?)',
                );
                $stmt->execute([$bookId, $userIp, $rating]);
                $result = 'added';
            }

            // ========== ТОЧЕЧНАЯ ИНВАЛИДАЦИЯ КЭША ==========
            // 1. Рейтинги книг и батч-кэши (book_rating_*, ratings_batch_*).
            Cache::invalidateByType('ratings');

            // 2. Только те глобальные кэши, где реально встречаются рейтинги.
            //    Полный invalidateByType('statistics') здесь был лишним: он
            //    сбрасывал сайдбар, топ авторов/жанров и случайные книги.
            Cache::delete('top_rated_data_v2', 'statistics');
            Cache::delete('top_rated_data_v3', 'statistics');
            Cache::delete('top_rated_all_v3', 'statistics');
            Cache::delete('stats_complete_data_v4', 'statistics');
            Cache::delete('rating_stats_global', 'statistics');
            Cache::delete('rating_stats_global_v2', 'statistics');

            // 3. Общее число оценок в сайдбаре меняется только при новой оценке.
            if ('added' === $result) {
                Cache::delete('sidebar_stats_v1', 'statistics');
                Cache::delete('collection_stats_sidebar', 'statistics');
            }

            // 4. Страницы, где отображается состояние пользователя.
            if (class_exists('PageCache')) {
                PageCache::invalidateUserPages($userIp);
            }

            if (Config::isDevelopment()) {
                my_log("Rating cache invalidated for book {$bookId}");
            }
            // =================================================

            return $result;
            $stmt->closeCursor();

        } catch (Exception $e) {
            my_log('Error in rateBook: ' . $e->getMessage());
            throw new Exception('Failed to rate book');
        }
    }

    /**
     * Добавить/удалить книгу в избранное (с инвалидацией кэша).
     */
    public function toggleFavorite($bookId, $userIp, $csrfToken = null)
    {
        if (!Config::validateCsrfToken($csrfToken)) {
            my_log('CSRF validation failed in toggleFavorite. Token: ' . ($csrfToken ?? 'null'));
            throw new Exception('Invalid CSRF token');
        }

        // $userIp = $this->sanitizeIp($userIp);
        $bookId = (int) $bookId;

        try {
            $stmt = $this->getConnection()->prepare(
                'SELECT id FROM book_favorites WHERE book_id = ? AND user_ip = ?',
            );
            $stmt->execute([$bookId, $userIp]);

            if ($stmt->fetch()) {
                $stmt = $this->getConnection()->prepare(
                    'DELETE FROM book_favorites WHERE book_id = ? AND user_ip = ?',
                );
                $stmt->execute([$bookId, $userIp]);
                $result = 'removed';
            } else {
                $stmt = $this->getConnection()->prepare(
                    'INSERT INTO book_favorites (book_id, user_ip) VALUES (?, ?)',
                );
                $stmt->execute([$bookId, $userIp]);
                $result = 'added';
            }

            // Инвалидация кэша
            Cache::invalidateByType('favorites');

            return $result;
            $stmt->closeCursor();
        } catch (Exception $e) {
            my_log('Error in toggleFavorite: ' . $e->getMessage());
            throw new Exception('Failed to toggle favorite');
        }
    }

    /**
     * Создать ключ кэша.
     */
    private function getCacheKey($prefix, $params)
    {
        return $prefix . '_' . md5(serialize($params));
    }

    /**
     * Санитизация IP адреса.
     */
    private function sanitizeIp($ip)
    {
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }

        return '0.0.0.0';
    }

    /**
     * Получить соединение.
     */
    public function getConnection()
    {
        if (!$this->isAvailable()) {
            throw new Exception(__('error_db_not_available') . ': ' . $this->lastError);
        }

        return $this->pdo;
    }

    /**
     * Проверить доступность.
     */
    public function isAvailable()
    {
        return $this->isAvailable && null !== $this->pdo;
    }

    /**
     * Получить количество запросов.
     */
    public function getQueryCount()
    {
        return $this->queryCount;
    }

    /**
     * Получить статистику кэша.
     */
    public function getCacheStats()
    {
        return [
            'hits' => $this->cacheHits,
            'misses' => $this->cacheMisses,
            'effectiveness' => ($this->cacheHits + $this->cacheMisses) > 0
                ? round($this->cacheHits / ($this->cacheHits + $this->cacheMisses) * 100, 1) : 0,
        ];
    }

    /**
     * Получить избранные книги пользователя с пагинацией.
     */
    public function getUserFavorites($userIp, $page = 1, $perPage = 20)
    {
        $offset = (int) (($page - 1) * $perPage);
        // $userIp = $this->sanitizeIp($userIp);

        $stmt = $this->executeQuery(
            'SELECT b.*, f.created_at as favorited_at
         FROM books b
         JOIN book_favorites f ON b.id = f.book_id
         WHERE f.user_ip = ?
         ORDER BY f.created_at DESC
         LIMIT ? OFFSET ?',
            [$userIp, $perPage, $offset],
        );

        return $stmt->fetchAll();
        $stmt->closeCursor();
    }

    /**
     * Получить количество избранных книг пользователя.
     */
    public function getUserFavoritesCount($userIp)
    {
        $stmt = $this->executeQuery(
            'SELECT COUNT(*) as count FROM book_favorites WHERE user_ip = ?',
            [$userIp],
        );
        $result = $stmt->fetch();
        $stmt->closeCursor();

        return $result ? (int) $result['count'] : 0;
    }

    /**
     * Получить книги по автору (для OPDS).
     */
    public function getBooksByAuthor($author, $page, $perPage, $filters = [])
    {
        [$where, $params] = $this->buildFiltersWhere($filters);
        $orderBy = $this->buildOrderBy($filters['sort'] ?? 'new');

        $sql = "SELECT * FROM books
            WHERE author = :author {$where}
            {$orderBy}
            LIMIT :limit OFFSET :offset";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':author', $author);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
    }

    /**
     * Получить количество книг по автору.
     */
    public function getBooksCountByAuthor($author, $filters = [])
    {
        [$where, $params] = $this->buildFiltersWhere($filters);

        $sql = "SELECT COUNT(*) FROM books WHERE author = :author {$where}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':author', $author);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
        $stmt->closeCursor();
    }

    /**
     * Получить книги по жанру.
     */
    public function getBooksByGenre($genre, $page, $perPage, $filters = [])
    {
        $offset = ($page - 1) * $perPage;
        [$where, $params] = $this->buildFiltersWhere($filters, 'b');
        $orderBy = $this->buildOrderBy($filters['sort'] ?? 'new');

        $sql = "SELECT b.* FROM books b
            WHERE b.genre = :genre {$where}
            {$orderBy}
            LIMIT :limit OFFSET :offset";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':genre', $genre);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
    }

    /**
     * Получить количество книг по жанру.
     */
    public function getBooksCountByGenre($genre, $filters = [])
    {
        [$where, $params] = $this->buildFiltersWhere($filters, 'b');

        $sql = "SELECT COUNT(*) FROM books b
            WHERE b.genre = :genre{$where}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':genre', $genre);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
        $stmt->closeCursor();
    }

    /**
     * Получить читаемое название жанра.
     */
    public function getReadableGenre($genre)
    {

        if (empty($genre)) {
            return null;
        }

        return GenreManager::getReadableName($genre);
    }

    /**
     * Очистить кэш.
     */
    public function clearCache()
    {
        Cache::clear();
        $this->cacheHits = 0;
        $this->cacheMisses = 0;

        return true;
    }

    /**
     * Получить книги по серии (для OPDS).
     */
    public function getBooksBySeries($series, $page, $perPage, $filters = [])
    {
        [$where, $params] = $this->buildFiltersWhere($filters);
        $orderBy = $this->buildOrderBy($filters['sort'] ?? 'new');

        $sql = "SELECT * FROM books
            WHERE series = :series {$where}
            {$orderBy}
            LIMIT :limit OFFSET :offset";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':series', $series);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
        $stmt->bindValue(':offset', ($page - 1) * $perPage, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
    }

    /**
     * Получить количество книг по серии.
     */
    public function getBooksCountBySeries($series, $filters = [])
    {
        [$where, $params] = $this->buildFiltersWhere($filters);

        $sql = "SELECT COUNT(*) FROM books WHERE series = :series {$where}";
        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(':series', $series);
        foreach ($params as $key => $val) {
            $stmt->bindValue($key, $val);
        }
        $stmt->execute();

        return (int) $stmt->fetchColumn();
        $stmt->closeCursor();
    }

    /**
     * Инвалидировать кэш рейтингов для конкретной книги
     * Удаляет все батч-ключи, которые могут содержать эту книгу.
     */
    private function invalidateRatingCache($bookId)
    {
        $bookId = (int) $bookId;

        // 1. Инвалидируем конкретный рейтинг книги
        Cache::delete('book_rating_' . $bookId, 'page_cache');
        Cache::invalidateByType('ratings');

        // 2. Удаляем все батч-ключи, которые могут содержать эту книгу
        //    Для APCu это можно сделать только перебором ключей
        if (function_exists('apcu_cache_info') && Config::isUseApcu()) {
            $this->invalidateRatingBatches($bookId);
        }

        // 3. Обновляем только кэши, где встречаются рейтинги.
        Cache::delete('stats_complete_data_v4', 'statistics');
        Cache::delete('top_rated_data_v3', 'statistics');
        Cache::delete('top_rated_all_v3', 'statistics');
    }

    /**
     * Удалить все батч-ключи рейтингов из APCu.
     */
    private function invalidateRatingBatches($bookId)
    {
        try {
            $info = apcu_cache_info(true);
            if (!isset($info['cache_list'])) {
                return;
            }

            $deletedCount = 0;
            foreach ($info['cache_list'] as $entry) {
                $key = $entry['key'];
                // Ищем ключи, начинающиеся с 'ratings_batch_'
                if (0 === strpos($key, 'ratings_batch_')) {
                    // Пробуем удалить ключ
                    if (apcu_delete($key)) {
                        ++$deletedCount;
                    }
                }
            }

            if ($deletedCount > 0 && Config::isDevelopment()) {
                my_log("Invalidated {$deletedCount} rating batch keys for book {$bookId}");
            }

        } catch (Exception $e) {
            my_log('Error invalidating rating batches: ' . $e->getMessage());
        }
    }

    /**
     * Альтернативный метод: хранить список батч-ключей и удалять их
     * Более эффективный, требует дополнительного хранения.
     */
    private function invalidateRatingBatchesByIndex($bookId)
    {
        // Сохраняем все созданные батч-ключи в специальный индекс
        $indexKey = 'ratings_batches_index';
        $batches = Cache::get($indexKey, 'ratings');

        if (is_array($batches) && !empty($batches)) {
            foreach ($batches as $batchKey) {
                Cache::delete($batchKey, 'ratings');
            }
            Cache::delete($indexKey, 'ratings');
            my_log('Invalidated all rating batches via index');
        }

        // Также инвалидируем по типу как fallback
        Cache::invalidateByType('statistics');
    }

    /**
     * Сохранить батч-ключ в индекс (вызывать при создании нового батча).
     */
    private function indexRatingBatchKey($batchKey)
    {
        if (!Config::isCacheEnabled()) {
            return;
        }

        $indexKey = 'ratings_batches_index';
        $batches = Cache::get($indexKey, 'ratings');

        if (!is_array($batches)) {
            $batches = [];
        }

        // Ограничиваем размер индекса (последние 1000 батчей)
        if (count($batches) > 1000) {
            $batches = array_slice($batches, -500);
        }

        if (!in_array($batchKey, $batches)) {
            $batches[] = $batchKey;
            Cache::set($indexKey, $batches, 'ratings', 86400); // Храним сутки
        }
    }

    /**
     * Получить топ авторов (оптимизировано с LIMIT).
     */
    public function getTopAuthors($limit = 20)
    {
        $cacheKey = 'top_authors_v3_' . $limit;

        $cached = Cache::get($cacheKey, 'statistics');
        if (null !== $cached) {
            return $cached;
        }

        // Универсальный SQL без USE INDEX (работает и в MySQL, и в SQLite)
        $sql = "SELECT author, COUNT(*) as count
            FROM books
            WHERE author IS NOT NULL AND author != ''
            GROUP BY author
            ORDER BY count DESC, author ASC
            LIMIT ?";

        $stmt = $this->executeQuery($sql, [$limit]);
        $result = $stmt->fetchAll();
        $stmt->closeCursor();

        Cache::set($cacheKey, $result, 'statistics', 3600);

        return $result;
    }

    /**
     * Получить список жанров с количеством книг (оптимизировано с LIMIT).
     */
    public function getGenresWithCount($limit = 50)
    {
        // null (или неположительный лимит) — вернуть ВСЕ жанры.
        // Важно: 0 нельзя трактовать как «без лимита» — LIMIT 0 в SQL
        // вернёт ноль строк, поэтому для полного списка передаём именно null.
        $unlimited = (null === $limit || $limit <= 0);
        $cacheKey = 'genres_with_count_v3_' . ($unlimited ? 'all' : (int) $limit);

        $cached = Cache::get($cacheKey, 'statistics');
        if (null !== $cached) {
            ++$this->cacheHits;

            return $cached;
        }
        ++$this->cacheMisses;

        try {
            // Универсальный SQL без USE INDEX
            $sql = "SELECT
                    genre,
                    COUNT(*) as count
                FROM books
                WHERE genre IS NOT NULL AND genre != ''
                GROUP BY genre
                ORDER BY count DESC, genre ASC";

            if ($unlimited) {
                $stmt = $this->executeQuery($sql);
            } else {
                $sql .= ' LIMIT ?';
                $stmt = $this->executeQuery($sql, [$limit]);
            }

            $results = $stmt->fetchAll();
            $stmt->closeCursor();

            // Добавляем читаемые названия жанров
            foreach ($results as &$genre) {
                $genre['readable_name'] = $this->getReadableGenre($genre['genre']);
            }

            Cache::set($cacheKey, $results, 'statistics', 3600);

            return $results;

        } catch (Exception $e) {
            my_log('Error getting genres with count: ' . $e->getMessage());

            return [];
        }
    }

    public function getDistinctLanguages()
    {
        $stmt = $this->pdo->query(
            "SELECT DISTINCT language
         FROM books
         WHERE language IS NOT NULL AND language != ''
         ORDER BY language",
        );

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt->closeCursor();
    }

    public function getDistinctFormats()
    {
        $stmt = $this->pdo->query(
            "SELECT DISTINCT file_type
         FROM books
         WHERE file_type IS NOT NULL AND file_type != ''
         ORDER BY file_type",
        );

        return $stmt->fetchAll(PDO::FETCH_COLUMN);
        $stmt->closeCursor();
    }

    /**
     * Построить WHERE-условия для фильтров.
     *
     * @param array  $filters
     * @param string $alias   Алиас таблицы (например 'b' для books)
     *
     * @return array [string $whereSql, array $params]
     */
    private function buildFiltersWhere($filters, $alias = '')
    {
        $prefix = $alias ? $alias . '.' : '';
        $conditions = [];
        $params = [];

        if (!empty($filters['lang'])) {
            $conditions[] = "{$prefix}language = :f_lang";
            $params[':f_lang'] = $filters['lang'];
        }

        if (!empty($filters['format'])) {
            $conditions[] = "{$prefix}file_type = :f_format";
            $params[':f_format'] = $filters['format'];
        }

        if (!empty($filters['year'])) {
            $conditions[] = "{$prefix}year = :f_year";
            $params[':f_year'] = $filters['year'];
        }

        if (empty($conditions)) {
            return ['', []];
        }

        // ВАЖНО: добавляем пробел перед AND, чтобы не было "ANDAND"
        $sql = ' AND ' . implode(' AND ', $conditions);

        return [$sql, $params];
    }

    /**
     * Построить ORDER BY с защитой от инъекций.
     */
    private function buildOrderBy($sort)
    {
        $allowed = [
            'new'    => 'added_date DESC, id DESC',
            'title'  => 'title ASC, added_date DESC',
            'author' => 'author ASC, title ASC',
        ];

        $clause = $allowed[$sort] ?? $allowed['new'];

        return 'ORDER BY ' . $clause;
    }

    /**
     * Получить последние книги для чтения пользователя.
     */
    public function getContinueReading($fingerprint, $limit = 10)
    {
        if (empty($fingerprint)) {
            return [];
        }

        try {
            // Уже дочитанные книги исключаем: они помечены «Прочитано» в
            // read_books. Фильтруем отображение, данные не трогаем — снятие
            // отметки «Прочитано» возвращает книгу в «Продолжить чтение».
            $sql = "SELECT 
                    b.*, 
                    bm.page_number, 
                    bm.percentage,
                    bm.last_read as last_read_at
                FROM bookmarks bm
                INNER JOIN books b ON bm.book_id = b.id
                WHERE bm.user_fingerprint = :fingerprint 
                  AND bm.note = 'Последнее прочитанное'
                  AND bm.is_deleted = 0
                  AND NOT EXISTS (
                      SELECT 1 FROM read_books rb
                      WHERE rb.user_fingerprint = bm.user_fingerprint
                        AND rb.book_id = bm.book_id
                  )
                ORDER BY bm.last_read DESC
                LIMIT :limit";

            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':fingerprint', $fingerprint, PDO::PARAM_STR);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        } catch (Exception $e) {
            my_log('Error getting continue reading: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Отметить книгу как прочитанную для пользователя.
     * Идемпотентно: повторный вызов не меняет дату завершения.
     */
    public function markBookRead($fingerprint, $bookId)
    {
        $bookId = (int) $bookId;
        if (empty($fingerprint) || $bookId <= 0) {
            return false;
        }

        try {
            $sql = Config::isSqlite()
                ? 'INSERT OR IGNORE INTO read_books (user_fingerprint, book_id, finished_at)
                   VALUES (?, ?, CURRENT_TIMESTAMP)'
                : 'INSERT IGNORE INTO read_books (user_fingerprint, book_id, finished_at)
                   VALUES (?, ?, CURRENT_TIMESTAMP)';

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$fingerprint, $bookId]);

            return true;
        } catch (Exception $e) {
            my_log('Error marking book as read: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Снять отметку «Прочитано».
     */
    public function unmarkBookRead($fingerprint, $bookId)
    {
        $bookId = (int) $bookId;
        if (empty($fingerprint) || $bookId <= 0) {
            return false;
        }

        try {
            $stmt = $this->pdo->prepare(
                'DELETE FROM read_books WHERE user_fingerprint = ? AND book_id = ?'
            );
            $stmt->execute([$fingerprint, $bookId]);

            return $stmt->rowCount() > 0;
        } catch (Exception $e) {
            my_log('Error unmarking book as read: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Прочитана ли книга данным пользователем.
     */
    public function isBookRead($fingerprint, $bookId)
    {
        $bookId = (int) $bookId;
        if (empty($fingerprint) || $bookId <= 0) {
            return false;
        }

        try {
            $stmt = $this->pdo->prepare(
                'SELECT 1 FROM read_books WHERE user_fingerprint = ? AND book_id = ? LIMIT 1'
            );
            $stmt->execute([$fingerprint, $bookId]);

            return false !== $stmt->fetchColumn();
        } catch (Exception $e) {
            my_log('Error checking read status: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Карта «book_id => finished_at» для набора книг (для бейджей в каталоге).
     *
     * @return array<int,string>
     */
    public function getReadBooksForBooks($bookIds, $fingerprint)
    {
        if (empty($fingerprint) || empty($bookIds)) {
            return [];
        }

        $bookIds = array_values(array_unique(array_map('intval', (array) $bookIds)));
        if (empty($bookIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($bookIds), '?'));

        try {
            $sql = "SELECT book_id, finished_at FROM read_books
                    WHERE user_fingerprint = ? AND book_id IN ({$placeholders})";
            $params = array_merge([$fingerprint], $bookIds);

            $stmt = $this->pdo->prepare($sql);
            $stmt->execute($params);

            $result = [];
            while ($row = $stmt->fetch(PDO::FETCH_ASSOC)) {
                $result[(int) $row['book_id']] = $row['finished_at'];
            }
            $stmt->closeCursor();

            return $result;
        } catch (Exception $e) {
            my_log('Error getting read books: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Список прочитанных книг пользователя (для дальнейшего развития).
     */
    public function getReadBooks($fingerprint, $limit = 50, $offset = 0)
    {
        if (empty($fingerprint)) {
            return [];
        }

        $limit = max(1, min((int) $limit, 200));
        $offset = max(0, (int) $offset);

        try {
            $sql = 'SELECT b.*, rb.finished_at
                    FROM read_books rb
                    INNER JOIN books b ON rb.book_id = b.id
                    WHERE rb.user_fingerprint = :fingerprint
                    ORDER BY rb.finished_at DESC
                    LIMIT :limit OFFSET :offset';

            $stmt = $this->pdo->prepare($sql);
            $stmt->bindValue(':fingerprint', $fingerprint, PDO::PARAM_STR);
            $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();

            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
            $stmt->closeCursor();

            return $rows;
        } catch (Exception $e) {
            my_log('Error getting read books list: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Получить книги с фильтрацией по жанру И автору одновременно.
     */
    public function getFilteredBooks($filters = [], $page = 1, $perPage = null)
    {
        if (null === $perPage) {
            $perPage = Config::getItemsPerPage();
        }

        $page = max(1, (int) $page);
        $perPage = max(1, min((int) $perPage, 100));
        $offset = ($page - 1) * $perPage;

        $sql = 'SELECT * FROM books WHERE 1=1';
        $params = [];

        $allowedFilters = [
            'genre'  => 'genre = ?',
            'author' => 'author = ?',
            'series' => 'series = ?',
            'lang'   => 'language = ?',
            'format' => 'file_type = ?',
            'year'   => 'year = ?',
        ];

        foreach ($allowedFilters as $key => $condition) {
            if (!empty($filters[$key])) {
                $sql .= " AND {$condition}";
                $params[] = $filters[$key];
            }
        }

        $orderBy = $this->buildOrderBy($filters['sort'] ?? 'new');
        $sql .= " {$orderBy} LIMIT ? OFFSET ?";
        $params[] = $perPage;
        $params[] = $offset;

        $stmt = $this->executeQuery($sql, $params);

        return $stmt->fetchAll();
        $stmt->closeCursor();
    }

    public function getFilteredBooksCount($filters = [])
    {
        $sql = 'SELECT COUNT(*) as count FROM books WHERE 1=1';
        $params = [];

        $allowedFilters = [
            'genre'  => 'genre = ?',
            'author' => 'author = ?',
            'series' => 'series = ?',
            'lang'   => 'language = ?',
            'format' => 'file_type = ?',
            'year'   => 'year = ?',
        ];

        foreach ($allowedFilters as $key => $condition) {
            if (!empty($filters[$key])) {
                $sql .= " AND {$condition}";
                $params[] = $filters[$key];
            }
        }

        $stmt = $this->executeQuery($sql, $params);
        $result = $stmt->fetch();
        $stmt->closeCursor();

        return (int) ($result['count'] ?? 0);
    }

    public function suggestAuthors($query, $limit = 10)
    {
        $cacheKey = 'suggest_authors_' . md5($query . '_' . $limit);
        $cached = Cache::get($cacheKey, 'search_results');
        if (null !== $cached) {
            return $cached;
        }

        $result = [];

        // FTS для SQLite
        if (Config::isSqlite() && Config::isFulltextEnabled() && $this->isFtsAvailable()) {
            try {
                $result = $this->suggestAuthorsFtsSqlite($query, $limit);
            } catch (Exception $e) {
                // fallback
            }
        }
        // FULLTEXT для MySQL
        elseif (Config::isMysql() && strlen($query) >= 3) {
            try {
                $result = $this->suggestAuthorsFulltextMysql($query, $limit);
            } catch (Exception $e) {
                // fallback
            }
        }

        // Fallback на LIKE с GROUP BY (для авторов/серий это критично — нужны уникальные значения)
        if (empty($result)) {
            $searchTerm = '%' . $query . '%';
            $sql = "SELECT author as value, author as label, COUNT(*) as count
                FROM books
                WHERE author IS NOT NULL AND author != '' AND author LIKE ?
                GROUP BY author
                ORDER BY count DESC, author ASC
                LIMIT ?";
            $stmt = $this->executeQuery($sql, [$searchTerm, $limit]);
            $result = $stmt->fetchAll();
            $stmt->closeCursor();
        }

        foreach ($result as &$row) {
            $row['type'] = 'author';
        }

        Cache::set($cacheKey, $result, 'search_results', 300);

        return $result;
    }

    private function suggestAuthorsFtsSqlite($query, $limit)
    {
        $cleanQuery = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $query);
        $cleanQuery = trim(preg_replace('/\s+/', ' ', $cleanQuery));
        if ('' === $cleanQuery) {
            return [];
        }

        $words = explode(' ', $cleanQuery);
        $ftsQuery = implode(' ', array_map(fn ($w) => $w . '*', $words));
        $matchExpr = "author : ({$ftsQuery})";

        // ВАЖНО: FTS не умеет GROUP BY. Используем подзапрос + GROUP BY снаружи.
        $sql = '
        SELECT author as value, author as label, COUNT(*) as count
        FROM books
        WHERE id IN (
            SELECT rowid FROM books_fts WHERE books_fts MATCH :search
        )
        GROUP BY author
        ORDER BY count DESC, author ASC
        LIMIT :limit
    ';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue('search', $matchExpr);
        $stmt->bindValue('limit', (int) $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
    }

    private function suggestAuthorsFulltextMysql($query, $limit)
    {
        $words = preg_split('/\s+/', trim($query));
        $terms = [];
        foreach ($words as $word) {
            if (strlen($word) >= 3) {
                $terms[] = '+' . $word . '*';
            }
        }
        if (empty($terms)) {
            return [];
        }
        $searchTerms = implode(' ', $terms);

        $sql = "
        SELECT author as value, author as label, COUNT(*) as count
        FROM books
        WHERE MATCH(author) AGAINST(? IN BOOLEAN MODE)
          AND author IS NOT NULL AND author != ''
        GROUP BY author
        ORDER BY count DESC, author ASC
        LIMIT ?
    ";

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(1, $searchTerms);
        $stmt->bindValue(2, (int) $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
    }

    /**
     * Подсказки по сериям
     */
    public function suggestSeries($query, $limit = 10)
    {
        $cacheKey = 'suggest_series_' . md5($query . '_' . $limit);
        $cached = Cache::get($cacheKey, 'search_results');
        if (null !== $cached) {
            return $cached;
        }

        $searchTerm = '%' . $query . '%';
        $sql = "SELECT series as value, series as label, COUNT(*) as count
            FROM books
            WHERE series IS NOT NULL
              AND series != ''
              AND series LIKE ?
            GROUP BY series
            ORDER BY count DESC, series ASC
            LIMIT ?";

        $stmt = $this->executeQuery($sql, [$searchTerm, $limit]);
        $result = $stmt->fetchAll();
        $stmt->closeCursor();

        foreach ($result as &$row) {
            $row['type'] = 'series';
        }

        Cache::set($cacheKey, $result, 'search_results', 300);

        return $result;
    }

    /**
     * Подсказки по названиям — с FTS если доступен.
     */
    public function suggestTitles($query, $limit = 10)
    {
        $cacheKey = 'suggest_titles_' . md5($query . '_' . $limit);
        $cached = Cache::get($cacheKey, 'search_results');
        if (null !== $cached) {
            return $cached;
        }

        $result = [];

        // ===== FTS для SQLite =====
        if (Config::isSqlite()
            && Config::isFulltextEnabled()
            && $this->isFtsAvailable()
            && mb_strlen($query, 'UTF-8') >= 2) {

            try {
                $result = $this->suggestTitlesFtsSqlite($query, $limit);
            } catch (Exception $e) {
                my_log('FTS suggest failed, falling back to LIKE: ' . $e->getMessage());
                $result = [];
            }
        }
        // ===== FULLTEXT для MySQL =====
        elseif (Config::isMysql()
                && strlen($query) >= 3
                && Config::SEARCH_OPTIMIZATION['enable_fulltext']) {

            try {
                $result = $this->suggestTitlesFulltextMysql($query, $limit);
            } catch (Exception $e) {
                my_log('FULLTEXT suggest failed, falling back to LIKE: ' . $e->getMessage());
                $result = [];
            }
        }

        // ===== Fallback: LIKE =====
        if (empty($result)) {
            $searchTerm = '%' . $query . '%';
            $sql = 'SELECT id, title as value, title as label, author
                FROM books
                WHERE title LIKE ?
                ORDER BY title ASC
                LIMIT ?';
            $stmt = $this->executeQuery($sql, [$searchTerm, $limit]);
            $result = $stmt->fetchAll();
            $stmt->closeCursor();
        }

        foreach ($result as &$row) {
            $row['type'] = 'title';
            if (!isset($row['book_id'])) {
                $row['book_id'] = $row['id'];
            }
        }

        Cache::set($cacheKey, $result, 'search_results', 300);

        return $result;
    }

    /**
     * FTS-подсказки для SQLite.
     */
    private function suggestTitlesFtsSqlite($query, $limit)
    {
        // Очистка от спецсимволов, как в основном поиске
        $cleanQuery = preg_replace('/[^\p{L}\p{N}\s]/u', ' ', $query);
        $cleanQuery = trim(preg_replace('/\s+/', ' ', $cleanQuery));

        if ('' === $cleanQuery) {
            return [];
        }

        // Префиксный поиск
        $words = explode(' ', $cleanQuery);
        $ftsQuery = implode(' ', array_map(fn ($w) => $w . '*', $words));

        // Для подсказок ищем только по title (быстрее и точнее)
        $matchExpr = "title : ({$ftsQuery})";

        $sql = '
        SELECT b.id, b.title as value, b.title as label, b.author
        FROM books_fts
        JOIN books b ON b.id = books_fts.rowid
        WHERE books_fts MATCH :search
        ORDER BY rank ASC
        LIMIT :limit
    ';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue('search', $matchExpr);
        $stmt->bindValue('limit', (int) $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
    }

    /**
     * FULLTEXT-подсказки для MySQL.
     */
    private function suggestTitlesFulltextMysql($query, $limit)
    {
        // Готовим термы (как в searchBooksFulltext)
        $words = preg_split('/\s+/', trim($query));
        $terms = [];
        foreach ($words as $word) {
            if (strlen($word) >= 3) {
                $terms[] = '+' . $word . '*';
            }
        }
        if (empty($terms)) {
            return [];
        }
        $searchTerms = implode(' ', $terms);

        $sql = '
        SELECT id, title as value, title as label, author,
               MATCH(title) AGAINST(? IN BOOLEAN MODE) as relevance
        FROM books
        WHERE MATCH(title) AGAINST(? IN BOOLEAN MODE)
        ORDER BY relevance DESC, title ASC
        LIMIT ?
    ';

        $stmt = $this->pdo->prepare($sql);
        $stmt->bindValue(1, $searchTerms);
        $stmt->bindValue(2, $searchTerms);
        $stmt->bindValue(3, (int) $limit, PDO::PARAM_INT);
        $stmt->execute();

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();
    }
}
