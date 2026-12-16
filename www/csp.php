<?php

// Определяем протокол (допускаем только http/https)
$protocol = 'http';
if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
    // За прокси
    $protocol = ('https' === strtolower(trim((string) $_SERVER['HTTP_X_FORWARDED_PROTO']))) ? 'https' : 'http';
} elseif (!empty($_SERVER['HTTPS']) && 'off' !== $_SERVER['HTTPS']) {
    $protocol = 'https';
} elseif (isset($_SERVER['SERVER_PORT']) && 443 == $_SERVER['SERVER_PORT']) {
    $protocol = 'https';
}

// Валидируем Host: сырой HTTP_HOST в CSP не подставляем
// (защита от host-header injection).
$host = $_SERVER['HTTP_HOST'] ?? '';
if (!preg_match('/^(?:[A-Za-z0-9.\-]+|\[[0-9A-Fa-f:]+\])(?::\d{1,5})?$/', $host)) {
    $host = $_SERVER['SERVER_NAME'] ?? 'localhost';
    if (!preg_match('/^[A-Za-z0-9.\-]+$/', (string) $host)) {
        $host = 'localhost';
    }
}
$baseUrl = $protocol . '://' . $host;

// Базовые директивы CSP
$csp = "default-src 'self'; ";

// Разрешаем скрипты с CDN и своего домена
$csp .= "script-src 'self' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com 'unsafe-inline' 'wasm-unsafe-eval' $baseUrl; ";

// Стили
$csp .= "style-src 'self' https://cdn.jsdelivr.net https://cdnjs.cloudflare.com 'unsafe-inline' data: $baseUrl; ";

// Изображения
$csp .= "img-src 'self' data: blob: https: http:; ";

// Шрифты
$csp .= "font-src 'self' https://cdnjs.cloudflare.com data: $baseUrl; ";

// Подключения
$csp .= "connect-src 'self' $baseUrl; ";

// Фреймы
$csp .= "frame-src 'self' blob:; ";

// Остальное
$csp .= "object-src 'none'; base-uri 'self'; form-action 'self';";

// Устанавливаем заголовок
header("Content-Security-Policy: $csp");
