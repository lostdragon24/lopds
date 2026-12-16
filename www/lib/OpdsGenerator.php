<?php

// lib/OpdsGenerator.php

require_once __DIR__ . '/Database.php';
require_once __DIR__ . '/GenreManager.php';
require_once __DIR__ . '/SeriesManager.php';
require_once __DIR__ . '/../init.php';

class OpdsGenerator
{
    private $db;
    private $baseUrl;
    /** @var SeriesManager */
    private $seriesMgr;
    /** @var SmartShelves */
    private $shelvesMgr;

    public function __construct($baseUrl)
    {
        $this->db = Database::getInstance();
        $this->baseUrl = rtrim($baseUrl, '/');
    }

    private function seriesManager()
    {
        if (null === $this->seriesMgr) {
            $this->seriesMgr = new SeriesManager();
        }

        return $this->seriesMgr;
    }

    private function smartShelves()
    {
        require_once __DIR__ . '/SmartShelves.php';
        if (null === $this->shelvesMgr) {
            $this->shelvesMgr = new SmartShelves();
            $this->shelvesMgr->ensureSchema();
        }

        return $this->shelvesMgr;
    }

    private function setOpdsLanguageFromConfig()
    {
        // Получаем язык из настроек
        $defaultLang = Config::getOpdsDefaultLang();

        // Если указан конкретный язык (не 'auto')
        if ('auto' !== $defaultLang && in_array($defaultLang, ['ru', 'en', 'ua', 'by', 'kz'])) {
            // Принудительно устанавливаем язык в переводчике
            if (class_exists('Translator')) {
                $translator = Translator::getInstance();
                $translator->setLanguage($defaultLang);

                // Перезагружаем жанры
                if (class_exists('GenreManager')) {
                    GenreManager::reload();
                }
            }

            return $defaultLang;
        }

        // Если 'auto' - используем язык из сессии или браузера
        return $this->getOpdsLanguage();
    }

    /**
     * Определить язык для OPDS-каталога
     * Приоритет: 1. Параметр lang в URL, 2. Настройка OPDS_DEFAULT_LANG, 3. Язык браузера, 4. Русский.
     */
    private function getOpdsLanguage()
    {
        // 1. Проверяем параметр lang в URL (позволяет OPDS-клиентам переключать язык)
        if (isset($_GET['lang']) && !empty($_GET['lang'])) {
            $requestedLang = $_GET['lang'];
            $availableLangs = ['ru', 'en', 'ua', 'by', 'kz'];
            if (in_array($requestedLang, $availableLangs)) {
                return $requestedLang;
            }
        }

        // 2. Получаем настройку из конфига
        $defaultLang = Config::getOpdsDefaultLang();

        // 3. Если 'auto' - определяем язык из сессии или браузера
        if ('auto' === $defaultLang) {
            // Пробуем получить из сессии
            if (PHP_SESSION_NONE === session_status()) {
                @session_start();
            }
            if (isset($_SESSION['user_lang'])) {
                return $_SESSION['user_lang'];
            }

            // Пробуем получить из cookie
            if (isset($_COOKIE['user_lang'])) {
                return $_COOKIE['user_lang'];
            }

            // Определяем из заголовка Accept-Language
            if (isset($_SERVER['HTTP_ACCEPT_LANGUAGE'])) {
                $browserLangs = explode(',', $_SERVER['HTTP_ACCEPT_LANGUAGE']);
                foreach ($browserLangs as $langWithPriority) {
                    $langCode = substr(trim($langWithPriority), 0, 2);
                    $availableLangs = ['ru', 'en', 'ua', 'by', 'kz'];
                    if (in_array($langCode, $availableLangs)) {
                        return $langCode;
                    }
                }
            }

            return 'ru';
        }

        return $defaultLang;
    }

    /**
     * Установить язык для OPDS-каталога.
     */
    private function setOpdsLanguage()
    {
        $lang = $this->getOpdsLanguage();

        // Устанавливаем язык в переводчике
        if (class_exists('Translator')) {
            $translator = Translator::getInstance();
            $translator->setLanguage($lang);

            // Перезагружаем жанры для нового языка
            if (class_exists('GenreManager')) {
                GenreManager::reload();
            }
        }

        return $lang;
    }

    public function generateCatalog()
    {
        // Устанавливаем язык для OPDS
        $this->setOpdsLanguageFromConfig();

        header('Content-Type: application/atom+xml; charset=utf-8');

        $page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
        $perPage = 25;

        // ===== ДОБАВЛЯЕМ СБОР ФИЛЬТРОВ =====
        $filters = $this->collectFilters();

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');

        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        $xml->writeElement('id', Config::getOpdsId() . ($page > 1 ? ':page:' . $page : ''));
        $xml->writeElement('title', Config::getOpdsTitle() . ($page > 1 ? ' - ' . __('opds_page') . ' ' . $page : ''));
        $xml->writeElement('updated', date('c'));
        $xml->writeElement('icon', $this->baseUrl . '/favicon.ico');

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        // Ссылка на сам каталог
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php' . ($page > 1 ? '?page=' . $page : ''));
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        // Ссылка на стартовую страницу
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        // Навигационные ссылки
        $this->addNavigationLinks($xml);

        // === Facets ===
        $this->addFacets($xml, 'catalog', $filters);

        // Пагинация
        $totalPages = ceil($this->db->getTotalBooksCount() / $perPage);
        $this->addPaginationLinks($xml, $page, $perPage, 'catalog', $totalPages, $filters);

        // Книги с пагинацией и фильтрацией
        $books = $this->db->getRecentBooks($perPage, ($page - 1) * $perPage, $filters);
        foreach ($books as $book) {
            $this->addBookEntry($xml, $book);
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Генерация результатов поиска.
     */
    public function generateSearchResults($query, $page = 1)
    {

        $filters = [];
        // Устанавливаем язык для OPDS
        $this->setOpdsLanguageFromConfig();

        if (Config::isDevelopment()) {
            my_log('OPDS Search called with query: ' . $query . ', page: ' . $page);
        }

        header('Content-Type: application/atom+xml; charset=utf-8');

        $perPage = 25;
        $booksCount = 0;

        try {
            $filters = $this->collectFilters();

            $booksCount = $this->db->getSearchCount($query, $filters);
            if (Config::isDevelopment()) {
                my_log("OPDS Search count for '$query': " . $booksCount);
            }

            $totalPages = $booksCount > 0 ? ceil($booksCount / $perPage) : 0;

            $xml = new XMLWriter();
            $xml->openMemory();
            $xml->setIndent(true);
            $xml->setIndentString('  ');

            $xml->startDocument('1.0', 'UTF-8');

            $xml->startElement('feed');
            $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
            $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
            $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

            $xml->writeElement('id', Config::getOpdsId() . ':search:' . urlencode($query) . ($page > 1 ? ':page:' . $page : ''));
            $xml->writeElement('title', sprintf(__('opds_search_results'), htmlspecialchars($query)) . ($page > 1 ? ' - ' . __('opds_page') . ' ' . $page : ''));
            $xml->writeElement('updated', date('c'));
            $xml->writeElement('icon', $this->baseUrl . '/favicon.ico');

            $xml->startElement('author');
            $xml->writeElement('name', Config::getOpdsAuthor());
            $xml->endElement();

            // Ссылка на сам каталог
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'self');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?search=' . urlencode($query) . ($page > 1 ? '&page=' . $page : ''));
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
            $xml->endElement();

            // Ссылка на стартовую страницу
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'start');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
            $xml->endElement();

            // Ссылка на OpenSearch Description
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'search');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opensearch.php');
            $xml->writeAttribute('type', 'application/opensearchdescription+xml');
            $xml->endElement();

            // Навигационные ссылки
            $this->addNavigationLinks($xml);

            // === Facets ===
            $this->addFacets($xml, 'catalog', $filters);

            // Пагинация
            $this->addPaginationLinks($xml, $page, $perPage, 'search', $totalPages, ['search' => $query]);

            $books = $this->db->searchBooks($query, 'all', $page, $perPage);
            if (Config::isDevelopment()) {
                my_log('OPDS: Found ' . count($books) . ' books');
            }

            if (count($books) > 0) {
                foreach ($books as $book) {
                    $this->addBookEntry($xml, $book);
                }
            } else {
                // Добавляем сообщение если ничего не найдено
                $xml->startElement('entry');
                $xml->writeElement('title', sprintf(__('opds_no_results'), htmlspecialchars($query)));
                $xml->writeElement('updated', date('c'));
                $xml->writeElement('content', __('opds_try_different'), 'text');

                $xml->startElement('link');
                $xml->writeAttribute('rel', 'alternate');
                $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
                $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
                $xml->endElement();

                $xml->endElement();
            }

            $xml->endElement();

            return $xml->outputMemory();
        } catch (Exception $e) {
            my_log('OPDS Search error: ' . $e->getMessage());

            $xml = new XMLWriter();
            $xml->openMemory();
            $xml->setIndent(true);

            $xml->startDocument('1.0', 'UTF-8');

            $xml->startElement('feed');
            $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
            $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
            $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

            $xml->writeElement('id', Config::getOpdsId() . ':search:error');
            $xml->writeElement('title', __('opds_search_error') . ' - ' . Config::getOpdsTitle());
            $xml->writeElement('updated', date('c'));
            $xml->writeElement('icon', $this->baseUrl . '/favicon.ico');

            $xml->startElement('author');
            $xml->writeElement('name', Config::getOpdsAuthor());
            $xml->endElement();

            $xml->startElement('entry');
            $xml->writeElement('title', __('opds_search_error'));
            $xml->writeElement('updated', date('c'));
            $xml->writeElement('content', sprintf(__('opds_search_error_desc'), htmlspecialchars($query)), 'text');

            $xml->startElement('link');
            $xml->writeAttribute('rel', 'alternate');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
            $xml->endElement();

            $xml->endElement();

            $xml->endElement();

            return $xml->outputMemory();
        }
    }

    /**
     * Навигация по авторам
     */
    public function generateByAuthors($page = 1)
    {

        // Устанавливаем язык для OPDS
        $this->setOpdsLanguageFromConfig();
        header('Content-Type: application/atom+xml; charset=utf-8');

        $perPage = 50;
        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');

        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        $xml->writeElement('id', Config::getOpdsId() . ':authors:navigation' . ($page > 1 ? ':page:' . $page : ''));
        $xml->writeElement('title', __('opds_browse_authors') . ($page > 1 ? ' - ' . __('opds_page') . ' ' . $page : ''));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=authors' . ($page > 1 ? '&page=' . $page : ''));
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $this->addBrowseLinks($xml);

        $authors = $this->db->getTopAuthors($perPage);

        foreach ($authors as $author) {
            $xml->startElement('entry');

            $xml->writeElement('title', htmlspecialchars($author['author']) . ' (' . $author['count'] . ')');
            $xml->writeElement('updated', date('c'));
            $xml->writeElement('content', sprintf(__('opds_books_by_author'), $author['count'], htmlspecialchars($author['author'])));
            $xml->writeAttribute('type', 'text');

            $xml->startElement('link');
            $xml->writeAttribute('rel', 'subsection');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?author=' . urlencode($author['author']));
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
            $xml->endElement();

            // «Серии автора» (m:n) — доступ из карточки автора.
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'related');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=author_series&author=' . urlencode($author['author']));
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
            $xml->writeAttribute('title', __('opds_author_series'));
            $xml->endElement();

            $xml->endElement();
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Навигация по жанрам
     */
    public function generateGenresNavigation()
    {
        header('Content-Type: application/atom+xml; charset=utf-8');

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');

        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        $xml->writeElement('id', Config::getOpdsId() . ':genres:navigation');
        $xml->writeElement('title', __('opds_browse_genres'));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=genres');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $this->addBrowseLinks($xml);

        // Нужны ВСЕ жанры, иначе категории, чьи жанры не попали в топ-50,
        // окажутся пустыми (Бизнес, Юмор и т.д.).
        $genres = $this->db->getGenresWithCount(null);
        $genreCategories = $this->categorizeGenres($genres);

        foreach ($genreCategories as $category => $categoryGenres) {
            // Не показываем пустые категории — иначе клиент открывает
            // раздел, в котором нет ни одного жанра.
            if (empty($categoryGenres)) {
                continue;
            }

            $xml->startElement('entry');
            $xml->writeElement('title', htmlspecialchars($category));
            $xml->writeElement('updated', date('c'));
            $xml->writeElement('content', sprintf(__('opds_genres_in_category'), count($categoryGenres), $category));
            $xml->writeAttribute('type', 'text');

            $xml->startElement('link');
            $xml->writeAttribute('rel', 'subsection');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=genres&category=' . urlencode($category));
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
            $xml->endElement();

            $xml->endElement();
        }

        // Ссылку «Все жанры» показываем всегда: в ней есть жанры,
        // не попавшие ни в одну категорию.
        $xml->startElement('entry');
        $xml->writeElement('title', __('opds_all_genres'));
        $xml->writeElement('updated', date('c'));
        $xml->writeElement('content', sprintf(__('opds_browse_all_genres'), count($genres)));
        $xml->writeAttribute('type', 'text');

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'subsection');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=genres&view=all');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        $xml->endElement();

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Детальная навигация по жанрам (по категориям).
     */
    public function generateGenresByCategory($category)
    {
        header('Content-Type: application/atom+xml; charset=utf-8');

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');

        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        $xml->writeElement('id', Config::getOpdsId() . ':genres:category:' . urlencode($category));
        $xml->writeElement('title', sprintf(__('opds_genres_category'), htmlspecialchars($category)));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=genres&category=' . urlencode($category));
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $this->addBrowseLinks($xml);

        $genres = $this->db->getGenresWithCount(null);
        $categoryGenres = $this->getGenresByCategory($genres, $category);

        foreach ($categoryGenres as $genre) {
            $xml->startElement('entry');

            $genreName = $genre['readable_name'] ?: $genre['genre'];
            $xml->writeElement('title', htmlspecialchars($genreName) . ' (' . $genre['count'] . ')');
            $xml->writeElement('updated', date('c'));
            $xml->writeElement('content', sprintf(__('opds_books_in_genre'), $genre['count'], htmlspecialchars($genreName)));
            $xml->writeAttribute('type', 'text');

            $xml->startElement('link');
            $xml->writeAttribute('rel', 'subsection');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?genre=' . urlencode($genre['genre']));
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
            $xml->endElement();

            $xml->endElement();
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Все жанры в одном списке.
     */
    public function generateAllGenres()
    {
        header('Content-Type: application/atom+xml; charset=utf-8');

        $page = isset($_GET['page']) ? max(1, intval($_GET['page'])) : 1;
        $perPage = 50;

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');

        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        $xml->writeElement('id', Config::getOpdsId() . ':genres:all' . ($page > 1 ? ':page:' . $page : ''));
        $xml->writeElement('title', __('opds_all_genres') . ($page > 1 ? ' - ' . __('opds_page') . ' ' . $page : ''));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=genres&view=all' . ($page > 1 ? '&page=' . $page : ''));
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $this->addBrowseLinks($xml);

        $allGenres = $this->db->getGenresWithCount(null);
        $totalGenres = count($allGenres);
        $totalPages = ceil($totalGenres / $perPage);

        $this->addPaginationLinks($xml, $page, $perPage, 'genres_all', $totalPages, ['by' => 'genres', 'view' => 'all']);

        $startIndex = ($page - 1) * $perPage;
        $genres = array_slice($allGenres, $startIndex, $perPage);

        foreach ($genres as $genre) {
            $xml->startElement('entry');

            $genreName = $genre['readable_name'] ?: $genre['genre'];
            $xml->writeElement('title', htmlspecialchars($genreName) . ' (' . $genre['count'] . ')');
            $xml->writeElement('updated', date('c'));
            $xml->writeElement('content', sprintf(__('opds_books_in_genre'), $genre['count'], htmlspecialchars($genreName)));
            $xml->writeAttribute('type', 'text');

            $xml->startElement('link');
            $xml->writeAttribute('rel', 'subsection');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?genre=' . urlencode($genre['genre']));
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
            $xml->endElement();

            $xml->endElement();
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Каталог по авторам (старый метод для совместимости).
     */
    public function generateByGenres($page = 1)
    {
        // Устанавливаем язык для OPDS
        $this->setOpdsLanguageFromConfig();
        $view = $_GET['view'] ?? '';
        $category = $_GET['category'] ?? '';

        if ($category) {
            return $this->generateGenresByCategory($category);
        } elseif ('all' === $view) {
            return $this->generateAllGenres($page);
        }

        return $this->generateGenresNavigation();
    }

    /**
     * Навигация «По сериям» (сущность series, Этап 1).
     */
    public function generateSeriesNavigation($page = 1)
    {
        $this->setOpdsLanguageFromConfig();
        header('Content-Type: application/atom+xml; charset=utf-8');

        $perPage = 50;
        $sm = $this->seriesManager();
        $total = $sm->getSeriesCount();
        $totalPages = (int) ceil($total / $perPage);

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        $xml->writeElement('id', Config::getOpdsId() . ':series' . ($page > 1 ? ':page:' . $page : ''));
        $xml->writeElement('title', __('opds_by_series') . ($page > 1 ? ' - ' . __('opds_page') . ' ' . $page : ''));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        $selfParams = http_build_query(array_merge(['by' => 'series'], $page > 1 ? ['page' => $page] : []));
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?' . $selfParams);
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $this->addBrowseLinks($xml);
        $this->addPaginationLinks($xml, $page, $perPage, 'series', $totalPages, ['by' => 'series']);

        foreach ($sm->listSeries($page, $perPage, 'books') as $s) {
            $xml->startElement('entry');
            $xml->writeElement('id', Config::getOpdsId() . ':series:' . (int) $s['id']);
            $xml->writeElement('title', htmlspecialchars($s['name']));
            $xml->writeElement('updated', date('c'));
            $xml->startElement('content');
            $xml->writeAttribute('type', 'text');
            $xml->text(sprintf(__('opds_series_books_count'), (int) $s['books_count']));
            $xml->endElement();
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'subsection');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?series_id=' . (int) $s['id']);
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
            $xml->endElement();
            $xml->endElement();
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Книги конкретной серии по её id (сущность series).
     */
    public function generateSeriesById($seriesId, $page = 1)
    {
        $this->setOpdsLanguageFromConfig();
        header('Content-Type: application/atom+xml; charset=utf-8');

        $sm = $this->seriesManager();
        $seriesId = (int) $seriesId;
        $summary = $sm->getSeriesSummary($seriesId);
        $perPage = 50;

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        if (!$summary) {
            $xml->writeElement('id', Config::getOpdsId() . ':series:' . $seriesId);
            $xml->writeElement('title', __('opds_error'));
            $xml->writeElement('updated', date('c'));
            $xml->endElement();

            return $xml->outputMemory();
        }

        $series = $summary['series'];
        $total = (int) $summary['books_count'];
        $totalPages = (int) ceil($total / $perPage);

        $xml->writeElement('id', Config::getOpdsId() . ':series:' . $seriesId . ($page > 1 ? ':page:' . $page : ''));
        $xml->writeElement('title', htmlspecialchars($series['name']) . ($page > 1 ? ' - ' . __('opds_page') . ' ' . $page : ''));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        // Сводка: сколько книг и какие тома отсутствуют.
        $summaryText = sprintf(__('opds_series_books_count'), $total);
        if (!empty($summary['missing_numbers'])) {
            $missing = $summary['missing_numbers'];
            $shown = array_slice($missing, 0, 20);
            $tmp = implode(', ', $shown);
            if (count($missing) > count($shown)) {
                $tmp .= '…';
            }
            $summaryText .= '. ' . sprintf(__('opds_series_missing'), $tmp);
        }
        $xml->startElement('content');
        $xml->writeAttribute('type', 'text');
        $xml->text($summaryText);
        $xml->endElement();

        $selfParams = http_build_query(array_merge(['series_id' => $seriesId], $page > 1 ? ['page' => $page] : []));
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?' . $selfParams);
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'related');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=series');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->writeAttribute('title', __('opds_by_series'));
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $this->addPaginationLinks($xml, $page, $perPage, 'series', $totalPages, ['series_id' => $seriesId]);

        foreach ($sm->getBooksBySeriesId($seriesId, $page, $perPage) as $book) {
            $this->addBookEntry($xml, $book);
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Навигационный фид «Умные полки»: список всех полок.
     */
    public function generateShelvesNavigation()
    {
        $this->setOpdsLanguageFromConfig();
        header('Content-Type: application/atom+xml; charset=utf-8');

        $shelves = [];
        try {
            // В OPDS отдаём только глобальные полки: у OPDS-клиентов нет
            // веб-cookie с fingerprint устройства.
            $shelves = $this->smartShelves()->listGlobalShelves();
        } catch (Throwable $e) {
            $shelves = [];
        }

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        $xml->writeElement('id', Config::getOpdsId() . ':shelves');
        $xml->writeElement('title', __('opds_smart_shelves'));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=shelves');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $this->addBrowseLinks($xml);

        foreach ($shelves as $s) {
            $xml->startElement('entry');
            $xml->writeElement('id', Config::getOpdsId() . ':shelf:' . (int) $s['id']);
            $xml->writeElement('title', htmlspecialchars($s['title']));
            $xml->writeElement('updated', date('c', strtotime((string) ($s['updated_at'] ?? 'now'))));
            $xml->startElement('content');
            $xml->writeAttribute('type', 'text');
            $xml->text($this->describeShelf($s));
            $xml->endElement();
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'subsection');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=shelf&id=' . (int) $s['id']);
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
            $xml->endElement();
            $xml->endElement();
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Книги одной «умной полки».
     */
    public function generateShelf($shelfId, $page = 1)
    {
        $this->setOpdsLanguageFromConfig();
        header('Content-Type: application/atom+xml; charset=utf-8');

        $shelfId = (int) $shelfId;
        $perPage = 50;
        $fingerprint = $_COOKIE['device_fp'] ?? ($_SERVER['REMOTE_ADDR'] ?? '');

        $shelf = null;
        try {
            $candidate = $this->smartShelves()->getShelf($shelfId);
            // OPDS публикует только глобальные полки; личные недоступны.
            if ($candidate && $this->smartShelves()->isGlobal($candidate)) {
                $shelf = $candidate;
            }
        } catch (Throwable $e) {
            $shelf = null;
        }

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        if (!$shelf) {
            $xml->writeElement('id', Config::getOpdsId() . ':shelf:' . $shelfId);
            $xml->writeElement('title', __('opds_error'));
            $xml->writeElement('updated', date('c'));
            $xml->endElement();

            return $xml->outputMemory();
        }

        $sm = $this->smartShelves();
        $total = $sm->countShelfBooksCached($shelf, $fingerprint);
        $totalPages = (int) ceil($total / $perPage);
        if ($page < 1) {
            $page = 1;
        }
        $books = $sm->getShelfBooksCached($shelf, $perPage, ($page - 1) * $perPage, $fingerprint);

        $xml->writeElement('id', Config::getOpdsId() . ':shelf:' . $shelfId . ($page > 1 ? ':page:' . $page : ''));
        $xml->writeElement('title', htmlspecialchars($shelf['title']) . ($page > 1 ? ' - ' . __('opds_page') . ' ' . $page : ''));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        $xml->startElement('content');
        $xml->writeAttribute('type', 'text');
        $xml->text(sprintf(__('opds_shelf_books_count'), $total) . '. ' . $this->describeShelf($shelf));
        $xml->endElement();

        $selfParams = http_build_query(array_merge(['by' => 'shelf', 'id' => $shelfId], $page > 1 ? ['page' => $page] : []));
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?' . $selfParams);
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'related');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=shelves');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->writeAttribute('title', __('opds_smart_shelves'));
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $this->addPaginationLinks($xml, $page, $perPage, 'shelf', $totalPages, ['by' => 'shelf', 'id' => $shelfId]);

        foreach ($books as $book) {
            $this->addBookEntry($xml, $book);
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    private function describeShelf(array $shelf): string
    {
        try {
            return $this->smartShelves()->describeRules($shelf['rules'] ?? []);
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * Книги конкретного автора.
     */
    public function generateByAuthor($author, $page = 1)
    {
        // Устанавливаем язык для OPDS
        $this->setOpdsLanguageFromConfig();
        header('Content-Type: application/atom+xml; charset=utf-8');

        $perPage = 25;
        $booksCount = $this->db->getBooksCountByAuthor($author);
        $totalPages = ceil($booksCount / $perPage);

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');

        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        $xml->writeElement('id', Config::getOpdsId() . ':author:' . urlencode($author) . ($page > 1 ? ':page:' . $page : ''));
        $xml->writeElement('title', sprintf(__('opds_books_by_author_title'), htmlspecialchars($author)) . ($page > 1 ? ' - ' . __('opds_page') . ' ' . $page : ''));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?author=' . urlencode($author) . ($page > 1 ? '&page=' . $page : ''));
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'related');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=authors');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->writeAttribute('title', __('opds_browse_all_authors'));
        $xml->endElement();

        // «Серии автора» (m:n: автор - серии) — только если у автора есть серии.
        $seriesCount = $this->seriesManager()->getSeriesCountForAuthor($author);
        if ($seriesCount > 0) {
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'related');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=author_series&author=' . urlencode($author));
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
            $xml->writeAttribute('title', __('opds_author_series'));
            $xml->endElement();
        }

        $this->addBrowseLinks($xml);

        $this->addPaginationLinks($xml, $page, $perPage, 'author', $totalPages, ['author' => $author]);

        // Подкатегория «Серии автора» — первым пунктом (на первой странице).
        if ($seriesCount > 0 && 1 === $page) {
            $xml->startElement('entry');
            $xml->writeElement('title', __('opds_author_series') . ' (' . $seriesCount . ')');
            $xml->writeElement('updated', date('c'));
            $xml->startElement('content');
            $xml->writeAttribute('type', 'text');
            $xml->text(sprintf(__('opds_author_series_desc'), htmlspecialchars($author)));
            $xml->endElement();
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'subsection');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=author_series&author=' . urlencode($author));
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
            $xml->endElement();
            $xml->endElement();
        }

        $books = $this->db->getBooksByAuthor($author, $page, $perPage);
        foreach ($books as $book) {
            $this->addBookEntry($xml, $book);
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Навигация «Серии автора» (m:n: автор - серии).
     *
     * OPDS-зеркало веб-блока «Серии автора»: список серий, в которых у
     * автора есть хотя бы одна книга. Каждая серия ведёт на свой фид
     * (?series_id=…), где книги упорядочены по номеру тома.
     */
    public function generateAuthorSeries($author, $page = 1)
    {
        $this->setOpdsLanguageFromConfig();
        header('Content-Type: application/atom+xml; charset=utf-8');

        $perPage = 50;
        $sm = $this->seriesManager();
        $author = (string) $author;
        $total = $sm->getSeriesCountForAuthor($author);
        $totalPages = (int) ceil($total / $perPage);
        $offset = max(0, ($page - 1) * $perPage);

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');
        $xml->startDocument('1.0', 'UTF-8');
        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        $xml->writeElement('id', Config::getOpdsId() . ':author:' . urlencode($author) . ':series' . ($page > 1 ? ':page:' . $page : ''));
        $xml->writeElement('title', sprintf(__('opds_author_series_title'), htmlspecialchars($author)) . ($page > 1 ? ' - ' . __('opds_page') . ' ' . $page : ''));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        $selfParams = http_build_query(array_merge(['by' => 'author_series', 'author' => $author], $page > 1 ? ['page' => $page] : []));
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?' . $selfParams);
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        // Обратный переход: все книги автора.
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'related');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?author=' . urlencode($author));
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->writeAttribute('title', sprintf(__('opds_books_by_author_title'), $author));
        $xml->endElement();

        $this->addBrowseLinks($xml);
        $this->addPaginationLinks($xml, $page, $perPage, 'series', $totalPages, ['by' => 'author_series', 'author' => $author]);

        foreach ($sm->getSeriesForAuthor($author, $perPage, $offset) as $s) {
            $xml->startElement('entry');
            $xml->writeElement('id', Config::getOpdsId() . ':series:' . (int) $s['id']);
            $xml->writeElement('title', htmlspecialchars($s['name']));
            $xml->writeElement('updated', date('c'));
            $xml->startElement('content');
            $xml->writeAttribute('type', 'text');
            $xml->text(sprintf(__('opds_series_author_count'), (int) $s['books_count'], (int) $s['author_books_count']));
            $xml->endElement();
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'subsection');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?series_id=' . (int) $s['id']);
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
            $xml->endElement();
            $xml->endElement();
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Книги конкретного жанра.
     */
    public function generateByGenre($genre, $page = 1)
    {
        // Устанавливаем язык для OPDS
        $this->setOpdsLanguageFromConfig();
        header('Content-Type: application/atom+xml; charset=utf-8');

        $perPage = 25;
        $booksCount = $this->db->getBooksCountByGenre($genre);
        $totalPages = ceil($booksCount / $perPage);

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');

        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        $readableGenre = GenreManager::getReadableName($genre);
        $displayGenre = $readableGenre ?: $genre;

        $xml->writeElement('id', Config::getOpdsId() . ':genre:' . urlencode($genre) . ($page > 1 ? ':page:' . $page : ''));
        $xml->writeElement('title', sprintf(__('opds_books_in_genre_title'), htmlspecialchars($displayGenre)) . ($page > 1 ? ' - ' . __('opds_page') . ' ' . $page : ''));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?genre=' . urlencode($genre) . ($page > 1 ? '&page=' . $page : ''));
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'related');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=genres');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->writeAttribute('title', __('opds_browse_all_genres'));
        $xml->endElement();

        $this->addBrowseLinks($xml);

        $this->addPaginationLinks($xml, $page, $perPage, 'genre', $totalPages, ['genre' => $genre]);

        $books = $this->db->getBooksByGenre($genre, $page, $perPage);
        foreach ($books as $book) {
            $this->addBookEntry($xml, $book);
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Книги конкретной серии.
     */
    public function generateBySeries($series, $page = 1)
    {
        // Устанавливаем язык для OPDS
        $this->setOpdsLanguageFromConfig();
        header('Content-Type: application/atom+xml; charset=utf-8');

        $perPage = 25;
        $booksCount = $this->db->getBooksCountBySeries($series);
        $totalPages = ceil($booksCount / $perPage);

        $xml = new XMLWriter();
        $xml->openMemory();
        $xml->setIndent(true);
        $xml->setIndentString('  ');

        $xml->startDocument('1.0', 'UTF-8');

        $xml->startElement('feed');
        $xml->writeAttribute('xmlns', 'http://www.w3.org/2005/Atom');
        $xml->writeAttribute('xmlns:dc', 'http://purl.org/dc/terms/');
        $xml->writeAttribute('xmlns:opds', 'http://opds-spec.org/2010/catalog');

        $xml->writeElement('id', Config::getOpdsId() . ':series:' . urlencode($series) . ($page > 1 ? ':page:' . $page : ''));
        $xml->writeElement('title', sprintf(__('opds_books_in_series'), htmlspecialchars($series)) . ($page > 1 ? ' - ' . __('opds_page') . ' ' . $page : ''));
        $xml->writeElement('updated', date('c'));

        $xml->startElement('author');
        $xml->writeElement('name', Config::getOpdsAuthor());
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'self');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?series=' . urlencode($series) . ($page > 1 ? '&page=' . $page : ''));
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        $this->addBrowseLinks($xml);

        $this->addPaginationLinks($xml, $page, $perPage, 'series', $totalPages, ['series' => $series]);

        $books = $this->db->getBooksBySeries($series, $page, $perPage);
        foreach ($books as $book) {
            $this->addBookEntry($xml, $book);
        }

        $xml->endElement();

        return $xml->outputMemory();
    }

    /**
     * Категоризация жанров.
     */
    private function categorizeGenres($genres)
    {
        $categories = GenreManager::getGenresByCategory();

        // Индексируем жанры из БД по коду, чтобы не перебирать их
        // заново для каждого кода жанра в каждой категории.
        $byCode = [];
        foreach ($genres as $genre) {
            $byCode[$genre['genre']] = $genre;
        }

        $categorized = [];

        foreach ($categories as $category => $categoryGenres) {
            $categorized[$category] = [];
            foreach ($categoryGenres as $code => $name) {
                if (isset($byCode[$code])) {
                    $categorized[$category][] = $byCode[$code];
                }
            }
        }

        return $categorized;
    }

    /**
     * Получить жанры по категории.
     */
    private function getGenresByCategory($genres, $category)
    {
        $categorized = $this->categorizeGenres($genres);

        return $categorized[$category] ?? [];
    }

    private function addNavigationLinks($xml)
    {
        // Новые книги
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'http://opds-spec.org/sort/new');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();

        // По авторам
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'subsection');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=authors');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        // По жанрам
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'subsection');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=genres');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        // По сериям
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'subsection');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=series');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        // Умные полки — только если полки созданы.
        try {
            if ($this->smartShelves()->countGlobalShelves() > 0) {
                $xml->startElement('link');
                $xml->writeAttribute('rel', 'subsection');
                $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=shelves');
                $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
                $xml->endElement();
            }
        } catch (Throwable $e) {
            // нет таблицы полок — просто пропускаем
        }

        // Поиск
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'search');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?search={searchTerms}');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->writeAttribute('opds:searchType', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();
    }

    private function addBrowseLinks($xml)
    {
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'subsection');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=authors');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'subsection');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=genres');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'subsection');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?by=series');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=navigation');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'start');
        $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php');
        $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog;kind=acquisition');
        $xml->endElement();
    }

    private function addPaginationLinks($xml, $currentPage, $perPage, $type, $totalPages = null, $params = [])
    {
        if ($currentPage > 1) {
            $prevParams = http_build_query(array_merge($params, ['page' => $currentPage - 1]));
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'previous');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?' . $prevParams);
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog');
            $xml->endElement();
        }

        if ($totalPages && $currentPage < $totalPages) {
            $nextParams = http_build_query(array_merge($params, ['page' => $currentPage + 1]));
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'next');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?' . $nextParams);
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog');
            $xml->endElement();
        }

        if ($currentPage > 2) {
            $firstParams = http_build_query(array_merge($params, ['page' => 1]));
            $xml->startElement('link');
            $xml->writeAttribute('rel', 'first');
            $xml->writeAttribute('href', $this->baseUrl . '/api/opds.php?' . $firstParams);
            $xml->writeAttribute('type', 'application/atom+xml;profile=opds-catalog');
            $xml->endElement();
        }
    }

    private function addBookEntry($xml, $book)
    {
        $xml->startElement('entry');

        $xml->writeElement('id', Config::getOpdsId() . ':book:' . $book['id']);
        $xml->writeElement('title', htmlspecialchars($book['title'] ?: __('book_untitled')));
        $xml->writeElement('updated', date('c', strtotime($book['added_date'])));

        if ($book['author']) {
            $xml->startElement('author');
            $xml->writeElement('name', htmlspecialchars($book['author']));
            $xml->endElement();
        }

        // Описание
        if ($book['description']) {
            $description = substr($book['description'], 0, 10000);
            $xml->writeElement('summary', htmlspecialchars($description));
            $xml->writeAttribute('type', 'text');
        }

        // Обложка
        $coverUrl = $this->baseUrl . '/api/cover.php?id=' . $book['id'];
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'http://opds-spec.org/image');
        $xml->writeAttribute('href', $coverUrl);
        $xml->writeAttribute('type', 'image/jpeg');
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'http://opds-spec.org/image/thumbnail');
        $xml->writeAttribute('href', $coverUrl . '&thumb=1');
        $xml->writeAttribute('type', 'image/jpeg');
        $xml->endElement();

        // Ссылка для скачивания
        $downloadUrl = $this->baseUrl . '/api/download.php?id=' . $book['id'];
        $xml->startElement('link');
        $xml->writeAttribute('rel', 'http://opds-spec.org/acquisition/open-access');
        $xml->writeAttribute('href', $downloadUrl);
        $xml->writeAttribute('type', $this->getMimeType($book['file_type']));
        $xml->endElement();

        $xml->startElement('link');
        $xml->writeAttribute('rel', 'http://opds-spec.org/acquisition');
        $xml->writeAttribute('href', $downloadUrl);
        $xml->writeAttribute('type', $this->getMimeType($book['file_type']));
        $xml->endElement();

        // ============================================
        // КАТЕГОРИЯ ЖАНРА - ПРЯМОЕ ПОЛУЧЕНИЕ ПЕРЕВОДА
        // ============================================
        if ($book['genre']) {
            // Получаем язык из настроек
            $opdsLang = Config::getOpdsDefaultLang();

            // Если язык указан и не 'auto'
            if ('auto' !== $opdsLang) {
                // Загружаем жанры напрямую для нужного языка
                $genresFile = __DIR__ . "/../lang/genres/{$opdsLang}.php";
                if (file_exists($genresFile)) {
                    $genres = include $genresFile;
                    $readableGenre = $genres[$book['genre']] ?? null;
                } else {
                    $readableGenre = null;
                }
            } else {
                // Используем стандартный GenreManager
                $readableGenre = GenreManager::getReadableName($book['genre']);
            }

            // Если перевод не найден, используем код жанра
            if (empty($readableGenre)) {
                $readableGenre = $book['genre'];
            }

            $xml->startElement('category');
            $xml->writeAttribute('term', htmlspecialchars($book['genre']));
            $xml->writeAttribute('label', htmlspecialchars($readableGenre));
            $xml->endElement();

            if (Config::isDevelopment()) {
                my_log("OPDS Genre: {$book['genre']} -> {$readableGenre} (lang: {$opdsLang})");
            }
        }
        // ============================================

        // Метаданные
        if ($book['language']) {
            $xml->writeElement('dc:language', htmlspecialchars($book['language']));
        }

        if ($book['publisher']) {
            $xml->writeElement('dc:publisher', htmlspecialchars($book['publisher']));
        }

        if ($book['year']) {
            $xml->writeElement('dc:issued', $book['year']);
        }

        $xml->endElement();
    }

    private function getMimeType($fileType)
    {
        $mimeTypes = [
            'epub' => 'application/epub+zip',
            'pdf' => 'application/pdf',
            'fb2' => 'application/x-fictionbook+xml',
            'mobi' => 'application/x-mobipocket-ebook',
            'txt' => 'text/plain',
            'zip' => 'application/zip',
            'rar' => 'application/x-rar-compressed',
            '7z' => 'application/x-7z-compressed',
        ];

        return $mimeTypes[strtolower($fileType)] ?? 'application/octet-stream';
    }

    /**
     * Добавление facets-фильтров в фид.
     *
     * @param XMLWriter $xml
     * @param string    $context       Контекст: 'catalog', 'author', 'genre' и т.д.
     * @param array     $currentParams текущие параметры запроса (чтобы пометить активные)
     */
    private function addFacets($xml, $context = 'catalog', $currentParams = [])
    {
        // Защита от null
        $currentParams = $currentParams ?? [];
        $base = $this->baseUrl . '/api/opds.php';
        $typeAcq = 'application/atom+xml;profile=opds-catalog;kind=acquisition';
        $typeNav = 'application/atom+xml;profile=opds-catalog;kind=navigation';

        // ============================================
        // 1. СОРТИРОВКА (для всех списков книг)
        // ============================================
        if (in_array($context, ['catalog', 'author', 'genre', 'series', 'search'])) {
            $sorts = [
                'new'    => __('opds_sort_new'),
                'title'  => __('opds_sort_title'),
                'author' => __('opds_sort_author'),
            ];
            $currentSort = $currentParams['sort'] ?? 'new';

            foreach ($sorts as $code => $label) {
                $params = array_merge($currentParams, ['sort' => $code]);
                unset($params['page']); // сброс пагинации

                $xml->startElement('link');
                $xml->writeAttribute('rel', 'http://opds-spec.org/facet');
                $xml->writeAttribute('href', $base . '?' . http_build_query($params));
                $xml->writeAttribute('type', $typeAcq);
                $xml->writeAttribute('title', $label);
                $xml->writeAttribute('opds:facetGroup', __('opds_facet_sort'));
                if ($code === $currentSort) {
                    $xml->writeAttribute('opds:activeFacet', 'true');
                }
                $xml->endElement();
            }
        }

        // ============================================
        // 2. ЯЗЫКИ КНИГ
        // ============================================
        if (in_array($context, ['catalog', 'search'])) {
            $languages = $this->db->getDistinctLanguages();
            $currentLang = $currentParams['lang'] ?? null;

            foreach ($languages as $langCode) {
                $params = array_merge($currentParams, ['lang' => $langCode]);
                unset($params['page']);

                $xml->startElement('link');
                $xml->writeAttribute('rel', 'http://opds-spec.org/facet');
                $xml->writeAttribute('href', $base . '?' . http_build_query($params));
                $xml->writeAttribute('type', $typeAcq);
                $xml->writeAttribute('title', $this->getLanguageName($langCode));
                $xml->writeAttribute('opds:facetGroup', __('opds_facet_language'));
                if ($langCode === $currentLang) {
                    $xml->writeAttribute('opds:activeFacet', 'true');
                }
                $xml->endElement();
            }
        }

        // ============================================
        // 3. ФОРМАТЫ ФАЙЛОВ
        // ============================================
        if (in_array($context, ['catalog', 'search'])) {
            $formats = $this->db->getDistinctFormats();
            $currentFormat = $currentParams['format'] ?? null;

            foreach ($formats as $fmt) {
                $params = array_merge($currentParams, ['format' => strtoupper($fmt)]);
                unset($params['page']);

                $xml->startElement('link');
                $xml->writeAttribute('rel', 'http://opds-spec.org/facet');
                $xml->writeAttribute('href', $base . '?' . http_build_query($params));
                $xml->writeAttribute('type', $typeAcq);
                $xml->writeAttribute('title', strtoupper($fmt));
                $xml->writeAttribute('opds:facetGroup', __('opds_facet_format'));
                if (strtoupper($fmt) === strtoupper($currentFormat ?? '')) {
                    $xml->writeAttribute('opds:activeFacet', 'true');
                }
                $xml->endElement();
            }
        }

        // ============================================
        // 4. КАТЕГОРИИ ЖАНРОВ (только для корневого каталога)
        // ============================================
        if ('catalog' === $context) {
            // Получаем категории с реальным количеством книг
            $genreStats = $this->getGenreCategoryStats();

            foreach ($genreStats as $category => $count) {
                if (0 == $count) {
                    continue;
                } // Пропускаем пустые категории

                $xml->startElement('link');
                $xml->writeAttribute('rel', 'http://opds-spec.org/facet');
                $xml->writeAttribute('href', $base . '?by=genres&category=' . urlencode($category));
                $xml->writeAttribute('type', $typeNav);
                $xml->writeAttribute('title', htmlspecialchars($category) . ' (' . $count . ')');
                $xml->writeAttribute('opds:facetGroup', __('opds_facet_genre'));
                $xml->endElement();
            }
        }

    }

    /**
     * Получить статистику по категориям жанров (только категории с книгами).
     */
    private function getGenreCategoryStats()
    {
        $cacheKey = 'genre_category_stats';
        $cached = Cache::get($cacheKey, 'statistics');

        if (null !== $cached) {
            return $cached;
        }

        // Получаем все жанры с количеством книг
        $genres = $this->db->getGenresWithCount(null);

        // Группируем по категориям
        $categories = GenreManager::getGenresByCategory();
        $stats = [];

        foreach ($categories as $category => $categoryGenres) {
            $count = 0;
            foreach ($categoryGenres as $code => $name) {
                foreach ($genres as $genre) {
                    if ($genre['genre'] === $code) {
                        $count += $genre['count'];
                        break;
                    }
                }
            }
            if ($count > 0) {
                $stats[$category] = $count;
            }
        }

        Cache::set($cacheKey, $stats, 'statistics', 3600);

        return $stats;
    }

    private function getLanguageName($code)
    {
        $names = [
            'ru' => 'Русский',
            'en' => 'English',
            'ua' => 'Українська',
            'by' => 'Беларуская',
            'kz' => 'Қазақша',
        ];

        return $names[strtolower($code)] ?? strtoupper($code);
    }

    /**
     * Собрать и провалидировать фильтры из GET-параметров.
     */
    private function collectFilters()
    {
        $filters = [];

        // Язык — только из whitelist
        if (!empty($_GET['lang'])) {
            $lang = strtolower($_GET['lang']);
            if (in_array($lang, ['ru', 'en', 'ua', 'by', 'kz'])) {
                $filters['lang'] = $lang;
            }
        }

        // Формат — только из whitelist
        if (!empty($_GET['format'])) {
            $format = strtolower($_GET['format']);
            $allowedFormats = ['epub', 'fb2', 'pdf', 'mobi', 'txt', 'zip', 'rar', '7z'];
            if (in_array($format, $allowedFormats)) {
                $filters['format'] = $format;
            }
        }

        // Сортировка — только из whitelist
        if (!empty($_GET['sort'])) {
            $sort = strtolower($_GET['sort']);
            if (in_array($sort, ['new', 'title', 'author'])) {
                $filters['sort'] = $sort;
            }
        }

        return $filters;
    }
}
