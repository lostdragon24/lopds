<?php

// api/extract_metadata.php
// Принимает загруженный файл, возвращает JSON с метаданными и хешем

// Никогда не отдаём HTML-предупреждения PHP в JSON-ответ.
ini_set('display_errors', '0');
ini_set('display_startup_errors', '0');

// ============================================
// Админка работает в отдельной сессии (ADMIN_SESSION), а этот API по
// SCRIPT_NAME попадает в USER_SESSION. Если клиент прислал cookie
// административной сессии — продолжаем именно её, чтобы корректно
// проверить авторизацию администратора.
//
// ВАЖНО: этот блок должен стоять ДО любого require, который запускает
// сессию (BookHelper.php подтягивает init.php). Иначе сессия окажется
// уже активной, session_name()/session_id() не сработают, в ответ
// попадёт HTML-предупреждение — и админ получит 403/битый JSON.
// ============================================
if (!empty($_COOKIE['ADMIN_SESSION'])
    && preg_match('/^[A-Za-z0-9,\-]{16,128}$/', (string) $_COOKIE['ADMIN_SESSION'])) {
    session_name('ADMIN_SESSION');
    session_id((string) $_COOKIE['ADMIN_SESSION']);
    @session_start();
}

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/BookHelper.php';
require_once __DIR__ . '/../lib/GenreManager.php';
require_once __DIR__ . '/../lib/ArchiveReader.php';
require_once __DIR__ . '/../init.php';

header('Content-Type: application/json; charset=utf-8');

// ============================================
// АВТОРИЗАЦИЯ: аутентифицированный админ ИЛИ валидный CSRF-токен
// ============================================
$isAdminSession = isset($_SESSION['admin_logged_in']) && true === $_SESSION['admin_logged_in'];
$csrfToken = (string) ($_POST['csrf_token'] ?? $_SERVER['HTTP_X_CSRF_TOKEN'] ?? '');
$csrfValid = false;

if (!$isAdminSession && '' !== $csrfToken) {
    $csrfValid = SecurityHelper::getInstance()->validateCsrfToken($csrfToken);
}

if (!$isAdminSession && !$csrfValid) {
    http_response_code(403);
    echo json_encode(['success' => false, 'message' => 'Forbidden']);
    exit;
}

// Проверка метода
if ('POST' !== $_SERVER['REQUEST_METHOD']) {
    echo json_encode(['success' => false, 'message' => 'Method not allowed']);
    exit;
}

// Проверка файла
if (empty($_FILES['book_file']) || UPLOAD_ERR_OK !== $_FILES['book_file']['error']) {
    $errorCode = $_FILES['book_file']['error'] ?? 'no_file';
    $errors = [
        UPLOAD_ERR_INI_SIZE   => __('upload_max_filesize_messages'),
        UPLOAD_ERR_FORM_SIZE  => __('max_file_size_messages'),
        UPLOAD_ERR_PARTIAL    => __('partially_uploaded'),
        UPLOAD_ERR_NO_FILE    => __('no_file_uploaded'),
        UPLOAD_ERR_NO_TMP_DIR => __('no_temporary_directory'),
        UPLOAD_ERR_CANT_WRITE => __('failed_write_file'),
        UPLOAD_ERR_EXTENSION  => __('upload_stopped'),
    ];
    echo json_encode([
        'success' => false,
        'message' => $errors[$errorCode] ?? __('unknown_upload_error'),
    ]);
    exit;
}

$file = $_FILES['book_file'];
$extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));

// Ограничение размера загружаемого файла (50 МБ)
$maxUploadSize = 50 * 1024 * 1024;
if (($file['size'] ?? 0) > $maxUploadSize) {
    http_response_code(413);
    echo json_encode(['success' => false, 'message' => 'File too large']);
    exit;
}

// Проверка формата
$allowed = ['fb2', 'epub', 'zip'];
if (!in_array($extension, $allowed, true)) {
    echo json_encode([
        'success' => false,
        'message' => __('metadata_auto_detection_message'),
    ]);
    exit;
}

try {
    $isArchive = ('zip' === $extension);
    $bookExtension = $extension;
    $innerName = null;
    $archiveInternalPath = null;

    if ($isArchive) {
        // Ищем книжный файл внутри архива
        $entries = ArchiveReader::listBookEntries($file['tmp_name']);
        if (null === $entries) {
            echo json_encode(['success' => false, 'message' => __('admin_book_archive_invalid')]);
            exit;
        }

        $count = count($entries);
        if (0 === $count) {
            echo json_encode(['success' => false, 'message' => __('admin_book_archive_no_books')]);
            exit;
        }
        if ($count > 1) {
            echo json_encode(['success' => false, 'message' => __('admin_book_archive_multiple_books')]);
            exit;
        }

        $innerName = $entries[0]['name'];
        $bookExtension = $entries[0]['ext'];
        $archiveInternalPath = $innerName;

        $reader = new ArchiveReader();
        $content = $reader->extractFile($file['tmp_name'], $innerName);
        if (null === $content || '' === $content) {
            echo json_encode(['success' => false, 'message' => __('admin_book_archive_read_error')]);
            exit;
        }

        // Хеш книги (внутреннего файла), а не архива
        $fileHash = md5($content);

        // Временный «book»-массив: читаем прямо из архива
        $tempBook = [
            'id'                    => 0,
            'title'                 => '',
            'author'                => '',
            'file_path'             => $file['tmp_name'],
            'file_type'             => $bookExtension,
            'archive_path'          => $file['tmp_name'],
            'archive_internal_path' => $innerName,
        ];
    } else {
        // Считаем хеш файла (MD5 — как в сканере)
        $fileHash = md5_file($file['tmp_name']);

        // Временный «book»-массив в том же формате, что из БД
        $tempBook = [
            'id'             => 0,
            'title'          => '',
            'author'         => '',
            'file_path'      => $file['tmp_name'],
            'file_type'      => $extension,
            'archive_path'   => null,
            'archive_internal_path' => null,
        ];
    }

    if ('fb2' === $bookExtension) {
        $metadata = BookHelper::extractFb2Metadata($tempBook);
    } elseif ('epub' === $bookExtension) {
        require_once __DIR__ . '/../lib/EpubMetadataParser.php';
        $metadata = EpubMetadataParser::extractMetadata($tempBook);
    } else {
        // PDF/TXT/MOBI — метаданные не извлекаем
        $metadata = [];
    }

    // Добавляем читаемое название жанра (если нашли код)
    $genreReadable = null;
    if (!empty($metadata['genre'])) {
        $genreReadable = GenreManager::getReadableName($metadata['genre']);
    }

    echo json_encode([
        'success' => true,
        'metadata' => [
            'title'         => $metadata['title'] ?? '',
            'author'        => $metadata['author'] ?? '',
            'genre'         => $metadata['genre'] ?? '',
            'genre_readable' => $genreReadable,
            'series'        => $metadata['series'] ?? '',
            'series_number' => $metadata['series_number'] ?? null,
            'year'          => $metadata['year'] ?? null,
            'language'      => $metadata['language'] ?? '',
            'publisher'     => $metadata['publisher'] ?? '',
            'description'   => $metadata['description'] ?? '',
        ],
        'hash' => $fileHash,
        'is_archive' => $isArchive,
        'book_extension' => $bookExtension,
        'archive_internal_path' => $archiveInternalPath,
    ]);

} catch (Exception $e) {
    echo json_encode([
        'success' => false,
        'message' => __('extract_error') . $e->getMessage(),
    ]);
}
