<?php

// lib/DbSchema.php
//
// Единый реестр DDL «прикладных» таблиц (серии + умные полки).
// Единственный PHP-источник истины: его используют
//   • lib/SeriesManager.php        (серии),
//   • lib/SmartShelves.php         (умные полки),
//   • install/includes/database.php (первичная установка).
//
// Те же таблицы создаёт и C-сканер — scanner/database.c (SQLite) и
// scanner/database_mysql.c (MySQL). Имена таблиц, столбцов и индексов
// совпадают, поэтому БД, поднятая сканером или инсталлятором, одинакова.
// При изменении схемы правьте все три места: этот файл и оба файла сканера.
//
// По образцу lib/DbIndexes.php (реестр индексов): таблицы сгруппированы по
// «модулям» (series / shelves), у каждого — DDL для SQLite и MySQL. Для
// MySQL индексы объявлены прямо в CREATE TABLE, поэтому *Indexes('mysql')
// пусты; для SQLite индексы создаются отдельными инструкциями (IF NOT EXISTS).

class DbSchema
{
    /**
     * DDL таблиц модуля «серии» (SQLite).
     *
     * @return array<string,string> имя таблицы => CREATE TABLE
     */
    private static function sqliteSeriesTables()
    {
        return [
            'series' => "CREATE TABLE IF NOT EXISTS series (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                name TEXT NOT NULL,
                normalized_name VARCHAR(191) NOT NULL UNIQUE,
                description TEXT,
                cover_book_id INTEGER,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )",
            'book_series' => "CREATE TABLE IF NOT EXISTS book_series (
                book_id INTEGER NOT NULL,
                series_id INTEGER NOT NULL,
                seq_number REAL,
                seq_raw TEXT,
                source VARCHAR(16) DEFAULT 'scanner',
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (book_id, series_id)
            )",
            // Алиасы: старое нормализованное имя -> целевая серия (устойчивость
            // merge к последующему rebuild).
            'series_aliases' => "CREATE TABLE IF NOT EXISTS series_aliases (
                normalized_name VARCHAR(191) NOT NULL PRIMARY KEY,
                series_id INTEGER NOT NULL,
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )",
        ];
    }

    /**
     * DDL таблиц модуля «серии» (MySQL).
     *
     * @return array<string,string>
     */
    private static function mysqlSeriesTables()
    {
        return [
            'series' => "CREATE TABLE IF NOT EXISTS series (
                id INT AUTO_INCREMENT PRIMARY KEY,
                name VARCHAR(255) NOT NULL,
                normalized_name VARCHAR(191) NOT NULL,
                description TEXT,
                cover_book_id INT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                UNIQUE KEY uq_series_norm (normalized_name)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'book_series' => "CREATE TABLE IF NOT EXISTS book_series (
                book_id INT NOT NULL,
                series_id INT NOT NULL,
                seq_number DOUBLE,
                seq_raw VARCHAR(64),
                source VARCHAR(16) DEFAULT 'scanner',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (book_id, series_id),
                KEY idx_book_series_series (series_id, seq_number),
                KEY idx_book_series_book (book_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'series_aliases' => "CREATE TABLE IF NOT EXISTS series_aliases (
                normalized_name VARCHAR(191) NOT NULL,
                series_id INT NOT NULL,
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (normalized_name),
                KEY idx_series_aliases_target (series_id)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    /**
     * DDL таблиц модуля «умные полки» (SQLite).
     *
     * @return array<string,string>
     */
    private static function sqliteShelvesTables()
    {
        return [
            'smart_shelves' => "CREATE TABLE IF NOT EXISTS smart_shelves (
                id INTEGER PRIMARY KEY AUTOINCREMENT,
                title TEXT NOT NULL,
                rules_json TEXT NOT NULL,
                sort_by VARCHAR(32) NOT NULL DEFAULT 'new',
                show_on_home INTEGER NOT NULL DEFAULT 1,
                user_fingerprint VARCHAR(64) NOT NULL DEFAULT '',
                user_ip VARCHAR(45) NOT NULL DEFAULT '',
                created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )",
            'smart_shelf_prefs' => "CREATE TABLE IF NOT EXISTS smart_shelf_prefs (
                user_fingerprint VARCHAR(64) PRIMARY KEY,
                home_ids TEXT NOT NULL DEFAULT '',
                updated_at DATETIME DEFAULT CURRENT_TIMESTAMP
            )",
        ];
    }

    /**
     * DDL таблиц модуля «умные полки» (MySQL).
     *
     * @return array<string,string>
     */
    private static function mysqlShelvesTables()
    {
        return [
            'smart_shelves' => "CREATE TABLE IF NOT EXISTS smart_shelves (
                id INT AUTO_INCREMENT PRIMARY KEY,
                title VARCHAR(255) NOT NULL,
                rules_json LONGTEXT NOT NULL,
                sort_by VARCHAR(32) NOT NULL DEFAULT 'new',
                show_on_home TINYINT(1) NOT NULL DEFAULT 1,
                user_fingerprint VARCHAR(64) NOT NULL DEFAULT '',
                user_ip VARCHAR(45) NOT NULL DEFAULT '',
                created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                INDEX idx_shelves_owner (user_fingerprint),
                INDEX idx_shelves_home (show_on_home)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
            'smart_shelf_prefs' => "CREATE TABLE IF NOT EXISTS smart_shelf_prefs (
                user_fingerprint VARCHAR(64) NOT NULL PRIMARY KEY,
                home_ids LONGTEXT NOT NULL,
                updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        ];
    }

    /**
     * Отдельные CREATE INDEX для SQLite (в MySQL индексы внутри CREATE TABLE).
     *
     * @return array<string,string> имя индекса => CREATE INDEX
     */
    private static function sqliteIndexes()
    {
        return [
            'idx_book_series_series' => 'CREATE INDEX IF NOT EXISTS idx_book_series_series ON book_series(series_id, seq_number)',
            'idx_book_series_book' => 'CREATE INDEX IF NOT EXISTS idx_book_series_book ON book_series(book_id)',
            'idx_series_aliases_target' => 'CREATE INDEX IF NOT EXISTS idx_series_aliases_target ON series_aliases(series_id)',
            'idx_shelves_owner' => 'CREATE INDEX IF NOT EXISTS idx_shelves_owner ON smart_shelves(user_fingerprint)',
            'idx_shelves_home' => 'CREATE INDEX IF NOT EXISTS idx_shelves_home ON smart_shelves(show_on_home)',
        ];
    }

    /**
     * Все таблицы модуля «серии»: имя => DDL.
     *
     * @return array<string,string>
     */
    public static function seriesTables($dbType)
    {
        return 'mysql' === $dbType ? self::mysqlSeriesTables() : self::sqliteSeriesTables();
    }

    /**
     * Все таблицы модуля «умные полки»: имя => DDL.
     *
     * @return array<string,string>
     */
    public static function shelvesTables($dbType)
    {
        return 'mysql' === $dbType ? self::mysqlShelvesTables() : self::sqliteShelvesTables();
    }

    /**
     * Все прикладные таблицы (серии + полки): имя => DDL.
     *
     * @return array<string,string>
     */
    public static function tables($dbType)
    {
        return array_merge(self::seriesTables($dbType), self::shelvesTables($dbType));
    }

    /**
     * Индексы таблиц «серии» (SQLite; для MySQL — пусто).
     *
     * @return array<int,string>
     */
    public static function seriesIndexes($dbType)
    {
        if ('mysql' === $dbType) {
            return [];
        }
        $idx = self::sqliteIndexes();

        return [
            $idx['idx_book_series_series'],
            $idx['idx_book_series_book'],
            $idx['idx_series_aliases_target'],
        ];
    }

    /**
     * Индексы таблиц «умные полки» (SQLite; для MySQL — пусто).
     *
     * @return array<int,string>
     */
    public static function shelvesIndexes($dbType)
    {
        if ('mysql' === $dbType) {
            return [];
        }
        $idx = self::sqliteIndexes();

        return [
            $idx['idx_shelves_owner'],
            $idx['idx_shelves_home'],
        ];
    }

    /**
     * Инструкции модуля «серии»: сначала CREATE TABLE, затем CREATE INDEX.
     *
     * @return array<int,string>
     */
    public static function seriesStatements($dbType)
    {
        return array_merge(array_values(self::seriesTables($dbType)), self::seriesIndexes($dbType));
    }

    /**
     * Инструкции модуля «умные полки»: CREATE TABLE, затем CREATE INDEX.
     *
     * @return array<int,string>
     */
    public static function shelvesStatements($dbType)
    {
        return array_merge(array_values(self::shelvesTables($dbType)), self::shelvesIndexes($dbType));
    }

    /**
     * Все прикладные инструкции (серии + полки).
     *
     * @return array<int,string>
     */
    public static function statements($dbType)
    {
        return array_merge(
            array_values(self::tables($dbType)),
            self::seriesIndexes($dbType),
            self::shelvesIndexes($dbType)
        );
    }
}
