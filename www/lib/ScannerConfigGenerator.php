<?php

// require_once __DIR__.'/DbConfig.php';

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/PathManager.php';

class ScannerConfigGenerator
{
    /**
     * Сгенерировать конфиг для сканера.
     */
    public static function generate()
    {
        $configFile = PathManager::getScannerConfig();
        $configDir = dirname($configFile);

        // Создаем директорию для конфига если нужно
        if (!file_exists($configDir)) {
            @mkdir($configDir, 0755, true);
        }

        $content = self::buildConfigContent();

        file_put_contents($configFile, $content);
        @chmod($configFile, 0600);

        return $configFile;
    }

    /**
     * Собрать содержимое конфига.
     */
    private static function buildConfigContent()
    {

        //	$cores = shell_exec('nproc');
        //	$workers = trim($cores) -1;
        // $dbConfig = DbConfig::getConfig();
        $dbConfig = Config::getDbConfig();



        $content = "[database]\n";
        $content .= 'type = ' . $dbConfig['type'] . "\n";

        if (Config::isSqlite()) {
            $content .= 'path = ' . $dbConfig['path'] . "\n";
        } else {
            $content .= 'host = ' . $dbConfig['host'] . "\n";
            $content .= 'user = ' . $dbConfig['user'] . "\n";
            $content .= 'password = ' . $dbConfig['pass'] . "\n";
            $content .= 'database = ' . $dbConfig['name'] . "\n";
        }

        $content .= "\n[scanner]\n";
        $content .= 'books_dir = ' . PathManager::getBooksDir() . "\n";
        $content .= 'log_file = ' . PathManager::getCacheDir() . "/scanner.log\n";

        $content .= "rescan_unchanged =  no\n";
        $content .= "enable_inpx =  no\n";
        $content .= "clear_database_inpx =  no\n";
        $content .= "log_level =  info\n";
        $content .= "hash_algorithm =  md5\n";
        $content .= "batch_size =  100\n";
        $content .= 'num_workers = ' . self::detectWorkerCount() . "\n";
        $content .= "find_dup =  yes\n";


        return $content;
    }

    /**
     * Разумное число рабочих процессов сканера: max(1, min(8, nproc - 1)).
     *
     * Число CPU берём из nproc либо /proc/cpuinfo, с безопасным фолбэком на 1.
     */
    private static function detectWorkerCount()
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
}
