<?php
// api/read_fb2.php - исправленная версия с поддержкой стихов

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/SecurityHelper.php';
require_once __DIR__ . '/../init.php';

$db = Database::getInstance();

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    http_response_code(400);
    exit('Invalid book ID');
}

$bookId = intval($_GET['id']);
$book = $db->getBook($bookId);

if (!$book) {
    http_response_code(404);
    exit('Book not found');
}

$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
$selectedEncoding = $_GET['encoding'] ?? $_COOKIE['reader_encoding'] ?? 'auto';

$scriptPath = $_SERVER['SCRIPT_NAME'];
$basePath = rtrim(dirname(dirname($scriptPath)), '/');

$content = getBookContent($book);
if (!$content) {
    http_response_code(500);
    exit('Cannot read book file');
}

// Обработка кодировки
$selectedEncoding = $_GET['encoding'] ?? $_COOKIE['reader_encoding'] ?? 'auto';
$availableEncodings = [
    'auto' => __('auto_detection'),
    'utf-8' => 'UTF-8',
    'windows-1251' => 'Windows-1251',
    'koi8-r' => 'KOI8-R',
    'cp866' => 'CP866',
    'iso-8859-5' => 'ISO-8859-5',
];

if ('auto' !== $selectedEncoding) {
    $converted = @iconv($selectedEncoding, 'UTF-8//IGNORE', $content);
    if ($converted) {
        $content = $converted;
    }
} else {
    $detected = mb_detect_encoding($content, ['UTF-8', 'Windows-1251', 'KOI8-R', 'CP866', 'ISO-8859-5'], true);
    if ($detected && 'UTF-8' !== $detected) {
        $content = mb_convert_encoding($content, 'UTF-8', $detected);
    }
}

$fontSize = isset($_COOKIE['reader_font_size']) ? intval($_COOKIE['reader_font_size']) : 100;
$fontSize = max(70, min(200, $fontSize));
$fontFamily = $_COOKIE['reader_font_family'] ?? 'default';
$lineHeight = $_COOKIE['reader_line_height'] ?? '1.5';
$margin = isset($_COOKIE['reader_margin']) ? intval($_COOKIE['reader_margin']) : 20;
$deviceWidth = isset($_COOKIE['device_width']) && intval($_COOKIE['device_width']) > 0
    ? intval($_COOKIE['device_width'])
    : 800;

$fontFamilyMap = [
    'default'    => '"Georgia", "Times New Roman", serif',
    'serif'      => '"Georgia", "Times New Roman", serif',
    'sans-serif' => '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif',
    'monospace'  => '"Courier New", Courier, monospace',
];
$fontFamilyCss = $fontFamilyMap[$fontFamily] ?? $fontFamilyMap['default'];

$pages = splitIntoPages($content);
$totalPages = count($pages);

if ($page > $totalPages) {
    $page = $totalPages;
}

$pageContent = $pages[$page - 1] ?? '';

// Загружаем подсветки
$highlights = [];
try {
    $fingerprint = $_COOKIE['device_fp'] ?? '';
    if (!empty($fingerprint)) {
        $stmt = $db->getConnection()->prepare("
            SELECT id, selected_text, color, page_number, note, cfi_range
            FROM bookmarks
            WHERE user_fingerprint = :fingerprint
              AND book_id = :book_id
              AND type = 'highlight'
              AND is_deleted = 0
              AND page_number = :page_number
        ");
        $stmt->execute([
            ':fingerprint' => $fingerprint,
            ':book_id' => $bookId,
            ':page_number' => $page,
        ]);
        $highlights = $stmt->fetchAll();
    }
} catch (Exception $e) {
    error_log('Error loading highlights: ' . $e->getMessage());
}

// Применяем подсветки
if (!empty($highlights)) {
    foreach ($highlights as $highlight) {
        $selectedText = trim($highlight['selected_text']);
        $color = $highlight['color'] ?? 'yellow';
        // Цвет приходит из БД — оставляем только безопасные символы,
        // чтобы исключить разрыв атрибута class.
        $color = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) $color);
        if ('' === $color) {
            $color = 'yellow';
        }
        $note = $highlight['note'] ?? '';

        if (empty($selectedText)) {
            continue;
        }

        $pattern = '/' . preg_quote($selectedText, '/') . '/u';
        $replacement = '<span class="highlight-' . $color . '" data-annotation-id="' . $highlight['id'] . '" data-note="' . htmlspecialchars($note, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($selectedText, ENT_QUOTES, 'UTF-8') . '</span>';
        $pageContent = preg_replace($pattern, $replacement, $pageContent, 1);
    }
}

// Санитизация итогового HTML (защита от stored XSS из содержимого книги).
$pageContent = SecurityHelper::getInstance()->sanitizeBookContent($pageContent);

header('Content-Type: text/html; charset=utf-8');
?>

<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo htmlspecialchars($book['title'] ?: __('book_untitled'), ENT_QUOTES, 'UTF-8') . ' - ' . __('book_read'); ?></title>


    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/reader_fb2.css">
    <style>
        body {
            font-family: <?php echo $fontFamilyCss; ?>;
            line-height: <?php echo htmlspecialchars($lineHeight, ENT_QUOTES, 'UTF-8'); ?>;
            font-size: <?php echo $fontSize; ?>%;
        }
        .reader-content {
            padding: 20px <?php echo 20 + $margin; ?>px;
        }
    </style>
    </head>
<body>


    <div class="reader-content">
        <!-- Заголовок книги -->
        <?php if (1 == $page) { ?>
        <div class="book-header">
            <div class="book-title"><?php echo htmlspecialchars($book['title'] ?: __('book_untitled'), ENT_QUOTES, 'UTF-8'); ?></div>
            <div class="book-author"><?php echo htmlspecialchars($book['author'] ?: __('book_unknown_author'), ENT_QUOTES, 'UTF-8'); ?></div>
        </div>
        <?php } ?>

        <!-- Содержимое страницы -->
        <div class="fb2-body">
            <?php echo $pageContent; ?>
        </div>

        <!-- Пагинация -->
        <div class="pagination-info">
            <span><?php echo __('page'); ?> <?php echo $page; ?> <?php echo __('of'); ?> <?php echo $totalPages; ?></span>
        </div>
    </div>

    <!-- Индикатор кодировки -->
    <div class="encoding-indicator" onclick="toggleEncodingMenu()">
        <i class="fas fa-language"></i>
        <?php echo $availableEncodings[$selectedEncoding] ?? $selectedEncoding; ?>
    </div>

    <!-- Меню выбора кодировки -->
    <div class="encoding-menu" id="encodingMenu">
        <h6><?php echo __('select_encoding'); ?></h6>
        <?php foreach ($availableEncodings as $enc => $name) { ?>
        <button onclick="changeEncoding('<?php echo $enc; ?>')"
                class="<?php echo $enc === $selectedEncoding ? 'active' : ''; ?>">
            <?php echo $name; ?>
        </button>
        <?php } ?>
    </div>

    <script>

    document.cookie = "device_width=" + window.innerWidth + "; path=/; max-age=86400";

    // --- ПАГИНАЦИЯ ---
    window.parent.postMessage({
        type: 'pagination',
        currentPage: <?php echo $page; ?>,
        totalPages: <?php echo $totalPages; ?>
    }, '*');

    function toggleEncodingMenu() {
        const menu = document.getElementById('encodingMenu');
        menu.classList.toggle('show');
    }

    document.addEventListener('click', function(event) {
        const menu = document.getElementById('encodingMenu');
        const indicator = document.querySelector('.encoding-indicator');

        if (!menu.contains(event.target) && !indicator.contains(event.target)) {
            menu.classList.remove('show');
        }
    });

    function changeEncoding(encoding) {
        document.cookie = 'reader_encoding=' + encoding + '; path=/; max-age=31536000';
        window.location.href = '?id=<?php echo $bookId; ?>&page=<?php echo $page; ?>&encoding=' + encoding;
    }

    // --- НАВИГАЦИЯ ---

function applyFontSize(size) {
    // size в процентах (70-200)
    document.body.style.fontSize = size + '%';
}

function applyFontFamily(family) {
    const map = {
        'default': '"Georgia", "Times New Roman", serif',
        'serif': '"Georgia", "Times New Roman", serif',
        'sans-serif': '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif',
        'monospace': '"Courier New", Courier, monospace'
    };
    const css = map[family] || map['default'];
    document.body.style.fontFamily = css;

    // Стихи тоже должны следовать шрифту
    document.querySelectorAll('.verse').forEach(el => {
        el.style.fontFamily = css;
    });
}

function applyLineHeight(height) {
    // height приходит как строка: '1.2', '1.5', '1.8', '2.0'
    document.body.style.lineHeight = height;

    // Обновляем внутренние элементы, у которых line-height задан явно
    document.querySelectorAll('.fb2-body p, .verse, .stanza').forEach(el => {
        el.style.lineHeight = height;
    });
}

function applyMargin(margin) {
    const px = parseInt(margin, 10) || 0;
    const container = document.querySelector('.reader-content');

    if (container) {

        // 1. Берем текущую ширину окна браузера (или screen.width, если нужен именно физический экран)
        const currentWidth = window.innerWidth - 200;

        // 2. Рассчитываем базовую ширину с учетом минимального системного отступа (например, 40px)
        const baseWidth = currentWidth - 40;

        // 3. Вычитаем пользовательский маргин с двух сторон, но не даем контенту сжаться меньше 300px
        const newWidth = Math.max(300, baseWidth - 2 * px);

        container.style.maxWidth = newWidth + 'px';
        //container.style.paddingLeft = '0';
        //container.style.paddingRight = '0';

    const padding = 20 + px;
    container.style.paddingLeft = padding + 'px';
    container.style.paddingRight = padding + 'px';

    }
}

function applyTheme(dark) {
    if (dark) {
        document.body.classList.add('dark-theme');
    } else {
        document.body.classList.remove('dark-theme');
    }
}


// ============================================
// СВАЙПЫ ДЛЯ МОБИЛЬНЫХ
// ============================================
let touchStartX = 0;
let touchStartY = 0;
const SWIPE_THRESHOLD = 50;  // минимальное расстояние свайпа, px

document.addEventListener('touchstart', function(e) {
    touchStartX = e.changedTouches[0].screenX;
    touchStartY = e.changedTouches[0].screenY;
}, { passive: true });

document.addEventListener('touchend', function(e) {
    const dx = e.changedTouches[0].screenX - touchStartX;
    const dy = e.changedTouches[0].screenY - touchStartY;

    // Игнорируем вертикальные свайпы (скролл)
    if (Math.abs(dy) > Math.abs(dx)) return;

    // Игнорируем свайпы, если пользователь выделял текст
    const selection = window.getSelection();
    if (selection && !selection.isCollapsed) return;

    // Игнорируем, если тап был по кнопке / ссылке
    if (e.target.closest('button, a, input, select, textarea')) return;

    if (dx > SWIPE_THRESHOLD) {
        // Свайп вправо - предыдущая страница
        console.log('[FB2] Swipe right - prev page');
        // Отправляем в родитель, чтобы он вызвал prevPage()
        window.parent.postMessage({ type: 'swipe', direction: 'prev' }, '*');
    } else if (dx < -SWIPE_THRESHOLD) {
        // Свайп влево - следующая
        console.log('[FB2] Swipe left - next page');
        window.parent.postMessage({ type: 'swipe', direction: 'next' }, '*');
    }
}, { passive: true });


    window.addEventListener('message', function(event) {
    const data = event.data || {};

    switch (data.type) {
        case 'navigate':
            if (data.direction === 'next' && <?php echo $page; ?> < <?php echo $totalPages; ?>) {
                window.location.href = '?id=<?php echo $bookId; ?>&page=' + (<?php echo $page; ?> + 1) + '&encoding=<?php echo $selectedEncoding; ?>';
            } else if (data.direction === 'prev' && <?php echo $page; ?> > 1) {
                window.location.href = '?id=<?php echo $bookId; ?>&page=' + (<?php echo $page; ?> - 1) + '&encoding=<?php echo $selectedEncoding; ?>';
            } else if (data.page) {
                // Прямой переход на страницу (из панели аннотаций)
                window.location.href = '?id=<?php echo $bookId; ?>&page=' + data.page + '&encoding=<?php echo $selectedEncoding; ?>';
            }
            break;

        case 'init':
            // Применяем все настройки сразу
            if (data.fontSize) applyFontSize(data.fontSize);
            if (data.fontFamily) applyFontFamily(data.fontFamily);
            if (data.lineHeight) applyLineHeight(data.lineHeight);
            if (data.margin) applyMargin(data.margin);
            if (data.theme !== undefined) applyTheme(data.theme);
            break;

        case 'fontSize':
            applyFontSize(data.size);
            document.cookie = 'reader_font_size=' + data.size + '; path=/; max-age=31536000';
            break;

        case 'fontFamily':
            applyFontFamily(data.family);
            document.cookie = 'reader_font_family=' + data.family + '; path=/; max-age=31536000';
            break;

        case 'lineHeight':
            applyLineHeight(data.height);
            document.cookie = 'reader_line_height=' + data.height + '; path=/; max-age=31536000';
            break;

        case 'margin':
            applyMargin(data.margin);
            document.cookie = 'reader_margin=' + data.margin + '; path=/; max-age=31536000';
            break;

        case 'theme':
            applyTheme(data.dark);
            break;
    }
});

    // --- СОХРАНЕНИЕ ПРОГРЕССА ---
    function getCurrentPosition() {
        return {
            cfi: generateCfi(<?php echo $page; ?>),
            page: <?php echo $page; ?>,
            totalPages: <?php echo $totalPages; ?>,
            percentage: Math.round((<?php echo $page; ?> / <?php echo $totalPages; ?>) * 100)
        };
    }

    function generateCfi(page) {
        return 'epubcfi(/6/4[book]!/4[body]/10[section]/2/1:' + page + ')';
    }

    function saveReadingProgress() {
        const position = getCurrentPosition();
        window.parent.postMessage({
            type: 'saveProgress',
            position: position,
            duration: 0,
            bookId: <?php echo $bookId; ?>
        }, '*');
    }

    let pageStartTime = Date.now();
    document.addEventListener('visibilitychange', function() {
        if (document.hidden) {
            saveReadingProgress();
        }
    });

    window.addEventListener('beforeunload', function() {
        saveReadingProgress();
    });

    let autoSaveInterval = setInterval(function() {
        saveReadingProgress();
    }, 30000);

    window.addEventListener('unload', function() {
        clearInterval(autoSaveInterval);
    });

    // --- МЕНЮ АННОТАЦИЙ ---
    document.addEventListener('contextmenu', function(e) {
        e.preventDefault();
        e.stopPropagation();

        const selection = window.getSelection();
        if (!selection || selection.isCollapsed) {
            return;
        }

        const selectedText = selection.toString().trim();
        if (selectedText.length > 0) {
            showQuickBookmarkButton(e.clientX, e.clientY, selectedText);
        }
    });

    function showQuickBookmarkButton(x, y, text) {
        const oldBtn = document.getElementById('quick-bookmark-btn');
        if (oldBtn) oldBtn.remove();

        const btn = document.createElement('div');
        btn.id = 'quick-bookmark-btn';
        btn.className = 'quick-bookmark-btn';
        btn.innerHTML = `
            <div class="annotation-toolbar">
                <button class="anno-btn" data-type="quote" title=<?php echo __('quote_q'); ?>>
                    <i class="fas fa-quote-left"></i>
                    <span><?php echo __('quote_q'); ?></span>
                </button>
                <button class="anno-btn" data-type="note" title=<?php echo __('note_q'); ?>>
                    <i class="fas fa-sticky-note"></i>
                    <span><?php echo __('note_q'); ?></span>
                </button>
                <button class="anno-btn" data-type="highlight" title=<?php echo __('highlight_q'); ?>>
                    <i class="fas fa-highlighter"></i>
                    <span><?php echo __('highlight_q'); ?></span>
                </button>
                <div class="color-picker">
                    <button class="color-btn" data-color="yellow" style="background:#fff59d" title=<?php echo __('highlight_yellow'); ?>"></button>
                    <button class="color-btn" data-color="green" style="background:#a5d6a7" title=<?php echo __('highlight_green'); ?>></button>
                    <button class="color-btn" data-color="blue" style="background:#90caf9" title=<?php echo __('highlight_blue'); ?>></button>
                    <button class="color-btn" data-color="pink" style="background:#f48fb1" title=<?php echo __('highlight_pink'); ?>></button>
                    <button class="color-btn" data-color="orange" style="background:#ffcc80" title=<?php echo __('highlight_orange'); ?>></button>
                </div>
                <span class="separator"></span>
                <button class="anno-btn" data-action="search" title=<?php echo __('highlight_search_book'); ?>>
                    <i class="fas fa-search"></i>
                    <span><?php echo __('search'); ?></span>
                </button>
                <button class="anno-btn" data-action="copy" title=<?php echo __('highlight_copy'); ?>>
                    <i class="fas fa-copy"></i>
                    <span><?php echo __('highlight_copy'); ?></span>
                </button>
            </div>
        `;

        const menuWidth = 520;
        const menuHeight = 60;
        let left = Math.min(x + 10, window.innerWidth - menuWidth - 10);
        let top = Math.min(y + 10, window.innerHeight - menuHeight - 10);

        if (y + menuHeight + 20 > window.innerHeight) {
            top = y - menuHeight - 10;
        }
        if (x + menuWidth + 20 > window.innerWidth) {
            left = x - menuWidth - 10;
        }

        btn.style.cssText = `
            position: fixed;
            top: ${Math.max(10, Math.min(top, window.innerHeight - menuHeight - 10))}px;
            left: ${Math.max(10, Math.min(left, window.innerWidth - menuWidth - 10))}px;
            background: #2c3e50;
            padding: 8px 12px;
            border-radius: 12px;
            z-index: 10000;
            box-shadow: 0 8px 30px rgba(0,0,0,0.4);
            animation: menuSlideUp 0.2s ease;
            backdrop-filter: blur(10px);
            border: 1px solid rgba(255,255,255,0.1);
        `;

        document.body.appendChild(btn);

        const highlightBtn = btn.querySelector('[data-type="highlight"]');
        if (highlightBtn) {
            highlightBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                e.preventDefault();
                const colorPicker = btn.querySelector('.color-picker');
                if (colorPicker) {
                    colorPicker.classList.toggle('show');
                }
            });
        }

        const colorBtns = btn.querySelectorAll('.color-btn');
        colorBtns.forEach(function(colorBtn) {
            colorBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                e.preventDefault();

                const color = this.dataset.color;
                const selection = window.getSelection();
                if (!selection || selection.isCollapsed) return;

                const selectedText = selection.toString().trim();
                if (selectedText.length === 0) return;

                const range = selection.getRangeAt(0);
                const success = applyHighlight(range, color);

                if (success) {
                    createAnnotation('highlight', selectedText, range, color);
                    showNotification('<?php echo addslashes(__('highlighting_applied')); ?>', 'success');
                } else {
                    showNotification('<?php echo addslashes(__('failed_highlighting')); ?>', 'error');
                }

                closeMenu(btn);
            });
        });

        const otherBtns = btn.querySelectorAll('.anno-btn:not([data-type="highlight"])');
        otherBtns.forEach(function(otherBtn) {
            otherBtn.addEventListener('click', function(e) {
                e.stopPropagation();
                e.preventDefault();

                const type = this.dataset.type;
                const action = this.dataset.action;

                const selection = window.getSelection();
                if (!selection || selection.isCollapsed) return;

                const selectedText = selection.toString().trim();
                if (selectedText.length === 0) return;

                const range = selection.getRangeAt(0);

                if (action === 'copy') {
                    navigator.clipboard.writeText(selectedText).then(() => {
                        showNotification('<?php echo addslashes(__('text_copied')); ?>', 'success');
                    }).catch(() => {
                        const textarea = document.createElement('textarea');
                        textarea.value = selectedText;
                        document.body.appendChild(textarea);
                        textarea.select();
                        document.execCommand('copy');
                        textarea.remove();
                        showNotification('<?php echo addslashes(__('text_copied')); ?>', 'success');
                    });
                    closeMenu(btn);
                    return;
                }

                if (action === 'search') {
                    window.parent.postMessage({
                        type: 'searchInBook',
                        query: selectedText
                    }, '*');
                    closeMenu(btn);
                    return;
                }

                if (type === 'note') {
                    const noteText = prompt('<?php echo addslashes(__('enter_note')); ?>', '');
                    if (noteText !== null && noteText.trim() !== '') {
                        createAnnotation('note', selectedText, range, null, noteText.trim());
                        showNotification('<?php echo addslashes(__('note_added')); ?>', 'success');
                    }
                    closeMenu(btn);
                    return;
                }

                if (type === 'quote') {
                    createAnnotation('quote', selectedText, range);
                    showNotification('<?php echo addslashes(__('quote_saved')); ?>', 'success');
                    closeMenu(btn);
                    return;
                }
            });
        });

        setTimeout(() => {
            document.addEventListener('click', function closeOnOutside(e) {
                if (!btn.contains(e.target)) {
                    closeMenu(btn);
                    document.removeEventListener('click', closeOnOutside);
                }
            });
        }, 100);

        document.addEventListener('keydown', function closeOnEscape(e) {
            if (e.key === 'Escape') {
                closeMenu(btn);
                document.removeEventListener('keydown', closeOnEscape);
            }
        });
    }

    function closeMenu(btn) {
        if (!btn) return;
        btn.style.animation = 'menuSlideDown 0.2s ease forwards';
        setTimeout(() => {
            if (btn.parentNode) {
                btn.remove();
            }
        }, 200);
    }

    function createAnnotation(type, selectedText, range, color = null, note = null) {
        const position = getCurrentPosition();

        window.parent.postMessage({
            type: 'createAnnotation',
            annotationType: type,
            position: position,
            selectedText: selectedText,
            color: color,
            note: note,
            bookId: <?php echo $bookId; ?>
        }, '*');
    }

    function applyHighlight(range, color) {
        try {
            if (!range || range.collapsed) return false;

            const hexColor = {
                'yellow': '#fff59d',
                'green': '#a5d6a7',
                'blue': '#90caf9',
                'pink': '#f48fb1',
                'orange': '#ffcc80'
            }[color] || '#fff59d';

            const span = document.createElement('span');
            span.className = 'highlight-' + color;
            span.dataset.annotationId = Date.now();
            span.style.cssText = `
                background-color: ${hexColor};
                padding: 1px 0;
                border-radius: 2px;
                cursor: pointer;
                transition: background-color 0.2s;
            `;

            try {
                range.surroundContents(span);
            } catch (e) {
                const fragment = range.extractContents();
                span.appendChild(fragment);
                range.insertNode(span);
            }

            return true;
        } catch (error) {
            console.error('Error applying highlight:', error);
            return false;
        }
    }

    function showNotification(message, type = 'info') {
        const notification = document.createElement('div');
        notification.textContent = message;

        const bgColors = {
            'success': '#28a745',
            'error': '#dc3545',
            'warning': '#ffc107',
            'info': '#17a2b8'
        };

        notification.style.cssText = `
            position: fixed;
            top: 20px;
            right: 20px;
            padding: 12px 24px;
            background: ${bgColors[type] || '#17a2b8'};
            color: ${type === 'warning' ? '#333' : 'white'};
            border-radius: 8px;
            box-shadow: 0 4px 12px rgba(0,0,0,0.3);
            z-index: 99999;
            font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif;
            font-size: 14px;
            animation: slideIn 0.3s ease;
            max-width: 400px;
        `;

        document.body.appendChild(notification);

        setTimeout(() => {
            notification.style.animation = 'slideOut 0.3s ease';
            setTimeout(() => notification.remove(), 300);
        }, 3000);
    }

    if (window.parent.document.body.classList.contains('dark-theme')) {
        document.body.classList.add('dark-theme');
    }

    window.parent.postMessage({
        type: 'pageLoaded',
        page: <?php echo $page; ?>,
        totalPages: <?php echo $totalPages; ?>
    }, '*');

    let lastActivity = Date.now();
    const activityEvents = ['scroll', 'click', 'mousemove', 'keydown'];

    activityEvents.forEach(eventType => {
        document.addEventListener(eventType, function() {
            lastActivity = Date.now();
        });
    });

    setInterval(function() {
        const now = Date.now();
        const inactiveTime = (now - lastActivity) / 1000;

        if (inactiveTime < 60) {
            window.parent.postMessage({
                type: 'readingActivity',
                active: true,
                page: <?php echo $page; ?>
            }, '*');
        }
    }, 30000);

    window.parent.postMessage({ type: 'ready' }, '*');

    </script>

    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/css/all.min.css">
</body>
</html>

<?php
exit;

/**
 * Получить содержимое книги.
 */
function getBookContent($book)
{
    if ($book['archive_path'] && $book['archive_internal_path']) {
        $zip = new ZipArchive();
        if (true === $zip->open($book['archive_path'])) {
            $content = $zip->getFromName($book['archive_internal_path']);
            $zip->close();

            return $content;
        }

        return false;
    }

    return @file_get_contents($book['file_path']);
}

/**
 * Разбить FB2 на страницы с сохранением форматирования.
 */
function splitIntoPages($content)
{
    error_log('=== START splitIntoPages (improved) ===');

    $images = [];
    $coverId = null;

    // 1. БЕЗОПАСНЫЙ СБОР КАРТИНОК
    libxml_use_internal_errors(true);
    $dom = new DOMDocument();
    $dom->loadXML($content, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);

    $binaryTags = $dom->getElementsByTagName('binary');
    foreach ($binaryTags as $binary) {
        $id = $binary->getAttribute('id');
        $mimeType = $binary->getAttribute('content-type');
        $base64Data = preg_replace('/\s+/', '', $binary->nodeValue);
        $data = base64_decode($base64Data);

        if ($id && false !== $data && strlen($data) > 0) {
            $images[$id] = [
                'mime' => $mimeType ?: 'image/jpeg',
                'base64' => base64_encode($data),
            ];
        }
    }

    // 2. ОПРЕДЕЛЯЕМ ОБЛОЖКУ
    $coverpageTags = $dom->getElementsByTagName('coverpage');
    if ($coverpageTags->length > 0) {
        $coverImageTags = $coverpageTags->item(0)->getElementsByTagName('image');
        if ($coverImageTags->length > 0) {
            $href = $coverImageTags->item(0)->getAttribute('href');
            if (empty($href)) {
                foreach ($coverImageTags->item(0)->attributes as $attr) {
                    if (false !== strpos($attr->nodeName, 'href')) {
                        $href = $attr->nodeValue;
                        break;
                    }
                }
            }
            $coverId = ltrim($href, '#');
        }
    }

    // 3. ИЗВЛЕКАЕМ ВЕСЬ КОНТЕНТ ИЗ BODY
    $bodyHtml = '';
    $bodyTags = $dom->getElementsByTagName('body');

    if ($bodyTags->length > 0) {
        $bodyNode = $bodyTags->item(0);
        foreach ($bodyNode->childNodes as $child) {
            $bodyHtml .= $dom->saveXML($child);
        }
    } else {
        $bodyHtml = $content;
        $binPos = strpos($bodyHtml, '<binary');
        if (false !== $binPos) {
            $bodyHtml = substr($bodyHtml, 0, $binPos);
        }
    }

    libxml_clear_errors();

    if (empty($bodyHtml)) {
        $bodyHtml = $content;
    }

    // 4. НОРМАЛИЗАЦИЯ ТЕГОВ (без потери структуры)
    // Сохраняем все важные теги для стихов
    $bodyHtml = preg_replace('/<title>/', '<h2>', $bodyHtml);
    $bodyHtml = preg_replace('/<\/title>/', '</h2>', $bodyHtml);
    $bodyHtml = preg_replace('/<subtitle>/', '<div class="subtitle">', $bodyHtml);
    $bodyHtml = preg_replace('/<\/subtitle>/', '</div>', $bodyHtml);
    $bodyHtml = preg_replace('/<empty-line\s*\/?>/i', '<div class="empty-line"></div>', $bodyHtml);
    $bodyHtml = preg_replace('/<epigraph>/', '<div class="epigraph">', $bodyHtml);
    $bodyHtml = preg_replace('/<\/epigraph>/', '</div>', $bodyHtml);
    $bodyHtml = preg_replace('/<cite>/', '<div class="cite">', $bodyHtml);
    $bodyHtml = preg_replace('/<\/cite>/', '</div>', $bodyHtml);

    // Стихи - сохраняем структуру
    $bodyHtml = preg_replace('/<poem>/', '<div class="poem">', $bodyHtml);
    $bodyHtml = preg_replace('/<\/poem>/', '</div>', $bodyHtml);
    $bodyHtml = preg_replace('/<stanza>/', '<div class="stanza">', $bodyHtml);
    $bodyHtml = preg_replace('/<\/stanza>/', '</div>', $bodyHtml);
    $bodyHtml = preg_replace('/<v>/', '<span class="verse">', $bodyHtml);
    $bodyHtml = preg_replace('/<\/v>/', '</span>', $bodyHtml);
    $bodyHtml = preg_replace('/<text-author>/', '<div class="poem-author">', $bodyHtml);
    $bodyHtml = preg_replace('/<\/text-author>/', '</div>', $bodyHtml);

    // Удаляем namespace
    $bodyHtml = preg_replace('/<(\/?)[^:>]+:([a-zA-Z0-9\-]+)>/i', '<$1$2>', $bodyHtml);

    // 5. РАЗБИВАЕМ НА БЛОКИ ДЛЯ СТРАНИЦ
    // Разбиваем по заголовкам, параграфам, стихам и изображениям
    $parts = preg_split('/(<\/h[1-6]>|<\/p>|<\/div>|<\/h[1-3]>|<image[^>]*\/?>)/i', $bodyHtml, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY);

    $blocks = [];
    $current = '';

    if (is_array($parts)) {
        foreach ($parts as $part) {
            $current .= $part;
            // Закрывающие теги, после которых можно сделать разрыв
            if (preg_match('/<\/h[1-6]>|<\/p>|<\/div>|<image[^>]*\/?>/i', $part)) {
                $blocks[] = $current;
                $current = '';
            }
        }
    }
    if (!empty($current)) {
        $blocks[] = $current;
    }

    // 6. ФОРМИРУЕМ СТРАНИЦЫ
    $pages = [];
    $currentPage = '';
    $currentLength = 0;
    $targetLength = 3000;

    foreach ($blocks as $block) {
        $hasImg = preg_match('/<image[^>]*\/?>/i', $block);
        $isPoem = preg_match('/<div class="poem">/', $block);
        $cleanLength = mb_strlen(strip_tags($block), 'UTF-8');

        // Для стихов — стараемся не разрывать внутри
        if ($isPoem) {
            if (!empty($currentPage) && $currentLength > $targetLength * 0.5) {
                $pages[] = $currentPage;
                $currentPage = $block;
                $currentLength = $cleanLength;
            } elseif ($currentLength + $cleanLength > $targetLength * 1.5) {
                $pages[] = $currentPage;
                $currentPage = $block;
                $currentLength = $cleanLength;
            } else {
                $currentPage .= $block;
                $currentLength += $cleanLength;
            }
            continue;
        }

        if ($hasImg && !empty($currentPage) && $currentLength > $targetLength * 0.5) {
            $pages[] = $currentPage;
            $currentPage = $block;
            $currentLength = $cleanLength;
        } elseif ($currentLength + $cleanLength > $targetLength && !empty($currentPage)) {
            $pages[] = $currentPage;
            $currentPage = $block;
            $currentLength = $cleanLength;
        } else {
            $currentPage .= $block;
            $currentLength += $cleanLength;
        }
    }

    if (!empty($currentPage)) {
        $pages[] = $currentPage;
    }
    if (empty($pages)) {
        $pages[] = $bodyHtml;
    }

    // 7. ВСТАВЛЯЕМ ИЗОБРАЖЕНИЯ
    foreach ($pages as &$page) {
        $page = preg_replace_callback('/<image([^>]*)\/?>/i', function ($imgMatches) use ($images) {
            $attrs = $imgMatches[1];
            if (preg_match('/(?:href|l:href|xlink:href)="([^"]+)"/i', $attrs, $hrefMatch)) {
                $imageId = ltrim($hrefMatch[1], '#');
                if (isset($images[$imageId])) {
                    $img = $images[$imageId];

                    return '<img src="data:' . $img['mime'] . ';base64,' . $img['base64'] . '" alt="Иллюстрация" class="fb2-image" loading="lazy">';
                }
            }

            return '';
        }, $page);
    }
    unset($page);

    // 8. ОБЛОЖКА НА ПЕРВУЮ СТРАНИЦУ
    if ($coverId && isset($images[$coverId]) && !empty($pages)) {
        $coverSrcSubstring = 'data:' . $images[$coverId]['mime'] . ';base64,';
        if (false === strpos($pages[0], $coverSrcSubstring)) {
            $coverHtml = '<div class="fb2-cover-container">';
            $coverHtml .= '<img src="data:' . $images[$coverId]['mime'] . ';base64,' . $images[$coverId]['base64'] . '" alt="Обложка" class="fb2-cover-image">';
            $coverHtml .= '</div>';
            $pages[0] = $coverHtml . $pages[0];
        }
    }

    error_log('Pages created: ' . count($pages));
    error_log('=== END splitIntoPages ===');

    return $pages;
}
?>
