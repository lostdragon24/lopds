<?php

// admin/SeriesDeduplicator.php

require_once __DIR__ . '/../lib/SeriesManager.php';

/**
 * Поиск похожих серий и подготовка их к объединению.
 *
 * В отличие от AuthorDeduplicator (фамилии/инициалы), для серий
 * используется упрощённая модель: нормализованное «ядро» названия,
 * набор значимых токенов, расстояние Левенштейна и вхождение токенов.
 *
 * Сравнение ограничено блокировкой по первому значимому токену, чтобы
 * не выполнять O(n^2) по всей базе (45k+ серий).
 *
 * Модуль только предлагает группы — объединение выполняет
 * SeriesManager::mergeSeries() по подтверждению администратора.
 */
class SeriesDeduplicator
{
    /** @var Database */
    private $db;
    /** @var SeriesManager */
    private $series;
    /** @var bool был ли прерван перебор пар по лимиту времени */
    private $truncated = false;

    /** Служебные слова, не влияющие на схожесть названий. */
    private static $stopWords = [
        'цикл', 'серия', 'сериал', 'трилогия', 'эпопея', 'межавторский', 'авторский',
        'книга', 'книги', 'сборник', 'том', 'тома', 'часть', 'фанфикшен', 'фанфик', 'фанфики',
        'series', 'cycle', 'the', 'of', 'a', 'an', 'and', 'or',
        'и', 'в', 'на', 'с', 'по', 'из', 'от', 'для',
    ];

    public function __construct()
    {
        $this->db = Database::getInstance();
        $this->series = new SeriesManager();
    }

    public function getSeriesManager()
    {
        return $this->series;
    }

    /** Был ли перебор пар прерван по лимиту времени (результат неполный). */
    public function wasTruncated()
    {
        return $this->truncated;
    }

    public function getStats()
    {
        $pdo = $this->db->getConnection();

        return [
            'total' => $this->series->getSeriesCount(),
            'links' => (int) $pdo->query('SELECT COUNT(*) FROM book_series')->fetchColumn(),
        ];
    }

    /**
     * Найти группы похожих серий.
     *
     * @param float $threshold порог схожести 0..1
     * @param int   $maxGroups ограничить число групп в ответе
     * @param int   $maxBlock  максимум серий в блоке сравнения
     *
     * @return array список групп
     */
    public function findSimilarGroups($threshold = 0.8, $maxGroups = 50, $maxBlock = 300, $timeLimit = 25)
    {
        $this->series->ensureSchema();
        $threshold = max(0.5, min(0.99, (float) $threshold));

        $this->truncated = false;
        $deadline = microtime(true) + max(3, (int) $timeLimit);
        $rows = $this->loadSeries();

        // --- Предвычисление ядра/токенов/длины ---
        $blocks = [];
        $byId = [];
        foreach ($rows as $r) {
            $core = $this->core($r['name']);
            $tokens = $this->tokens($core);
            $tset = [];
            foreach ($tokens as $t) {
                $tset[$t] = true;
            }
            $r['_core'] = $core;
            $r['_tokens'] = $tokens;
            $r['_tset'] = $tset;
            $r['_tcount'] = count($tset);
            $r['_clen'] = mb_strlen($core, 'UTF-8');
            $byId[(int) $r['id']] = $r;
            $first = $tokens[0] ?? '';
            if ('' === $first) {
                continue;
            }
            $blocks[$first][] = $r;
        }

        // --- Попарное сравнение внутри блоков ---
        // Порядок блоков: сначала небольшие (обычно самые точные совпадения),
        // затем крупные. Так при срабатывании лимита времени мы не теряем
        // очевидные дубликаты из начала курса.
        uasort($blocks, static function ($a, $b) {
            return count($a) <=> count($b);
        });

        $pairs = [];
        $checked = 0;
        foreach ($blocks as $list) {
            if (count($list) < 2) {
                continue;
            }
            if ($this->truncated) {
                break;
            }

            if (count($list) > $maxBlock) {
                // Слишком большой блок — дробим по второму токену.
                $sub = [];
                foreach ($list as $r) {
                    $sub[$r['_tokens'][1] ?? ''][] = $r;
                }
            } else {
                $sub = [$list];
            }

            foreach ($sub as $group) {
                $m = count($group);
                if ($m < 2 || $m > $maxBlock) {
                    continue; // патологический блок пропускаем
                }
                for ($i = 0; $i < $m; ++$i) {
                    for ($j = $i + 1; $j < $m; ++$j) {
                        if ((++$checked & 4095) === 0 && microtime(true) > $deadline) {
                            $this->truncated = true;
                            break 3;
                        }
                        $sim = $this->similarity($group[$i], $group[$j], $threshold);
                        if ($sim >= $threshold) {
                            $pairs[] = [(int) $group[$i]['id'], (int) $group[$j]['id'], $sim];
                        }
                    }
                }
            }
        }

        // --- Union-Find по парам ---
        $uf = new SeriesUnionFind();
        foreach ($pairs as $p) {
            $uf->union($p[0], $p[1]);
        }
        $components = $uf->getComponents();

        $groups = [];
        foreach ($components as $comp) {
            if (count($comp) < 2) {
                continue;
            }

            // Главная — с наибольшим числом книг (при равенстве — короче название).
            usort($comp, function ($a, $b) use ($byId) {
                $ba = (int) $byId[$a]['books'];
                $bb = (int) $byId[$b]['books'];
                if ($ba !== $bb) {
                    return $bb - $ba;
                }

                return mb_strlen((string) $byId[$a]['name'], 'UTF-8') <=> mb_strlen((string) $byId[$b]['name'], 'UTF-8');
            });

            $mainId = (int) $comp[0];
            $members = [];
            $totalBooks = 0;
            $minSim = 1.0;
            foreach ($comp as $id) {
                $id = (int) $id;
                $sim = 1.0;
                if ($id !== $mainId) {
                    $sim = $this->similarity($byId[$mainId], $byId[$id], $threshold);
                    $minSim = min($minSim, $sim);
                }
                $members[] = [
                    'id' => $id,
                    'name' => $byId[$id]['name'],
                    'books' => (int) $byId[$id]['books'],
                    'similarity' => round($sim, 3),
                ];
                $totalBooks += (int) $byId[$id]['books'];
            }

            $groups[] = [
                'main' => [
                    'id' => $mainId,
                    'name' => $byId[$mainId]['name'],
                    'books' => (int) $byId[$mainId]['books'],
                ],
                'others' => array_values(array_filter($members, static function ($x) use ($mainId) {
                    return $x['id'] !== $mainId;
                })),
                'members' => $members,
                'total_books' => $totalBooks,
                'min_similarity' => round($minSim, 3),
                'size' => count($members),
            ];
        }

        usort($groups, static function ($a, $b) {
            return $b['total_books'] <=> $a['total_books'];
        });

        return array_slice($groups, 0, $maxGroups);
    }

    /**
     * Объединить группу: книги участников переходят в основную серию.
     *
     * @param int[] $ids
     *
     * @return array{moved:int, merged:int}
     */
    public function mergeGroup($mainId, array $ids)
    {
        $mainId = (int) $mainId;
        $sources = array_values(array_filter(array_map('intval', $ids), static function ($v) use ($mainId) {
            return $v > 0 && $v !== $mainId;
        }));

        return $this->series->mergeSeries($sources, $mainId);
    }

    // =====================================================================
    // Схожесть названий
    // =====================================================================

    /**
     * Нормализованное «ядро»: нижний регистр, ё-е, знаки - пробелы.
     */
    public function core($name)
    {
        $s = (string) $name;
        $s = function_exists('mb_strtolower') ? mb_strtolower($s, 'UTF-8') : strtolower($s);
        $s = str_replace(['ё', "\xC2\xA0", "\xE2\x80\x8B"], ['е', ' ', ''], $s);
        $s = preg_replace('/[\p{P}\p{S}]+/u', ' ', $s);
        $s = preg_replace('/\s+/u', ' ', $s);

        return trim((string) $s);
    }

    /**
     * Значимые токены ядра (без служебных слов), в исходном порядке.
     *
     * @return string[]
     */
    public function tokens($core)
    {
        $parts = explode(' ', (string) $core);
        $out = [];
        foreach ($parts as $p) {
            $p = trim($p);
            if ('' === $p) {
                continue;
            }
            if (in_array($p, self::$stopWords, true)) {
                continue;
            }
            $out[] = $p;
        }

        return $out;
    }

    /**
     * Достроить предвычисленные поля (_core/_tokens/_tset/_tcount/_clen),
     * если запись пришла без них. Стоит O(длины названия), вызывается лишь
     * для «сырых» записей — штатный путь уже содержит готовые поля.
     */
    private function enrich(array $r)
    {
        if (isset($r['_core'], $r['_tset'], $r['_clen'], $r['_tcount'])) {
            return $r;
        }

        $core = $this->core($r['name'] ?? '');
        $tokens = $this->tokens($core);
        $tset = [];
        foreach ($tokens as $t) {
            $tset[$t] = true;
        }
        $r['_core'] = $core;
        $r['_tokens'] = $tokens;
        $r['_tset'] = $tset;
        $r['_tcount'] = count($tset);
        $r['_clen'] = mb_strlen($core, 'UTF-8');

        return $r;
    }

    /**
     * Схожесть двух серий (0..1) с ранним отсевом.
     *
     * Порядок (от дешёвого к дорогому):
     *  1. грубый отсев по длине ядра и числу токенов;
     *  2. Jaccard/вхождение по токенам;
     *  3. Левенштейн — только если длина ядра позволяет достичь порога.
     */
    private function similarity(array $a, array $b, $threshold = 0.8)
    {
        $a = $this->enrich($a);
        $b = $this->enrich($b);

        $ca = $a['_core'];
        $cb = $b['_core'];
        if ('' === $ca || '' === $cb) {
            return 0.0;
        }
        if ($ca === $cb) {
            return 1.0;
        }

        $la = (int) $a['_clen'];
        $lb = (int) $b['_clen'];
        $maxLen = max($la, $lb);
        $charRatio = $maxLen > 0 ? min($la, $lb) / $maxLen : 0.0;

        $ta = (int) $a['_tcount'];
        $tb = (int) $b['_tcount'];
        $tokenRatio = ($ta > 0 && $tb > 0) ? min($ta, $tb) / max($ta, $tb) : 0.0;

        // Ни один компонент не может достичь порога.
        if ($charRatio < $threshold && $tokenRatio < $threshold) {
            return 0.0;
        }

        // Пересечение токенов (по меньшему множеству).
        $sa = $a['_tset'];
        $sb = $b['_tset'];
        if (count($sa) > count($sb)) {
            [$sa, $sb] = [$sb, $sa];
        }
        $inter = 0;
        foreach ($sa as $t => $_) {
            if (isset($sb[$t])) {
                ++$inter;
            }
        }
        $union = $ta + $tb - $inter;
        $jaccard = $union > 0 ? $inter / $union : 0.0;
        $contain = ($inter > 0 && $inter === min($ta, $tb)) ? $inter / max($ta, $tb) : 0.0;

        $best = max($jaccard, $contain);
        if ($best >= $threshold) {
            return $best;
        }

        // Левенштейн может лишь добавить до charRatio.
        if ($charRatio < $threshold) {
            return $best;
        }

        $maxDist = (int) floor($maxLen * (1 - $threshold)) + 1;
        $lev = $this->levenshteinUtf8($ca, $cb, $maxDist);
        $levRatio = null === $lev ? 0.0 : (1 - $lev / $maxLen);

        return max($best, $levRatio);
    }

    /**
     * Левенштейн для UTF-8. Возвращает null, если расстояние > $maxDist.
     */
    private function levenshteinUtf8($s1, $s2, $maxDist = 255)
    {
        $a = preg_split('//u', $s1, -1, PREG_SPLIT_NO_EMPTY);
        $b = preg_split('//u', $s2, -1, PREG_SPLIT_NO_EMPTY);
        if (false === $a || false === $b) {
            return null;
        }

        $lenA = count($a);
        $lenB = count($b);
        if (abs($lenA - $lenB) > $maxDist) {
            return null;
        }
        if (0 === $lenA) {
            return $lenB;
        }
        if (0 === $lenB) {
            return $lenA;
        }

        $prev = range(0, $lenB);
        for ($i = 1; $i <= $lenA; ++$i) {
            $cur = [$i];
            $rowMin = $i;
            for ($j = 1; $j <= $lenB; ++$j) {
                $cost = ($a[$i - 1] === $b[$j - 1]) ? 0 : 1;
                $val = min(
                    $prev[$j] + 1,
                    $cur[$j - 1] + 1,
                    $prev[$j - 1] + $cost
                );
                $cur[$j] = $val;
                if ($val < $rowMin) {
                    $rowMin = $val;
                }
            }
            if ($rowMin > $maxDist) {
                return null;
            }
            $prev = $cur;
        }

        return $prev[$lenB] > $maxDist ? null : $prev[$lenB];
    }

    private function loadSeries()
    {
        $sql = 'SELECT s.id, s.name, COUNT(bs.book_id) AS books '
             . 'FROM series s LEFT JOIN book_series bs ON bs.series_id = s.id '
             . 'GROUP BY s.id, s.name';

        return $this->db->getConnection()->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    }
}

if (!class_exists('SeriesUnionFind')) {
    class SeriesUnionFind
    {
        private $parent = [];
        private $rank = [];

        public function find($x)
        {
            if (!isset($this->parent[$x])) {
                $this->parent[$x] = $x;
                $this->rank[$x] = 0;
            }
            if ($this->parent[$x] !== $x) {
                $this->parent[$x] = $this->find($this->parent[$x]);
            }

            return $this->parent[$x];
        }

        public function union($x, $y)
        {
            $px = $this->find($x);
            $py = $this->find($y);
            if ($px === $py) {
                return;
            }
            if ($this->rank[$px] < $this->rank[$py]) {
                $this->parent[$px] = $py;
            } elseif ($this->rank[$px] > $this->rank[$py]) {
                $this->parent[$py] = $px;
            } else {
                $this->parent[$py] = $px;
                ++$this->rank[$px];
            }
        }

        public function getComponents()
        {
            $components = [];
            foreach ($this->parent as $node => $parent) {
                $root = $this->find($node);
                $components[$root][] = $node;
            }

            return array_values($components);
        }
    }
}
