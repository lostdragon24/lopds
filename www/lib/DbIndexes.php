<?php

// lib/DbIndexes.php
//
// Единый реестр индексов БД (единственный PHP-источник истины).
//
// Имена и состав индексов совпадают с C-сканером — scanner/database.c
// (SQLite) и scanner/database_mysql.c (MySQL) — и с тем, что уже есть на
// проде. Благодаря этому скрипты ремонта (cron/add_performance_indexes.php,
// cron/optimize_tables.php) не создают дубликатов на БД, проиндексированной
// сканером, и чинят БД, созданные без него (например, PHP-инсталлятором).
//
// Ключ массива — имя индекса, значение — SQL-фрагмент со столбцами.
// Для MySQL у VARCHAR-столбцов указывается префикс (author(100) и т.п.),
// поэтому наборы для SQLite и MySQL задаются раздельно.

class DbIndexes
{
    /**
     * Индексы таблицы books.
     *
     * @param string $dbType 'sqlite' | 'mysql'
     *
     * @return array<string,string> имя индекса => столбцы
     */
    public static function books($dbType)
    {
        if ('mysql' === $dbType) {
            return [
                'idx_author' => 'author(100)',
                'idx_title' => 'title(100)',
                'idx_genre' => 'genre(50)',
                'idx_series' => 'series(100)',
                'idx_added_date' => 'added_date',
                'idx_file_type' => 'file_type',
                'idx_year' => 'year',
                'idx_genre_added' => 'genre(50), added_date, id',
                'idx_language_added' => 'language, added_date, id',
                'idx_file_type_added' => 'file_type, added_date, id',
                'idx_year_added' => 'year, added_date, id',
            ];
        }

        return [
            'idx_books_file_hash' => 'file_hash',
            'idx_books_file_path' => 'file_path',
            'idx_books_archive_path' => 'archive_path',
            'idx_books_title' => 'title',
            'idx_books_author' => 'author',
            'idx_books_genre' => 'genre',
            'idx_books_series' => 'series',
            'idx_books_year' => 'year',
            'idx_books_language' => 'language',
            'idx_books_publisher' => 'publisher',
            'idx_books_added_date' => 'added_date',
            'idx_books_file_type' => 'file_type',
            'idx_books_genre_added' => 'genre, added_date, id',
            'idx_books_language_added' => 'language, added_date, id',
            'idx_books_file_type_added' => 'file_type, added_date, id',
            'idx_books_year_added' => 'year, added_date, id',
        ];
    }

    /**
     * Индексы таблицы book_ratings.
     *
     * @return array<string,string>
     */
    public static function bookRatings($dbType)
    {
        if ('mysql' === $dbType) {
            return [
                'idx_book_rating_book' => 'book_id',
                'idx_book_rating_user' => 'user_ip',
                'idx_book_rating_composite' => 'book_id, rating',
            ];
        }

        return [
            'idx_book_ratings_book_id' => 'book_id',
            'idx_book_ratings_user_ip' => 'user_ip',
            'idx_book_ratings_composite' => 'book_id, rating',
        ];
    }

    /**
     * Индексы таблицы book_favorites.
     *
     * @return array<string,string>
     */
    public static function bookFavorites($dbType)
    {
        if ('mysql' === $dbType) {
            return [
                'idx_favorite_book' => 'book_id',
                'idx_favorite_user' => 'user_ip',
                'idx_favorite_composite' => 'book_id, user_ip',
            ];
        }

        return [
            'idx_book_favorites_book_id' => 'book_id',
            'idx_book_favorites_user_ip' => 'user_ip',
            'idx_book_favorites_composite' => 'book_id, user_ip',
        ];
    }

    /**
     * Все индексы реестра.
     *
     * @return array<string,array<string,string>> таблица => [имя => столбцы]
     */
    public static function all($dbType)
    {
        return [
            'books' => self::books($dbType),
            'book_ratings' => self::bookRatings($dbType),
            'book_favorites' => self::bookFavorites($dbType),
        ];
    }

    /**
     * Готовые инструкции CREATE INDEX для указанного типа БД.
     *
     * SQLite получает IF NOT EXISTS (идемпотентно), MySQL — без него,
     * потому что существование индекса там проверяется через SHOW INDEX.
     *
     * @return array<int,array{name:string,table:string,columns:string,sql:string}>
     */
    public static function createStatements($dbType)
    {
        $out = [];
        foreach (self::all($dbType) as $table => $indexes) {
            foreach ($indexes as $name => $columns) {
                $sql = ('sqlite' === $dbType)
                    ? "CREATE INDEX IF NOT EXISTS {$name} ON {$table}({$columns})"
                    : "CREATE INDEX {$name} ON {$table} ({$columns})";
                $out[] = [
                    'name' => $name,
                    'table' => $table,
                    'columns' => $columns,
                    'sql' => $sql,
                ];
            }
        }

        return $out;
    }

    /**
     * Устаревшие имена индексов, оставшиеся от прежних версий инсталлятора и
     * скриптов. Указывают на те же столбцы, что и канонические, поэтому их
     * нужно удалить, иначе рядом появляются дубликаты. Актуально для MySQL.
     *
     * @return array<string,string> имя индекса => таблица
     */
    public static function legacyIndexes($dbType)
    {
        if ('mysql' !== $dbType) {
            return [];
        }

        return [
            // Прежние имена индексов рейтингов/избранного из install-скрипта
            // (канонические — idx_book_rating_* / idx_favorite_*).
            'idx_ratings_book' => 'book_ratings',
            'idx_ratings_user' => 'book_ratings',
            'idx_favorites_book' => 'book_favorites',
            'idx_favorites_user' => 'book_favorites',
            // «Счётчиковые» индексы books дублируют idx_author/genre/series
            // по тем же столбцам, а idx_author_added не используется.
            'idx_author_count' => 'books',
            'idx_genre_count' => 'books',
            'idx_series_count' => 'books',
            'idx_author_added' => 'books',
        ];
    }
}
