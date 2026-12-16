<?php

// lib/ArchiveReader.php

class ArchiveReader
{
    /**
     * Расширения, которые считаются «книжными» файлами внутри архива.
     */
    public const BOOK_EXTENSIONS = ['fb2', 'epub', 'pdf', 'txt', 'mobi'];

    /**
     * Открыть архив и вернуть список книжных файлов внутри него.
     *
     * Возвращает массив записей ['name' => внутренний путь, 'size' => размер, 'ext' => расширение]
     * либо null, если архив не удалось открыть.
     *
     * Учитываются только файлы книжных форматов (BOOK_EXTENSIONS); каталоги,
     * служебные файлы (__MACOSX/, .DS_Store, скрытые) игнорируются.
     */
    public static function listBookEntries($archivePath)
    {
        if (!file_exists($archivePath)) {
            return null;
        }

        $zip = new ZipArchive();
        if (true !== $zip->open($archivePath)) {
            return null;
        }

        $entries = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $stat = $zip->statIndex($i);
            if (false === $stat) {
                continue;
            }

            $name = $stat['name'];

            // Каталоги
            if ('' === $name || '/' === substr($name, -1)) {
                continue;
            }

            // Служебные файлы macOS и скрытые файлы
            if (0 === strpos($name, '__MACOSX/')) {
                continue;
            }
            $base = basename($name);
            if ('' === $base || '.' === $base[0]) {
                continue;
            }

            $fileExt = strtolower(pathinfo($name, PATHINFO_EXTENSION));
            if (!in_array($fileExt, self::BOOK_EXTENSIONS, true)) {
                continue;
            }

            $entries[] = [
                'name' => $name,
                'size' => (int) $stat['size'],
                'ext'  => $fileExt,
            ];
        }

        $zip->close();

        return $entries;
    }

    public function extractFile($archivePath, $internalPath)
    {
        if (!file_exists($archivePath)) {
            return null;
        }

        $ext = strtolower(pathinfo($archivePath, PATHINFO_EXTENSION));

        switch ($ext) {
            case 'rar':
                return $this->extractFromRar($archivePath, $internalPath);
            case '7z':
                return $this->extractFrom7z($archivePath, $internalPath);
            case 'zip':
            default:
                // ZIP — основной формат; расширение может отсутствовать
                // (например, временный файл загрузки из админки).
                return $this->extractFromZip($archivePath, $internalPath);
        }
    }

    private function extractFromZip($archivePath, $internalPath)
    {
        $zip = new ZipArchive();
        if (true !== $zip->open($archivePath)) {
            return null;
        }

        $content = $zip->getFromName($internalPath);
        $zip->close();

        return $content;
    }

    private function extractFromRar($archivePath, $internalPath)
    {
        $rar = rar_open($archivePath);
        if (!$rar) {
            return null;
        }

        $entry = rar_entry_get($rar, $internalPath);
        if (!$entry) {
            rar_close($rar);

            return null;
        }

        $content = $entry->getStream();
        rar_close($rar);

        if ($content) {
            return stream_get_contents($content);
        }

        return null;
    }

    private function extractFrom7z($archivePath, $internalPath)
    {
        // Защита от path traversal во внутреннем пути архива
        if (self::hasPathTraversal($internalPath)) {
            return null;
        }

        // Используем exec для 7z; КАЖДЫЙ аргумент экранируем отдельно
        $tempDir = sys_get_temp_dir() . '/7z_extract_' . uniqid();
        mkdir($tempDir, 0777, true);

        $cmd = '7z x -y '
            . escapeshellarg($archivePath)
            . ' -o' . escapeshellarg($tempDir)
            . ' ' . escapeshellarg($internalPath)
            . ' 2>&1';

        exec($cmd, $output, $returnCode);

        if (0 !== $returnCode) {
            rmdir($tempDir);

            return null;
        }

        $extractedFile = $tempDir . '/' . basename($internalPath);
        if (!file_exists($extractedFile)) {
            rmdir($tempDir);

            return null;
        }

        $content = file_get_contents($extractedFile);
        unlink($extractedFile);
        rmdir($tempDir);

        return $content;
    }

    /**
     * Проверка внутреннего пути на path traversal ('..' сегменты).
     */
    private static function hasPathTraversal($path)
    {
        $path = str_replace('\\', '/', (string) $path);

        if ('' === $path) {
            return true;
        }

        foreach (explode('/', $path) as $segment) {
            if ('..' === $segment) {
                return true;
            }
        }

        return false;
    }
}
