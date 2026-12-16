<?php
// reader.php

define('LOPDS_ROOT', __DIR__);

require_once 'config/config.php';
require_once 'lib/Database.php';
require_once 'init.php';

$db = Database::getInstance();
$inReader = true;

// Проверяем ID книги
if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    header('HTTP/1.0 400 Bad Request');
    exit(__('book_invalid_id'));
}

$bookId = intval($_GET['id']);
$book = $db->getBook($bookId);

$scriptPath = $_SERVER['SCRIPT_NAME'];
$basePath = rtrim(dirname(dirname($scriptPath)), '/');

if (!$book) {
    header('HTTP/1.0 404 Not Found');
    exit(__('book_not_found'));
}

// Получаем номер страницы из GET параметра
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;

// Если страница не указана, пробуем восстановить из закладок
if (!isset($_GET['page'])) {
    $fingerprint = $_COOKIE['device_fp'] ?? '';
    if ($fingerprint) {
        try {
            $stmt = $db->getConnection()->prepare("
                SELECT page_number FROM bookmarks
                WHERE user_fingerprint = :fingerprint
                  AND book_id = :book_id
                  AND note = :note
                  AND is_deleted = 0
                ORDER BY last_read DESC
                LIMIT 1
            ");
            $stmt->execute([
                ':fingerprint' => $fingerprint,
                ':book_id' => $bookId,
                ':note' => 'Последнее прочитанное',
            ]);
            $lastPos = $stmt->fetch();
            if ($lastPos && $lastPos['page_number'] > 1) {
                $page = $lastPos['page_number'];
            }
        } catch (Exception $e) {
            // Игнорируем ошибки БД
        }
    }
}

$fileType = strtolower($book['file_type']);

// Статус «Прочитано» для текущего пользователя
$readerFingerprint = $_COOKIE['device_fp'] ?? '';
$isRead = $readerFingerprint ? $db->isBookRead($readerFingerprint, $bookId) : false;

// Соседние книги цикла (Этап 1: сущность series). Не ломаем читалку,
// если сущность ещё не построена.
$seriesNeighbors = ['prev' => null, 'next' => null, 'series' => null];
try {
    require_once 'lib/SeriesManager.php';
    $seriesNeighbors = (new SeriesManager())->getSeriesNeighbors($bookId);
} catch (Throwable $e) {
    // ignore
}

require 'templates/header.php';
?>

<div class="reader-wrapper">
    <!-- Верхняя панель -->

   <nav class="navbar navbar-expand-lg navbar-dark bg-dark reader-navbar">
        <div class="container-fluid">
            <a class="navbar-brand" href="book_detail.php?id=<?php echo $bookId; ?>">
                <i class="fas fa-arrow-left me-2"></i>
                <?php echo htmlspecialchars(mb_substr($book['title'] ?: __('book_untitled'), 0, 50)); ?>
            </a>
            <div class="navbar-nav ms-auto">
                <?php if ($seriesNeighbors['prev'] || $seriesNeighbors['next']) { ?>
                <div class="d-flex align-items-center me-3">
                    <?php if ($seriesNeighbors['prev']) {
                        $prevTitle = htmlspecialchars($seriesNeighbors['prev']['title'] ?: __('book_untitled'), ENT_QUOTES, 'UTF-8');
                        ?>
                    <a href="reader.php?id=<?php echo (int) $seriesNeighbors['prev']['id']; ?>"
                       class="btn btn-sm btn-outline-light me-1"
                       title="<?php echo htmlspecialchars(__('reader_series_prev'), ENT_QUOTES, 'UTF-8'); ?>: <?php echo $prevTitle; ?>">
                        <i class="fas fa-step-backward"></i>
                    </a>
                    <?php } ?>
                    <?php if ($seriesNeighbors['next']) {
                        $nextTitle = htmlspecialchars($seriesNeighbors['next']['title'] ?: __('book_untitled'), ENT_QUOTES, 'UTF-8');
                        ?>
                    <a href="reader.php?id=<?php echo (int) $seriesNeighbors['next']['id']; ?>"
                       class="btn btn-sm btn-outline-light reader-next-btn"
                       title="<?php echo htmlspecialchars(__('reader_series_next'), ENT_QUOTES, 'UTF-8'); ?>: <?php echo $nextTitle; ?>">
                        <span class="reader-next-btn-label d-none d-md-inline me-1"><?php echo __('reader_next_book'); ?></span><i class="fas fa-step-forward"></i>
                    </a>
                    <?php } ?>
                </div>
                <?php } ?>
                <span class="navbar-text me-3" id="pageInfo"><?php echo __('reader_loading'); ?></span>
                <span class="badge bg-success align-self-center me-2" id="readBadge"
                      title="<?php echo __('read_finished'); ?>"
                      style="<?php echo $isRead ? '' : 'display:none;'; ?>">
                    <i class="fas fa-check me-1"></i><?php echo __('read_finished'); ?>
                </span>
                <?php if (Config::isDownloadEnabled()) { ?>
                <a href="./api/download.php?id=<?php echo $bookId; ?>" class="btn btn-success me-2">
                    <i class="fas fa-download me-1"></i><?php echo __('download'); ?>
                </a>
                <?php } ?>
                <button class="btn btn-outline-light" onclick="toggleFullscreen()" title="<?php echo __('reader_fullscreen'); ?>">
                    <i class="fas fa-expand"></i>
                </button>
            </div>
        </div>
    </nav>


    <!-- Область чтения -->
    <div class="reader-container" id="readerContainer">
        <?php if ('fb2' === $fileType) { ?>
            <iframe src="./api/read_fb2.php?id=<?php echo $bookId; ?>&page=<?php echo $page; ?>"
                    class="fb2-iframe"
                    id="readerFrame"
                    frameborder="0"
                    title="<?php echo __('reader_fb2_title'); ?>"></iframe>
        <?php } elseif ('epub' === $fileType) { ?>
            <iframe src="./api/read_epub.php?id=<?php echo $bookId; ?>&page=<?php echo $page; ?>"
                    class="epub-iframe"
                    id="readerFrame"
                    frameborder="0"
                    title="<?php echo __('reader_epub_title'); ?>"></iframe>
        <?php } elseif ('pdf' === $fileType) { ?>
            <iframe src="./api/read_pdf.php?id=<?php echo $bookId; ?>"
                    class="pdf-iframe"
                    id="readerFrame"
                    frameborder="0"
                    title="<?php echo __('reader_pdf_title'); ?>"></iframe>
        <?php } else { ?>
            <div class="alert alert-warning m-4">
                <h5><i class="fas fa-exclamation-triangle me-2"></i><?php echo __('reader_format_not_supported'); ?></h5>
                <p><?php echo sprintf(__('reader_format_desc'), strtoupper($fileType)); ?></p>
                <?php if (Config::isDownloadEnabled()) { ?>
                <a href="./api/download.php?id=<?php echo $bookId; ?>" class="btn btn-primary">
                    <i class="fas fa-download me-2"></i><?php echo __('reader_download'); ?>
                </a>
                <?php } ?>
            </div>
        <?php } ?>
    </div>

    <?php if ('pdf' !== $fileType) { ?>

    <!-- Нижняя панель управления -->
    <div class="reader-controls">
        <div class="container-fluid">
            <div class="row align-items-center">
                <div class="col-4">
                    <div class="btn-group" role="group">
                        <button class="btn btn-outline-secondary" onclick="changeFontSize(-1)" title="<?php echo __('reader_font_decrease'); ?>">
                            <i class="fas fa-minus"></i>
                        </button>
                        <span class="btn btn-outline-secondary disabled" id="fontSizeDisplay">100%</span>
                        <button class="btn btn-outline-secondary" onclick="changeFontSize(1)" title="<?php echo __('reader_font_increase'); ?>">
                            <i class="fas fa-plus"></i>
                        </button>
                    </div>
                </div>
                <div class="col-4 text-center">
                    <div class="btn-group">
                        <button class="btn btn-primary" onclick="prevPage()" title="<?php echo __('reader_prev_page'); ?>">
                            <i class="fas fa-chevron-left"></i>
                        </button>
                        <button class="btn btn-primary" onclick="nextPage()" title="<?php echo __('reader_next_page'); ?>">
                            <i class="fas fa-chevron-right"></i>
                        </button>
                    </div>
                </div>
                <div class="col-4 text-end">
                    <span id="save-indicator" style="opacity: 0; transition: opacity 0.3s; font-size: 12px; margin-right: 10px;">
                        <?php echo __('save_bookmark'); ?>
                    </span>
                    <span id="activity-indicator" style="color: #28a745; font-size: 12px; margin-right: 10px;">
                        <?php echo __('read_book'); ?>
                    </span>
                    <div class="btn-group">


                        <!-- Кнопка открытия панели -->
    <button class="btn btn-outline-info annotations-toggle-btn"
            onclick="toggleAnnotationsPanel()"
            title="Заметки и цитаты">
        <i class="fas fa-bookmark"></i>
        <span class="badge bg-danger annotation-badge" id="annotationBadge" style="display:none;">0</span>
    </button>

                        <button class="btn btn-outline-secondary" onclick="toggleTheme()" title="<?php echo __('reader_toggle_theme'); ?>">
                            <i class="fas fa-moon"></i>
                        </button>

                        <button class="btn btn-outline-secondary" onclick="toggleSettings()" title="<?php echo __('reader_settings'); ?>">
                            <i class="fas fa-cog"></i>
                        </button>

                        <button onclick="addBookmark()" class="btn btn-outline-primary">
                            <i class="fas fa-bookmark"></i>
                        </button>

                    </div>
                </div>
            </div>
        </div>
    </div>




    <?php } ?>




</div>

<!-- Панель настроек (скрытая) -->
<div class="settings-panel" id="settingsPanel" style="display: none;">
    <div class="settings-panel-header">
        <h6><?php echo __('reader_settings_title'); ?></h6>
        <button type="button" class="btn-close" onclick="toggleSettings()"></button>
    </div>
    <div class="settings-panel-body">
        <div class="mb-3">
            <label class="form-label"><?php echo __('reader_font_family'); ?></label>
            <select class="form-select" id="fontFamily" onchange="changeFontFamily(this.value)">
                <option value="default"><?php echo __('reader_font_default'); ?></option>
                <option value="serif"><?php echo __('reader_font_serif'); ?></option>
                <option value="sans-serif"><?php echo __('reader_font_sans'); ?></option>
                <option value="monospace"><?php echo __('reader_font_mono'); ?></option>
            </select>
        </div>
        <div class="mb-3">
            <label class="form-label"><?php echo __('reader_line_height'); ?></label>
            <select class="form-select" id="lineHeight" onchange="changeLineHeight(this.value)">
                <option value="1.2"><?php echo __('reader_line_compact'); ?></option>
                <option value="1.5" selected><?php echo __('reader_line_normal'); ?></option>
                <option value="1.8"><?php echo __('reader_line_relaxed'); ?></option>
                <option value="2.0"><?php echo __('reader_line_double'); ?></option>
            </select>
        </div>
        <?php if ('fb2' === $fileType) { ?>
        <div class="mb-3">
            <label class="form-label"><?php echo __('reader_margin'); ?></label>
            <select class="form-select" id="margin" onchange="changeMargin(this.value)">
                <option value="0"><?php echo __('reader_margin_none'); ?></option>
                <option value="20" selected><?php echo __('reader_margin_small'); ?></option>
                <option value="40"><?php echo __('reader_margin_medium'); ?></option>
                <option value="60"><?php echo __('reader_margin_large'); ?></option>
            </select>
        </div>
        <?php } ?>
    </div>
</div>

<!-- Боковая панель заметок  -->
    <div class="annotations-panel" id="annotationsPanel" style="display: none;">
        <div class="panel-header">
            <h6><i class="fas fa-bookmark me-2"></i><?php echo __('reader_notes_quotes'); ?></h6>
            <button class="btn-close-panel" onclick="toggleAnnotationsPanel()">
                <i class="fas fa-times"></i>
            </button>
        </div>

        <div class="panel-search">
            <input type="text" id="searchAnnotations"
                   placeholder="<?php echo __('reader_search_notes'); ?>"
                   class="form-control form-control-sm">
        </div>

        <div class="panel-filters">
            <select id="filterType" class="form-select form-select-sm">
                <option value="all"><?php echo __('reader_all'); ?></option>
                <option value="quote">💬 <?php echo __('reader_quotes'); ?></option>
                <option value="note">📝 <?php echo __('reader_notes'); ?></option>
                <option value="highlight">🖍 <?php echo __('reader_highlights'); ?></option>
                <option value="bookmark">🔖 <?php echo __('reader_bookmarks'); ?></option>
            </select>
        </div>

        <div class="annotations-list" id="annotationsList">
            <div class="text-center text-muted py-4">
                <i class="fas fa-spinner fa-spin"></i> <?php echo __('reader_bookmarks_load'); ?>
            </div>
        </div>

        <div class="panel-footer">
            <div class="annotation-stats">
                <span class="badge bg-warning" title="<?php echo __('reader_quotes'); ?>">
                    <i class="fas fa-quote-left"></i> <span id="quotesCount">0</span>
                </span>
                <span class="badge bg-info" title="<?php echo __('reader_notes'); ?>">
                    <i class="fas fa-sticky-note"></i> <span id="notesCount">0</span>
                </span>
                <span class="badge bg-success" title="<?php echo __('reader_highlights'); ?>">
                    <i class="fas fa-highlighter"></i> <span id="highlightsCount">0</span>
                </span>
            </div>
            <button class="btn btn-sm btn-outline-primary w-100 mt-2" onclick="exportAnnotations()">
                <i class="fas fa-download me-1"></i> <?php echo __('reader_export'); ?>
            </button>
        </div>


    </div>

<!-- Модальное окно «Читать дальше по серии» -->
<?php if ($seriesNeighbors['next']) { ?>
<div class="modal fade" id="nextBookModal" tabindex="-1" aria-labelledby="nextBookModalLabel" aria-hidden="true">
    <div class="modal-dialog modal-dialog-centered">
        <div class="modal-content">
            <div class="modal-header">
                <h5 class="modal-title" id="nextBookModalLabel">
                    <i class="fas fa-book-reader me-2"></i><?php echo __('reader_finished_title'); ?>
                </h5>
                <button type="button" class="btn-close" data-bs-dismiss="modal"
                        aria-label="<?php echo htmlspecialchars(__('close'), ENT_QUOTES, 'UTF-8'); ?>"></button>
            </div>
            <div class="modal-body">
                <p class="mb-3"><?php echo __('reader_finished_next'); ?></p>
                <div class="next-book-preview">
                    <div class="next-book-title">
                        <span id="nextBookTitle"></span>
                        <span class="badge bg-secondary ms-1" id="nextBookFormat" style="display:none;"></span>
                    </div>
                    <div class="next-book-series text-muted small" id="nextBookSeries"></div>
                </div>
            </div>
            <div class="modal-footer">
                <button type="button" class="btn btn-outline-secondary" data-bs-dismiss="modal">
                    <?php echo __('reader_stay'); ?>
                </button>
                <a href="#" id="nextBookGo" class="btn btn-primary">
                    <i class="fas fa-step-forward me-1"></i><?php echo __('reader_go_next'); ?>
                </a>
            </div>
        </div>
    </div>
</div>
<?php } ?>

<script>
// ============================================
// ГЛОБАЛЬНЫЕ ПЕРЕМЕННЫЕ
// ============================================

let currentPage = <?php echo $page; ?>;
let totalPages = 1;
let fontSize = 100;
let readerFrame = document.getElementById('readerFrame');
let navigationTimeout;
let settingsVisible = false;
let pageLoadTime = Date.now();
let saveIndicatorTimeout = null;
let isReaderReady = false;

// Следующая книга серии (кросс-форматный переход). Данные приходят с сервера,
// чтобы ридер мог предложить продолжить серию после дочитывания книги.
const seriesNext = <?php echo json_encode(
    $seriesNeighbors['next'] ? [
        'id' => (int) $seriesNeighbors['next']['id'],
        'title' => (string) ($seriesNeighbors['next']['title'] ?: ''),
        'file_type' => strtoupper((string) ($seriesNeighbors['next']['file_type'] ?? '')),
    ] : null,
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
); ?>;
const seriesPrimaryName = <?php echo json_encode(
    (string) ($seriesNeighbors['series']['name'] ?? ''),
    JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT
); ?>;
let nextOfferShown = false;

// Translations for JavaScript
const readerTranslations = {
    loading: '<?php echo __('reader_loading'); ?>',
    page: '<?php echo __('reader_page'); ?>',
    of: '<?php echo __('of'); ?>'
};

console.log('Reader initialized with page:', currentPage);

function addBookmark() {
    if (!isReaderReady || totalPages <= 1) { // <-- ПРОВЕРКА
        alert('Пожалуйста, подождите, книга еще загружается...');
        return;
    }
    const bookId = <?php echo $bookId; ?>;
    const pageNumber = getCurrentPageNumber();
    const percentage = getCurrentPercentage();
    const note = prompt('<?php echo __('bookmark_name'); ?>', '<?php echo __('bookmarks'); ?>');

    if (note === null) return;

    const fingerprint = getDeviceFingerprint();

    fetch('./api/bookmarks.php', {
        method: 'POST',
        headers: {
            'Content-Type': 'application/x-www-form-urlencoded',
        },
        body: new URLSearchParams({
            action: 'add',
            book_id: bookId,
            page_number: pageNumber,
            percentage: percentage,
            note: note,
            fingerprint: fingerprint,
            cfi_range: '' // для FB2 оставляем пустым
        })
    })
    .then(response => response.json())
    .then(data => {
        if (data.success) {
            alert('<?php echo __('bookmark_add'); ?>');
            location.reload(); // обновляем страницу для отображения новой закладки
        } else {
            alert('<?php echo __('bookmark_error'); ?>' + data.message);
        }
    })
    .catch(error => {
        console.error('Error:', error);
        alert('<?php echo __('bookmark_msg'); ?>');
    });
}

function getDeviceFingerprint() {
    // Получаем fingerprint из куки
    const match = document.cookie.match(/device_fp=([^;]+)/);
    return match ? match[1] : null;
}

function getCurrentPageNumber() {
    // Получаем текущую страницу из URL или из iframe
    const urlParams = new URLSearchParams(window.location.search);
    return parseInt(urlParams.get('page')) || 1;
}

function getCurrentPercentage() {
    // Вычисляем процент на основе текущей страницы и общего количества
    const totalPages = <?php echo $totalPages ?? 100; ?>;
    const currentPage = getCurrentPageNumber();
    return Math.round((currentPage / totalPages) * 100);
}

// ============================================
// РАБОТА С ПАГИНАЦИЕЙ
// ============================================

function updatePageInfo() {
    document.getElementById('pageInfo').textContent =
        readerTranslations.page + ' ' + currentPage + ' ' + readerTranslations.of + ' ' + totalPages;

    // Обновляем URL
    const url = new URL(window.location.href);
    url.searchParams.set('page', currentPage);
    window.history.replaceState({}, '', url);
}

function nextPage() {
    if (!readerFrame || !readerFrame.contentWindow) return;
    if (currentPage >= totalPages) return;

    // НЕ меняем currentPage здесь — ждём сообщения от iframe
    readerFrame.contentWindow.postMessage({
        type: 'navigate',
        direction: 'next'
    }, '*');
}

function prevPage() {
    if (!readerFrame || !readerFrame.contentWindow) return;
    if (currentPage <= 1) return;

    // НЕ меняем currentPage здесь
    readerFrame.contentWindow.postMessage({
        type: 'navigate',
        direction: 'prev'
    }, '*');
}

// ============================================
// ОБРАБОТКА СООБЩЕНИЙ ОТ IFRAME
// ============================================

window.addEventListener('message', function(event) {
    // Проверяем происхождение
    if (event.origin !== window.location.origin) {
        return;
    }

    console.log('Message from iframe:', event.data);

if (event.data.type === 'ready') {
        console.log('Reader ready, sending init...');
        isReaderReady = true; // <-- УСТАНАВЛИВАЕМ ФЛАГ
        if (readerFrame && readerFrame.contentWindow) {
            readerFrame.contentWindow.postMessage({
                type: 'init',
                fontSize: fontSize,
                theme: document.body.classList.contains('dark-theme'),
                fontFamily: document.getElementById('fontFamily')?.value || 'default',
                lineHeight: document.getElementById('lineHeight')?.value || '1.5',
                margin: document.getElementById('margin')?.value || '20'
            }, '*');
        }
    }

    // Пагинация
    if (event.data.type === 'pagination') {
        currentPage = event.data.currentPage || 1;
        totalPages = event.data.totalPages || 1;
            if (event.data.percentage !== undefined) {
        currentPercentage = event.data.percentage;  // <-- сохраняем
    }
        updatePageInfo();
        console.log(`Pagination update: page ${currentPage} of ${totalPages}`);

        // Достигли последней страницы — фиксируем 100% и метку «Прочитано»
        if (totalPages > 1 && currentPage >= totalPages && !readBadgeShown) {
            saveProgressToServer(<?php echo $bookId; ?>, {
                page: totalPages,
                percentage: 100,
                cfi: 'epubcfi(/end/' + totalPages + ')'
            }, 0);
        }

        if (navigationTimeout) {
            clearTimeout(navigationTimeout);
        }
    }

    if (event.data.type === 'swipe') {
    if (event.data.direction === 'next') nextPage();
    else if (event.data.direction === 'prev') prevPage();
    return;
}

    // Сохранить прогресс
    if (event.data.type === 'saveProgress') {
        console.log('Saving progress from iframe:', event.data);
        saveProgressToServer(
            event.data.bookId || <?php echo $bookId; ?>,
            event.data.position || { page: event.data.page || currentPage },
            event.data.duration || 0
        );
    }

    // Страница загружена
    if (event.data.type === 'pageLoaded') {
        updateReadingStats(event.data.page, event.data.totalPages);
        if (event.data.page) {
            currentPage = event.data.page;
            updatePageInfo();
        }
    }

    // Активность чтения
    if (event.data.type === 'readingActivity') {
        updateActivityStatus(event.data.active, event.data.page);
    }

    if (event.data.type === 'createAnnotation') {
    console.log('Creating annotation:', event.data);

    const formData = new FormData();
    formData.append('action', 'create_annotation');
    formData.append('book_id', event.data.bookId || <?php echo $bookId; ?>);
    formData.append('type', event.data.annotationType);
    formData.append('page_number', event.data.position?.page || 1);
    formData.append('percentage', event.data.position?.percentage || 0);
    formData.append('cfi_range', event.data.position?.cfi || '');
    formData.append('selected_text', event.data.selectedText || '');
    formData.append('note', event.data.note || '');
    formData.append('color', event.data.color || 'yellow');
    formData.append('fingerprint', getFingerprint());

    fetch('./api/bookmarks.php', {
        method: 'POST',
        body: formData
    })
    .then(r => r.json())
    .then(data => {
        if (data.success) {
            // Обновляем панель если открыта
            if (annotationsPanelOpen) {
                loadAnnotations();
            }
        } else {
            console.error('Failed to create annotation:', data.message);
        }
    })
    .catch(err => console.error('Error:', err));
}


});

// ============================================
// РАБОТА С НАСТРОЙКАМИ
// ============================================

function changeFontSize(delta) {
    fontSize = Math.max(70, Math.min(200, fontSize + delta * 10));
    document.getElementById('fontSizeDisplay').textContent = fontSize + '%';

    if (readerFrame && readerFrame.contentWindow) {
        readerFrame.contentWindow.postMessage({
            type: 'fontSize',
            size: fontSize
        }, '*');
    }

    document.cookie = 'reader_font_size=' + fontSize + '; path=/; max-age=31536000';
}

function changeFontFamily(fontFamily) {
    if (readerFrame && readerFrame.contentWindow) {
        readerFrame.contentWindow.postMessage({
            type: 'fontFamily',
            family: fontFamily
        }, '*');
    }
    document.cookie = 'reader_font_family=' + fontFamily + '; path=/; max-age=31536000';
}

function changeLineHeight(lineHeight) {
    if (readerFrame && readerFrame.contentWindow) {
        readerFrame.contentWindow.postMessage({
            type: 'lineHeight',
            height: lineHeight
        }, '*');
    }
    document.cookie = 'reader_line_height=' + lineHeight + '; path=/; max-age=31536000';
}

function changeMargin(margin) {
    if (readerFrame && readerFrame.contentWindow) {
        readerFrame.contentWindow.postMessage({
            type: 'margin',
            margin: margin
        }, '*');
    }
    document.cookie = 'reader_margin=' + margin + '; path=/; max-age=31536000';
}

function toggleTheme() {
    document.body.classList.toggle('dark-theme');
    const isDark = document.body.classList.contains('dark-theme');

    if (readerFrame && readerFrame.contentWindow) {
        readerFrame.contentWindow.postMessage({
            type: 'theme',
            dark: isDark
        }, '*');
    }

    const themeBtn = document.querySelector('[onclick="toggleTheme()"] i');
    if (themeBtn) {
        themeBtn.className = isDark ? 'fas fa-sun' : 'fas fa-moon';
    }

    document.cookie = 'reader_dark_theme=' + (isDark ? '1' : '0') + '; path=/; max-age=31536000';
}

function toggleSettings() {
    const panel = document.getElementById('settingsPanel');
    settingsVisible = panel.style.display !== 'block';
    panel.style.display = settingsVisible ? 'block' : 'none';
}

function toggleFullscreen() {
    const readerWrapper = document.querySelector('.reader-wrapper');

    if (!readerWrapper) {
        console.error('Reader wrapper not found');
        return;
    }

    if (!document.fullscreenElement) {
        if (readerWrapper.requestFullscreen) {
            readerWrapper.requestFullscreen();
        } else if (readerWrapper.webkitRequestFullscreen) {
            readerWrapper.webkitRequestFullscreen();
        } else if (readerWrapper.msRequestFullscreen) {
            readerWrapper.msRequestFullscreen();
        }

        const btn = document.querySelector('[onclick="toggleFullscreen()"] i');
        if (btn) {
            btn.className = 'fas fa-compress';
        }
    } else {
        if (document.exitFullscreen) {
            document.exitFullscreen();
        } else if (document.webkitExitFullscreen) {
            document.webkitExitFullscreen();
        } else if (document.msExitFullscreen) {
            document.msExitFullscreen();
        }

        const btn = document.querySelector('[onclick="toggleFullscreen()"] i');
        if (btn) {
            btn.className = 'fas fa-expand';
        }
    }
}

// Следим за изменением полноэкранного режима
document.addEventListener('fullscreenchange', updateFullscreenButton);
document.addEventListener('webkitfullscreenchange', updateFullscreenButton);
document.addEventListener('msfullscreenchange', updateFullscreenButton);

function updateFullscreenButton() {
    const btn = document.querySelector('[onclick="toggleFullscreen()"] i');
    if (!btn) return;

    if (document.fullscreenElement) {
        btn.className = 'fas fa-compress';
    } else {
        btn.className = 'fas fa-expand';
    }
}

// ============================================
// РАБОТА С ЗАКЛАДКАМИ
// ============================================

function getFingerprint() {
    const match = document.cookie.match(/device_fp=([^;]+)/);
    return match ? match[1] : null;
}

function updateReadingStats(page, totalPages) {
    console.log('Reading stats:', { page, totalPages });
    if (page) {
        currentPage = page;
        updatePageInfo();
    }
}

function updateActivityStatus(active, page) {
    const indicator = document.getElementById('activity-indicator');
    if (indicator) {
        indicator.style.color = active ? '#28a745' : '#6c757d';
        indicator.textContent = active ? '<?php echo __('read_book'); ?>' : '<?php echo __('read_book_pause'); ?>';
    }
}

function saveProgressToServer(bookId, position, duration) {
    if (!isReaderReady || totalPages <= 1) { // <-- ПРОВЕРКА
        console.log('Progress not saved: reader not ready or totalPages unknown.');
        return;
    }

    const fingerprint = getFingerprint();
    if (!fingerprint) {
        console.error('Fingerprint not found');
        return;
    }

    // Используем номер страницы из position или currentPage
    const page = position.page || currentPage || 1;
    const percentage = position.percentage || Math.round((page / totalPages) * 100) || 1;

    const apiUrl = './api/bookmarks.php';

    console.log('=== SAVING PROGRESS ===');
    console.log('URL:', apiUrl);
    console.log('Book ID:', bookId);
    console.log('Page:', page);
    console.log('Percentage:', percentage);
    console.log('Fingerprint:', fingerprint);

    const formData = new FormData();
    formData.append('action', 'save_progress');
    formData.append('book_id', String(bookId));
    formData.append('cfi_range', position.cfi || 'epubcfi(/test/' + page + ')');
    formData.append('page_number', String(page));
    formData.append('percentage', String(percentage));
    formData.append('duration', String(duration || 0));
    formData.append('fingerprint', fingerprint);

    fetch(apiUrl, {
        method: 'POST',
        body: formData
    })
    .then(response => {
        if (!response.ok) {
            throw new Error('HTTP error: ' + response.status);
        }
        return response.json();
    })
    .then(data => {
        console.log('Save response:', data);
        if (data.success) {
            showSaveIndicator(true);
            if (data.is_read) {
                showReadBadge();
            }
        } else {
            console.error('Save failed:', data.message);
            showSaveIndicator(false);
        }
    })
    .catch(error => {
        console.error('Network error:', error);
        showSaveIndicator(false);
    });
}

function showSaveIndicator(success) {
    const indicator = document.getElementById('save-indicator');
    if (!indicator) return;

    indicator.textContent = success ? '<?php echo __('save_bookmark'); ?>' : '<?php echo __('bookmark_error_'); ?>';
    indicator.style.color = success ? '#28a745' : '#dc3545';
    indicator.style.opacity = '1';

    clearTimeout(saveIndicatorTimeout);
    saveIndicatorTimeout = setTimeout(() => {
        indicator.style.opacity = '0';
    }, 2000);
}

// ============================================
// ОТМЕТКА «ПРОЧИТАНО»
// ============================================
let readBadgeShown = <?php echo $isRead ? 'true' : 'false'; ?>;

function showReadBadge() {
    const badge = document.getElementById('readBadge');
    if (badge) {
        badge.style.display = '';
    }

    if (!readBadgeShown) {
        readBadgeShown = true;
        if (seriesNext) {
            // Есть следующая книга серии — предлагаем перейти к ней.
            offerNextBook();
        } else if (typeof showNotification === 'function') {
            showNotification('<?php echo addslashes(__('read_finished')); ?>', 'success');
        }
    }
}

// Предложение перейти к следующей книге серии. Переход кросс-форматный:
// reader.php сам откроет книгу в нужном формате (fb2/epub/pdf).
function offerNextBook() {
    if (nextOfferShown || !seriesNext) return;
    nextOfferShown = true;

    const titleEl = document.getElementById('nextBookTitle');
    if (titleEl) titleEl.textContent = seriesNext.title || '<?php echo addslashes(__('book_untitled')); ?>';

    const seriesEl = document.getElementById('nextBookSeries');
    if (seriesEl && seriesPrimaryName) seriesEl.textContent = seriesPrimaryName;

    const formatEl = document.getElementById('nextBookFormat');
    if (formatEl && seriesNext.file_type) {
        formatEl.textContent = seriesNext.file_type;
        formatEl.style.display = '';
    }

    const goEl = document.getElementById('nextBookGo');
    if (goEl) goEl.href = 'reader.php?id=' + encodeURIComponent(seriesNext.id);

    const modalEl = document.getElementById('nextBookModal');
    if (modalEl && typeof bootstrap !== 'undefined' && bootstrap.Modal) {
        bootstrap.Modal.getOrCreateInstance(modalEl).show();
    }
}

// ============================================
// ЗАГРУЗКА СОХРАНЕННЫХ НАСТРОЕК
// ============================================

(function() {
    const cookies = document.cookie.split(';').reduce((acc, cookie) => {
        const [key, value] = cookie.trim().split('=');
        acc[key] = value;
        return acc;
    }, {});

    if (cookies.reader_font_size) {
        fontSize = parseInt(cookies.reader_font_size);
        const fontSizeDisplay = document.getElementById('fontSizeDisplay');
        if (fontSizeDisplay) fontSizeDisplay.textContent = fontSize + '%';
    }

    // Безопасная установка значений — только если элементы существуют
    if (cookies.reader_font_family) {
        const fontFamilyEl = document.getElementById('fontFamily');
        if (fontFamilyEl) fontFamilyEl.value = cookies.reader_font_family;
    }

    if (cookies.reader_line_height) {
        const lineHeightEl = document.getElementById('lineHeight');
        if (lineHeightEl) lineHeightEl.value = cookies.reader_line_height;
    }

    if (cookies.reader_margin) {
        const marginEl = document.getElementById('margin');
        if (marginEl) marginEl.value = cookies.reader_margin;
    }

    if (cookies.reader_dark_theme === '1') {
        document.body.classList.add('dark-theme');
        const themeBtn = document.querySelector('[onclick="toggleTheme()"] i');
        if (themeBtn) themeBtn.className = 'fas fa-sun';
    }
})();

// ============================================
// КЛАВИШИ НАВИГАЦИИ
// ============================================

document.addEventListener('keydown', function(e) {
    if (e.target.tagName === 'INPUT' || e.target.tagName === 'TEXTAREA') {
        return;
    }

    if (e.key === 'ArrowRight') {
        nextPage();
        e.preventDefault();
    } else if (e.key === 'ArrowLeft') {
        prevPage();
        e.preventDefault();
    } else if (e.key === '+' || e.key === '=') {
        changeFontSize(1);
        e.preventDefault();
    } else if (e.key === '-' || e.key === '_') {
        changeFontSize(-1);
        e.preventDefault();
    } else if (e.key === 'f' || e.key === 'F') {
        toggleFullscreen();
        e.preventDefault();
    } else if (e.key === 's' || e.key === 'S') {
        toggleSettings();
        e.preventDefault();
    } else if (e.key === 't' || e.key === 'T') {
        toggleTheme();
        e.preventDefault();
    } else if (e.key === 'Escape') {
        if (document.fullscreenElement) {
            toggleFullscreen();
        }
        if (settingsVisible) {
            toggleSettings();
        }
    }
});

// ============================================
// ИНИЦИАЛИЗАЦИЯ
// ============================================

window.addEventListener('load', function() {
    updateFullscreenButton();
    updatePageInfo();
    console.log('Reader fully loaded, page:', currentPage);

    // Сохраняем прогресс через 5 секунд после загрузки,
    // но только если ридер уже готов
    setTimeout(() => {
        if (isReaderReady && totalPages > 1) {
            saveProgressToServer(<?php echo $bookId; ?>, {
                page: currentPage,
                percentage: Math.round((currentPage / totalPages) * 100) || 1,
                cfi: 'epubcfi(/init/' + currentPage + ')'
            }, 0);
        }
    }, 5000);
});


// боковая панель

// ===== ПАНЕЛЬ АННОТАЦИЙ =====
let annotationsPanelOpen = false;

function toggleAnnotationsPanel() {
    console.log('toggleAnnotationsPanel called');

    const panel = document.getElementById('annotationsPanel');
    if (!panel) {
        console.error('Annotations panel not found!');
        return;
    }

    annotationsPanelOpen = !annotationsPanelOpen;
    console.log('Panel state:', annotationsPanelOpen ? 'open' : 'closed');

    if (annotationsPanelOpen) {
        panel.classList.add('open');
        panel.style.display = 'flex'; // Явно показываем
        loadAnnotations();
    } else {
        panel.classList.remove('open');
        setTimeout(() => {
            panel.style.display = 'none';
        }, 300);
    }
}

// Загрузка аннотаций
async function loadAnnotations() {
    const list = document.getElementById('annotationsList');
    const bookId = <?php echo $bookId; ?>;
    const filterType = document.getElementById('filterType').value;

    list.innerHTML = '<div class="text-center text-muted py-4"><i class="fas fa-spinner fa-spin"></i> Загрузка...</div>';

    try {
        const response = await fetch(`./api/bookmarks.php`, {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
                action: 'get_annotations',
                book_id: bookId,
                type: filterType,
                fingerprint: getFingerprint()
            })
        });

        const data = await response.json();

        if (data.success && data.annotations) {
            renderAnnotations(data.annotations);
            updateAnnotationCounts(data.annotations);
        } else {
            list.innerHTML = '<div class="text-center text-muted py-4"><?php echo addslashes(__('no_notes_book')); ?></div>';
        }
    } catch (error) {
        console.error('Error loading annotations:', error);
        list.innerHTML = '<div class="text-center text-danger py-4"><?php echo addslashes(__('loading_error')); ?></div>';
    }
}

// Отрисовка аннотаций
function renderAnnotations(annotations) {
    const list = document.getElementById('annotationsList');

    if (annotations.length === 0) {
        list.innerHTML = `
            <div class="text-center text-muted py-5">
                <i class="fas fa-bookmark fa-3x mb-3"></i>
                <p>'<?php echo addslashes(__('no_notes_book')); ?>'</p>
                <small>'<?php echo addslashes(__('highlight_note')); ?>'</small>
            </div>
        `;
        return;
    }

    const icons = {
        'quote': 'fa-quote-left',
        'note': 'fa-sticky-note',
        'highlight': 'fa-highlighter',
        'bookmark': 'fa-bookmark'
    };

    list.innerHTML = annotations.map(ann => `
        <div class="annotation-item type-${ann.type}"
             data-id="${ann.id}"
             onclick="goToAnnotation(${ann.page_number})">
            <div class="annotation-text">
                <i class="fas ${icons[ann.type]} me-1"></i>
                ${ann.selected_text ?
                    `"${ann.selected_text.substring(0, 100)}${ann.selected_text.length > 100 ? '...' : ''}"` :
                    (ann.note || 'Без текста')}
            </div>
            ${ann.note && ann.type !== 'note' ?
                `<div class="annotation-note small text-muted mt-1">${ann.note}</div>` : ''}
            <div class="annotation-meta">
                <span>
                    <i class="fas fa-file-alt me-1"></i>
                   <?php echo __('reader_page'); ?> ${ann.page_number} (${Math.round(ann.percentage)}%)
                </span>
                <div class="annotation-actions">
                    <button class="btn btn-sm btn-outline-danger"
                            onclick="event.stopPropagation(); deleteAnnotation(${ann.id})">
                        <i class="fas fa-trash"></i>
                    </button>
                </div>
            </div>
        </div>
    `).join('');
}

// Обновление счётчиков
function updateAnnotationCounts(annotations) {
    const counts = {
        quote: annotations.filter(a => a.type === 'quote').length,
        note: annotations.filter(a => a.type === 'note').length,
        highlight: annotations.filter(a => a.type === 'highlight').length
    };

    document.getElementById('quotesCount').textContent = counts.quote;
    document.getElementById('notesCount').textContent = counts.note;
    document.getElementById('highlightsCount').textContent = counts.highlight;

    // Обновляем бейдж
    const total = counts.quote + counts.note + counts.highlight;
    const badge = document.getElementById('annotationBadge');
    if (total > 0) {
        badge.style.display = 'flex';
        badge.textContent = total;
    } else {
        badge.style.display = 'none';
    }
}

// Переход к аннотации
function goToAnnotation(page) {
    const readerFrame = document.getElementById('readerFrame');
    if (readerFrame && readerFrame.contentWindow) {
        readerFrame.contentWindow.postMessage({
            type: 'navigate',
            page: page
        }, '*');
    }

    // Закрываем панель на мобильных
    if (window.innerWidth < 768) {
        toggleAnnotationsPanel();
    }
}

// Удаление аннотации
async function deleteAnnotation(id) {
    if (!confirm('<?php echo addslashes(__('delete_note')); ?>')) return;

    try {
        const response = await fetch('./api/bookmarks.php', {
            method: 'POST',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded' },
            body: new URLSearchParams({
                action: 'delete',
                bookmark_id: id,
                fingerprint: getFingerprint()
            })
        });

        const data = await response.json();
        if (data.success) {
            showNotification('<?php echo addslashes(__('note_deleted')); ?>', 'info');
            loadAnnotations();
        }
    } catch (error) {
        console.error('Error deleting annotation:', error);
    }
}

// Экспорт аннотаций
function exportAnnotations() {
    const bookId = <?php echo $bookId; ?>;
    window.open(`./api/bookmarks.php?action=export_annotations&book_id=${bookId}&format=markdown`, '_blank');
}

// Поиск по аннотациям
document.getElementById('searchAnnotations')?.addEventListener('input', debounce(function(e) {
    const query = e.target.value.toLowerCase();
    const items = document.querySelectorAll('.annotation-item');

    items.forEach(item => {
        const text = item.textContent.toLowerCase();
        item.style.display = text.includes(query) ? 'block' : 'none';
    });
}, 300));

// Фильтр по типу
document.getElementById('filterType')?.addEventListener('change', function() {
    loadAnnotations();
});

// Debounce функция
function debounce(func, wait) {
    let timeout;
    return function executedFunction(...args) {
        clearTimeout(timeout);
        timeout = setTimeout(() => func.apply(this, args), wait);
    };
}

</script>

<link rel="stylesheet" href="<?php echo $basePath; ?>/css/reader.css?v=<?php echo @filemtime(__DIR__ . '/css/reader.css'); ?>">

<?php require 'templates/footer.php'; ?>
