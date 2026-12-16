<?php
// api/read_epub.php

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../init.php';

if (!isset($_GET['id']) || !is_numeric($_GET['id'])) {
    http_response_code(400);
    exit(__('error_invalid_id'));
}

$db = Database::getInstance();
$bookId = intval($_GET['id']);
$book = $db->getBook($bookId);

if (!$book || 'epub' !== strtolower($book['file_type'])) {
    http_response_code(404);
    exit(__('book_not_found'));
}

// ВАЖНО: получаем номер страницы из URL
$page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;

$scriptPath = $_SERVER['SCRIPT_NAME'];
$basePath = rtrim(dirname(dirname($scriptPath)), '/');

// Читаем файл
if ($book['archive_path'] && $book['archive_internal_path']) {
    $zip = new ZipArchive();
    if (true === $zip->open($book['archive_path'])) {
        $content = $zip->getFromName($book['archive_internal_path']);
        $zip->close();
    } else {
        http_response_code(500);
        exit(__('error_extract_failed'));
    }
} else {
    if (!file_exists($book['file_path'])) {
        http_response_code(404);
        exit(__('error_file_not_found'));
    }
    $content = file_get_contents($book['file_path']);
}

if (!$content) {
    http_response_code(500);
    exit(__('error_extract_failed'));
}

$base64 = base64_encode($content);
$bookDataJson = json_encode($base64);
?>
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo htmlspecialchars($book['title'] ?: __('book_untitled')); ?></title>

    <script src="<?php echo $basePath; ?>/js/epubjs/jszip.min.js"></script>
    <script src="<?php echo $basePath; ?>/js/epubjs/epub.min.js"></script>

    <link rel="stylesheet" href="<?php echo $basePath; ?>/css/reader_epub.css">
</head>
<body>
    <div id="viewer"></div>
    <div id="status"></div>

    <script>
(function() {
    const statusDiv = document.getElementById('status');
    const translations = {
        loading: <?php echo json_encode(__('reader_loading')); ?>,
        error: <?php echo json_encode(__('error_occurred')); ?>,
        success: <?php echo json_encode(__('success_operation')); ?>
    };

    const bookData = <?php echo $bookDataJson; ?>;
    const startPage = <?php echo json_encode($page); ?>;

    function setStatus(msg, type = 'info') {
        statusDiv.textContent = msg;
        statusDiv.className = type;
        statusDiv.style.display = 'block';
        setTimeout(() => { statusDiv.style.display = 'none'; }, 3000);
        console.log(msg);
    }

    try {
        if (typeof JSZip === 'undefined') throw new Error('JSZip not loaded');
        if (typeof ePub === 'undefined') throw new Error('EPUB.js not loaded');

        console.log('JSZip version:', JSZip.version);
        console.log('EPUB.js version:', ePub.VERSION);
        console.log('Book data length:', bookData.length);
        console.log('Start page:', startPage);

        const book = ePub();
        let rendition = null;
        let locationsReady = false;
        let totalLocations = 0;
        let lastReportedPage = -1;

        // ============================================
        // ФУНКЦИЯ: получить текущий номер страницы
        // ============================================
        function getCurrentPageNumber() {
            if (!locationsReady || !rendition) return 1;

            try {
                const currentLocation = rendition.currentLocation();

                if (!currentLocation || !currentLocation.start) {
                    return 1;
                }

                const cfi = currentLocation.start.cfi;
                if (!cfi) return 1;

                const percentage = book.locations.percentageFromCfi(cfi);
                if (percentage == null || isNaN(percentage)) return 1;

                return Math.max(1, Math.min(totalLocations, Math.round(percentage * totalLocations)));
            } catch (e) {
                console.warn('getCurrentPageNumber error:', e);
                return 1;
            }
        }

        // ============================================
        // ФУНКЦИЯ: сообщить родителю о позиции
        // ============================================
        function reportPosition(force = false) {
            if (!locationsReady) return;

            const page = getCurrentPageNumber();

            // Не отправляем дубликаты, если не force
            if (!force && page === lastReportedPage) return;
            lastReportedPage = page;

            console.log('Reporting position:', page, '/', totalLocations);

            window.parent.postMessage({
                type: 'pagination',
                currentPage: page,
                totalPages: totalLocations,
                percentage: (page / totalLocations) * 100
            }, '*');
        }

        // ============================================
        // ЗАГРУЗКА КНИГИ
        // ============================================
        book.open(bookData, 'base64').then(function() {
            console.log('Book opened successfully');

            rendition = book.renderTo('viewer', {
                width: '100%',
                height: '100%',
                spread: 'none',
                flow: 'paginated'
            });

            return rendition.display().then(function() {
                console.log('First page displayed');
                return book.locations.generate(1000);
            }).then(function() {
                locationsReady = true;
                totalLocations = book.locations.length() || 1;
                console.log('Total locations:', totalLocations);

                // ============================================
                // ПОДПИСКА НА СОБЫТИЯ РЕНДЕРЕРА
                // ============================================

                // 1. Событие relocated — срабатывает при навигации
                rendition.on('relocated', function(location) {
                    console.log('EVENT: relocated', location ? location.start.cfi : 'no location');
                    // Небольшая задержка, чтобы epub.js успел обновить currentLocation
                    setTimeout(() => reportPosition(), 50);
                });

                // 2. Событие rendered — срабатывает при отрисовке страниц
                rendition.on('rendered', function(section, view) {
                    console.log('EVENT: rendered section', section ? section.href : 'no section');
                    setTimeout(() => reportPosition(), 50);
                });

                // 3. Событие attached — когда рендерер прикреплён
                rendition.on('attached', function() {
                    console.log('EVENT: attached');
                });

                // ============================================
                // ПЕРЕХОД НА НУЖНУЮ СТРАНИЦУ
                // ============================================
                if (startPage > 1) {
                    const targetIndex = Math.min(startPage - 1, totalLocations - 1);
                    const cfi = book.locations.cfiFromLocation(targetIndex);

                    console.log('Navigating to page:', startPage, 'index:', targetIndex, 'cfi:', cfi);

                    if (cfi) {
                        return rendition.display(cfi).then(function() {
                            console.log('Navigated to page:', startPage);
                            reportPosition(true);
                        });
                    }
                }

                reportPosition(true);
                return null;
            }).then(function() {
                // Разрешаем relocated после полной инициализации
                setTimeout(function() {
                    console.log('Reader fully initialized');
                }, 500);

                // ============================================
                // ОБРАБОТЧИК КОМАНД ОТ РОДИТЕЛЯ
                // ============================================
                window.addEventListener('message', function(event) {
                    const data = event.data || {};
                    if (!data.type) return;

                    switch (data.type) {
                        case 'navigate':
                            if (data.direction === 'next') {
                                rendition.next().then(() => {
                                    setTimeout(() => reportPosition(), 100);
                                });
                            } else if (data.direction === 'prev') {
                                rendition.prev().then(() => {
                                    setTimeout(() => reportPosition(), 100);
                                });
                            } else if (data.page) {
                                // Прямой переход на страницу
                                const targetIndex = Math.min(Math.max(0, data.page - 1), totalLocations - 1);
                                const cfi = book.locations.cfiFromLocation(targetIndex);
                                if (cfi) {
                                    rendition.display(cfi).then(() => {
                                        setTimeout(() => reportPosition(true), 100);
                                    });
                                }
                            }
                            break;

                        case 'fontSize':
                            rendition.themes.fontSize(data.size + '%');
                            setTimeout(() => reportPosition(true), 300);
                            break;

                        case 'theme':
                            document.body.classList.toggle('dark-theme', data.dark);
                            rendition.themes.override('color', data.dark ? '#e0e0e0' : '#000', true);
                            rendition.themes.override('background', data.dark ? '#1a1a1a' : '#fff', true);
                            setTimeout(() => reportPosition(true), 300);
                            break;

                        case 'fontFamily':
                            const map = {
                                'default': '"Georgia", serif',
                                'serif': '"Georgia", serif',
                                'sans-serif': '-apple-system, sans-serif',
                                'monospace': '"Courier New", monospace'
                            };
                            rendition.themes.override('font-family', map[data.family] || map['default'], true);
                            setTimeout(() => reportPosition(true), 300);
                            break;

                        case 'lineHeight':
                            rendition.themes.override('line-height', data.height, true);
                            setTimeout(() => reportPosition(true), 300);
                            break;
                    }
                });

                window.parent.postMessage({ type: 'ready' }, '*');

            }).catch(function(err) {
                console.error('Error in initialization:', err);
                setStatus(translations.error + ': ' + err.message, 'error');
            });

        }).catch(function(err) {
            console.error('Error opening book:', err);
            setStatus(translations.error + ': ' + err.message, 'error');
        });

    } catch (err) {
        console.error('Initialization error:', err);
        setStatus(translations.error + ': ' + err.message, 'error');
    }
})();
    </script>
</body>
</html>
