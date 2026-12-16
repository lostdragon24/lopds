<?php

// lib/ScannerManager.php

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/SecurityHelper.php';
require_once __DIR__ . '/PageCache.php';
require_once __DIR__ . '/../init.php';

class ScannerManager
{
    private $db;
    private $security;
    private $scannerPath;
    private $configPath;
    private $lockFile;
    private $logFile;

    public function __construct()
    {
        $this->security = SecurityHelper::getInstance();
        $this->scannerPath = Config::getScannerPath();
        $this->configPath = Config::getScannerConfig();

        $cacheDir = Config::getCacheDir();
        $this->lockFile = $cacheDir . '/scanner.lock';
        $this->logFile = $cacheDir . '/scanner.log';
    }

    private function initDatabase()
    {
        if (null === $this->db) {
            if (!defined('INSTALL_MODE') || INSTALL_MODE !== true) {
                require_once __DIR__ . '/Database.php';
                $this->db = Database::getInstance();
            }
        }

        return $this->db;
    }

    public function isAvailable()
    {
        return file_exists($this->scannerPath) && is_executable($this->scannerPath);
    }

    public function getVersion()
    {
        if (!$this->isAvailable()) {
            return null;
        }

        try {
            // Выполняем команду и получаем вывод
            $cmd = escapeshellcmd($this->scannerPath) . ' --version 2>&1';
            $output = shell_exec($cmd);

            if (empty($output)) {
                return null;
            }

            $patterns = [
                '/v([0-9]+\.[0-9]+\.[0-9]+)/i',
                '/version[:\s]+([0-9]+\.[0-9]+\.[0-9]+)/i',
                '/([0-9]+\.[0-9]+\.[0-9]+)/',
            ];

            foreach ($patterns as $pattern) {
                if (preg_match($pattern, $output, $matches)) {
                    return $matches[1];
                }
            }

            // Если не нашли паттерн, возвращаем первые 50 символов вывода
            return trim(substr($output, 0, 50));

        } catch (Exception $e) {
            my_log('Error getting scanner version: ' . $e->getMessage());

            return null;
        }
    }

    public function getScannerInfo()
    {
        $info = [
            'available' => $this->isAvailable(),
            'path' => $this->scannerPath,
            'version' => null,
            'executable' => false,
            'readable' => false,
            'size' => null,
            'size_formatted' => null,
            'modified' => null,
        ];

        if ($info['available']) {
            $info['executable'] = is_executable($this->scannerPath);
            $info['readable'] = is_readable($this->scannerPath);
            $info['version'] = $this->getVersion();

            if (file_exists($this->scannerPath)) {
                $info['size'] = filesize($this->scannerPath);
                $info['size_formatted'] = $this->formatBytes($info['size']);
                $info['modified'] = date('d.m.Y H:i:s', filemtime($this->scannerPath));
            }
        }

        return $info;
    }

    private function formatBytes($bytes, $precision = 2)
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];

        $bytes = max($bytes, 0);
        $pow = floor(($bytes ? log($bytes) : 0) / log(1024));
        $pow = min($pow, count($units) - 1);

        $bytes /= pow(1024, $pow);

        return round($bytes, $precision) . ' ' . $units[$pow];
    }

    public function getLogFile()
    {
        return $this->logFile;
    }

    public function isRunning()
    {
        if (file_exists($this->lockFile)) {
            $pid = (int) trim(file_get_contents($this->lockFile));
            if ($pid > 0 && function_exists('posix_kill')) {
                // Даем процессу время на запуск
                usleep(100000); // 0.1 секунды
                if (posix_kill($pid, 0)) {
                    return true;
                }
            }
            // Процесс мёртв, удаляем lock-файл
            @unlink($this->lockFile);
        }

        return false;
    }

    public function getPid()
    {
        if (file_exists($this->lockFile)) {
            return trim(file_get_contents($this->lockFile));
        }

        return null;
    }

    public function getStartTime()
    {
        if (file_exists($this->lockFile)) {
            return filemtime($this->lockFile);
        }

        return null;
    }

    public function start($background = true, $mode = 'normal')
    {

        PageCache::clear();
        // После сканирования каталог изменится — сбрасываем и кэш OPDS-лент,
        // иначе клиенты до часа видят устаревшие фиды (в т.ч. жанры).
        Cache::invalidateByType('opds_feeds');
        my_log('=== SCANNER START ===');
        my_log("Mode: $mode, Background: " . ($background ? 'yes' : 'no'));
        my_log('Scanner path: ' . $this->scannerPath);
        my_log('Config path: ' . $this->configPath);

        if (!$this->isAvailable()) {
            my_log('Scanner not available at: ' . $this->scannerPath);
            throw new Exception(sprintf(__('scanner_error_not_available'), $this->scannerPath));
        }

        if ($this->isRunning()) {
            $pid = $this->getPid();
            my_log('Scanner already running with PID: ' . $pid);
            throw new Exception(sprintf(__('scanner_error_already_running'), $pid));
        }


        if (class_exists('Database')) {
            Database::getInstance()->disconnect();
        }


        $forInpx = ('inpx' === $mode);

        error_log('Проверка состояния переменной forInpx: ' . $forInpx);
        //    if ($forInpx || !file_exists($this->configPath)) {
        //        error_log("start: - запись файла конфигурации: " . $forInpx);
        //        $this->generateScannerConfig($forInpx);
        //    }

        // $this->generateScannerConfig();
        $this->generateScannerConfig($forInpx);

        if (!file_exists($this->configPath)) {
            my_log('Failed to create scanner config at: ' . $this->configPath);
            throw new Exception(__('scanner_error_config_failed'));
        }

        if (!is_executable($this->scannerPath)) {
            my_log('Scanner binary is not executable: ' . $this->scannerPath);
            throw new Exception(__('scanner_error_not_executable'));
        }

        session_write_close();
        $cmd = escapeshellcmd($this->scannerPath) . ' ' . escapeshellarg($this->configPath);

        switch ($mode) {
            case 'quick':
                $cmd .= ' --quick';
                break;
            case 'inpx':
                $inpxFile = $this->findInpxFile(Config::getBooksDir());
                if ($inpxFile) {
                    $cmd .= ' --inpx=' . escapeshellarg($inpxFile);
                    my_log('Using INPX file: ' . $inpxFile);
                }
                break;
            case 'force':
                $cmd .= ' --force';
                break;
        }

        my_log('Command: ' . $cmd);

        if ($background) {
            if (0 == strncasecmp(PHP_OS, 'WIN', 3)) {
                $cmd = 'start /B ' . $cmd . ' > NUL 2>&1';
                pclose(popen($cmd, 'r'));
                $pid = null;
                my_log('Started in background on Windows');
            } else {
                $cmd = 'nohup ' . $cmd . ' >> ' . escapeshellarg($this->logFile) . ' 2>&1 & echo $!';
                //$cmd = 'setsid nohup ' . $cmd . ' >> ' . escapeshellarg($this->logFile) . ' 2>&1' . ' < /dev/null & echo $!';

                my_log('Executing: ' . $cmd);

                $output = shell_exec($cmd);
                my_log('Shell exec output: ' . ($output ?: 'empty'));

                if ($output) {
                    $pid = trim($output);
                    my_log('Got PID: ' . $pid);

                    if (false !== file_put_contents($this->lockFile, $pid)) {
                        my_log('Lock file created successfully: ' . $this->lockFile);
                    } else {
                        my_log('FAILED to create lock file: ' . $this->lockFile);
                        my_log('Error: ' . (error_get_last()['message'] ?? 'unknown'));
                    }

                    $this->log(sprintf(__('scanner_log_started'), $mode, $pid));
                } else {
                    my_log('Failed to get PID from shell_exec');
                }
            }

            return [
                'success' => true,
                'message' => sprintf(__('scanner_started'), $mode),
                'pid' => $pid ?? null,
                'mode' => $mode,
            ];
        }
        $output = [];
        $returnCode = 0;
        exec($cmd . ' 2>&1', $output, $returnCode);

        my_log('Return code: ' . $returnCode);
        my_log('Output: ' . implode("\n", $output));

        $this->log(sprintf(__('scanner_log_completed'), $mode, $returnCode));

        return [
            'success' => 0 === $returnCode,
            'message' => implode("\n", $output),
            'return_code' => $returnCode,
            'mode' => $mode,
        ];
    }

    public function stop()
    {
        if (!$this->isRunning()) {
            return ['success' => false, 'message' => __('scanner_error_not_running')];
        }

        $pid = (int) trim(file_get_contents($this->lockFile));

        if (0 == strncasecmp(PHP_OS, 'WIN', 3)) {
            exec('taskkill /F /PID ' . $pid);
        } else {
            if (function_exists('posix_kill')) {
                posix_kill($pid, defined('SIGTERM') ? SIGTERM : 15);
                sleep(2);
                if (posix_kill($pid, 0)) {
                    posix_kill($pid, defined('SIGKILL') ? SIGKILL : 9);
                }
            } else {
                exec('kill -TERM ' . escapeshellarg((string) $pid) . ' 2>/dev/null');
                sleep(2);
                exec('kill -9 ' . escapeshellarg((string) $pid) . ' 2>/dev/null');
            }
        }

        $this->log(sprintf(__('scanner_log_stopped'), $pid));
        @unlink($this->lockFile);

        return [
            'success' => true,
            'message' => __('scanner_stopped'),
        ];
    }

    public function getStatus()
    {
        $status = [
            'available' => $this->isAvailable(),
            'running' => $this->isRunning(),
            'scanner_path' => $this->scannerPath,
            'config_path' => $this->configPath,
            'log_file' => $this->logFile,
            'last_log' => $this->getLastLogLines(50),
        ];

        if ($this->isRunning()) {
            $pid = $this->getPid();
            if ($pid) {
                $status['pid'] = $pid;
            }
            $startTime = $this->getStartTime();
            if ($startTime) {
                $status['started_at'] = date('Y-m-d H:i:s', $startTime);
                $status['running_for'] = $this->formatTimeDiff($startTime);
            }
        }

        return $status;
    }

    public function getStats()
    {
        try {
            $db = $this->initDatabase();
            if (!$db || !$db->isAvailable()) {
                return [
                    'total_books' => 0,
                    'archives_count' => 0,
                    'last_scan' => null,
                    'scans_count' => 0,
                ];
            }

            // Получаем общее количество книг
            $stmt = $db->getConnection()->query('SELECT COUNT(*) FROM books');
            $totalBooks = $stmt->fetchColumn();
            $stmt->closeCursor();

            // Получаем количество архивов
            $stmt = $db->getConnection()->query('SELECT COUNT(*) FROM archives');
            $archivesCount = $stmt->fetchColumn();
            $stmt->closeCursor();

            // Получаем время последнего сканирования
            $stmt = $db->getConnection()->query('SELECT MAX(last_scanned) FROM archives');
            $lastScan = $stmt->fetchColumn();
            $stmt->closeCursor();

            return [
                'total_books' => (int) $totalBooks,
                'archives_count' => (int) $archivesCount,
                'last_scan' => $lastScan ?: null,
                'scans_count' => (int) $archivesCount,
            ];

        } catch (Exception $e) {
            my_log('Error getting scanner stats: ' . $e->getMessage());

            return [
                'total_books' => 0,
                'archives_count' => 0,
                'last_scan' => null,
                'scans_count' => 0,
            ];
        }
    }

    /**
     * Получить общее количество архивов.
     */
    private function getTotalScansCount()
    {
        try {
            $db = $this->initDatabase();
            $stmt = $db->getConnection()->query('SELECT COUNT(*) as count FROM archives');
            $result = $stmt->fetch();
            $stmt->closeCursor();

            return $result['count'] ?? 0;
        } catch (Exception $e) {
            return 0;
        }
    }

    private function formatTimeDiff($timestamp)
    {
        $diff = time() - $timestamp;

        if ($diff < 60) {
            return $diff . ' ' . __('unit_seconds');
        } elseif ($diff < 3600) {
            return floor($diff / 60) . ' ' . __('unit_minutes') . ' ' . ($diff % 60) . ' ' . __('unit_seconds');
        } elseif ($diff < 86400) {
            return floor($diff / 3600) . ' ' . __('unit_hours') . ' ' . floor(($diff % 3600) / 60) . ' ' . __('unit_minutes');
        }

        return floor($diff / 86400) . ' ' . __('unit_days') . ' ' . floor(($diff % 86400) / 3600) . ' ' . __('unit_hours');

    }

    private function log($message)
    {
        $logEntry = sprintf(
            "[%s] %s\n",
            date('Y-m-d H:i:s'),
            $message,
        );
        file_put_contents($this->logFile, $logEntry, FILE_APPEND | LOCK_EX);
    }

    public function getLastLogLines($lines = 100)
    {
        if (!file_exists($this->logFile)) {
            return [];
        }

        $log = [];
        try {
            $file = new SplFileObject($this->logFile, 'r');
            $file->seek(PHP_INT_MAX);
            $totalLines = $file->key();

            $start = max(0, $totalLines - $lines);

            for ($i = $start; $i < $totalLines; ++$i) {
                $file->seek($i);
                $line = $file->current();
                if (false !== $line) {
                    $log[] = $line;
                }
            }
        } catch (Exception $e) {
            $allLines = file($this->logFile);
            if ($allLines) {
                $log = array_slice($allLines, -$lines);
            }
        }

        return $log;
    }

    public function clearLog()
    {
        if (file_exists($this->logFile)) {
            if (!unlink($this->logFile)) {
                throw new Exception(__('scanner_error_clear_log'));
            }
        }

        $header = '[' . date('Y-m-d H:i:s') . '] ' . __('scanner_log_created') . "\n";
        file_put_contents($this->logFile, $header);
        chmod($this->logFile, 0644);

        return true;
    }

    public function findInpxFile($dir)
    {
        if (!is_dir($dir)) {
            return null;
        }

        $files = scandir($dir);
        foreach ($files as $file) {
            if ('.' == $file || '..' == $file) {
                continue;
            }

            $path = $dir . '/' . $file;

            if (is_dir($path)) {
                $found = $this->findInpxFile($path);
                if ($found) {
                    return $found;
                }
            } elseif (is_file($path) && 'inpx' == strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
                return $path;
            }
        }

        return null;
    }

    public function hasInpxFile()
    {
        return null !== $this->findInpxFile(Config::getBooksDir());
    }

    /**
     * Разумное число рабочих процессов сканера: max(1, min(8, nproc - 1)).
     *
     * Число CPU берём из nproc либо /proc/cpuinfo, с безопасным фолбэком на 1.
     */
    private function getWorkerCount()
    {
        $cpus = 0;

        if (function_exists('shell_exec')) {
            $output = @shell_exec('nproc 2>/dev/null');
            if (is_string($output) && '' !== trim($output)) {
                $cpus = (int) trim($output);
            }
        }

        if ($cpus < 1 && is_readable('/proc/cpuinfo')) {
            $cpuinfo = @file_get_contents('/proc/cpuinfo');
            if (false !== $cpuinfo) {
                $cpus = substr_count($cpuinfo, 'processor');
            }
        }

        if ($cpus < 1) {
            $cpus = 1;
        }

        return max(1, min(8, $cpus - 1));
    }

    private function generateScannerConfig($forInpx = false)
    {
        $dbConfig = Config::getDbConfig();

        $content = '; Scanner config generated at ' . date('Y-m-d H:i:s') . "\n\n";

        $content .= "[database]\n";

        switch ($dbConfig['type']) {
            case 'sqlite':
                $content .= "type = sqlite\n";
                $content .= 'path = ' . $dbConfig['path'] . "\n";
                break;

            case 'mysql':
                $content .= "type = mysql\n";
                $content .= 'host = ' . $dbConfig['host'] . "\n";
                $content .= 'user = ' . $dbConfig['user'] . "\n";
                $content .= 'password = ' . $dbConfig['pass'] . "\n";
                $content .= 'database = ' . $dbConfig['name'] . "\n";
                if (!empty($dbConfig['port'])) {
                    $content .= 'port = ' . $dbConfig['port'] . "\n";
                }
                break;
        }

        $content .= "\n[scanner]\n";

        $booksDir = Config::getBooksDir();
        $booksDir = trim($booksDir, '"\'');
        $content .= 'books_dir = ' . $booksDir . "\n";

        $logFile = $this->logFile;
        $logFile = trim($logFile, '"\'');
        $content .= 'log_file = ' . $logFile . "\n";

        $content .= "rescan_unchanged = no\n";
        error_log('Проверям в генераторе конфига состяние INPX: ' . $forInpx);
        $content .= 'enable_inpx =  ' . ($forInpx ? 'yes' : 'no') . "\n";
        $content .= "clear_database_inpx =  no\n";
        $content .= "hash_algorithm = md5\n";
        $content .= "log_level = info\n";
        $content .= "extract_covers = yes\n";
        $content .= "extract_descriptions = yes\n";
        $content .= "batch_size =  100\n";
        $content .= 'num_workers = ' . $this->getWorkerCount() . "\n";
        $content .= "find_dup =  yes\n";

        $logDir = dirname($this->logFile);
        if (!file_exists($logDir)) {
            mkdir($logDir, 0755, true);
        }

        file_put_contents($this->configPath, $content);
        chmod($this->configPath, 0600);

        my_log('Generated scanner config with books_dir: ' . $booksDir);
    }

    public function checkDatabaseExists()
    {
        try {
            $dbConfig = Config::getDbConfig();

            if ('sqlite' === $dbConfig['type']) {
                return file_exists($dbConfig['path']);
            }
            try {
                $pdo = new PDO(
                    "mysql:host={$dbConfig['host']}",
                    $dbConfig['user'],
                    $dbConfig['pass'],
                );
                $stmt = $pdo->query('SELECT SCHEMA_NAME FROM INFORMATION_SCHEMA.SCHEMATA 
                                         WHERE SCHEMA_NAME = ' . $pdo->quote($dbConfig['name']));

                return false !== $stmt->fetch();
            } catch (Exception $e) {
                return false;
            }

        } catch (Exception $e) {
            my_log('Error checking database exists: ' . $e->getMessage());

            return false;
        }
    }

    public function checkTablesExist()
    {
        try {
            if (!class_exists('Database', false)) {
                require_once __DIR__ . '/Database.php';
            }

            $db = Database::getInstance();
            if (!$db->isAvailable()) {
                return false;
            }

            $pdo = $db->getConnection();
            $dbConfig = Config::getDbConfig();

            if ('sqlite' === $dbConfig['type']) {
                $stmt = $pdo->query("SELECT name FROM sqlite_master WHERE type='table' AND name='books'");

                return false !== $stmt->fetch();
            }
            $stmt = $pdo->query("SHOW TABLES LIKE 'books'");

            return false !== $stmt->fetch();
            $stmt->closeCursor();

        } catch (Exception $e) {
            my_log('Error checking tables exist: ' . $e->getMessage());

            return false;
        }
    }

    /**
     * Импорт метаданных из INPX-файла (быстрый импорт).
     *
     * @return array Результат операции
     *
     * @throws Exception
     */
    public function importInpx()
    {
        error_log('importInpx: - начало функции');

        if (!$this->isAvailable()) {
            throw new Exception(sprintf(__('scanner_error_not_available'), $this->scannerPath));
        }
        if ($this->isRunning()) {
            $pid = $this->getPid();
            throw new Exception(sprintf(__('scanner_error_already_running'), $pid));
        }

        // Явно генерируем конфиг с enable_inpx = yes
        $this->generateScannerConfig(true);

        // Запускаем в фоне с режимом inpx
        return $this->start(true, 'inpx');
    }
}
