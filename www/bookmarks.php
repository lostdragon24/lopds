<?php
// bookmarks.php - объединённая страница закладок и заметок

define('LOPDS_ROOT', __DIR__);

require_once __DIR__ . '/init.php';
require_once 'templates/header.php';

$fingerprint = $_COOKIE['device_fp'] ?? '';
$basePath = rtrim(dirname($_SERVER['SCRIPT_NAME']), '/');
if ('' === $basePath) {
    $basePath = '';
}

if (empty($fingerprint)) {
    echo '<div class="container mt-4"><div class="alert alert-warning">' . __('identifier_not_found') . '</div></div>';
    require 'templates/footer.php';
    exit;
}

$db = Database::getInstance();
$pdo = $db->getConnection();

// ===== ВСПОМОГАТЕЛЬНАЯ ФУНКЦИЯ =====
function getTableColumns($pdo, $tableName)
{
    static $cache = [];

    if (isset($cache[$tableName])) {
        return $cache[$tableName];
    }

    $dbType = $pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
    $columns = [];

    try {
        if ('sqlite' === $dbType) {
            $stmt = $pdo->query("PRAGMA table_info(\"$tableName\")");
            while ($row = $stmt->fetch()) {
                $columns[] = $row['name'];
            }
        } else {
            $stmt = $pdo->query("DESCRIBE `$tableName`");
            while ($row = $stmt->fetch()) {
                $columns[] = $row['Field'];
            }
        }
    } catch (Exception $e) {
        // Игнорируем
    }

    $cache[$tableName] = $columns;

    return $columns;
}

// ===== ПОЛУЧАЕМ АКТИВНУЮ ВКЛАДКУ =====
$activeTab = $_GET['tab'] ?? 'bookmarks';

// ===== ФИЛЬТРЫ ДЛЯ ЗАМЕТОК =====
$filter = [
    'type' => $_GET['type'] ?? 'all',
    'book_id' => (int) ($_GET['book_id'] ?? 0),
    'search' => trim($_GET['q'] ?? ''),
    'sort' => $_GET['sort'] ?? 'date_desc',
];

$readBooks = [];

try {
    // Проверяем наличие колонки type
    $columns = getTableColumns($pdo, 'bookmarks');
    $hasType = in_array('type', $columns);

    // ===== 1. ПОЛУЧАЕМ ПОСЛЕДНЕЕ ПРОЧИТАННОЕ =====
    // Ищем по note = 'Последнее прочитанное'.
    // Дочитанные книги исключаем — они показываются во вкладке «Прочитанное».
    $stmt = $pdo->prepare("
        SELECT b.*, bk.title as book_title, bk.author as book_author, bk.file_type
        FROM bookmarks b
        JOIN books bk ON b.book_id = bk.id
        WHERE b.user_fingerprint = :fingerprint
          AND b.is_deleted = 0
          AND b.note = 'Последнее прочитанное'
          AND NOT EXISTS (
              SELECT 1 FROM read_books rb
              WHERE rb.user_fingerprint = b.user_fingerprint
                AND rb.book_id = b.book_id
          )
        ORDER BY b.last_read desc
        LIMIT 1
    ");
    $stmt->execute([':fingerprint' => $fingerprint]);
    $lastRead = $stmt->fetch();

    // ===== 2. ПОЛУЧАЕМ ВСЕ ЗАКЛАДКИ =====
    $sql = '
        SELECT b.*, bk.title as book_title, bk.author as book_author, bk.file_type
        FROM bookmarks b
        JOIN books bk ON b.book_id = bk.id
        WHERE b.user_fingerprint = :fingerprint
          AND b.is_deleted = 0
    ';

    // Если есть колонка type — фильтруем по ней
    if ($hasType) {
        $sql .= " AND (b.type IS NULL OR b.type = '' OR b.type = 'bookmark' OR b.type = 'last_read')";
    }

    // Дочитанные книги — во вкладку «Прочитанное», в списке закладок их нет
    $sql .= ' AND NOT EXISTS (
        SELECT 1 FROM read_books rb
        WHERE rb.user_fingerprint = b.user_fingerprint
          AND rb.book_id = b.book_id
    )';

    $sql .= ' ORDER BY b.updated_at ASC';

    $stmt = $pdo->prepare($sql);
    $stmt->execute([':fingerprint' => $fingerprint]);
    $bookmarks = $stmt->fetchAll();

    // ===== 3. ПОЛУЧАЕМ ВСЕ АННОТАЦИИ (заметки, цитаты, подсветки) =====
    $sql = "SELECT
                b.*,
                bk.id as book_id,
                bk.title as book_title,
                bk.author as book_author,
                bk.file_type,
                bk.added_date as book_added_date
            FROM bookmarks b
            JOIN books bk ON b.book_id = bk.id
            WHERE b.user_fingerprint = :fingerprint
              AND b.is_deleted = 0
              AND (b.note IS NULL OR b.note != 'Последнее прочитанное')";

    // Если есть колонка type — фильтруем по типу аннотаций
    if ($hasType) {
        $sql .= " AND b.type IN ('quote', 'note', 'highlight')";
    }

    $params = [':fingerprint' => $fingerprint];

    // Фильтр по типу для аннотаций
    if ($hasType && 'all' !== $filter['type']) {
        $sql .= ' AND b.type = :type';
        $params[':type'] = $filter['type'];
    }

    // Фильтр по книге
    if ($filter['book_id'] > 0) {
        $sql .= ' AND b.book_id = :book_id';
        $params[':book_id'] = $filter['book_id'];
    }

    // Поиск
    if (!empty($filter['search'])) {
        $sql .= ' AND (b.selected_text LIKE :search OR b.note LIKE :search)';
        $params[':search'] = '%' . $filter['search'] . '%';
    }

    // Сортировка
    switch ($filter['sort']) {
        case 'date_asc':
            $sql .= ' ORDER BY b.updated_at ASC';
            break;
        case 'page_asc':
            $sql .= ' ORDER BY b.page_number ASC';
            break;
        case 'book_asc':
            $sql .= ' ORDER BY bk.title ASC, b.page_number ASC';
            break;
        case 'date_desc':
        default:
            $sql .= ' ORDER BY b.updated_at DESC';
            break;
    }

    $stmt = $pdo->prepare($sql);
    $stmt->execute($params);
    $annotations = $stmt->fetchAll();

    // ===== 4. ПРОЧИТАННЫЕ КНИГИ =====
    // Отдельная вкладка «Прочитанное»: список дочитанных книг (read_books).
    // Отметка снимается кнопкой — книга возвращается в «Продолжить чтение».
    $readBooks = $db->getReadBooks($fingerprint, 200);

    // ===== СТАТИСТИКА ДЛЯ АННОТАЦИЙ =====
    $stats = ['total' => 0, 'quotes' => 0, 'notes' => 0, 'highlights' => 0];
    foreach ($annotations as $ann) {
        $type = $ann['type'] ?? 'note';
        if (isset($stats[$type . 's'])) {
            ++$stats[$type . 's'];
        }
    }
    $stats['total'] = count($annotations);

    // ===== КНИГИ С ЗАМЕТКАМИ  =====
    $booksWithNotes = [];
    foreach ($annotations as $ann) {
        $bookId = $ann['book_id'];
        if (!isset($booksWithNotes[$bookId])) {
            $booksWithNotes[$bookId] = [
                'id' => $bookId,
                'title' => $ann['book_title'],
                'author' => $ann['book_author'],
                'count' => 0,
            ];
        }
        ++$booksWithNotes[$bookId]['count'];
    }
    usort($booksWithNotes, function ($a, $b) {
        return $b['count'] - $a['count'];
    });

} catch (Exception $e) {
    error_log('Error in bookmarks.php: ' . $e->getMessage());
    $error = $e->getMessage();
}

// ===== ИКОНКИ ДЛЯ ТИПОВ =====
$typeIcons = [
    'quote' => ['icon' => 'fa-quote-left', 'color' => 'warning', 'label' => __('quote_q')],
    'note' => ['icon' => 'fa-sticky-note', 'color' => 'info', 'label' => __('note_q')],
    'highlight' => ['icon' => 'fa-highlighter', 'color' => 'success', 'label' => __('highlight_q')],
];

$highlightColors = [
    'yellow' => '#fff59d',
    'green' => '#a5d6a7',
    'blue' => '#90caf9',
    'pink' => '#f48fb1',
    'orange' => '#ffcc80',
];

$totalBookmarks = count($bookmarks);
$totalAnnotations = $stats['total'];
$totalRead = count($readBooks);
?>

<div class="container mt-4">
    <h1 class="mb-4">
        <i class="fas fa-bookmark me-2"></i>
        <?php echo __('book_marks'); ?>
        <span class="badge bg-primary ms-2 fs-6"><?php echo $totalBookmarks + $totalAnnotations + ($lastRead ? 1 : 0) + $totalRead; ?></span>
    </h1>

    <!-- Вкладки -->
    <ul class="nav nav-tabs mb-4" id="notesTabs" role="tablist">
        <li class="nav-item" role="presentation">
            <button class="nav-link <?php echo 'bookmarks' === $activeTab ? 'active' : ''; ?>"
                    id="bookmarks-tab"
                    data-bs-toggle="tab"
                    data-bs-target="#bookmarks"
                    type="button" role="tab">
                <i class="fas fa-bookmark me-2"></i>
                <?php echo __('bookmarks'); ?>
                <span class="badge bg-secondary ms-1"><?php echo $totalBookmarks + ($lastRead ? 1 : 0); ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link <?php echo 'notes' === $activeTab ? 'active' : ''; ?>"
                    id="notes-tab"
                    data-bs-toggle="tab"
                    data-bs-target="#notes"
                    type="button" role="tab">
                <i class="fas fa-sticky-note me-2"></i>
                <?php echo __('notes_and_quotes'); ?>
                <span class="badge bg-secondary ms-1"><?php echo $totalAnnotations; ?></span>
            </button>
        </li>
        <li class="nav-item" role="presentation">
            <button class="nav-link <?php echo 'read' === $activeTab ? 'active' : ''; ?>"
                    id="read-tab"
                    data-bs-toggle="tab"
                    data-bs-target="#read"
                    type="button" role="tab">
                <i class="fas fa-check-circle me-2"></i>
                <?php echo __('read_books'); ?>
                <span class="badge bg-secondary ms-1"><?php echo $totalRead; ?></span>
            </button>
        </li>
    </ul>

    <div class="tab-content" id="notesTabsContent">

        <!-- ===== ВКЛАДКА 1: ЗАКЛАДКИ ===== -->
        <div class="tab-pane fade <?php echo 'bookmarks' === $activeTab ? 'show active' : ''; ?>"
             id="bookmarks" role="tabpanel">

            <!-- Последнее прочитанное -->
            <?php if ($lastRead) { ?>
            <div class="card border-primary mb-4">
                <div class="card-header bg-primary text-white">
                    <i class="fas fa-clock me-2"></i>
                    <?php echo __('last_read'); ?>
                </div>
                <div class="card-body text-muted">
                    <div class="row align-items-center">
                        <div class="col-md-8">
                            <h5><?php echo htmlspecialchars($lastRead['book_title'] ?: __('book_untitled')); ?></h5>
                            <p class="text-muted"><?php echo htmlspecialchars($lastRead['book_author'] ?: __('book_unknown_author')); ?></p>
                            <div>
                                <span class="badge bg-info"><?php echo round($lastRead['percentage']) . '%'; ?></span>
                                <span class="badge bg-secondary"><?php echo strtoupper($lastRead['file_type']); ?></span>
                                <span class="text-muted ms-2"><?php echo __('reader_page'); ?> <?php echo $lastRead['page_number'] ?? 1; ?></span>
                            </div>
                        </div>
                        <div class="col-md-4 text-end">
                            <a href="reader.php?id=<?php echo $lastRead['book_id']; ?>&page=<?php echo max(1, $lastRead['page_number'] ?? 1); ?>"
                               class="btn btn-primary">
                                <i class="fas fa-book-open me-1"></i>
                              <?php echo __('restore_read'); ?>
                            </a>
                        </div>
                    </div>
                </div>
            </div>
            <?php } ?>

            <!-- Список закладок -->
            <?php if (empty($bookmarks)) { ?>
                <div class="text-center py-5">
                    <i class="fas fa-book-open fa-4x text-muted mb-3 d-block"></i>
                    <h4 class="text-muted"><?php echo __('no_bookmarks1'); ?></h4>
                    <p class="text-muted"><?php echo __('no_bookmarks2'); ?></p>
                    <a href="index.php" class="btn btn-primary mt-3">
                        <i class="fas fa-search me-2"></i><?php echo __('favorites_find_books'); ?>

                    </a>
                </div>
            <?php } else { ?>
                <div class="row">
                    <?php foreach ($bookmarks as $bm) { ?>
                    <div class="col-md-6 col-lg-4 mb-3">
                        <div class="card h-100 shadow-sm">
                            <div class="card-body text-muted">

                                <h5><?php echo htmlspecialchars($bm['book_title'] ?: __('no_name_book')); ?></h5>
                                <p class="text-muted"><?php echo htmlspecialchars($bm['book_author'] ?: __('incognito')); ?></p>
                                <div>
                                    <span class="badge bg-info"><?php echo round($bm['percentage']) . '%'; ?></span>
                                    <span class="badge bg-secondary"><?php echo strtoupper($bm['file_type']); ?></span>
                                    <?php if (!empty($bm['note']) && __('last_read') !== $bm['note'] && 'Последнее прочитанное' !== $bm['note']) { ?>
                                        <span class="badge bg-warning text-dark ms-1" title="<?php echo htmlspecialchars($bm['note']); ?>">
                                            <i class="fas fa-tag me-1"></i>
                                            <?php echo htmlspecialchars(mb_substr($bm['note'], 0, 15)); ?>
                                        </span>
                                    <?php } ?>
                                </div>
                                <small class="text-muted d-block mt-2">
                                    <i class="fas fa-clock me-1"></i>
                                    <?php echo date('d.m.Y H:i', strtotime($bm['updated_at'] ?? $bm['created_at'])); ?>
                                </small>
                            </div>
                            <div class="card-footer bg-transparent">
                                <a href="reader.php?id=<?php echo $bm['book_id']; ?>&page=<?php echo max(1, $bm['page_number'] ?? 1); ?>"
                                   class="btn btn-sm btn-primary">
                                    <i class="fas fa-book-open me-1"></i><?php echo __('bookmark_read'); ?>
                                </a>
                                <button class="btn btn-sm btn-danger float-end delete-bookmark"
                                        data-id="<?php echo $bm['id']; ?>"
                                        title=<?php echo __('delete_bookmark'); ?>>
                                    <i class="fas fa-trash"></i>
                                </button>
                            </div>
                        </div>
                    </div>
                    <?php } ?>
                </div>
            <?php } ?>
        </div>

        <!-- ===== ВКЛАДКА 2: ЗАМЕТКИ И ЦИТАТЫ ===== -->
        <div class="tab-pane fade <?php echo 'notes' === $activeTab ? 'show active' : ''; ?>"
             id="notes" role="tabpanel">

            <!-- Фильтры для заметок -->
            <div class="card shadow-sm mb-4">
                <div class="card-body">
                    <form method="get" class="row g-3 align-items-end">
                        <input type="hidden" name="tab" value="notes">

                        <div class="col-md-4">
                            <label class="form-label fw-bold small text-muted"><?php echo __('search_notes'); ?></label>
                            <div class="input-group">
                                <span class="input-group-text"><i class="fas fa-search"></i></span>
                                <input type="text" class="form-control" name="q"
                                       value="<?php echo htmlspecialchars($filter['search']); ?>"
                                       placeholder="<?php echo __('search_to_notes'); ?>">
                            </div>
                        </div>


                        <div class="col-md-3">
                            <label class="form-label fw-bold small text-muted"><?php echo __('filter_by_type'); ?></label>
                            <select class="form-select" name="type">
                                <option value="all" <?php echo 'all' === $filter['type'] ? 'selected' : ''; ?>><?php echo __('notes_all'); ?></option>
                                <option value="quote" <?php echo 'quote' === $filter['type'] ? 'selected' : ''; ?>><?php echo __('notes_c'); ?></option>
                                <option value="note" <?php echo 'note' === $filter['type'] ? 'selected' : ''; ?>><?php echo __('notes_z'); ?></option>
                                <option value="highlight" <?php echo 'highlight' === $filter['type'] ? 'selected' : ''; ?>><?php echo __('notes_color'); ?></option>
                            </select>
                        </div>

                        <div class="col-md-3">
                            <label class="form-label fw-bold small text-muted"><?php echo __('sort_by'); ?></label>
                            <select class="form-select" name="sort">
                                <option value="date_desc" <?php echo 'date_desc' === $filter['sort'] ? 'selected' : ''; ?>><?php echo __('sort_newest'); ?></option>
                                <option value="date_asc" <?php echo 'date_asc' === $filter['sort'] ? 'selected' : ''; ?>><?php echo __('sort_oldest'); ?></option>
                                <option value="page_asc" <?php echo 'page_asc' === $filter['sort'] ? 'selected' : ''; ?>><?php echo __('sort_by_page'); ?></option>
                                <option value="book_asc" <?php echo 'book_asc' === $filter['sort'] ? 'selected' : ''; ?>><?php echo __('sort_by_book'); ?></option>
                            </select>
                        </div>

                        <div class="col-md-2">
                            <button type="submit" class="btn btn-primary w-100">
                                <i class="fas fa-filter me-1"></i> <?php echo __('filter_apply'); ?>
                            </button>
                        </div>
                    </form>

                    <!-- Быстрые фильтры по книгам -->
                    <?php if (!empty($booksWithNotes)) { ?>
                    <div class="mt-3">
                        <small class="text-muted d-block mb-2"><?php echo __('books_with_notes'); ?></small>
                        <div class="d-flex flex-wrap gap-1">
                            <a href="?tab=notes&type=<?php echo $filter['type']; ?>&sort=<?php echo $filter['sort']; ?>"
                               class="btn btn-sm <?php echo 0 == $filter['book_id'] ? 'btn-primary' : 'btn-outline-secondary'; ?>">
                                <?php echo __('notes_all'); ?>

                            </a>
                            <?php foreach ($booksWithNotes as $book) { ?>
                                <a href="?tab=notes&type=<?php echo $filter['type']; ?>&sort=<?php echo $filter['sort']; ?>&book_id=<?php echo $book['id']; ?>"
                                   class="btn btn-sm <?php echo $filter['book_id'] == $book['id'] ? 'btn-primary' : 'btn-outline-secondary'; ?>"
                                   title="<?php echo htmlspecialchars($book['title']); ?> (<?php echo $book['count']; ?>)">
                                    <?php echo htmlspecialchars(mb_substr($book['title'], 0, 15)); ?>
                                    <span class="badge bg-light text-dark ms-1"><?php echo $book['count']; ?></span>
                                </a>
                            <?php } ?>
                        </div>
                    </div>
                    <?php } ?>
                </div>
            </div>

            <?php if (empty($annotations)) { ?>
                <div class="text-center py-5">
                    <i class="fas fa-sticky-note fa-4x text-muted mb-3 d-block"></i>
                    <h4 class="text-muted"><?php echo __('no_notes'); ?></h4>
                    <p class="text-muted"><?php echo __('no_notes_desc'); ?></p>
                </div>
            <?php } else { ?>
                <div class="row">
                    <?php foreach ($annotations as $ann) {
                        $type = $ann['type'] ?? 'note';
                        $typeInfo = $typeIcons[$type] ?? $typeIcons['note'];
                        $color = $ann['color'] ?? 'yellow';
                        $bgColor = $highlightColors[$color] ?? '#f8f9fa';
                        ?>
                        <div class="col-12 mb-3">
                            <div class="card shadow-sm annotation-card" data-type="<?php echo $type; ?>">
                                <div class="card-body">
                                    <div class="row">
                                        <div class="col-md-8">
                                            <div class="d-flex align-items-center mb-2">
                                                <span class="badge bg-<?php echo $typeInfo['color']; ?> me-2">
                                                    <i class="fas <?php echo $typeInfo['icon']; ?> me-1"></i>
                                                    <?php echo $typeInfo['label']; ?>
                                                </span>

                                                <a href="book_detail.php?id=<?php echo $ann['book_id']; ?>"
                                                   class="text-decoration-none fw-bold">
                                                    <?php echo htmlspecialchars($ann['book_title'] ?: __('book_untitled')); ?>
                                                </a>

                                                <?php if (!empty($ann['book_author'])) { ?>
                                                    <span class="text-muted ms-2 small">
                                                        — <?php echo htmlspecialchars($ann['book_author']); ?>
                                                    </span>
                                                <?php } ?>
                                            </div>

                                            <?php if (!empty($ann['selected_text'])) { ?>
                                                <div class="selected-text mb-2 p-2 rounded"
                                                     style="background-color: <?php echo $bgColor; ?>; border-left: 4px solid <?php echo $bgColor; ?>;">
                                                    <i class="fas fa-quote-left text-muted me-1"></i>
                                                    <?php echo nl2br(htmlspecialchars($ann['selected_text'])); ?>
                                                    <i class="fas fa-quote-right text-muted ms-1"></i>
                                                </div>
                                            <?php } ?>

                                            <?php if (!empty($ann['note']) && 'Последнее прочитанное' !== $ann['note']) { ?>
                                                <div class="note-content mt-2">
                                                    <i class="fas fa-pen text-muted me-1"></i>
                                                    <?php echo nl2br(htmlspecialchars($ann['note'])); ?>
                                                </div>
                                            <?php } ?>

                                            <div class="mt-2 d-flex flex-wrap gap-3">
                                                <small class="text-muted">
                                                    <i class="fas fa-bookmark me-1"></i>
                                                    <?php echo __('bookmark_read'); ?> <?php echo $ann['page_number'] ?? 1; ?>
                                                    (<?php echo round($ann['percentage'] ?? 0); ?>%)
                                                </small>

                                                <small class="text-muted">
                                                    <i class="fas fa-clock me-1"></i>
                                                    <?php echo date('d.m.Y H:i', strtotime($ann['updated_at'] ?? $ann['created_at'])); ?>
                                                </small>

                                                <?php if ($ann['file_type']) { ?>
                                                    <small class="text-muted">
                                                        <span class="badge bg-secondary"><?php echo strtoupper($ann['file_type']); ?></span>
                                                    </small>
                                                <?php } ?>
                                            </div>
                                        </div>

                                        <div class="col-md-4 text-md-end mt-3 mt-md-0">
                                            <div class="btn-group btn-group-sm" role="group">
                                                <a href="reader.php?id=<?php echo $ann['book_id']; ?>&page=<?php echo max(1, $ann['page_number'] ?? 1); ?>"
                                                   class="btn btn-outline-primary"
                                                   title="<?php echo __('bookmark_read'); ?>">
                                                    <i class="fas fa-book-open me-1"></i> <?php echo __('bookmark_read'); ?>
                                                </a>

                                                <button class="btn btn-outline-danger delete-annotation"
                                                        data-id="<?php echo $ann['id']; ?>"
                                                        title="Удалить заметку">
                                                    <i class="fas fa-trash-alt"></i>
                                                </button>
                                            </div>
                                        </div>
                                    </div>
                                </div>
                            </div>
                        </div>
                    <?php } ?>
                </div>

                <div class="text-center mt-4">
                    <button id="exportNotesBtn" class="btn btn-success">
                        <i class="fas fa-file-download me-2"></i>
                        Экспортировать все заметки (Markdown)
                    </button>
                </div>
            <?php } ?>
        </div>

        <!-- ===== ВКЛАДКА 3: ПРОЧИТАННОЕ ===== -->
        <div class="tab-pane fade <?php echo 'read' === $activeTab ? 'show active' : ''; ?>"
             id="read" role="tabpanel">

            <?php if (empty($readBooks)) { ?>
                <div class="text-center py-5">
                    <i class="fas fa-check-circle fa-4x text-muted mb-3 d-block"></i>
                    <h4 class="text-muted"><?php echo __('no_read_books'); ?></h4>
                    <p class="text-muted"><?php echo __('no_read_books_desc'); ?></p>
                </div>
            <?php } else { ?>
                <div class="row">
                    <?php foreach ($readBooks as $rb) { ?>
                    <div class="col-md-6 col-lg-4 mb-3">
                        <div class="card h-100 shadow-sm read-card">
                            <div class="card-body text-muted">
                                <span class="badge bg-success mb-2">
                                    <i class="fas fa-check me-1"></i><?php echo __('read_finished'); ?>
                                </span>
                                <h5><?php echo htmlspecialchars($rb['title'] ?: __('no_name_book')); ?></h5>
                                <p class="text-muted"><?php echo htmlspecialchars($rb['author'] ?: __('incognito')); ?></p>
                                <div>
                                    <?php if (!empty($rb['file_type'])) { ?>
                                        <span class="badge bg-secondary"><?php echo strtoupper($rb['file_type']); ?></span>
                                    <?php } ?>
                                </div>
                                <small class="text-muted d-block mt-2">
                                    <i class="fas fa-check-circle me-1"></i>
                                    <?php echo __('read_finished_on'); ?>:
                                    <?php echo !empty($rb['finished_at']) ? date('d.m.Y H:i', strtotime($rb['finished_at'])) : '—'; ?>
                                </small>
                            </div>
                            <div class="card-footer bg-transparent">
                                <a href="reader.php?id=<?php echo (int) $rb['id']; ?>"
                                   class="btn btn-sm btn-primary">
                                    <i class="fas fa-book-open me-1"></i><?php echo __('bookmark_read'); ?>
                                </a>
                                <a href="book_detail.php?id=<?php echo (int) $rb['id']; ?>"
                                   class="btn btn-sm btn-outline-secondary"
                                   title="<?php echo __('details'); ?>">
                                    <i class="fas fa-info-circle"></i>
                                </a>
                                <button class="btn btn-sm btn-outline-success float-end unmark-read"
                                        data-id="<?php echo (int) $rb['id']; ?>"
                                        title="<?php echo __('mark_as_unread'); ?>">
                                    <i class="fas fa-undo me-1"></i><?php echo __('mark_as_unread'); ?>
                                </button>
                            </div>
                        </div>
                    </div>
                    <?php } ?>
                </div>
            <?php } ?>
        </div>
    </div>
</div>

<!-- Стили -->
<link rel="stylesheet" href="<?php echo $basePath; ?>/css/bookmark.css">

<!-- JavaScript -->
<script>
document.addEventListener('DOMContentLoaded', function() {
    // ===== УДАЛЕНИЕ ЗАКЛАДКИ =====
    document.querySelectorAll('.delete-bookmark').forEach(btn => {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            if (!confirm('Удалить закладку?')) return;

            const id = this.dataset.id;
            const fingerprint = getCookie('device_fp');

            fetch('./api/bookmarks.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({
                    action: 'delete',
                    bookmark_id: id,
                    fingerprint: fingerprint
                })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    const card = this.closest('.col-md-6, .col-lg-4');
                    if (card) {
                        card.style.opacity = '0';
                        card.style.transition = 'opacity 0.3s';
                        setTimeout(() => {
                            card.remove();
                            const remaining = document.querySelectorAll('#bookmarks .col-md-6, #bookmarks .col-lg-4').length;
                            if (remaining === 0) {
                                location.reload();
                            }
                        }, 300);
                    }
                } else {
                    alert('Ошибка при удалении');
                }
            })
            .catch(console.error);
        });
    });

    // ===== УДАЛЕНИЕ ЗАМЕТКИ =====
    document.querySelectorAll('.delete-annotation').forEach(btn => {
        btn.addEventListener('click', function(e) {
            e.preventDefault();
            if (!confirm('Удалить заметку?')) return;

            const id = this.dataset.id;
            const fingerprint = getCookie('device_fp');

            fetch('./api/bookmarks.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({
                    action: 'delete',
                    bookmark_id: id,
                    fingerprint: fingerprint
                })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    const card = this.closest('.col-12');
                    if (card) {
                        card.style.opacity = '0';
                        card.style.transition = 'opacity 0.3s';
                        setTimeout(() => {
                            card.remove();
                            const remaining = document.querySelectorAll('#notes .annotation-card').length;
                            if (remaining === 0) {
                                location.reload();
                            }
                        }, 300);
                    }
                } else {
                    alert('Ошибка при удалении');
                }
            })
            .catch(console.error);
        });
    });

    // ===== СНЯТИЕ ОТМЕТКИ «ПРОЧИТАНО» (вкладка «Прочитанное») =====
    document.querySelectorAll('.unmark-read').forEach(btn => {
        btn.addEventListener('click', function(e) {
            e.preventDefault();

            const id = this.dataset.id;
            const fingerprint = getCookie('device_fp');

            fetch('./api/bookmarks.php', {
                method: 'POST',
                headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                body: new URLSearchParams({
                    action: 'set_read',
                    book_id: id,
                    read: '0',
                    fingerprint: fingerprint
                })
            })
            .then(r => r.json())
            .then(data => {
                if (data.success) {
                    const card = this.closest('.col-md-6, .col-lg-4');
                    if (card) {
                        card.style.opacity = '0';
                        card.style.transition = 'opacity 0.3s';
                        setTimeout(() => {
                            card.remove();
                            const remaining = document.querySelectorAll('#read .read-card').length;
                            if (remaining === 0) {
                                location.reload();
                            }
                        }, 300);
                    }
                } else {
                    alert('<?php echo __('bookmark_error_'); ?>');
                }
            })
            .catch(console.error);
        });
    });

    // ===== ЭКСПОРТ =====
    document.getElementById('exportNotesBtn')?.addEventListener('click', function() {
        const params = new URLSearchParams({
            action: 'export_annotations',
            format: 'markdown'
        });
        window.location.href = './api/bookmarks.php?' + params.toString();
    });
});

function getCookie(name) {
    const match = document.cookie.match(new RegExp('(^| )' + name + '=([^;]+)'));
    return match ? match[2] : null;
}
</script>

<?php require 'templates/footer.php'; ?>
