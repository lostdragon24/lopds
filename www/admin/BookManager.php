<?php

// admin/BookManager.php

class BookManager
{
    private $db;

    public function __construct($db)
    {
        $this->db = $db;
    }

    /**
     * Получить список книг с фильтрацией.
     */
    public function getBooks($page = 1, $perPage = 100, $filters = [])
    {
        $offset = ($page - 1) * $perPage;

        $sql = 'SELECT b.*, 
                       COALESCE(r.avg_rating, 0) as avg_rating,
                       COALESCE(r.votes, 0) as votes
                FROM books b
                LEFT JOIN (
                    SELECT book_id, AVG(rating) as avg_rating, COUNT(*) as votes
                    FROM book_ratings
                    GROUP BY book_id
                ) r ON b.id = r.book_id
                WHERE 1=1';

        $params = [];

        // Поиск по тексту
        if (!empty($filters['search'])) {
            $sql .= ' AND (b.title LIKE ? OR b.author LIKE ? OR b.series LIKE ?)';
            $searchTerm = "%{$filters['search']}%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        // Фильтр по жанру
        if (!empty($filters['genre'])) {
            $sql .= ' AND b.genre = ?';
            $params[] = $filters['genre'];
        }

        // Фильтр по формату
        if (!empty($filters['file_type'])) {
            $sql .= ' AND b.file_type = ?';
            $params[] = $filters['file_type'];
        }

        // Фильтр по автору
        if (!empty($filters['author'])) {
            $sql .= ' AND b.author LIKE ?';
            $params[] = "%{$filters['author']}%";
        }

        // Фильтр по году
        if (!empty($filters['year'])) {
            $sql .= ' AND b.year = ?';
            $params[] = $filters['year'];
        }

        // Фильтр по наличию в архиве
        if (isset($filters['in_archive']) && '' !== $filters['in_archive']) {
            if ('yes' === $filters['in_archive']) {
                $sql .= ' AND b.archive_path IS NOT NULL';
            } else {
                $sql .= ' AND b.archive_path IS NULL';
            }
        }

        // Сортировка
        $orderBy = $filters['order_by'] ?? 'added_date';
        $orderDir = $filters['order_dir'] ?? 'DESC';

        // Безопасные значения для сортировки
        $allowedOrder = ['id', 'title', 'author', 'year', 'added_date', 'avg_rating', 'votes'];
        if (!in_array($orderBy, $allowedOrder)) {
            $orderBy = 'added_date';
        }
        $orderDir = 'ASC' === strtoupper($orderDir) ? 'ASC' : 'DESC';

        $sql .= " ORDER BY $orderBy $orderDir LIMIT ? OFFSET ?";
        $params[] = $perPage;
        $params[] = $offset;

        $stmt = $this->db->getConnection()->prepare($sql);
        $stmt->execute($params);

        return $stmt->fetchAll();
    }

    /**
     * Получить общее количество книг с учётом фильтров.
     */
    public function getTotalBooks($filters = [])
    {
        $sql = 'SELECT COUNT(*) as count FROM books b WHERE 1=1';
        $params = [];

        if (!empty($filters['search'])) {
            $sql .= ' AND (b.title LIKE ? OR b.author LIKE ? OR b.series LIKE ?)';
            $searchTerm = "%{$filters['search']}%";
            $params[] = $searchTerm;
            $params[] = $searchTerm;
            $params[] = $searchTerm;
        }

        if (!empty($filters['genre'])) {
            $sql .= ' AND b.genre = ?';
            $params[] = $filters['genre'];
        }

        if (!empty($filters['file_type'])) {
            $sql .= ' AND b.file_type = ?';
            $params[] = $filters['file_type'];
        }

        if (!empty($filters['author'])) {
            $sql .= ' AND b.author LIKE ?';
            $params[] = "%{$filters['author']}%";
        }

        if (!empty($filters['year'])) {
            $sql .= ' AND b.year = ?';
            $params[] = $filters['year'];
        }

        if (isset($filters['in_archive']) && '' !== $filters['in_archive']) {
            if ('yes' === $filters['in_archive']) {
                $sql .= ' AND b.archive_path IS NOT NULL';
            } else {
                $sql .= ' AND b.archive_path IS NULL';
            }
        }

        $stmt = $this->db->getConnection()->prepare($sql);
        $stmt->execute($params);
        $result = $stmt->fetch();

        return $result['count'] ?? 0;
    }

    /**
     * Получить книгу по ID.
     */
    public function getBook($id)
    {
        $stmt = $this->db->getConnection()->prepare(
            'SELECT b.*, 
                    COALESCE(r.avg_rating, 0) as avg_rating,
                    COALESCE(r.votes, 0) as votes
             FROM books b
             LEFT JOIN (
                 SELECT book_id, AVG(rating) as avg_rating, COUNT(*) as votes
                 FROM book_ratings
                 GROUP BY book_id
             ) r ON b.id = r.book_id
             WHERE b.id = ?',
        );
        $stmt->execute([$id]);

        return $stmt->fetch();
    }

    /**
     * Сохранить книгу (добавить или обновить).
     */
    public function saveBook($data, $file = null)
    {
        $id = $data['id'] ?? null;

        // Валидация. Для ZIP-архива название может быть извлечено из файла книги,
        // поэтому пустой title допускаем до обработки архива.
        if (empty($data['title'])) {
            $isArchiveUpload = false;
            if (!$id && $file && UPLOAD_ERR_OK === ($file['error'] ?? UPLOAD_ERR_NO_FILE)) {
                $isArchiveUpload = ('zip' === strtolower(pathinfo($file['name'], PATHINFO_EXTENSION)));
            }
            if (!$isArchiveUpload) {
                throw new Exception(__('admin_book_title_required'));
            }
        }


        error_log('=== SAVE_BOOK START ===');
        error_log('ID: ' . ($data['id'] ?? 'none'));
        error_log('File: ' . ($file ? $file['name'] : 'no file'));



        // Дополнительная валидация года
        if (!empty($data['year']) && ($data['year'] < 0 || $data['year'] > date('Y'))) {
            throw new Exception(__('admin_book_year_invalid'));
        }

        // Подготавливаем данные
        $title = trim($data['title']);
        $author = trim($data['author'] ?? '');
        $series = trim($data['series'] ?? '');
        $seriesNumber = !empty($data['series_number']) ? (int) $data['series_number'] : null;
        $genre = trim($data['genre'] ?? '');
        $year = !empty($data['year']) ? (int) $data['year'] : null;
        $language = trim($data['language'] ?? '');
        $publisher = trim($data['publisher'] ?? '');
        $description = trim($data['description'] ?? '');
        $fileType = trim($data['file_type'] ?? '');

        if ($id) {
            // ========== ОБНОВЛЕНИЕ СУЩЕСТВУЮЩЕЙ КНИГИ ==========
            $sql = 'UPDATE books SET 
                title = :title, 
                author = :author, 
                series = :series, 
                series_number = :series_number,
                genre = :genre, 
                year = :year, 
                language = :language, 
                publisher = :publisher,
                description = :description, 
                file_type = :file_type,
                last_modified = CURRENT_TIMESTAMP
                WHERE id = :id';

            $stmt = $this->db->getConnection()->prepare($sql);
            $result = $stmt->execute([
                ':title' => $title,
                ':author' => $author,
                ':series' => $series,
                ':series_number' => $seriesNumber,
                ':genre' => $genre,
                ':year' => $year,
                ':language' => $language,
                ':publisher' => $publisher,
                ':description' => $description,
                ':file_type' => $fileType,
                ':id' => $id,
            ]);

            if ($result) {
                // Очищаем кэш
                Cache::delete('book_v2_' . md5(serialize(['id' => $id])));
                Cache::invalidateByType('statistics');
                Cache::invalidateByType('search_results');
                Cache::invalidateByType('opds_feeds');
            }

            return $result;

        }
        // ========== ДОБАВЛЕНИЕ НОВОЙ КНИГИ ==========

        // Проверяем, что файл был загружен
        if (!$file || !isset($file['tmp_name']) || UPLOAD_ERR_OK !== $file['error']) {
            throw new Exception(__('admin_book_file_required'));
        }

        // Проверяем тип файла
        $allowedTypes = ['fb2', 'epub', 'pdf', 'txt', 'zip', '7z', 'rar'];
        $originalName = $file['name'];
        $extension = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));

        if (!in_array($extension, $allowedTypes)) {
            throw new Exception(sprintf(__('admin_book_file_invalid_type'), implode(', ', $allowedTypes)));
        }

        // Проверяем размер файла (максимум 50 МБ)
        $maxSize = 50 * 1024 * 1024; // 50 MB
        if ($file['size'] > $maxSize) {
            throw new Exception(sprintf(__('admin_book_file_too_large'), 50));
        }

        // Получаем директорию для книг
        $booksDir = rtrim(Config::getBooksDir(), '/');

        // Проверяем, что директория существует
        if (!file_exists($booksDir)) {
            if (!mkdir($booksDir, 0755, true)) {
                throw new Exception(sprintf(__('admin_book_cannot_create_dir'), $booksDir));
            }
        }

        // Проверяем права на запись
        if (!is_writable($booksDir)) {
            throw new Exception(sprintf(__('admin_book_dir_not_writable'), $booksDir));
        }

        // Архив (ZIP) с книгой внутри — отдельная ветка обработки
        if ('zip' === $extension) {
            return $this->saveArchivedBook($data, $file, $booksDir);
        }

        // Генерируем безопасное имя файла (сохраняем оригинальное имя, но заменяем опасные символы)
        $safeFilename = $this->generateSafeFilename($originalName);
        $targetPath = $booksDir . '/' . $safeFilename;

        // Если файл с таким именем уже существует, добавляем номер
        $counter = 1;
        $originalPath = $targetPath;
        while (file_exists($targetPath)) {
            $pathinfo = pathinfo($originalPath);
            $targetPath = $pathinfo['dirname'] . '/' . $pathinfo['filename'] . '_' . $counter . '.' . $pathinfo['extension'];
            ++$counter;
        }



        // ========== ПРОВЕРКА ДУБЛИКАТА ПО ХЕШУ ==========
        $fileHash = md5_file($file['tmp_name']);
        my_log('BookManager::saveBook - FileHash: ' . $fileHash);

        $stmt = $this->db->getConnection()->prepare(
            'SELECT id, title, author FROM books WHERE file_hash = ? LIMIT 1'
        );
        $stmt->execute([$fileHash]);
        $existing = $stmt->fetch();

        if ($existing) {
            throw new Exception(sprintf(__('file_already_exist') . ' «%s» — %s (ID: %d)', $existing['title'], $existing['author'], $existing['id']));
        }
        // =================================================

        // ПРОСТО КОПИРУЕМ ФАЙЛ БЕЗ ИЗМЕНЕНИЙ
        if (!move_uploaded_file($file['tmp_name'], $targetPath)) {
            if (!copy($file['tmp_name'], $targetPath)) {
                throw new Exception(__('admin_book_upload_failed'));
            }
            @unlink($file['tmp_name']);
        }

        chmod($targetPath, 0644);

        if (!file_exists($targetPath) || filesize($targetPath) != $file['size']) {
            throw new Exception(__('admin_book_upload_incomplete'));
        }

        // Сохраняем в базу данных
        $sql = 'INSERT INTO books (
                    title, author, series, series_number,
                    genre, year, language, publisher,
                    description, file_type, file_path, file_name, file_size,
                    file_hash,
                    added_date, last_modified
                ) VALUES (
                    :title, :author, :series, :series_number,
                    :genre, :year, :language, :publisher,
                    :description, :file_type, :file_path, :file_name, :file_size,
                    :file_hash,
                    :added_date, :last_modified
                )';


        $stmt = $this->db->getConnection()->prepare($sql);
        $result = $stmt->execute([
            ':title' => $title,
            ':author' => $author,
            ':series' => $series,
            ':series_number' => $seriesNumber,
            ':genre' => $genre,
            ':year' => $year,
            ':language' => $language,
            ':publisher' => $publisher,
            ':description' => $description,
            ':file_type' => $extension,
            ':file_path' => $targetPath,
            ':file_name' => $safeFilename,
            ':file_size' => $file['size'],
            ':file_hash' => $fileHash,
            ':added_date' => date('Y-m-d H:i:s'),
            ':last_modified' => date('Y-m-d H:i:s'),
        ]);

        if ($result) {
            $newId = $this->db->getConnection()->lastInsertId();

            Cache::invalidateByType('statistics');
            Cache::invalidateByType('search_results');
            Cache::invalidateByType('opds_feeds');

            my_log("New book added via admin panel: ID $newId - $title (file: $safeFilename, hash: $fileHash, size: " . $file['size'] . ' bytes)');
        }

        return $result;
    }

    /**
     * Генерировать безопасное имя файла (сохраняем оригинальное имя).
     */
    private function generateSafeFilename($originalName)
    {
        // Получаем имя и расширение
        $pathinfo = pathinfo($originalName);
        $filename = $pathinfo['filename'];
        $extension = $pathinfo['extension'] ?? '';

        // Заменяем опасные символы на безопасные
        $filename = preg_replace('/[\/\\\:*?"<>|]/', '_', $filename);
        $filename = preg_replace('/\s+/', ' ', $filename);
        $filename = trim($filename);

        // Ограничиваем длину имени (100 символов достаточно)
        $filename = mb_substr($filename, 0, 100);

        // Если имя пустое, используем "book"
        if (empty($filename)) {
            $filename = 'book';
        }

        // Возвращаем полное имя
        return $filename . '.' . $extension;
    }

    /**
     * Сохранить книгу, загруженную внутри ZIP-архива.
     *
     * Архив копируется в директорию книг, в таблицу archives пишется его хеш,
     * а в books — одна запись с указателями на архив и внутренний файл книги.
     *
     * @throws Exception если архив пуст, содержит несколько книг или файл не читается
     */
    private function saveArchivedBook(array $data, array $file, string $booksDir): bool
    {
        require_once __DIR__ . '/../lib/ArchiveReader.php';

        $tmpPath = $file['tmp_name'];

        // 1. Ищем книжные файлы внутри архива (картинки и служебные файлы игнорируем).
        $entries = ArchiveReader::listBookEntries($tmpPath);
        if (null === $entries) {
            throw new Exception(__('admin_book_archive_invalid'));
        }

        $count = count($entries);
        if (0 === $count) {
            throw new Exception(__('admin_book_archive_no_books'));
        }
        if ($count > 1) {
            throw new Exception(__('admin_book_archive_multiple_books'));
        }

        $entry     = $entries[0];
        $innerName = $entry['name'];
        $innerExt  = $entry['ext'];

        // 2. Извлекаем содержимое книги и считаем хеш книги (не архива).
        $reader  = new ArchiveReader();
        $content = $reader->extractFile($tmpPath, $innerName);
        if (null === $content || '' === $content) {
            throw new Exception(__('admin_book_archive_read_error'));
        }

        $innerSize = strlen($content);
        $innerHash = md5($content);

        // 3. Проверка дубликата по хешу книги
        $stmt = $this->db->getConnection()->prepare(
            'SELECT id, title, author FROM books WHERE file_hash = ? LIMIT 1'
        );
        $stmt->execute([$innerHash]);
        $existing = $stmt->fetch();
        if ($existing) {
            throw new Exception(sprintf(__('file_already_exist') . ' «%s» — %s (ID: %d)', $existing['title'], $existing['author'], $existing['id']));
        }

        // 4. Копируем архив в директорию книг (уникальное имя).
        $safeArchiveName = $this->generateSafeFilename($file['name']);
        $archivePath = $booksDir . '/' . $safeArchiveName;
        $counter = 1;
        $originalPath = $archivePath;
        while (file_exists($archivePath)) {
            $pathinfo = pathinfo($originalPath);
            $archivePath = $pathinfo['dirname'] . '/' . $pathinfo['filename'] . '_' . $counter . '.' . ($pathinfo['extension'] ?? 'zip');
            ++$counter;
        }

        if (!move_uploaded_file($tmpPath, $archivePath)) {
            if (!copy($tmpPath, $archivePath)) {
                throw new Exception(__('admin_book_upload_failed'));
            }
            @unlink($tmpPath);
        }

        chmod($archivePath, 0644);

        if (!file_exists($archivePath) || filesize($archivePath) < 1) {
            @unlink($archivePath);
            throw new Exception(__('admin_book_upload_incomplete'));
        }

        // 5. Метаданные: берём данные формы, недостающее достаём из файла книги.
        $meta = $this->extractArchiveBookMetadata($archivePath, $innerName, $innerExt);

        $title = trim($data['title'] ?? '');
        if ('' === $title) {
            $title = trim($meta['title'] ?? '');
        }
        $author = trim($data['author'] ?? '');
        if ('' === $author) {
            $author = trim($meta['author'] ?? '');
        }
        $series = trim($data['series'] ?? '');
        if ('' === $series) {
            $series = trim($meta['series'] ?? '');
        }
        $seriesNumber = !empty($data['series_number']) ? (int) $data['series_number'] : (!empty($meta['series_number']) ? (int) $meta['series_number'] : null);
        $genre = trim($data['genre'] ?? '');
        if ('' === $genre) {
            $genre = trim($meta['genre'] ?? '');
        }
        $year = !empty($data['year']) ? (int) $data['year'] : (!empty($meta['year']) ? (int) $meta['year'] : null);
        $language = trim($data['language'] ?? '');
        if ('' === $language) {
            $language = trim($meta['language'] ?? '');
        }
        $publisher = trim($data['publisher'] ?? '');
        if ('' === $publisher) {
            $publisher = trim($meta['publisher'] ?? '');
        }
        $description = trim($data['description'] ?? '');
        if ('' === $description) {
            $description = trim($meta['description'] ?? '');
        }

        if ('' === $title) {
            @unlink($archivePath);
            throw new Exception(__('admin_book_title_required'));
        }

        $conn = $this->db->getConnection();
        $conn->beginTransaction();

        try {
            // Запись книги: путь указывает на архив, внутренний путь — на файл книги.
            $sql = 'INSERT INTO books (
                        title, author, series, series_number,
                        genre, year, language, publisher,
                        description, file_type, file_path, file_name, file_size,
                        file_hash, archive_path, archive_internal_path,
                        added_date, last_modified
                    ) VALUES (
                        :title, :author, :series, :series_number,
                        :genre, :year, :language, :publisher,
                        :description, :file_type, :file_path, :file_name, :file_size,
                        :file_hash, :archive_path, :archive_internal_path,
                        :added_date, :last_modified
                    )';

            $stmt = $conn->prepare($sql);
            $stmt->execute([
                ':title' => $title,
                ':author' => $author,
                ':series' => $series,
                ':series_number' => $seriesNumber,
                ':genre' => $genre,
                ':year' => $year,
                ':language' => $language,
                ':publisher' => $publisher,
                ':description' => $description,
                ':file_type' => $innerExt,
                ':file_path' => $archivePath,
                ':file_name' => $innerName,
                ':file_size' => $innerSize,
                ':file_hash' => $innerHash,
                ':archive_path' => $archivePath,
                ':archive_internal_path' => $innerName,
                ':added_date' => date('Y-m-d H:i:s'),
                ':last_modified' => date('Y-m-d H:i:s'),
            ]);

            $newId = $conn->lastInsertId();

            // Запись об архиве (формат совпадает с тем, что пишет сканер).
            $stmt = $conn->prepare(
                'INSERT OR REPLACE INTO archives
                    (archive_path, archive_hash, file_count, total_size, last_modified, last_scanned, needs_rescan)
                 VALUES (?, ?, 1, ?, ?, CURRENT_TIMESTAMP, 0)'
            );
            $stmt->execute([
                $archivePath,
                md5_file($archivePath),
                $innerSize,
                filemtime($archivePath),
            ]);

            $conn->commit();
        } catch (Throwable $e) {
            if ($conn->inTransaction()) {
                $conn->rollBack();
            }
            @unlink($archivePath);
            my_log('BookManager::saveArchivedBook failed: ' . $e->getMessage(), 'ERROR');

            throw new Exception(__('admin_book_upload_failed') . ': ' . $e->getMessage());
        }

        Cache::invalidateByType('statistics');
        Cache::invalidateByType('search_results');
        Cache::invalidateByType('opds_feeds');

        my_log("New archived book added via admin panel: ID $newId - $title (archive: $archivePath, inner: $innerName, hash: $innerHash)");

        return true;
    }

    /**
     * Извлечь метаданные книги из архива (поддержаны fb2 и epub).
     */
    private function extractArchiveBookMetadata(string $archivePath, string $innerName, string $innerExt): array
    {
        $tempBook = [
            'id' => 0,
            'title' => '',
            'author' => '',
            'file_path' => $archivePath,
            'file_type' => $innerExt,
            'archive_path' => $archivePath,
            'archive_internal_path' => $innerName,
        ];

        try {
            if ('fb2' === $innerExt) {
                require_once __DIR__ . '/../lib/BookHelper.php';

                return BookHelper::extractFb2Metadata($tempBook);
            }
            if ('epub' === $innerExt) {
                require_once __DIR__ . '/../lib/EpubMetadataParser.php';

                return EpubMetadataParser::extractMetadata($tempBook);
            }
        } catch (Throwable $e) {
            my_log('BookManager::extractArchiveBookMetadata failed: ' . $e->getMessage(), 'ERROR');
        }

        return [];
    }

    /**
     * Удалить книгу.
     */
    public function deleteBook($id)
    {
        // Получаем информацию о книге
        $book = $this->getBook($id);
        if (!$book) {
            throw new Exception(__('admin_book_not_found'));
        }

        // Переносим физический файл в карантин (архивные — не трогаем),
        // чтобы сканер не вернул книгу в базу.
        $quarantined = $this->quarantine([$book], 'manual_delete');

        // Начинаем транзакцию
        $this->db->getConnection()->beginTransaction();

        try {
            // Удаляем связанные записи
            $stmt = $this->db->getConnection()->prepare('DELETE FROM book_ratings WHERE book_id = ?');
            $stmt->execute([$id]);

            $stmt = $this->db->getConnection()->prepare('DELETE FROM book_favorites WHERE book_id = ?');
            $stmt->execute([$id]);

            // Удаляем книгу
            $stmt = $this->db->getConnection()->prepare('DELETE FROM books WHERE id = ?');
            $stmt->execute([$id]);

            $this->db->getConnection()->commit();

            // Очищаем кэш
            Cache::delete('book_v2_' . md5(serialize(['id' => $id])));
            Cache::invalidateByType('statistics');
            Cache::invalidateByType('opds_feeds');

            return true;

        } catch (Exception $e) {
            $this->db->getConnection()->rollBack();
            $this->unquarantine($quarantined);
            my_log('Error deleting book: ' . $e->getMessage());
            throw new Exception(__('admin_book_delete_error') . ': ' . $e->getMessage());
        }
    }

    /**
     * Массовые операции с книгами.
     */
    public function bulkAction($data)
    {
        $action = $data['bulk_action'] ?? '';
        $ids = $data['book_ids'] ?? [];

        if (empty($ids) || !is_array($ids)) {
            throw new Exception(__('admin_bulk_no_selection'));
        }

        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $affected = 0;
        $quarantined = [];

        try {
            $this->db->getConnection()->beginTransaction();

            switch ($action) {
                case 'delete':
                    // Сначала — в карантин физические файлы, потом строки БД.
                    $stmt = $this->db->getConnection()->prepare(
                        "SELECT id, title, author, file_path, file_name, file_type, file_size, file_hash, archive_path
                         FROM books WHERE id IN ($placeholders)"
                    );
                    $stmt->execute($ids);
                    $quarantined = $this->quarantine($stmt->fetchAll(PDO::FETCH_ASSOC), 'bulk_delete');

                    // Удаляем связанные записи
                    $stmt = $this->db->getConnection()->prepare("DELETE FROM book_ratings WHERE book_id IN ($placeholders)");
                    $stmt->execute($ids);

                    $stmt = $this->db->getConnection()->prepare("DELETE FROM book_favorites WHERE book_id IN ($placeholders)");
                    $stmt->execute($ids);

                    // Удаляем книги
                    $stmt = $this->db->getConnection()->prepare("DELETE FROM books WHERE id IN ($placeholders)");
                    $stmt->execute($ids);
                    $affected = $stmt->rowCount();
                    break;

                case 'update_genre':
                    $genre = $data['bulk_genre'] ?? '';
                    if (empty($genre)) {
                        throw new Exception(__('admin_bulk_genre_select_error'));
                    }
                    $stmt = $this->db->getConnection()->prepare(
                        "UPDATE books SET genre = ? WHERE id IN ($placeholders)",
                    );
                    $params = array_merge([$genre], $ids);
                    $stmt->execute($params);
                    $affected = $stmt->rowCount();
                    break;

                case 'update_year':
                    $year = $data['bulk_year'] ?? '';
                    if (empty($year) || !is_numeric($year) || $year < 0 || $year > date('Y')) {
                        throw new Exception(__('admin_bulk_year_invalid'));
                    }
                    $stmt = $this->db->getConnection()->prepare(
                        "UPDATE books SET year = ? WHERE id IN ($placeholders)",
                    );
                    $params = array_merge([$year], $ids);
                    $stmt->execute($params);
                    $affected = $stmt->rowCount();
                    break;

                default:
                    throw new Exception(__('admin_bulk_select_error'));
            }

            $this->db->getConnection()->commit();

            // Очищаем кэш
            Cache::invalidateByType('statistics');
            Cache::invalidateByType('opds_feeds');

            return [
                'success' => true,
                'affected' => $affected,
                'message' => sprintf(__('admin_bulk_success'), $affected),
            ];

        } catch (Exception $e) {
            $this->db->getConnection()->rollBack();
            $this->unquarantine($quarantined);
            my_log('Error in bulk action: ' . $e->getMessage());
            throw new Exception(__('admin_bulk_error') . ': ' . $e->getMessage());
        }
    }

    /**
     * Поместить неархивные файлы книг в карантин (best-effort).
     * Ошибки не прерывают удаление — запись всё равно должна быть убрана из БД.
     *
     * @return string[] entry_id перемещённых файлов
     */
    private function quarantine(array $books, string $reason): array
    {
        if (empty($books)) {
            return [];
        }

        require_once __DIR__ . '/../lib/BookQuarantine.php';

        try {
            $results = (new BookQuarantine())->quarantineMany($books, $reason);
        } catch (Throwable $e) {
            my_log('BookManager: quarantine failed: ' . $e->getMessage(), 'ERROR');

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
    private function unquarantine(array $entryIds): void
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
            my_log('BookManager: unquarantine failed: ' . $e->getMessage(), 'ERROR');
        }
    }

    /**
     * Получить список всех жанров для фильтра.
     */
    public function getAllGenres()
    {
        try {
            if (!$this->db || !$this->db->getConnection()) {
                my_log('BookManager::getAllGenres() - Database not available');

                return [];
            }

            $sql = "SELECT DISTINCT genre FROM books 
                    WHERE genre IS NOT NULL AND genre != '' 
                    ORDER BY genre";

            $stmt = $this->db->getConnection()->query($sql);
            $result = $stmt->fetchAll();

            my_log('getAllGenres() returned ' . count($result) . ' genres');

            return $result;

        } catch (Exception $e) {
            my_log('Error getting genres: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Получить список всех форматов для фильтра.
     */
    public function getAllFileTypes()
    {
        try {
            if (!$this->db || !$this->db->getConnection()) {
                return [];
            }

            $sql = "SELECT DISTINCT file_type FROM books 
                    WHERE file_type IS NOT NULL AND file_type != '' 
                    ORDER BY file_type";

            $stmt = $this->db->getConnection()->query($sql);
            $result = $stmt->fetchAll();

            my_log('getAllFileTypes() returned ' . count($result) . ' file types');

            return $result;

        } catch (Exception $e) {
            my_log('Error getting file types: ' . $e->getMessage());

            return [];
        }
    }

    /**
     * Получить список авторов для фильтра.
     */
    public function getAllAuthors()
    {
        try {
            if (!$this->db || !$this->db->getConnection()) {
                return [];
            }

            $sql = "SELECT DISTINCT author FROM books 
                    WHERE author IS NOT NULL AND author != '' 
                    ORDER BY author 
                    LIMIT 1000";

            $stmt = $this->db->getConnection()->query($sql);
            $result = $stmt->fetchAll();

            my_log('getAllAuthors() returned ' . count($result) . ' authors');

            return $result;

        } catch (Exception $e) {
            my_log('Error getting authors: ' . $e->getMessage());

            return [];
        }
    }
}
