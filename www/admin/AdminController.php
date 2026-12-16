<?php

// admin/AdminController.php

require_once __DIR__ . '/../define.php';
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../lib/Database.php';
require_once __DIR__ . '/../lib/Cache.php';
require_once __DIR__ . '/../lib/ScannerManager.php';
require_once __DIR__ . '/../lib/GenreManager.php';
require_once __DIR__ . '/../lib/EnvLoader.php';

// Подключаем классы админки
require_once __DIR__ . '/DashboardWidgets.php';
require_once __DIR__ . '/BookManager.php';
require_once __DIR__ . '/SettingsManager.php';
require_once __DIR__ . '/DatabaseManager.php';
require_once __DIR__ . '/LogManager.php';

class AdminController
{
    private $db;
    private $scanner;
    private $bookManager;
    private $settingsManager;
    private $databaseManager;
    private $logManager;
    private $widgets;

    public function __construct()
    {
        // Убеждаемся что сессия запущена с правильными параметрами
        $this->initSession();

        $this->db = Database::getInstance();
        $this->scanner = new ScannerManager();
        $this->bookManager = new BookManager($this->db);
        $this->settingsManager = new SettingsManager();
        $this->databaseManager = new DatabaseManager($this->db);
        $this->logManager = new LogManager();
        $this->widgets = new DashboardWidgets($this->db, $this->scanner);
    }

    /**
     * Инициализация сессии с правильными параметрами.
     */
    private function initSession()
    {
        if (PHP_SESSION_NONE === session_status()) {
            // Устанавливаем параметры сессии ДО её старта
            $cookieParams = session_get_cookie_params();
            session_set_cookie_params(
                3600, // lifetime
                '/', // path - корень сайта
                '', // domain
                false, // secure (только для HTTPS)
                true, // httponly
            );

            session_name('ADMIN_SESSION');
            session_start();
        }
    }

    public function handleRequest()
    {
        // Определяем действие
        $action = $_GET['action'] ?? 'dashboard';
        $postAction = $_POST['action'] ?? '';

        my_log('=== HANDLE REQUEST ===');
        my_log('Session ID: ' . session_id());
        my_log('Action: ' . $action);
        my_log('POST Action: ' . $postAction);

        // Публичные действия (не требуют авторизации)
        $publicActions = ['login', 'do_login', 'log_download'];

        // Проверяем авторизацию для всех действий, кроме публичных
        if (!in_array($action, $publicActions) && !in_array($postAction, $publicActions)) {
            if (!$this->checkAuth()) {
                $this->showLogin();

                return;
            }
        }

        if ('POST' === $_SERVER['REQUEST_METHOD'] && !empty($postAction)) {
            // Если это AJAX — handlePost отдаст JSON и завершит скрипт
            $this->handlePost($postAction);

            return;
        }

        // Маршрутизация GET запросов
        switch ($action) {
            case 'dashboard':
                $this->showDashboard();
                break;
            case 'books':
                $page = $_GET['page'] ?? 1;
                $this->showBooks($page);
                break;
            case 'book_edit':
                $id = $_GET['id'] ?? null;
                $this->showBookEdit($id);
                break;
            case 'series':
                $this->showSeries();
                break;
            case 'shelves':
                $this->showShelves();
                break;
            case 'scanner':
                $this->showScanner();
                break;
            case 'settings':
                $this->showSettings();
                break;
            case 'cache_clear':
                // Очистка кэша — только для администратора. Кнопка на
                // публичной cache_stats.php ведёт сюда, чтобы destructive
                // действие не было доступно анонимно (DoS-вектор).
                Cache::clear();
                if (method_exists($this->db, 'clearCache')) {
                    $this->db->clearCache();
                }
                header('Location: ../cache_stats.php?cleared=1');
                break;
            case 'database':
                $this->showDatabase();
                break;
            case 'logs':
                $this->showLogs();
                break;
            case 'log_download':
                $this->handleLogDownload();
                break;
            case 'login':
                $this->showLogin();
                break;
            case 'logout':
                $this->logout();
                break;
            case 'debug_session':
                $this->debugSession();
                break;
            case 'browse_table':
                $table = $_GET['table'] ?? '';
                $this->browseTable($table);
                break;
            case 'author_deduplicate':
                $this->showAuthorDeduplicate();
                break;
            case 'library_backup':
                $this->showLibraryBackup();
                break;
            case 'about_site':
                $this->showAbout();
                break;
            case 'book_deduplicate':
                $this->showBookDeduplicate();
                break;
            case 'orphaned':
                $this->showOrphaned();
                break;
            default:
                $this->showDashboard();
        }
    }

    private function handlePost($action)
    {
        my_log('=== HANDLE POST DEBUG ===');
        my_log('Action: ' . $action);
        my_log('POST data: ' . print_r($_POST, true));
        my_log('Session CSRF: ' . ($_SESSION['csrf_token'] ?? 'not set'));
        my_log('POST CSRF: ' . ($_POST['csrf_token'] ?? 'not set'));

        // 1. Инициализируем переменную дефолтным значением на случай неудачи
        $response = [
            'success' => false,
            'message' => __('admin_books_edit_error'),
        ];


        // ВАЖНО: проверяем CSRF для ВСЕХ POST-действий, включая login
        $csrfToken = $_POST['csrf_token'] ?? '';
        if (empty($csrfToken)) {
            my_log('CSRF token missing in POST');
            $_SESSION['message'] = __('admin_error_csrf_missing');
            $_SESSION['message_type'] = 'danger';
            header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? '?action=dashboard'));
            exit;
        }

        if (!Config::validateCsrfToken($csrfToken)) {
            my_log("CSRF validation failed. Token: $csrfToken");
            $_SESSION['message'] = __('admin_error_csrf_invalid');
            $_SESSION['message_type'] = 'danger';
            header('Location: ' . ($_SERVER['HTTP_REFERER'] ?? '?action=dashboard'));
            exit;
        }

        my_log('CSRF validation passed');

        switch ($action) {
            case 'do_login':
                $this->doLogin($_POST);
                break;

            case 'book_save':
                try {
                    ini_set("pcre.jit", "0");
                    // Получаем загруженный файл
                    $file = $_FILES['book_file'] ?? null;

                    // Дополнительная проверка для файлов
                    if ($file && UPLOAD_ERR_OK === $file['error']) {
                        // Проверяем MIME-тип (для дополнительной безопасности)
                        $finfo = finfo_open(FILEINFO_MIME_TYPE);
                        $mimeType = finfo_file($finfo, $file['tmp_name']);
                        finfo_close($finfo);

                        $allowedMimes = [
    'fb2' => ['application/xml', 'text/xml', 'application/x-fictionbook+xml',
              'text/plain', 'application/octet-stream'],
    'epub' => ['application/epub+zip', 'application/zip',
               'application/octet-stream'],
    'pdf' => ['application/pdf', 'application/octet-stream'],
    'txt' => ['text/plain', 'application/octet-stream'],
    'zip' => ['application/zip', 'application/x-zip-compressed',
              'multipart/x-zip', 'application/octet-stream'],
];

                        $extension = strtolower(pathinfo($file['name'], PATHINFO_EXTENSION));
                        $isValid = false;

                        if (isset($allowedMimes[$extension])) {
                            foreach ($allowedMimes[$extension] as $allowedMime) {
                                if (false !== strpos($mimeType, $allowedMime)) {
                                    $isValid = true;
                                    break;
                                }
                            }
                        }

                        // Для ZIP-архивов (EPUB) дополнительная проверка
                        if ('epub' === $extension && 'application/zip' === $mimeType) {
                            $isValid = true;
                        }

                        if (!$isValid) {
                            throw new Exception(sprintf(__('admin_book_file_invalid_mime'), $mimeType));
                        }
                    }

                    // Вызываем saveBook с файлом
                    // Вызываем saveBook с файлом
                    if ($this->bookManager->saveBook($_POST, $file)) {
                        $_SESSION['message'] = __('admin_books_edit_success');
                        $_SESSION['message_type'] = 'success';

                        // Перезаписываем в случае успеха
                        $response = [
                            'success' => true,
                            'message' => __('admin_books_edit_success'),
                            'redirect' => '?action=books',
                        ];
                    } else {
                        // 2. ОБЯЗАТЕЛЬНО: обрабатываем ситуацию, если saveBook вернул false,
                        // но не выбросил исключение Exception
                        $_SESSION['message'] = __('admin_books_edit_error');
                        $_SESSION['message_type'] = 'danger';

                        $response = [
                            'success' => false,
                            'message' => __('admin_books_edit_failed_reason'), // Ваше сообщение об ошибке
                        ];
                    }
                } catch (Exception $e) {
                    $_SESSION['message'] = __('admin_books_edit_error') . ': ' . $e->getMessage();
                    $_SESSION['message_type'] = 'danger';

                    // Перезаписываем в случае исключения
                    $response = [
                        'success' => false,
                        'message' => $e->getMessage(),
                    ];

                    if (empty($_POST['id'])) {
                        $_SESSION['upload_error'] = $e->getMessage();
                    }
                }

                // ЕСЛИ AJAX — ВОЗВРАЩАЕМ JSON
                my_log('=== BEFORE AJAX CHECK ===');
                if (isset($_SERVER['HTTP_X_REQUESTED_WITH']) && 'xmlhttprequest' === strtolower($_SERVER['HTTP_X_REQUESTED_WITH'])) {
                    my_log('=== AJAX DETECTED, SENDING JSON ===');
                    header('Content-Type: application/json');
                    echo json_encode($response); // Теперь PHPStan уверен, что $response существует
                    exit;
                }

                my_log('=== NOT AJAX, REDIRECTING ===');
                header('Location: ?action=books');
                break;


            case 'book_delete':
                if ($this->bookManager->deleteBook($_POST['id'] ?? 0)) {
                    $_SESSION['message'] = __('admin_books_delete_success');
                    $_SESSION['message_type'] = 'success';
                } else {
                    $_SESSION['message'] = __('admin_books_delete_error');
                    $_SESSION['message_type'] = 'danger';
                }
                header('Location: ?action=books');
                break;

            case 'book_bulk':
                if ($this->bookManager->bulkAction($_POST)) {
                    $_SESSION['message'] = __('admin_books_bulk_success');
                    $_SESSION['message_type'] = 'success';
                } else {
                    $_SESSION['message'] = __('admin_books_bulk_error');
                    $_SESSION['message_type'] = 'danger';
                }
                header('Location: ?action=books');
                break;

            case 'orphaned_restore':
            case 'orphaned_delete':
            case 'orphaned_purge':
                $this->handleOrphanedPost($action);
                break;

            case 'scanner_start':
                $mode = $_POST['mode'] ?? 'normal';
                my_log('Scanner start requested, mode from POST: ' . $mode);
                $background = isset($_POST['background']) && '1' == $_POST['background'];

                try {
                    if ('inpx' === $mode) {
                        // Используем отдельный метод для INPX
                        $result = $this->scanner->importInpx();
                    } else {
                        $result = $this->scanner->start($background, $mode);
                    }

                    $_SESSION['scanner_message'] = $result['message'];
                    if (isset($result['pid'])) {
                        $_SESSION['scanner_message'] .= ' (PID: ' . $result['pid'] . ')';
                    }
                } catch (Exception $e) {
                    $_SESSION['scanner_error'] = $e->getMessage();
                    my_log('Scanner start error: ' . $e->getMessage());
                }
                header('Location: ?action=scanner');
                break;

            case 'scanner_stop':
                $result = $this->scanner->stop();
                $_SESSION['scanner_message'] = $result['message'];
                header('Location: ?action=scanner');
                break;

            case 'scanner_import_inpx':
                try {
                    $result = $this->scanner->importInpx();
                    $_SESSION['scanner_message'] = $result['message'] ?? __('admin_scanner_inpx_import_completed');
                } catch (Exception $e) {
                    $_SESSION['scanner_error'] = $e->getMessage();
                }
                header('Location: ?action=scanner');
                break;

            case 'scanner_clear_log':
                $this->scanner->clearLog();
                $_SESSION['scanner_message'] = __('admin_scanner_log_cleared');
                header('Location: ?action=scanner');
                break;

            case 'settings_save':
                try {
                    if ($this->settingsManager->saveSettings($_POST)) {
                        $_SESSION['message'] = __('admin_settings_saved');
                        $_SESSION['message_type'] = 'success';
                    }
                } catch (Exception $e) {
                    $_SESSION['message'] = __('admin_settings_save_error') . ': ' . $e->getMessage();
                    $_SESSION['message_type'] = 'danger';
                }
                header('Location: ?action=settings');
                break;

            case 'settings_test_db':
                // AJAX-проверка подключения к БД (кнопка в Настройках).
                // Раньше обработчика не было: запрос уходил в default
                // (редирект на дашборд), fetch получал HTML вместо JSON,
                // и JS падал с "Unexpected token '<'".
                header('Content-Type: application/json');

                $settings = $_POST;

                // Если пароль БД не менялся (пусто или маска) — берём
                // сохранённое значение из .env.
                if (empty($settings['DB_PASS']) || '********' === $settings['DB_PASS']) {
                    $settings['DB_PASS'] = EnvLoader::get('DB_PASS', '');
                }

                try {
                    $result = $this->settingsManager->testDatabaseConnection($settings);

                    $response = [
                        'success' => !empty($result['success']),
                        'message' => $result['message'] ?? __('settings_test_error'),
                    ];
                } catch (Exception $e) {
                    $response = [
                        'success' => false,
                        'message' => $e->getMessage(),
                    ];
                }

                echo json_encode($response);
                exit;

            case 'database_backup':
                $result = $this->databaseManager->createBackup();
                if ($result['success']) {
                    $_SESSION['message'] = sprintf(
                        __('admin_db_backup_created'),
                        $result['filename'],
                        $result['size_formatted'],
                    );
                    $_SESSION['message_type'] = 'success';
                } else {
                    $_SESSION['message'] = sprintf(__('admin_db_backup_error'), $result['message']);
                    $_SESSION['message_type'] = 'danger';
                }
                header('Location: ?action=database');
                break;

            case 'database_optimize':
                $result = $this->databaseManager->optimize();
                if ($result['success']) {
                    $msg = __('admin_db_optimized');
                    if (isset($result['results']['saved_formatted'])) {
                        $msg .= ' ' . sprintf(__('admin_db_optimized_freed'), $result['results']['saved_formatted']);
                    }
                    $_SESSION['message'] = $msg;
                    $_SESSION['message_type'] = 'success';
                } else {
                    $_SESSION['message'] = sprintf(__('admin_db_optimize_error'), $result['message']);
                    $_SESSION['message_type'] = 'danger';
                }
                header('Location: ?action=database');
                break;

            case 'database_check':
                $result = $this->databaseManager->checkIntegrity();
                if ($result['success']) {
                    $msg = __('admin_db_integrity_ok');
                    if (isset($result['results']['integrity'])) {
                        $msg .= ' ' . $result['results']['integrity'];
                    }
                    $_SESSION['message'] = $msg;
                    $_SESSION['message_type'] = 'success';
                } else {
                    $_SESSION['message'] = sprintf(__('admin_db_integrity_error'), $result['message']);
                    $_SESSION['message_type'] = 'danger';
                }
                header('Location: ?action=database');
                break;

            case 'database_restore':
                $filename = $_POST['backup_file'] ?? '';
                if (empty($filename)) {
                    $_SESSION['message'] = __('admin_error_missing_params');
                    $_SESSION['message_type'] = 'danger';
                } else {
                    $result = $this->databaseManager->restoreBackup($filename);
                    if ($result['success']) {
                        $_SESSION['message'] = __('admin_db_restore_success');
                        $_SESSION['message_type'] = 'success';
                    } else {
                        $_SESSION['message'] = sprintf(__('admin_db_restore_error'), $result['message']);
                        $_SESSION['message_type'] = 'danger';
                    }
                }
                header('Location: ?action=database');
                break;

            case 'database_delete_backup':
                $filename = $_POST['backup_file'] ?? '';
                if (empty($filename)) {
                    $_SESSION['message'] = __('admin_error_missing_params');
                    $_SESSION['message_type'] = 'danger';
                } else {
                    $backupFile = Config::getBasePath() . '/backups/database/' . basename($filename);
                    if (file_exists($backupFile) && unlink($backupFile)) {
                        $_SESSION['message'] = __('admin_db_backup_deleted');
                        $_SESSION['message_type'] = 'success';
                    } else {
                        $_SESSION['message'] = __('admin_db_backup_delete_error');
                        $_SESSION['message_type'] = 'danger';
                    }
                }
                header('Location: ?action=database');
                break;

            case 'database_browse_table':
                $table = $_POST['table'] ?? $_GET['table'] ?? '';
                if (empty($table)) {
                    $_SESSION['message'] = __('admin_error_missing_params');
                    $_SESSION['message_type'] = 'danger';
                    header('Location: ?action=database');
                } else {
                    header('Location: ?action=browse_table&table=' . urlencode($table));
                }
                break;
            case 'library_backup_create':
                $this->createLibraryBackup();
                break;

            case 'library_backup_restore':
                $this->restoreLibraryBackup();
                break;

            case 'library_backup_delete':
                $this->deleteLibraryBackup();
                break;

            case 'library_backup_download':
                $this->downloadLibraryBackup();
                break;

            case 'series_rebuild':
                $this->seriesRebuild();
                break;

            case 'series_prune':
                $this->seriesPrune();
                break;

            case 'series_merge':
                $this->seriesMerge();
                break;

            case 'series_cover_set':
                $this->seriesCoverSet();
                break;

            case 'shelf_save':
                $this->shelfSave();
                break;

            case 'shelf_delete':
                $this->shelfDelete();
                break;

            case 'log_clear':
                try {
                    $logType = $_POST['log_type'] ?? '';
                    if (empty($logType)) {
                        throw new Exception(__('admin_error_missing_params'));
                    }

                    if ($this->logManager->clearLog($logType)) {
                        $_SESSION['message'] = __('log_cleared');
                        $_SESSION['message_type'] = 'success';
                    }
                } catch (Exception $e) {
                    $_SESSION['message'] = $e->getMessage();
                    $_SESSION['message_type'] = 'danger';
                }
                header('Location: ?action=logs');
                break;

            case 'log_download':
                try {
                    $logType = $_GET['download'] ?? '';
                    if (empty($logType)) {
                        throw new Exception(__('admin_error_missing_params'));
                    }

                    // ВАЖНО: скачивание должно завершить скрипт, а не делать редирект
                    $this->logManager->downloadLog($logType);
                    exit; // Явный выход, хотя downloadLog сам делает exit
                } catch (Exception $e) {
                    $_SESSION['message'] = $e->getMessage();
                    $_SESSION['message_type'] = 'danger';
                    header('Location: ?action=logs');
                    exit;
                }
                break;

            default:
                my_log('Unknown POST action: ' . $action);
                header('Location: ?action=dashboard');
        }
        exit;
    }

    // Добавляем отдельный метод для скачивания
    private function handleLogDownload()
    {
        try {
            $logType = $_GET['download'] ?? '';
            if (empty($logType)) {
                throw new Exception(__('admin_error_missing_params'));
            }

            // Проверяем авторизацию (для безопасности)
            if (!$this->checkAuth()) {
                throw new Exception(__('admin_error_access_denied'));
            }

            $this->logManager->downloadLog($logType);
            exit;
        } catch (Exception $e) {
            $_SESSION['message'] = $e->getMessage();
            $_SESSION['message_type'] = 'danger';
            header('Location: ?action=logs');
            exit;
        }
    }

    /**
     * Проверить, попадает ли IP под правило белого списка.
     *
     * Правило — либо точный адрес (`10.0.0.5`), либо CIDR-подсеть
     * (`192.168.1.0/24`, `2001:db8::/32`). Поддерживаются IPv4 и IPv6;
     * адреса разных семейств не совпадают.
     */
    private static function ipMatchesRule($ip, $rule)
    {
        $rule = trim((string) $rule);
        if ('' === $rule || '' === $ip) {
            return false;
        }

        // Без "/" — точное совпадение.
        if (false === strpos($rule, '/')) {
            return $ip === $rule;
        }

        [$subnet, $bits] = explode('/', $rule, 2);
        if (!is_numeric($bits)) {
            return false;
        }
        $bits = (int) $bits;

        $ipBin = @inet_pton($ip);
        $subnetBin = @inet_pton(trim($subnet));
        if (false === $ipBin || false === $subnetBin) {
            return false;
        }
        // Разные семейства (IPv4 vs IPv6) — совпадения быть не может.
        if (strlen($ipBin) !== strlen($subnetBin)) {
            return false;
        }

        $maxBits = strlen($ipBin) * 8;
        if ($bits < 0 || $bits > $maxBits) {
            return false;
        }

        $fullBytes = intdiv($bits, 8);
        $remBits = $bits % 8;

        // Сравниваем целые байты префикса.
        if ($fullBytes > 0
            && substr($ipBin, 0, $fullBytes) !== substr($subnetBin, 0, $fullBytes)) {
            return false;
        }
        // Остаточные биты в неполном байте.
        if ($remBits > 0) {
            $mask = (0xFF << (8 - $remBits)) & 0xFF;
            if ((ord($ipBin[$fullBytes]) & $mask) !== (ord($subnetBin[$fullBytes]) & $mask)) {
                return false;
            }
        }

        return true;
    }

    private function checkAuth()
    {
        $isLogged = isset($_SESSION['admin_logged_in']) && true === $_SESSION['admin_logged_in'];

        if (!$isLogged) {
            my_log('checkAuth() - Result: false (not logged in)');

            return false;
        }

        // Проверка whitelist административных IP (ADMIN_ALLOWED_IPS, через
        // запятую). Поддерживаются точные адреса и CIDR-подсети.
        // Если список не задан — ограничение не применяется.
        $allowedIps = trim((string) EnvLoader::get('ADMIN_ALLOWED_IPS', ''));
        if ('' !== $allowedIps) {
            $clientIp = $_SERVER['REMOTE_ADDR'] ?? '';
            $list = array_values(array_filter(array_map('trim', explode(',', $allowedIps)), static function ($ip) {
                return '' !== $ip;
            }));

            $isAllowed = false;

            // Для loopback-клиента проверяем все эквивалентные формы
            // (::1, 127.0.0.1, ::ffff:127.0.0.1): иначе админ может
            // оказаться заблокирован при dual-stack прослушивании Apache,
            // когда правило задано в «другой» форме или подсетью (::1/128).
            $loopback = ['127.0.0.1', '::1', '::ffff:127.0.0.1'];
            $candidates = in_array($clientIp, $loopback, true) ? $loopback : [$clientIp];

            foreach ($list as $rule) {
                foreach ($candidates as $candidate) {
                    if (self::ipMatchesRule($candidate, $rule)) {
                        $isAllowed = true;
                        break 2;
                    }
                }
            }

            if (!$isAllowed) {
                my_log('checkAuth() - IP denied: ' . $clientIp . ' (allowed: ' . $allowedIps . ')');
                // Показываем причину прямо на странице входа: иначе
                // пользователь видит лишь форму логина без объяснений.
                $_SESSION['login_error'] = __('admin_error_access_denied')
                    . ' (IP: ' . $clientIp . ')';
                $_SESSION['message'] = __('admin_error_access_denied');
                $_SESSION['message_type'] = 'danger';

                return false;
            }
        }

        my_log('checkAuth() - Result: true');

        return true;
    }

    private function doLogin($post)
    {
        my_log('=== DO LOGIN ===');

        $username = (string) ($post['username'] ?? '');
        $password = (string) ($post['password'] ?? '');

        // Простой throttle против брутфорса (ip + username)
        if ($this->isLoginThrottled($username)) {
            my_log('Login throttled for user: ' . $username);
            $_SESSION['login_error'] = __('error_too_many_login_attempts');
            header('Location: ?action=login');
            exit;
        }

        $adminUser = EnvLoader::get('ADMIN_USER', 'admin');
        $adminHash = EnvLoader::get('ADMIN_PASSWORD_HASH', '');

        if ($username === $adminUser && password_verify($password, $adminHash)) {
            // Успешный вход
            $this->clearLoginFailures($username);
            $_SESSION['admin_logged_in'] = true;
            $_SESSION['admin_user'] = $username;

            // Регенерируем ID сессии для безопасности
            session_regenerate_id(true);

            my_log('Login successful. Session: ' . print_r($_SESSION, true));

            header('Location: ?action=dashboard');
            exit;
        }
        $this->registerLoginFailure($username);
        my_log('Login failed for user: ' . $username);
        $_SESSION['login_error'] = __('login_error');
        header('Location: ?action=login');
        exit;

    }

    /**
     * Максимальное число неудачных попыток входа в окне throttle.
     */
    private const LOGIN_MAX_ATTEMPTS = 5;

    /**
     * Окно throttle в секундах (15 минут).
     */
    private const LOGIN_THROTTLE_WINDOW = 900;

    /**
     * Сформировать ключ throttle по ip + username.
     */
    private function loginThrottleKey($username)
    {
        $ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';

        return 'admin_login_' . md5($ip . '|' . strtolower((string) $username));
    }

    /**
     * Проверить, заблокирован ли вход по ip + username.
     */
    private function isLoginThrottled($username)
    {
        $data = $this->throttleGet($this->loginThrottleKey($username));
        if (!is_array($data)) {
            return false;
        }

        $first = (int) ($data['first'] ?? 0);
        $count = (int) ($data['count'] ?? 0);

        return $count >= self::LOGIN_MAX_ATTEMPTS && (time() - $first) < self::LOGIN_THROTTLE_WINDOW;
    }

    /**
     * Зарегистрировать неудачную попытку входа.
     */
    private function registerLoginFailure($username)
    {
        $key = $this->loginThrottleKey($username);
        $data = $this->throttleGet($key);

        if (!is_array($data) || (time() - (int) ($data['first'] ?? 0)) >= self::LOGIN_THROTTLE_WINDOW) {
            $data = ['count' => 0, 'first' => time()];
        }

        $data['count'] = (int) ($data['count'] ?? 0) + 1;
        $this->throttleSet($key, $data, self::LOGIN_THROTTLE_WINDOW);
    }

    /**
     * Сбросить счётчик неудачных попыток после успешного входа.
     */
    private function clearLoginFailures($username)
    {
        $this->throttleDelete($this->loginThrottleKey($username));
    }

    /**
     * Прочитать данные throttle (APCu, иначе файл в кэше).
     */
    private function throttleGet($key)
    {
        if (function_exists('apcu_fetch')) {
            $success = false;
            $value = apcu_fetch($key, $success);

            return $success ? $value : null;
        }

        $file = $this->throttleFile($key);
        if (!is_file($file)) {
            return null;
        }

        $data = json_decode((string) @file_get_contents($file), true);

        return is_array($data) ? $data : null;
    }

    /**
     * Сохранить данные throttle.
     */
    private function throttleSet($key, $value, $ttl)
    {
        if (function_exists('apcu_store')) {
            apcu_store($key, $value, $ttl);

            return;
        }

        @file_put_contents($this->throttleFile($key), json_encode($value), LOCK_EX);
    }

    /**
     * Удалить данные throttle.
     */
    private function throttleDelete($key)
    {
        if (function_exists('apcu_delete')) {
            apcu_delete($key);

            return;
        }

        $file = $this->throttleFile($key);
        if (is_file($file)) {
            @unlink($file);
        }
    }

    /**
     * Путь к файлу throttle в кэше (фолбэк без APCu).
     */
    private function throttleFile($key)
    {
        $dir = Config::getCacheDir() . '/login_throttle';
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        return $dir . '/' . preg_replace('/[^a-zA-Z0-9_]/', '', (string) $key) . '.json';
    }

    private function logout()
    {
        unset($_SESSION['admin_logged_in']);
        session_destroy();
        header('Location: ?action=login');
        exit;
    }

    private function showLogin()
    {
        $error = $_SESSION['login_error'] ?? '';
        unset($_SESSION['login_error']);

        // Если форма логина повторно показывается после неудачной
        // авторизации/проверки CSRF, показать и flash-сообщение —
        // иначе причина блокировки остаётся невидимой.
        if ('' === $error && !empty($_SESSION['message'])) {
            $error = $_SESSION['message'];
        }
        unset($_SESSION['message'], $_SESSION['message_type']);

        // Генерируем CSRF токен для формы входа
        $csrfToken = Config::getCsrfToken();

        $this->render('login', [
            'error' => $error,
            'csrf_token' => $csrfToken,
        ]);
    }

    private function debugSession()
    {
        // Действие доступно только администратору в режиме разработки
        if (!Config::isDevelopment() || !$this->checkAuth()) {
            http_response_code(403);
            exit(__('admin_error_access_denied'));
        }

        echo '<pre>';
        echo 'Session ID: ' . session_id() . "\n";
        echo 'Session data: ';
        print_r($_SESSION);
        echo "\n\n";
        echo 'POST data: ';
        print_r($_POST);
        echo "\n\n";
        echo 'GET data: ';
        print_r($_GET);
        echo '</pre>';

        echo '<br><a href="?action=login">' . __('back_to_list') . '</a>';
        exit;
    }

    private function showDashboard()
    {
        $data = [
            'stats' => $this->widgets->getStatistics(),
            'system' => $this->widgets->getSystemInfo(),
            'recent_books' => $this->widgets->getRecentBooks(10),
            'scanner_status' => $this->widgets->getScannerStatus(),
            'cache_stats' => $this->widgets->getCacheStats(),
            'csrf_token' => Config::getCsrfToken(),
        ];

        $this->render('dashboard', $data);
    }

    private function showBooks($page = 1)
    {
        $filters = $_GET['filter'] ?? [];

        try {
            $genresList = $this->bookManager->getAllGenres();
            $fileTypesList = $this->bookManager->getAllFileTypes();
            $authorsList = $this->bookManager->getAllAuthors();
        } catch (Exception $e) {
            my_log('Error loading filter data: ' . $e->getMessage());
            $genresList = [];
            $fileTypesList = [];
            $authorsList = [];
        }

        $data = [
            'books' => $this->bookManager->getBooks($page, 100, $filters),
            'total' => $this->bookManager->getTotalBooks($filters),
            'page' => $page,
            'filter' => $filters,
            'genresList' => $genresList,
            'fileTypesList' => $fileTypesList,
            'authorsList' => $authorsList,
            'message' => $_SESSION['message'] ?? '',
            'message_type' => $_SESSION['message_type'] ?? '',
            'csrf_token' => Config::getCsrfToken(),
        ];

        unset($_SESSION['message'], $_SESSION['message_type']);

        $this->render('books', $data);
    }

    private function showBookEdit($id)
    {
        if ($id) {
            $book = $this->bookManager->getBook($id);
        } else {
            $book = null;

            // ВОССТАНАВЛИВАЕМ ДАННЫЕ ИЗ СЕССИИ, ЕСЛИ БЫЛИ
            if (!empty($_SESSION['book_form_data'])) {
                $book = $_SESSION['book_form_data'];
                unset($_SESSION['book_form_data']);
            }

            $booksDir = Config::getBooksDir();
            if (!is_writable($booksDir)) {
                $_SESSION['message'] = sprintf(__('admin_book_dir_not_writable'), $booksDir);
                $_SESSION['message_type'] = 'warning';
            }
        }

        $data = [
            'book' => $book,
            'genres' => GenreManager::getAllGenres(),
            'action' => $id ? 'edit' : 'add',
            'csrf_token' => Config::getCsrfToken(),
            'upload_error' => $_SESSION['upload_error'] ?? '',
        ];

        unset($_SESSION['upload_error']);

        $this->render('book_edit', $data);
    }

    // admin/AdminController.php

    private function showScanner()
    {
        // Получаем статус
        $status = $this->scanner->getStatus();

        // Получаем информацию о сканере (включая версию)
        $scannerInfo = $this->scanner->getScannerInfo();

        // Получаем статистику отдельно
        $stats = [];
        try {
            $stats = $this->scanner->getStats();
        } catch (Exception $e) {
            my_log('Error getting scanner stats: ' . $e->getMessage());
        }

        // Объединяем данные
        $viewData = array_merge($status, [
            'stats' => $stats,
            'scanner_info' => $scannerInfo,
        ]);

        // Получаем сообщения из сессии
        $message = $_SESSION['scanner_message'] ?? '';
        $error = $_SESSION['scanner_error'] ?? '';
        unset($_SESSION['scanner_message'], $_SESSION['scanner_error']);

        // Получаем CSRF токен
        $csrf_token = Config::getCsrfToken();

        // Проверяем наличие INPX файла
        $hasInpx = $this->scanner->hasInpxFile();

        $data = [
            'status' => $viewData,
            'message' => $message,
            'error' => $error,
            'csrf_token' => $csrf_token,
            'hasInpx' => $hasInpx,
            'scanner' => $this->scanner,
            'scanner_info' => $scannerInfo,  // Добавляем отдельно для шаблона
        ];

        $this->render('scanner', $data);
    }

    private function showSettings()
    {
        $data = [
            'settingsData' => $this->settingsManager->getAll(),
            'backups' => $this->settingsManager->getBackups(),
            'message' => $_SESSION['message'] ?? '',
            'message_type' => $_SESSION['message_type'] ?? '',
            'csrf_token' => Config::getCsrfToken(),
        ];
        unset($_SESSION['message'], $_SESSION['message_type']);

        $this->render('settings', $data);
    }

    private function showDatabase()
    {
        $data = [
            'info' => $this->databaseManager->getInfo(),
            'tables' => $this->databaseManager->getTables(),
            'backups' => $this->databaseManager->getBackups(),
            'cache_stats' => Cache::getStats(),
            'message' => $_SESSION['message'] ?? '',
            'message_type' => $_SESSION['message_type'] ?? '',
            'csrf_token' => Config::getCsrfToken(),
        ];
        unset($_SESSION['message'], $_SESSION['message_type']);

        $this->render('database', $data);
    }

    private function showLogs()
    {
        $data = [
            'php_log' => $this->logManager->getPhpLog(100),
            'scanner_log' => $this->logManager->getScannerLog(100),
            'system_log' => $this->logManager->getSystemLog(100),
            'csrf_token' => Config::getCsrfToken(),
        ];

        $this->render('logs', $data);
    }

    private function render($template, $data = [])
    {
        extract($data);

        // Подключаем шапку
        require __DIR__ . '/../templates/admin/layout/header.php';

        // Подключаем основной шаблон
        $templateFile = __DIR__ . '/../templates/admin/' . $template . '.php';
        if (file_exists($templateFile)) {
            require $templateFile;
        } else {
            echo "<div class='alert alert-danger'>" . __('admin_template_not_found') . " $template</div>";
        }

        // Подключаем подвал
        require __DIR__ . '/../templates/admin/layout/footer.php';
    }

    private function showLibraryBackup()
    {
        $backupManager = new LibraryBackupManager();

        $data = [
            'backups' => $backupManager->getBackups(),
            'library_size' => $backupManager->getLibrarySizeFormatted(),
            'can_backup' => $backupManager->canBackup(),
            'backup_stats' => $backupManager->getBackupStats(),
            'csrf_token' => Config::getCsrfToken(),
            'message' => $_SESSION['message'] ?? '',
            'message_type' => $_SESSION['message_type'] ?? '',
        ];

        unset($_SESSION['message'], $_SESSION['message_type']);

        $this->render('library_backup', $data);
    }

    private function createLibraryBackup()
    {
        try {
            $backupManager = new LibraryBackupManager();
            $result = $backupManager->createBackup();

            if ($result['success']) {
                $_SESSION['message'] = $result['message'] . ': ' . $result['filename'] . ' (' . $result['size_formatted'] . ')';
                $_SESSION['message_type'] = 'success';
            }
        } catch (Exception $e) {
            $_SESSION['message'] = $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }

        header('Location: ?action=library_backup');
        exit;
    }

    private function restoreLibraryBackup()
    {
        try {
            $filename = $_POST['backup_file'] ?? '';

            if (empty($filename)) {
                throw new Exception(__('admin_error_missing_params'));
            }

            $backupManager = new LibraryBackupManager();
            $result = $backupManager->restoreBackup($filename);

            if ($result['success']) {
                $_SESSION['message'] = $result['message'];
                $_SESSION['message_type'] = 'success';
            }
        } catch (Exception $e) {
            $_SESSION['message'] = $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }

        header('Location: ?action=library_backup');
        exit;
    }

    private function deleteLibraryBackup()
    {
        try {
            $filename = $_POST['backup_file'] ?? '';

            if (empty($filename)) {
                throw new Exception(__('admin_error_missing_params'));
            }

            $backupManager = new LibraryBackupManager();
            $result = $backupManager->deleteBackup($filename);

            if ($result['success']) {
                $_SESSION['message'] = $result['message'];
                $_SESSION['message_type'] = 'success';
            }
        } catch (Exception $e) {
            $_SESSION['message'] = $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }

        header('Location: ?action=library_backup');
        exit;
    }

    private function downloadLibraryBackup()
    {
        try {
            $filename = $_GET['file'] ?? '';

            if (empty($filename)) {
                throw new Exception(__('admin_error_missing_params'));
            }

            $backupManager = new LibraryBackupManager();
            $backupManager->downloadBackup($filename);

        } catch (Exception $e) {
            $_SESSION['message'] = $e->getMessage();
            $_SESSION['message_type'] = 'danger';
            header('Location: ?action=library_backup');
        }
        exit;
    }

    private function showAbout()
    {
        require_once __DIR__ . '/AboutManager.php';
        $aboutManager = new AboutManager();

        // Получаем статистику для отображения
        try {
            $db = Database::getInstance();
            $stats = $db->getCollectionStats();
        } catch (Exception $e) {
            $stats = ['total_books' => 0, 'total_authors' => 0, 'total_genres' => 0];
        }

        $data = [
            'about' => $aboutManager->getAppInfo(),
            'changelog' => $aboutManager->getChangelog(),
            'credits' => $aboutManager->getCredits(),
            'requirements' => $aboutManager->getSystemRequirements(),
            'stats' => $stats,
            'csrf_token' => Config::getCsrfToken(),
        ];

        $this->render('about', $data);
    }

    private function showAuthorDeduplicate()
    {
        require_once __DIR__ . '/AuthorDeduplicator.php';
        $deduplicator = new AuthorDeduplicator();

        $threshold = isset($_GET['threshold']) ? (int) $_GET['threshold'] : 70;
        $threshold = max(50, min(95, $threshold));
        $thresholdFloat = $threshold / 100;

        $groups = [];
        $stats = $deduplicator->getAuthorStats();
        $history = $deduplicator->getMergeHistory();
        $mergeCount = 0;

        // Автоматическое объединение
        // if (isset($_GET['auto_merge']) && $_GET['auto_merge'] == 1) {
        //    $result = $deduplicator->autoMergeAll($thresholdFloat);
        //    if ($result['success']) {
        //        $mergeCount = $result['merged'];
        //        $_SESSION['message'] = sprintf(
        //            __('author_deduplicate_auto_success'),
        //            $result['merged'],
        //            $result['groups_processed']
        //        );
        //        $_SESSION['message_type'] = 'success';
        //    } else {
        //        $_SESSION['message'] = __('author_deduplicate_auto_error') . ': ' . implode('; ', $result['errors']);
        //        $_SESSION['message_type'] = 'danger';
        //    }
        //    header('Location: ?action=author_deduplicate&threshold=' . $threshold);
        //    exit;
        // }

        // Обработка ручного объединения
        if ('POST' === $_SERVER['REQUEST_METHOD'] && isset($_POST['action']) && 'author_merge' === $_POST['action']) {
            $main = $_POST['main_author'] ?? '';
            $duplicate = $_POST['duplicate_author'] ?? '';

            if (!empty($main) && !empty($duplicate)) {
                $result = $deduplicator->mergeAuthors($main, $duplicate);
                if ($result['success']) {
                    $_SESSION['message'] = $result['message'];
                    $_SESSION['message_type'] = 'success';
                } else {
                    $_SESSION['message'] = $result['message'];
                    $_SESSION['message_type'] = 'danger';
                }
                header('Location: ?action=author_deduplicate&threshold=' . $threshold);
                exit;
            }
        }

        // Поиск групп
        if (isset($_GET['threshold']) || isset($_GET['auto_merge'])) {
            $result = $deduplicator->findSimilarAuthors($thresholdFloat);
            $groups = $result['groups'];

            // Обновляем статистику
            $stats['groups_found'] = $result['stats']['groups_found'];
            $stats['comparisons'] = $result['stats']['comparisons'];
            $stats['time'] = $result['stats']['time'];
        }

        $data = [
            'groups' => $groups,
            'stats' => $stats,
            'history' => $history,
            'threshold' => $threshold,
            'mergeCount' => $mergeCount,
            'message' => $_SESSION['message'] ?? '',
            'message_type' => $_SESSION['message_type'] ?? '',
            'csrf_token' => Config::getCsrfToken(),
        ];

        unset($_SESSION['message'], $_SESSION['message_type']);

        $this->render('author_deduplicate', $data);
    }

    private function browseTable($tableName)
    {
        // Проверяем разрешенные таблицы
        $allowedTables = ['books', 'book_ratings', 'book_favorites', 'archives', 'bookmarks', 'reading_history', 'read_books', 'bookmark_tags', 'bookmarks_fts', 'bookmarks_fts_config', 'bookmarks_fts_data', 'bookmarks_fts_docsize', 'bookmarks_fts_idx', 'books_fts', 'books_fts_config', 'books_fts_data', 'books_fts_docsize', 'books_fts_idx', 'series', 'series_aliases', 'smart_shelf_prefs', 'smart_shelves'];



        if (!in_array($tableName, $allowedTables)) {
            $_SESSION['message'] = __('admin_error_access_denied');
            $_SESSION['message_type'] = 'danger';
            header('Location: ?action=database');

            return;
        }

        $page = isset($_GET['page']) ? max(1, (int) $_GET['page']) : 1;
        $perPage = 50;
        $offset = ($page - 1) * $perPage;

        try {
            $pdo = $this->db->getConnection();

            // Получаем общее количество записей
            $stmt = $pdo->query("SELECT COUNT(*) as count FROM `$tableName`");
            $total = $stmt->fetchColumn();

            // Получаем данные с LIMIT
            $stmt = $pdo->prepare("SELECT * FROM `$tableName` LIMIT :limit OFFSET :offset");
            $stmt->bindValue(':limit', $perPage, PDO::PARAM_INT);
            $stmt->bindValue(':offset', $offset, PDO::PARAM_INT);
            $stmt->execute();
            $rows = $stmt->fetchAll(PDO::FETCH_ASSOC);

            // Получаем названия колонок из первой строки (если есть данные)
            $columnNames = [];
            if (!empty($rows)) {
                $columnNames = array_keys($rows[0]);
            } else {
                // Если нет данных, получаем структуру таблицы
                if ('sqlite' === $this->db->getDbType()) {
                    $stmt = $pdo->query("PRAGMA table_info(\"$tableName\")");
                    $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    $columnNames = array_column($columns, 'name');
                } else {
                    $stmt = $pdo->query("DESCRIBE `$tableName`");
                    $columns = $stmt->fetchAll(PDO::FETCH_ASSOC);
                    $columnNames = array_column($columns, 'Field');
                }
            }

            // Формируем данные для шаблона
            $data = [
                'table_name' => $tableName,
                'rows' => $rows,
                'columns' => $columnNames,
                'total' => $total,
                'page' => $page,
                'perPage' => $perPage,
                'totalPages' => ceil($total / $perPage),
                'csrf_token' => Config::getCsrfToken(),
                'debug' => [
                    'has_rows' => !empty($rows),
                    'column_count' => count($columnNames),
                    'row_count' => count($rows),
                ],
            ];

            $this->render('browse_table', $data);

        } catch (Exception $e) {
            my_log('Error browsing table: ' . $e->getMessage());
            $_SESSION['message'] = __('admin_error_database') . ': ' . $e->getMessage();
            $_SESSION['message_type'] = 'danger';
            header('Location: ?action=database');
        }
    }

    private function showBookDeduplicate()
    {
        require_once __DIR__ . '/BookDeduplicator.php';
        $dedup = new BookDeduplicator();

        $threshold = isset($_GET['threshold']) ? (int) $_GET['threshold'] : 85;
        $threshold = max(50, min(99, $threshold));

        $data = [
            'stats' => $dedup->getStats(),
            'history' => $dedup->getDeletionHistory(50),
            'threshold' => $threshold,
            'csrf_token' => Config::getCsrfToken(),
        ];

        $this->render('book_deduplicate', $data);
    }

    private function showOrphaned()
    {
        require_once __DIR__ . '/OrphanedManager.php';
        $manager = new OrphanedManager();

        $u = $_GET['u'] ?? 'files';
        $u = ('archives' === $u) ? 'archives' : 'files';

        $data = [
            'tab' => $u,
            'entries' => $manager->list(),
            'stats' => $manager->stats(),
            'archive_analytics' => $manager->archiveAnalytics(200),
            'csrf_token' => Config::getCsrfToken(),
            'message' => $_SESSION['message'] ?? '',
            'message_type' => $_SESSION['message_type'] ?? '',
        ];

        unset($_SESSION['message'], $_SESSION['message_type']);

        $this->render('orphaned', $data);
    }

    // =================================================================
    // Серии книг (сущность series, Этап 1)
    // =================================================================

    private function seriesManager()
    {
        require_once __DIR__ . '/../lib/SeriesManager.php';

        return new SeriesManager();
    }

    private function smartShelves()
    {
        require_once __DIR__ . '/../lib/SmartShelves.php';

        return new SmartShelves();
    }

    private function showShelves()
    {
        $mgr = $this->smartShelves();
        $mgr->ensureSchema();

        $editId = isset($_GET['edit']) ? (int) $_GET['edit'] : 0;
        $editShelf = $editId > 0 ? $mgr->getShelf($editId) : null;

        $shelves = $mgr->listAllShelves();
        foreach ($shelves as &$s) {
            try {
                $s['books_count'] = $mgr->countShelfBooks($s, '');
            } catch (Throwable $e) {
                $s['books_count'] = 0;
            }
            $s['rules_desc'] = $mgr->describeRules($s['rules'] ?? []);
            $s['is_global'] = $mgr->isGlobal($s);
            $s['owner_label'] = $s['is_global'] ? __('admin_shelves_owner_global') : (string) $s['user_fingerprint'];
        }
        unset($s);

        $data = [
            'shelves' => $shelves,
            'edit_shelf' => $editShelf,
            'fields' => SmartShelves::fieldMeta(),
            'operators' => SmartShelves::operatorMeta(),
            'sorts' => SmartShelves::sortOptions(),
            'max_shelves' => SmartShelves::MAX_SHELVES,
            'max_per_user' => SmartShelves::MAX_PER_USER,
            'csrf_token' => Config::getCsrfToken(),
            'message' => $_SESSION['message'] ?? '',
            'message_type' => $_SESSION['message_type'] ?? '',
        ];

        unset($_SESSION['message'], $_SESSION['message_type']);

        $this->render('shelves', $data);
    }

    private function shelfSave()
    {
        $mgr = $this->smartShelves();
        $mgr->ensureSchema();

        $id = (int) ($_POST['id'] ?? 0);
        $title = (string) ($_POST['title'] ?? '');
        $sortBy = (string) ($_POST['sort_by'] ?? 'new');
        $showOnHome = !empty($_POST['show_on_home']);

        $fields = $_POST['field'] ?? [];
        $ops = $_POST['op'] ?? [];
        $vals = $_POST['value'] ?? [];
        $conds = [];
        if (is_array($fields)) {
            foreach (array_values($fields) as $i => $f) {
                $conds[] = [
                    'field' => (string) $f,
                    'op' => (string) ($ops[$i] ?? ''),
                    'value' => (string) ($vals[$i] ?? ''),
                ];
            }
        }
        $rules = ['match' => (string) ($_POST['match'] ?? 'all'), 'conditions' => $conds];

        try {
            $mgr->saveShelf($id, $title, $rules, $sortBy, $showOnHome);
            $_SESSION['message'] = __('admin_shelves_saved');
            $_SESSION['message_type'] = 'success';
        } catch (Throwable $e) {
            $_SESSION['message'] = $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }

        header('Location: ?action=shelves');
        exit;
    }

    private function shelfDelete()
    {
        $mgr = $this->smartShelves();
        $mgr->ensureSchema();

        $id = (int) ($_POST['id'] ?? 0);
        try {
            $mgr->deleteShelf($id);
            $_SESSION['message'] = __('admin_shelves_deleted');
            $_SESSION['message_type'] = 'success';
        } catch (Throwable $e) {
            $_SESSION['message'] = $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }

        header('Location: ?action=shelves');
        exit;
    }

    private function showSeries()
    {
        $mgr = $this->seriesManager();

        $query = trim((string) ($_GET['q'] ?? ''));
        $page = max(1, (int) ($_GET['page'] ?? 1));
        $perPage = 50;

        if ('' !== $query) {
            $items = $mgr->searchSeries($query, 200);
            $total = count($items);
            $totalPages = 1;
        } else {
            $total = $mgr->getSeriesCount();
            $totalPages = max(1, (int) ceil($total / $perPage));
            if ($page > $totalPages) {
                $page = $totalPages;
            }
            $items = $mgr->listSeries($page, $perPage, 'books');
        }

        // Подбор похожих серий выполняется через AJAX (admin/ajax/series_search.php),
        // поэтому здесь только стартовый порог слайдера.
        $threshold = isset($_GET['threshold']) ? (int) $_GET['threshold'] : 85;
        $threshold = max(50, min(99, $threshold));

        $data = [
            'items' => $items,
            'query' => $query,
            'page' => $page,
            'total' => $total,
            'total_pages' => $totalPages,
            'series_count' => $mgr->getSeriesCount(),
            'links_count' => $this->seriesLinksCount(),
            'threshold' => $threshold,
            'csrf_token' => Config::getCsrfToken(),
            'message' => $_SESSION['message'] ?? '',
            'message_type' => $_SESSION['message_type'] ?? '',
        ];

        unset($_SESSION['message'], $_SESSION['message_type']);

        $this->render('series', $data);
    }

    private function seriesLinksCount()
    {
        try {
            $pdo = Database::getInstance()->getConnection();

            return (int) $pdo->query('SELECT COUNT(*) FROM book_series')->fetchColumn();
        } catch (Throwable $e) {
            return 0;
        }
    }

    private function seriesRebuild()
    {
        try {
            $result = $this->seriesManager()->rebuild();
            $_SESSION['message'] = sprintf(
                __('admin_series_rebuild_done'),
                $result['processed'],
                $result['linked'],
                $result['series']
            );
            $_SESSION['message_type'] = 'success';
        } catch (Throwable $e) {
            $_SESSION['message'] = __('admin_series_error') . ': ' . $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }
        header('Location: ?action=series');
        exit;
    }

    private function seriesPrune()
    {
        try {
            $n = $this->seriesManager()->pruneEmptySeries();
            $_SESSION['message'] = sprintf(__('admin_series_prune_done'), $n);
            $_SESSION['message_type'] = 'success';
        } catch (Throwable $e) {
            $_SESSION['message'] = __('admin_series_error') . ': ' . $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }
        header('Location: ?action=series');
        exit;
    }

    private function seriesMerge()
    {
        $target = (int) ($_POST['target_id'] ?? 0);
        $sources = $_POST['source_ids'] ?? [];
        if (is_string($sources)) {
            $sources = preg_split('/[\s,]+/', $sources, -1, PREG_SPLIT_NO_EMPTY);
        }
        $sources = array_map('intval', (array) $sources);
        $sources = array_values(array_filter($sources, static function ($v) {
            return $v > 0;
        }));

        try {
            if ($target <= 0 || empty($sources)) {
                throw new Exception(__('admin_error_missing_params'));
            }
            $r = $this->seriesManager()->mergeSeries($sources, $target);
            $_SESSION['message'] = sprintf(__('admin_series_merge_done'), $r['moved'], $r['merged']);
            $_SESSION['message_type'] = 'success';
        } catch (Throwable $e) {
            $_SESSION['message'] = __('admin_series_error') . ': ' . $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }
        header('Location: ?action=series');
        exit;
    }

    private function seriesCoverSet()
    {
        $seriesId = (int) ($_POST['series_id'] ?? 0);
        $bookId = (int) ($_POST['book_id'] ?? 0);

        try {
            if ($seriesId <= 0) {
                throw new Exception(__('admin_error_missing_params'));
            }
            $this->seriesManager()->setCoverBook($seriesId, $bookId);
            $_SESSION['message'] = __('admin_series_cover_done');
            $_SESSION['message_type'] = 'success';
        } catch (Throwable $e) {
            $_SESSION['message'] = __('admin_series_error') . ': ' . $e->getMessage();
            $_SESSION['message_type'] = 'danger';
        }
        header('Location: ?action=series');
        exit;
    }

    private function handleOrphanedPost(string $action): void
    {
        require_once __DIR__ . '/OrphanedManager.php';
        $manager = new OrphanedManager();

        $_SESSION['message_type'] = 'success';

        switch ($action) {
            case 'orphaned_restore':
                $result = $manager->restore((string) ($_POST['entry_id'] ?? ''));
                $_SESSION['message'] = $result['message'];
                if (empty($result['success'])) {
                    $_SESSION['message_type'] = 'danger';
                }
                break;

            case 'orphaned_delete':
                $result = $manager->delete((string) ($_POST['entry_id'] ?? ''));
                $_SESSION['message'] = $result['message'];
                if (empty($result['success'])) {
                    $_SESSION['message_type'] = 'danger';
                }
                break;

            case 'orphaned_purge':
                $result = $manager->purgeExpired();
                $_SESSION['message'] = $result['message'];
                break;
        }

        header('Location: ?action=orphaned');
    }
}
