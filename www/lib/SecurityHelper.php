<?php

class SecurityHelper
{
    private static $instance;
    private $rateLimit = [];

    private function __construct()
    {
        // Пустой конструктор
    }

    public static function getInstance()
    {
        if (null === self::$instance) {
            self::$instance = new self();
        }

        return self::$instance;
    }

    /**
     * Добавление заголовков безопасности.
     */
    public function addSecurityHeaders()
    {
        // Базовые заголовки безопасности
        header('X-XSS-Protection: 1; mode=block');
        header('X-Content-Type-Options: nosniff');
        header('X-Frame-Options: SAMEORIGIN');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Permissions-Policy: camera=(), microphone=(), geolocation=(), interest-cohort=()');

        if (isset($_SERVER['HTTPS']) && 'on' === $_SERVER['HTTPS']) {
            header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
        }

        // ============================================
        // CONTENT SECURITY POLICY (CSP)
        // ============================================
        $directives = [
            "default-src 'self'",

            // Скрипты: свои, CDN, inline, wasm, blob (для EPUB.js и PDF.js)
            "script-src 'self' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com 'unsafe-inline' 'wasm-unsafe-eval' blob:",

            // Стили: CDN, inline, data:, blob: (EPUB.js создаёт <style> через blob)
            "style-src 'self' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com 'unsafe-inline' data: blob:",

            // Изображения
            "img-src 'self' data: blob: https:",

            // Шрифты
            "font-src 'self' https://cdnjs.cloudflare.com data:",

            // Сетевые запросы
            "connect-src 'self' blob: data:",

            // iframe: читатели FB2/EPUB/PDF
            "frame-src 'self' blob: data:",

            // Запрет embed/object
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
        ];

        // upgrade-insecure-requests осмысленен только для HTTPS-страниц:
        // на HTTP он заставляет браузер грузить css/js по https и ломает вёрстку.
        if (isset($_SERVER['HTTPS']) && 'on' === $_SERVER['HTTPS']) {
            $directives[] = 'upgrade-insecure-requests';
        }

        $csp = implode('; ', $directives);

        header("Content-Security-Policy: $csp");
    }

    /**
     * Санитизация IP адреса.
     */
    public function sanitizeIp($ip)
    {
        if (filter_var($ip, FILTER_VALIDATE_IP)) {
            return $ip;
        }

        return '0.0.0.0';
    }

    /**
     * Санитизация поискового запроса.
     */
    public function sanitizeSearchQuery($query)
    {
        if (empty($query)) {
            return '';
        }

        $query = strip_tags($query);
        $query = preg_replace('/[^\p{L}\p{N}\s\-_]/u', '', $query);
        $query = trim($query);

        return mb_substr($query, 0, 100);
    }

    /**
     * Санитизация поля поиска.
     */
    public function sanitizeSearchField($field)
    {
        $allowed = ['all', 'title', 'author', 'genre', 'series'];

        return in_array($field, $allowed, true) ? $field : 'all';
    }

    /**
     * Санитизация имени файла.
     */
    public function sanitizeFilename($filename)
    {
        $filename = basename($filename);
        $filename = preg_replace('/[^\w\-\.\s]/u', '', $filename);
        $filename = preg_replace('/\.{2,}/', '.', $filename);

        return mb_substr($filename, 0, 200);
    }

    /**
     * Запуск сессии если не запущена.
     */
    public function startSession()
    {
        if (PHP_SESSION_NONE === session_status()) {
            session_start();
        }
    }

    /**
     * Генерация CSRF токена.
     */
    public function generateCsrfToken()
    {
        $this->startSession();
        if (!isset($_SESSION['csrf_token'])) {
            $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
        }

        return $_SESSION['csrf_token'];
    }

    /**
     * Rate limiting.
     *
     * Персистентное скользящее окно: сначала APCu, иначе файловое
     * хранилище в Config::getCacheDir(). Ключ должен включать ip+action.
     *
     * @return bool true — запрос разрешён, false — лимит исчерпан
     */
    public function checkRateLimit($key, $limit, $window)
    {
        $now = time();
        $key = (string) $key;
        $limit = (int) $limit;
        $window = (int) $window;

        if ($limit <= 0 || $window <= 0) {
            return true;
        }

        // ============================================
        // 1. APCu (если реально доступен в текущем SAPI)
        // ============================================
        if (function_exists('apcu_fetch')
            && function_exists('apcu_enabled')
            && apcu_enabled()) {
            $apcuKey = 'rate_limit_' . md5($key);
            $timestamps = apcu_fetch($apcuKey);
            if (!is_array($timestamps)) {
                $timestamps = [];
            }

            $timestamps = array_values(array_filter($timestamps, function ($ts) use ($now, $window) {
                return is_numeric($ts) && $ts > ($now - $window);
            }));

            if (count($timestamps) >= $limit) {
                apcu_store($apcuKey, $timestamps, $window);

                return false;
            }

            $timestamps[] = $now;
            apcu_store($apcuKey, $timestamps, $window);

            return true;
        }

        // ============================================
        // 2. Файловое хранилище (fallback)
        // ============================================
        $dir = rtrim(Config::getCacheDir(), '/') . '/rate_limits';
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            // Не можем сохранить — не блокируем работу сайта.
            return true;
        }

        $file = $dir . '/' . md5($key) . '.json';
        $fh = @fopen($file, 'c+');
        if (false === $fh) {
            return true;
        }

        if (!flock($fh, LOCK_EX)) {
            fclose($fh);

            return true;
        }

        $raw = stream_get_contents($fh);
        $timestamps = json_decode((string) $raw, true);
        if (!is_array($timestamps)) {
            $timestamps = [];
        }

        $timestamps = array_values(array_filter($timestamps, function ($ts) use ($now, $window) {
            return is_numeric($ts) && $ts > ($now - $window);
        }));

        if (count($timestamps) >= $limit) {
            ftruncate($fh, 0);
            rewind($fh);
            fwrite($fh, json_encode($timestamps));
            fflush($fh);
            flock($fh, LOCK_UN);
            fclose($fh);

            return false;
        }

        $timestamps[] = $now;
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($timestamps));
        fflush($fh);
        flock($fh, LOCK_UN);
        fclose($fh);

        return true;
    }

    /**
     * Санитизация HTML-содержимого книги (FB2).
     *
     * Разрешены только безопасные теги и атрибуты. Опасные теги
     * (script/style/iframe/object/embed и подобные) удаляются целиком
     * вместе с содержимым; прочие неизвестные теги разворачиваются
     * (контент сохраняется). Все on*-атрибуты вырезаются,
     * javascript:/vbscript: запрещены; href/src допускают только
     * http/https, относительные пути и data:image/*.
     *
     * @return string безопасный HTML
     */
    public function sanitizeBookContent($content)
    {
        $content = (string) $content;
        if ('' === $content) {
            return '';
        }

        // Теги, которые сохраняем.
        $allowedTags = [
            'p', 'br', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
            'strong', 'b', 'em', 'i', 'u', 's', 'sub', 'sup',
            'ul', 'ol', 'li', 'blockquote', 'pre', 'code',
            'div', 'span', 'a', 'img', 'hr',
            'table', 'thead', 'tbody', 'tfoot', 'tr', 'td', 'th',
        ];

        // Теги, которые удаляем целиком (вместе с содержимым).
        $dangerousTags = [
            'script', 'style', 'iframe', 'object', 'embed', 'applet',
            'meta', 'link', 'base', 'form', 'input', 'button', 'textarea',
            'select', 'option', 'svg', 'math', 'template', 'noscript',
        ];

        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);

        // Префикс <?xml encoding> заставляет libxml трактовать вход как UTF-8.
        $loaded = $dom->loadHTML(
            '<?xml encoding="UTF-8" ?>' . $content,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING,
        );

        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if (false === $loaded) {
            return '';
        }

        $dom->encoding = 'UTF-8';

        $body = $dom->getElementsByTagName('body')->item(0);
        if (!$body) {
            return '';
        }

        $this->sanitizeDomChildren($body, $allowedTags, $dangerousTags);

        $html = '';
        foreach ($body->childNodes as $child) {
            $html .= (string) $dom->saveHTML($child);
        }

        return $html;
    }

    /**
     * Рекурсивная очистка дочерних DOM-узлов.
     */
    private function sanitizeDomChildren(DOMNode $node, array $allowedTags, array $dangerousTags): void
    {
        $child = $node->firstChild;

        while (null !== $child) {
            $next = $child->nextSibling;

            if (XML_ELEMENT_NODE === $child->nodeType) {
                $tag = strtolower($child->nodeName);

                if (in_array($tag, $dangerousTags, true)) {
                    // Опасный тег — удаляем вместе с содержимым.
                    $node->removeChild($child);
                } elseif (in_array($tag, $allowedTags, true)) {
                    $this->sanitizeDomAttributes($child);
                    $this->sanitizeDomChildren($child, $allowedTags, $dangerousTags);
                } else {
                    // Неизвестный, но не опасный тег: убираем сам тег,
                    // сохраняя (уже очищенное) содержимое.
                    $this->sanitizeDomChildren($child, $allowedTags, $dangerousTags);
                    while (null !== $child->firstChild) {
                        $node->insertBefore($child->firstChild, $child);
                    }
                    $node->removeChild($child);
                }
            } elseif (XML_COMMENT_NODE === $child->nodeType) {
                $node->removeChild($child);
            }

            $child = $next;
        }
    }

    /**
     * Очистка атрибутов элемента.
     */
    private function sanitizeDomAttributes(DOMElement $element): void
    {
        if (!$element->hasAttributes()) {
            return;
        }

        $tag = strtolower($element->nodeName);
        $toRemove = [];

        foreach ($element->attributes as $attr) {
            $name = strtolower($attr->nodeName);
            $value = (string) $attr->nodeValue;

            // Обработчики событий и inline-стили — удаляем.
            if (0 === strpos($name, 'on') || 'style' === $name) {
                $toRemove[] = $attr->nodeName;
                continue;
            }

            // data-* и aria-* инертны (нужны для подсветок/аннотаций).
            if (0 === strpos($name, 'data-') || 0 === strpos($name, 'aria-')) {
                continue;
            }

            if ('href' === $name) {
                if ('a' !== $tag || !self::isSafeUrl($value)) {
                    $toRemove[] = $attr->nodeName;
                }
                continue;
            }

            if ('src' === $name) {
                if ('img' !== $tag || !self::isSafeUrl($value)) {
                    $toRemove[] = $attr->nodeName;
                }
                continue;
            }

            $common = ['class', 'id', 'title', 'dir', 'lang', 'align', 'colspan', 'rowspan'];
            $img = ['class', 'id', 'title', 'alt', 'loading', 'width', 'height'];
            $allowed = ('img' === $tag) ? $img : $common;

            if (!in_array($name, $allowed, true)) {
                $toRemove[] = $attr->nodeName;
            }
        }

        foreach ($toRemove as $name) {
            $element->removeAttribute($name);
        }
    }

    /**
     * Проверка URL на безопасность (href/src).
     */
    private static function isSafeUrl($url): bool
    {
        $url = trim((string) $url);

        if ('' === $url) {
            return false;
        }

        // Управляющие символы (в т.ч. CR/LF/NUL) недопустимы.
        if (preg_match('/[\x00-\x1F\x7F]/', $url)) {
            return false;
        }

        // Протокол-относительные ссылки (//evil.com) запрещаем.
        if (0 === strpos($url, '//')) {
            return false;
        }

        $lower = strtolower($url);

        if (false !== strpos($lower, 'javascript:')
            || false !== strpos($lower, 'vbscript:')) {
            return false;
        }

        // Относительные пути и якоря.
        if (0 === strpos($url, '/')
            || 0 === strpos($url, '#')
            || 0 === strpos($url, '?')) {
            return true;
        }

        if (0 === strpos($lower, 'http://') || 0 === strpos($lower, 'https://')) {
            return true;
        }

        if (0 === strpos($lower, 'data:')) {
            // Только data:image/* в base64.
            return (bool) preg_match('#^data:image/[a-z0-9.+-]+;base64,#i', $url);
        }

        // Любая другая схема (mailto:, ftp:, file: и т.п.) запрещена.
        if (preg_match('#^[a-z][a-z0-9.+-]*:#i', $url)) {
            return false;
        }

        // Обычный относительный путь ("images/1.jpg").
        return true;
    }

    public function validateCsrfToken($token)
    {
        $this->startSession();
        if (empty($token) || empty($_SESSION['csrf_token'])) {
            my_log('CSRF validate: empty token or session token');

            return false;
        }
        $result = hash_equals($_SESSION['csrf_token'], $token);
        my_log('CSRF validate: ' . ($result ? 'success' : 'failed'));

        return $result;
    }
}
