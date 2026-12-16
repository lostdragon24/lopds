<?php
require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../init.php';

header('Content-Type: application/opensearchdescription+xml; charset=utf-8');

// Определяем протокол и baseUrl так же, как в opds.php
$protocol = 'http';
if (!empty($_SERVER['HTTP_X_FORWARDED_PROTO'])) {
    $protocol = $_SERVER['HTTP_X_FORWARDED_PROTO'];
} elseif (!empty($_SERVER['HTTPS']) && 'off' !== $_SERVER['HTTPS']) {
    $protocol = 'https';
} elseif (isset($_SERVER['SERVER_PORT']) && 443 == $_SERVER['SERVER_PORT']) {
    $protocol = 'https';
}

$host = $_SERVER['HTTP_HOST'];
$baseUrl = $protocol . '://' . $host . dirname(dirname($_SERVER['SCRIPT_NAME']));

echo '<?xml version="1.0" encoding="UTF-8"?>';
?>
<OpenSearchDescription xmlns="http://a9.com/-/spec/opensearch/1.1/">
    <ShortName><?php echo htmlspecialchars(Config::getOpdsTitle() ?: 'Library'); ?></ShortName>
    <Description><?php echo htmlspecialchars(Config::getOpdsTitle() ?: 'Library'); ?> — поиск книг</Description>
    <InputEncoding>UTF-8</InputEncoding>
    <OutputEncoding>UTF-8</OutputEncoding>
    <Url type="application/atom+xml;profile=opds-catalog;kind=acquisition"
         template="<?php echo htmlspecialchars($baseUrl); ?>/api/opds.php?search={searchTerms}"/>
    <Url type="text/html"
         template="<?php echo htmlspecialchars($baseUrl); ?>/index.php?q={searchTerms}"/>
</OpenSearchDescription>