<?php

// lib/SeriesManager.php

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Cache.php';
require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/DbSchema.php';

/**
 * Серии книг как отдельная сущность (связь многие-ко-многим).
 *
 * Этап 1: сущность строится на стороне PHP из уже имеющегося поля
 * books.series. Сканер по-прежнему пишет books.series/series_number,
 * а SeriesManager::rebuild() синхронизирует таблицы series/book_series.
 *
 * Таблицы:
 *   series(id, name, normalized_name, description, created_at, updated_at)
 *   book_series(book_id, series_id, seq_number, seq_raw, source, created_at)
 *
 * source: источник связи — 'rebuild' (производная от books.series),
 * 'scanner' (прямая запись сканером), 'manual'.
 * Связи с разными source сосуществуют, поэтому rebuild() не затирает
 * данные, которые появятся позже от сканера.
 */
class SeriesManager
{
    /** @var Database */
    private $db;
    /** @var PDO */
    private $pdo;
    /** @var string */
    private $dbType;

    /** Размер порции при пакетной обработке. */
    private $batchSize = 1000;

    /**
     * Верхняя граница «правдоподобного» номера тома. Если максимум больше,
     * считаем нумерацию артефактом парсинга (каталожный номер/дата) и не
     * строим список пропусков — иначе на серии вида «том 617402» строится
     * массив на сотни тысяч элементов и показывается абсурдная сводка.
     */
    private const MAX_REASONABLE_VOLUME = 1000;

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->pdo = $this->db->getConnection();
        $this->dbType = $this->db->getDbType();
    }

    // =====================================================================
    // Схема
    // =====================================================================

    /**
     * Создать таблицы series/book_series, если их ещё нет.
     * Идемпотентно. Работает и для SQLite, и для MySQL.
     */
    public function ensureSchema()
    {
        static $ensured = false;
        if ($ensured) {
            return true;
        }

        foreach ($this->schemaStatements() as $sql) {
            $this->pdo->exec($sql);
        }

        // Миграция существующих таблиц: колонка обложки серии.
        if (!$this->columnExists('series', 'cover_book_id')) {
            $this->pdo->exec('ALTER TABLE series ADD COLUMN cover_book_id INTEGER');
        }

        // Миграция books: список ВСЕХ серий книги, сериализованный сканером
        // Для старых записей остаётся NULL — rebuild использует
        // fallback на (series, series_number).
        if (!$this->columnExists('books', 'series_all')) {
            $this->pdo->exec(
                'ALTER TABLE books ADD COLUMN series_all '
                . ('mysql' === $this->dbType ? 'LONGTEXT' : 'TEXT')
            );
        }

        $ensured = true;

        return true;
    }

    /**
     * Есть ли колонка у таблицы (SQLite: PRAGMA, MySQL: SHOW COLUMNS).
     */
    private function columnExists($table, $column)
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
     * DDL для текущей СУБД (по одной инструкции — MySQL не любит
     * несколько выражений в одном exec()).
     */
    private function schemaStatements()
    {
        // Единый PHP-реестр DDL прикладных таблиц (lib/DbSchema.php).
        return DbSchema::seriesStatements($this->dbType);
    }

    /**
     * Установлены ли уже таблицы серий?
     */
    public function isSchemaReady()
    {
        try {
            $this->pdo->query('SELECT 1 FROM series LIMIT 1');

            return true;
        } catch (PDOException $e) {
            return false;
        }
    }

    // =====================================================================
    // Нормализация названий
    // =====================================================================

    /**
     * Канонизировать название серии для поиска и дедупликации:
     * нижний регистр, ё->е, удаление кавычек и мусорных префиксов
     * («цикл», «серия», «трилогия»), схлопывание пробелов и знаков.
     * Возвращает '' для пустого/мусорного значения.
     */
    public function normalizeName($name)
    {
        $s = (string) $name;

        // Регистр; неразрывные/нулевые пробелы; ё->е (упрощает дедупликацию).
        $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
        $s = str_replace(["\xC2\xA0", "\xE2\x80\x8B", 'ё'], [' ', '', 'е'], $s);

        // Все знаки Unicode (кавычки, скобки, тире, двоеточия, точки) — в пробелы.
        // ВАЖНО: не используем trim() с многобайтовым списком символов —
        // trim() работает побайтово и может отрезать последний байт
        // кириллической буквы (например «р» = D1 80).
        $s = preg_replace('/[\p{P}\p{S}]+/u', ' ', $s);
        $s = preg_replace('/\s+/u', ' ', $s);
        $s = trim($s);

        // Ведущие мусорные префиксы (возможны в комбинации).
        $prefixes = [
            'межавторский цикл', 'авторский цикл', 'книжная серия', 'цикл книг',
            'роман эпопея', 'эпопея', 'цикл', 'серия', 'сериал', 'трилогия',
        ];
        $changed = true;
        while ($changed) {
            $changed = false;
            foreach ($prefixes as $p) {
                if (0 === strpos($s, $p . ' ')) {
                    $s = trim(substr($s, strlen($p) + 1));
                    $changed = true;
                    break;
                }
            }
        }

        // Хвостовые служебные слова.
        $s = preg_replace('/\s+(цикл|серия|сериал|трилогия|эпопея)$/u', '', $s);
        $s = trim($s);

        // Если осталось только служебное слово — считаем значение пустым.
        $junk = ['цикл', 'серия', 'сериал', 'трилогия', 'эпопея', 'книжная серия', 'цикл книг'];
        if (in_array($s, $junk, true)) {
            return '';
        }

        // Ограничение длины (под UNIQUE-индекс в MySQL utf8mb4).
        if (function_exists('mb_substr') && mb_strlen($s, 'UTF-8') > 190) {
            $s = mb_substr($s, 0, 190, 'UTF-8');
        }

        return $s;
    }

    // =====================================================================
    // Наполнение (rebuild)
    // =====================================================================

    /**
     * Разобрать books.series_all в список серий книги.
     *
     * Формат (пишет сканер): записи разделены RS (0x1E), имя и «сырой»
     * номер внутри записи — US (0x1F). Первая запись — «основная» серия.
     *
     * @return array<int,array{name:string,number_raw:?string}>
     */
    public function parseSeriesAll($seriesAll)
    {
        if (!is_string($seriesAll) || '' === $seriesAll) {
            return [];
        }

        $out = [];
        foreach (explode("\x1E", $seriesAll) as $rec) {
            if ('' === $rec) {
                continue;
            }
            $pos = strpos($rec, "\x1F");
            if (false === $pos) {
                $name = $rec;
                $raw = '';
            } else {
                $name = substr($rec, 0, $pos);
                $raw = substr($rec, $pos + 1);
            }
            $name = trim($name);
            if ('' === $name) {
                continue;
            }
            $raw = trim($raw);
            $out[] = [
                'name' => $name,
                'number_raw' => ('' === $raw) ? null : $raw,
            ];
        }

        return $out;
    }

    /**
     * Синхронизировать series/book_series из books.series_all (или, для
     * старых записей, из books.series/series_number).
     *
     * Идемпотентно; связи с source='rebuild' пересоздаются, прочие
     * source не трогаются. keyset-пагинация по books.id.
     *
     * @return array{processed:int, linked:int, series:int, created:int}
     */
    public function rebuild($batchSize = null)
    {
        $this->ensureSchema();
        $batchSize = $batchSize ?: $this->batchSize;

        $normCache = [];      // normalized_name => series_id
        $processed = 0;
        $linked = 0;
        $created = 0;
        $lastId = 0;

        $select = $this->pdo->prepare(
            'SELECT id, series, series_number, series_all FROM books '
            . 'WHERE id > :last AND ('
            . "(series_all IS NOT NULL AND series_all <> '') "
            . "OR (series IS NOT NULL AND series <> '')) "
            . 'ORDER BY id LIMIT :lim'
        );
        $del = $this->pdo->prepare("DELETE FROM book_series WHERE book_id = ? AND source = 'rebuild'");
        $ins = $this->pdo->prepare(
            "INSERT" . ('mysql' === $this->dbType ? ' IGNORE' : ' OR IGNORE')
            . ' INTO book_series (book_id, series_id, seq_number, seq_raw, source) '
            . "VALUES (?, ?, ?, ?, 'rebuild')"
        );

        while (true) {
            $select->bindValue(':last', $lastId, PDO::PARAM_INT);
            $select->bindValue(':lim', $batchSize, PDO::PARAM_INT);
            $select->execute();
            $rows = $select->fetchAll(PDO::FETCH_ASSOC);
            if (!$rows) {
                break;
            }

            $this->pdo->beginTransaction();
            try {
                foreach ($rows as $r) {
                    $lastId = (int) $r['id'];
                    ++$processed;

                    $entries = $this->parseSeriesAll($r['series_all'] ?? null);
                    if (empty($entries)) {
                        // Fallback для книг, отсканированных до фазы 3.
                        $s = trim((string) ($r['series'] ?? ''));
                        if ('' !== $s) {
                            $num = (int) ($r['series_number'] ?? 0);
                            $entries = [[
                                'name' => $s,
                                'number_raw' => $num > 0 ? (string) $num : null,
                            ]];
                        }
                    }

                    // Снимаем прежние производные связи книги.
                    $del->execute([$lastId]);

                    foreach ($entries as $e) {
                        $norm = $this->normalizeName($e['name']);
                        if ('' === $norm) {
                            continue;
                        }

                        if (!isset($normCache[$norm])) {
                            $sid = $this->getSeriesIdByNormalized($norm);
                            if (null === $sid) {
                                $sid = $this->insertSeries($e['name'], $norm);
                                ++$created;
                            }
                            $normCache[$norm] = $sid;
                        }
                        $sid = $normCache[$norm];

                        $raw = $e['number_raw'];
                        $seq = (null !== $raw && is_numeric($raw)) ? (float) $raw : null;

                        $ins->execute([$lastId, $sid, $seq, $raw]);
                        ++$linked;
                    }
                }
                $this->pdo->commit();
            } catch (Throwable $e) {
                $this->pdo->rollBack();
                throw $e;
            }
        }

        $this->flushCaches();

        return [
            'processed' => $processed,
            'linked' => $linked,
            'series' => $this->getSeriesCount(),
            'created' => $created,
        ];
    }

    /**
     * Удалить серии, к которым не привязана ни одна книга.
     *
     * @return int число удалённых серий
     */
    public function pruneEmptySeries()
    {
        $this->ensureSchema();
        $stmt = $this->pdo->exec(
            'DELETE FROM series WHERE id NOT IN (SELECT DISTINCT series_id FROM book_series)'
        );
        $this->flushCaches();

        return (int) $stmt;
    }

    // =====================================================================
    // Чтение
    // =====================================================================

    public function getSeriesCount()
    {
        $this->ensureSchema();

        return (int) $this->pdo->query('SELECT COUNT(*) FROM series')->fetchColumn();
    }

    /**
     * Список серий с числом книг (для навигации/листинга).
     *
     * @param string $order 'books'|'name'|'recent'
     */
    public function listSeries($page = 1, $perPage = 50, $order = 'books')
    {
        $this->ensureSchema();
        $page = max(1, (int) $page);
        $perPage = max(1, min(500, (int) $perPage));
        $offset = ($page - 1) * $perPage;

        switch ($order) {
            case 'name':
                $orderBy = 's.name ASC';
                break;
            case 'recent':
                $orderBy = 's.id DESC';
                break;
            case 'books':
            default:
                $orderBy = 'books_count DESC, s.name ASC';
        }

        $sql = 'SELECT s.id, s.name, s.cover_book_id, COUNT(bs.book_id) AS books_count, '
             . '(SELECT book_id FROM book_series x WHERE x.series_id = s.id '
             . ' ORDER BY (x.seq_number IS NULL) ASC, x.seq_number ASC, x.book_id ASC LIMIT 1) AS first_book_id '
             . 'FROM series s LEFT JOIN book_series bs ON bs.series_id = s.id '
             . 'GROUP BY s.id, s.name, s.cover_book_id ORDER BY ' . $orderBy
             . ' LIMIT ' . $perPage . ' OFFSET ' . $offset;

        return $this->pdo->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getSeriesById($id)
    {
        $this->ensureSchema();
        $stmt = $this->pdo->prepare('SELECT * FROM series WHERE id = ?');
        $stmt->execute([(int) $id]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    public function searchSeries($query, $limit = 20)
    {
        $this->ensureSchema();
        $q = '%' . $this->normalizeName($query) . '%';
        $stmt = $this->pdo->prepare(
            'SELECT s.id, s.name, s.cover_book_id, COUNT(bs.book_id) AS books_count, '
            . '(SELECT book_id FROM book_series x WHERE x.series_id = s.id '
            . ' ORDER BY (x.seq_number IS NULL) ASC, x.seq_number ASC, x.book_id ASC LIMIT 1) AS first_book_id '
            . 'FROM series s LEFT JOIN book_series bs ON bs.series_id = s.id '
            . 'WHERE s.normalized_name LIKE ? GROUP BY s.id, s.name, s.cover_book_id '
            . 'ORDER BY books_count DESC, s.name ASC LIMIT ' . max(1, min(100, (int) $limit))
        );
        $stmt->execute([$q]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Книги серии, упорядоченные по номеру (числа — по возрастанию,
     * книги без номера — в конце).
     */
    public function getBooksBySeriesId($seriesId, $page = 1, $perPage = 50)
    {
        $this->ensureSchema();
        $page = max(1, (int) $page);
        $perPage = max(1, min(200, (int) $perPage));
        $offset = ($page - 1) * $perPage;

        $stmt = $this->pdo->prepare(
            'SELECT b.*, bs.seq_number AS series_seq, bs.seq_raw AS series_seq_raw '
            . 'FROM book_series bs JOIN books b ON b.id = bs.book_id '
            . 'WHERE bs.series_id = ? '
            . 'ORDER BY (bs.seq_number IS NULL) ASC, bs.seq_number ASC, b.id ASC '
            . 'LIMIT ' . $perPage . ' OFFSET ' . $offset
        );
        $stmt->execute([(int) $seriesId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    public function getBooksCountBySeriesId($seriesId)
    {
        $this->ensureSchema();
        $stmt = $this->pdo->prepare('SELECT COUNT(*) FROM book_series WHERE series_id = ?');
        $stmt->execute([(int) $seriesId]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Серии, в которые входит книга (для карточки книги и ридера).
     */
    public function getSeriesForBook($bookId)
    {
        $this->ensureSchema();
        $stmt = $this->pdo->prepare(
            'SELECT s.id, s.name, bs.seq_number, bs.seq_raw, bs.source '
            . 'FROM book_series bs JOIN series s ON s.id = bs.series_id '
            . 'WHERE bs.book_id = ? ORDER BY (bs.seq_number IS NULL), bs.seq_number, s.name'
        );
        $stmt->execute([(int) $bookId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Серии автора (m:n: автор -> серии). Возвращает серии, в которых у
     * автора есть хотя бы одна книга.
     *
     * books_count        — всего книг в серии (для карточки серии);
     * author_books_count — книг этого автора в серии.
     *
     * @param string $author автор (точное совпадение строки)
     * @param int    $limit  максимум серий
     * @param int    $offset смещение (для постраничной выдачи OPDS)
     *
     * @return array<int,array<string,mixed>>
     */
    public function getSeriesForAuthor($author, $limit = 200, $offset = 0)
    {
        $this->ensureSchema();
        $author = (string) $author;
        if ('' === trim($author)) {
            return [];
        }
        $limit = max(1, min(1000, (int) $limit));
        $offset = max(0, (int) $offset);

        $stmt = $this->pdo->prepare(
            'SELECT s.id, s.name, s.cover_book_id, '
            . '(SELECT COUNT(*) FROM book_series x WHERE x.series_id = s.id) AS books_count, '
            . 'COUNT(DISTINCT bs.book_id) AS author_books_count, '
            . '(SELECT book_id FROM book_series y WHERE y.series_id = s.id '
            . ' ORDER BY (y.seq_number IS NULL) ASC, y.seq_number ASC, y.book_id ASC LIMIT 1) AS first_book_id '
            . 'FROM book_series bs '
            . 'JOIN series s ON s.id = bs.series_id '
            . 'JOIN books b ON b.id = bs.book_id '
            . 'WHERE b.author = ? '
            . 'GROUP BY s.id, s.name, s.cover_book_id '
            . 'ORDER BY author_books_count DESC, s.name ASC LIMIT ' . $limit . ' OFFSET ' . $offset
        );
        $stmt->execute([$author]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Общее число серий автора (для «показано N из M» в блоке «Серии автора»).
     */
    public function getSeriesCountForAuthor($author)
    {
        $this->ensureSchema();
        $author = (string) $author;
        if ('' === trim($author)) {
            return 0;
        }

        $stmt = $this->pdo->prepare(
            'SELECT COUNT(DISTINCT bs.series_id) FROM book_series bs '
            . 'JOIN books b ON b.id = bs.book_id WHERE b.author = ?'
        );
        $stmt->execute([$author]);

        return (int) $stmt->fetchColumn();
    }

    /**
     * Авторы серии (m:n: серия -> авторы), с числом книг каждого автора
     * в этой серии. Возвращает список уникальных строк авторов.
     *
     * @return array<int,array{author:string,books_count:int}>
     */
    public function getAuthorsForSeries($seriesId, $limit = 100)
    {
        $this->ensureSchema();
        $limit = max(1, min(500, (int) $limit));

        $stmt = $this->pdo->prepare(
            'SELECT b.author, COUNT(DISTINCT b.id) AS books_count '
            . 'FROM book_series bs JOIN books b ON b.id = bs.book_id '
            . "WHERE bs.series_id = ? AND b.author IS NOT NULL AND b.author <> '' "
            . 'GROUP BY b.author ORDER BY books_count DESC, b.author ASC LIMIT ' . $limit
        );
        $stmt->execute([(int) $seriesId]);

        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }

    /**
     * Сводка по серии: число книг, «дыры» в нумерации и т.п.
     */
    public function getSeriesSummary($seriesId)
    {
        $this->ensureSchema();
        $seriesId = (int) $seriesId;

        $series = $this->getSeriesById($seriesId);
        if (!$series) {
            return null;
        }

        $count = $this->getBooksCountBySeriesId($seriesId);
        $info = $this->getMissingNumbers($seriesId);

        return [
            'series' => $series,
            'books_count' => $count,
            'numbered_count' => count($info['positions']),
            'max_number' => $info['max'],
            'missing_numbers' => $info['missing'],
        ];
    }

    /**
     * Занятые целые позиции томов и пропуски в нумерации серии.
     *
     * @return array{positions:int[],missing:int[],max:int}
     */
    public function getMissingNumbers($seriesId)
    {
        $this->ensureSchema();
        $stmt = $this->pdo->prepare(
            'SELECT seq_number FROM book_series WHERE series_id = ? AND seq_number IS NOT NULL AND seq_number > 0'
        );
        $stmt->execute([(int) $seriesId]);

        $positions = [];
        foreach ($stmt->fetchAll(PDO::FETCH_COLUMN) as $n) {
            $positions[(int) floor((float) $n)] = true;
        }
        $positions = array_keys($positions);
        sort($positions);

        $missing = [];
        $max = empty($positions) ? 0 : max($positions);
        if (!empty($positions) && $max <= self::MAX_REASONABLE_VOLUME) {
            $present = array_flip($positions);
            for ($i = 1; $i <= $max; ++$i) {
                if (!isset($present[$i])) {
                    $missing[] = $i;
                }
            }
            // Слишком разрежённая нумерация (пропусков больше, чем книг) —
            // обычно это каталожные номера/годы, а не реальные тома. Не
            // показываем ни сводку, ни заглушки, чтобы не зашумлять выдачу.
            if (count($missing) > count($positions)) {
                $missing = [];
            }
        }

        return [
            'positions' => $positions,
            'missing' => $missing,
            'max' => $max,
        ];
    }

    /**
     * seq_number книги на глобальной позиции $index (0-based) в серии.
     * Нужно для интерливинга заглушек между страницами бесконечного скролла.
     *
     * @return float|int|null
     */
    public function getSeqAtOffset($seriesId, $index)
    {
        $this->ensureSchema();
        $index = (int) $index;
        if ($index < 0) {
            return null;
        }
        $stmt = $this->pdo->prepare(
            'SELECT seq_number FROM book_series WHERE series_id = ? '
            . 'ORDER BY (seq_number IS NULL) ASC, seq_number ASC, book_id ASC LIMIT 1 OFFSET ' . $index
        );
        $stmt->execute([(int) $seriesId]);
        $v = $stmt->fetchColumn();

        return (false === $v) ? null : $v;
    }

    /**
     * Разворачивает книги страницы в список элементов с вставленными
     * заглушками отсутствующих томов на их местах.
     *
     * Заглушка M вставляется непосредственно перед первой (в глобальном
     * порядке серии) книгой с seq_number > M — туда, где стоял бы том M.
     * Если эта книга на предыдущей странице, заглушку уже показали;
     * $prevSeq (seq_number последней книги предыдущей страницы) позволяет
     * это определить и не дублировать.
     *
     * @param array           $books           книги страницы (с полем series_seq)
     * @param int[]           $missingNumbers  отсортированные номера пропущенных томов
     * @param float|int|null  $prevSeq
     * @param int             $maxPlaceholders не разворачивать заглушки, если пропусков больше
     *
     * @return array<int,array{type:string,book?:array,num?:int}>
     */
    public function interleaveMissingVolumes(array $books, array $missingNumbers, $prevSeq = null, $maxPlaceholders = 30)
    {
        $items = [];
        if (empty($missingNumbers) || count($missingNumbers) > $maxPlaceholders) {
            foreach ($books as $b) {
                $items[] = ['type' => 'book', 'book' => $b];
            }

            return $items;
        }

        $prevSeq = (null === $prevSeq) ? null : (float) $prevSeq;
        $pending = array_values($missingNumbers);

        foreach ($books as $b) {
            $seq = (isset($b['series_seq']) && null !== $b['series_seq'] && (float) $b['series_seq'] > 0)
                ? (float) $b['series_seq']
                : null;
            if (null !== $seq) {
                foreach ($pending as $k => $m) {
                    if (null !== $prevSeq && $prevSeq >= $m) {
                        unset($pending[$k]); // уже показана на предыдущей странице
                        continue;
                    }
                    if ($m < $seq) {
                        $items[] = ['type' => 'gap', 'num' => (int) $m];
                        unset($pending[$k]);
                    } else {
                        break; // номера отсортированы по возрастанию
                    }
                }
            }
            $items[] = ['type' => 'book', 'book' => $b];
        }

        return $items;
    }

    /**
     * Соседние книги цикла (для «Следующая книга» в ридере).
     * Основная серия — та, у которой есть номер (иначе первая по имени).
     *
     * @return array{prev:?array, next:?array, series:?array}
     */
    public function getSeriesNeighbors($bookId)
    {
        $this->ensureSchema();
        $bookId = (int) $bookId;

        $seriesList = $this->getSeriesForBook($bookId);
        if (empty($seriesList)) {
            return ['prev' => null, 'next' => null, 'series' => null];
        }

        // Выбираем «основную» серию: с номером в приоритете.
        usort($seriesList, function ($a, $b) {
            $an = null !== $a['seq_number'] ? 0 : 1;
            $bn = null !== $b['seq_number'] ? 0 : 1;

            return $an !== $bn ? $an - $bn : strcmp($a['name'], $b['name']);
        });
        $primary = $seriesList[0];
        $sid = (int) $primary['id'];

        $stmt = $this->pdo->prepare(
            'SELECT bs.book_id FROM book_series bs '
            . 'WHERE bs.series_id = ? '
            . 'ORDER BY (bs.seq_number IS NULL) ASC, bs.seq_number ASC, bs.book_id ASC'
        );
        $stmt->execute([$sid]);
        $ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
        $ids = array_map('intval', $ids);

        $pos = array_search($bookId, $ids, true);
        if (false === $pos) {
            return ['prev' => null, 'next' => null, 'series' => $primary];
        }

        $prevId = $pos > 0 ? $ids[$pos - 1] : null;
        $nextId = $pos < count($ids) - 1 ? $ids[$pos + 1] : null;

        return [
            'prev' => null !== $prevId ? $this->getBookHeader($prevId) : null,
            'next' => null !== $nextId ? $this->getBookHeader($nextId) : null,
            'series' => $primary,
        ];
    }

    private function getBookHeader($bookId)
    {
        // file_type нужен, чтобы читалка показала формат следующей книги
        // (серия может быть кросс-форматной: fb2 -> epub -> pdf).
        $stmt = $this->pdo->prepare('SELECT id, title, author, series, series_number, file_type FROM books WHERE id = ?');
        $stmt->execute([(int) $bookId]);

        return $stmt->fetch(PDO::FETCH_ASSOC) ?: null;
    }

    // =====================================================================
    // Обложка серии
    // =====================================================================

    /**
     * ID книги, чья обложка представляет серию: явный override
     * (series.cover_book_id) либо первая книга серии.
     *
     * @return int|null
     */
    public function getCoverBookId($seriesId)
    {
        $this->ensureSchema();
        $seriesId = (int) $seriesId;
        if ($seriesId <= 0) {
            return null;
        }

        $stmt = $this->pdo->prepare('SELECT cover_book_id FROM series WHERE id = ?');
        $stmt->execute([$seriesId]);
        $cover = $stmt->fetchColumn();
        if (false !== $cover && null !== $cover && '' !== $cover && (int) $cover > 0) {
            return (int) $cover;
        }

        $stmt = $this->pdo->prepare(
            'SELECT book_id FROM book_series WHERE series_id = ? '
            . 'ORDER BY (seq_number IS NULL) ASC, seq_number ASC, book_id ASC LIMIT 1'
        );
        $stmt->execute([$seriesId]);
        $bid = $stmt->fetchColumn();

        return false === $bid ? null : (int) $bid;
    }

    /**
     * Задать книгу-обложку серии. $bookId=0/null — снять override
     * (тогда используется первая книга серии).
     */
    public function setCoverBook($seriesId, $bookId)
    {
        $this->ensureSchema();
        $seriesId = (int) $seriesId;
        $bookId = (int) $bookId;

        if ($seriesId <= 0 || !$this->getSeriesById($seriesId)) {
            throw new Exception('Series not found');
        }

        if ($bookId > 0) {
            $chk = $this->pdo->prepare('SELECT 1 FROM book_series WHERE series_id = ? AND book_id = ?');
            $chk->execute([$seriesId, $bookId]);
            if (!$chk->fetchColumn()) {
                throw new Exception('Book is not in this series');
            }
        }

        $stmt = $this->pdo->prepare('UPDATE series SET cover_book_id = ? WHERE id = ?');
        $stmt->execute([$bookId > 0 ? $bookId : null, $seriesId]);
        $this->flushCaches();

        return true;
    }

    // =====================================================================
    // Слияние (дедупликация) серий
    // =====================================================================

    /**
     * Перепривязать книги из $fromIds к $intoId и удалить дубли.
     *
     * @param int[] $fromIds
     *
     * @return array{moved:int, merged:int}
     */
    public function mergeSeries(array $fromIds, $intoId)
    {
        $this->ensureSchema();
        $intoId = (int) $intoId;

        if (!$this->getSeriesById($intoId)) {
            throw new Exception('Target series not found');
        }

        $moved = 0;
        $merged = 0;

        // Перенос атрибутов: если у цели нет описания/обложки, заимствуем
        // первое непустое значение из присоединяемых серий.
        $target = $this->getSeriesById($intoId);
        $newDescription = (string) ($target['description'] ?? '');
        $newCover = (int) ($target['cover_book_id'] ?? 0);

        $this->pdo->beginTransaction();
        try {
            foreach ($fromIds as $from) {
                $from = (int) $from;
                if ($from <= 0 || $from === $intoId) {
                    continue;
                }
                $src = $this->getSeriesById($from);
                if (!$src) {
                    continue;
                }

                // Алиас: старое нормализованное имя -> целевая серия, чтобы
                // последующий rebuild() не воссоздал слитую серию.
                $srcNorm = (string) ($src['normalized_name'] ?? '');
                if ('' !== $srcNorm) {
                    $al = $this->pdo->prepare(
                        'INSERT' . ('mysql' === $this->dbType ? ' IGNORE' : ' OR IGNORE')
                        . ' INTO series_aliases (normalized_name, series_id) VALUES (?, ?)'
                    );
                    $al->execute([$srcNorm, $intoId]);
                }

                // Переводим «висячие» алиасы, указывавшие на сливаемую серию,
                // на новую цель (цепочки A->B->C).
                $repoint = $this->pdo->prepare(
                    'UPDATE series_aliases SET series_id = ? WHERE series_id = ?'
                );
                $repoint->execute([$intoId, $from]);

                if ('' === $newDescription && !empty($src['description'])) {
                    $newDescription = (string) $src['description'];
                }
                if ($newCover <= 0 && !empty($src['cover_book_id'])) {
                    $newCover = (int) $src['cover_book_id'];
                }

                $ins = $this->pdo->prepare(
                    'INSERT' . ('mysql' === $this->dbType ? ' IGNORE' : ' OR IGNORE')
                    . ' INTO book_series (book_id, series_id, seq_number, seq_raw, source, created_at) '
                    . 'SELECT book_id, ?, seq_number, seq_raw, source, created_at FROM book_series WHERE series_id = ?'
                );
                $ins->execute([$intoId, $from]);
                $moved += $ins->rowCount();

                $del = $this->pdo->prepare('DELETE FROM book_series WHERE series_id = ?');
                $del->execute([$from]);

                $delS = $this->pdo->prepare('DELETE FROM series WHERE id = ?');
                $delS->execute([$from]);
                ++$merged;
            }

            $upd = $this->pdo->prepare('UPDATE series SET description = ?, cover_book_id = ? WHERE id = ?');
            $upd->execute([
                '' === $newDescription ? null : $newDescription,
                $newCover > 0 ? $newCover : null,
                $intoId,
            ]);

            $this->pdo->commit();
        } catch (Throwable $e) {
            $this->pdo->rollBack();
            throw $e;
        }

        $this->flushCaches();

        return ['moved' => $moved, 'merged' => $merged];
    }

    // =====================================================================
    // Внутреннее
    // =====================================================================

    /**
     * Карта нормализованное_имя => id для набора имён (для группировки в каталоге).
     *
     * @param string[] $normalizedNames
     *
     * @return array<string,int>
     */
    public function getSeriesIdMap(array $normalizedNames)
    {
        $this->ensureSchema();
        $normalizedNames = array_values(array_unique(array_filter(
            array_map('strval', $normalizedNames),
            static function ($v) {
                return '' !== $v;
            }
        )));
        if (empty($normalizedNames)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($normalizedNames), '?'));
        $stmt = $this->pdo->prepare("SELECT id, normalized_name FROM series WHERE normalized_name IN ($placeholders)");
        $stmt->execute($normalizedNames);

        $map = [];
        foreach ($stmt->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $map[$r['normalized_name']] = (int) $r['id'];
        }

        return $map;
    }

    private function getSeriesIdByNormalized($norm)
    {
        $stmt = $this->pdo->prepare('SELECT id FROM series WHERE normalized_name = ? LIMIT 1');
        $stmt->execute([$norm]);
        $id = $stmt->fetchColumn();
        if (false !== $id) {
            return (int) $id;
        }

        // Алиас после слияния: rebuild не должен «воскрешать» слитые серии.
        try {
            $stmt = $this->pdo->prepare('SELECT series_id FROM series_aliases WHERE normalized_name = ? LIMIT 1');
            $stmt->execute([$norm]);
            $aid = $stmt->fetchColumn();
            if (false !== $aid && null !== $aid) {
                return (int) $aid;
            }
        } catch (PDOException $e) {
            // Таблицы ещё нет (старая БД) — игнорируем.
        }

        return null;
    }

    private function insertSeries($name, $norm)
    {
        $sql = 'INSERT' . ('mysql' === $this->dbType ? ' IGNORE' : ' OR IGNORE')
             . ' INTO series (name, normalized_name) VALUES (?, ?)';
        $stmt = $this->pdo->prepare($sql);
        $stmt->execute([$name, $norm]);

        $id = $this->pdo->lastInsertId();
        if (!$id) {
            // Гонка/конфликт: перечитываем.
            $id = $this->getSeriesIdByNormalized($norm);
        }

        return (int) $id;
    }

    private function flushCaches()
    {
        if (class_exists('Cache')) {
            if (method_exists('Cache', 'invalidateByType')) {
                Cache::invalidateByType('opds_feeds');
                Cache::invalidateByType('statistics');
            } elseif (method_exists('Cache', 'clear')) {
                Cache::clear();
            }
        }
    }
}
