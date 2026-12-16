<?php

// lib/SmartShelves.php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/Cache.php';
require_once __DIR__ . '/DbSchema.php';

class SmartShelves
{
    /** Предохранитель от лавины полок (всего). */
    public const MAX_SHELVES = 200;

    /** Предел личных полок на одно устройство/fingerprint. */
    public const MAX_PER_USER = 20;

    /** Сколько книг берём для карусели на главной. */
    public const HOME_LIMIT = 12;

    /** Сколько полок (каруселей) максимум показываем на главной. */
    public const HOME_SHELVES_MAX = 3;

    /**
     * Идентификатор устройства/пользователя — тот же, что и у избранного и
     * истории чтения: cookie device_fp, иначе IP.
     */
    public static function currentFingerprint(): string
    {
        $fp = $_COOKIE['device_fp'] ?? '';
        if ('' === $fp) {
            $fp = $_SERVER['REMOTE_ADDR'] ?? '';
        }

        return (string) $fp;
    }

    /** @var Database */
    private $db;

    /** @var PDO */
    private $pdo;

    /** @var string */
    private $dbType;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->pdo = $this->db->getConnection();
        $this->dbType = $this->db->getDbType();
    }

    // =====================================================================
    // Метаданные полей/операторов/сортировок (единый источник для валидации
    // и для конструктора правил в админке).
    // =====================================================================

    /**
     * @return array<string,array{label:string,type:string,ops:array<int,string>,column?:string,values?:array<int,string>}>
     */
    public static function fieldMeta(): array
    {
        return [
            'genre' => [
                'label' => __('shelf_field_genre'),
                'type' => 'text',
                'column' => 'genre',
                'ops' => ['eq', 'contains', 'neq', 'in'],
            ],
            'author' => [
                'label' => __('shelf_field_author'),
                'type' => 'text',
                'column' => 'author',
                'ops' => ['eq', 'contains', 'neq'],
            ],
            'series' => [
                'label' => __('shelf_field_series'),
                'type' => 'text',
                'column' => 'series',
                'ops' => ['eq', 'contains', 'neq'],
            ],
            'language' => [
                'label' => __('shelf_field_language'),
                'type' => 'text',
                'column' => 'language',
                'ops' => ['eq', 'in', 'neq'],
            ],
            'format' => [
                'label' => __('shelf_field_format'),
                'type' => 'text',
                'column' => 'file_type',
                'ops' => ['eq', 'in', 'neq'],
            ],
            'year' => [
                'label' => __('shelf_field_year'),
                'type' => 'number',
                'column' => 'year',
                'ops' => ['eq', 'gte', 'lte', 'between'],
            ],
            'rating' => [
                'label' => __('shelf_field_rating'),
                'type' => 'rating',
                'ops' => ['gte', 'lte', 'between'],
            ],
            'read_status' => [
                'label' => __('shelf_field_read_status'),
                'type' => 'select',
                'ops' => ['eq'],
                'values' => ['read', 'unread'],
            ],
        ];
    }

    /**
     * @return array<string,array{label:string,value:string}>
     */
    public static function operatorMeta(): array
    {
        return [
            'eq' => ['label' => __('shelf_op_eq'), 'value' => 'single'],
            'neq' => ['label' => __('shelf_op_neq'), 'value' => 'single'],
            'contains' => ['label' => __('shelf_op_contains'), 'value' => 'single'],
            'in' => ['label' => __('shelf_op_in'), 'value' => 'list'],
            'gte' => ['label' => __('shelf_op_gte'), 'value' => 'single'],
            'lte' => ['label' => __('shelf_op_lte'), 'value' => 'single'],
            'between' => ['label' => __('shelf_op_between'), 'value' => 'range'],
        ];
    }

    /**
     * @return array<string,string> ключ сортировки => подпись
     */
    public static function sortOptions(): array
    {
        return [
            'new' => __('sort_newest'),
            'title' => __('sort_by_title'),
            'author' => __('sort_by_author'),
            'year' => __('shelf_sort_year'),
            'rating' => __('shelf_sort_rating'),
        ];
    }

    public static function isValidSort($sort): bool
    {
        return isset(self::sortOptions()[(string) $sort]);
    }

    // =====================================================================
    // Схема
    // =====================================================================

    /**
     * Создать таблицу smart_shelves, если её ещё нет. Идемпотентно.
     */
    public function ensureSchema(): bool
    {
        static $ensured = false;
        if ($ensured) {
            return true;
        }

        foreach ($this->schemaStatements() as $sql) {
            $this->pdo->exec($sql);
        }

        // Миграция существующих таблиц: владелец полки.
        // '' (пусто) — глобальная полка (для всех); иначе — личная полка.
        if (!$this->columnExists('smart_shelves', 'user_fingerprint')) {
            $this->pdo->exec("ALTER TABLE smart_shelves ADD COLUMN user_fingerprint VARCHAR(64) NOT NULL DEFAULT ''");
        }
        if (!$this->columnExists('smart_shelves', 'user_ip')) {
            $this->pdo->exec("ALTER TABLE smart_shelves ADD COLUMN user_ip VARCHAR(45) NOT NULL DEFAULT ''");
        }

        // Индексы — только после того, как колонки гарантированно есть.
        foreach ($this->indexStatements() as $sql) {
            try {
                $this->pdo->exec($sql);
            } catch (PDOException $e) {
                // Индекс мог уже существовать.
            }
        }

        $ensured = true;

        return true;
    }

    /**
     * Существует ли колонка (SQLite/MySQL).
     */
    private function columnExists($table, $column): bool
    {
        try {
            if ('mysql' === $this->dbType) {
                $stmt = $this->pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.COLUMNS '
                    . 'WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ?'
                );
                $stmt->execute([$table, $column]);

                return (int) $stmt->fetchColumn() > 0;
            }

            $stmt = $this->pdo->query("PRAGMA table_info($table)");
            foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $col) {
                if (isset($col['name']) && $column === $col['name']) {
                    return true;
                }
            }
        } catch (PDOException $e) {
            return false;
        }

        return false;
    }

    /**
     * @return array<int,string>
     */
    private function schemaStatements(): array
    {
        // Единый PHP-реестр DDL (lib/DbSchema.php). Индексы для MySQL
        // объявлены внутри CREATE TABLE, для SQLite — в indexStatements().
        return array_values(DbSchema::shelvesTables($this->dbType));
    }

    /**
     * Индексы создаём ОТДЕЛЬНО и ПОСЛЕ миграции колонок: на существующей
     * таблице без колонки user_fingerprint индекс упал бы.
     *
     * @return array<int,string>
     */
    private function indexStatements(): array
    {
        return DbSchema::shelvesIndexes($this->dbType);
    }

    // =====================================================================
    // Валидация правил
    // =====================================================================

    /**
     * Нормализовать и проверить правила.
     *
     * @param array|string $rules JSON-строка или массив
     *
     * @throws InvalidArgumentException при некорректном поле/операторе/значении
     *
     * @return array{match:string,conditions:array<int,array{field:string,op:string,value:mixed}>}
     */
    public function validateRules($rules): array
    {
        if (is_string($rules)) {
            $decoded = json_decode($rules, true);
            if (null === $decoded && JSON_ERROR_NONE !== json_last_error()) {
                throw new InvalidArgumentException(__('shelf_error_invalid_json'));
            }
            $rules = $decoded;
        }

        if (!is_array($rules)) {
            throw new InvalidArgumentException(__('shelf_error_invalid_json'));
        }

        $match = ('any' === ($rules['match'] ?? 'all')) ? 'any' : 'all';
        $rawConditions = $rules['conditions'] ?? [];
        if (!is_array($rawConditions)) {
            $rawConditions = [];
        }

        $fields = self::fieldMeta();
        $ops = self::operatorMeta();
        $out = [];

        foreach ($rawConditions as $c) {
            if (!is_array($c)) {
                continue;
            }
            $field = (string) ($c['field'] ?? '');
            $op = (string) ($c['op'] ?? '');

            if (!isset($fields[$field])) {
                throw new InvalidArgumentException(__('shelf_error_invalid_field'));
            }
            if (!in_array($op, $fields[$field]['ops'], true)) {
                throw new InvalidArgumentException(__('shelf_error_invalid_op'));
            }

            $value = $this->normalizeValue($field, $op, $c['value'] ?? '', $fields[$field], $ops[$op]);
            if (null === $value) {
                continue; // пустое условие — пропускаем
            }

            $out[] = ['field' => $field, 'op' => $op, 'value' => $value];
        }

        return ['match' => $match, 'conditions' => $out];
    }

    /**
     * Привести значение к нужному типу. null — если условие пустое.
     */
    private function normalizeValue(string $field, string $op, $value, array $meta, array $opMeta)
    {
        // Список / диапазон.
        if ('list' === $opMeta['value'] || 'range' === $opMeta['value']) {
            if (is_string($value)) {
                $value = array_map('trim', explode(',', $value));
            }
            if (!is_array($value)) {
                return null;
            }
            $value = array_values(array_filter($value, static function ($v) {
                return '' !== trim((string) $v);
            }));
            if (empty($value)) {
                return null;
            }

            if ('range' === $opMeta['value']) {
                if (count($value) < 2) {
                    return null;
                }
                $a = $this->numericValue($field, $value[0]);
                $b = $this->numericValue($field, $value[1]);
                if (null === $a || null === $b) {
                    throw new InvalidArgumentException(__('shelf_error_invalid_value'));
                }

                return $a <= $b ? [$a, $b] : [$b, $a];
            }

            // list
            if ('year' === $field) {
                $ints = [];
                foreach ($value as $v) {
                    $n = $this->numericValue($field, $v);
                    if (null === $n) {
                        throw new InvalidArgumentException(__('shelf_error_invalid_value'));
                    }
                    $ints[] = (int) $n;
                }

                return $ints;
            }

            if ('format' === $field || 'language' === $field) {
                return array_map(static function ($v) {
                    return strtolower(trim((string) $v));
                }, $value);
            }

            return array_map(static function ($v) {
                return trim((string) $v);
            }, $value);
        }

        // read_status — строгий выбор.
        if ('read_status' === $field) {
            $value = strtolower(trim((string) $value));

            return in_array($value, ['read', 'unread'], true) ? $value : null;
        }

        // Одиночное значение.
        $value = is_scalar($value) ? trim((string) $value) : '';
        if ('' === $value) {
            return null;
        }

        if ('number' === $meta['type'] || 'rating' === $meta['type']) {
            $n = $this->numericValue($field, $value);
            if (null === $n) {
                throw new InvalidArgumentException(__('shelf_error_invalid_value'));
            }

            return ('number' === $meta['type']) ? (int) $n : $n;
        }

        if ('format' === $field || 'language' === $field) {
            return strtolower($value);
        }

        return $value;
    }

    private function numericValue(string $field, $value)
    {
        if (!is_numeric($value)) {
            return null;
        }
        $n = (float) $value;
        if ('rating' === $field && ($n < 0 || $n > 5)) {
            return null;
        }
        if ('year' === $field && ($n < 0 || $n > 3000)) {
            return null;
        }

        return $n;
    }

    // =====================================================================
    // Построение SQL
    // =====================================================================

    /**
     * WHERE-фрагмент (без слова WHERE) и параметры. Пустая строка — без условий.
     *
     * @return array{0:string,1:array<int,mixed>}
     */
    public function buildWhere(array $rules, string $fingerprint): array
    {
        $fields = self::fieldMeta();
        $parts = [];
        $params = [];

        foreach (($rules['conditions'] ?? []) as $c) {
            if (!is_array($c) || !isset($c['field'])) {
                continue;
            }
            $sql = $this->conditionSql($c, $fingerprint, $params, $fields);
            if (null !== $sql) {
                $parts[] = $sql;
            }
        }

        if (empty($parts)) {
            return ['', []];
        }

        $join = ('any' === ($rules['match'] ?? 'all')) ? ' OR ' : ' AND ';

        return ['(' . implode($join, $parts) . ')', $params];
    }

    /**
     * SQL одного условия (null — условие пропущено, например read_status без
     * fingerprint).
     */
    private function conditionSql(array $c, string $fingerprint, array &$params, array $fields): ?string
    {
        $field = (string) ($c['field'] ?? '');
        $op = (string) ($c['op'] ?? '');
        $value = $c['value'] ?? null;

        if (!isset($fields[$field])) {
            return null;
        }

        // read_status требует fingerprint.
        if ('read_status' === $field) {
            if ('' === $fingerprint) {
                return null;
            }
            $exists = 'EXISTS (SELECT 1 FROM read_books rb WHERE rb.book_id = b.id AND rb.user_fingerprint = ?)';
            if ('read' === $value) {
                $params[] = $fingerprint;

                return $exists;
            }
            $params[] = $fingerprint;

            return 'NOT ' . $exists;
        }

        // Рейтинг — подзапрос по book_ratings (книги без оценок не совпадают:
        // сравнение с NULL даёт NULL/false).
        if ('rating' === $field) {
            $sub = '(SELECT AVG(r.rating) FROM book_ratings r WHERE r.book_id = b.id)';
            if ('between' === $op && is_array($value)) {
                $params[] = $value[0];
                $params[] = $value[1];

                return "{$sub} BETWEEN ? AND ?";
            }
            $params[] = $value;

            return ('gte' === $op) ? "{$sub} >= ?" : "{$sub} <= ?";
        }

        // Числовой год.
        if ('year' === $field) {
            if ('between' === $op && is_array($value)) {
                $params[] = $value[0];
                $params[] = $value[1];

                return 'b.year BETWEEN ? AND ?';
            }
            $map = ['eq' => '=', 'gte' => '>=', 'lte' => '<='];
            $params[] = $value;

            return 'b.year ' . ($map[$op] ?? '=') . ' ?';
        }

        // Текстовые поля.
        $col = 'b.' . $fields[$field]['column'];

        if ('in' === $op) {
            $value = is_array($value) ? $value : [$value];
            if (empty($value)) {
                return null;
            }
            $placeholders = implode(',', array_fill(0, count($value), '?'));
            foreach ($value as $v) {
                $params[] = $v;
            }

            return "{$col} IN ({$placeholders})";
        }

        if ('contains' === $op) {
            $params[] = '%' . $value . '%';

            return "{$col} LIKE ?";
        }

        if ('neq' === $op) {
            $params[] = $value;

            return "({$col} IS NULL OR {$col} <> ?)";
        }

        // eq
        $params[] = $value;

        return "{$col} = ?";
    }

    /**
     * ORDER BY для полки.
     */
    public function buildOrderBy(string $sortBy): string
    {
        switch ($sortBy) {
            case 'title':
                return 'ORDER BY b.title ASC, b.added_date DESC, b.id DESC';
            case 'author':
                return 'ORDER BY b.author ASC, b.title ASC, b.id DESC';
            case 'year':
                return 'ORDER BY b.year DESC, b.added_date DESC, b.id DESC';
            case 'rating':
                $sub = '(SELECT AVG(r.rating) FROM book_ratings r WHERE r.book_id = b.id)';

                return "ORDER BY {$sub} DESC, b.added_date DESC, b.id DESC";
            case 'new':
            default:
                return 'ORDER BY b.added_date DESC, b.id DESC';
        }
    }

    /**
     * Книги полки (LIMIT/OFFSET).
     *
     * @return array<int,array<string,mixed>>
     */
    public function getShelfBooks(array $shelf, int $limit, int $offset, string $fingerprint): array
    {
        $limit = max(1, min($limit, 100));
        $offset = max(0, $offset);

        [$where, $params] = $this->buildWhere($shelf['rules'] ?? [], $fingerprint);
        $sql = 'SELECT b.* FROM books b';
        if ('' !== $where) {
            $sql .= ' WHERE ' . $where;
        }
        $sql .= ' ' . $this->buildOrderBy((string) ($shelf['sort_by'] ?? 'new'));
        $sql .= ' LIMIT ? OFFSET ?';
        $params[] = $limit;
        $params[] = $offset;

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        $stmt->closeCursor();

        return $rows;
    }

    public function countShelfBooks(array $shelf, string $fingerprint): int
    {
        [$where, $params] = $this->buildWhere($shelf['rules'] ?? [], $fingerprint);
        $sql = 'SELECT COUNT(*) FROM books b';
        if ('' !== $where) {
            $sql .= ' WHERE ' . $where;
        }
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $count = (int) $stmt->fetchColumn();
        $stmt->closeCursor();

        return $count;
    }

    /**
     * Список книг полки с кэшем APCu (тип smart_shelves). Ключ включает хэш
     * правил/сортировки и признак fingerprint, чтобы read_status не «залипал».
     */
    public function getShelfBooksCached(array $shelf, int $limit, int $offset, string $fingerprint): array
    {
        $key = $this->cacheKey('books', $shelf, $limit, $offset, $fingerprint);
        $cached = Cache::get($key, 'smart_shelves');
        if (null !== $cached) {
            return $cached;
        }

        $rows = $this->getShelfBooks($shelf, $limit, $offset, $fingerprint);
        Cache::set($key, $rows, 'smart_shelves', 300);

        return $rows;
    }

    public function countShelfBooksCached(array $shelf, string $fingerprint): int
    {
        $key = $this->cacheKey('count', $shelf, 0, 0, $fingerprint);
        $cached = Cache::get($key, 'smart_shelves');
        if (null !== $cached) {
            return (int) $cached;
        }

        $count = $this->countShelfBooks($shelf, $fingerprint);
        Cache::set($key, $count, 'smart_shelves', 300);

        return $count;
    }

    private function cacheKey(string $kind, array $shelf, int $limit, int $offset, string $fingerprint): string
    {
        // Fingerprint попадает в ключ только если полка зависит от пользователя
        // (условие read_status) — иначе один общий ключ, чтобы не плодить
        // записи APCu на каждый IP.
        $needsFp = false;
        foreach (($shelf['rules']['conditions'] ?? []) as $c) {
            if (is_array($c) && 'read_status' === ($c['field'] ?? '')) {
                $needsFp = true;
                break;
            }
        }

        $fp = ($needsFp && '' !== $fingerprint) ? substr(md5($fingerprint), 0, 10) : 'anon';
        $hash = md5(json_encode($shelf['rules'] ?? []) . '|' . ($shelf['sort_by'] ?? 'new'));

        return 'shelf_' . $kind . '_' . (int) ($shelf['id'] ?? 0) . '_' . $hash . '_' . $limit . '_' . $offset . '_' . $fp;
    }

    // =====================================================================
    // CRUD
    // =====================================================================

    /**
     * @param array<int,mixed> $params
     *
     * @return array<int,array<string,mixed>> полки с раскодированными rules
     */
    private function queryShelves(string $where, array $params = []): array
    {
        $sql = 'SELECT * FROM smart_shelves';
        if ('' !== $where) {
            $sql .= ' WHERE ' . $where;
        }
        $sql .= ' ORDER BY id ASC';

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = $this->hydrate($row);
        }
        unset($row);

        return $rows;
    }

    /**
     * Все полки (для админки): глобальные и личные.
     */
    public function listAllShelves(): array
    {
        return $this->queryShelves('');
    }

    /**
     * Глобальные полки (владелец пуст) — их видят все.
     */
    public function listGlobalShelves(bool $homeOnly = false): array
    {
        return $this->queryShelves("user_fingerprint = ''" . ($homeOnly ? ' AND show_on_home = 1' : ''));
    }

    /**
     * Личные полки устройства.
     */
    public function listShelvesForUser(string $fingerprint, bool $homeOnly = false): array
    {
        if ('' === $fingerprint) {
            return [];
        }

        return $this->queryShelves('user_fingerprint = ?' . ($homeOnly ? ' AND show_on_home = 1' : ''), [$fingerprint]);
    }

    // =====================================================================
    // Полки на главной — персональный выбор устройства
    // =====================================================================

    /**
     * Набор полок по умолчанию (когда пользователь ещё ничего не выбирал):
     * личные полки владельца с show_on_home=1 + глобальные с show_on_home=1,
     * личные — первыми. Не больше HOME_SHELVES_MAX.
     *
     * @return array<int,int>
     */
    public function defaultHomeShelfIds(string $fingerprint): array
    {
        $limit = self::HOME_SHELVES_MAX;
        if ('' !== $fingerprint) {
            $sql = "SELECT id FROM smart_shelves
                    WHERE show_on_home = 1 AND (user_fingerprint = '' OR user_fingerprint = ?)
                    ORDER BY (user_fingerprint = '') ASC, id ASC
                    LIMIT $limit";
            $stmt = $this->pdo->prepare($sql);
            $stmt->execute([$fingerprint]);
        } else {
            $sql = "SELECT id FROM smart_shelves
                    WHERE show_on_home = 1 AND user_fingerprint = ''
                    ORDER BY id ASC
                    LIMIT $limit";
            $stmt = $this->pdo->query($sql);
        }

        return array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * Явный выбор пользователя. null — пользователь ничего не выбирал
     * (тогда действует набор по умолчанию). Пустой массив — осознанный
     * выбор «ничего не показывать».
     *
     * @return array<int,int>|null
     */
    public function getHomePrefs(string $fingerprint): ?array
    {
        if ('' === $fingerprint) {
            return null;
        }
        $stmt = $this->pdo->prepare('SELECT home_ids FROM smart_shelf_prefs WHERE user_fingerprint = ?');
        $stmt->execute([$fingerprint]);
        $raw = $stmt->fetchColumn();
        if (false === $raw) {
            return null;
        }
        $ids = json_decode((string) $raw, true);
        if (!is_array($ids)) {
            $ids = [];
        }
        $clean = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && !in_array($id, $clean, true)) {
                $clean[] = $id;
            }
        }

        return $clean;
    }

    /**
     * Сохранить выбор пользователя (жёсткий предел HOME_SHELVES_MAX).
     *
     * @param array<int,mixed> $ids
     */
    public function setHomePrefs(string $fingerprint, array $ids): void
    {
        if ('' === $fingerprint) {
            return;
        }
        $clean = [];
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0 && !in_array($id, $clean, true)) {
                $clean[] = $id;
            }
        }
        $clean = array_slice($clean, 0, self::HOME_SHELVES_MAX);
        $json = json_encode(array_values($clean), JSON_UNESCAPED_UNICODE);

        if (null !== $this->getHomePrefs($fingerprint)) {
            $stmt = $this->pdo->prepare('UPDATE smart_shelf_prefs SET home_ids = ?, updated_at = CURRENT_TIMESTAMP WHERE user_fingerprint = ?');
            $stmt->execute([$json, $fingerprint]);
        } else {
            $stmt = $this->pdo->prepare('INSERT INTO smart_shelf_prefs (user_fingerprint, home_ids) VALUES (?, ?)');
            $stmt->execute([$fingerprint, $json]);
        }

        $this->invalidateCaches();
    }

    /** Сбросить выбор пользователя — вернуться к набору по умолчанию. */
    public function resetHomePrefs(string $fingerprint): void
    {
        if ('' === $fingerprint) {
            return;
        }
        $stmt = $this->pdo->prepare('DELETE FROM smart_shelf_prefs WHERE user_fingerprint = ?');
        $stmt->execute([$fingerprint]);

        $this->invalidateCaches();
    }

    /**
     * Итоговый список id полок для главной: явный выбор либо набор
     * по умолчанию. Не больше HOME_SHELVES_MAX.
     *
     * @return array<int,int>
     */
    public function effectiveHomeShelfIds(string $fingerprint): array
    {
        $prefs = $this->getHomePrefs($fingerprint);
        if (null !== $prefs) {
            return array_slice($prefs, 0, self::HOME_SHELVES_MAX);
        }

        return $this->defaultHomeShelfIds($fingerprint);
    }

    /**
     * Полки для главной страницы в выбранном порядке (только видимые
     * устройству). Не больше HOME_SHELVES_MAX.
     */
    public function listHomeShelves(string $fingerprint): array
    {
        $ids = $this->effectiveHomeShelfIds($fingerprint);
        $rows = [];
        foreach ($ids as $id) {
            $shelf = $this->getShelf($id);
            if ($shelf && $this->canView($shelf, $fingerprint)) {
                $rows[] = $shelf;
            }
        }

        return $rows;
    }

    /**
     * Все полки, доступные устройству для выбора на главной: свои личные +
     * все глобальные. Личные — первыми.
     */
    public function listSelectableHomeShelves(string $fingerprint): array
    {
        $sql = "SELECT * FROM smart_shelves WHERE user_fingerprint = ''";
        $params = [];
        if ('' !== $fingerprint) {
            $sql .= ' OR user_fingerprint = ?';
            $params[] = $fingerprint;
        }
        $sql .= " ORDER BY (user_fingerprint = '') ASC, id ASC";

        $stmt = $this->pdo->prepare($sql);
        $stmt->execute($params);
        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as &$row) {
            $row = $this->hydrate($row);
        }
        unset($row);

        return $rows;
    }

    /**
     * Синхронизировать персональный выбор с галочкой «Показывать на главной»
     * у личной полки. Действует только если пользователь уже что-то выбирал
     * (иначе работает набор по умолчанию).
     */
    public function syncHomePrefForShelf(string $fingerprint, int $shelfId, bool $showOnHome): void
    {
        if ('' === $fingerprint || $shelfId <= 0) {
            return;
        }
        $prefs = $this->getHomePrefs($fingerprint);
        if (null === $prefs) {
            return;
        }

        $has = in_array($shelfId, $prefs, true);
        if ($showOnHome && !$has) {
            if (count($prefs) < self::HOME_SHELVES_MAX) {
                $prefs[] = $shelfId;
                $this->setHomePrefs($fingerprint, $prefs);
            }
        } elseif (!$showOnHome && $has) {
            $prefs = array_values(array_diff($prefs, [$shelfId]));
            $this->setHomePrefs($fingerprint, $prefs);
        }
    }

    public function getShelf(int $id): ?array
    {
        $stmt = $this->pdo->prepare('SELECT * FROM smart_shelves WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);

        return $row ? $this->hydrate($row) : null;
    }

    public function countShelves(): int
    {
        return (int) $this->pdo->query('SELECT COUNT(*) FROM smart_shelves')->fetchColumn();
    }

    public function countGlobalShelves(): int
    {
        return (int) $this->pdo->query("SELECT COUNT(*) FROM smart_shelves WHERE user_fingerprint = ''")->fetchColumn();
    }

    public function countShelvesForUser(string $fingerprint): int
    {
        if ('' === $fingerprint) {
            return 0;
        }
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM smart_shelves WHERE user_fingerprint = ?');
        $stmt->execute([$fingerprint]);

        return (int) $stmt->fetchColumn();
    }

    // =====================================================================
    // Владение
    // =====================================================================

    public function isGlobal(array $shelf): bool
    {
        return '' === (string) ($shelf['user_fingerprint'] ?? '');
    }

    public function isOwner(array $shelf, string $fingerprint): bool
    {
        return '' !== $fingerprint && $fingerprint === (string) ($shelf['user_fingerprint'] ?? '');
    }

    /**
     * Может ли устройство видеть полку: глобальные — все, личные — только
     * владелец.
     */
    public function canView(array $shelf, string $fingerprint): bool
    {
        return $this->isGlobal($shelf) || $this->isOwner($shelf, $fingerprint);
    }

    /**
     * Создать или обновить полку.
     *
     * $id=0 — создать. При создании задаётся владелец: '' — глобальная
     * (для всех), иначе — личная полка устройства. При обновлении владелец
     * не меняется.
     *
     * @throws InvalidArgumentException|RuntimeException
     *
     * @return int id полки
     */
    public function saveShelf(int $id, string $title, $rules, string $sortBy, bool $showOnHome, string $ownerFingerprint = '', string $ownerIp = ''): int
    {
        $title = trim($title);
        if ('' === $title) {
            throw new InvalidArgumentException(__('shelf_error_title_required'));
        }
        if (mb_strlen($title) > 255) {
            $title = mb_substr($title, 0, 255);
        }

        $normalized = $this->validateRules($rules);
        if (empty($normalized['conditions'])) {
            throw new InvalidArgumentException(__('shelf_error_no_conditions'));
        }

        if (!self::isValidSort($sortBy)) {
            $sortBy = 'new';
        }

        $rulesJson = json_encode($normalized, JSON_UNESCAPED_UNICODE);
        $show = $showOnHome ? 1 : 0;

        if ($id > 0) {
            $stmt = $this->pdo->prepare(
                'UPDATE smart_shelves SET title = ?, rules_json = ?, sort_by = ?, show_on_home = ?, updated_at = CURRENT_TIMESTAMP WHERE id = ?'
            );
            $stmt->execute([$title, $rulesJson, $sortBy, $show, $id]);
        } else {
            if ($this->countShelves() >= self::MAX_SHELVES) {
                throw new RuntimeException(__('shelf_error_limit'));
            }
            if ('' !== $ownerFingerprint && $this->countShelvesForUser($ownerFingerprint) >= self::MAX_PER_USER) {
                throw new RuntimeException(sprintf(__('shelf_error_user_limit'), self::MAX_PER_USER));
            }
            $stmt = $this->pdo->prepare(
                'INSERT INTO smart_shelves (title, rules_json, sort_by, show_on_home, user_fingerprint, user_ip) VALUES (?, ?, ?, ?, ?, ?)'
            );
            $stmt->execute([$title, $rulesJson, $sortBy, $show, $ownerFingerprint, $ownerIp]);
            $id = (int) $this->pdo->lastInsertId();
        }

        $this->invalidateCaches();

        return $id;
    }

    public function deleteShelf(int $id): void
    {
        $stmt = $this->pdo->prepare('DELETE FROM smart_shelves WHERE id = ?');
        $stmt->execute([$id]);

        $this->invalidateCaches();
    }

    /**
     * Сбросить кэши, зависящие от полок (карусели/страницы и OPDS-фиды).
     */
    public function invalidateCaches(): void
    {
        if (!class_exists('Cache')) {
            return;
        }
        Cache::invalidateByType('smart_shelves');
        Cache::invalidateByType('opds_feeds');
        // Страницы полок/index могут лежать в файловом/page-кэше — сбрасываем
        // те, что зависят от полок.
        Cache::invalidateByType('search_results');
    }

    /**
     * Добавить раскодированные правила к строке БД.
     */
    private function hydrate(array $row): array
    {
        $decoded = json_decode((string) ($row['rules_json'] ?? ''), true);
        $row['rules'] = (is_array($decoded) && isset($decoded['conditions']) && is_array($decoded['conditions']))
            ? $decoded
            : ['match' => 'all', 'conditions' => []];
        $row['show_on_home'] = (int) ($row['show_on_home'] ?? 0);
        $row['user_fingerprint'] = (string) ($row['user_fingerprint'] ?? '');
        $row['user_ip'] = (string) ($row['user_ip'] ?? '');

        return $row;
    }

    /**
     * Человекочитаемое описание правил (для админки).
     */
    public function describeRules(array $rules): string
    {
        $fields = self::fieldMeta();
        $ops = self::operatorMeta();
        $parts = [];

        foreach (($rules['conditions'] ?? []) as $c) {
            $f = (string) ($c['field'] ?? '');
            $o = (string) ($c['op'] ?? '');
            if (!isset($fields[$f]) || !isset($ops[$o])) {
                continue;
            }
            $value = $c['value'] ?? '';
            if (is_array($value)) {
                $value = implode(', ', $value);
            }
            if ('read_status' === $f) {
                $value = ('read' === $value) ? __('shelf_status_read') : __('shelf_status_unread');
            }
            $parts[] = $fields[$f]['label'] . ' ' . $ops[$o]['label'] . ' ' . $value;
        }

        if (empty($parts)) {
            return '—';
        }

        $glue = ('any' === ($rules['match'] ?? 'all')) ? ' OR ' : ' AND ';

        return implode($glue, $parts);
    }
}
